<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El pago a MRW y Zoom se registra solo (dueño, 23/12/2026, FICHA-CINCO-ARREGLOS-DE-DINERO, versión D; Finance\CourierAutoPay):
 * - courier_payments.automatic: lo hizo el sistema;
 * - courier_payment_orders.amount: lo que salió por esa guía, en la moneda de la cuenta (vacía en los pagos de antes);
 * - order_courier_costs.pay_skip: esa guía no se registra sola (se anuló su pago o el dueño la desmarcó), mientras no cambie.
 * Las dos cuentas van en settings. Solo agrega, y se puede correr dos veces.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('courier_payments') && !Schema::hasColumn('courier_payments', 'automatic')) {
            Schema::table('courier_payments', fn (Blueprint $t) => $t->boolean('automatic')->default(false));
        }
        if (Schema::hasTable('courier_payment_orders') && !Schema::hasColumn('courier_payment_orders', 'amount')) {
            Schema::table('courier_payment_orders', fn (Blueprint $t) => $t->decimal('amount', 16, 2)->nullable());
        }
        if (Schema::hasTable('order_courier_costs') && !Schema::hasColumn('order_courier_costs', 'pay_skip')) {
            Schema::table('order_courier_costs', fn (Blueprint $t) => $t->json('pay_skip')->nullable());
        }
    }

    public function down(): void
    {
        Schema::table('courier_payments', fn (Blueprint $t) => $t->dropColumn('automatic'));
        Schema::table('courier_payment_orders', fn (Blueprint $t) => $t->dropColumn('amount'));
        Schema::table('order_courier_costs', fn (Blueprint $t) => $t->dropColumn('pay_skip'));
    }
};
