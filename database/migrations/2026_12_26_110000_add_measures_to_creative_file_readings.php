<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Manda el ganador (dueño, 24/12/2026): lo que se midió de la referencia o del original, para no avisar lo que el ganador tiene igual. Solo agrega. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('creative_file_readings') && !Schema::hasColumn('creative_file_readings', 'measures')) {
            Schema::table('creative_file_readings', fn (Blueprint $t) => $t->json('measures')->nullable());
        }
    }

    public function down(): void
    {
        // Volver atrás el código no necesita quitarla
    }
};
