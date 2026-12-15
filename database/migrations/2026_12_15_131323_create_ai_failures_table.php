<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan `.226` (dinero-3 = ia-2; dueño, 14/12/2026: si la IA falla, las entregas siguen frenadas pero «Tu día» lo avisa): cada
 * llamada a OpenAI que vuelve con error o sin conexión, de cualquier parte del sistema (Ai\AiHealth la anota). Solo el mensaje
 * de error de OpenAI, nunca lo que se le mandó. Solo agrega esta tabla: al volver atrás el código, se queda.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_failures')) {
            return;
        }
        Schema::create('ai_failures', function (Blueprint $table) {
            $table->id();
            $table->string('area', 40);                          // «comprobantes», «análisis de campañas», «reportes»…
            $table->string('place', 60);                         // el nombre del formato, 'asistente', 'voz', 'ayuda' u 'otra'
            $table->unsignedSmallInteger('status')->nullable();  // null = sin conexión
            $table->string('message', 300)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_failures');
    }
};
