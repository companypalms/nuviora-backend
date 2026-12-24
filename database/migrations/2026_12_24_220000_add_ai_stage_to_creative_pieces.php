<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La IA dice si cada archivo es TOFU, MOFU o BOFU (dueño, 24/12/2026): lo que vio en ese archivo, lo que contestó el líder, y de qué
 * archivo salió la alarma de la pieza. Solo agrega.
 */
return new class extends Migration
{
    public function up(): void
    {
        $add = function (string $table, string $column, callable $how) {
            if (Schema::hasTable($table) && !Schema::hasColumn($table, $column)) {
                Schema::table($table, $how);
            }
        };
        $checks = 'creative_piece_checks';
        $add($checks, 'ai_stage', fn (Blueprint $t) => $t->string('ai_stage', 8)->nullable()); // tofu, mofu o bofu; null: no está segura o no lo miró
        $add($checks, 'ai_stage_data', fn (Blueprint $t) => $t->json('ai_stage_data')->nullable()); // en qué segundos y qué vio
        $add($checks, 'ai_stage_answer', fn (Blueprint $t) => $t->string('ai_stage_answer', 8)->nullable()); // yes, no o wrong: lo que dijo el líder de una BOFU
        $add($checks, 'ai_stage_by', fn (Blueprint $t) => $t->unsignedBigInteger('ai_stage_by')->nullable());
        $add($checks, 'ai_stage_at', fn (Blueprint $t) => $t->timestamp('ai_stage_at')->nullable());
        // La última: con ella se sabe que están todas
        $add('creative_batch_pieces', 'bofu_check_id', fn (Blueprint $t) => $t->unsignedBigInteger('bofu_check_id')->nullable()); // la alarma salió de la IA, de este archivo
    }

    public function down(): void
    {
        // Volver atrás el código no necesita quitarlas
    }
};
