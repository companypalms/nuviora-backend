<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que se decidió de cada aviso y la «Muestra del día» (dueño, 22/12/2026, paso 7 de PLAN-CALIDAD-DE-CREATIVOS). Solo agrega.
 * verdict: keep (se queda así), fix (que lo corrija) o ai_wrong (la IA se equivocó).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('creative_piece_alerts', 'verdict')) {
            Schema::table('creative_piece_alerts', function (Blueprint $table) {
                $table->string('verdict', 10)->nullable();
                $table->unsignedBigInteger('verdict_by')->nullable();
                $table->timestamp('verdict_at')->nullable();
            });
        }
        if (!Schema::hasColumn('creative_batches', 'sample_on')) {
            Schema::table('creative_batches', fn (Blueprint $table) => $table->date('sample_on')->nullable());
        }
    }

    public function down(): void
    {
        Schema::table('creative_piece_alerts', fn (Blueprint $table) => $table->dropColumn(['verdict', 'verdict_by', 'verdict_at']));
        Schema::table('creative_batches', fn (Blueprint $table) => $table->dropColumn('sample_on'));
    }
};
