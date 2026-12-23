<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** La última mirada del editor: cuánto vio de su video y dónde empieza cada parte (dueño, 22/12/2026, paso 10 de PLAN-CALIDAD-DE-CREATIVOS). Solo agrega. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('creative_piece_checks', 'aida')) {
            Schema::table('creative_piece_checks', function (Blueprint $table) {
                $table->json('aida')->nullable();
                $table->unsignedTinyInteger('seen_pct')->nullable();
                $table->boolean('seen_by_hand')->default(false);
            });
        }
    }

    public function down(): void
    {
        Schema::table('creative_piece_checks', fn (Blueprint $table) => $table->dropColumn(['aida', 'seen_pct', 'seen_by_hand']));
    }
};
