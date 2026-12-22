<?php

use App\Services\Replenishment\SoldOutDemand;

// Lo que la gente quiso y no pudo pedir (dueño, 14/12/2026: inventario-18 y negocio-7): quien tocó en el formulario de la tienda
// una talla o una ciudad agotada, o no pudo confirmar porque se agotó. El plan de compras lo dice al lado de cada compra y, lo que
// no tiene compra, en «Lo quisieron y no pudieron». Solo informa: ninguna cantidad cambia.

/** Una compra del plan como la arma PlanEngine (lo que importa aquí). */
function sodCompra(int $product, ?int $variant, string $name, ?string $size, int $qty = 10): array
{
    return ['product_id' => $product, 'variant_id' => $variant, 'product' => $name, 'variant' => $size, 'ideal' => $qty, 'recommended' => $qty,
        'explanation' => ['Vende 2 por día.']];
}

function sodPlan(): array
{
    return ['purchases' => [sodCompra(7, 70, 'Comprimax', 'XL', 12), sodCompra(7, 71, 'Comprimax', 'L', 8)], 'transfers' => [], 'lines' => []];
}

/** Las filas de storefront_sold_out ya sumadas en 30 días. */
function sodContado(): array
{
    return [
        ['product_id' => 7, 'variant_id' => 70, 'city_id' => 2, 'n' => 3],
        ['product_id' => 7, 'variant_id' => 70, 'city_id' => 1, 'n' => 2],
        ['product_id' => 7, 'variant_id' => 70, 'city_id' => 0, 'n' => 1],
        ['product_id' => 7, 'variant_id' => 0, 'city_id' => 2, 'n' => 2], // Comprimax tiene tallas: no llegó a elegir
        ['product_id' => 8, 'variant_id' => 0, 'city_id' => 1, 'n' => 4], // Solo Brillo, sin tallas y sin compra en el plan
    ];
}

function sodAttach(array $plan, array $counts): array
{
    return SoldOutDemand::attach($plan, $counts, [1 => 'Distrito Capital', 2 => 'Carabobo', 3 => 'Aragua'], [7 => [70, 71, 72], 9 => [90]],
        [7 => 'Comprimax', 8 => 'Solo Brillo', 9 => 'Faja'], [70 => 'XL', 71 => 'L', 72 => 'M', 90 => 'S']);
}

it('cada compra dice cuántas personas la quisieron y no pudieron, por ciudad (de más a menos; sin elegir ciudad al final)', function () {
    $plan = sodAttach(sodPlan(), sodContado());
    [$xl, $l] = $plan['purchases'];

    expect($xl['wanted'])->toBe(6)
        ->and($xl['wanted_text'])->toBe('6 personas la quisieron y no pudieron (en 30 días): Carabobo 3, Distrito Capital 2, sin elegir ciudad 1')
        ->and(end($xl['explanation']))->toBe('6 personas la quisieron y no pudieron en 30 días (formulario de la tienda).')
        ->and($l['wanted'])->toBe(0)
        ->and($l['wanted_text'])->toBeNull()
        ->and($l['explanation'])->toBe(['Vende 2 por día.'])
        // las dos compras de Comprimax dicen lo que no llegó a elegir talla (la pantalla lo muestra una vez)
        ->and($xl['wanted_product_text'])->toBe('Además, 2 personas quisieron Comprimax en Carabobo sin llegar a elegir talla.')
        ->and($l['wanted_product_text'])->toBe('Además, 2 personas quisieron Comprimax en Carabobo sin llegar a elegir talla.');
});

it('lo que no tiene compra en el plan sale aparte, de más a menos', function () {
    $plan = sodAttach(sodPlan(), [...sodContado(), ['product_id' => 7, 'variant_id' => 72, 'city_id' => 3, 'n' => 1], ['product_id' => 9, 'variant_id' => 0, 'city_id' => 0, 'n' => 2]]);

    expect($plan['wanted'])->toBe([
        ['product_id' => 8, 'variant_id' => null, 'product' => 'Solo Brillo', 'variant' => null, 'total' => 4,
            'text' => '4 personas la quisieron y no pudieron (en 30 días): Distrito Capital 4'],
        ['product_id' => 9, 'variant_id' => null, 'product' => 'Faja', 'variant' => null, 'total' => 2,
            'text' => '2 personas la quisieron y no pudieron (en 30 días): sin elegir ciudad 2'],
        ['product_id' => 7, 'variant_id' => 72, 'product' => 'Comprimax', 'variant' => 'M', 'total' => 1,
            'text' => '1 persona la quiso y no pudo (en 30 días): Aragua 1'],
    ]);
});

it('solo informa: las cantidades del plan no cambian; sin nada contado, todo como antes', function () {
    $before = sodPlan();
    $plan = sodAttach($before, sodContado());
    expect(array_column($plan['purchases'], 'recommended'))->toBe([12, 8])->and(array_column($plan['purchases'], 'ideal'))->toBe([12, 8]);

    $empty = sodAttach($before, []);
    expect($empty['wanted'])->toBe([])
        ->and(array_column($empty['purchases'], 'wanted'))->toBe([0, 0])
        ->and(array_column($empty['purchases'], 'wanted_text'))->toBe([null, null])
        ->and(array_column($empty['purchases'], 'wanted_product_text'))->toBe([null, null])
        ->and(array_column($empty['purchases'], 'explanation'))->toBe([['Vende 2 por día.'], ['Vende 2 por día.']]);
});

it('una compra de un producto sin tallas cuenta lo de ese producto; en un empate, las ciudades van por nombre', function () {
    $plan = sodAttach(['purchases' => [sodCompra(8, null, 'Solo Brillo', null)], 'transfers' => [], 'lines' => []],
        [['product_id' => 8, 'variant_id' => 0, 'city_id' => 2, 'n' => 2], ['product_id' => 8, 'variant_id' => 0, 'city_id' => 1, 'n' => 2]]);

    expect($plan['purchases'][0]['wanted'])->toBe(4)
        ->and($plan['purchases'][0]['wanted_text'])->toBe('4 personas la quisieron y no pudieron (en 30 días): Carabobo 2, Distrito Capital 2')
        ->and($plan['purchases'][0]['wanted_product_text'])->toBeNull()
        ->and($plan['wanted'])->toBe([]);
});

it('nunca «Agotado» (dueño, 22/12/2026): con el interruptor, sí pudieron pedir: dice que no había en su ciudad; las cantidades, iguales', function () {
    $args = [sodPlan(), sodContado(), [1 => 'Distrito Capital', 2 => 'Carabobo'], [7 => [70, 71, 72]], [7 => 'Comprimax', 8 => 'Solo Brillo'], [70 => 'XL', 71 => 'L']];
    $before = SoldOutDemand::attach(...$args);
    $plan = SoldOutDemand::attach(...[...$args, true]);

    expect($plan['purchases'][0]['wanted_text'])->toBe('6 personas la quisieron y no había en su ciudad (en 30 días): Carabobo 3, Distrito Capital 2, sin elegir ciudad 1')
        ->and(end($plan['purchases'][0]['explanation']))->toBe('6 personas la quisieron y no había en su ciudad en 30 días (formulario de la tienda).')
        ->and($plan['wanted'][0]['text'])->toBe('4 personas la quisieron y no había en su ciudad (en 30 días): Distrito Capital 4')
        ->and($plan['wanted_title'])->toBe('Lo quisieron y no había en su ciudad')
        ->and($before)->not->toHaveKey('wanted_title')
        ->and(json_encode($plan, JSON_UNESCAPED_UNICODE))->not->toContain('no pud')
        ->and(array_column($plan['purchases'], 'recommended'))->toBe(array_column($before['purchases'], 'recommended'))
        ->and(array_column($plan['purchases'], 'ideal'))->toBe(array_column($before['purchases'], 'ideal'))
        ->and(array_column($plan['purchases'], 'wanted'))->toBe(array_column($before['purchases'], 'wanted'))
        ->and(SoldOutDemand::text(1, ['Carabobo' => 1], true))->toBe('1 persona la quiso y no había en su ciudad (en 30 días): Carabobo 1');
});

it('el texto en singular y en plural', function () {
    expect(SoldOutDemand::text(1, ['Carabobo' => 1]))->toBe('1 persona la quiso y no pudo (en 30 días): Carabobo 1')
        ->and(SoldOutDemand::text(3, ['' => 1, 'Carabobo' => 2]))->toBe('3 personas la quisieron y no pudieron (en 30 días): Carabobo 2, sin elegir ciudad 1');
});
