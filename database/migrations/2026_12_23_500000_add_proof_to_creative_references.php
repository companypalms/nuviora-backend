<?php

use App\Services\Meta\Queue\ReferenceLibrary;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Por qué se dice que una referencia es ganadora (dueño, 22/12/2026, paso 11 de PLAN-CALIDAD-DE-CREATIVOS): lo que vio quien la eligió
 * y si el líder lo comprobó. Y los links de la Biblioteca de anuncios se comparan por el número del anuncio. Solo agrega columnas.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('creative_references', 'proof_at')) {
            Schema::table('creative_references', function (Blueprint $table) {
                $table->string('origin', 12)->nullable();
                $table->date('started_on')->nullable();
                $table->unsignedInteger('copies')->nullable();
                $table->unsignedBigInteger('views')->nullable();
                $table->string('proof_reason', 300)->nullable();
                $table->unsignedBigInteger('proof_by')->nullable();
                $table->timestamp('proof_at')->nullable();
                $table->string('verified', 5)->nullable(); // yes, no, dead
                $table->unsignedBigInteger('verified_by')->nullable();
                $table->timestamp('verified_at')->nullable();
            });
        }
        foreach (DB::table('creative_references')->where('link', 'like', '%/ads/library%')->get(['id', 'link', 'link_key']) as $r) {
            $key = ReferenceLibrary::linkKey((string) $r->link);
            if ($key !== $r->link_key) {
                DB::table('creative_references')->where('id', $r->id)->update(['link_key' => $key]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('creative_references', fn (Blueprint $table) => $table->dropColumn(['origin', 'started_on', 'copies', 'views', 'proof_reason', 'proof_by', 'proof_at', 'verified', 'verified_by', 'verified_at']));
    }
};
