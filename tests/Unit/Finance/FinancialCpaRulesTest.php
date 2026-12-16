<?php

use App\Services\Finance\FinancialCpa;

// CPA objetivo y break-even reales (pedido del dueño, 2026-10-30): gastos fijos adentro, utilidad después de los fijos,
// la cohorte más prudente entre 7 y 28 días y, para una ciudad sin muestra, el número de su producto.

/** Una semana como la de FlexiStep del 17 al 23-10: $27,40 cobrados y $7,88 de costos por entrega (envíos completados). */
function flexistepWeek(array $over = []): array
{
    return $over + ['created' => 199, 'delivered' => 92, 'revenue' => 2520.80, 'variable' => 724.96, 'other_variable' => 0.0,
        'cogs' => 250.24, 'purchases' => 195, 'spend' => 763.36];
}

describe('El % de gastos fijos', function () {
    it('usa el mínimo mientras lo real sea menor', function () {
        $f = FinancialCpa::fixedPct(1000, 20000, 10);
        expect($f['pct'])->toBe(10.0)->and($f['source'])->toBe('minimum')->and($f['real_pct'])->toBe(5.0);
    });

    it('usa lo real cuando pasa del mínimo', function () {
        $f = FinancialCpa::fixedPct(3000, 20000, 10);
        expect($f['pct'])->toBe(15.0)->and($f['source'])->toBe('real');
    });

    it('sin ventas no hay % real: queda el mínimo; y nunca pasa del 100 %', function () {
        expect(FinancialCpa::fixedPct(500, 0, 10))->toMatchArray(['pct' => 10.0, 'source' => 'minimum', 'real_pct' => null]);
        expect(FinancialCpa::fixedPct(5000, 1000, 10)['pct'])->toBe(100.0);
    });
});

describe('El objetivo y el break-even', function () {
    it('apartan los gastos fijos y dejan la utilidad después de ellos (cálculo a mano)', function () {
        $e = FinancialCpa::economics(flexistepWeek(), 10, ['type' => 'sales', 'pct' => 20]);
        // Quedan 2520,80 − 724,96 − 252,08 (10 %) = 1543,76 → ÷ 195 compras de Meta
        expect($e['break_even'])->toBe(7.92)
            ->and($e['target'])->toBe(5.33)            // (1543,76 − 504,16 de utilidad) ÷ 195
            ->and($e['fully_loaded'])->toBe(7.92)      // ya incluye los gastos fijos
            ->and($e['meta_cpa'])->toBe(3.91)
            ->and($e['effectiveness'])->toBe(46.23)
            ->and($e['viable'])->toBeTrue();
    });

    it('suma los otros variables a los costos', function () {
        $e = FinancialCpa::economics(flexistepWeek(['other_variable' => 195.0]), 10, ['type' => 'sales', 'pct' => 20]);
        expect($e['variable_costs'])->toBe(919.96)->and($e['break_even'])->toBe(6.92);
    });

    it('con la utilidad sobre el costo usa el costo del producto', function () {
        $e = FinancialCpa::economics(flexistepWeek(), 10, ['type' => 'cost', 'pct' => 20]);
        expect($e['target'])->toBe(7.66); // (1543,76 − 50,05) ÷ 195
    });

    it('si no queda nada para publicidad: $0 y no viable (§68)', function () {
        $e = FinancialCpa::economics(['created' => 10, 'delivered' => 5, 'revenue' => 100, 'variable' => 90, 'cogs' => 40, 'purchases' => 8, 'spend' => 20],
            10, ['type' => 'sales', 'pct' => 20]);
        expect($e['break_even'])->toBe(0.0)->and($e['target'])->toBe(0.0)->and($e['viable'])->toBeFalse();
    });

    it('sin compras de Meta no hay CPA', function () {
        $e = FinancialCpa::economics(flexistepWeek(['purchases' => 0]), 10, ['type' => 'sales', 'pct' => 20]);
        expect($e['break_even'])->toBeNull()->and($e['target'])->toBeNull()->and($e['meta_cpa'])->toBeNull()->and($e['viable'])->toBeNull();
    });
});

// panel-y-reportes-3 (dueño, 14/12/2026: repartir): un gasto cargado solo a una ciudad se reparte entre los productos de esa
// ciudad, y uno cargado solo a un producto entre sus ciudades, según los pedidos que cuentan para el C y el BE.
describe('Los gastos de una sola ciudad o de un solo producto', function () {
    $cells = function () {
        $out = [];
        foreach ([[1, 4, 30], [1, 3, 10], [2, 4, 10]] as [$p, $c, $n]) { // Comprimax (1) en Carabobo (4) y Aragua (3); FlexiStep (2) en Carabobo
            $out["{$p}|{$c}"] = ['created' => $n] + FinancialCpa::emptyCell($p, $c);
        }

        return $out;
    };
    $items = [
        ['product_id' => null, 'city_id' => 4, 'amount_usd' => 40.0],   // solo Carabobo
        ['product_id' => 1, 'city_id' => null, 'amount_usd' => 20.0],   // solo Comprimax
        ['product_id' => 1, 'city_id' => 3, 'amount_usd' => 6.0],      // Comprimax en Aragua (los dos)
        ['product_id' => null, 'city_id' => 9, 'amount_usd' => 15.0],   // solo Zulia, sin pedidos
        ['product_id' => 7, 'city_id' => null, 'amount_usd' => 12.0],   // solo Termafit, sin pedidos
        ['product_id' => null, 'city_id' => null, 'amount_usd' => 99.0], // general: va a los gastos fijos, no aquí
    ];

    it('encendido: la ciudad entre sus productos y el producto entre sus ciudades, según sus pedidos', function () use ($cells, $items) {
        $r = FinancialCpa::spread($cells(), $items, true);
        $v = array_map(fn ($c) => round($c['other_variable'], 2), $r['cells']);

        expect($v)->toBe(['1|4' => 45.0, '1|3' => 11.0, '2|4' => 10.0])  // 40 × 30/40 + 20 × 30/40; 20 × 10/40 + 6; 40 × 10/40
            ->and(round(array_sum($v), 2))->toBe(66.0)
            ->and($r['unassigned'])->toBe(15.0)                             // Zulia no tuvo pedidos: no le toca a nadie
            ->and($r['product_only'])->toBe([7 => 12.0]);                   // Termafit sin pedidos: queda en el número del producto
        expect(66.0 + 15.0 + 12.0)->toBe(40.0 + 20.0 + 6.0 + 15.0 + 12.0);
    });

    it('apagado: como antes (lo de solo una ciudad no entra; lo de solo un producto, solo en el producto)', function () use ($cells, $items) {
        $r = FinancialCpa::spread($cells(), $items, false);

        expect(array_map(fn ($c) => round($c['other_variable'], 2), $r['cells']))->toBe(['1|4' => 0.0, '1|3' => 6.0, '2|4' => 0.0])
            ->and($r['product_only'])->toBe([1 => 20.0, 7 => 12.0])
            ->and($r['unassigned'])->toBe(0.0);
    });

    it('un gasto de producto y ciudad sin celda todavía la crea (como antes)', function () {
        $r = FinancialCpa::spread([], [['product_id' => 5, 'city_id' => 2, 'amount_usd' => 8.0]], true);

        expect($r['cells']['5|2']['other_variable'])->toBe(8.0)->and($r['cells']['5|2']['created'])->toBe(0);
    });

    it('con lo repartido, el BE y el C bajan', function () {
        $e = FinancialCpa::economics(flexistepWeek(['other_variable' => 45.0]), 10, ['type' => 'sales', 'pct' => 20]);
        // 2520,80 − 769,96 − 252,08 = 1498,76 ÷ 195 = 7,69; (1498,76 − 504,16) ÷ 195 = 5,10 (sin repartir: 7,92 y 5,33)
        expect($e['variable_costs'])->toBe(769.96)->and($e['break_even'])->toBe(7.69)->and($e['target'])->toBe(5.1);
    });
});

describe('Qué cohorte vale', function () {
    // .101: la muestra son los pedidos terminados; aquí, uno por compra salvo que se diga otra cosa
    $e = fn (float $purchases, ?float $target, ?float $be = null, ?int $closed = null) => ['purchases' => $purchases, 'target' => $target,
        'break_even' => $be ?? $target, 'closed' => $closed ?? (int) $purchases];

    it('con muestra en 7 días, la más prudente de las dos', function () use ($e) {
        expect(FinancialCpa::pick($e(40, 5.33, 7.92), $e(160, 6.10, 8.80), 30))->toBe('short');  // la semana empeoró: se nota ya
        expect(FinancialCpa::pick($e(40, 6.10, 8.80), $e(160, 4.90, 7.10), 30))->toBe('long');   // mejoró: no se confía todavía
        expect(FinancialCpa::pick($e(40, 5.33), null, 30))->toBe('short');
    });

    it('con pocas compras en 7 días usa los 28', function () use ($e) {
        expect(FinancialCpa::pick($e(12, 3.00), $e(50, 5.00), 30))->toBe('long');
    });

    it('una ciudad sin muestra en ninguna usa su producto', function () use ($e) {
        expect(FinancialCpa::pick($e(5, 9.00), $e(20, 8.00), 30, $e(300, 5.50)))->toBe('product');
    });

    it('sin producto, la que tenga datos', function () use ($e) {
        expect(FinancialCpa::pick($e(5, 9.00), $e(20, 8.00), 30))->toBe('long');
        expect(FinancialCpa::pick($e(3, 9.00), null, 30))->toBe('short');
        expect(FinancialCpa::pick(null, $e(0, null), 30))->toBe('long');
    });

    it('con mínimo 0 basta una compra', function () use ($e) {
        expect(FinancialCpa::pick($e(1, 2.00), $e(4, 3.00), 0))->toBe('short');
    });

    it('una ciudad con pocas compras nunca queda más generosa que su producto (Comprimax en Aragua, 2026-11-02)', function () use ($e) {
        // 7 días: 23 compras (C $3,77, BE $6,31); 28 días: 38 compras con C $16,22 y BE $26,05; el producto: C $4,66, BE $7,31
        expect(FinancialCpa::pick($e(23, 3.77, 6.31), $e(38, 16.22, 26.05), 30, $e(149, 4.66, 7.31)))->toBe('product');
        // Si sus 28 días son más prudentes que el producto, valen los suyos
        expect(FinancialCpa::pick($e(23, 3.77, 6.31), $e(38, 3.90, 6.50), 30, $e(149, 4.66, 7.31)))->toBe('long');
    });

    it('con muestra en 7 días la ciudad usa la suya aunque sea más generosa que el producto (Caracas)', function () use ($e) {
        expect(FinancialCpa::pick($e(70, 5.97, 9.01), $e(110, 7.50, 11.00), 30, $e(149, 4.66, 7.31)))->toBe('short');
    });

    it('.101: cuentan los pedidos terminados, no las compras de Meta (Termafit: 35 compras, 17 terminados)', function () use ($e) {
        // Con 35 compras pero 17 pedidos terminados no hay muestra: queda la que tenga datos (y Meta Ads usa la referencia)
        expect(FinancialCpa::pick($e(35, 4.13, 6.23, 17), $e(35, 4.13, 6.23, 17), 30))->toBe('long')
            ->and(FinancialCpa::pick($e(35, 4.13, 6.23, 17), $e(60, 5.00, 7.00, 45), 30))->toBe('long')
            ->and(FinancialCpa::pick($e(35, 4.13, 6.23, 30), null, 30))->toBe('short');
    });
});

describe('Comprimax con los números reales del 2026-11-02', function () {
    $margen = ['type' => 'sales', 'pct' => 20];

    it('el producto (21 al 27/10): C $4,66 y BE $7,31', function () use ($margen) {
        $e = FinancialCpa::economics(['created' => 155, 'delivered' => 53, 'revenue' => 1974, 'variable' => 687.88, 'cogs' => 0, 'purchases' => 149, 'spend' => 780.10], 10, $margen);
        expect($e['target'])->toBe(4.66)->and($e['break_even'])->toBe(7.31);
    });

    it('Aragua en su última semana: C $3,77 y BE $6,31', function () use ($margen) {
        $e = FinancialCpa::economics(['created' => 22, 'delivered' => 8, 'revenue' => 292, 'variable' => 117.74, 'cogs' => 0, 'purchases' => 23, 'spend' => 215.05], 10, $margen);
        expect($e['target'])->toBe(3.77)->and($e['break_even'])->toBe(6.31);
    });
});
