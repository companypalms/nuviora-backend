<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * De dónde salió el hook de cada pieza y el video original que se varía (dueño, 22/12/2026, paso 12 de PLAN-CALIDAD-DE-CREATIVOS): si no
 * está en el sistema, se sube una sola vez, o se dice por qué no aparece. Solo agrega.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('creative_batch_pieces', 'hook_reference_id')) {
            Schema::table('creative_batch_pieces', fn (Blueprint $table) => $table->unsignedBigInteger('hook_reference_id')->nullable()->index());
        }
        if (!Schema::hasColumn('creative_batches', 'original_missing_at')) {
            Schema::table('creative_batches', function (Blueprint $table) {
                $table->timestamp('original_missing_at')->nullable();
                $table->unsignedBigInteger('original_missing_by')->nullable();
                $table->string('original_missing_reason', 300)->nullable();
            });
        }
        if (!Schema::hasColumn('stored_files', 'meta_creative_id')) {
            Schema::table('stored_files', fn (Blueprint $table) => $table->unsignedBigInteger('meta_creative_id')->nullable()->index());
        }
    }

    public function down(): void
    {
        Schema::table('creative_batch_pieces', fn (Blueprint $table) => $table->dropColumn('hook_reference_id'));
        Schema::table('creative_batches', fn (Blueprint $table) => $table->dropColumn(['original_missing_at', 'original_missing_by', 'original_missing_reason']));
        Schema::table('stored_files', fn (Blueprint $table) => $table->dropColumn('meta_creative_id'));
    }
};
