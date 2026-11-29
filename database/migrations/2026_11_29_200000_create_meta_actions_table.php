<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `.190` (dueño, 2026-11-29: "que los análisis de meta me den un botón para aprobar, y si apruebo, entonces directamente
 * modifica en meta"): cada cambio que el dueño aprobó y el sistema hizo en Meta (por ahora, el presupuesto de una
 * campaña): de cuánto a cuánto, quién lo aprobó y cómo terminó. Una sola vez por misión: un doble clic no lo hace dos veces.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meta_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meta_analysis_id')->nullable()->constrained('meta_analyses')->nullOnDelete(); // la misión que lo pidió
            $table->string('mission_key', 120);
            $table->string('kind', 16);                                    // scale, decrease, step_down, undo_raise
            $table->string('campaign_meta_id', 32)->index();
            $table->foreignId('meta_ad_account_id')->nullable()->constrained()->nullOnDelete();
            $table->json('before')->nullable();                            // {"budget": 40.0} lo que había en Meta
            $table->json('after')->nullable();                             // {"budget": 48.0} lo que se pidió
            $table->string('status', 12)->default('running');              // running, done, failed, unknown
            $table->text('error')->nullable();
            $table->boolean('simulated')->default(false);                  // con el Meta simulado (solo en esta PC)
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->unique(['meta_analysis_id', 'mission_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meta_actions');
    }
};
