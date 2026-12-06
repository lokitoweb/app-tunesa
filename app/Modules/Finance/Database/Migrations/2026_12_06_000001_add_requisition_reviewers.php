<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - signatories: quién valida los requerimientos de la empresa y quién es su representante legal.
 * - requisitions: el colaborador que lo pide (su cuenta, no solo el nombre) y su cargo en ese momento.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('signatories', function (Blueprint $table) {
            $table->boolean('can_approve')->default(false)->after('can_authorize')->comment('Valida requerimientos');
            $table->boolean('is_legal_representative')->default(false)->after('can_approve');
        });
        Schema::table('requisitions', function (Blueprint $table) {
            $table->foreignId('requester_id')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
            $table->string('position', 100)->nullable()->after('area')->comment('Cargo de quien lo pide');
        });
    }

    public function down(): void
    {
        Schema::table('requisitions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('requester_id');
            $table->dropColumn('position');
        });
        Schema::table('signatories', fn (Blueprint $table) => $table->dropColumn(['can_approve', 'is_legal_representative']));
    }
};
