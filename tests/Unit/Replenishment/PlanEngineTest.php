<?php

use App\Services\Replenishment\PlanEngine;
use Tests\Support\PlanFixture;

// .209 (dueño, 05/12/2026, «apruebo»): lo que hace hoy el motor del plan, fijado con números exactos. Si una versión de
// después lo cambia, estas pruebas lo dicen (y se actualizan a propósito, con la ficha de esa versión).

/** [producto, almacén que recibe, ideal, recomendada] de cada compra y [origen, destino, producto, piezas, depende de compra] de cada traslado. */
function peResumen(PlanFixture $f): array
{
    $plan = (new PlanEngine())->compute($f->in);

    return [
        'compras' => array_map(fn ($p) => [$p['product_id'], $p['receiving_warehouse_id'], $p['ideal'], $p['recommended']], $plan['purchases']),
        'traslados' => array_map(fn ($t) => [$t['from_warehouse_id'], $t['to_warehouse_id'], $t['product_id'], $t['quantity'], $t['depends_on_purchase']], $plan['transfers']),
    ];
}

it('un almacén: con 10 disponibles y 2 por día, 7 días de cobertura y 1 de seguridad, se compran 6', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->product(50)->stock(1, 50, 10)->sells(1, 50, 2);
    expect(peResumen($f))->toBe(['compras' => [[50, 1, 6, 6]], 'traslados' => []]);
});

it('primero traslados: lo que sobra en un almacén de la misma ciudad se manda antes de comprar', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->warehouse(2, 1)->product(50)->stock(1, 50, 40)->sells(1, 50, 1)->stock(2, 50, 0)->sells(2, 50, 2);
    expect(peResumen($f))->toBe(['compras' => [], 'traslados' => [[1, 2, 50, 16, false]]]);
});

it('nunca manda a una ciudad donde el producto no se vende', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->warehouse(2, 2)->product(50, ['cities' => [2 => false]])->stock(1, 50, 40)->sells(1, 50, 1)->stock(2, 50, 0)->sells(2, 50, 2);
    expect(peResumen($f))->toBe(['compras' => [], 'traslados' => []]);
});

it('en liquidación no se compra (la ideal se calcula igual)', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->product(50, ['status' => 'liquidation'])->stock(1, 50, 2)->sells(1, 50, 2);
    expect(peResumen($f))->toBe(['compras' => [[50, 1, 14, 0]], 'traslados' => []]);
});

it('la compra llega al almacén que recibe y de ahí se reparte con traslados que esperan la compra', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->warehouse(2, 1)->product(50)->stock(1, 50, 0)->sells(1, 50, 1)->stock(2, 50, 0)->sells(2, 50, 3);
    expect(peResumen($f))->toBe(['compras' => [[50, 1, 32, 32]], 'traslados' => [[1, 2, 50, 24, true]]]);
});

it('la misma entrada da siempre la misma salida', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->warehouse(2, 1)->product(50)->stock(1, 50, 3)->sells(1, 50, 1.5)->stock(2, 50, 1)->sells(2, 50, 2.5);
    expect(peResumen($f))->toBe(peResumen($f));
});
