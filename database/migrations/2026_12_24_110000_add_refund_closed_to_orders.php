<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Devolver el dinero de un pedido pagado que no se entregó, versión 2 (dueño, 23/12/2026, FICHA-DEVOLVER-LO-PAGADO): «No hay más que
 * devolver»: cuándo, quién y por qué se cerró sin devolver. Solo agrega, y se puede correr dos veces.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['refund_closed_at' => fn (Blueprint $t) => $t->timestamp('refund_closed_at')->nullable(),
            'refund_closed_by' => fn (Blueprint $t) => $t->unsignedBigInteger('refund_closed_by')->nullable(),
            'refund_closed_reason' => fn (Blueprint $t) => $t->string('refund_closed_reason', 500)->nullable()] as $column => $add) {
            if (!Schema::hasColumn('orders', $column)) {
                Schema::table('orders', $add);
            }
        }
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn(['refund_closed_at', 'refund_closed_by', 'refund_closed_reason']));
    }
};
