<?php

namespace App\Services\Meta\Queue;

use Illuminate\Support\Facades\Schema;

/**
 * ¿Ya existe esa tabla o esa columna? Se pregunta una sola vez por petición: las pantallas de los encargos lo consultaban por cada
 * pieza. Solo se recuerda el «sí»: si la migración corre justo entonces, se nota enseguida.
 */
final class SchemaMemo
{
    /** @var array<string, true> */
    private array $known = [];

    public static function has(string $table, ?string $column = null): bool
    {
        $me = app(self::class);
        $key = "{$table}.{$column}";
        if (isset($me->known[$key])) {
            return true;
        }
        $has = $column === null ? Schema::hasTable($table) : Schema::hasColumn($table, $column);
        if ($has) {
            $me->known[$key] = true;
        }

        return $has;
    }
}
