<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los consejos de «Tu asistente» en «Tu día» (dueño, 24/12/2026): lo que escribió la IA cada día (una frase y el porqué de lo
 * primero), con cuántos intentos y tokens llevó. El orden y las horas no se guardan: se calculan solos cada vez.
 * Solo agrega: volver atrás el código no rompe nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendar_advices', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->string('first_id', 75)->nullable();   // «clave|día» de lo primero cuando se escribió: el porqué es de esa
            $table->string('mind', 200)->nullable();      // la frase
            $table->string('why', 200)->nullable();
            $table->unsignedTinyInteger('tries')->default(0);
            $table->timestamp('asked_at')->nullable();
            $table->string('model', 60)->nullable();
            $table->unsignedInteger('tokens_in')->nullable();
            $table->unsignedInteger('tokens_out')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calendar_advices');
    }
};
