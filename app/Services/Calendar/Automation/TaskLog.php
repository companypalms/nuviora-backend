<?php

namespace App\Services\Calendar\Automation;

use App\Models\CalendarTaskDay;
use App\Services\Calendar\Rules\DayGroups;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;

/**
 * Anota cada día qué tareas que se repiten salieron por hacer y cuáles quedaron resueltas («Qué automatizar»). Se llama cada
 * vez que se calcula lo de hoy (como mucho una vez por minuto); una tarea cuenta una vez por día aunque se abra cien veces.
 *
 * - Cuenta la que se vio pendiente y después quedó hecha, o se fue sola porque ya no hay nada por resolver (muchas se tildan
 *   así). La que nunca estuvo pendiente («No hay nada por aprobar») no cuenta: no quitó tiempo.
 * - Descartada no cuenta; «Deshacer» la vuelve a dejar sin hacer. Una nota de una sola vez no cuenta: no hay nada que automatizar.
 * - Lo que va dentro de una línea que junta varias se anota por separado.
 */
class TaskLog
{
    /** @param array<string, array{on: bool}> $rules los recordatorios encendidos */
    public function record(array $items, array $rules, CarbonImmutable $now): void
    {
        if (!Schema::hasTable('calendar_task_days')) {
            return; // el código nuevo antes de su migración
        }
        $today = $now->toDateString();
        $states = self::states($items);
        $rows = CalendarTaskDay::whereDate('date', $today)->get()->keyBy('item_key');

        $new = array_diff(array_keys(array_filter($states, fn ($s) => $s === 'open')), $rows->keys()->all());
        if ($new !== []) {
            CalendarTaskDay::insertOrIgnore(array_map(fn ($key) => ['item_key' => $key, 'date' => $today, 'created_at' => $now, 'updated_at' => $now], array_values($new)));
        }
        foreach ($rows as $key => $row) {
            $done = match ($states[$key] ?? 'gone') {
                'done' => true,
                // Ya no sale: se resolvió. Salvo una nota borrada o pasada de día, y un recordatorio apagado
                'gone' => str_starts_with($key, 'rule:') ? ($rules[substr($key, 5)]['on'] ?? false) : str_starts_with($key, 'expense:'),
                default => false,
            };
            if ($done !== ($row->closed_at !== null)) {
                $row->update(['closed_at' => $done ? $now : null]);
            }
        }
    }

    /**
     * Cómo está cada tarea suelta: 'open', 'done' o 'dismissed'. Si sale dos veces (la de hoy y una atrasada), manda la que falta.
     *
     * @return array<string, string>
     */
    public static function states(array $items): array
    {
        $out = [];
        $weight = ['dismissed' => 0, 'done' => 1, 'open' => 2];
        $put = function (string $key, string $state) use (&$out, $weight) {
            if (!isset($out[$key]) || $weight[$state] > $weight[$out[$key]]) {
                $out[$key] = $state;
            }
        };
        foreach ($items as $item) {
            if (($item['note_fields']['repeat'] ?? null) === 'none') {
                continue;
            }
            foreach ($item['children'] ?? [] as $child) {
                $put($child['item_key'], self::state($child));
            }
            if ($item['item_key'] !== DayGroups::DECISIONS) {
                $put($item['item_key'], ($item['own_done'] ?? false) && DayGroups::isOpen($item) ? 'done' : self::state($item));
            }
        }

        return $out;
    }

    private static function state(array $item): string
    {
        return DayGroups::isOpen($item) ? 'open' : ($item['status'] === 'dismissed' ? 'dismissed' : 'done');
    }
}
