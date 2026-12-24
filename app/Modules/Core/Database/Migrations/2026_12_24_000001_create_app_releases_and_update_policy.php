<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Actualización de la app desde la propia app: versiones de Android que el servidor ya descargó de
 * GitHub (app:sync-version) y desde cuándo son obligatorias.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_releases', function (Blueprint $table) {
            $table->id();
            $table->string('version', 40)->unique();
            $table->unsignedInteger('version_code')->index();
            $table->json('files')->comment('Por tipo de procesador: path, size y sha256');
            $table->timestamp('published_at')->index()->comment('Cuándo quedó lista para descargar en este servidor');
            $table->timestamps();
        });

        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->smallInteger('update_deadline_hours')->nullable()->comment('Horas tras publicar en que la versión pasa a ser obligatoria; -1 = nunca');
            $table->string('update_notes', 600)->nullable()->comment('Novedades que muestra la app al actualizar');
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', fn (Blueprint $table) => $table->dropColumn(['update_deadline_hours', 'update_notes']));
        Schema::dropIfExists('app_releases');
    }
};
