<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El formulario en 2 pasos, paso 2A (dueño, 21/12/2026, «Sí, las 9»): el teléfono desde donde el cliente hizo el pago móvil
 * (order_payments.payer_phone, «+58» y 10 dígitos). SOLO AGREGA una columna nula al final, sin índice: el código de antes no
 * la mira, así que volver atrás el código es seguro (la columna queda vacía). El modelo la esconde de entrada (OrderPayment
 * $hidden) y solo la ven la vendedora, su líder, el Admin, el Gerente y el Master (Payments\PayerPhone). Si ya está, no la
 * toca. Sirve igual en sqlite (las pruebas).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('order_payments') && !Schema::hasColumn('order_payments', 'payer_phone')) {
            Schema::table('order_payments', fn (Blueprint $t) => $t->string('payer_phone', 20)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('order_payments') && Schema::hasColumn('order_payments', 'payer_phone')) {
            Schema::table('order_payments', fn (Blueprint $t) => $t->dropColumn('payer_phone'));
        }
    }
};
