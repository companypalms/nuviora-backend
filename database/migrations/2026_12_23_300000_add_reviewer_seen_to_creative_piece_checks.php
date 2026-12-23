<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lo que vio el líder de cada archivo antes de aprobarlo o devolverlo (dueño, 22/12/2026, paso 9 de PLAN-CALIDAD-DE-CREATIVOS). Solo agrega. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('creative_piece_checks', 'reviewer_seen_pct')) {
            Schema::table('creative_piece_checks', function (Blueprint $table) {
                $table->unsignedTinyInteger('reviewer_seen_pct')->nullable();
                $table->timestamp('reviewer_seen_at')->nullable();
                $table->boolean('reviewer_seen_by_hand')->default(false);
            });
        }
    }

    public function down(): void
    {
        Schema::table('creative_piece_checks', fn (Blueprint $table) => $table->dropColumn(['reviewer_seen_pct', 'reviewer_seen_at', 'reviewer_seen_by_hand']));
    }
};
