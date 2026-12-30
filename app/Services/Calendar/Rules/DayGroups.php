<?php

namespace App\Services\Calendar\Rules;

/**
 * «Tu día» con menos tareas (dueño, 24/12/2026: «toda la mañana me aparecen demasiadas tareas… que exclusivamente aparezca lo
 * más esencial e importante»). PHP puro: qué recordatorios del sistema se juntan en una sola línea del día y cómo queda esa
 * línea. No se pierde nada: cada recordatorio sigue siendo el mismo (su clave, sus botones, su marca), solo que se ve adentro.
 *
 * - «Decisiones de hoy (3)» (group:decisions): lo que solo espera un sí o un no (aprobar, devolver, aclarar). No es un
 *   recordatorio: es la suma de los que hay adentro, y se termina sola cuando se resuelve el último.
 * - Dentro de «Revisar el análisis de campañas»: los últimos 3 días y los batches listos para lanzar.
 * - Dentro de «Revisar la semana pasada»: el trabajo de los editores y lo que aprendimos (salen ese mismo día: pattern()).
 *   Una revisión con partes se termina cuando están todas; marcarla a mano como hecha (o descartarla) cierra también las que
 *   queden, y «Deshacer» las devuelve.
 *
 * El dueño saca cualquiera a su propia línea en «Recordatorios fijos» (rules.{clave}.apart). Si el recordatorio que la
 * contiene está apagado o no sale ese día, la de adentro sale sola: nunca se esconde.
 */
final class DayGroups
{
    public const DECISIONS = 'group:decisions';

    /** Qué recordatorio va dentro de qué: «decisions» o la clave de otro recordatorio. */
    public const PARENTS = [
        'approvals' => 'decisions', 'refund_due' => 'decisions', 'sin_stock_paid' => 'decisions', 'cash_without_account' => 'decisions',
        'custody_missing' => 'decisions', 'receipt_check' => 'decisions', 'stock_counts' => 'decisions', 'inventory_security' => 'decisions',
        'inventory_ledger' => 'decisions', 'inventory_transfers' => 'decisions', 'inventory' => 'decisions', 'inventory_watch' => 'decisions',
        'surprise_count' => 'decisions', 'inventory_radiography' => 'decisions', 'meta_queue' => 'decisions', 'meta_angles' => 'decisions',
        'meta_deliveries' => 'decisions', 'landing_revert' => 'decisions', 'meta_profile' => 'decisions', 'meta_owner_review' => 'decisions',
        // Lo que más adelante hará el sistema solo o verá otra persona: mientras tanto, su aviso sale aquí
        'nuevo_con_vendedora' => 'decisions', 'meta_recheck' => 'decisions', 'ai_failures' => 'decisions', 'receipts_reader' => 'decisions',
        'shipping_fund' => 'decisions', 'payment_accounts_off' => 'decisions', 'meta_flow' => 'decisions', 'store_chat_callbacks' => 'decisions', 'inventory_street' => 'decisions',
        'review_3days' => 'meta_analysis', 'meta_bank' => 'meta_analysis',
        'editors_week' => 'review_week', 'learnings_week' => 'review_week',
    ];

    /** Dónde sale, en palabras (la ventana «Recordatorios fijos»). */
    public const LABELS = ['decisions' => 'Decisiones de hoy', 'meta_analysis' => 'Revisar el análisis de campañas', 'review_week' => 'Revisar la semana pasada'];

    public const HELP = 'Lo que solo espera tu sí o tu no: aprobar, devolver o aclarar. Cada una se abre aquí mismo con sus botones, y se quita sola cuando ya no hay nada por decidir.';

    /** La nota de las que se descartaron juntas («Descartar hoy» en «Decisiones de hoy»): con ella se deshacen juntas. */
    public const TOGETHER = 'Descartada con las demás decisiones';

    /**
     * Dentro de qué sale un recordatorio con estos ajustes («decisions», la clave de otro recordatorio, o null: en su línea).
     *
     * @param array<string, array{on: bool, apart?: bool}> $rules
     */
    public static function parentOf(string $key, array $rules): ?string
    {
        $parent = self::PARENTS[$key] ?? null;
        if ($parent === null || ($rules[$key]['apart'] ?? false)) {
            return null;
        }

        return $parent === 'decisions' || ($rules[$parent]['on'] ?? true) ? $parent : null;
    }

    /**
     * Junta las cosas de cada día en sus líneas. Entran con su estado y su plan (Calendar::withStatus), en el orden de
     * siempre; las que llevan otras adentro salen con «children» (primero las que faltan).
     *
     * @param list<array> $items
     * @param array<string, array{on: bool, apart?: bool}> $rules
     * @return list<array>
     */
    public static function fold(array $items, array $rules, string $today): array
    {
        $heads = [];
        foreach ($items as $i) {
            $heads[$i['item_key'] . '|' . $i['date']] = true;
        }
        $inside = [];
        $out = [];
        foreach ($items as $item) {
            $parent = str_starts_with($item['item_key'], 'rule:') ? self::parentOf(substr($item['item_key'], 5), $rules) : null;
            $head = $parent === null ? null : ($parent === 'decisions' ? self::DECISIONS : "rule:{$parent}") . '|' . $item['date'];
            if ($head === null || ($parent !== 'decisions' && !isset($heads[$head]))) {
                $out[] = $item;
                continue;
            }
            if ($parent === 'decisions' && !isset($inside[$head])) {
                $out[] = ['item_key' => self::DECISIONS, 'date' => $item['date']]; // su lugar; se arma abajo
            }
            $inside[$head][] = $item;
        }

        return array_map(function (array $item) use ($inside, $today) {
            $children = $inside[$item['item_key'] . '|' . $item['date']] ?? null;

            return match (true) {
                $children === null => $item,
                $item['item_key'] === self::DECISIONS => self::decisions($item['date'], $children, $today),
                default => self::review($item, $children),
            };
        }, $out);
    }

    /** «Decisiones de hoy (3)»: la suma de lo que hay adentro. */
    private static function decisions(string $date, array $children, string $today): array
    {
        $children = self::openFirst($children);
        $open = array_values(array_filter($children, [self::class, 'isOpen']));
        // Lo que no frena nada («Revisa los batches nuevos») no la hace pendiente ni corta la racha, como cuando sale en su línea
        $needed = array_values(array_filter($open, fn ($c) => !($c['optional'] ?? false)));
        $title = ($date === $today ? 'Decisiones de hoy' : 'Decisiones del día') . ($open !== [] && $date === $today ? ' (' . count($open) . ')' : '');
        $status = self::statusOf($children);
        $names = implode('; ', array_map(fn ($c) => $c['title'], $open));

        return [
            'item_key' => self::DECISIONS,
            'date' => $date,
            'due_date' => $date,
            'type' => 'task',
            'group' => null,
            'source' => 'system',
            'title' => $title,
            'details' => null,
            'time' => null,
            'repeat_label' => '',
            'help' => self::HELP,
            'accumulates' => false,
            'auto' => true,
            'optional' => $open !== [] && $needed === [],
            'streak' => array_filter($children, fn ($c) => $c['streak'] ?? true) !== [],
            'link' => null,
            'actions' => [],
            'lines' => [],
            'note_id' => null,
            'note_fields' => null,
            'minutes' => self::minutes($open !== [] ? $open : $children),
            'status' => $status,
            'text' => $open !== [] ? "{$title}: {$names}." : "{$title}: no queda ninguna.",
            'mark' => $open !== [] ? null : self::closingMark($children, $status),
            'children' => $children,
        ];
    }

    /** Una revisión con sus partes: se termina cuando están todas. */
    private static function review(array $item, array $children): array
    {
        $byHand = $item['mark'] !== null && $item['mark']['source'] !== 'auto';
        if ($byHand) {
            // La cerró el dueño: con ella se cierran las partes que quedaban
            $children = array_map(fn ($c) => self::isOpen($c) ? ['status' => $item['status'], 'mark' => $item['mark'], 'closed_with_parent' => true] + $c : $c, $children);
        }
        $children = self::openFirst($children);
        $open = array_values(array_filter($children, [self::class, 'isOpen']));
        $ownOpen = self::isOpen($item);
        $item['children'] = $children;
        // Lo suyo (abrir el análisis o el reporte) ya está, pero falta alguna parte
        $item['own_done'] = !$ownOpen;
        $item['minutes'] = ($ownOpen || $open === [] ? $item['minutes'] : 0) + self::minutes($open);
        if (!$ownOpen && $open !== []) {
            $item['status'] = self::statusOf($open);
            $item['mark'] = null;
        }
        if ($open !== []) {
            $item['text'] = rtrim($item['text'], '. ') . '. Falta también: ' . implode('; ', array_map(fn ($c) => $c['title'], $open)) . '.';
        }

        return $item;
    }

    /** De un recordatorio atrasado que se acumula (la semana, el mes, las metas) solo queda la última vez: la de antes ya quedó vieja. Los pagos, todos. */
    public static function onlyLatest(array $overdue, array $all): array
    {
        $last = [];
        foreach ($all as $item) {
            $last[$item['item_key']] = max($last[$item['item_key']] ?? '', $item['due_date']);
        }

        return array_values(array_filter($overdue, fn ($i) => $i['source'] !== 'system' || $i['type'] === 'payment' || $i['due_date'] >= ($last[$i['item_key']] ?? '')));
    }

    public static function isOpen(array $item): bool
    {
        return !in_array($item['status'], ['done', 'dismissed'], true);
    }

    private static function statusOf(array $items): string
    {
        $statuses = array_column($items, 'status');
        foreach (['pending', 'overdue', 'done'] as $status) {
            if (in_array($status, $statuses, true)) {
                return $status;
            }
        }

        return 'dismissed';
    }

    /** Primero lo que falta: por su prioridad y, a igual prioridad, el dinero y los clientes antes que lo demás (el orden de DayPlan::RULE_DEFAULTS). */
    private static function openFirst(array $items): array
    {
        $stage = array_flip(array_keys(DayPlan::PRIORITIES));
        $place = array_flip(array_keys(DayPlan::RULE_DEFAULTS));
        $weight = fn (array $i) => [$stage[$i['priority'] ?? 'normal'] ?? 9, $place[substr($i['item_key'], 5)] ?? 999];
        $open = array_values(array_filter($items, [self::class, 'isOpen']));
        usort($open, fn (array $a, array $b) => $weight($a) <=> $weight($b));

        return array_merge($open, array_values(array_filter($items, fn ($i) => !self::isOpen($i))));
    }

    private static function minutes(array $items): int
    {
        return (int) array_sum(array_column($items, 'minutes'));
    }

    /** Cómo se cerró «Decisiones de hoy»: con la última que marcó una persona o, si no hizo falta, sola. */
    private static function closingMark(array $children, string $status): array
    {
        $byHand = array_values(array_filter(array_column($children, 'mark'), fn ($m) => ($m['source'] ?? 'auto') !== 'auto'));
        if ($byHand === []) {
            return ['status' => 'done', 'note' => 'No había nada por decidir.', 'source' => 'auto', 'by' => null, 'at' => null, 'at_zone' => null];
        }
        usort($byHand, fn ($a, $b) => strcmp((string) $b['at'], (string) $a['at']));

        return ['status' => $status, 'note' => null] + $byHand[0];
    }
}
