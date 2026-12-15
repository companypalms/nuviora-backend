<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;

/**
 * CLIENTE: si una tabla o una columna ya existe, preguntado una sola vez por cada arranque del sistema (cada pedido web, cada
 * comando, cada prueba). Sirve para que el código nuevo no se rompa si llega al servidor antes que su migración, como en la
 * `.225`, sin preguntarle a la base en cada cambio de estado de un pedido.
 */
final class SchemaCheck
{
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
        if (!$app->bound($key)) {
            try {
                $app->instance($key, (bool) $check());
            } catch (\Throwable) {
                return false; // sin base de datos: no se guarda, se vuelve a preguntar
            }
        }

        return (bool) $app->make($key);
    }
}
