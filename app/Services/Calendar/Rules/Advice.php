<?php

namespace App\Services\Calendar\Rules;

/**
 * Los consejos de «Tu asistente» (dueño, 24/12/2026: «que la IA también me dé recomendaciones como mi asistente de qué es lo más
 * importante, lo menos importante»). PHP puro: el orden y las horas los decide esto, a la vista y gratis; la IA solo escribe la
 * frase y el porqué de lo primero (AdviceWriter). Nada se mueve solo: cada consejo trae un botón.
 *
 * Cada cosa entra como la arma Advisor: {id, title, start: ?int, minutes, earliest: ?int, stage, late, pay, waiting, once, later,
 * date, reason}, en el orden de «Tu día», solo lo que falta. Las horas, en minutos desde la medianoche del dueño.
 */
final class Advice
{
    /** Desde cuántos minutos una tarea es «para hacer con calma». */
    public const LONG = 45;

    /** Cuántas notas se proponen pasar de una vez. */
    public const MAX_WAIT = 3;

    /** Los recordatorios con dinero o clientes esperando, en su línea o adentro de «Decisiones de hoy». */
    public const WAITING = ['approvals', 'refund_due', 'sin_stock_paid', 'cash_without_account', 'payment_accounts_off', 'shipping_fund', 'store_chat_callbacks',
        'nuevo_con_vendedora', 'inventory_street', 'store_down', 'abandoned_messages', 'trip_order'];

    /** Una nota que habla de dinero o de clientes nunca se propone para otro día. */
    private const MONEY = '/\b(pag|cobr|deud|deb[eo]|abon|reembols|devol|devuel|transfer|dep[oó]sit|banc|factur|n[oó]min|sueld|comisi|client|impuest|venc|alquil|pr[eé]stam)/iu';

    private const IDLE = ['piensa', 'pensar', 'hacer', 'haces', 'tienes', 'tener', 'todos', 'todas', 'cosas', 'siempre', 'nunca', 'quiero', 'quieres', 'puedes',
        'sobre', 'entre', 'desde', 'hasta', 'porque', 'cuando', 'donde', 'mucho', 'mucha', 'primero', 'antes', 'despues'];

    /** Las frases de cuando la IA está apagada o no contestó: una por día, en su turno. */
    public const MINDS = [
        'day' => [
            'Una cosa a la vez. Lo primero, bien hecho.',
            'No tienes que hacerlo todo: empieza por una y termínala.',
            'Lo que terminas pesa menos que lo que piensas.',
            'Haz lo importante mientras tienes la cabeza fresca.',
            'Si dudas por dónde empezar, empieza por lo primero de esta lista.',
            'Un rato sin interrupciones vale más que un día entero a medias.',
            'Cierra una antes de abrir otra.',
            'Lo que puede esperar, que espere. Lo de hoy, con calma.',
            'Descansar un momento también es parte del trabajo.',
            'Ve paso a paso: el día se ordena solo cuando avanzas.',
        ],
        'full' => [
            'No tienes que terminarlo todo hoy. Termina bien lo primero y pasa el resto sin culpa.',
            'Hoy hay más trabajo que horas. Elige lo que pesa y deja ir lo demás.',
            'Un día lleno se gana escogiendo, no corriendo.',
        ],
        'off' => [
            'Hoy se descansa. Lo demás te espera, y tú vuelves con la cabeza fresca.',
            'Hoy no se trabaja. Descansar también hace mejor tu negocio.',
            'Día libre. Suelta los pendientes: están anotados y no se pierden.',
        ],
    ];

    /**
     * Los consejos de ahora.
     *
     * @param list<array> $items
     * @param array{now: int, day_start: int, minutes_left: int, phrase: string, off: bool, day: int, taken?: list<array{0: int, 1: int}>} $on
     * @return array{off: bool, mind: string, first: ?array, calm: ?array, wait: list<string>, full: ?array, cross: ?array}
     */
    public static function build(array $items, array $on): array
    {
        $ranked = self::ranked($items, $on['now']);
        if ($on['off']) {
            // Domingo o feriado: solo un pago atrasado
            $late = $ranked !== [] && self::tier($ranked[0], $on['now']) === 0 ? $ranked[0] : null;

            return ['off' => true, 'mind' => self::mind('off', $on['day']), 'first' => $late ? self::first($late) : null, 'calm' => null, 'wait' => [], 'full' => null, 'cross' => null];
        }
        $first = $ranked[0] ?? null;
        $left = DayHours::free(max($on['day_start'], $on['now']), $on['taken'] ?? []);
        $full = $ranked !== [] && $on['minutes_left'] > $left;
        $calm = $first === null || $on['now'] >= DayHours::END ? null : self::calm($items, $ranked, $on);

        return [
            'off' => false,
            'mind' => self::mind($full ? 'full' : 'day', $on['day']),
            'first' => $first === null ? null : self::first($first),
            'calm' => $calm,
            'wait' => self::wait($ranked, $full, array_filter([$first['id'] ?? null, $calm['id'] ?? null])),
            'full' => $full ? ['work' => $on['minutes_left'], 'left' => $left] : null,
            'cross' => self::cross($items, $on['now']),
        ];
    }

    /**
     * De lo que más pesa a lo que menos: un pago atrasado; lo que tiene dinero o clientes esperando; lo atrasado; lo urgente; lo que eligió en su entrevista; y lo
     * demás en el orden de «Tu día». Lo que tiene hora más tarde y lo que dejó para «Más tarde» no van primero.
     */
    public static function ranked(array $items, int $now): array
    {
        $rows = array_map(fn (array $i, int $n) => [self::tier($i, $now), $n, $i], $items, array_keys($items));
        usort($rows, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_column($rows, 2);
    }

    private static function tier(array $i, int $now): int
    {
        return match (true) {
            $i['later'], $i['start'] !== null && $i['start'] > $now + DayPlan::SOON => 6,
            $i['late'] && $i['pay'] => 0,
            $i['pay'], $i['waiting'] => 1,
            $i['late'] => 2,
            $i['stage'] === 'urgent' => 3,
            $i['chosen'] ?? false => 4,
            default => 5,
        };
    }

    private static function first(array $i): array
    {
        return ['id' => $i['id'], 'title' => $i['title'], 'reason' => match (true) {
            $i['late'] && $i['pay'] => 'Era del ' . Schedule::dayName($i['date']) . ' y es dinero que alguien espera.',
            $i['pay'] => 'Es un pago de hoy: alguien espera ese dinero.',
            $i['waiting'] => 'Hay dinero o clientes esperando por ti.',
            ($i['chosen'] ?? false) && !$i['late'] => 'La elegiste en tu entrevista: si hoy solo terminas una, que sea esta.',
            default => $i['reason'],
        }];
    }

    /** La más larga sin hora (45 minutos o más); gana la que va con su frase. Con el primer hueco donde cabe completa. */
    private static function calm(array $items, array $ranked, array $on): ?array
    {
        $first = $ranked[0];
        $long = array_values(array_filter($ranked, fn ($i) => $i['id'] !== $first['id'] && $i['start'] === null && !$i['later'] && !$i['pay'] && !$i['group'] && $i['minutes'] >= self::LONG));
        if ($long === []) {
            return null;
        }
        $like = fn (array $i) => self::related($i['title'], $on['phrase']);
        usort($long, fn ($a, $b) => [$like($b), $b['minutes']] <=> [$like($a), $a['minutes']]);
        $pick = $long[0];
        // Después de lo primero, si lo primero no tiene su hora
        $from = max($on['day_start'], $on['now'] + ($first['start'] === null ? $first['minutes'] : 0));
        $start = DayHours::gap($items, $pick['minutes'], max($from, $pick['earliest'] ?? 0, $pick['after'] ?? 0), $on['taken'] ?? []);

        return ['id' => $pick['id'], 'title' => $pick['title'], 'minutes' => $pick['minutes'], 'start' => $start,
            'reason' => ($like($pick) ? 'Va con tu frase y es de lo más largo que tienes hoy. ' : 'Es de lo más largo que tienes hoy. ')
                . ($start === null ? 'Hoy ya no cabe completa.' : 'Cabe completa a las ' . DayHours::label($start) . '.')];
    }

    /**
     * Las notas suyas que pueden pasar a otro día: de un solo día, sin hora, sin dinero ni clientes, y de prioridad baja (o normal,
     * si el día no cabe). Nunca un pago, un recordatorio del sistema ni algo atrasado.
     *
     * @return list<string>
     */
    private static function wait(array $ranked, bool $full, array $taken): array
    {
        $rank = ['baja' => 0] + ($full ? ['normal' => 1] : []);
        $list = array_values(array_filter($ranked, fn ($i) => $i['once'] && !$i['pay'] && !$i['late'] && $i['start'] === null && isset($rank[$i['stage']])
            && !in_array($i['id'], $taken, true) && !self::aboutMoney($i['title'])));
        usort($list, fn ($a, $b) => $rank[$a['stage']] <=> $rank[$b['stage']]);

        return array_column(array_slice($list, 0, self::MAX_WAIT), 'id');
    }

    /** Los dos primeros bloques encimados que todavía no pasaron; to: cuándo empezaría el segundo (null: ya no cabe). */
    private static function cross(array $items, int $now): ?array
    {
        $blocks = DayHours::blocks($items);
        foreach ($blocks as $n => $a) {
            $b = $blocks[$n + 1] ?? null;
            if ($b === null || $b['start'] >= $a['end'] || $b['end'] <= $now) {
                continue;
            }
            $to = DayHours::up($a['end']);

            return ['first' => $a['items'][0]['title'], 'start' => $a['start'], 'end' => $a['end'], 'id' => $b['items'][0]['id'], 'second' => $b['items'][0]['title'],
                'second_start' => $b['start'], 'to' => $to >= $now && $to + $b['end'] - $b['start'] <= DayHours::END ? $to : null];
        }

        return null;
    }

    public static function aboutMoney(string $title): bool
    {
        return preg_match(self::MONEY, $title) === 1;
    }

    /** Si el título comparte una palabra con peso con su frase («mejores sistemas» y «Mejorar el formulario»). */
    public static function related(string $title, string $phrase): bool
    {
        return array_intersect(self::roots($title), self::roots($phrase)) !== [];
    }

    /** @return list<string> las palabras de cinco letras o más, sin acentos y por su comienzo */
    private static function roots(string $text): array
    {
        $plain = strtr(mb_strtolower($text), ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u']);
        $words = array_filter(preg_split('/[^\p{L}]+/u', $plain), fn ($w) => mb_strlen($w) >= 5 && !in_array($w, self::IDLE, true));

        return array_values(array_unique(array_map(fn ($w) => mb_substr($w, 0, 5), $words)));
    }

    private static function mind(string $kind, int $day): string
    {
        return self::MINDS[$kind][$day % count(self::MINDS[$kind])];
    }
}
