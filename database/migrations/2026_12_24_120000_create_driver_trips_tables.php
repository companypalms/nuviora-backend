<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * .295 (dueño, 23/12/2026: «Sí, apruebo la ficha», guias/trabajo/FICHA-CHOFER.md): el rol «Chofer» y sus viajes entre ciudades.
 * Un viaje junta los traslados que ya pueden salir, en el orden de la ruta. Cada parada guarda lo que el chofer recogió, lo que
 * entregó y lo que contestó la agencia que entrega. Solo agrega: un rol, cuatro tablas y columnas que pueden ir vacías.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('roles')->insertOrIgnore(['description' => 'Chofer', 'created_at' => now(), 'updated_at' => now()]);

        Schema::create('driver_trips', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('driver_id')->index();
            $table->unsignedBigInteger('route_id')->nullable();
            $table->date('trip_date')->index();
            $table->string('status', 12)->default('planned')->index();   // planned, active, done, cancelled
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('driver_trip_stops', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trip_id')->index();
            $table->unsignedSmallInteger('position');                    // el orden de la ruta, ida y vuelta
            $table->unsignedBigInteger('warehouse_id')->index();
            $table->timestamp('arrived_at')->nullable();
            $table->timestamp('recounted_at')->nullable();               // «Ya contamos» otra vez, juntos
            $table->timestamp('acked_at')->nullable();                   // terminó de entregar en esta parada
            $table->timestamp('claimed_at')->nullable();                 // siguió sin que el sistema viera la firma de la agencia
            $table->timestamp('done_at')->nullable();
            // La pregunta a la agencia que entrega: «El chofer dice que se llevó… ¿Es así?»
            $table->timestamp('asked_at')->nullable()->index();
            $table->string('answer', 3)->nullable();                     // yes, no (vacío: no contestó)
            $table->timestamp('answered_at')->nullable();
            $table->unsignedBigInteger('answered_by')->nullable();
            $table->json('answer_counts')->nullable();                   // «producto|talla» => las que dice que entregó
            $table->timestamps();
        });

        Schema::create('driver_trip_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trip_id')->index();
            $table->unsignedBigInteger('transfer_id')->index();
            $table->unsignedBigInteger('transfer_line_id')->nullable();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->unsignedBigInteger('pickup_stop_id')->index();
            $table->unsignedBigInteger('drop_stop_id')->index();
            $table->unsignedInteger('planned');                          // lo que decía el plan
            $table->unsignedInteger('taken')->nullable();                // lo que el chofer dice que le dieron
            $table->timestamp('left_at')->nullable();                    // «Sí, me las llevo»
            $table->timestamp('handed_at')->nullable();                  // «Ya se lo di»
            $table->timestamps();
        });

        Schema::create('driver_trip_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trip_id')->index();
            $table->unsignedBigInteger('stop_id')->nullable();
            $table->string('action', 20);
            $table->string('item', 40)->nullable();                      // «producto|talla»
            $table->unsignedInteger('quantity')->nullable();
            $table->string('client_key', 60)->nullable()->unique();      // el mismo toque mandado dos veces cuenta una
            $table->unsignedBigInteger('user_id')->nullable();
            $table->boolean('on_behalf')->default(false);                // lo hizo el dueño por el chofer
            $table->string('reason', 500)->nullable();
            $table->json('data')->nullable();
            $table->timestamp('at')->nullable();                         // cuándo lo tocó (sin internet, antes de llegar aquí)
            $table->timestamp('undone_at')->nullable();
            $table->timestamps();
        });

        Schema::table('inventory_transfers', function (Blueprint $table) {
            $table->unsignedBigInteger('driver_trip_id')->nullable()->index();
            $table->json('first_count')->nullable();                     // el primer conteo de la agencia, cuando no dio igual
            $table->timestamp('first_count_at')->nullable();
        });
        Schema::table('custody_cases', function (Blueprint $table) {
            $table->unsignedBigInteger('driver_id')->nullable()->index(); // lo que falta y lo llevaba el chofer
        });
    }

    public function down(): void
    {
        Schema::table('custody_cases', function (Blueprint $table) {
            $table->dropIndex(['driver_id']);
            $table->dropColumn('driver_id');
        });
        Schema::table('inventory_transfers', function (Blueprint $table) {
            $table->dropIndex(['driver_trip_id']);
            $table->dropColumn(['driver_trip_id', 'first_count', 'first_count_at']);
        });
        foreach (['driver_trip_events', 'driver_trip_lines', 'driver_trip_stops', 'driver_trips'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
