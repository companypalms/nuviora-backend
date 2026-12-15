<?php

namespace App\Services\Replenishment;

use App\Services\Inventory\Watch\WatchAi;
use App\Services\Metrics\Reports\TextCheck;
use Illuminate\Support\Facades\Cache;

/**
 * .214 (dueño, 05/12/2026, «apruebo»): antes de aprobar, la revisión del plan. Primero los avisos con números (siempre
 * salen, sin IA): comprar con el CPA encima del BE, una compra que deja más del triple de los días pedidos, mandar a donde
 * casi no se vende, un proveedor que no llega a su mínimo, un pronóstico que acierta poco en una compra grande, una cantidad
 * del dueño muy por encima de lo recomendado. Después la IA (el mismo camino que el vigilante: WatchAi) lee el resumen del
 * plan y esos avisos, marca lo raro y explica el porqué de lo más grande. Solo avisa: no cambia nada. Automática al llegar
 * a «Aprobar», sin tope (dueño: «no le pongas tope a la revisión con IA»); la misma versión del plan no se pregunta dos
 * veces (caché). Sin clave (esta PC) sale un ejemplo; si la IA falla, quedan los avisos con números. Va sin datos de
 * clientes: solo productos, almacenes y números.
 *
 * Plan «.227» (ia-6; dueño, 14/12/2026: «el texto de la IA del plan pasa por el control de números; sus avisos marcados como
 * «de la IA»»; 15/12/2026, pregunta 2 (A): solo $ y %): lo que escribe la IA pasa por el mismo control de los reportes
 * (Metrics\Reports\TextCheck: montos en $ y porcentajes que no están en lo que leyó). Lo que no está sale en 'unknown_numbers'
 * y la pantalla lo avisa en rojo. Por eso el resumen que lee lleva los montos escritos como en la pantalla ("$1.234,50") y los
 * porcentajes con "%". El control no revisa cantidades sueltas (piezas, días). Se corre cada vez (no cuesta), también con la
 * respuesta guardada.
 */
class PlanReviewer
{
    public function __construct(private WatchAi $ai)
    {
    }

    /** @return array{checks: array, ai: ?array, source: string, unknown_numbers: string[]} */
    public function review(array $plan): array
    {
        $checks = $this->checks($plan);
        $input = json_encode($this->summary($plan, $checks), JSON_UNESCAPED_UNICODE);
        if (!WatchAi::available()) {
            return ['checks' => $checks, 'ai' => $this->example($plan), 'source' => 'example', 'unknown_numbers' => []];
        }
        $ai = Cache::remember('plan-review:' . md5((string) $input), now()->addHours(12), fn () => $this->ai->ask('revision_plan', self::INSTRUCTIONS, self::SCHEMA, (string) $input) ?? false);

        return ['checks' => $checks, 'ai' => $ai ?: null, 'source' => $ai ? 'ai' : 'error',
            'unknown_numbers' => $ai ? TextCheck::unknown($this->written($ai), (string) $input) : []]; // plan «.227»
    }

    /** Plan «.227» (ia-6): todo lo que escribió la IA (el resumen, sus avisos y el porqué), para el control de números. */
    private function written(array $ai): string
    {
        return implode("\n", array_merge([(string) ($ai['resumen'] ?? '')], array_map(fn ($x) => (string) ($x['texto'] ?? ''), (array) ($ai['avisos'] ?? [])),
            array_map(fn ($x) => (string) ($x['texto'] ?? ''), (array) ($ai['porque'] ?? []))));
    }

    /** Los avisos con números: [level (alto, medio, bajo), product, text], sin repetir producto y aviso. */
    public function checks(array $plan): array
    {
        $out = [];
        $linesBySku = [];
        foreach ($plan['lines'] as $l) {
            $linesBySku["{$l['product_id']}|" . (int) $l['variant_id']][] = $l;
        }
        $name = fn ($x) => $x['product'] . (!empty($x['variant']) ? " {$x['variant']}" : '');
        foreach ($plan['purchases'] as $p) {
            if ($p['recommended'] <= 0) {
                continue;
            }
            $ls = $linesBySku["{$p['product_id']}|" . (int) $p['variant_id']] ?? [];
            $bad = array_values(array_filter($ls, fn ($l) => ($l['cpa']['health'] ?? null) === 'negative'));
            if ($bad) {
                $c = $bad[0]['cpa'];
                $out["cpa|{$p['product_id']}"] = ['level' => 'alto', 'product' => $p['product'],
                    'text' => "Compras {$p['recommended']} de {$name($p)} con el CPA encima del BE (" . self::money($c['meta_cpa']) . ' contra ' . self::money($c['break_even']) . '): estás metiendo plata en algo que hoy pierde.'];
            }
            $target = (float) ($ls[0]['target_days'] ?? 0);
            if ($target > 0 && ($p['days_after'] ?? 0) > 3 * $target) {
                $out["exceso|{$p['product_id']}|{$p['variant_id']}"] = ['level' => 'medio', 'product' => $p['product'],
                    'text' => "Esta compra de {$name($p)} te deja " . self::num((float) $p['days_after']) . ' días de stock: más del triple de lo que pediste (' . self::num($target) . ').'];
            }
            $acc = $p['accuracy'] ?? null;
            if ($acc !== null && $acc < 50 && ($p['accuracy_days'] ?? 0) >= PlanMeasure::MIN_DAYS && ($p['recommended'] >= 20 || ($p['cost_usd'] ?? 0) >= 200)) {
                $out["acierta|{$p['product_id']}"] = ['level' => 'medio', 'product' => $p['product'],
                    'text' => "El pronóstico de {$name($p)} acierta solo el {$acc} %: compra con cuidado."];
            }
            if (!empty($p['fixed']) && $p['ideal'] > 0 && $p['recommended'] > 1.5 * $p['ideal']) {
                $out["tuyo|{$p['product_id']}|{$p['variant_id']}"] = ['level' => 'bajo', 'product' => $p['product'],
                    'text' => "Pusiste {$p['recommended']} de {$name($p)}; el sistema recomendaba {$p['ideal']}."];
            }
        }
        $lineAt = [];
        foreach ($plan['lines'] as $l) {
            $lineAt["{$l['warehouse_id']}|{$l['product_id']}|" . (int) $l['variant_id']] = $l;
        }
        foreach ($plan['transfers'] as $t) {
            $to = $lineAt["{$t['to_warehouse_id']}|{$t['product_id']}|" . (int) $t['variant_id']] ?? null;
            $month = $to ? (int) round(((float) ($to['d30'] ?? 0)) * 30) : 0;
            if ($t['quantity'] >= 5 && $month < 3) {
                $out["poco|{$t['to_warehouse_id']}|{$t['product_id']}"] = ['level' => 'medio', 'product' => $t['product'],
                    'text' => "Mandas {$t['quantity']} de {$name($t)} a {$t['to']}, que en 30 días vendió {$month}."];
            }
        }
        foreach ($plan['suppliers'] ?? [] as $s) {
            if (!$s['reached'] && ($s['min_units'] || $s['min_usd'])) {
                $out["minimo|{$s['supplier_id']}"] = ['level' => 'medio', 'product' => $s['supplier'],
                    'text' => "Lo de {$s['supplier']} no llega a su mínimo: faltan " . implode(' y ', array_filter([$s['missing_units'] ? "{$s['missing_units']} piezas" : '',
                        $s['missing_usd'] ? self::money($s['missing_usd']) : ''])) . '.'];
            }
        }
        $order = ['alto' => 0, 'medio' => 1, 'bajo' => 2];
        $out = array_values($out);
        usort($out, fn ($a, $b) => $order[$a['level']] <=> $order[$b['level']]);

        return $out;
    }

    /** Lo que lee la IA: los totales, lo más grande del plan y los avisos con números (sin datos de clientes). */
    private function summary(array $plan, array $checks): array
    {
        $linesBySku = [];
        foreach ($plan['lines'] as $l) {
            $linesBySku["{$l['product_id']}|" . (int) $l['variant_id']][] = $l;
        }
        $purchases = array_filter($plan['purchases'], fn ($p) => $p['recommended'] > 0);
        usort($purchases, fn ($a, $b) => ($b['cost_usd'] ?? 0) <=> ($a['cost_usd'] ?? 0) ?: $b['recommended'] <=> $a['recommended']);
        $transfers = $plan['transfers'];
        usort($transfers, fn ($a, $b) => $b['quantity'] <=> $a['quantity']);

        // Plan «.227» (ia-6): los montos y los porcentajes escritos como en la pantalla, para que el control de números los encuentre
        $budget = $plan['budget'] ?? null;
        if (is_array($budget) && isset($budget['total'])) {
            $budget['total'] = self::money((float) $budget['total']);
        }

        return [
            'compras_total_usd' => isset($plan['capital']['required_usd']) ? self::money((float) $plan['capital']['required_usd']) : null,
            'tope_de_dinero' => $budget,
            'compras' => array_map(function ($p) use ($linesBySku) {
                $ls = $linesBySku["{$p['product_id']}|" . (int) $p['variant_id']] ?? [];

                return array_filter([
                    'producto' => $p['product'] . ($p['variant'] ? " {$p['variant']}" : ''), 'comprar' => $p['recommended'], 'ideal' => $p['ideal'],
                    'costo_usd' => $p['cost_usd'] !== null ? self::money((float) $p['cost_usd']) : null, 'proveedor' => $p['supplier'],
                    'alcanza_para_dias' => $p['days_after'] ?? null, 'vende_por_dia' => round(array_sum(array_column($ls, 'forecast_daily')), 2),
                    'acierta_pct' => isset($p['accuracy']) ? "{$p['accuracy']} %" : null,
                    'cpa' => $ls[0]['cpa']['health'] ?? null, 'lo_puso_el_dueno' => !empty($p['fixed']) ?: null,
                    'por_que' => array_slice(array_values(array_unique(array_merge(...array_map(fn ($l) => $l['reasons'], $ls ?: [['reasons' => []]])))), 0, 4),
                ], fn ($v) => $v !== null && $v !== []);
            }, array_slice($purchases, 0, 25)),
            'traslados' => array_map(fn ($t) => ['producto' => $t['product'] . ($t['variant'] ? " {$t['variant']}" : ''), 'de' => $t['from'], 'a' => $t['to'],
                'piezas' => $t['quantity'], 'de_la_compra' => $t['depends_on_purchase']], array_slice($transfers, 0, 15)),
            'avisos_con_numeros' => array_column($checks, 'text'),
        ];
    }

    /** Sin IA (esta PC): un ejemplo con los números del plan, para ver cómo se vería. */
    private function example(array $plan): array
    {
        $buy = array_filter($plan['purchases'], fn ($p) => $p['recommended'] > 0);
        usort($buy, fn ($a, $b) => $b['recommended'] <=> $a['recommended']);
        $pieces = array_sum(array_column($buy, 'recommended'));

        return [
            'resumen' => 'Ejemplo (en esta copia no hay IA): el plan compra ' . $pieces . ' piezas por ' . self::money($plan['capital']['required_usd'] ?? 0)
                . ' y hace ' . count($plan['transfers']) . ' traslados.',
            'avisos' => [],
            'porque' => array_map(fn ($p) => ['producto' => $p['product'] . ($p['variant'] ? " {$p['variant']}" : ''),
                'texto' => 'Compra ' . $p['recommended'] . ($p['days_after'] !== null ? ' para que alcance unos ' . self::num((float) $p['days_after']) . ' días' : '') . '.'], array_slice($buy, 0, 3)),
        ];
    }

    private const INSTRUCTIONS = <<<'TXT'
Eres quien revisa el plan de reabastecimiento de una tienda en Venezuela antes de que el dueño lo apruebe. El dueño no
programa: escribe en español simple, con frases cortas y números. Usa SOLO los números de la entrada; no inventes nada.
Marca solo lo que de verdad parece raro o arriesgado (máximo 6 avisos), del más grave al menos: comprar algo que hoy pierde
plata, comprar mucho más de lo que se vende, mandar mercancía a donde casi no se vende, un pronóstico que acierta poco en una
compra grande, una cantidad que puso el dueño muy distinta de la recomendada. Los "avisos_con_numeros" ya los ve el dueño: no
los repitas palabra por palabra; agrega solo lo que ellos no dicen. Después explica en una frase el porqué de las 3 compras o
traslados más grandes (usa "por_que" de cada una). Nunca propongas cambiar reglas ni hagas cuentas nuevas. Si nombras un
monto o un porcentaje, cópialo tal como viene en la entrada.
TXT;

    private const SCHEMA = [
        'type' => 'object', 'additionalProperties' => false, 'required' => ['resumen', 'avisos', 'porque'],
        'properties' => [
            'resumen' => ['type' => 'string', 'description' => 'Dos frases: qué hace el plan y si hay algo que mirar antes de aprobar.'],
            'avisos' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['producto', 'texto', 'nivel'],
                'properties' => ['producto' => ['type' => 'string'], 'texto' => ['type' => 'string'], 'nivel' => ['type' => 'string', 'enum' => ['alto', 'medio', 'bajo']]]]],
            'porque' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['producto', 'texto'],
                'properties' => ['producto' => ['type' => 'string'], 'texto' => ['type' => 'string']]]],
        ],
    ];

    private static function money(?float $v): string
    {
        return $v === null ? '—' : '$' . number_format($v, 2, ',', '.');
    }

    private static function num(float $v): string
    {
        return floor($v) == $v ? (string) (int) $v : number_format($v, 1, ',', '.');
    }
}
