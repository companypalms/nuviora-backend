<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «Se le pasó al líder» (dueño, 22/12/2026, paso 6 de PLAN-CALIDAD-DE-CREATIVOS): el dueño devolvió algo que el líder había aprobado. Solo agrega. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('creative_piece_failures', 'leader_missed')) {
            Schema::table('creative_piece_failures', fn (Blueprint $table) => $table->boolean('leader_missed')->default(false));
        }
    }

    public function down(): void
    {
        Schema::table('creative_piece_failures', fn (Blueprint $table) => $table->dropColumn('leader_missed'));
    }
};
