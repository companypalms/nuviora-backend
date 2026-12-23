<?php

use App\Services\Finance\OrderEconomics;
use App\Services\Finance\PurchaseCost;
use App\Services\Finance\TripCostAverage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Dueño, 22/12/2026: «Sí, cuéntalas en la ciudad del cliente». La encomienda de un cliente de una ciudad con delivery (salió de
// otra porque en la suya no había) cuenta en SU ciudad, con lo que cobra MRW o Zoom; ese cobro no encarece las carreras de ahí.

/** La fila de números de un pedido entregado de $30, con 1 = de donde sale, 9 = «Resto de Venezuela» y $4 de MRW o Zoom. */
function filaCiudad(array $x): array
{
    $e = app(OrderEconomics::class);
    foreach (['zoneId' => 9, 'courierFee' => 4.0] as $k => $v) {
        (new ReflectionProperty($e, $k))->setValue($e, $v);
    }
    $o = (object) ($x + ['id' => 1, 'status_id' => 14, 'created_at' => '2026-12-22 10:00:00', 'delivered_at' => '2026-12-22 15:00:00', 'current_total_price' => 30,
        'refunded_usd' => 0, 'city_id' => 1, 'agency_id' => 5, 'is_exchange' => 0, 'is_return' => 0, 'parent_order_id' => null, 'was_shipped' => 1, 'courier_shipment' => 1]);

    return (new ReflectionMethod($e, 'economics'))->invoke($e, $o, collect(), collect(), collect(), collect(), collect(), [], 0.0, false,
        ['delivered' => 14, 'cancelled' => 17, 'rejected' => 18], (new ReflectionClass(PurchaseCost::class))->newInstanceWithoutConstructor());
}

it('la encomienda cuenta en la ciudad del cliente, con lo que cobra MRW o Zoom; sin su ciudad, en la zona', function () {
    $de = fn (array $x) => array_values(array_intersect_key(filaCiudad($x), ['city_id' => 1, 'revenue_main' => 1, 'delivery_cost' => 1]));

    expect($de(['courier_from_city_id' => 3]))->toBe([3, 30.0, 4.0])
        ->and($de(['courier_from_city_id' => null]))->toBe([9, 30.0, 4.0])
        ->and($de([]))->toBe([9, 30.0, 4.0]) // sin la columna todavía
        ->and($de(['courier_shipment' => 0, 'courier_from_city_id' => 3]))->toBe([1, 30.0, 0.0]); // la pasaron a domicilio
});

it('lo que cobra MRW o Zoom no encarece las carreras de la ciudad del cliente', function () {
    Schema::create('orders', fn ($t) => [$t->id(), $t->boolean('courier_shipment')->nullable(), $t->timestamps()]);
    Schema::create('order_financials', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('city_id')->nullable(), $t->date('created_date'),
        $t->decimal('delivery_cost', 10, 2), $t->integer('delivery_trips'), $t->integer('delivery_missing_trips')->default(0)]);
    (require database_path('migrations/2026_12_22_100000_add_courier_from_city_to_orders.php'))->up();
    app()->forgetInstance('schema-check:orders.courier_from_city_id');
    foreach ([[1, 0, null, 3, 3.0], [2, 1, 3, 3, 7.0], [3, 1, null, 9, 7.0]] as [$id, $courier, $from, $city, $cost]) {
        DB::table('orders')->insert(['id' => $id, 'courier_shipment' => $courier, 'courier_from_city_id' => $from]);
        DB::table('order_financials')->insert(['order_id' => $id, 'city_id' => $city, 'created_date' => '2026-12-22', 'delivery_cost' => $cost, 'delivery_trips' => 1]);
    }

    expect(TripCostAverage::between('2026-12-01', '2026-12-31'))->toBe(['cities' => [3 => 3.0, 9 => 7.0], 'all' => 5.0]);
});
