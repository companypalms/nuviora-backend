<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Las encomiendas salen en dos viajes al día, uno a MRW y otro a Zoom (dueño, 30/12/2026; FICHA-ENCOMIENDAS-DOS-VIAJES, paso 1).
 * - courier_trips: cada viaje que salió, y los viajes extra que permite el Admin (extra 1, 2…; 0 = el del día).
 * - agency_trips.courier_company y courier_extra: a cuál de esos viajes pertenece la carrera de cada pedido.
 * Solo agrega: las carreras de antes quedan sin empresa y siguen como siempre.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('courier_trips')) {
            Schema::create('courier_trips', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('agency_id');
                $t->date('trip_date');
                $t->string('company', 20);
                $t->unsignedSmallInteger('extra')->default(0);
                $t->unsignedBigInteger('allowed_by')->nullable(); // el Admin que permitió el viaje extra
                $t->string('rider_name', 80)->nullable();
                $t->unsignedBigInteger('agency_rider_id')->nullable();
                $t->timestamp('left_at')->nullable();
                $t->unsignedBigInteger('left_by')->nullable();
                $t->json('order_ids')->nullable(); // los pedidos que salieron en él
                $t->timestamps();
                $t->unique(['agency_id', 'trip_date', 'company', 'extra'], 'courier_trips_one');
            });
        }
        foreach (['courier_company' => fn (Blueprint $t) => $t->string('courier_company', 20)->nullable(),
            'courier_extra' => fn (Blueprint $t) => $t->unsignedSmallInteger('courier_extra')->default(0)] as $column => $add) {
            if (!Schema::hasColumn('agency_trips', $column)) {
                Schema::table('agency_trips', $add);
            }
        }
    }

    public function down(): void
    {
        foreach (['courier_company', 'courier_extra'] as $column) {
            if (Schema::hasColumn('agency_trips', $column)) {
                Schema::table('agency_trips', fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
        Schema::dropIfExists('courier_trips');
    }
};
