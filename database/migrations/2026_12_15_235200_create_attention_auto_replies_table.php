<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La IA en WhatsApp, etapa D («La IA atiende sola, de noche y en lo simple»; proyecto 4, ficha aprobada por el dueño el 15/12/2026
 * con «apruebo todo»). Solo agrega:
 * - la tabla attention_auto_replies: cada mensaje de un cliente que llegó fuera del horario del equipo con «La IA atiende sola»
 *   encendida, y qué pasó con él: la IA le contestó sola («sent»), pasó a una persona con su motivo («person»), o no le tocaba
 *   («skipped»: ya le contestó alguien, el cliente siguió escribiendo…). Una fila por mensaje (message_id único). Nunca se
 *   borra: es lo que cuenta el marcador del dueño;
 * - en attention_manual_items, «La IA puede contestar sola» (auto_reply), tema por tema, con quién lo marcó y cuándo;
 * - en whatsapp_messages, auto_reply: el mensaje lo escribió la IA sola (el chat lo muestra como «Respondida sola»). En MariaDB
 *   agregar una columna al final con su valor de entrada no reescribe la tabla (tarda un instante).
 * El interruptor nace apagado en el código (ajuste «attention.auto_reply»): esta migración no prende nada. El código de antes no
 * mira nada de esto. El down() quita solo lo que agrega.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('attention_auto_replies')) {
            Schema::create('attention_auto_replies', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('client_id')->index();
                $t->unsignedBigInteger('order_id')->nullable()->index();
                $t->unsignedBigInteger('product_id')->nullable();
                // el mensaje del cliente (whatsapp_messages.id): una sola fila por mensaje
                $t->unsignedBigInteger('message_id')->unique();
                $t->string('status', 12)->default('queued');      // queued, sent, person, skipped
                $t->string('reason_code', 20)->nullable();         // por qué pasó a una persona (o por qué no le tocaba)
                $t->string('reason', 300)->nullable();             // lo mismo, en palabras, para el dueño
                $t->boolean('signed')->default(false);             // el aviso de Meta traía su firma comprobada
                $t->boolean('button')->default(false);             // tocó un botón de una plantilla
                $t->unsignedTinyInteger('batch')->default(1);      // cuántos mensajes traía el aviso de Meta
                $t->boolean('example')->default(false);            // sin clave, en la PC de pruebas
                $t->text('text')->nullable();                      // lo que se le mandó al cliente
                $t->text('raw_text')->nullable();                  // lo que escribió la IA (con los datos tapados)
                $t->json('item_ids')->nullable();                  // los temas del manual que usó
                $t->unsignedBigInteger('reply_message_id')->nullable(); // el mensaje que salió (whatsapp_messages.id)
                $t->timestamp('asked_at')->nullable();             // cuándo se llamó a la IA (el tope del día cuenta esto)
                $t->timestamp('sent_at')->nullable();
                $t->timestamp('follow_due_at')->nullable();        // si no vuelve a escribir: a la hora de trabajo pasa a la vendedora
                $t->timestamp('followed_at')->nullable();
                $t->string('follow', 12)->nullable();              // replied, attended, seller
                $t->unsignedBigInteger('follow_to')->nullable();   // a quién se le avisó
                $t->string('model', 60)->nullable();
                $t->unsignedInteger('tokens_in')->default(0);
                $t->unsignedInteger('tokens_out')->default(0);
                $t->timestamps();
                $t->index(['status', 'created_at']);
                $t->index(['status', 'follow_due_at']);
            });
        }
        if (Schema::hasTable('attention_manual_items') && !Schema::hasColumn('attention_manual_items', 'auto_reply')) {
            Schema::table('attention_manual_items', function (Blueprint $t) {
                $t->boolean('auto_reply')->default(false);
                $t->unsignedBigInteger('auto_reply_by')->nullable();
                $t->timestamp('auto_reply_at')->nullable();
            });
        }
        if (Schema::hasTable('whatsapp_messages') && !Schema::hasColumn('whatsapp_messages', 'auto_reply')) {
            Schema::table('whatsapp_messages', function (Blueprint $t) {
                $t->boolean('auto_reply')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('whatsapp_messages') && Schema::hasColumn('whatsapp_messages', 'auto_reply')) {
            Schema::table('whatsapp_messages', fn (Blueprint $t) => $t->dropColumn('auto_reply'));
        }
        if (Schema::hasTable('attention_manual_items') && Schema::hasColumn('attention_manual_items', 'auto_reply')) {
            Schema::table('attention_manual_items', fn (Blueprint $t) => $t->dropColumn(['auto_reply', 'auto_reply_by', 'auto_reply_at']));
        }
        Schema::dropIfExists('attention_auto_replies');
    }
};
