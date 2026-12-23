<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cómo aprende el editor (dueño, 22/12/2026, pasos 13 y 14 de PLAN-CALIDAD-DE-CREATIVOS): los ejemplos «Así sí» y «Así no» de cada punto,
 * las veces que a alguien se le repitió el mismo punto, y si una pieza llevó la lista corta. Solo agrega.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('creative_point_examples')) {
            Schema::create('creative_point_examples', function (Blueprint $table) {
                $table->id();
                $table->string('point', 30);
                $table->string('kind', 10); // video o image
                $table->string('side', 10); // good o bad
                $table->unsignedBigInteger('stored_file_id');
                $table->decimal('from_s', 8, 1)->nullable();
                $table->decimal('to_s', 8, 1)->nullable();
                $table->string('caption', 160)->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('approved_at')->nullable(); // vacío: lo propuso el líder y espera al dueño
                $table->timestamp('archived_at')->nullable();
                $table->timestamps();
                $table->index(['point', 'kind', 'side']);
            });
        }
        if (!Schema::hasTable('creative_point_lessons')) {
            Schema::create('creative_point_lessons', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->index();
                $table->string('point', 30);
                $table->string('kind', 10);
                $table->unsignedSmallInteger('times')->default(0); // en cuántas piezas
                $table->timestamp('asked_at');
                $table->timestamp('passed_at')->nullable(); // «Listo, lo cuido»
                $table->timestamp('talked_at')->nullable(); // el líder: «Ya hablé»
                $table->unsignedBigInteger('talked_by')->nullable();
                $table->timestamps();
            });
        }
        if (Schema::hasTable('creative_piece_checks') && !Schema::hasColumn('creative_piece_checks', 'short')) {
            Schema::table('creative_piece_checks', fn (Blueprint $table) => $table->boolean('short')->default(false));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('creative_point_examples');
        Schema::dropIfExists('creative_point_lessons');
        Schema::table('creative_piece_checks', fn (Blueprint $table) => $table->dropColumn('short'));
    }
};
