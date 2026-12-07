<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - requisition_items: producto o servicio, y el detalle (medida, modelo) aparte del nombre genérico.
 * - quote_requests: lo que se le pidió a cada proveedor queda guardado tal como se envió, y la copia firmada.
 * - requisitions: la dirección de una agencia puede pasar de 100 caracteres.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('requisition_items', function (Blueprint $table) {
            $table->string('kind', 10)->default('product')->after('product_id')->comment('product | service');
            $table->string('detail', 100)->nullable()->after('kind');
        });
        Schema::table('quote_requests', function (Blueprint $table) {
            $table->json('snapshot')->nullable()->after('code');
            $table->string('signed_path')->nullable()->after('snapshot');
        });
        Schema::table('requisitions', function (Blueprint $table) {
            $table->string('site', 255)->nullable()->change();
            $table->string('delivery_place', 255)->nullable()->change();
        });
    }

    /** site y delivery_place quedan en 255: acortarlas podría cortar direcciones */
    public function down(): void
    {
        Schema::table('quote_requests', fn (Blueprint $table) => $table->dropColumn(['snapshot', 'signed_path']));
        Schema::table('requisition_items', fn (Blueprint $table) => $table->dropColumn(['kind', 'detail']));
    }
};
