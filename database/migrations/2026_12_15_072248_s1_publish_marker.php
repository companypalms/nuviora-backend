<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Revisión de la S1 (15/12/2026, B2 de la trampa y 1 de regresiones): guarda cuándo se publicó la S1
 * (Inventory\CustodyCases::SETTING_SINCE). Lo que salió con el motorizado antes de publicarla no estaba bajo sus reglas: su
 * plazo se cuenta desde que se abre su tarjeta «Por confirmar» o «Por devolver», no desde la salida. Si no, el primer día todas
 * las novedades y los reprogramados de antes nacerían vencidos (barra roja, recordatorios cada hora y «Tu día» del dueño) por
 * piezas que casi seguro están en el estante.
 *
 * Solo agrega una fila en «settings» (no toca tablas ni columnas). Si ya existe, no la cambia. Volver atrás la borra.
 */
return new class extends Migration
{
    private const KEY = 'custody.holds_since';

    public function up(): void
    {
        if (!Schema::hasTable('settings') || DB::table('settings')->where('key', self::KEY)->exists()) {
            return;
        }
        DB::table('settings')->insert(['key' => self::KEY, 'value' => now()->format('Y-m-d H:i:s'), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        if (Schema::hasTable('settings')) {
            DB::table('settings')->where('key', self::KEY)->delete();
        }
    }
};
