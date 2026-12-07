<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Representante legal que firma la OC/OS (al emitirla) y la OP (al autorizarla): si después cambia el
 * representante, los documentos anteriores conservan el suyo. Vacío = el vigente (documentos ya emitidos).
 */
return new class extends Migration
{
    private const TABLES = ['requisitions', 'payment_installments'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->foreignId('legal_signer_id')->nullable()->constrained('users')->nullOnDelete());
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropConstrainedForeignId('legal_signer_id'));
        }
    }
};
