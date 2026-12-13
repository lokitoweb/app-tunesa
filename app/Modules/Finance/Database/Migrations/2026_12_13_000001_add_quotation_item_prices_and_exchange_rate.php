<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Informe Esolutionsnet 12/12/2026, etapa 1:
 * - Precios por ítem en la cotización (item_prices: {id de ítem: [precio, % descuento]}): la OC/OS los
 *   hereda sin poder cambiarlos. Las cotizaciones de antes quedan sin precios y se ordenan como siempre.
 * - Tipo de cambio referencial del día cuando la moneda es dólares (cotización, orden y pago directo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quotations', function (Blueprint $table) {
            $table->json('item_prices')->nullable();
            $table->boolean('prices_include_igv')->nullable();
            $table->decimal('exchange_rate', 10, 4)->nullable();
        });
        Schema::table('requisitions', function (Blueprint $table) {
            $table->decimal('exchange_rate', 10, 4)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('quotations', fn (Blueprint $table) => $table->dropColumn(['item_prices', 'prices_include_igv', 'exchange_rate']));
        Schema::table('requisitions', fn (Blueprint $table) => $table->dropColumn('exchange_rate'));
    }
};
