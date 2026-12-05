<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * .212 (dueño, 05/12/2026, «apruebo»): proveedores, bultos y un pedido por proveedor. Cada producto de un proveedor puede
 * tener su bulto (cuántas piezas trae y, si las trae fijas, cuántas de cada talla); cada proveedor, su mínimo (piezas o $).
 * Al aprobar un plan nace un pedido por proveedor (purchase_batches) con una compra por producto y todas sus tallas. Solo
 * se agrega: nada se borra.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_products', function (Blueprint $table) {
            $table->unsignedInteger('pack_size')->nullable()->after('lead_time_days');  // piezas por bulto; null = pieza por pieza
            $table->json('pack_mix')->nullable()->after('pack_size');                   // {variant_id: piezas} si trae tallas fijas
        });
        Schema::table('suppliers', function (Blueprint $table) {
            $table->unsignedInteger('min_order_units')->nullable()->after('default_lead_time_days');
            $table->decimal('min_order_usd', 12, 2)->nullable()->after('min_order_units');
        });
        Schema::create('purchase_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('forecast_id')->nullable();          // el plan del que nació
            $table->unsignedInteger('total_units')->default(0);
            $table->decimal('total_usd', 14, 2)->default(0);
            $table->date('expected_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('sent_at')->nullable();                       // cuando el dueño tocó «Mandar por WhatsApp»
            $table->unsignedBigInteger('sent_by')->nullable();
            $table->timestamps();
            $table->index('supplier_id');
        });
        Schema::table('inventory_purchases', function (Blueprint $table) {
            $table->unsignedBigInteger('purchase_batch_id')->nullable()->after('supplier_id');
            $table->index('purchase_batch_id');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_purchases', function (Blueprint $table) {
            $table->dropIndex(['purchase_batch_id']);
            $table->dropColumn('purchase_batch_id');
        });
        Schema::dropIfExists('purchase_batches');
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropColumn(['min_order_units', 'min_order_usd']);
        });
        Schema::table('supplier_products', function (Blueprint $table) {
            $table->dropColumn(['pack_size', 'pack_mix']);
        });
    }
};
