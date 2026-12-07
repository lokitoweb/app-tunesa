<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Formato de la glosa (negrita, cursiva, subrayado, color) por tramos; el texto sigue en detail */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('requisitions', fn (Blueprint $table) => $table->json('detail_format')->nullable()->after('detail'));
    }

    public function down(): void
    {
        Schema::table('requisitions', fn (Blueprint $table) => $table->dropColumn('detail_format'));
    }
};
