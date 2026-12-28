<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La foto que no es un comprobante (dueño, 28/12/2026: «le estamos dando una señal incorrecta a Facebook»): el Purchase de un pago
 * por adelantado sale cuando el pago está validado. purchase_receipt dice cómo va: waiting (espera el pago), released (ya se
 * mandó a la cola) o vacío (sale como antes). Solo agrega una columna: el código de antes no la mira.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('storefront_orders', 'purchase_receipt')) {
            Schema::table('storefront_orders', function (Blueprint $table) {
                $table->string('purchase_receipt', 10)->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('storefront_orders', 'purchase_receipt')) {
            Schema::table('storefront_orders', function (Blueprint $table) {
                $table->dropIndex(['purchase_receipt']);
                $table->dropColumn('purchase_receipt');
            });
        }
    }
};
