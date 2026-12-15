<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El «Manual de atención» (proyecto 4, etapa A): cada tema que escribió la IA (ya tapado) y lo que decidió el dueño. Nada se
 * borra: quitar es un estado. En cuántas conversaciones salió y cuántas terminaron en entrega lo cuenta el código, no la IA.
 * Solo agrega esta tabla: al volver atrás el código, se queda.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('attention_manual_items')) {
            return;
        }
        Schema::create('attention_manual_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('run_id')->index();
            $table->string('kind', 12);                                // question, objection, closing, call
            $table->unsignedBigInteger('product_id')->nullable();      // nulo: vale para todos
            $table->string('topic', 200);
            $table->text('client_says')->nullable();                   // cómo lo dice el cliente
            $table->text('answer')->nullable();                        // la respuesta que propone la IA
            $table->unsignedSmallInteger('seen')->default(0);          // en cuántas conversaciones salió
            $table->unsignedSmallInteger('seen_delivered')->default(0);
            $table->unsignedSmallInteger('seen_cancelled')->default(0);
            $table->string('warning', 300)->nullable();                // el «Ojo» (una línea por aviso)
            $table->json('unknown_numbers')->nullable();               // montos o % que no estaban en los datos
            $table->string('status', 12)->default('pending');          // pending, approved, corrected, removed
            $table->text('owner_text')->nullable();                    // la respuesta corregida por el dueño
            $table->string('removed_reason', 120)->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attention_manual_items');
    }
};
