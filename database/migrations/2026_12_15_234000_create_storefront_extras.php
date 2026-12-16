<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La venta extra del formulario de la tienda (dueño, 15/12/2026, «apruebo todo»): para cada producto, otro producto que el
 * cliente suma en una casilla antes del resumen, con su descuento (uno por producto, sin tallas). Nace apagada (is_active) y
 * se prende producto por producto. Cada pedido del formulario guarda si la sumó: cuál, cuántas y por cuánto (para «En 30 días:
 * N de M pedidos la sumaron» y para Meta). Solo agrega: al volver atrás el código, la tabla y las columnas se quedan sin uso.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('storefront_extras')) {
            Schema::create('storefront_extras', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_id')->unique()->constrained('products')->cascadeOnDelete();   // el producto de la landing
                $table->foreignId('extra_product_id')->constrained('products')->cascadeOnDelete();       // el que se suma
                $table->unsignedTinyInteger('units')->default(1);                                         // de 1 a 3
                $table->decimal('discount_pct', 5, 2)->default(0);                                        // sobre unidades × precio
                $table->string('title', 120)->nullable();                                                 // vacío: «AGREGA 1 …»
                $table->boolean('is_active')->default(false);                                             // «Activa»: nace apagada
                $table->timestamps();
            });
        }
        if (!Schema::hasColumn('storefront_orders', 'extra_product_id')) {
            Schema::table('storefront_orders', function (Blueprint $table) {
                $table->foreignId('extra_product_id')->nullable()->constrained('products')->nullOnDelete();
                $table->unsignedTinyInteger('extra_units')->nullable();
                $table->decimal('extra_usd', 10, 2)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('storefront_orders', 'extra_product_id')) {
            Schema::table('storefront_orders', function (Blueprint $table) {
                $table->dropConstrainedForeignId('extra_product_id');
                $table->dropColumn(['extra_units', 'extra_usd']);
            });
        }
        Schema::dropIfExists('storefront_extras');
    }
};
