<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El formato que se pidió en cada pieza, aparte del que se entregó ('style' lo cambia la entrega desde la `.133`). Solo agrega.
 * A las piezas que todavía nadie entregó se les copia: su 'style' sigue siendo el que se pidió. En las ya entregadas no se sabe
 * qué se había pedido y queda vacío («en otro formato»).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('creative_batch_pieces', 'asked_style')) {
            Schema::table('creative_batch_pieces', function (Blueprint $table) {
                $table->string('asked_style', 30)->nullable()->after('style');
            });
        }
        DB::table('creative_batch_pieces')->whereNull('asked_style')->whereNotNull('style')->whereNull('file_id')->whereNull('link')
            ->whereNotIn('creative_batch_id', DB::table('creative_batch_deliveries')->select('creative_batch_id'))
            ->update(['asked_style' => DB::raw('style')]);
    }

    public function down(): void
    {
        Schema::table('creative_batch_pieces', fn (Blueprint $table) => $table->dropColumn('asked_style'));
    }
};
