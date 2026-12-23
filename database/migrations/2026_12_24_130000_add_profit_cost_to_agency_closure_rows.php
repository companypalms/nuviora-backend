<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El cierre aprobado con «Otro monto…» (dueño, 23/12/2026, FICHA-CINCO-ARREGLOS-DE-DINERO, versión C): lo que cada fila cuenta en la
 * ganancia (Closures\ClosureShares). Vacía = lo aprobado en la fila, como siempre. Solo agrega, y se puede correr dos veces.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('agency_closure_rows', 'profit_cost')) {
            Schema::table('agency_closure_rows', fn (Blueprint $t) => $t->decimal('profit_cost', 10, 2)->nullable());
        }
    }

    public function down(): void
    {
        Schema::table('agency_closure_rows', fn (Blueprint $t) => $t->dropColumn('profit_cost'));
    }
};
