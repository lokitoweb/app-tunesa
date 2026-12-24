<?php

namespace App\Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * Versión de la app Android lista para descargar desde este servidor (disco público, la sirve Nginx).
 * La registra app:sync-version. Es de la plataforma: la app es una sola para todas las empresas.
 *
 * files: ['arm64-v8a' => ['path', 'size', 'sha256'], 'universal' => [...]]
 */
class AppRelease extends Model
{
    public const DIR = 'app-releases';

    /** Versiones cuyos archivos se conservan (quien está a media descarga la termina) */
    public const KEEP_FILES = 3;

    protected $fillable = ['version', 'version_code', 'files', 'published_at'];

    protected $casts = ['files' => 'array', 'version_code' => 'integer', 'published_at' => 'datetime'];

    /** La más reciente, o la más reciente publicada hace al menos $hours horas */
    public static function latestRelease(int $hours = 0): ?self
    {
        return static::query()
            ->when($hours > 0, fn ($q) => $q->where('published_at', '<=', now()->subHours($hours)))
            ->orderByDesc('version_code')->first();
    }

    public function url(string $abi = 'universal'): ?string
    {
        return TenantSetting::publicUrl($this->files[$abi]['path'] ?? null);
    }

    /** Lo que la app necesita para descargarla y comprobarla */
    public function toApi(): array
    {
        return [
            'version'      => $this->version,
            'version_code' => $this->version_code,
            'files'        => collect($this->files)->map(fn (array $f, string $abi) => [
                'url' => $this->url($abi), 'size' => $f['size'], 'sha256' => $f['sha256'],
            ])->all(),
        ];
    }

    /**
     * Cuántos colaboradores activos ya usan esta versión, de los que entraron alguna vez con la app.
     *
     * @return array{updated: int, total: int}
     */
    public function adoption(?Tenant $tenant): array
    {
        $byVersion = User::withoutGlobalScope(Scopes\TenantScope::class)
            ->when($tenant, fn ($q) => $q->where('tenant_id', $tenant->id))
            ->where('status', 'active')->whereNotNull('app_version')
            ->groupBy('app_version')->selectRaw('app_version, COUNT(*) as total')->pluck('total', 'app_version');

        return [
            'updated' => (int) $byVersion->filter(fn ($n, $v) => version_compare((string) $v, $this->version, '>='))->sum(),
            'total'   => (int) $byVersion->sum(),
        ];
    }

    /** Borra los archivos de las versiones antiguas (la fila queda como historial) */
    public static function pruneFiles(): void
    {
        $keep = static::query()->orderByDesc('version_code')->limit(self::KEEP_FILES)->get()
            ->flatMap(fn (self $r) => array_column($r->files, 'path'));

        $disk = Storage::disk('public');
        $disk->delete(array_values(array_diff($disk->files(self::DIR), $keep->all())));
    }
}
