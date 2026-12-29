<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Crédito de quien desarrolló el sistema («Powered by …»). Solo cuenta la fila de la plataforma (Super Admin). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->string('credit_label', 40)->nullable();
            $table->string('credit_name', 60)->nullable();
            // Con valor inicial en la columna: vaciarlo en el panel sí deja el nombre sin enlace
            $table->string('credit_url', 255)->nullable()->default('https://www.esolutionsnetperu.com/');
            $table->boolean('credit_on_login')->nullable();
            $table->boolean('credit_on_panel')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('tenant_settings', function (Blueprint $table) {
            $table->dropColumn(['credit_label', 'credit_name', 'credit_url', 'credit_on_login', 'credit_on_panel']);
        });
    }
};
