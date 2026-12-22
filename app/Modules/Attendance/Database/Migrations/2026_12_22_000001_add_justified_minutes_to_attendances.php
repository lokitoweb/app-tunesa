<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tiempo reconocido al aprobar la justificación de una tardanza o salida anticipada (22/12/2026).
 * null = todo el tiempo, que es como quedan las ya aprobadas. Solo agrega la columna.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendances', function (Blueprint $table) {
            $table->unsignedSmallInteger('justified_minutes')->nullable()->after('justification_paid');
        });
    }

    public function down(): void
    {
        Schema::table('attendances', fn (Blueprint $table) => $table->dropColumn('justified_minutes'));
    }
};
