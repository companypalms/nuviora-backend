<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CLIENTE (S4 + S5 + S9 del estudio de la seguridad del inventario, dueño 15/12/2026: «Primero quiero que hagamos todo lo que
 * acabas de decir porque me parece excelente todo lo que falta por hacer. Entonces vamos a hacerlo ya»):
 * - delivery_checks: «¿Te lo entregaron?». Una fila por cada salida de un pedido que la vendedora canceló (o el Admin
 *   rechazó): cuándo sale la pregunta, qué contestó el cliente con el botón, la alarma (al dueño y a la líder), lo que revisó la
 *   líder y lo que decidió el dueño («Cobrar la venta a la agencia», «Marcar entregado», «Falsa alarma» o «Esperar»).
 * - pay_notices: «Antes de recibir». El aviso al cliente que paga por pago móvil, al pasar a «En ruta»: a qué cuenta de la
 *   tienda paga y cuánto en bolívares. Uno por pedido y cuenta (si el Admin cambia la cuenta, sale otra vez).
 * - agency_charges: el descuento puede ser de una venta no reportada (delivery_check_id), y hay dos clases más: lo retenido
 *   («hold», hasta que el dueño decida o lo suelte) y lo devuelto de lo retenido («release», un monto negativo).
 * - orders.unreported_sale_at: la venta no reportada que se cobró a la agencia cuenta como venta (entregada) en las métricas y
 *   en las reglas de Meta, sin mover el stock.
 *
 * Solo agrega: al volver atrás el código, lo nuevo se queda sin molestar. Se revisa antes de crear, para poder correrla dos
 * veces. Sirve igual en MariaDB 11.8 y en sqlite (las pruebas).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('delivery_checks')) {
            Schema::create('delivery_checks', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('order_id')->index();
                $table->unsignedBigInteger('agency_id')->nullable()->index(); // la agencia de esa salida
                $table->unsignedBigInteger('agent_id')->nullable();           // la vendedora del pedido al cancelarse
                $table->string('rider_name', 80)->nullable();                 // el motorizado de esa salida (.224)
                $table->string('trigger', 16);                                // Cancelado o Rechazado
                $table->timestamp('left_at')->nullable();                     // cuándo salió con el motorizado
                $table->timestamp('triggered_at')->nullable();                // cuándo se canceló o rechazó
                $table->timestamp('due_at')->nullable()->index();             // cuándo sale la pregunta (1 a 3 horas después, al azar)
                $table->string('phone', 40)->nullable();                      // el teléfono del pedido al salir
                $table->string('status', 12)->default('scheduled')->index(); // scheduled, sent, failed, skipped
                $table->string('skip_reason', 300)->nullable();
                $table->timestamp('waited_at')->nullable();                   // le tocaba con la tienda cerrada: sale al abrir
                $table->unsignedBigInteger('message_id')->nullable();         // el mensaje de la pregunta en el chat
                $table->string('wa_id', 191)->nullable()->index();            // el número del mensaje en Meta (la respuesta lo trae)
                $table->timestamp('sent_at')->nullable();
                $table->string('answer', 8)->nullable();                      // yes, no, wants, none (sin respuesta en 24 horas)
                $table->timestamp('answered_at')->nullable();
                $table->unsignedBigInteger('answer_message_id')->nullable();
                $table->timestamp('client_wrote_at')->nullable();             // escribió un texto (no tocó un botón): lo lee una persona
                $table->timestamp('alarm_at')->nullable()->index();           // «Sí, me lo entregaron» (una sola vez por pedido)
                $table->string('thanks_status', 12)->nullable();              // gracias_por_avisarnos: sent, failed
                $table->string('thanks_error', 300)->nullable();
                $table->unsignedBigInteger('thanks_message_id')->nullable();
                $table->timestamp('leader_done_at')->nullable();              // la líder lo revisó y lo marcó resuelto
                $table->unsignedBigInteger('leader_done_by')->nullable();
                $table->string('leader_finding', 16)->nullable();
                $table->string('leader_note', 500)->nullable();
                $table->string('decision', 16)->nullable();                   // charge, delivered, false_alarm, wait
                $table->timestamp('decided_at')->nullable();
                $table->unsignedBigInteger('decided_by')->nullable();
                $table->string('decision_note', 500)->nullable();
                $table->timestamp('wait_until')->nullable();
                $table->unsignedBigInteger('charge_id')->nullable();
                $table->text('voided_trips')->nullable();                     // las carreras que anuló el cobro (para deshacerlo)
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('pay_notices')) {
            Schema::create('pay_notices', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('order_id')->index();
                $table->unsignedBigInteger('payment_account_id')->nullable();
                $table->string('status', 12)->default('pending')->index(); // pending, sent, failed, skipped
                $table->string('reason', 300)->nullable();
                $table->unsignedBigInteger('message_id')->nullable();
                $table->decimal('amount_bs', 14, 2)->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('agency_charges')) {
            Schema::table('agency_charges', function (Blueprint $table) {
                if (!Schema::hasColumn('agency_charges', 'delivery_check_id')) {
                    $table->unsignedBigInteger('delivery_check_id')->nullable()->index();
                }
                if (!Schema::hasColumn('agency_charges', 'kind')) {
                    $table->string('kind', 10)->default('charge'); // charge, hold (retenido), release (devuelto de lo retenido)
                }
                if (!Schema::hasColumn('agency_charges', 'hold_key')) {
                    $table->string('hold_key', 40)->nullable()->index(); // de qué es lo retenido: check:{id} o case:{id}
                }
                if (!Schema::hasColumn('agency_charges', 'released_at')) {
                    $table->timestamp('released_at')->nullable(); // «Soltar»: el dueño pagó lo retenido sin decidir
                }
                if (!Schema::hasColumn('agency_charges', 'released_by')) {
                    $table->unsignedBigInteger('released_by')->nullable();
                }
                if (!Schema::hasColumn('agency_charges', 'settled_at')) {
                    $table->timestamp('settled_at')->nullable(); // lo retenido ya se resolvió (se decidió o se soltó)
                }
            });
        }

        if (Schema::hasTable('orders') && !Schema::hasColumn('orders', 'unreported_sale_at')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->timestamp('unreported_sale_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('orders') && Schema::hasColumn('orders', 'unreported_sale_at')) {
            Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('unreported_sale_at'));
        }
        if (Schema::hasTable('agency_charges')) {
            foreach (['delivery_check_id', 'kind', 'hold_key', 'released_at', 'released_by', 'settled_at'] as $column) {
                if (Schema::hasColumn('agency_charges', $column)) {
                    Schema::table('agency_charges', fn (Blueprint $table) => $table->dropColumn($column));
                }
            }
        }
        Schema::dropIfExists('pay_notices');
        Schema::dropIfExists('delivery_checks');
    }
};
