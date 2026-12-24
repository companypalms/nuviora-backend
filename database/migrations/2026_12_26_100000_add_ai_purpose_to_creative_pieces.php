<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La IA dice si cada creativo cumple lo que pedía su batch (dueño, 24/12/2026): lo que contestó y lo que dijo quien revisa. Y lo que ya se
 * leyó de cada video, para no pagarlo dos veces. Solo agrega.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('creative_file_readings')) {
            Schema::create('creative_file_readings', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('stored_file_id')->unique();
                $t->text('voice')->nullable(); // lo que dice la voz; vacío: no habla nadie; null: no se pasó a texto
                $t->json('reading')->nullable(); // lo que se ve, escena por escena
                $t->string('model', 60)->nullable();
                $t->timestamps();
            });
        }
        $add = function (string $column, callable $how) {
            if (Schema::hasTable('creative_piece_checks') && !Schema::hasColumn('creative_piece_checks', $column)) {
                Schema::table('creative_piece_checks', $how);
            }
        };
        $add('ai_purpose_status', fn (Blueprint $t) => $t->string('ai_purpose_status', 10)->nullable()); // pending, done, failed o skipped
        $add('ai_purpose', fn (Blueprint $t) => $t->string('ai_purpose', 8)->nullable()); // yes, no o unknown
        $add('ai_purpose_data', fn (Blueprint $t) => $t->json('ai_purpose_data')->nullable()); // punto por punto, y con qué se comparó
        $add('ai_purpose_usage', fn (Blueprint $t) => $t->json('ai_purpose_usage')->nullable()); // lo gastado
        $add('ai_purpose_at', fn (Blueprint $t) => $t->timestamp('ai_purpose_at')->nullable());
        $add('ai_purpose_answer', fn (Blueprint $t) => $t->string('ai_purpose_answer', 8)->nullable()); // hit o wrong: lo dice quien revisa
        $add('ai_purpose_answer_by', fn (Blueprint $t) => $t->unsignedBigInteger('ai_purpose_answer_by')->nullable());
        // La última: con ella se sabe que están todas
        $add('ai_purpose_answer_at', fn (Blueprint $t) => $t->timestamp('ai_purpose_answer_at')->nullable());
    }

    public function down(): void
    {
        // Volver atrás el código no necesita quitarlas
    }
};
