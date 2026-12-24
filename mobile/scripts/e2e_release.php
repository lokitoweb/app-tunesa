<?php

// Solo pruebas (app-e2e.yml): registra un APK local como versión publicada y la hace obligatoria al instante.
//   php mobile/scripts/e2e_release.php nueva.apk 9.9.9 9999

use App\Modules\Core\Models\AppRelease;
use App\Modules\Core\Models\TenantSetting;
use Illuminate\Support\Facades\Storage;

$root = dirname(__DIR__, 2);
require "{$root}/vendor/autoload.php";
$app = require "{$root}/bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if ($app->isProduction()) {
    exit("Solo para pruebas.\n");
}

[, $apk, $version, $code] = $argv;
$path = AppRelease::DIR . "/app-{$version}-universal.apk";
Storage::disk('public')->put($path, fopen($apk, 'r'));
AppRelease::updateOrCreate(['version' => $version], ['version_code' => (int) $code, 'published_at' => now()->subMinute(), 'files' => [
    'universal' => ['path' => $path, 'size' => filesize($apk), 'sha256' => hash_file('sha256', $apk)],
]]);
TenantSetting::editableRowFor(null)->fill(['update_deadline_hours' => 0, 'update_notes' => "Actualización desde la propia app\nMejoras y correcciones"])->save();
echo "Publicada {$version}\n";
