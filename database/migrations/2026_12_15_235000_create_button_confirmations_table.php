<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La IA como primera línea, etapa B «Confirmar con el botón» (dueño, 15/12/2026: «apruebo todo»; ficha
 * guias/trabajo/proyectos-1512/4-ia-primera-linea.md). Una fila por pedido cuyo cliente tocó «Sí, confirmar pedido» en la
 * confirmación de n8n con el interruptor encendido: si el sistema lo confirmó solo, cómo va (esperando cómo paga, esperando la
 * ubicación, listo para la agencia), cómo terminó (pasó a «Asignar a agencia» o a una vendedora, con el motivo) o por qué no
 * se confirmó solo. Nada se borra: es el rastro de lo que hizo el sistema (y el marcador del dueño).
 *
 * Solo crea la tabla; si ya existe, no hace nada. El down() la borra (solo para uso local).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('button_confirmations')) {
            return;
        }
        Schema::create('button_confirmations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->unique();
            $table->unsignedBigInteger('client_id')->nullable();
            $table->string('phone', 30)->nullable();
            // waiting_pay, waiting_location, ready (listo, espera el horario), done, seller, skipped
            $table->string('status', 20)->index();
            $table->string('reason', 500)->nullable();
            // la vendedora que lo tenía al tocar el botón y a quién pasó después
            $table->unsignedBigInteger('from_agent_id')->nullable();
            $table->unsignedBigInteger('to_agent_id')->nullable();
            // el mensaje del cliente (el botón) y el nuestro al que contestó
            $table->unsignedBigInteger('tap_message_id')->nullable();
            $table->unsignedBigInteger('confirmation_message_id')->nullable();
            // la pregunta de cómo paga (su número en Meta) y lo que contestó
            $table->string('pay_wa_id', 120)->nullable();
            $table->string('pay_method', 20)->nullable();
            $table->timestamp('pay_answered_at')->nullable();
            $table->timestamp('location_asked_at')->nullable();
            $table->timestamp('location_at')->nullable();
            // cuándo pasa a una vendedora si el cliente no contesta (1 hora de trabajo)
            $table->timestamp('due_at')->nullable();
            $table->timestamp('done_at')->nullable();
            $table->timestamp('handed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'due_at'], 'button_confirmations_status_due_idx');
            $table->index('created_at', 'button_confirmations_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('button_confirmations');
    }
};
