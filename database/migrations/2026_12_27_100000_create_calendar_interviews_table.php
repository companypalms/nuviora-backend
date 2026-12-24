<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Tu entrevista de la mañana» en «Tu día» (dueño, 24/12/2026): lo que contestó cada día, lo que propuso la IA y lo que gastó.
 * Y, por tarea, si espera la respuesta de alguien en Venezuela (no se acomoda antes de las 8:00 de allá).
 * Solo agrega: volver atrás el código no rompe nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_interviews', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->string('status', 10)->default('open');   // open | done | skipped
            $table->string('step', 10)->default('todo');     // metas | todo | top | falta | suma | dia
            $table->json('data')->nullable();                // sus respuestas, la propuesta y, al terminar, lo que quedó
            $table->unsignedTinyInteger('asks')->default(0); // consultas a la IA ese día (hay un tope)
            $table->json('usage')->nullable();               // modelo => [entrada, salida], en tokens
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
        Schema::table('calendar_hours', function (Blueprint $table) {
            $table->boolean('venezuela')->nullable()->after('alarm'); // solo en la fila de siempre (weekday 0)
        });
    }

    public function down(): void
    {
        Schema::table('calendar_hours', fn (Blueprint $table) => $table->dropColumn('venezuela'));
        Schema::dropIfExists('calendar_interviews');
    }
};
