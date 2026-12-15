<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * pedidos-8 «Reabrir jornada» (dueño, 14/12/2026: «aviso antes de cerrar con cuántos vuelven a «Nuevo» y cuántos se cancelan
 * + botón «Reabrir jornada» solo Admin»). El día de cada tienda guarda:
 * - roster_at_close: las vendedoras que estaban activas en el roster al cerrar (para volver a prenderlas al reabrir);
 * - reopened_at y reopened_by: cuándo y quién reabrió la jornada después de cerrarla (la última vez).
 *
 * Solo agrega columnas vacías: no toca datos. No trae interruptor: reabrir solo pasa cuando el Admin toca el botón, así que
 * funciona desde que se publica sin que nadie prenda nada. Cada columna se revisa antes, para que se pueda correr dos veces y
 * en las pruebas (sqlite) que arman solo algunas tablas. Al volver atrás el código, las columnas se pueden quedar.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('business_days')) {
            return;
        }
        if (!Schema::hasColumn('business_days', 'roster_at_close')) {
            Schema::table('business_days', fn (Blueprint $t) => $t->json('roster_at_close')->nullable());   // ids de las vendedoras activas al cerrar
        }
        if (!Schema::hasColumn('business_days', 'reopened_at')) {
            Schema::table('business_days', fn (Blueprint $t) => $t->timestamp('reopened_at')->nullable());   // la última vez que se reabrió
        }
        if (!Schema::hasColumn('business_days', 'reopened_by')) {
            Schema::table('business_days', fn (Blueprint $t) => $t->unsignedBigInteger('reopened_by')->nullable()); // quién la reabrió (el Admin)
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('business_days')) {
            return;
        }
        foreach (['roster_at_close', 'reopened_at', 'reopened_by'] as $column) {
            if (Schema::hasColumn('business_days', $column)) {
                Schema::table('business_days', fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
