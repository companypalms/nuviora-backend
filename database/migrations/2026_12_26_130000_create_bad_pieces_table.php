<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La mercancía mala (dueño, 24/12/2026; guias/trabajo/FICHA-MERCANCIA-MALA.md): una fila por cada pieza en revisión que espera en
 * una agencia, lo que dijo la agencia, lo que dijo el chofer y dónde está. Y el sitio «Piezas malas», que no es la bodega de
 * nadie: está apagado y sin usuario, como «En tránsito», así que nunca recibe pedidos. Solo agrega.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bad_pieces', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('warehouse_id')->index();          // la bodega de la agencia donde apareció
            $table->unsignedBigInteger('agency_id')->nullable()->index();
            $table->unsignedBigInteger('product_id');                      // 0: una bolsa con cosas que no están en el inventario
            $table->string('note', 300)->nullable();                      // qué hay en esa bolsa
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->unsignedBigInteger('custody_case_id')->nullable()->index();
            $table->string('state', 12)->default('waiting')->index();     // waiting, asking, carried, delivered, owner, closed
            $table->string('agency_said', 4)->nullable();                 // good, bad (vacío: ya estaba en revisión por otra razón)
            $table->string('driver_said', 8)->nullable();                 // bad, good, missing
            $table->timestamp('handled_at')->nullable();                  // «Ya está» / «Ya la devolví» / «No me la dieron»
            $table->unsignedBigInteger('driver_id')->nullable()->index();
            $table->unsignedBigInteger('trip_id')->nullable()->index();
            $table->unsignedBigInteger('stop_id')->nullable()->index();
            $table->string('driver_photo')->nullable();
            $table->timestamp('delivered_at')->nullable()->index();
            $table->string('outcome', 12)->nullable();                    // agreed, discarded, sold, lost, charged, driver, resolved
            $table->unsignedBigInteger('transfer_id')->nullable()->index(); // la que estaba buena y va para una agencia
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 300)->nullable();
            $table->timestamp('waiting_since')->nullable();
            // El acuerdo (dueño, 24/12/2026: «los dos tienen que marcar que está buena»): lo que contesta la agencia y por qué
            $table->string('driver_why', 300)->nullable();
            $table->timestamp('asked_at')->nullable();
            $table->string('agency_answer', 3)->nullable();               // yes, no
            $table->string('agency_why', 300)->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->unsignedBigInteger('answered_by')->nullable();
            $table->timestamp('left_at')->nullable();                     // el chofer siguió su camino
            $table->unsignedTinyInteger('missed')->default(0);            // cuántas veces no se la dieron
            $table->timestamps();
        });
        Schema::table('driver_trip_stops', function (Blueprint $table) {
            $table->timestamp('bad_asked_at')->nullable();                // «Ya las tengo»
            $table->unsignedInteger('bad_left')->nullable();              // cuántas dejó en «Piezas malas»
            $table->string('bad_photo')->nullable();
        });
        if (!DB::table('warehouses')->where('code', 'BAD_PIECES')->exists()) {
            $type = DB::table('warehouses')->where('code', 'TRANSIT')->value('warehouse_type_id') ?? DB::table('warehouse_types')->min('id');
            DB::table('warehouses')->insert(['warehouse_type_id' => $type, 'code' => 'BAD_PIECES', 'name' => 'Piezas malas', 'is_active' => false,
                'is_main' => false, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::table('driver_trip_stops', fn (Blueprint $table) => $table->dropColumn(['bad_asked_at', 'bad_left', 'bad_photo']));
        Schema::dropIfExists('bad_pieces');
        // El sitio «Piezas malas» se queda: puede tener movimientos
    }
};
