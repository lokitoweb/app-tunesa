<?php

namespace App\Modules\Core\Console;

use App\Modules\Core\Middleware\EnsureSupportedAppVersion;
use App\Modules\Core\Models\AppRelease;
use App\Modules\Core\Models\TenantSetting;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * La última compilación de producción de la app en GitHub ("App móvil: APK" en master, terminada bien y con el
 * artefacto tunesa-apk-prod-release) pasa a ser la "Última versión publicada" de Marca y app. Desde ahí rige lo
 * que ya existía: las apps más viejas ven el aviso y llega el push "Nueva versión" (solo a quien no la tiene).
 * Corre cada 2 minutos; sin compilación nueva, una sola petición a GitHub.
 * Versión = major.minor de mobile/pubspec.yaml + n.º de compilación, igual que el workflow (1.6.160).
 * Antes de anunciarla descarga sus APK del Release app-v<versión> y comprueba su huella: la app se actualiza
 * desde este servidor (AppRelease). Sin Release (compilaciones anteriores) solo se anuncia la versión.
 * Nunca baja la versión guardada. Repo privado: APP_RELEASES_TOKEN (lectura de Actions) en el .env.
 */
class SyncAppVersion extends Command
{
    protected $signature = 'app:sync-version';

    protected $description = 'Toma la última compilación de producción de la app en GitHub como "Última versión publicada"';

    /** Última compilación ya revisada (y descargada) */
    public const LAST_RUN = 'app-sync-version:last-run-files';

    /** Pausa tras una descarga fallida: no baja 150 MB cada 2 minutos si el archivo viene mal */
    public const PAUSED = 'app-sync-version:paused';

    public function handle(): int
    {
        if (\Illuminate\Support\Facades\Cache::has(self::PAUSED)) {
            return self::SUCCESS;
        }
        $repo = config('services.app_releases.repo');
        $base = preg_match('/^version:\s*(\d+\.\d+)\./m', (string) @file_get_contents(base_path('mobile/pubspec.yaml')), $m) ? $m[1] : null;
        if (! $repo || ! $base) {
            $this->warn('Sin repositorio o sin mobile/pubspec.yaml: nada que sincronizar.');

            return self::SUCCESS;
        }

        $api = fn (string $path) => Http::acceptJson()->timeout(15)
            ->withToken((string) config('services.app_releases.token'), filled(config('services.app_releases.token')) ? 'Bearer' : '')
            ->get("https://api.github.com/repos/{$repo}/{$path}");

        $runs = $api('actions/workflows/' . config('services.app_releases.workflow') . '/runs?branch=master&status=success&per_page=10');
        if (! $runs->successful()) {
            $this->warn("GitHub respondió {$runs->status()}; se reintenta en la próxima vuelta.");

            return self::SUCCESS;
        }

        // Sin compilaciones nuevas desde la vuelta anterior: una sola petición (cada 2 min = 30 por hora, bajo el límite de 60)
        $newest = $runs->json('workflow_runs.0.id');
        if ($newest && \Illuminate\Support\Facades\Cache::get(self::LAST_RUN) === $newest) {
            return self::SUCCESS;
        }

        // La más nueva que sea de producción (una manual de staging o túnel no cuenta)
        foreach ($runs->json('workflow_runs', []) as $run) {
            $artifacts = $api("actions/runs/{$run['id']}/artifacts")->json('artifacts', []);
            if (collect($artifacts)->contains(fn ($a) => str_starts_with((string) $a['name'], 'tunesa-apk-prod-release'))) {
                $version = "{$base}.{$run['run_number']}";
                if (! $this->download($api, $version)) {
                    // No se anuncia una versión que todavía no se puede descargar
                    \Illuminate\Support\Facades\Cache::put(self::PAUSED, true, now()->addMinutes(10));
                    $this->warn("No se pudo descargar la {$version}; se reintenta en 10 minutos.");

                    return self::SUCCESS;
                }
                EnsureSupportedAppVersion::rememberNewerVersion($version, TenantSetting::forTenant(null), null);
                $this->info("Última compilación de producción: {$version}");
                \Illuminate\Support\Facades\Cache::forever(self::LAST_RUN, $newest);

                return self::SUCCESS;
            }
        }
        \Illuminate\Support\Facades\Cache::forever(self::LAST_RUN, $newest);
        $this->line('Sin compilaciones de producción recientes.');

        return self::SUCCESS;
    }

    /** Trae los APK del Release y los registra. true = listo (o esa compilación no publicó Release); false = reintentar */
    private function download(\Closure $api, string $version): bool
    {
        if (AppRelease::where('version', $version)->exists()) {
            return true;
        }
        $release = $api("releases/tags/app-v{$version}");
        if ($release->status() === 404) {
            return true;
        }
        if (! $release->successful()) {
            return false;
        }
        $assets = collect($release->json('assets', []))->keyBy('name');
        if (! $assets->has('update.json')) {
            return true;
        }

        $disk   = Storage::disk('public');
        $stored = [];
        try {
            $manifest = $this->asset($assets['update.json'])->throw()->json();
            if (($manifest['version'] ?? null) !== $version || empty($manifest['files']['universal'])) {
                throw new \RuntimeException('update.json no corresponde a la versión');
            }

            $files = [];
            $disk->makeDirectory(AppRelease::DIR);
            foreach ($manifest['files'] as $abi => $file) {
                $path = AppRelease::DIR . "/app-{$version}-" . preg_replace('/[^a-z0-9_-]/i', '', $abi) . '.apk';
                $stored[] = $path;
                $this->asset($assets[$file['name']], $disk->path($path))->throw();
                if (! hash_equals(strtolower($file['sha256']), (string) hash_file('sha256', $disk->path($path)))) {
                    throw new \RuntimeException("la huella de {$file['name']} no coincide");
                }
                $files[$abi] = ['path' => $path, 'size' => $disk->size($path), 'sha256' => strtolower($file['sha256'])];
            }
            AppRelease::create(['version' => $version, 'version_code' => $manifest['version_code'], 'files' => $files, 'published_at' => now()]);
        } catch (\Throwable $e) {
            $disk->delete($stored);
            Log::warning("App: no se pudo descargar la versión {$version}: {$e->getMessage()}");

            return false;
        }
        AppRelease::pruneFiles();
        $this->info("Versión {$version} lista para descargar.");

        return true;
    }

    /** Archivo del Release. Con token (repo privado) va por la API; sin él, por el enlace público (no gasta el límite de la API) */
    private function asset(array $asset, ?string $path = null): \Illuminate\Http\Client\Response
    {
        $token = config('services.app_releases.token');
        $http  = Http::connectTimeout(15)->timeout(600);
        if ($path) {
            $http->sink($path);
        }

        return filled($token)
            ? $http->withToken($token)->accept('application/octet-stream')->get($asset['url'])
            : $http->get($asset['browser_download_url']);
    }
}
