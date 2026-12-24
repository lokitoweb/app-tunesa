<?php

namespace App\Modules\Core\Controllers\Web;

use App\Modules\Core\Controllers\Controller;
use App\Modules\Core\Models\AppRelease;
use Illuminate\Http\RedirectResponse;

/** GET /app/descargar: APK de la última versión (el universal: se instala en cualquier Android y sobre cualquier versión) */
class AppDownloadController extends Controller
{
    public function __invoke(): RedirectResponse
    {
        $url = AppRelease::latestRelease()?->url();
        abort_unless($url, 404, 'Todavía no hay una versión de la app para descargar.');

        return redirect()->away($url)->header('Cache-Control', 'no-store');
    }
}
