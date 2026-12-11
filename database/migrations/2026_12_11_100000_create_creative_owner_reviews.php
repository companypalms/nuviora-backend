<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `.219` (dueño, 11/12/2026: "necesito poder revisar todos los creativos que hacen mis editores para que yo publique… si yo
 * por casualidad no lo reviso, pues no pasa absolutamente nada… si lo reviso y no lo apruebo, se le tiene que reenviar otra
 * vez al editor líder con la corrección"): cada batch que llega a la banca queda «por revisar» para el dueño, y lo que él
 * opina queda guardado pieza por pieza (motivos, nota, segundos marcados y nota de voz, cada nota con para quién es).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('creative_batches', function (Blueprint $table) {
            // null: de antes (o el dueño ya lo había visto); pending: llegó a la banca y el dueño no lo revisó; approved; returned
            $table->string('owner_review', 12)->nullable()->index()->after('sent_back_editor_id');
            $table->timestamp('owner_review_at')->nullable()->after('owner_review');
        });

        Schema::create('creative_owner_reviews', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('creative_batch_id')->index();
            $table->unsignedSmallInteger('version')->nullable();      // la entrega que vio (V01 = 1); null en un batch cargado sin entrega
            $table->string('verdict', 10);                            // approved o returned
            // Por pieza: piece_id, code, verdict (ok|change), reasons[], note, note_for, marks [{from, to}], voice_file_id, voice_for
            $table->json('pieces');
            $table->text('note')->nullable();                         // lo general
            $table->string('note_for', 8)->nullable();                // both, leader o editor
            $table->unsignedBigInteger('voice_file_id')->nullable();
            $table->string('voice_for', 8)->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('creative_owner_reviews');
        Schema::table('creative_batches', function (Blueprint $table) {
            $table->dropColumn(['owner_review', 'owner_review_at']);
        });
    }
};
