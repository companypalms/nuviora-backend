<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * .204 (dueño, 05/12/2026): lo que llega a una agencia se cuenta y se firma. Un traslado o una compra hacia una agencia
 * entra solo cuando la agencia lo cuenta (o el dueño lo recibe por ella, con un motivo). Lo que no cuadra queda como caso
 * para el dueño (custody_cases, con el traslado o la compra en vez del pedido). Las reglas, en Inventory\Receipts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_transfers', function (Blueprint $table) {
            $table->boolean('count_required')->default(false);         // va a una agencia: entra cuando la agencia cuenta
            $table->timestamp('counted_at')->nullable();
            $table->unsignedBigInteger('counted_by')->nullable();
            $table->string('count_ip', 45)->nullable();
            $table->json('count_extra')->nullable();                   // lo contado de más que no venía en ninguna línea
            $table->string('received_on_behalf_reason', 500)->nullable(); // el dueño lo recibió por la agencia
        });
        Schema::table('inventory_transfer_lines', function (Blueprint $table) {
            $table->integer('counted_quantity')->nullable();
        });
        Schema::table('inventory_purchases', function (Blueprint $table) {
            $table->boolean('count_required')->default(false);
            $table->string('count_status', 20)->nullable();            // awaiting (espera a la agencia), differs (no cuadró), counted
            $table->json('receive_payload')->nullable();               // la factura: con lo que entra cuando la agencia cuenta
            $table->json('counted_variants')->nullable();              // {variant_id o 0: piezas}
            $table->unsignedInteger('counted_quantity')->nullable();
            $table->timestamp('counted_at')->nullable();
            $table->unsignedBigInteger('counted_by')->nullable();
            $table->string('count_ip', 45)->nullable();
            $table->string('received_on_behalf_reason', 500)->nullable();
        });
        Schema::table('custody_cases', function (Blueprint $table) {
            $table->unsignedBigInteger('order_id')->nullable()->change();
            $table->unsignedBigInteger('transfer_id')->nullable()->index();
            $table->unsignedBigInteger('purchase_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('custody_cases', function (Blueprint $table) {
            $table->dropIndex(['transfer_id']);
            $table->dropIndex(['purchase_id']);
            $table->dropColumn(['transfer_id', 'purchase_id']);
        });
        Schema::table('inventory_purchases', function (Blueprint $table) {
            $table->dropColumn(['count_required', 'count_status', 'receive_payload', 'counted_variants', 'counted_quantity', 'counted_at',
                'counted_by', 'count_ip', 'received_on_behalf_reason']);
        });
        Schema::table('inventory_transfer_lines', function (Blueprint $table) {
            $table->dropColumn('counted_quantity');
        });
        Schema::table('inventory_transfers', function (Blueprint $table) {
            $table->dropColumn(['count_required', 'counted_at', 'counted_by', 'count_ip', 'count_extra', 'received_on_behalf_reason']);
        });
    }
};
