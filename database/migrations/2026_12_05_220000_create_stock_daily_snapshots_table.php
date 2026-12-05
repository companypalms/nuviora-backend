<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * .203 (dueño, 05/12/2026): la foto diaria del stock. Cada noche, por almacén, producto y talla, lo que había. La usa
 * Reabastecimiento para saber qué días hubo mercancía (los días sin stock no son "no se vendió"). Las reglas, en
 * Inventory\DailySnapshot.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_daily_snapshots', function (Blueprint $table) {
            $table->id();
            $table->date('snapshot_date');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->default(0);    // 0 = sin talla (o, en el relleno, el producto entero)
            $table->integer('stock');                                 // lo del almacén sin lo apartado (incluye lo en revisión)
            $table->integer('review')->nullable();                    // en revisión (el relleno no lo sabe)
            $table->integer('available')->nullable();                 // libre para vender = stock - review
            $table->integer('to_return')->nullable();                 // de lo en revisión, lo "Por devolver" (.202)
            $table->integer('held_shelf')->nullable();                // apartado por pedidos que siguen en la bodega
            $table->integer('held_street')->nullable();               // apartado por pedidos con el motorizado
            $table->string('source', 10)->default('night');           // night (la foto de la noche) o backfill (rehecha de los movimientos)
            $table->timestamp('created_at')->nullable();
            $table->unique(['snapshot_date', 'warehouse_id', 'product_id', 'variant_id'], 'stock_daily_snapshots_day_unique');
            $table->index(['warehouse_id', 'product_id', 'snapshot_date'], 'stock_daily_snapshots_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_daily_snapshots');
    }
};
