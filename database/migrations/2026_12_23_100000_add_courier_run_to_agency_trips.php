<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La carrera conjunta de las encomiendas (dueño, 22/12/2026; FICHA-COSTOS-ENCOMIENDAS, paso 2): las que una agencia saca el mismo día
 * son una sola carrera. El viaje es agencia + trip_date + courier_run. Solo agrega: lo de antes queda en null y sigue como siempre.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['courier_run' => fn (Blueprint $t) => $t->unsignedSmallInteger('courier_run')->nullable(),       // 1 = el viaje del día
            'courier_run_usd' => fn (Blueprint $t) => $t->decimal('courier_run_usd', 10, 2)->nullable()] as $column => $add) { // el viaje ENTERO, igual en todas sus carreras
            if (!Schema::hasColumn('agency_trips', $column)) {
                Schema::table('agency_trips', $add);
            }
        }
    }

    public function down(): void
    {
        foreach (['courier_run', 'courier_run_usd'] as $column) {
            if (Schema::hasColumn('agency_trips', $column)) {
                Schema::table('agency_trips', fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
