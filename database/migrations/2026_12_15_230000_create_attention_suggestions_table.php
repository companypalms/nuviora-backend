<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La IA en WhatsApp, etapa C («La IA sugiere, la vendedora decide»; proyecto 4, aprobado por el dueño el 15/12/2026): cada
 * respuesta que la IA le sugirió a una vendedora, una sola por mensaje del cliente (message_id único), con lo que la revisión
 * frenó y lo que hizo la vendedora (la usó tal cual, la cambió o la ignoró). Solo crea una tabla: el código de antes no la
 * mira. El interruptor nace apagado en el código (ajuste «attention.suggestions»): esta migración no lo prende.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('attention_suggestions')) {
            return;
        }
        Schema::create('attention_suggestions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('client_id')->index();
            $t->unsignedBigInteger('order_id')->nullable();
            $t->unsignedBigInteger('product_id')->nullable();
            // el mensaje del cliente al que responde (whatsapp_messages.id): una sola sugerencia por mensaje
            $t->unsignedBigInteger('message_id')->unique();
            $t->string('status', 16);                       // ready, none, blocked, failed
            $t->boolean('example')->default(false);         // sin clave, en la PC de pruebas
            $t->text('text')->nullable();                   // lo que ve la vendedora
            $t->text('raw_text')->nullable();               // lo que escribió la IA (con los datos tapados)
            $t->string('reason', 300)->nullable();          // por qué la revisión la frenó o por qué no hubo
            $t->json('item_ids')->nullable();               // los temas del manual que usó
            $t->string('outcome', 12)->nullable();          // used, edited, ignored, expired
            $t->unsignedBigInteger('reply_message_id')->nullable();
            $t->unsignedBigInteger('outcome_by')->nullable();
            $t->timestamp('outcome_at')->nullable();
            $t->unsignedBigInteger('requested_by')->nullable();
            $t->string('model', 60)->nullable();
            $t->unsignedInteger('tokens_in')->default(0);
            $t->unsignedInteger('tokens_out')->default(0);
            $t->timestamps();
            $t->index(['client_id', 'outcome']);
            $t->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attention_suggestions');
    }
};
