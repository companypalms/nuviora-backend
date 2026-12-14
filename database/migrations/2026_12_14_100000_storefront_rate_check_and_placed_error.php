<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `.223` (dueño, 2026-12-14): en cada pedido del formulario de la tienda, la Binance del sistema del momento del pedido,
 * para compararla con la tasa de la landing con que pagó por adelantado (más de 5 %: «Revisar pago»); y por qué Meta no
 * recibió el "pedido hecho". Solo agrega: al volver atrás el código, las columnas se quedan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('storefront_orders', function (Blueprint $table) {
            $table->decimal('system_rate', 14, 4)->nullable()->after('rate');                        // 0 = el sistema no tenía tasa; null = de antes de la .223
            $table->string('placed_capi_error', 255)->nullable()->after('placed_capi_status');    // por qué Meta no recibió el "pedido hecho"
        });
    }

    public function down(): void
    {
        Schema::table('storefront_orders', function (Blueprint $table) {
            $table->dropColumn(['system_rate', 'placed_capi_error']);
        });
    }
};
