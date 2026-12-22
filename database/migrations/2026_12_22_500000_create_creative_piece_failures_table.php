<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que no cumplió una pieza devuelta (dueño, 22/12/2026, paso 5 de PLAN-CALIDAD-DE-CREATIVOS; creativos-11): una fila por cada
 * punto que tocó quien revisó. El comentario de la entrega se sigue guardando escrito. Solo agrega.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('creative_piece_failures')) {
            return;
        }
        Schema::create('creative_piece_failures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('creative_batch_id')->constrained('creative_batches')->cascadeOnDelete();
            $table->foreignId('creative_batch_piece_id')->constrained('creative_batch_pieces')->cascadeOnDelete();
            $table->foreignId('delivery_id')->constrained('creative_batch_deliveries')->cascadeOnDelete();
            $table->foreignId('check_id')->nullable()->constrained('creative_piece_checks')->nullOnDelete();
            $table->foreignId('editor_id')->nullable()->constrained('users')->nullOnDelete(); // quién hizo ese archivo
            $table->string('kind', 10); // video, image
            $table->string('point', 20); // el punto de la checklist (PieceCatalog), u «otra»
            $table->string('ask', 30); // la frase que tocó
            $table->string('text', 255); // esa frase, como la leyó el editor
            $table->string('by', 10); // leader, owner
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('said', 10)->nullable(); // lo que había dicho el editor de ese punto: ok, note
            $table->text('note')->nullable();
            $table->json('marks')->nullable(); // [{from, to}], en segundos
            $table->timestamps();
            $table->index(['editor_id', 'point']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('creative_piece_failures');
    }
};
