<?php

namespace App\Services\Calendar\Rules;

/**
 * `.107` "Tu día" (dueño, 2026-11-06: "por orden de prioridad, urgencia y tiempo que toman"): la prioridad y los minutos de
 * cada cosa del calendario, y en qué orden se hace el día. PHP puro.
 *
 * Cada cosa tiene una prioridad (alta, normal o baja) y cuántos minutos toma: los recordatorios del sistema traen los que
 * propuso Claude y el dueño los cambia (se guardan en calendar_item_plans, para todos los días); las notas empiezan en
 * normal y 15 minutos; los gastos fijos, en alta y 5 minutos ("expense:*" cambia los de todos los gastos a la vez).
 *
 * El día va por etapas: urgente (lo atrasado y lo que ya es su hora) → alta → normal → baja, y al final lo que tiene hora
 * más tarde ("a su hora"). Dentro de cada prioridad, primero el orden que puso el dueño arrastrando (rank) y después la más
 * corta primero.
 *
 * La prioridad libre (dueño, 24/12/2026: «una tarea urgente yo la debería poder pasar a alta o normal»): «urgente» también se
 * elige, y lo atrasado o lo que ya es su hora se puede pasar a otra. «Solo hoy» (day_priority y day_rank, de calendar_day_plans)
 * gana sobre todo lo demás; «siempre» (keep_late) deja la cosa en su prioridad aunque se atrase. Sin tocar nada, todo sigue igual.
 */
final class DayPlan
{
    public const PRIORITIES = ['urgente' => 'Urgente', 'alta' => 'Alta', 'normal' => 'Normal', 'baja' => 'Baja'];

    /** La etapa del día de cada prioridad (las demás se llaman igual). */
    private const STAGE_OF = ['urgente' => 'urgent'];

    /** Los minutos que se eligen con un toque (se acepta cualquiera entre 1 y MAX_MINUTES). */
    public const MINUTES = [5, 10, 15, 20, 30, 45, 60, 90];

    public const MAX_MINUTES = 240;

    /** Lo que tiene hora pasa a "urgente" este número de minutos antes. */
    public const SOON = 15;

    public const STAGES = ['urgent' => 'Urgente', 'alta' => 'Alta', 'normal' => 'Normal', 'baja' => 'Baja', 'later' => 'A su hora'];

    public const NOTE_DEFAULT = ['priority' => 'normal', 'minutes' => 15];

    public const EXPENSE_DEFAULT = ['priority' => 'alta', 'minutes' => 5];

    /** La clave que cambia los minutos y la prioridad de todos los gastos fijos que no tienen los suyos. */
    public const ALL_EXPENSES = 'expense:*';

    /** Lo que propuso Claude para cada recordatorio del sistema (el dueño lo cambia en la pantalla). */
    public const RULE_DEFAULTS = [
        'sellers_pay' => ['priority' => 'alta', 'minutes' => 15],
        'agencies_pay' => ['priority' => 'alta', 'minutes' => 15],
        'editor_leader_pay' => ['priority' => 'alta', 'minutes' => 10],
        'rate' => ['priority' => 'alta', 'minutes' => 5],
        'reconciliation' => ['priority' => 'alta', 'minutes' => 20],
        'approvals' => ['priority' => 'alta', 'minutes' => 10],
        'cash_without_account' => ['priority' => 'normal', 'minutes' => 10], // .250
        'ai_failures' => ['priority' => 'alta', 'minutes' => 5], // .234: la IA falló hoy
        'receipts_reader' => ['priority' => 'alta', 'minutes' => 5], // .234: el lector de comprobantes no está corriendo
        'abandoned_messages' => ['priority' => 'alta', 'minutes' => 5], // el formulario sin terminar (5B): solo el día que hay algo
        'ai_topic_brake' => ['priority' => 'alta', 'minutes' => 5], // la IA en WhatsApp, etapa E: un tema se apagó solo
        'store_chat_callbacks' => ['priority' => 'alta', 'minutes' => 10],
        'store_down' => ['priority' => 'alta', 'minutes' => 5], // tienda-11: la landing que no abre
        'courier_campaign' => ['priority' => 'alta', 'minutes' => 5], // nunca «Agotado»: la campaña del Resto de Venezuela sin nada que mandar
        'store_domain' => ['priority' => 'alta', 'minutes' => 5], // tienda-11: el dominio por vencer
        'store_permit' => ['priority' => 'alta', 'minutes' => 5], // el permiso de Shopify por vencer
        'sin_stock_paid' => ['priority' => 'alta', 'minutes' => 10],
        'refund_due' => ['priority' => 'alta', 'minutes' => 10], // el dinero de lo pagado que no se entregó
        'nuevo_con_vendedora' => ['priority' => 'alta', 'minutes' => 5], // .222
        'payment_accounts_off' => ['priority' => 'alta', 'minutes' => 5], // .244: órdenes con una cuenta desactivada
        'shipping_fund' => ['priority' => 'alta', 'minutes' => 5], // 30/12/2026: sin fondo, la agencia no puede enviar
        'inventory_ledger' => ['priority' => 'alta', 'minutes' => 10],
        'inventory_street' => ['priority' => 'alta', 'minutes' => 10],
        'trip_order' => ['priority' => 'alta', 'minutes' => 15], // 24/12/2026: pedir la mercancía el día antes del viaje
        'inventory_transfers' => ['priority' => 'alta', 'minutes' => 5], // .249: los traslados olvidados
        'custody_missing' => ['priority' => 'alta', 'minutes' => 10],
        'receipt_check' => ['priority' => 'alta', 'minutes' => 10],
        'stock_counts' => ['priority' => 'alta', 'minutes' => 15],
        'inventory_watch' => ['priority' => 'alta', 'minutes' => 10],
        'inventory_security' => ['priority' => 'alta', 'minutes' => 10], // S8 + CLIENTE (S5): las alarmas de robo y las posibles ventas no reportadas
        'surprise_count' => ['priority' => 'normal', 'minutes' => 2],
        'inventory_radiography' => ['priority' => 'normal', 'minutes' => 5],
        'inventory' => ['priority' => 'normal', 'minutes' => 10],
        'meta_analysis' => ['priority' => 'alta', 'minutes' => 15],
        'meta_recheck' => ['priority' => 'alta', 'minutes' => 5], // .233: solo sale si la relectura de Meta no corrió
        'meta_profile' => ['priority' => 'alta', 'minutes' => 15], // la ficha obligatoria: solo sale si a un producto que se anuncia le falta
        'meta_queue' => ['priority' => 'normal', 'minutes' => 10],
        'meta_deliveries' => ['priority' => 'normal', 'minutes' => 15],
        'landing_revert' => ['priority' => 'alta', 'minutes' => 10], // tienda-12: volver a la landing anterior
        'meta_flow' => ['priority' => 'normal', 'minutes' => 5],
        'meta_bank' => ['priority' => 'normal', 'minutes' => 10],
        'meta_angles' => ['priority' => 'alta', 'minutes' => 5],
        'meta_owner_review' => ['priority' => 'baja', 'minutes' => 10], // .219: no frena nada
        'review_3days' => ['priority' => 'normal', 'minutes' => 15],
        'review_week' => ['priority' => 'normal', 'minutes' => 30],
        'editors_week' => ['priority' => 'normal', 'minutes' => 20],
        'learnings_week' => ['priority' => 'baja', 'minutes' => 15],
        'review_month' => ['priority' => 'normal', 'minutes' => 45],
        'goals_month' => ['priority' => 'alta', 'minutes' => 20],
    ];

    /** «Decisiones de hoy»: su prioridad; sus minutos son la suma de lo que tiene adentro (DayGroups). */
    public const DECISIONS_DEFAULT = ['priority' => 'alta', 'minutes' => 15];

    /** La prioridad y los minutos de una cosa cuando el dueño todavía no los cambió. */
    public static function defaults(string $itemKey, ?array $allExpenses = null): array
    {
        if (str_starts_with($itemKey, 'rule:')) {
            return self::RULE_DEFAULTS[substr($itemKey, 5)] ?? self::NOTE_DEFAULT;
        }
        if ($itemKey === DayGroups::DECISIONS) {
            return self::DECISIONS_DEFAULT;
        }
        if (str_starts_with($itemKey, 'expense:')) {
            return $allExpenses !== null ? ['priority' => $allExpenses['priority'], 'minutes' => (int) $allExpenses['minutes']] : self::EXPENSE_DEFAULT;
        }

        return self::NOTE_DEFAULT;
    }

    /**
     * La prioridad, los minutos y el lugar de una cosa: lo que guardó el dueño ($row) o lo de siempre.
     *
     * @return array{priority: string, minutes: int, rank: ?int}
     */
    public static function resolve(string $itemKey, ?array $row, ?array $allExpenses = null): array
    {
        $base = self::defaults($itemKey, $allExpenses);

        return [
            'priority' => isset(self::PRIORITIES[$row['priority'] ?? '']) ? $row['priority'] : $base['priority'],
            'minutes' => (int) ($row['minutes'] ?? 0) > 0 ? (int) $row['minutes'] : $base['minutes'],
            'rank' => isset($row['rank']) ? (int) $row['rank'] : null,
        ];
    }

    /** Qué está mal en la prioridad o los minutos que llegaron (vacío: se puede guardar). */
    public static function problems(mixed $priority, mixed $minutes, string $prefix = ''): array
    {
        $problems = [];
        if ($priority !== null && !isset(self::PRIORITIES[$priority])) {
            $problems["{$prefix}priority"] = 'Elige la prioridad: urgente, alta, normal o baja.';
        }
        if ($minutes !== null && (!is_numeric($minutes) || (int) $minutes != $minutes || (int) $minutes < 1 || (int) $minutes > self::MAX_MINUTES)) {
            $problems["{$prefix}minutes"] = 'Los minutos van de 1 a ' . self::MAX_MINUTES . '.';
        }

        return $problems;
    }

    /** La etapa de una prioridad («urgente» → «urgent»). */
    public static function stage(string $priority): string
    {
        return self::STAGE_OF[$priority] ?? $priority;
    }

    /**
     * En qué etapa va una cosa. Primero lo que el dueño eligió para hoy; después, lo atrasado y lo que ya es su hora van a
     * Urgente (salvo que la haya dejado «siempre» en su prioridad), lo que tiene hora más tarde va a su hora, y lo demás, a
     * su prioridad.
     */
    public static function stageOf(array $item, bool $overdue, ?string $nowHm): string
    {
        return isset($item['day_priority']) ? self::stage($item['day_priority']) : self::ownStage($item, $overdue, $nowHm);
    }

    /** La etapa que le toca sin contar lo que se cambió solo por hoy. */
    private static function ownStage(array $item, bool $overdue, ?string $nowHm): string
    {
        $time = $item['time'] ?? null;
        $isTime = $time !== null && $nowHm !== null && $time <= self::addMinutes($nowHm, self::SOON);
        if ($overdue || $isTime) {
            return ($item['keep_late'] ?? false) ? self::stage($item['priority']) : 'urgent';
        }

        return $time !== null ? 'later' : self::stage($item['priority']);
    }

    /**
     * El día en etapas, de lo primero a lo último. Entra lo pendiente de hoy (en el orden de siempre) y lo atrasado; cada
     * cosa necesita item_key, due_date, date, time, priority, minutes y rank (y later, .108: cuándo la dejó "Más tarde"; y
     * day_priority, day_rank y keep_late: la prioridad libre).
     * $nowHm es la hora de Venezuela ("09:40"), o null para un día que no es hoy (lo que tiene hora va "a su hora").
     *
     * @return list<array{key: string, label: string, minutes: int, items: list<array{item_key: string, due_date: string, reason: string}>}>
     */
    public static function order(array $pending, array $overdue, ?string $nowHm): array
    {
        $stages = array_fill_keys(array_keys(self::STAGES), []);
        $index = 0;
        foreach ([[$overdue, true], [$pending, false]] as [$list, $late]) {
            foreach (array_values($list) as $item) {
                $own = self::ownStage($item, $late, $nowHm);
                $stage = self::stageOf($item, $late, $nowHm);
                $time = $item['time'] ?? null;
                $moved = $stage !== $own;
                // Su lugar: el de hoy, o el de siempre si está ahí por su prioridad (no por atrasada ni por su hora)
                $rank = isset($item['day_priority']) ? ($item['day_rank'] ?? null) : ($stage === self::stage($item['priority']) ? $item['rank'] : null);
                // Por qué está en su etapa: atrasada (0), ya es su hora (1) o por su prioridad (2)
                $isTime = !$late && $time !== null && $nowHm !== null && $time <= self::addMinutes($nowHm, self::SOON);
                $why = $late ? 0 : ($isTime ? 1 : 2);
                $fact = match (true) {
                    $late => 'Atrasada: era del ' . self::dayMonth($item['date']) . '.',
                    $isTime => $time <= $nowHm ? "Era a las {$time}." : "Es a las {$time}.",
                    $time !== null => "A las {$time}.",
                    default => null,
                };
                $label = $stage === 'later' ? null : self::STAGES[$stage];
                $choice = match (true) {
                    $moved => "La pasaste a {$label} solo por hoy.",
                    $stage === 'urgent' && $why === 2 => 'La pusiste en Urgente.',
                    $why !== 2 && $stage !== 'urgent' => "La dejaste en {$label}.",
                    default => null,
                };
                $stages[$stage][] = $item + [
                    'index' => $index++,
                    'sort_rank' => $rank,
                    'why' => $why,
                    'reason' => ($fact !== null || $choice !== null) ? implode(' ', array_filter([$fact, $choice])) : null,
                ];
            }
        }

        $ranked = fn (array $i) => [$i['sort_rank'] === null ? 1 : 0, $i['sort_rank'] ?? 0];
        usort($stages['urgent'], fn ($a, $b) => [...$ranked($a), $a['why'], $a['why'] === 0 ? $a['date'] : ($a['time'] ?? ''), $a['why'] === 0 ? ($a['title'] ?? '') : '', $a['minutes'], $a['index']]
            <=> [...$ranked($b), $b['why'], $b['why'] === 0 ? $b['date'] : ($b['time'] ?? ''), $b['why'] === 0 ? ($b['title'] ?? '') : '', $b['minutes'], $b['index']]);
        usort($stages['later'], fn ($a, $b) => [$a['time'], $a['index']] <=> [$b['time'], $b['index']]);
        foreach (['alta', 'normal', 'baja'] as $p) {
            usort($stages[$p], fn ($a, $b) => [...$ranked($a), $a['minutes'], $a['index']] <=> [...$ranked($b), $b['minutes'], $b['index']]);
            foreach ($stages[$p] as $i => $item) {
                $stages[$p][$i]['reason'] ??= 'Prioridad ' . mb_strtolower(self::PRIORITIES[$p]) . ($item['sort_rank'] !== null
                    ? ': en el orden que pusiste.'
                    : ($i === 0 && isset($stages[$p][1]) && $stages[$p][1]['minutes'] > $item['minutes'] ? ': es la más corta.' : '.'));
            }
        }

        // .108 "Más tarde": la que el dueño dejó para después va al final de su etapa (en el orden en que las dejó)
        foreach (['urgent', 'alta', 'normal', 'baja'] as $key) {
            $now = array_values(array_filter($stages[$key], fn ($i) => empty($i['later'])));
            $later = array_values(array_filter($stages[$key], fn ($i) => !empty($i['later'])));
            usort($later, fn ($a, $b) => (string) $a['later'] <=> (string) $b['later']);
            $stages[$key] = array_merge($now, array_map(fn ($i) => ['reason' => 'La dejaste para después.'] + $i, $later));
        }

        $out = [];
        foreach ($stages as $key => $items) {
            if ($items === []) {
                continue;
            }
            $out[] = [
                'key' => $key,
                'label' => self::STAGES[$key],
                'minutes' => array_sum(array_column($items, 'minutes')),
                'items' => array_map(fn ($i) => ['item_key' => $i['item_key'], 'due_date' => $i['due_date'], 'reason' => $i['reason']], $items),
            ];
        }

        return $out;
    }

    /** "~1 h 25 min", "~45 min" (lo que dice el asistente). */
    public static function minutesLabel(int $minutes): string
    {
        if ($minutes < 60) {
            return "~{$minutes} min";
        }
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return "~{$h} h" . ($m > 0 ? " {$m} min" : '');
    }

    private static function addMinutes(string $hm, int $minutes): string
    {
        [$h, $m] = array_map('intval', explode(':', $hm));
        $total = min(23 * 60 + 59, $h * 60 + $m + $minutes);

        return sprintf('%02d:%02d', intdiv($total, 60), $total % 60);
    }

    private static function dayMonth(string $date): string
    {
        [, $m, $d] = explode('-', $date);

        return (int) $d . '/' . (int) $m;
    }
}
