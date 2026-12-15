<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan «.238» (inventario-3 y negocio-6; dueño, 14/12/2026): por qué cambia o devuelve el cliente, y la talla que devuelve en
 * un cambio. Solo agrega columnas que aceptan vacío, al final, sin índices ni claves foráneas (en MariaDB 11.8 es instantáneo
 * y no traba orders ni order_products). Lo de antes queda sin motivo y se trata como hoy (defecto). Se puede correr dos veces:
 * cada columna se agrega solo si falta (y las pruebas con la base en memoria la usan aunque falte alguna tabla).
 */
return new class extends Migration
{
    private const COLUMNS = [
        'orders' => ['exchange_reason', 'exchange_reason_note'],
        'order_products' => ['returned_variant_id'],
        'order_refunds' => ['reason'],
    ];

    public function up(): void
    {
        if (Schema::hasTable('orders')) {
            Schema::table('orders', function (Blueprint $table) {
                if (!Schema::hasColumn('orders', 'exchange_reason')) {
                    $table->string('exchange_reason', 20)->nullable(); // talla, defecto, no_esperado, otro (App\Constants\ReturnReasons)
                }
                if (!Schema::hasColumn('orders', 'exchange_reason_note')) {
                    $table->string('exchange_reason_note', 300)->nullable(); // lo que se escribe con «Otro»
                }
            });
        }
        if (Schema::hasTable('order_products') && !Schema::hasColumn('order_products', 'returned_variant_id')) {
            Schema::table('order_products', function (Blueprint $table) {
                $table->unsignedBigInteger('returned_variant_id')->nullable(); // en un cambio: la talla que devuelve el cliente
            });
        }
        if (Schema::hasTable('order_refunds') && !Schema::hasColumn('order_refunds', 'reason')) {
            Schema::table('order_refunds', function (Blueprint $table) {
                $table->string('reason', 20)->nullable(); // por qué devuelve el cliente (App\Constants\ReturnReasons)
            });
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            $present = Schema::hasTable($table) ? array_values(array_filter($columns, fn ($c) => Schema::hasColumn($table, $c))) : [];
            if ($present) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn($present));
            }
        }
    }
};
