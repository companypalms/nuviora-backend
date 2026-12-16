<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * panel-y-reportes-12 = negocio-5 (dueño, 14/12/2026): por qué el cliente no recibió el pedido en la puerta. SOLO AGREGA:
 * - orders.rejection_reason (la clave del motivo, Orders\Rejections::REASONS) y orders.rejection_note (la nota opcional; con
 *   «Otro», obligatoria): se llenan al marcar «Rechazado»;
 * - order_rejection_reviews.reason: el motivo que elige el Master al pedir el rechazo («Por aprobar rechazo»); pasa al pedido
 *   al aprobarse.
 * Columnas nulas al final, sin índices: en MariaDB 11.8 se agregan sin rehacer la tabla de pedidos. Si ya están, no las toca.
 * Volver atrás las quita (no se usa en producción: el código de antes no las mira). Sirve igual en sqlite (las pruebas).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('orders')) {
            foreach (['rejection_reason' => 20, 'rejection_note' => 255] as $column => $length) {
                if (!Schema::hasColumn('orders', $column)) {
                    Schema::table('orders', fn (Blueprint $t) => $t->string($column, $length)->nullable());
                }
            }
        }
        if (Schema::hasTable('order_rejection_reviews') && !Schema::hasColumn('order_rejection_reviews', 'reason')) {
            Schema::table('order_rejection_reviews', fn (Blueprint $t) => $t->string('reason', 20)->nullable());
        }
    }

    public function down(): void
    {
        foreach (['orders' => ['rejection_reason', 'rejection_note'], 'order_rejection_reviews' => ['reason']] as $table => $columns) {
            foreach ($columns as $column) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
                }
            }
        }
    }
};
