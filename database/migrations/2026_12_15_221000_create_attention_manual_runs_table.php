<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El «Manual de atención» (proyecto 4, etapa A; dueño, 15/12/2026): cada vez que el dueño toca «Leer 30 conversaciones».
 * Guarda qué conversaciones se eligieron y cuáles se leyeron (los números de cliente y de pedido, para no repetirlas), cuánto
 * se gastó y cómo terminó. **Nunca el texto de una conversación.** `findings` es lo que la IA sacó de cada conversación (ya
 * tapado) mientras se lee; al juntar los temas se vacía. Solo agrega esta tabla: al volver atrás el código, se queda.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('attention_manual_runs')) {
            return;
        }
        Schema::create('attention_manual_runs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('requested_by')->nullable();
            $table->string('status', 12)->default('queued');       // queued, reading, done, example, failed
            $table->boolean('example')->default(false);            // sin clave en la PC de pruebas: temas de ejemplo
            $table->unsignedSmallInteger('wanted')->default(0);     // cuántas se eligieron (hasta 30)
            $table->unsignedSmallInteger('read_count')->default(0); // cuántas se leyeron bien
            $table->unsignedSmallInteger('skipped')->default(0);    // cuántas no se pudieron leer (falló la IA o quedó vacía)
            $table->unsignedSmallInteger('delivered')->default(0);  // de las leídas, cuántas terminaron en «Entregado»
            $table->unsignedSmallInteger('cancelled')->default(0);  // …y en «Cancelado»
            $table->json('sample')->nullable();                     // las elegidas: cliente, pedido, cómo terminó, producto, vendedora
            $table->json('client_ids')->nullable();                 // las que se leyeron bien: no se vuelven a leer
            $table->json('findings')->nullable();                   // lo que sacó la IA de cada una (tapado), hasta juntar
            $table->string('model', 60)->nullable();
            $table->unsignedInteger('tokens_in')->default(0);
            $table->unsignedInteger('tokens_out')->default(0);
            $table->string('note', 300)->nullable();                // «Leí 18: no hay más con respuestas de vendedoras»
            $table->string('error', 300)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attention_manual_runs');
    }
};
