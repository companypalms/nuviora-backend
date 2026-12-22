<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que el editor sube y elige queda guardado aunque cierre la ventana antes de entregar (paso 2 de
 * PLAN-CALIDAD-DE-CREATIVOS). Una fila por cada archivo de una pieza: sin 'delivered_at' es un borrador, y solo lo ve quien
 * tiene el encargo; con fecha, es lo que se entregó. Solo agrega.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('creative_piece_checks')) {
            return;
        }
        Schema::create('creative_piece_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('creative_batch_piece_id')->constrained('creative_batch_pieces')->cascadeOnDelete();
            $table->foreignId('stored_file_id')->nullable()->unique()->constrained('stored_files')->nullOnDelete(); // vacío: con Drive, o si todavía no subió nada
            $table->string('link', 1000)->nullable();
            $table->unsignedSmallInteger('version');
            $table->foreignId('editor_id')->nullable()->constrained('users')->nullOnDelete(); // quién lo hizo
            $table->string('kind', 10)->nullable(); // video, image
            $table->json('answers')->nullable(); // lo que eligió: el formato, de dónde salió, la nota
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();
            $table->index(['creative_batch_piece_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('creative_piece_checks');
    }
};
