<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conciliación bancaria: movimientos del extracto de cada cuenta de la empresa y el pago (o los pagos) del sistema
 * a los que corresponde cada uno. No cambia ningún pago ni saldo existente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_statement_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('company_bank_account_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->string('description')->nullable();
            $table->string('operation_number', 60)->nullable();
            $table->decimal('amount', 14, 2)->comment('Negativo: salió de la cuenta; positivo: entró');
            $table->char('fingerprint', 40)->comment('El mismo movimiento no entra dos veces');
            $table->string('status', 10)->default('pending')->comment('pending | matched | explained');
            $table->string('reason', 20)->nullable()->comment('Por qué no tiene pago en el sistema');
            $table->string('notes')->nullable();
            $table->boolean('is_automatic')->default(false);
            $table->string('file_name', 150)->nullable();
            $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->unique(['company_bank_account_id', 'fingerprint']);
            $table->index(['tenant_id', 'company_bank_account_id', 'date'], 'bank_lines_account_date_idx');
        });
        Schema::create('bank_matches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bank_statement_line_id')->constrained()->cascadeOnDelete();
            $table->string('payment_type', 15)->comment('payment | fixed_cost | petty_cash');
            $table->unsignedBigInteger('payment_id');
            $table->timestamps();

            $table->unique(['payment_type', 'payment_id']); // un pago se concilia una sola vez
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_matches');
        Schema::dropIfExists('bank_statement_lines');
    }
};
