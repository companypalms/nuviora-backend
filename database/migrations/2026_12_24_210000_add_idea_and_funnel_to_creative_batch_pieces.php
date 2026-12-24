<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que se le pregunta al editor de cada pieza (dueño, 24/12/2026): «Una idea distinta» con su porqué y sus otras referencias (la
 * primera sigue en source_reference_id), y si es TOFU, MOFU o BOFU, con lo que dijo el líder de una BOFU. Solo agrega.
 */
return new class extends Migration
{
    private const TABLE = 'creative_batch_pieces';

    public function up(): void
    {
        $add = function (string $column, callable $how) {
            if (!Schema::hasColumn(self::TABLE, $column)) {
                Schema::table(self::TABLE, $how);
            }
        };
        $add('idea_reference_ids', fn (Blueprint $t) => $t->json('idea_reference_ids')->nullable());
        $add('idea_why', fn (Blueprint $t) => $t->string('idea_why', 500)->nullable());
        $add('bofu_state', fn (Blueprint $t) => $t->string('bofu_state', 10)->nullable()->index()); // pending, accepted o rejected
        $add('bofu_by', fn (Blueprint $t) => $t->unsignedBigInteger('bofu_by')->nullable());
        $add('bofu_at', fn (Blueprint $t) => $t->timestamp('bofu_at')->nullable());
        $add('bofu_reason', fn (Blueprint $t) => $t->string('bofu_reason', 300)->nullable());
        $add('funnel', fn (Blueprint $t) => $t->string('funnel', 8)->nullable()); // tofu, mofu o bofu; la última: con ella se sabe que están todas
    }

    public function down(): void
    {
        // Volver atrás el código no necesita quitarlas
    }
};
