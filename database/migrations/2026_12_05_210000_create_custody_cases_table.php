<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * .202 (dueño, 05/12/2026: "todo motorizado que salga con una orden tiene que regresar a la agencia con los productos que
 * están en esa orden si no entregó"): cada pieza que salió con el motorizado y vuelve queda "Por devolver" hasta que la
 * agencia confirme que llegó. Una fila por pedido, producto y talla, con su historial.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('custody_cases', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20)->default('return');              // return (no se entregó) o exchange (la pieza de un cambio)
            $table->unsignedBigInteger('order_id')->index();
            $table->unsignedBigInteger('warehouse_id')->index();
            $table->unsignedBigInteger('agency_id')->nullable()->index();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('quantity_back')->default(0);       // las que ya llegaron (o volvió a salir con ellas)
            $table->unsignedInteger('quantity_damaged')->default(0);
            $table->string('status', 20)->default('pending')->index();  // pending, extended, late, missing, returned, reclaimed, found, lost, charged
            $table->string('why', 160)->nullable();                     // qué pasó: "El pedido se canceló", "Rechazado en la puerta"…
            $table->timestamp('left_at')->nullable();                   // cuándo salió con el motorizado
            $table->timestamp('due_at')->nullable();                    // el cierre de la agencia
            $table->timestamp('overdue_notified_at')->nullable();
            $table->string('no_reason', 20)->nullable();                // rider_has, client_has, lost_street, other
            $table->string('no_note', 500)->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->unsignedBigInteger('answered_by')->nullable();
            $table->timestamp('extended_until')->nullable();
            $table->timestamp('late_at')->nullable();
            $table->timestamp('last_reminder_at')->nullable();
            $table->unsignedSmallInteger('reminders')->default(0);
            $table->timestamp('confirmed_at')->nullable();
            $table->unsignedBigInteger('confirmed_by')->nullable();
            $table->string('decision', 20)->nullable();                 // found, lost, charge, wait
            $table->timestamp('decided_at')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamp('wait_until')->nullable();
            $table->decimal('unit_cost_usd', 12, 4)->nullable();
            $table->json('events')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('custody_cases');
    }
};
