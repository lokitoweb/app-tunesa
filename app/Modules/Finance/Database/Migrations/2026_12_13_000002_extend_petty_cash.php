<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Caja chica completa (informe Esolutionsnet 12/12/2026, sección 3): ingresos y egresos por agencia,
 * tipo de gasto, medio de pago, colaborador o tercero, quién autoriza y moneda, para llevar el saldo
 * de cada agencia. Los gastos de antes quedan como egresos en soles, sin agencia (todo es opcional).
 * Los conceptos (columna category) pasan a un maestro sin duplicados (nombre en mayúsculas y sin espacios
 * a los lados), cargado con los que ya se usaron.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('petty_cash_expenses', function (Blueprint $table) {
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('movement', 10)->default('EGRESO')->comment('INGRESO | EGRESO');
            $table->string('expense_type', 30)->nullable();
            $table->string('payment_method', 20)->nullable();
            $table->string('beneficiary_type', 12)->nullable()->comment('COLABORADOR | TERCERO');
            $table->foreignId('employee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('authorized_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('currency', 3)->default('PEN');
            $table->index(['tenant_id', 'branch_id', 'currency']);
        });

        Schema::create('petty_cash_concepts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->timestamps();
            $table->unique(['tenant_id', 'name']);
        });

        $rows = DB::table('petty_cash_expenses')->whereNotNull('category')->where('category', '!=', '')
            ->select('tenant_id', 'category')->distinct()->get()
            ->map(fn ($r) => ['tenant_id' => $r->tenant_id, 'name' => mb_strtoupper(trim($r->category))])
            ->unique(fn ($r) => $r['tenant_id'] . '|' . $r['name'])->values();
        foreach ($rows->chunk(200) as $chunk) {
            DB::table('petty_cash_concepts')->insertOrIgnore($chunk->map(fn ($r) => $r + ['created_at' => now(), 'updated_at' => now()])->all());
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('petty_cash_concepts');
        Schema::table('petty_cash_expenses', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'branch_id', 'currency']);
            $table->dropConstrainedForeignId('branch_id');
            $table->dropConstrainedForeignId('employee_id');
            $table->dropConstrainedForeignId('authorized_by_id');
            $table->dropColumn(['movement', 'expense_type', 'payment_method', 'beneficiary_type', 'currency']);
        });
    }
};
