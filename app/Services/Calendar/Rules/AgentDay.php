<?php

namespace App\Services\Calendar\Rules;

use Carbon\CarbonImmutable;

/**
 * La columna «La IA y el sistema» de «Tu día»: lo que está PROGRAMADO, no lo que ya pasó (Nuviora no recibe si terminó). Las
 * horas son las del negocio y se dicen en la del dueño (Portugal cambia de hora en verano; Venezuela no).
 *
 * Es una lista escrita a mano con las tareas programadas de Claude en la computadora del dueño: si cambia una allá, se cambia
 * aquí. La conciliación no tiene hora propia: sale al lado de la tarea «conciliación» cuando el dueño le pone hora.
 */
final class AgentDay
{
    /** Días: 1 = lunes … 7 = domingo. "asks": espera el «sí» del dueño. "short": lo que cabe en la cuadrícula del teléfono. */
    private const PLAN = [
        ['short' => 'Tendencias', 'title' => 'Lee las tendencias de China y Temu', 'at' => '05:00', 'minutes' => 60, 'days' => [1, 2, 3, 4, 5, 6, 7], 'asks' => false],
        ['short' => 'Productos', 'title' => 'Monta los productos elegidos', 'at' => '07:00', 'minutes' => 120, 'days' => [1, 2, 3, 4, 5, 6, 7], 'asks' => true],
        ['short' => 'Catálogos', 'title' => 'Pide los catálogos a los proveedores', 'at' => '09:00', 'minutes' => 60, 'days' => [1], 'asks' => true],
        ['short' => 'Catálogos', 'title' => 'Recoge los catálogos', 'at' => '13:00', 'minutes' => 45, 'days' => [1, 2], 'asks' => true],
        ['short' => 'Catálogos', 'title' => 'Recoge los catálogos', 'at' => '17:00', 'minutes' => 45, 'days' => [1, 2], 'asks' => true],
    ];

    /**
     * Lo programado de ese día entre las 7:00 y las 19:00 del dueño.
     *
     * @return list<array{title: string, short: string, start: int, minutes: int, asks: bool}>
     */
    public static function on(string $date, string $zone, ?int $reconciliation = null): array
    {
        $weekday = CarbonImmutable::parse($date)->dayOfWeekIso;
        $out = [];
        foreach (self::PLAN as $p) {
            if (in_array($weekday, $p['days'], true)) {
                $out[] = ['title' => $p['title'], 'short' => $p['short'], 'start' => DayHours::inZone($date, $p['at'], $zone), 'minutes' => $p['minutes'], 'asks' => $p['asks']];
            }
        }
        if ($reconciliation !== null) {
            $out[] = ['title' => 'Hace la conciliación cuando entras al banco', 'short' => 'Conciliación', 'start' => $reconciliation, 'minutes' => 45, 'asks' => true];
        }
        $out = array_values(array_filter($out, fn ($i) => $i['start'] < DayHours::END && $i['start'] + $i['minutes'] > DayHours::START));
        usort($out, fn ($a, $b) => $a['start'] <=> $b['start']);

        return $out;
    }
}
