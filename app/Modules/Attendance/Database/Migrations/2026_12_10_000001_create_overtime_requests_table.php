<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Solicitud de horas extra (informe QA 10/12/2026): el colaborador pide desde la app un día, de qué hora
 * a qué hora y el motivo; el jefe la aprueba o rechaza. No reemplaza al cálculo de las marcaciones: la
 * decisión se aplica a las horas extra de esa jornada y se paga lo menor entre lo aprobado y lo marcado
 * (OvertimeRequests::syncDay). Va aparte de leave_requests para no contarse como permiso.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('overtime_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('work_date');
            $table->time('start_time');
            $table->time('end_time');
            $table->decimal('hours', 5, 2);
            $table->text('reason');
            $table->string('status', 10)->default('pending')->comment('pending | approved | rejected | cancelled');
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_notes', 500)->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'work_date']);
            $table->index(['user_id', 'work_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('overtime_requests');
    }
};
