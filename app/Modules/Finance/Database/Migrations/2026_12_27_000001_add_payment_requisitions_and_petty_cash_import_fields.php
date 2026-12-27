<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Informe de pruebas funcionales Esolutionsnet, etapa 1.
 * Requerimientos de pago (HAL-01 y HAL-04): recibo por honorarios, seguros y otros de RR. HH. que no se cotizan;
 * al aprobarlos pasan a programación de pagos. Caja chica (HAL-05): responsable y empresa facturada por movimiento
 * y tipo de gasto habitual de cada concepto. Todo es opcional: lo registrado antes no cambia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('requisitions', function (Blueprint $table) {
            $table->string('payment_kind', 20)->nullable()->comment('HONORARIOS | SEGUROS | RRHH; null = compra o servicio');
            $table->date('payment_due_date')->nullable();
        });
        Schema::table('petty_cash_expenses', function (Blueprint $table) {
            $table->foreignId('responsible_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('responsible_name', 150)->nullable()->comment('Como vino en el Excel, o el nombre del colaborador');
            $table->foreignId('billed_tenant_id')->nullable()->constrained('tenants')->nullOnDelete();
        });
        Schema::table('petty_cash_concepts', function (Blueprint $table) {
            $table->string('expense_type', 30)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('petty_cash_concepts', fn (Blueprint $table) => $table->dropColumn('expense_type'));
        Schema::table('petty_cash_expenses', function (Blueprint $table) {
            $table->dropConstrainedForeignId('responsible_id');
            $table->dropConstrainedForeignId('billed_tenant_id');
            $table->dropColumn('responsible_name');
        });
        Schema::table('requisitions', fn (Blueprint $table) => $table->dropColumn(['payment_kind', 'payment_due_date']));
    }
};
