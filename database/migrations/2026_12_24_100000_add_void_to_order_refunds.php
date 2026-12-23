<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Devolver el dinero de un pedido pagado que no se entregó (dueño, 23/12/2026, FICHA-DEVOLVER-LO-PAGADO): el Admin puede anular una
 * devolución mal anotada. No se borra: queda cuándo, quién y por qué. Solo agrega, y se puede correr dos veces.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['voided_at' => fn (Blueprint $t) => $t->timestamp('voided_at')->nullable(),
            'voided_by' => fn (Blueprint $t) => $t->unsignedBigInteger('voided_by')->nullable(),
            'void_reason' => fn (Blueprint $t) => $t->string('void_reason', 500)->nullable()] as $column => $add) {
            if (!Schema::hasColumn('order_refunds', $column)) {
                Schema::table('order_refunds', $add);
            }
        }
    }

    public function down(): void
    {
        Schema::table('order_refunds', fn (Blueprint $t) => $t->dropColumn(['voided_at', 'voided_by', 'void_reason']));
    }
};
