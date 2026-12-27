<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Informe de pruebas Esolutionsnet, HAL-09 y HAL-12: ingreso al almacén por factura del proveedor, SKU, marca,
 * modelo y serie de lo que llega (con su orden y requerimiento de origen), y salida con quién recibe, área,
 * placa y tipo de destino; la que sale como activo fijo crea su registro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('requisition_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('series', 10);
            $table->string('number', 20);
            $table->date('issued_at');
            $table->string('currency', 3)->default('PEN');
            $table->decimal('exchange_rate', 10, 4)->nullable();
            $table->decimal('total', 14, 2)->default(0)->comment('En la moneda de la factura');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'supplier_id', 'series', 'number']);
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignId('stock_invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('requisition_item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('sku', 60)->nullable();
            $table->string('brand', 60)->nullable();
            $table->string('model', 60)->nullable();
            $table->string('destination', 20)->nullable()->comment('asset | operating | other');
            $table->foreignId('employee_id')->nullable()->comment('Colaborador que recibe')->constrained('users')->nullOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
        });

        // Una fila por unidad con número de serie; sigue en almacén mientras no tenga salida
        Schema::create('stock_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('serial', 100);
            $table->foreignId('in_movement_id')->constrained('stock_movements')->cascadeOnDelete();
            $table->foreignId('out_movement_id')->nullable()->constrained('stock_movements')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'product_id', 'serial']);
        });

        Schema::create('fixed_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('code', 60);
            $table->string('name', 150);
            $table->string('sku', 60)->nullable();
            $table->string('brand', 60)->nullable();
            $table->string('model', 60)->nullable();
            $table->string('serial', 100)->nullable();
            $table->string('status', 20)->default('active');
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('stock_movement_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('employee_id')->nullable()->comment('Responsable')->constrained('users')->nullOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained()->nullOnDelete();
            $table->date('acquired_at')->nullable();
            $table->decimal('cost', 14, 2)->default(0);
            $table->timestamps();
            $table->unique(['tenant_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fixed_assets');
        Schema::dropIfExists('stock_units');
        Schema::table('stock_movements', function (Blueprint $table) {
            foreach (['stock_invoice_id', 'requisition_item_id', 'employee_id', 'department_id'] as $column) {
                $table->dropConstrainedForeignId($column);
            }
            $table->dropColumn(['sku', 'brand', 'model', 'destination']);
        });
        Schema::dropIfExists('stock_invoices');
    }
};
