<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;

/**
 * CLIENTE: si una tabla o una columna ya existe, preguntado una sola vez por cada arranque del sistema (cada pedido web, cada
 * comando, cada prueba). Sirve para que el código nuevo no se rompa si llega al servidor antes que su migración, como en la
 * `.225`, sin preguntarle a la base en cada cambio de estado de un pedido.
 * Revisión: el «sí existe» se guarda para siempre; el «no existe», solo un minuto. Un proceso que vive mucho (el trabajador
 * de las colas) arrancado antes de la migración se entera solo, sin reiniciarlo.
 */
final class SchemaCheck
{
    private const MISSING_SECONDS = 60;

    public static function hasTable(string $table): bool
    {
        return self::remember("schema-check:{$table}", fn () => Schema::hasTable($table));
    }

    public static function hasColumn(string $table, string $column): bool
    {
        return self::remember("schema-check:{$table}.{$column}", fn () => Schema::hasTable($table) && Schema::hasColumn($table, $column));
    }

    private static function remember(string $key, callable $check): bool
    {
        $app = app();
        // true, o el momento (timestamp) en que se vio que no estaba
        $known = $app->bound($key) ? $app->make($key) : null;
        if ($known === true || (is_int($known) && now()->getTimestamp() - $known < self::MISSING_SECONDS)) {
            return $known === true;
        }
        try {
            $exists = (bool) $check();
        } catch (\Throwable) {
            return false; // sin base de datos: no se guarda, se vuelve a preguntar
        }
        $app->instance($key, $exists ?: now()->getTimestamp());

        return $exists;
    }
}
