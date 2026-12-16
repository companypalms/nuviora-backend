<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo agotado se ve y se cuenta (dueño, 14/12/2026: inventario-18 y negocio-7, «contar intentos de talla/ciudad agotada»): quien
 * toca en el formulario de la tienda una talla o una ciudad agotada, o no puede confirmar porque se acaba de agotar, suma 1 por
 * producto, talla, ciudad y día. Sin datos personales. La talla y la ciudad van en 0 cuando no hay (sin talla elegida o un
 * producto sin tallas; sin ciudad elegida), así la clave única funciona (como en stock_daily_snapshots). Solo agrega.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storefront_sold_out', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->unsignedBigInteger('variant_id')->default(0);
            $table->unsignedBigInteger('city_id')->default(0);
            $table->date('date');
            $table->unsignedInteger('count')->default(0);
            $table->unique(['product_id', 'variant_id', 'city_id', 'date']);
            $table->index('date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('storefront_sold_out');
    }
};
