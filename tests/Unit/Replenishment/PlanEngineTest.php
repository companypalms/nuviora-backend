<?php

use App\Services\Replenishment\PlanEngine;
use Tests\Support\PlanFixture;

// .209 (dueño, 05/12/2026, «apruebo»): lo que hace hoy el motor del plan, fijado con números exactos. Si una versión de
// después lo cambia, estas pruebas lo dicen (y se actualizan a propósito, con la ficha de esa versión).
// .211: el proveedor de PlanFixture tarda 3 días, así que la compra cubre 3 + 7 + 1 = 11 días de venta (antes, 8). Cada
// prueba que cambió dice su número de antes.

/** [producto, almacén que recibe, ideal, recomendada] de cada compra y [origen, destino, producto, piezas, depende de compra] de cada traslado. */
function peResumen(PlanFixture $f): array
{
    $plan = (new PlanEngine())->compute($f->in);

    return [
        'compras' => array_map(fn ($p) => [$p['product_id'], $p['receiving_warehouse_id'], $p['ideal'], $p['recommended']], $plan['purchases']),
        'traslados' => array_map(fn ($t) => [$t['from_warehouse_id'], $t['to_warehouse_id'], $t['product_id'], $t['quantity'], $t['depends_on_purchase']], $plan['transfers']),
    ];
}

it('un almacén: con 10 disponibles, 2 por día, 4 días de espera, 7 de cobertura y 1 de seguridad, se compran 14 (antes 6)', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->product(50, [], 1, 4)->stock(1, 50, 10)->sells(1, 50, 2);
    expect(peResumen($f))->toBe(['compras' => [[50, 1, 14, 14]], 'traslados' => []]);
    $plan = (new PlanEngine())->compute($f->in);
    expect($plan['lines'][0]['reasons'])->toContain('Llega en 4 días; ese día te quedan 2');
});

it('primero traslados: lo que sobra en un almacén de la misma ciudad se manda antes de comprar (antes 16)', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->warehouse(2, 1)->product(50)->stock(1, 50, 40)->sells(1, 50, 1)->stock(2, 50, 0)->sells(2, 50, 2);
    expect(peResumen($f))->toBe(['compras' => [], 'traslados' => [[1, 2, 50, 22, false]]]);
});

it('nunca manda a una ciudad donde el producto no se vende', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->warehouse(2, 2)->product(50, ['cities' => [2 => false]])->stock(1, 50, 40)->sells(1, 50, 1)->stock(2, 50, 0)->sells(2, 50, 2);
    expect(peResumen($f))->toBe(['compras' => [], 'traslados' => []]);
});

it('en liquidación no se compra (la ideal se calcula igual; antes 14)', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->product(50, ['status' => 'liquidation'])->stock(1, 50, 2)->sells(1, 50, 2);
    expect(peResumen($f))->toBe(['compras' => [[50, 1, 20, 0]], 'traslados' => []])
        // .216: con el ideal en la nota, por si consigue más unidades
        ->and((new PlanEngine())->compute($f->in)['purchases'][0]['reason'])->toBe('Producto en liquidación: no se compra (§13); lo ideal serían 20, por si consigues más');
});

it('la compra llega al almacén que recibe y de ahí se reparte con traslados que esperan la compra (antes 32 y 24)', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->warehouse(2, 1)->product(50)->stock(1, 50, 0)->sells(1, 50, 1)->stock(2, 50, 0)->sells(2, 50, 3);
    expect(peResumen($f))->toBe(['compras' => [[50, 1, 44, 44]], 'traslados' => [[1, 2, 50, 33, true]]]);
});

it('la misma entrada da siempre la misma salida', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->warehouse(2, 1)->product(50)->stock(1, 50, 3)->sells(1, 50, 1.5)->stock(2, 50, 1)->sells(2, 50, 2.5);
    expect(peResumen($f))->toBe(peResumen($f));
});

// .210 (dueño, 05/12/2026, «apruebo»): los días sin stock no cuentan como "no se vendió"; la primera compra la decide el dueño.

it('un producto agotado 3 de 7 días: lo entregado se divide entre los 4 días con stock, no entre 7', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->product(50, ['history_days' => 7])->stock(1, 50, 0);
    foreach ([1, 2, 3, 4] as $ago) {
        $f->in['delivered']['1|50|0'][$ago] = 2;
    }
    $sin = peResumen($f);
    $f->stockout(1, 50, [5, 6, 7]);
    $con = peResumen($f);
    expect($sin['compras'])->toBe([[50, 1, 13, 13]])         // 8 en 7 días = 1,14 por día × 11 días (.210: × 8 = 9)
        ->and($con['compras'])->toBe([[50, 1, 22, 22]]);    // 8 en 4 días = 2 por día × 11 días (.210: × 8 = 16)
    $plan = (new PlanEngine())->compute($f->in);
    expect(implode(' ', $plan['lines'][0]['reasons']))->toContain('3 días sin stock en 30: no cuentan como «no se vendió»');
});

// Plan «.227» (inventario-1; dueño, 14/12/2026: «el plan cuenta los días sin stock talla por talla»)
it('una talla agotada 3 de 7 días cuenta sus días sin stock aunque las otras tallas tengan (plan «.227»)', function () {
    // la S tiene 50 y no vende; la 3XL está en 0 y entregó 2 por día los días 1 a 4
    $f = (new PlanFixture())->warehouse(1, 1)->product(60, ['history_days' => 7])->size(1, 60, 601, 'S', 50, 0)->size(1, 60, 603, '3XL', 0, 0);
    foreach ([1, 2, 3, 4] as $ago) {
        $f->in['delivered']['1|60|603'][$ago] = 2;
    }
    $f->stockout(1, 60, [10, 11]);                           // el producto entero (lo de antes): la talla no lo hereda
    expect(peResumen($f)['compras'])->toBe([[60, 1, 13, 13]]);                  // sin días sin stock de la talla: 8 en 7 días × 11
    $f->sizeStockout(1, 60, 603, [5, 6, 7]);
    expect(peResumen($f)['compras'])->toBe([[60, 1, 22, 22]]);                  // 8 en 4 días = 2 por día × 11
    $lines = collect((new PlanEngine())->compute($f->in)['lines'])->keyBy('variant');
    expect(implode(' ', $lines['3XL']['reasons']))->toContain('3 días sin stock en 30: no cuentan como «no se vendió»')
        ->and(implode(' ', $lines['S']['reasons']))->not->toContain('días sin stock');
});

it('la primera compra (en testeo o nunca comprado) ya viene con su ideal y una nota para revisarla (.216; antes en 0)', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->product(50, ['first_purchase' => true])->stock(1, 50, 10)->sells(1, 50, 2);
    $plan = (new PlanEngine())->compute($f->in);
    expect([$plan['purchases'][0]['ideal'], $plan['purchases'][0]['recommended']])->toBe([12, 12])  // .210: 6
        ->and($plan['purchases'][0]['reason'])->toBe('Primera compra: revisa la cantidad antes de aprobar');
});

it('el estado más estricto entre Reabastecimiento y Meta Ads', function () {
    expect(\App\Services\Replenishment\PlanData::strictest('active', 'liquidation'))->toBe('liquidation')
        ->and(\App\Services\Replenishment\PlanData::strictest('active', 'abandoned'))->toBe('discontinued')
        ->and(\App\Services\Replenishment\PlanData::strictest('active', 'paused'))->toBe('paused')
        ->and(\App\Services\Replenishment\PlanData::strictest('liquidation', 'paused'))->toBe('liquidation')
        ->and(\App\Services\Replenishment\PlanData::strictest('active', 'normal'))->toBe('active');
});

// .211 (dueño, 05/12/2026, «apruebo»): las cuentas con el tiempo.

it('si se acaba antes de que llegue la compra, los clientes de esos días esperan y se compran también; la línea lo dice', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->product(50, [], 1, 4)->stock(1, 50, 4)->sells(1, 50, 2);
    expect(peResumen($f)['compras'])->toBe([[50, 1, 20, 20]]);   // 16 para los 8 días + 4 de los 2 días sin stock
    $reasons = (new PlanEngine())->compute($f->in)['lines'][0]['reasons'];
    expect($reasons)->toContain('Llega en 4 días; ese día no te queda nada')
        ->and($reasons)->toContain('Incluye 4 de clientes que esperan')
        ->and($reasons)->toContain('Aunque compres hoy, te quedas 2 días sin stock antes de que llegue: busca un traslado');
});

it('los pedidos en «Sin Stock» de un producto que se quedó sin stock hace 14 días o menos cuentan completos', function () {
    // se acabó hace 5 días; vendía 2 por día con stock; 12 clientes esperan; el proveedor tarda 4 días
    $f = (new PlanFixture())->warehouse(1, 1)->product(50, [], 1, 4)->stock(1, 50, 0)->stockout(1, 50, [1, 2, 3, 4, 5])
        ->waiting(1, 50, 12)->lastStock(1, 50, 5);
    for ($ago = 6; $ago <= 30; $ago++) {
        $f->in['delivered']['1|50|0'][$ago] = 2;
    }
    expect(peResumen($f)['compras'])->toBe([[50, 1, 36, 36]]);   // 12 que esperan + 8 mientras llega + 16 para los 8 días
    $plan = (new PlanEngine())->compute($f->in);
    expect($plan['lines'][0]['reasons'])->toContain('Incluye 20 de clientes que esperan')
        ->and(implode(' ', $plan['lines'][0]['reasons']))->not->toContain('Demanda bajando')  // la tendencia, con los días con stock
        ->and($plan['purchases'][0]['explanation'])->toContain('Incluye 20 de clientes que esperan.');
});

it('con más de 14 días sin stock, los pedidos en «Sin Stock» cuentan por lo que de verdad se entrega', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->product(50, ['sin_stock_pct' => 50])->stock(1, 50, 0)->waiting(1, 50, 10);
    $f->lastStock(1, 50, 20);
    expect(peResumen($f)['compras'])->toBe([[50, 1, 5, 5]]);
    expect((new PlanEngine())->compute($f->in)['lines'][0]['reasons'])->toContain('Lleva más de 14 días sin stock: lo de «Sin Stock» cuenta al 50 %');
    $f->lastStock(1, 50, 10);
    expect(peResumen($f)['compras'])->toBe([[50, 1, 10, 10]]);
});

it('lo que ya viene cuenta el día que llega: si llega después del plazo no cuenta, y si llega tarde no tapa el hueco', function () {
    $tarde = (new PlanFixture())->warehouse(1, 1)->product(50, [], 1, 4)->stock(1, 50, 10)->sells(1, 50, 2)->incoming(1, 50, 20, 15);
    expect(peResumen($tarde)['compras'])->toBe([[50, 1, 14, 14]]);
    expect((new PlanEngine())->compute($tarde->in)['lines'][0]['reasons'])->toContain('20 por llegar después del plazo: no cuentan para esta compra');
    // llegan 20 el día 6, pero las 10 se acaban el día 5: se compran 4 para no quedarse sin nada (antes, 0)
    $dia6 = (new PlanFixture())->warehouse(1, 1)->product(50, [], 1, 4)->stock(1, 50, 10)->sells(1, 50, 2)->incoming(1, 50, 20, 6);
    expect(peResumen($dia6)['compras'])->toBe([[50, 1, 4, 4]]);
});

// Plan «.227» (inventario-10; dueño, 14/12/2026: «los traslados que esperan una compra se cuentan recién cuando la compra llega»)
it('lo que viene de una compra por un traslado se cuenta donde va a quedar (plan «.227»)', function () {
    // llegan 20 al 1 en 2 días y de ahí salen 8 al 2 (la misma ciudad)
    $f = (new PlanFixture())->warehouse(1, 1)->warehouse(2, 1)->product(50)->stock(1, 50, 0)->stock(2, 50, 0)
        ->incoming(1, 50, 20, 2)->incoming(1, 50, -8, 2)->incoming(2, 50, 8, 2, 1);
    $lines = collect((new PlanEngine())->compute($f->in)['lines'])->keyBy('warehouse_id');
    expect([$lines[1]['incoming'], $lines[2]['incoming']])->toBe([12, 8]);
});

it('lo que llega al destino de un traslado que espera una compra suma lo que tarda la ruta (plan «.227»)', function () {
    // el 1 y el 2 en dos ciudades, con una ruta de 2 días; el proveedor tarda 3 y llega al 1
    $f = (new PlanFixture())->warehouse(1, 1)->warehouse(2, 2)->product(50)->stock(1, 50, 0)->stock(2, 50, 0)
        ->incoming(1, 50, 20, 11)->incoming(1, 50, -8, 11)->incoming(2, 50, 8, 11, 1);
    $f->in['routes'] = [['id' => 1, 'name' => 'Centro', 'lead_time_days' => 2, 'stops' => [1, 2]]];
    $lines = collect((new PlanEngine())->compute($f->in)['lines'])->keyBy('warehouse_id');
    // al 2 le llega el día 13 (11 + 2 de ruta): pasa su plazo (3 + 2 + 7 = 12); sin sumar la ruta habría contado 8
    expect([$lines[2]['incoming'], $lines[2]['incoming_later']])->toBe([0, 8])
        ->and([$lines[1]['incoming'], $lines[1]['incoming_later']])->toBe([0, 12]);   // 11 pasa el plazo del 1 (3 + 7 = 10)
    $g = (new PlanFixture())->warehouse(1, 1)->warehouse(2, 2)->product(50)->stock(1, 50, 0)->stock(2, 50, 0)
        ->incoming(1, 50, 20, 9)->incoming(1, 50, -8, 9)->incoming(2, 50, 8, 9, 1);
    $g->in['routes'] = $f->in['routes'];
    $lines = collect((new PlanEngine())->compute($g->in)['lines'])->keyBy('warehouse_id');
    expect([$lines[1]['incoming'], $lines[2]['incoming']])->toBe([12, 8]);              // llega a tiempo a los dos
});

it('un almacén solo presta lo que le sobra hoy, no lo que le va a llegar', function () {
    // Valencia tiene 30, vende 2 por día y le llegan 40 en 5 días: presta 18 (antes, 30)
    $f = (new PlanFixture())->warehouse(1, 1)->warehouse(2, 1)->product(50)->stock(1, 50, 30)->sells(1, 50, 2)->incoming(1, 50, 40, 5)
        ->stock(2, 50, 0)->sells(2, 50, 2);
    expect(peResumen($f))->toBe(['compras' => [[50, 1, 4, 4]], 'traslados' => [[1, 2, 50, 18, false], [1, 2, 50, 4, true]]]);
});

it('si no alcanza, se reparte para que todos queden con los mismos días', function () {
    // hay 10 de sobra en el almacén 3; al 1 (0 piezas) y al 2 (2 piezas) les falta, y venden 2 por día cada uno:
    // quedan con 6 y 6 piezas = 3 días cada uno (antes: 10 al 1 y nada al 2 = 5 días y 1 día)
    $f = (new PlanFixture())->warehouse(1, 1)->warehouse(2, 1)->warehouse(3, 1)->product(50)
        ->stock(1, 50, 0)->sells(1, 50, 2)->stock(2, 50, 2)->sells(2, 50, 2)->stock(3, 50, 21)->sells(3, 50, 1);
    expect(peResumen($f))->toBe(['compras' => [[50, 1, 32, 32]], 'traslados' => [[3, 1, 50, 6, false], [3, 2, 50, 4, false], [1, 2, 50, 16, true]]]);
});

it('la compra se calcula una vez por ciudad y se reparte entre sus almacenes', function () {
    // dos agencias de la misma ciudad a las que les faltan 0,65 a cada una (0,15 por día × 11 − 1): entre las dos, 1 pieza
    // (agencia por agencia, redondeando cada una, serían 2)
    $f = (new PlanFixture())->warehouse(1, 1)->warehouse(2, 1)->product(50)->stock(1, 50, 1)->sells(1, 50, 0.15)->stock(2, 50, 1)->sells(2, 50, 0.15);
    expect(peResumen($f))->toBe(['compras' => [[50, 1, 1, 1]], 'traslados' => []]);
});

// .212 (dueño, 05/12/2026, «apruebo»): bultos y el mínimo del proveedor.

it('con bulto de 12 y 33 que hacen falta se compran 3 bultos (36): lo de más se queda donde llega', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->product(50)->stock(1, 50, 0)->sells(1, 50, 3)->pack(50, 12);
    expect(peResumen($f)['compras'])->toBe([[50, 1, 33, 36]]);
    $p = (new PlanEngine())->compute($f->in)['purchases'][0];
    expect($p['pack_note'])->toBe('Bulto de 12: 3 bultos = 36; te sobran 3 (1 día más). Con 2 bultos (24), te faltan 9 (unos 3 días).')
        ->and($p['extra'])->toBe(3);
});

it('con bulto de 100 y 230 que hacen falta se compran 2 (200), y la nota da la otra opción con sus días', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->product(50, [], 1, 15)->stock(1, 50, 0)->sells(1, 50, 10)->pack(50, 100);
    expect(peResumen($f)['compras'])->toBe([[50, 1, 230, 200]]);
    expect((new PlanEngine())->compute($f->in)['purchases'][0]['pack_note'])
        ->toBe('Bulto de 100: 2 bultos = 200; te faltan 30 (unos 3 días). Con 3 bultos (300), te sobran 70 (unos 7 días más).');
});

it('con tallas fijas se piden los bultos que pide la talla que más necesita, y la nota dice lo que sobra de cada una', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->product(60)->size(1, 60, 1, 'S', 6, 1)->size(1, 60, 2, 'M', 5, 1)->size(1, 60, 3, 'L', 2, 1)
        ->size(1, 60, 4, 'XL', 9, 1)->pack(60, 12, [1 => 2, 2 => 4, 3 => 4, 4 => 2]);
    $plan = (new PlanEngine())->compute($f->in);
    $by = [];
    foreach ($plan['purchases'] as $p) {
        $by[$p['variant']] = [$p['ideal'], $p['recommended']];
    }
    ksort($by);
    expect($by)->toBe(['L' => [9, 12], 'M' => [6, 12], 'S' => [5, 6], 'XL' => [2, 6]])
        ->and($plan['purchases'][0]['pack_note'])->toBe('Bulto de 12 (2 S, 4 M, 4 L, 2 XL): 3 bultos = 36; te sobran 1 S, 6 M, 3 L, 4 XL. Con 2 bultos (24), te sobran 2 M, 2 XL; te faltan 1 S, 1 L (1 día).');
});

it('si el bulto baja la compra, las agencias bajan parejo; si la sube, lo de más se queda donde llega', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->warehouse(2, 1)->product(50)->stock(1, 50, 0)->sells(1, 50, 1)->stock(2, 50, 0)->sells(2, 50, 2)->pack(50, 10);
    expect(peResumen($f))->toBe(['compras' => [[50, 1, 33, 30]], 'traslados' => [[1, 2, 50, 20, true]]]); // las dos quedan a 1 día
    $f->pack(50, 12);
    expect(peResumen($f))->toBe(['compras' => [[50, 1, 33, 36]], 'traslados' => [[1, 2, 50, 22, true]]]);
});

it('si lo de un proveedor no llega a su mínimo, se completa con lo que se acaba primero', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->product(50)->stock(1, 50, 0)->sells(1, 50, 3)->minimum(null, 300); // 33 × $5 = $165
    $plan = (new PlanEngine())->compute($f->in);
    expect([$plan['purchases'][0]['ideal'], $plan['purchases'][0]['recommended']])->toBe([33, 60])
        ->and($plan['purchases'][0]['reason'])->toBe('+27 para llegar al mínimo del proveedor')
        ->and($plan['suppliers'][0])->toMatchArray(['units' => 60, 'usd' => 300.0, 'reached' => true, 'filled' => 27]);
    // en piezas, entre dos productos: va al que se acaba primero
    $g = (new PlanFixture())->warehouse(1, 1)->product(50)->product(60)->stock(1, 50, 0)->sells(1, 50, 3)->stock(1, 60, 5)->sells(1, 60, 1)->minimum(50);
    expect(peResumen($g)['compras'])->toBe([[50, 1, 33, 41], [60, 1, 6, 9]]); // 39 + 11 = 50: quedan a 13,7 y 14 días
});

// .213 (dueño, 05/12/2026, «apruebo»): tú corriges, el plan se adapta.

it('si compras 24 en vez de 40, las dos quedan parejas (8 y 8 días) y el traslado a Maracay es de 16', function () {
    // Valencia (recibe) tiene 8 y Maracay 0; venden 2 por día; el proveedor tarda 4 días: 12 días de venta
    $f = (new PlanFixture())->warehouse(1, 1, 'Valencia')->warehouse(2, 2, 'Maracay')->product(50, [], 1, 4)
        ->stock(1, 50, 8)->sells(1, 50, 2)->stock(2, 50, 0)->sells(2, 50, 2);
    $f->in['routes'] = [['id' => 1, 'name' => 'Centro', 'lead_time_days' => 0, 'stops' => [1, 2]]];
    expect(peResumen($f))->toBe(['compras' => [[50, 1, 40, 40]], 'traslados' => [[1, 2, 50, 24, true]]]);
    $f->in['constraints'] = ['purchases' => ['50|0' => 24]];
    expect(peResumen($f))->toBe(['compras' => [[50, 1, 40, 24]], 'traslados' => [[1, 2, 50, 16, true]]]);
    expect((new PlanEngine())->compute($f->in)['purchases'][0]['fixed'])->toBeTrue();
});

it('con un tope de dinero se recorta parejo en días, primero lo que queda con más días', function () {
    // 33 de uno ($165) y 11 de otro ($55) = $220; con $110 quedan 17 y 5 (5,7 y 5 días)
    $f = (new PlanFixture())->warehouse(1, 1)->product(50)->product(60)->stock(1, 50, 0)->sells(1, 50, 3)->stock(1, 60, 0)->sells(1, 60, 1);
    $f->in['constraints'] = ['budget' => 110];
    $plan = (new PlanEngine())->compute($f->in);
    expect(array_map(fn ($p) => [$p['product_id'], $p['ideal'], $p['recommended']], $plan['purchases']))->toBe([[50, 33, 17], [60, 11, 5]])
        ->and($plan['capital']['required_usd'])->toBe(110.0)
        ->and($plan['budget'])->toMatchArray(['total' => 110.0, 'cut' => 22, 'days_full' => 11, 'days_with_cap' => 6]);
    // lo que fijó el dueño no se recorta: se recorta lo otro
    $f->in['constraints'] = ['budget' => 110, 'purchases' => ['60|0' => 11]];
    expect(peResumen($f)['compras'])->toBe([[50, 1, 33, 11], [60, 1, 11, 11]]);
});

it('un traslado fijado va tal cual y uno quitado ya no se propone', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->warehouse(2, 1)->warehouse(3, 1)->product(50)
        ->stock(1, 50, 0)->sells(1, 50, 2)->stock(2, 50, 2)->sells(2, 50, 2)->stock(3, 50, 21)->sells(3, 50, 1);
    $f->in['constraints'] = ['fixed_transfers' => ['3|2|50|0' => 8]];
    expect(peResumen($f)['traslados'])->toBe([[3, 2, 50, 8, false], [3, 1, 50, 2, false], [1, 2, 50, 12, true]]); // los dos quedan con 22 = 11 días
    $f->in['constraints'] = ['forbidden_transfers' => ['3|1|50|0']];
    expect(peResumen($f)['traslados'])->toBe([[3, 2, 50, 10, false], [1, 2, 50, 10, true]]);
});

it('quitar el traslado del stock no quita el de la compra (y al revés): van del mismo almacén, pero son dos cosas', function () {
    // el que recibe (1) tiene 8 y no vende; el 2 vende 2 por día: se mandan 8 del stock y 16 de la compra
    $f = (new PlanFixture())->warehouse(1, 1)->warehouse(2, 1)->product(50, [], 1, 4)->stock(1, 50, 8)->stock(2, 50, 0)->sells(2, 50, 2);
    expect(peResumen($f))->toBe(['compras' => [[50, 1, 16, 16]], 'traslados' => [[1, 2, 50, 8, false], [1, 2, 50, 16, true]]]);
    $f->in['constraints'] = ['forbidden_transfers' => ['1|2|50|0']];
    expect(peResumen($f))->toBe(['compras' => [[50, 1, 24, 24]], 'traslados' => [[1, 2, 50, 24, true]]]);
    $f->in['constraints'] = ['forbidden_transfers' => ['c|1|2|50|0']];
    expect(peResumen($f))->toBe(['compras' => [[50, 1, 16, 0]], 'traslados' => [[1, 2, 50, 8, false]]]);
});

// Plan «.227» (inventario-11; dueño, 14/12/2026: «cambiar el proveedor rehace el plan con bulto, mínimo y plazo del nuevo;
// respeta «Llega a» sin proveedor»)

/** 10 en el almacén 1, vende 2 por día; el proveedor de siempre (1) tarda 3 y llega al 1; el 2 está en la misma ciudad. */
function peCristobal(): PlanFixture
{
    return (new PlanFixture())->warehouse(1, 1)->warehouse(2, 1)->product(50)->stock(1, 50, 10)->sells(1, 50, 2);
}

it('cambiar el proveedor rehace las cuentas con su bulto, su plazo, dónde llega y su costo (plan «.227»)', function () {
    $f = peCristobal();
    expect(peResumen($f))->toBe(['compras' => [[50, 1, 12, 12]], 'traslados' => []]);
    $f->supplierOption(50, 2, 'Cristóbal', 10, 2, 12);       // tarda 10, llega al 2, bulto de 12
    expect(peResumen($f))->toBe(['compras' => [[50, 1, 12, 12]], 'traslados' => []]);   // sin elegirlo, nada cambia
    $f->in['constraints'] = ['supplier' => [50 => 2]];
    // 2 × (10 + 7 + 1) − 10 = 26: 2 bultos (24), que llegan al 2 y se mandan al 1
    expect(peResumen($f))->toBe(['compras' => [[50, 2, 26, 24]], 'traslados' => [[2, 1, 50, 24, true]]]);
    $plan = (new PlanEngine())->compute($f->in);
    expect([$plan['purchases'][0]['supplier_id'], $plan['purchases'][0]['supplier'], $plan['purchases'][0]['lead_time_days']])->toBe([2, 'Cristóbal', 10.0])
        ->and($plan['suppliers'][0]['supplier'])->toBe('Cristóbal')
        ->and($plan['supplier_recalc'])->toBeTrue()
        ->and($plan['purchases'][0]['explanation'])->toContain('Tarda en llegar: 10 días.');
    // revisión del 15/12/2026: nunca se le compró y no tiene costo en «Proveedores»: sin costo (lo escribe el dueño), no los
    // $5,00 del proveedor de antes
    expect([$plan['purchases'][0]['unit_cost_usd'], $plan['purchases'][0]['cost_usd'], $plan['capital']['units_without_cost']])->toBe([null, null, 24]);
    // con una compra suya de ese producto, lo que costó; con su costo en «Proveedores», ese; el que escribe el dueño manda
    $f->in['last_cost']['50|2'] = 6.5;
    expect((new PlanEngine())->compute($f->in)['purchases'][0]['unit_cost_usd'])->toBe(6.5);
    $f->in['supplier_options'][50][2]['expected_unit_cost_usd'] = 7.5;
    expect((new PlanEngine())->compute($f->in)['purchases'][0]['unit_cost_usd'])->toBe(7.5);
    $f->in['constraints']['cost'] = [50 => 6];
    expect((new PlanEngine())->compute($f->in)['purchases'][0]['unit_cost_usd'])->toBe(6.0);
    // «Llega a» manda sobre el almacén del proveedor
    $f->in['constraints'] = ['supplier' => [50 => 2], 'receiving' => [50 => 1]];
    expect(peResumen($f))->toBe(['compras' => [[50, 1, 26, 24]], 'traslados' => []]);
    // volver al de antes deja el plan como estaba
    $f->in['constraints'] = ['supplier' => [50 => 1]];
    expect(peResumen($f))->toBe(['compras' => [[50, 1, 12, 12]], 'traslados' => []]);
});

it('el costo del proveedor de antes no pasa al nuevo, aunque fuera su cotización (plan «.227», revisión del 15/12/2026)', function () {
    $f = peCristobal();
    $f->in['products'][50]['unit_cost'] = 8.0;                // la cotización del proveedor 1 en «Proveedores», como lo arma PlanData
    $f->in['supplier_catalog'][2] = ['name' => 'Cristóbal', 'min_units' => null, 'min_usd' => 100.0];
    $f->in['constraints'] = ['supplier' => [50 => 2]];
    $plan = (new PlanEngine())->compute($f->in);
    // 2 × (1 + 7 + 1) − 10 = 8 (nunca se le compró: 1 día). Con los $8,00 de antes, el mínimo de $100 subía la compra a 13 ($104)
    expect([$plan['purchases'][0]['unit_cost_usd'], $plan['purchases'][0]['recommended'], $plan['suppliers'][0]['usd']])->toBe([null, 8, 0.0]);
    // sin costo no se completa el mínimo en $ (no se sabe cuánto vale cada pieza): queda «sin costo» para que lo escriba el dueño
    expect($plan['suppliers'][0]['reached'])->toBeFalse();
    $f->in['constraints']['cost'] = [50 => 8];
    expect((new PlanEngine())->compute($f->in)['purchases'][0]['recommended'])->toBe(13);
    // volver al de antes deja su costo
    $f->in['constraints'] = ['supplier' => [50 => 1]];
    expect((new PlanEngine())->compute($f->in)['purchases'][0]['unit_cost_usd'])->toBe(8.0);
});

it('el mínimo del proveedor nuevo se completa (plan «.227»)', function () {
    $f = peCristobal()->supplierOption(50, 2, 'Cristóbal', 10, 2, 12, 50);
    $f->in['constraints'] = ['supplier' => [50 => 2]];
    $p = (new PlanEngine())->compute($f->in)['purchases'][0];
    expect([$p['recommended'], $p['min_fill']])->toBe([60, 36]);   // de a bultos de 12 hasta pasar las 50
});

it('un proveedor que no está en «Proveedores» llega donde llegó su última compra y tarda lo que tardó (plan «.227»)', function () {
    $f = peCristobal();
    $f->in['supplier_catalog'][2] = ['name' => 'Cristóbal', 'min_units' => null, 'min_usd' => null];
    $f->in['took_days']['50|2'] = 4;
    $f->in['last_warehouse']['50|2'] = 2;
    $f->in['constraints'] = ['supplier' => [50 => 2]];
    expect(peResumen($f))->toBe(['compras' => [[50, 2, 14, 14]], 'traslados' => [[2, 1, 50, 14, true]]]);  // 2 × (4 + 7 + 1) − 10, pieza por pieza
    expect((new PlanEngine())->compute($f->in)['purchases'][0]['lead_time_days'])->toBe(4.0);
    unset($f->in['last_warehouse']);                          // nunca se le compró: llega al almacén del plan
    expect(peResumen($f))->toBe(['compras' => [[50, 1, 14, 14]], 'traslados' => []]);
    unset($f->in['took_days']);                               // y si nunca entregó nada, 1 día
    expect((new PlanEngine())->compute($f->in)['purchases'][0]['lead_time_days'])->toBe(1.0);
});

it('«Llega a» vale sin proveedor: la compra llega ahí y de ahí se reparte (plan «.227»)', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->warehouse(2, 1)->product(50, [], null)->stock(1, 50, 0)->sells(1, 50, 1)->stock(2, 50, 0)->sells(2, 50, 3);
    expect(peResumen($f))->toBe(['compras' => [[50, null, 36, 36]], 'traslados' => []]);
    $f->in['constraints'] = ['receiving' => [50 => 1]];
    expect(peResumen($f))->toBe(['compras' => [[50, 1, 36, 36]], 'traslados' => [[1, 2, 50, 27, true]]]);
    $alerts = array_column((new PlanEngine())->compute($f->in)['alerts'], 'text');
    expect($alerts)->toContain('Falta su proveedor (Reabastecimiento › Proveedores): la compra llega a Almacén 1 y el plan la reparte desde ahí cuando llegue.');
});

it('sin proveedor, el traslado a otro almacén lo arma el plan cuando llega la compra; mientras esté por recibir, lo vuelve a pedir (plan «.227», revisión del 15/12/2026)', function () {
    // lo que dicen la pantalla («Lo arma el plan cuando llegue la compra») y «Por conseguir»: un almacén solo presta lo que
    // tiene hoy (.211). El día 1 se aprueba con «Llega a» 1 (36, de las que 27 son del 2) y el dueño la registra en el 1.
    $dia2 = fn () => (new PlanFixture())->warehouse(1, 1)->warehouse(2, 1)->product(50)->sells(1, 50, 1)->stock(2, 50, 0)->sells(2, 50, 3);
    // por recibir: lo que viene al 1 solo cuenta para el 1, así que lo del 2 se pide de nuevo (33, que salen cuando llegue esa otra compra)
    expect(peResumen($dia2()->stock(1, 50, 0)->incoming(1, 50, 36, 2)))->toBe(['compras' => [[50, 1, 33, 33]], 'traslados' => [[1, 2, 50, 33, true]]]);
    // recibida: el plan arma el traslado con lo que ya está en el 1 (25) y compra lo que falta (8)
    expect(peResumen($dia2()->stock(1, 50, 36)))->toBe(['compras' => [[50, 1, 8, 8]], 'traslados' => [[1, 2, 50, 25, false], [1, 2, 50, 8, true]]]);
});

it('un plan de antes (sin las opciones de proveedor) no cambia al elegir otro proveedor: se usa al aprobar (plan «.227»)', function () {
    $f = peCristobal();
    $f->in['constraints'] = ['supplier' => [50 => 2]];
    expect(peResumen($f))->toBe(['compras' => [[50, 1, 12, 12]], 'traslados' => []]);
    // y el plan lo dice, para que la pantalla no prometa que se rehacen las cuentas (revisión del 15/12/2026)
    expect((new PlanEngine())->compute($f->in)['supplier_recalc'])->toBeFalse();
});

it('la primera compra la decides tú: si le pones cantidad, se compra eso', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->product(50, ['first_purchase' => true])->stock(1, 50, 10)->sells(1, 50, 2);
    $f->in['constraints'] = ['purchases' => ['50|0' => 20]];
    expect(peResumen($f)['compras'])->toBe([[50, 1, 12, 20]]);
});

it('lo que escribe el dueño queda exacto aunque no sea un bulto entero (.216)', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->product(50)->stock(1, 50, 0)->sells(1, 50, 2)->pack(50, 12);
    $f->in['constraints'] = ['purchases' => ['50|0' => 17]];
    expect(peResumen($f)['compras'][0][3])->toBe(17);
});

// .214 (dueño, 05/12/2026, «apruebo»): el rango probable de ventas en 7 días.

it('el rango de 7 días: si vende parejo es el pronóstico; si varía se abre; con menos de 7 días con stock no se sabe', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->product(50)->stock(1, 50, 0)->sells(1, 50, 2);
    expect((new PlanEngine())->compute($f->in)['lines'][0]['range7'])->toBe([14, 14]);
    for ($ago = 1; $ago <= 30; $ago++) {             // un día 4 y otro 0: el mismo promedio, pero varía
        $f->in['delivered']['1|50|0'][$ago] = $ago % 2 ? 4 : 0;
    }
    [$lo, $hi] = (new PlanEngine())->compute($f->in)['lines'][0]['range7'];
    expect($lo)->toBeLessThan(10)->and($hi)->toBeGreaterThan(18);
    $f->stockout(1, 50, range(1, 24));                  // solo 6 días con stock
    expect((new PlanEngine())->compute($f->in)['lines'][0]['range7'])->toBeNull();
});
