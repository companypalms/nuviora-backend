<?php

namespace App\Services\Metrics\Reports;

use App\Services\Metrics\Rules\GoalRules;
use Carbon\CarbonImmutable;

/**
 * Los números de un reporte del negocio (`.48b`), sacados del panel del dueño (las mismas secciones y reglas: Ventas,
 * Dinero, Pérdidas, Equipo, metas y alertas) y de la revisión de los números (48a). PHP puro: recibe lo que devuelve
 * OwnerPanel y NumbersCheck, se queda con lo que va en el reporte y lo escribe en texto para la IA (input), con los
 * números escritos como los tiene que repetir.
 */
final class ReportFacts
{
    /** Las tarjetas de cada parte del reporte, en orden. */
    public const CARDS = [
        'sales' => ['created', 'delivered', 'effectiveness', 'revenue', 'ticket'],
        'money' => ['profit', 'pending_profit', 'cost_per_sale', 'cost_per_order', 'receivable'],
        'losses' => ['cancelled', 'rejected', 'returns', 'failed_shipping', 'refunded'],
    ];

    /** panel-y-reportes-6: las tarjetas de «Ya cerrados» del diario (de Ventas y de Dinero), en orden. */
    public const SETTLED_CARDS = ['sales' => ['created', 'delivered', 'effectiveness'], 'money' => ['profit', 'cost_per_sale']];

    /** Cuántos productos y personas se nombran. */
    private const TOP = 3;

    /**
     * @param array $panel ['sales' => OwnerPanel::sales, 'money' => ::money, 'losses' => ::losses, 'sellers' => ::team(sellers),
     *                     'agencies' => ::team(agencies), 'alerts' => ::alerts]
     * @param array $check NumbersCheck::run
     * @param ?array $settled panel-y-reportes-6, solo el diario: ['from', 'to', 'lag', 'window', 'sales' => OwnerPanel::sales,
     *                        'money' => ::money] de los días que ya terminaron de entregarse («Ya cerrados»)
     */
    public static function build(string $type, string $from, string $to, string $label, array $panel, array $check, ?array $settled = null): array
    {
        $cards = [];
        foreach (self::CARDS as $section => $keys) {
            $byKey = array_column($panel[$section]['cards'] ?? [], null, 'key');
            foreach ($keys as $k) {
                if (isset($byKey[$k])) {
                    $cards[$section][] = self::card($byKey[$k]);
                }
            }
        }
        $goals = [];
        foreach (array_merge($panel['sales']['cards'] ?? [], $panel['money']['cards'] ?? []) as $c) {
            if (isset($c['goal'])) {
                $goals[] = ['label' => $c['goal']['label'] ?? $c['label'], 'status' => $c['goal']['status'] ?? null,
                    'progress' => $c['goal']['progress'] ?? null, 'text' => $c['goal']['text'] ?? ''];
            }
        }

        return [
            'type' => $type,
            'type_label' => ReportPeriods::LABELS[$type] ?? $type,
            'period' => ['from' => $from, 'to' => $to, 'label' => $label],
            'compare_label' => $panel['sales']['period']['compare_label'] ?? 'el período anterior',
            'maturing' => (bool) ($panel['sales']['maturing'] ?? false),
            // panel-y-reportes-6 (dueño, 14/12/2026): solo el diario pone en gris la tabla de productos y los «Bajó» (sus días
            // todavía se están entregando). El semanal y el mensual siguen con color. Un reporte guardado antes no lo trae: con color
            'gray' => $type === 'daily',
            'cards' => $cards,
            'waterfall' => array_map(fn ($w) => ['key' => $w['key'], 'label' => $w['label'], 'amount' => (float) $w['amount']], $panel['money']['waterfall'] ?? []),
            // `.62`: "products_full" trae cada producto activo sin juntar en "Otros" (lo que piden los reportes); si no
            // viene (fixtures viejas), se usa "products" como hasta ahora
            'products' => self::products($panel['money']['products_full']['rows'] ?? $panel['money']['products']['rows'] ?? []),
            'reasons' => self::reasons($panel['losses']['reasons']['rows'] ?? []),
            'team' => [
                'sellers' => self::team($panel['sellers']['role'] ?? null),
                'agencies' => self::team($panel['agencies']['role'] ?? null),
            ],
            'goals' => $goals,
            'alerts' => array_map(fn ($a) => ['level' => $a['level'], 'title' => $a['title'],
                'items' => array_map(fn ($i) => (!empty($i['name']) ? "{$i['name']}: " : '') . $i['text'], array_slice($a['items'] ?? [], 0, 5))],
                $panel['alerts']['alerts'] ?? []),
            'check' => [
                'ok' => (bool) ($check['verdict']['ok'] ?? false),
                'text' => $check['verdict']['text'] ?? '',
                'problems' => array_values(array_map(fn ($p) => array_intersect_key($p, array_flip(['key', 'severity', 'text', 'count', 'amount', 'examples'])),
                    array_filter($check['problems'] ?? [], fn ($p) => $p['severity'] !== 'info'))),
            ],
        ] + ($type === 'daily' && $settled !== null ? ['settled' => self::settled($settled)] : []);
    }

    /**
     * panel-y-reportes-6: «Ya cerrados», los pedidos creados hace lag + 1 a lag + ventana días (de fábrica, 5 a 11: la ventana corta
     * del C y el BE). Ya no cambian: van con color y comparados con los mismos días justo antes. Los días salen de los dos ajustes
     * («Ignorar los últimos» y «Analizar los anteriores»), así el texto siempre dice los días que de verdad mira.
     */
    private static function settled(array $s): array
    {
        $lag = (int) $s['lag'];
        $window = (int) $s['window'];
        $cards = [];
        foreach (self::SETTLED_CARDS as $section => $keys) {
            $byKey = array_column($s[$section]['cards'] ?? [], null, 'key');
            foreach ($keys as $k) {
                if (isset($byKey[$k])) {
                    $cards[] = self::card($byKey[$k]);
                }
            }
        }
        $from = CarbonImmutable::parse($s['from']);
        $to = CarbonImmutable::parse($s['to']);

        return [
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'label' => ReportPeriods::label($from, $to)],
            'compare_label' => "los {$window} días anteriores",
            'note' => 'Los pedidos creados hace ' . ($lag + 1) . ' a ' . ($lag + $window) . ' días ya terminaron de entregarse: estos números ya no cambian. '
                . 'Son los mismos días con los que se calculan tu C y tu BE.',
            'cards' => $cards,
        ];
    }

    /** Lo que se le manda a la IA: todos los números del reporte, escritos como los tiene que repetir. */
    public static function input(array $f): string
    {
        $fmt = [GoalRules::class, 'fmt'];
        $lines = ["Reporte {$f['type_label']} del negocio · {$f['period']['label']} · comparado con {$f['compare_label']}."];
        if ($f['maturing']) {
            $lines[] = 'OJO: los pedidos de los últimos días todavía se están entregando; entregados, efectividad y ganancia de este período pueden subir.';
        }
        $titles = ['sales' => 'VENTAS', 'money' => 'DINERO', 'losses' => 'PÉRDIDAS'];
        foreach ($titles as $section => $title) {
            $lines[] = '';
            $lines[] = $title;
            foreach ($f['cards'][$section] ?? [] as $c) {
                $lines[] = '- ' . self::cardLine($c);
            }
            if ($section === 'money' && $f['waterfall']) {
                $lines[] = '- A dónde se fue el dinero: ' . implode('; ', array_map(fn ($w) => "{$w['label']} " . $fmt($w['amount'], 'money'), $f['waterfall'])) . '.';
                $sold = collect($f['waterfall'])->firstWhere('key', 'revenue')['amount'] ?? null;
                $revenue = collect($f['cards']['sales'] ?? [])->firstWhere('key', 'revenue')['value'] ?? null;
                if ($sold !== null && $revenue !== null && abs($sold - $revenue) >= 0.01) {
                    $lines[] = '- (Lo vendido de "A dónde se fue el dinero" incluye los cambios de producto; el monto vendido de Ventas no.)';
                }
            }
        }
        if (!empty($f['settled'])) {
            // panel-y-reportes-6: lo que ya no cambia, para decir si el negocio va mejor o peor
            $s = $f['settled'];
            $lines[] = '';
            $lines[] = 'YA CERRADOS (pedidos creados ' . self::lower($s['period']['label']) . ", que ya terminaron de entregarse; comparados con {$s['compare_label']})";
            foreach ($s['cards'] as $c) {
                $lines[] = '- ' . self::cardLine($c);
            }
        }
        $gray = (bool) ($f['gray'] ?? false);
        $lines[] = '';
        // `.62`: cada producto activo, del que más dejó al que más perdió (antes solo los 3 mejores y los 3 peores)
        $lines[] = $gray
            ? 'PRODUCTOS, del que más dejó al que más perdió (OJO: estos días todavía se están entregando; la ganancia de cada producto puede subir)'
            : 'PRODUCTOS, del que más dejó al que más perdió (ganancia después de su publicidad)';
        foreach ($f['products']['all'] as $p) {
            $lines[] = "- {$p['name']}: ganancia " . $fmt($p['profit'], 'money') . ', vendido ' . $fmt($p['revenue'], 'money')
                . ', publicidad ' . $fmt($p['ads'], 'money') . ", {$p['delivered']} entregados.";
        }
        if ($f['reasons']) {
            $lines[] = '- Motivos de cancelación más comunes: ' . implode('; ', array_map(fn ($r) => "{$r['label']} ({$r['count']}, " . $fmt($r['pct'], 'percent') . ')', $f['reasons'])) . '.';
        }
        foreach (['sellers' => 'VENDEDORAS', 'agencies' => 'AGENCIAS'] as $k => $title) {
            $t = $f['team'][$k];
            if ($t === null || ($t['best'] === [] && $t['dropped'] === [])) {
                continue;
            }
            $lines[] = '';
            $lines[] = "{$title} (por {$t['metric']})";
            foreach ($t['best'] as $p) {
                $lines[] = "- Mejor: {$p['name']}: " . $fmt($p['value'], $t['format']) . ($p['previous'] !== null ? ' (antes ' . $fmt($p['previous'], $t['format']) . ')' : '') . '.';
            }
            foreach ($t['dropped'] as $p) {
                $lines[] = '- Bajó' . ($gray ? ' (todavía puede subir)' : '') . ": {$p['name']}: " . $fmt($p['value'], $t['format'])
                    . ' (antes ' . $fmt($p['previous'], $t['format']) . ').';
            }
        }
        if ($f['goals']) {
            $lines[] = '';
            $lines[] = 'METAS';
            foreach ($f['goals'] as $g) {
                $lines[] = "- {$g['label']}: {$g['text']}";
            }
        }
        if ($f['alerts']) {
            $lines[] = '';
            $lines[] = 'ALERTAS (según los límites del dueño)';
            foreach ($f['alerts'] as $a) {
                $lines[] = '- ' . ($a['level'] === 'red' ? 'ROJA' : ($a['level'] === 'yellow' ? 'AMARILLA' : 'GRIS')) . " · {$a['title']}: " . implode(' ', $a['items']);
            }
        }
        $lines[] = '';
        $lines[] = 'CALIDAD DE LOS NÚMEROS: ' . $f['check']['text'];
        foreach ($f['check']['problems'] as $p) {
            $lines[] = '- ' . ($p['severity'] === 'grave' ? 'GRAVE' : 'aviso') . " ({$p['count']}" . ($p['amount'] !== null ? ', ' . $fmt($p['amount'], 'money') : '') . "): {$p['text']}"
                . ($p['examples'] ? ' Ej.: ' . implode('; ', array_slice($p['examples'], 0, 3)) . '.' : '');
        }

        return implode("\n", $lines);
    }

    /** «Del jueves 3/12 …» → «del jueves 3/12 …», para ir dentro de una frase. */
    public static function lower(string $label): string
    {
        return mb_strtolower(mb_substr($label, 0, 1)) . mb_substr($label, 1);
    }

    /** "Ganancia: $1.234,56 (antes $1.000,00, +23,5 %)". */
    public static function cardLine(array $c): string
    {
        $fmt = [GoalRules::class, 'fmt'];
        $line = "{$c['label']}: " . $fmt($c['value'], $c['format']);
        if ($c['compare'] && $c['previous'] !== null) {
            $line .= ' (antes ' . $fmt($c['previous'], $c['format']);
            if ($c['change'] !== null) {
                $sign = $c['change'] > 0 ? '+' : ($c['change'] < 0 ? '−' : '');
                $line .= ', ' . $sign . ($c['change_unit'] === 'points'
                    ? rtrim(rtrim(number_format(abs($c['change']), 1, ',', '.'), '0'), ',') . ' puntos'
                    : $fmt(abs($c['change']), 'percent'));
            }
            $line .= ')';
        }
        if ($c['neutral']) {
            $line .= ' — todavía puede cambiar';
        }

        return $line . '.';
    }

    private static function card(array $c): array
    {
        // Lo mismo que una tarjeta del panel (la página la muestra con MetricCard), sin la meta (va aparte)
        return array_intersect_key($c, array_flip(['key', 'label', 'help', 'format', 'value', 'previous', 'change', 'change_unit', 'better', 'neutral', 'compare', 'detail', 'note']));
    }

    /** Los que más ganancia dejaron (con ventas) y los que perdieron, sin "Otros productos". */
    /**
     * `.62`: cada producto activo (con ventas o publicidad en el período), uno por uno, del que más dejó al que más
     * perdió — la tabla de los reportes, pedida por el dueño ("necesito ver rápido qué producto me da dinero y cuál
     * no"). "best"/"losing" (los primeros de cada lado) se quedan igual para el resumen de la IA (ReportWriter).
     */
    private static function products(array $rows): array
    {
        $named = array_values(array_filter($rows, fn ($r) => empty($r['others']) && $r['product_id'] !== null));
        $pick = fn (array $r) => ['name' => $r['name'] ?? "Producto {$r['product_id']}", 'revenue' => (float) $r['revenue'], 'ads' => (float) $r['ads'],
            'profit' => (float) $r['profit'], 'delivered' => (int) $r['delivered'],
            'margin_pct' => $r['revenue'] > 0 ? round($r['profit'] / $r['revenue'] * 100, 1) : null];
        $all = array_map($pick, $named);
        usort($all, fn ($a, $b) => $b['profit'] <=> $a['profit']);
        $best = array_values(array_filter($all, fn ($r) => $r['profit'] > 0));
        $losing = array_reverse(array_values(array_filter($all, fn ($r) => $r['profit'] < 0)));

        return ['all' => $all, 'best' => array_slice($best, 0, self::TOP), 'losing' => array_slice($losing, 0, self::TOP)];
    }

    /** Los motivos de cancelación más comunes, con su % de todas las cancelaciones. */
    private static function reasons(array $rows): array
    {
        $total = array_sum(array_column($rows, 'count'));
        usort($rows, fn ($a, $b) => $b['count'] <=> $a['count']);

        return array_map(fn ($r) => ['label' => $r['label'], 'count' => (int) $r['count'], 'pct' => $total > 0 ? round($r['count'] / $total * 100, 1) : 0.0],
            array_slice($rows, 0, self::TOP));
    }

    /**
     * Las mejores personas de un rol por el KPI de su ranking y las que más bajaron contra el período anterior (sin las de
     * pocos datos).
     */
    private static function team(?array $role): ?array
    {
        if ($role === null || empty($role['rows'])) {
            return null;
        }
        $key = $role['rank_by'];
        $column = collect($role['columns'] ?? [])->firstWhere('key', $key) ?? ['label' => $key, 'format' => 'count', 'better' => 'higher'];
        $higher = ($column['better'] ?? 'higher') !== 'lower';
        $rows = array_values(array_filter($role['rows'], fn ($r) => !$r['low_data'] && ($r['values'][$key] ?? null) !== null));
        $pick = fn (array $r) => ['name' => $r['name'], 'value' => (float) $r['values'][$key], 'previous' => isset($r['previous'][$key]) ? (float) $r['previous'][$key] : null];

        $best = $rows;
        usort($best, fn ($a, $b) => $higher ? $b['values'][$key] <=> $a['values'][$key] : $a['values'][$key] <=> $b['values'][$key]);
        // Las que más bajaron, sin repetir a las mejores
        $bestIds = array_column(array_slice($best, 0, self::TOP), 'id');
        $dropped = array_filter($rows, function ($r) use ($key, $higher, $bestIds) {
            $before = $r['previous'][$key] ?? null;
            return !in_array($r['id'], $bestIds, true) && $before !== null && ($higher ? $r['values'][$key] < $before : $r['values'][$key] > $before);
        });
        usort($dropped, fn ($a, $b) => abs($b['values'][$key] - $b['previous'][$key]) <=> abs($a['values'][$key] - $a['previous'][$key]));

        return [
            'label' => $role['label'],
            'metric' => mb_strtolower($column['label']),
            'format' => $column['format'] ?? 'count',
            'best' => array_map($pick, array_slice($best, 0, self::TOP)),
            'dropped' => array_map($pick, array_slice(array_values($dropped), 0, self::TOP)),
        ];
    }
}
