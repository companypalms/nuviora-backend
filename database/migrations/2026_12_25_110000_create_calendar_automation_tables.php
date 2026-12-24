<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Qué automatizar» en «Tu día» (dueño, 24/12/2026: «que la IA me dé recomendaciones de cosas que puedo automatizar… ya sea tanto
 * con la IA, como con un sistema o como contratando a una persona»):
 * - calendar_task_days: cada tarea que se repite y salió por hacer un día, y cuándo quedó resuelta (null: no se hizo). De ahí
 *   salen las veces al mes: lo de los días pasados no se puede reconstruir (la conciliación o los avisos solo se saben ese día).
 * - calendar_automations: lo que el dueño contestó de cada recomendación, lo que él pidió dejar de hacer y lo que escribió la IA.
 * Solo agrega: volver atrás el código no rompe nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_task_days', function (Blueprint $table) {
            $table->id();
            $table->string('item_key', 60);
            $table->date('date')->index();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->unique(['item_key', 'date']);
        });
        Schema::create('calendar_automations', function (Blueprint $table) {
            $table->id();
            $table->string('key', 60)->unique();              // cat:conciliacion | note:12 | idea:01J…
            $table->string('title', 160)->nullable();         // lo que pidió, o el título de la nota cuando la IA la leyó
            $table->string('answer', 8)->nullable();          // yes | later | mine
            $table->timestamp('answered_at')->nullable();
            $table->json('advice')->nullable();               // lo que escribió la IA
            $table->timestamp('archived_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_automations');
        Schema::dropIfExists('calendar_task_days');
    }
};
