<?php

namespace App\Services\Calendar\Interview;

use App\Services\Calendar\Rules\Advice;
use App\Services\Calendar\Rules\DayHours;

/**
 * «Tu entrevista de la mañana» (dueño, 24/12/2026). Lo que no decide la IA, en PHP puro: separar lo que escribió si ella no está,
 * qué falta preguntar, qué va hoy y en qué orden se acomodan las horas.
 *
 * Una tarea aquí es {id, title, minutes, mine, fixed, once, late, pay, waiting, stage, start, earliest, group, goal, why, when, venezuela, top}:
 * mine, algo que el dueño escribió (hoy o antes); fixed, lo del sistema y los pagos, que no se quitan ni se pasan de día.
 */
final class InterviewRules
{
    /** Suma a sus metas, no suma pero hay que hacerlo, y hoy no suma. */
    public const GROUPS = ['suma', 'debe', 'no'];

    public const WHEN = ['today', 'other', 'drop'];

    public const STEPS = ['metas', 'todo', 'top', 'falta', 'suma', 'dia'];

    public const MAX_TASKS = 15;

    public const MAX_GOALS = 3;

    /** Cinco minutos hablando son unas 4.500 letras. */
    public const MAX_SAID = 5000;

    /** Cuando nadie dijo cuánto toma. */
    public const MINUTES = 30;

    /** A esta hora empiezan a contestar en Venezuela. */
    public const OPENS = '08:00';

    /** Palabras de una tarea que suele necesitar la respuesta de alguien de allá. */
    private const PEOPLE = '/\b(editor|agencia|vendedor|motorizad|repartidor|chofer|operador|equipo|llamar|ll[aá]mal|preguntar|preg[uú]nta|hablar con|escribirle|contestar|responder|reuni[oó]n)/iu';

    /**
     * Lo que escribió, separado sin la IA: por renglones, comas y puntos.
     *
     * @return list<array{title: string, minutes: int, doubt: ?string, venezuela: bool, repeats: ?string}>
     */
    public static function split(string $said): array
    {
        $parts = preg_split('/[\r\n;]+|,\s+|\.(?=\s|$)/u', $said) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $title = self::title(preg_replace('/^\s*(?:[-•*]|\d+[.)])?\s*(?:y\s+)?/iu', '', $part));
            if ($title !== null && !isset($out[self::same($title)])) {
                $out[self::same($title)] = ['title' => $title, 'minutes' => self::MINUTES, 'doubt' => null, 'venezuela' => self::needsVenezuela($title), 'repeats' => null];
            }
        }

        return array_values($out);
    }

    /** Un título que se pueda guardar: en una línea, con mayúscula y sin punto al final (null: no sirve). */
    public static function title(?string $text): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) $text), " \t.,;:");
        if (mb_strlen($text) < 3) {
            return null;
        }

        return mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1, 139);
    }

    /** Para saber si dos títulos son la misma tarea: sin acentos, signos ni mayúsculas. */
    public static function same(string $title): string
    {
        $plain = strtr(mb_strtolower($title), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);

        return trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $plain));
    }

    public static function needsVenezuela(string $title): bool
    {
        return preg_match(self::PEOPLE, $title) === 1;
    }

    /**
     * Como mucho dos preguntas, por lo que más pesa: cuánto toma lo más importante si es nuevo, y lo que la IA no tuvo claro
     * (cuánto toma, o si alguien de Venezuela tiene que contestar).
     *
     * @param list<array> $new las tareas nuevas, con "doubt"
     * @return list<array{id: string, kind: string}>
     */
    public static function questions(array $new, ?string $top): array
    {
        $out = [];
        foreach ($new as $n) {
            if ($n['id'] === $top) {
                $out[] = ['id' => $n['id'], 'kind' => 'tiempo'];
            }
        }
        $doubts = array_filter($new, fn ($n) => $n['doubt'] !== null && !($n['id'] === $top && $n['doubt'] === 'tiempo'));
        usort($doubts, fn ($a, $b) => $b['minutes'] <=> $a['minutes']);
        foreach ($doubts as $n) {
            $out[] = ['id' => $n['id'], 'kind' => $n['doubt']];
        }

        return array_slice($out, 0, 2);
    }

    /** Qué se propone hacer con una tarea mientras él no diga otra cosa: solo lo suyo, sin hora ni dinero, se propone para otro día. */
    public static function when(array $task): string
    {
        $free = !$task['fixed'] && $task['once'] && !$task['late'] && $task['start'] === null && !$task['top'] && !Advice::aboutMoney($task['title']);

        return $task['group'] === 'no' && $free ? 'other' : 'today';
    }

    /**
     * El orden en que se acomodan: un pago atrasado, lo urgente, lo que eligió como lo más importante, lo que tiene dinero o
     * clientes esperando, lo que suma a sus metas y lo demás por su prioridad.
     */
    public static function ordered(array $tasks): array
    {
        $rank = fn (array $t) => match (true) {
            $t['late'] && $t['pay'] => 0,
            $t['stage'] === 'urgent' => 1,
            $t['top'] => 2,
            $t['pay'], $t['waiting'] => 3,
            $t['group'] === 'suma' => 4,
            $t['stage'] === 'alta' => 5,
            $t['stage'] === 'baja', $t['group'] === 'no' => 7,
            default => 6,
        };
        $rows = array_map(fn (array $t, int $n) => [$rank($t), $n, $t], $tasks, array_keys($tasks));
        usort($rows, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_column($rows, 2);
    }

    /**
     * Las horas de lo que va hoy, con las reglas de «Acomodar mi día». Las horas que ya puso no se mueven; lo que espera a Venezuela
     * no va antes de que allá abran, salvo que él la ponga ahí.
     *
     * @param list<array> $tasks las de hoy
     * @param list<array{0: int, 1: int}> $taken las horas en que ya está ocupado
     * @return array<string, ?int> id => minutos desde la medianoche (null: no cabe)
     */
    public static function hours(array $tasks, int $from, int $opens, array $taken = []): array
    {
        $cards = array_map(fn (array $t) => ['id' => $t['id'], 'title' => $t['title'], 'start' => $t['start'], 'minutes' => $t['minutes'], 'open' => true,
            'earliest' => $t['earliest'], 'after' => $t['venezuela'] ? $opens : null], self::ordered($tasks));
        $changes = DayHours::arrange($cards, $from, $taken)['changes'];

        return array_combine(array_column($cards, 'id'), array_map(fn (array $c) => array_key_exists($c['id'], $changes) ? $changes[$c['id']] : $c['start'], $cards));
    }

    /** La prioridad con que se guarda una nota nueva. */
    public static function priority(array $task): string
    {
        return match (true) {
            $task['top'], $task['group'] === 'suma' => 'alta',
            $task['group'] === 'no' => 'baja',
            default => 'normal',
        };
    }

    /** El porqué cuando la IA no dio uno. */
    public static function why(string $group, ?string $goal): string
    {
        return match ($group) {
            'suma' => $goal === null ? 'Tú dices que suma.' : "Suma a «{$goal}».",
            'no' => 'No acerca ninguna de tus metas este mes.',
            default => 'No acerca una meta, pero hay que hacerla.',
        };
    }
}
