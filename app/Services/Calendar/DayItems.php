<?php

namespace App\Services\Calendar;

use App\Services\Calendar\Rules\Advice;
use App\Services\Calendar\Rules\DayGroups;

/** Lo que falta hoy, en el orden de «Tu día», como lo leen «Tu asistente» y la entrevista de la mañana. */
class DayItems
{
    /**
     * @param array $today lo que devolvió Calendar::today
     * @param ?string $chosen lo que eligió en su entrevista como lo más importante
     * @return list<array>
     */
    public static function open(array $today, ?string $chosen = null): array
    {
        $late = array_flip(array_map([self::class, 'idOf'], $today['overdue']));
        $all = collect(array_merge($today['overdue'], $today['items']))->keyBy(fn ($i) => self::idOf($i));
        $out = [];
        foreach ($today['plan'] as $stage) {
            foreach ($stage['items'] as $entry) {
                $id = self::idOf($entry);
                $i = $all[$id] ?? null;
                if ($i === null) {
                    continue;
                }
                $open = array_filter($i['children'] ?? [], [DayGroups::class, 'isOpen']);
                $out[] = [
                    'id' => $id,
                    'key' => $i['item_key'],
                    'due' => $i['due_date'],
                    'title' => $i['title'],
                    'start' => $i['start'] ?? null,
                    'minutes' => max(1, (int) $i['minutes']),
                    'earliest' => $i['earliest'] ?? null,
                    'after' => $i['after'] ?? null,
                    'venezuela' => (bool) ($i['venezuela'] ?? false),
                    'stage' => $stage['key'],
                    'late' => isset($late[$id]),
                    'pay' => $i['type'] === 'payment',
                    'note' => str_starts_with($i['item_key'], 'note:'),
                    'waiting' => array_filter([$i['item_key'], ...array_column($open, 'item_key')], fn ($k) => in_array(substr($k, 5), Advice::WAITING, true)) !== [],
                    'group' => $i['item_key'] === DayGroups::DECISIONS,
                    'once' => ($i['note_fields']['repeat'] ?? null) === 'none',
                    'later' => ($today['timers'][$id]['later_at'] ?? null) !== null,
                    'chosen' => $id === $chosen,
                    'date' => $i['date'],
                    'reason' => $entry['reason'],
                ];
            }
        }

        return $out;
    }

    /** «clave|día»: la misma que usa la pantalla (planKey). */
    public static function idOf(array $i): string
    {
        return $i['item_key'] . '|' . $i['due_date'];
    }
}
