<?php

use App\Services\Metrics\Filters;

// panel-y-reportes-11 (dueño, 14/12/2026): los filtros del Panel suman «Origen» (formulario propio o Shopify) y «Pago»
// (adelantado o al recibir). Los tres de siempre siguen igual; los `new Filters(...)` de antes valen tal cual.

it('origen y pago cuentan como filtro y, como la tienda, son de los pedidos (Meta no los sabe)', function () {
    expect((new Filters(null, null, null, 'form'))->any())->toBeTrue()
        ->and((new Filters(null, null, null, 'form'))->byOrders())->toBeTrue()
        ->and((new Filters(null, null, null, null, 'prepaid'))->byOrders())->toBeTrue()
        ->and((new Filters(1))->byOrders())->toBeTrue();
});

it('la ciudad y el producto son filtros, pero no de los pedidos (la publicidad ya es de esa ciudad o ese producto)', function () {
    expect((new Filters(null, 10))->byOrders())->toBeFalse()
        ->and((new Filters(null, 10))->any())->toBeTrue()
        ->and((new Filters(null, null, 5))->byOrders())->toBeFalse()
        ->and((new Filters())->any())->toBeFalse();
});

it('toArray trae los cinco, y un valor que no es de la lista no filtra', function () {
    expect((new Filters(null, null, null, null, 'cod'))->toArray())
        ->toBe(['shop_id' => null, 'city_id' => null, 'product_id' => null, 'origin' => null, 'payment' => 'cod'])
        ->and((new Filters(null, null, null, 'tiktok', 'gratis'))->any())->toBeFalse()
        ->and(array_keys(Filters::ORIGINS))->toBe(['form', 'shopify'])
        ->and(array_keys(Filters::PAYMENTS))->toBe(['prepaid', 'cod']);
});
