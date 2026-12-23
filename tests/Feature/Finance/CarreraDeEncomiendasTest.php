<?php

use App\Models\AgencyTrip;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\User;
use App\Services\Agencies\CourierRuns;
use App\Services\Clients\UnreportedSales;
use App\Services\EarningsService;
use App\Services\Finance\OrderProfit;
use App\Services\Finance\TripCostAverage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CarrerasBase;
use Tests\Support\CostosBase;
use Tests\Support\PedidosBase;

// Dueño, 22/12/2026 (FICHA-COSTOS-ENCOMIENDAS, paso 2): las encomiendas que una agencia saca el mismo día son UNA carrera, con un precio,
// repartida en partes iguales al centavo. La agencia cobra $3 por carrera. Los cierres, en Delivery/CierreDeEncomiendasTest.

beforeEach(function () {
    Carbon::setTestNow('2026-12-22 10:00:00'); // martes
    CarrerasBase::esquema();
});

afterEach(fn () => Carbon::setTestNow());

describe('el reparto', function () {
    it('$3 entre 1, 2, 3, 4 y 7, y $10 entre 3', function () {
        expect(CourierRuns::splitCents(3, 1))->toEqual([3])->and(CourierRuns::splitCents(3, 2))->toEqual([1.5, 1.5])->and(CourierRuns::splitCents(3, 3))->toEqual([1, 1, 1])
            ->and(CourierRuns::splitCents(3, 4))->toEqual([0.75, 0.75, 0.75, 0.75])->and(CourierRuns::splitCents(3, 7))->toEqual([0.43, 0.43, 0.43, 0.43, 0.43, 0.43, 0.42])
            ->and(CourierRuns::splitCents(10, 3))->toEqual([3.34, 3.33, 3.33])->and(CourierRuns::splitCents(-3.01, 4))->toEqual([-0.76, -0.75, -0.75, -0.75]);
    });

    it('de $0,01 a $100 y de 1 a 60 pedidos, la suma siempre es exacta', function () {
        $mal = 0;
        for ($cents = 1; $cents <= 10000; $cents++) {
            for ($n = 1; $n <= 60; $n++) {
                $mal += (int) round(array_sum(CourierRuns::splitCents($cents / 100, $n)) * 100) === $cents ? 0 : 1;
            }
        }
        expect($mal)->toBe(0);
    });
});

describe('cómo se junta', function () {
    it('con el ajuste vacío, 4 encomiendas llevan $0,75 cada una en la carrera, la ganancia y el pedido', function () {
        $o = CarrerasBase::salen(4);

        expect(CarrerasBase::partes())->toBe([0.75, 0.75, 0.75, 0.75])->and(CarrerasBase::ganancias())->toBe([0.75, 0.75, 0.75, 0.75])
            ->and(CarrerasBase::costos($o))->toBe([0.75, 0.75, 0.75, 0.75])->and(CarrerasBase::delivery())->toBe([3.0, 3.0])
            ->and(DB::table('agency_trips')->where('courier_run', 1)->where('courier_run_usd', 3)->count())->toBe(4)
            ->and(DB::table('order_financials')->where('delivery_missing_trips', '>', 0)->count())->toBe(0) // nunca «sin costo»
            ->and(DB::table('order_activity_logs')->where('order_id', $o[0]->id)->where('action', 'agency_trip')->value('description'))
            ->toBe('Va en la carrera de encomiendas de PYP de hoy: $3,00 en total, en partes iguales.');
    });

    it('con el ajuste en $6, 4 llevan $1,50', function () {
        CarrerasBase::ajuste(6);
        CarrerasBase::salen(4);

        expect(CarrerasBase::partes())->toBe([1.5, 1.5, 1.5, 1.5]);
    });

    it('el viaje que ya salió conserva su precio; el del día siguiente usa el nuevo', function () {
        CarrerasBase::salen(2);
        CarrerasBase::ajuste(6);
        CarrerasBase::salen(1);
        expect(CarrerasBase::partes())->toBe([1.0, 1.0, 1.0]);

        Carbon::setTestNow('2026-12-23 10:00:00');
        CarrerasBase::salen(1);
        expect(CarrerasBase::partes('2026-12-23'))->toBe([6.0])->and(CarrerasBase::partes('2026-12-22'))->toBe([1.0, 1.0, 1.0]);
    });

    it('una vuelve sin salir y se reparte otra vez; si sale de nuevo, vuelve al viaje', function () {
        [$a, $b, $c] = CarrerasBase::salen(3);
        CarrerasBase::pasar($b, 'Asignado a repartidor');
        expect(CarrerasBase::partes())->toBe([1.5, 1.5])->and(CarrerasBase::ganancias())->toBe([1.5, 1.5])->and(CarrerasBase::costos([$a, $b, $c]))->toBe([1.5, 0.0, 1.5]);

        CarrerasBase::pasar($b, 'En ruta');
        expect(CarrerasBase::partes())->toBe([1.0, 1.0, 1.0])->and(CarrerasBase::costos([$a, $b, $c]))->toBe([1.0, 1.0, 1.0]);
    });

    it('si se anularon todas, la siguiente trae el precio de ese momento', function () {
        [$a, $b] = CarrerasBase::salen(2);
        CarrerasBase::pasar($a, 'Asignar a agencia');
        CarrerasBase::pasar($b, 'Asignar a agencia');
        CarrerasBase::ajuste(6);
        CarrerasBase::salen(1);

        expect(CarrerasBase::partes())->toBe([6.0]);
    });

    it('otra agencia y otro día son otros viajes (23:59 y 00:01)', function () {
        Carbon::setTestNow('2026-12-22 23:59:00');
        CarrerasBase::salen(2);
        CarrerasBase::salen(1, ['agency_id' => 6]);
        Carbon::setTestNow('2026-12-23 00:01:00');
        CarrerasBase::salen(1);

        expect(CarrerasBase::partes('2026-12-22'))->toBe([1.5, 1.5])->and(CarrerasBase::partes(null, 6))->toBe([3.0])->and(CarrerasBase::partes('2026-12-23'))->toBe([3.0]);
    });

    it('el mismo pedido sale dos veces ese día: lleva una parte, no dos', function () {
        [$a, $b] = CarrerasBase::salen(2);
        CarrerasBase::pasar($a, 'Novedades');
        CarrerasBase::pasar($a, 'Novedad Solucionada');
        CarrerasBase::pasar($a, 'Entregado'); // la re-entrega abre y cierra su carrera a la vez

        expect(CarrerasBase::partes())->toBe([1.5, 1.5, 0.0])->and(CarrerasBase::costos([$a, $b]))->toBe([1.5, 1.5])->and(CarrerasBase::delivery())->toBe([3.0, 3.0])
            ->and(CourierRuns::countTrips(AgencyTrip::all()))->toBe(1)->and(app(OrderProfit::class)->of($a->fresh())['trip_shares'])->toBe([['total' => 3.0, 'orders' => 2]]);
    });

    it('quitar o poner la marca hoy reparte otra vez; al día siguiente nada cambia', function () {
        $o = CarrerasBase::salen(3);
        $o[1]->update(['courier_shipment' => false]);
        expect(CarrerasBase::partes())->toBe([1.5, 3.0, 1.5])->and(CarrerasBase::ganancias())->toBe([1.5, 3.0, 1.5])->and(CarrerasBase::carrera($o[1])->courier_run)->toBeNull();
        CarrerasBase::ajuste(6); // el viaje abierto conserva su precio, también para la que se marca después
        $o[1]->update(['courier_shipment' => true]);
        expect(CarrerasBase::partes())->toBe([1.0, 1.0, 1.0])->and(CarrerasBase::ganancias())->toBe([1.0, 1.0, 1.0]);

        Carbon::setTestNow('2026-12-23 10:00:00');
        $o[1]->update(['courier_shipment' => false]);
        expect(CarrerasBase::partes())->toBe([1.0, 1.0, 1.0]);
    });

    it('marcar la primera que salió no le cambia el precio al viaje que ya estaba abierto', function () {
        [$a] = CarrerasBase::salen(1, ['courier_shipment' => false]);
        CarrerasBase::salen(1);
        CarrerasBase::ajuste(6);
        $a->update(['courier_shipment' => true]);

        expect(CarrerasBase::partes())->toBe([1.5, 1.5]);
    });

    it('sin precio, un domicilio y un pedido del centro logístico: como hoy', function () {
        [$casa] = CarrerasBase::salen(1, ['courier_shipment' => false]);
        [$centro] = CarrerasBase::salen(1, ['agency_id' => null]);
        DB::table('users')->where('id', 6)->update(['delivery_cost' => 0]);
        [$gratis] = CarrerasBase::salen(1, ['agency_id' => 6]);

        expect(CarrerasBase::carrera($casa)->courier_run)->toBeNull()->and(CarrerasBase::carrera($casa)->price_usd)->toBe(3.0)
            ->and(AgencyTrip::where('order_id', $centro->id)->exists())->toBeFalse()
            ->and(CarrerasBase::carrera($gratis)->courier_run)->toBeNull()->and(CarrerasBase::carrera($gratis)->price_usd)->toBe(0.0);
    });

    it('deshacer una venta no reportada devuelve su parte al viaje; con el cierre aprobado, sigue anulada', function () {
        Schema::create('delivery_checks', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('agency_id')->nullable(), $t->string('decision')->nullable(),
            $t->timestamp('decided_at')->nullable(), $t->unsignedBigInteger('decided_by')->nullable(), $t->unsignedBigInteger('charge_id')->nullable(), $t->json('voided_trips')->nullable(), $t->timestamps()]);
        [$a] = CarrerasBase::salen(2);
        $caso = function () use ($a) {
            $t = CarrerasBase::carrera($a);
            $t->voided_at ?: app(App\Services\Agencies\AgencyTrips::class)->void($t, 1, 'Venta no reportada');

            return DB::table('delivery_checks')->insertGetId(['order_id' => $a->id, 'agency_id' => 5, 'decision' => 'charge', 'voided_trips' => json_encode([$t->id])]);
        };
        $id = $caso();
        expect(CarrerasBase::partes())->toBe([3.0]);
        app(UnreportedSales::class)->undo($id, 1);
        expect(CarrerasBase::partes())->toBe([1.5, 1.5])->and(CarrerasBase::ganancias())->toBe([1.5, 1.5]);

        $id = $caso();
        DB::table('agency_weekly_closures')->insert(['agency_id' => 5, 'period_start' => '2026-12-21', 'period_end' => '2026-12-27', 'status' => 'listo_pago']);
        app(UnreportedSales::class)->undo($id, 1);
        expect(CarrerasBase::partes())->toBe([3.0])->and(CarrerasBase::carrera($a)->voided_at)->not->toBeNull();
    });
});

describe('nunca frena el despacho', function () {
    it('si la cola falla, el pedido sale y se entrega igual, y el repaso reparte', function () {
        config(['queue.default' => 'no-existe']);
        $o = CarrerasBase::salen(2);
        CarrerasBase::pasar($o[0], 'Novedades');
        CarrerasBase::pasar($o[0], 'Novedad Solucionada');
        CarrerasBase::pasar($o[0], 'Entregado');
        expect($o[1]->fresh()->status_id)->toBe(PedidosBase::estado('En ruta'))->and($o[0]->fresh()->status_id)->toBe(PedidosBase::estado('Entregado'))
            ->and(CarrerasBase::carrera($o[0])->closed_at)->not->toBeNull()->and(CarrerasBase::partes())->toBe([3.0, 3.0, 3.0]);

        $this->artisan('delivery:closures')->assertSuccessful();
        expect(CarrerasBase::partes())->toBe([1.5, 1.5, 0.0])->and(CarrerasBase::ganancias())->toBe([1.5, 1.5, 0.0]);
    });

    it('si falla el reparto al anular, queda anulada y el repaso lo termina', function () {
        $o = CarrerasBase::salen(4);
        config(['queue.default' => 'no-existe']);
        CarrerasBase::pasar($o[3], 'Asignado a repartidor');
        expect(CarrerasBase::carrera($o[3])->voided_at)->not->toBeNull()->and(CarrerasBase::partes())->toBe([0.75, 0.75, 0.75]);

        $this->artisan('delivery:closures')->assertSuccessful();
        expect(CarrerasBase::partes())->toBe([1.0, 1.0, 1.0]);
    });

    it('el aviso a los números va al confirmar, y si choca en la base se repite: los costos no se quedan en $9', function () {
        config(['queue.default' => 'no-existe']);
        $o = CarrerasBase::salen(3);
        expect(CarrerasBase::costos($o))->toBe([3.0, 3.0, 3.0]);
        DB::table('order_financials')->update(['stale_at' => null]);
        $choques = 1;
        DB::beforeExecuting(function (string $sql) use (&$choques) {
            if ($choques > 0 && str_starts_with($sql, 'insert into "order_financials"') && $choques--) {
                throw new RuntimeException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock');
            }
        });
        DB::transaction(function () {
            app(CourierRuns::class)->sync(5, '2026-12-22');
            expect(DB::table('order_financials')->whereNotNull('stale_at')->count())->toBe(0); // nunca dentro de la transacción de otro
        });

        expect($choques)->toBe(0)->and(DB::table('order_financials')->whereNotNull('stale_at')->count())->toBe(3)->and(CarrerasBase::costos($o))->toBe([1.0, 1.0, 1.0]);
    });

    it('repartir dos veces no cambia nada', function () {
        CarrerasBase::salen(3);
        DB::table('order_financials')->update(['stale_at' => null]);
        app(CourierRuns::class)->sync(5, '2026-12-22');

        expect(DB::table('order_financials')->whereNotNull('stale_at')->count())->toBe(0);
    });
});

it('sin la migración: el despacho, la entrega, la marca, los números y las carreras del pedido, como hoy', function () {
    Schema::table('agency_trips', fn ($t) => $t->dropColumn(['courier_run', 'courier_run_usd']));
    app()->forgetInstance('schema-check:agency_trips.courier_run');
    CarrerasBase::ajuste(6);
    [$a, $b] = CarrerasBase::salen(2);
    DB::table('order_delivery_routes')->insert(['id' => 1, 'order_id' => $a->id, 'agency_id' => 5, 'calculation_status' => 'calculated', 'expected_cost' => 2.5]);
    DB::table('agency_trips')->where('order_id', $a->id)->update(['delivery_route_id' => 1]);
    CarrerasBase::pasar($a, 'Entregado');
    $b->update(['courier_shipment' => false]);
    $this->artisan('delivery:closures')->assertSuccessful();

    expect(CarrerasBase::partes())->toBe([3.0, 3.0])->and(CarrerasBase::costos([$a, $b]))->toBe([2.5, 0.0])->and(CarrerasBase::delivery()[0])->toBe(CarrerasBase::delivery()[1]);
    $c = CarrerasBase::cierre([[$a, 2.5]]);
    expect($c->status)->toBe('listo_pago')->and($c->final_approved_total)->toBe(2.5)->and($c->summary['trips_without_row'])->toBe(1);
    Sanctum::actingAs(User::find(1));
    $this->getJson("/api/orders/{$a->id}/trips")->assertOk()->assertJsonPath('data.trips.0.courier_run', null)->assertJsonPath('data.total_usd', 3);
    $this->postJson('/api/agency-trips/' . CarrerasBase::carrera($b)->id . '/void', ['reason' => 'No se hizo'])->assertStatus(422); // versión C: con el cierre aprobado, tampoco un domicilio
});

describe('los números', function () {
    it('el ejemplo de la ficha: 35 − 10 − 0,75 − 5 − 1 = $18,25', function () {
        CostosBase::promedio(5);
        CarrerasBase::ajuste(null);
        DB::table('products')->insert(['id' => 51, 'name' => 'Producto 51', 'title' => 'Producto 51']);
        DB::table('inventory_lots')->insert(['product_id' => 51, 'kind' => 'purchase', 'cost_source' => 'purchase', 'unit_cost_usd' => 10, 'received_at' => '2026-12-01 08:00:00', 'initial_quantity' => 100]);
        $o = PedidosBase::pedidoEn('Asignado a repartidor', ['courier_shipment' => true, 'courier_company' => 'MRW', 'city_id' => 103, 'agency_id' => 5, 'current_total_price' => 35]);
        PedidosBase::linea($o, 51);
        CarrerasBase::pasar($o, 'En ruta');
        CarrerasBase::salen(3);
        CarrerasBase::pasar($o, 'Entregado');
        DB::table('earnings')->where('role_type', '!=', 'agencia')->delete();
        DB::table('earnings')->insert(['order_id' => $o->id, 'user_id' => 7, 'role_type' => 'vendedor', 'amount_usd' => 1, 'earning_date' => '2026-12-22']);
        CostosBase::numeros();
        $p = app(OrderProfit::class)->of($o->fresh());

        expect([$p['sale'], $p['product'], $p['trips'], $p['courier'], $p['commissions'], $p['result']])->toBe([35.0, 10.0, 0.75, 5.0, 1.0, 18.25])
            ->and($p['trip_shares'])->toBe([['total' => 3.0, 'orders' => 4]]);
        Sanctum::actingAs(User::find(1));
        $this->getJson("/api/finance/profitability/orders/{$o->id}")->assertOk()->assertJsonPath('trips.0.cost', 0.75)
            ->assertJsonPath('trips.0.source', 'Provisional: su parte de la carrera de encomiendas ($3,00 ÷ 4)');
    });

    it('la liquidación de la agencia suma una sola carrera y dice cuáles van en ella', function () {
        CarrerasBase::salen(4);
        CarrerasBase::salen(1, ['courier_shipment' => false]);
        $s = app(EarningsService::class)->calculateAgencySettlement(Carbon::parse('2026-12-21'), Carbon::parse('2026-12-28'))[0];

        expect($s['total_shipping_cost'])->toBe(6.0)->and(collect($s['trip_details'])->pluck('courier_run')->all())->toBe([1, 1, 1, 1, null])
            ->and($s['count_trips'])->toBe(2); // las 4 encomiendas son una, igual que en el cierre
    });

    it('el promedio de Caracas no cambia al agregar 4 encomiendas de «Resto de Venezuela»', function () {
        [$casa] = CarrerasBase::salen(1, ['courier_shipment' => false]);
        DB::table('order_delivery_routes')->insert(['id' => 1, 'calculation_status' => 'calculated', 'expected_cost' => 4]);
        DB::table('agency_trips')->where('order_id', $casa->id)->update(['delivery_route_id' => 1]);
        CostosBase::numeros();
        $antes = TripCostAverage::forPanel('2026-12-22')['cities'];
        CarrerasBase::salen(4);
        CostosBase::numeros();

        expect($antes)->toBe([103 => 4.0])->and(TripCostAverage::forPanel('2026-12-22')['cities'][103])->toBe(4.0);
    });
});

describe('las pantallas y los roles', function () {
    it('las carreras del pedido dicen su viaje; anular reparte al momento', function () {
        $o = CarrerasBase::salen(3);
        Sanctum::actingAs(User::find(1));
        $this->getJson("/api/orders/{$o[0]->id}/trips")->assertOk()->assertJsonPath('data.total_usd', 1)->assertJsonPath('data.trips.0.courier_run', ['number' => 1, 'total_usd' => 3,
            'orders' => array_map(fn (Order $x) => ['id' => $x->id, 'name' => $x->name], $o), 'frozen' => false, 'others' => []]);

        config(['queue.default' => 'no-existe']); // aunque la cola no corra
        $this->postJson('/api/agency-trips/' . CarrerasBase::carrera($o[0])->id . '/void', ['reason' => 'No salió'])->assertOk();
        expect(CarrerasBase::partes())->toBe([1.5, 1.5])
            ->and(DB::table('order_activity_logs')->where('order_id', $o[0]->id)->latest('id')->value('description'))->toBe('Carrera anulada (No salió). Su parte pasa a las demás encomiendas de ese viaje. Si iba sola, esa carrera ya no se paga.');
        $this->getJson("/api/orders/{$o[1]->id}/trips")->assertOk()->assertJsonCount(2, 'data.trips.0.courier_run.orders');
    });

    it('Master ve las carreras; Agencia, Gerente y Vendedor no', function () {
        [$o] = CarrerasBase::salen(1);
        Sanctum::actingAs(PedidosBase::rol('Master'));
        $this->getJson("/api/orders/{$o->id}/trips")->assertOk();
        foreach ([User::find(5), PedidosBase::rol('Gerente'), PedidosBase::rol('Vendedor')] as $u) {
            Sanctum::actingAs($u);
            $this->getJson("/api/orders/{$o->id}/trips")->assertForbidden();
            $this->postJson('/api/agency-trips/' . CarrerasBase::carrera($o)->id . '/void', ['reason' => 'No salió'])->assertForbidden();
            $this->putJson('/api/store-form/settings', ['courier_trip_usd' => 1])->assertForbidden();
        }
        expect(CourierRuns::countTrips(AgencyTrip::whereNull('voided_at')->get()))->toBe(1);
        // la liquidación que ve la agencia no trae las carreras ni su viaje
        $s = app(EarningsService::class)->calculateAgencySettlement(Carbon::parse('2026-12-21'), Carbon::parse('2026-12-28'), 5)[0];
        expect(json_encode(EarningsService::withoutTrips($s)))->not->toContain('courier_run')->not->toContain('trip_details');
    });
});

describe('«Salió en otro viaje»', function () {
    beforeEach(function () {
        Sanctum::actingAs(User::find(1));
        $this->mover = fn (Order $o, ?int $run) => $this->postJson('/api/agency-trips/' . CarrerasBase::carrera($o)->id . '/courier-run', ['run' => $run]);
    });

    it('separar 1 de 4 cuenta otra carrera ($6); devolverla deja $0,75 en cada una', function () {
        $o = CarrerasBase::salen(4);
        CarrerasBase::costos($o);
        CarrerasBase::ajuste(6); // el viaje nuevo lleva el precio del viaje de donde sale, no el ajuste de ahora
        config(['queue.default' => 'no-existe']); // reparte al momento, sin la cola
        ($this->mover)($o[3], null)->assertOk()->assertJsonPath('data.total_usd', 3)->assertJsonPath('data.trips.0.courier_run', ['number' => 2, 'total_usd' => 3,
            'orders' => [['id' => $o[3]->id, 'name' => $o[3]->name]], 'frozen' => false, 'others' => [['number' => 1, 'orders' => [$o[0]->name, $o[1]->name, $o[2]->name]]]]);

        expect(CarrerasBase::partes())->toBe([1.0, 1.0, 1.0, 3.0])->and(CarrerasBase::ganancias())->toBe([1.0, 1.0, 1.0, 3.0])->and(CarrerasBase::costos($o))->toBe([1.0, 1.0, 1.0, 3.0])
            ->and(CarrerasBase::delivery())->toBe([6.0, 6.0])->and(CourierRuns::countTrips(AgencyTrip::all()))->toBe(2)
            ->and(DB::table('order_activity_logs')->where('order_id', $o[3]->id)->latest('id')->value('description'))->toBe('Salió en otro viaje: va sola en otra carrera de encomiendas de $3,00.');
        $log = DB::table('delivery_audit_logs')->where('action', 'courier_trip_moved')->first();
        expect([$log->subject_type, (int) $log->subject_id, (int) $log->user_id])->toBe(['agency_trip', CarrerasBase::carrera($o[3])->id, 1])
            ->and(json_decode($log->before, true))->toBe(['courier_run' => 1])->and(json_decode($log->after, true)['courier_run'])->toBe(2);

        ($this->mover)($o[3], 1)->assertOk();
        expect(CarrerasBase::partes())->toBe([0.75, 0.75, 0.75, 0.75])->and(CarrerasBase::ganancias())->toBe([0.75, 0.75, 0.75, 0.75])->and(CarrerasBase::costos($o))->toBe([0.75, 0.75, 0.75, 0.75])
            ->and(DB::table('order_activity_logs')->where('order_id', $o[3]->id)->latest('id')->value('description'))
            ->toBe("Pasó al viaje 1 de encomiendas de ese día, con {$o[0]->name}, {$o[1]->name}, {$o[2]->name}: $3,00 en total, en partes iguales.");
    });

    it('dos en el viaje 2 llevan $1,50; la que sale después entra al viaje del día, y el número de un viaje vacío no se repite', function () {
        $o = CarrerasBase::salen(4);
        ($this->mover)($o[0], null)->assertOk();
        ($this->mover)($o[1], 2)->assertOk();
        expect(CarrerasBase::partes())->toBe([1.5, 1.5, 1.5, 1.5]);
        CarrerasBase::salen(1);
        expect(CarrerasBase::partes())->toBe([1.5, 1.5, 1.0, 1.0, 1.0]);

        // la separada vuelve sin salir: la otra carga su viaje; si sale otra vez, va al viaje del día
        CarrerasBase::pasar($o[0], 'Asignado a repartidor');
        expect(CarrerasBase::partes())->toBe([3.0, 1.0, 1.0, 1.0]);
        CarrerasBase::pasar($o[0], 'En ruta');
        expect(CarrerasBase::carrera($o[0])->courier_run)->toBe(1)->and(CarrerasBase::partes())->toBe([3.0, 0.75, 0.75, 0.75, 0.75]);
        CarrerasBase::pasar($o[1], 'Asignado a repartidor');
        ($this->mover)($o[2], 2)->assertStatus(422)->assertJsonPath('message', 'Ese viaje ya no tiene pedidos: recarga la página.');
        ($this->mover)($o[2], null)->assertOk();
        expect(CarrerasBase::carrera($o[2])->courier_run)->toBe(3);
    });

    it('si el viaje 1 queda vacío, el otro pasa a ser el 1: la que sale después va con ellas y sigue siendo una sola carrera', function () {
        [$a, $b] = CarrerasBase::salen(2);
        ($this->mover)($a, null)->assertOk();
        ($this->mover)($b, 2)->assertOk()->assertJsonPath('data.trips.0.courier_run.number', 1);
        expect(CarrerasBase::partes())->toBe([1.5, 1.5])
            ->and(DB::table('order_activity_logs')->where('order_id', $b->id)->latest('id')->value('description'))->toBe("Pasó al viaje 1 de encomiendas de ese día, con {$a->name}: $3,00 en total, en partes iguales.");
        CarrerasBase::ajuste(6);
        CarrerasBase::salen(1);

        expect(CarrerasBase::partes())->toBe([1.0, 1.0, 1.0])->and(CourierRuns::countTrips(AgencyTrip::all()))->toBe(1);
    });

    it('mover también avisa a los números de un viaje que no se movió y seguía sin repartir', function () {
        $o = CarrerasBase::salen(3);
        ($this->mover)($o[1], null)->assertOk(); // viaje 2
        ($this->mover)($o[2], null)->assertOk(); // viaje 3
        config(['queue.default' => 'no-existe']);
        [$e] = CarrerasBase::salen(1);
        expect(CarrerasBase::costos([$o[0], $e]))->toBe([3.0, 3.0]);
        DB::table('order_financials')->update(['stale_at' => null]);
        ($this->mover)($o[2], 2)->assertOk();

        // marcados para recalcular: los dos que se movieron y los dos del viaje 1
        expect(CarrerasBase::partes())->toBe([1.5, 1.5, 1.5, 1.5])
            ->and(DB::table('order_financials')->whereNotNull('stale_at')->orderBy('order_id')->pluck('order_id')->all())->toEqual([$o[0]->id, $o[1]->id, $o[2]->id, $e->id]);
    });

    it('el historial del pedido se escribe al confirmar: con las carreras bloqueadas no pide el candado del pedido', function () {
        [$a] = CarrerasBase::salen(2);
        $nivel = null;
        OrderActivityLog::creating(function () use (&$nivel) {
            $nivel = DB::transactionLevel();
        });
        ($this->mover)($a, null)->assertOk();

        expect($nivel)->toBe(0);
    });

    it('la que vuelve y sale otra vez el mismo día: su segunda salida se separa y se pagan las dos', function () {
        [$a, $b] = CarrerasBase::salen(2);
        CarrerasBase::pasar($a, 'Novedades');
        CarrerasBase::pasar($a, 'En ruta');
        expect(CarrerasBase::partes())->toBe([1.5, 1.5, 0.0]);
        ($this->mover)($a, null)->assertOk()->assertJsonPath('data.total_usd', 4.5);

        expect(CarrerasBase::partes())->toBe([1.5, 1.5, 3.0])->and(CarrerasBase::costos([$a, $b]))->toBe([4.5, 1.5]);
    });

    it('la que se marcó otro día se puede sumar al viaje, o contar aparte con el precio de ahora', function () {
        [$tarde] = CarrerasBase::salen(1, ['courier_shipment' => false]);
        [$o] = CarrerasBase::salen(1);
        ($this->mover)($tarde, 1)->assertStatus(422)->assertJsonPath('message', 'Ese pedido no es una encomienda.');
        $this->getJson("/api/orders/{$tarde->id}/trips")->assertJsonMissingPath('data.trips.0.courier_others');
        Carbon::setTestNow('2026-12-23 10:00:00');
        $tarde->update(['courier_shipment' => true]);
        expect(CarrerasBase::carrera($tarde)->courier_run)->toBeNull();
        $this->getJson("/api/orders/{$tarde->id}/trips")->assertJsonPath('data.trips.0.courier_run', null)->assertJsonPath('data.trips.0.courier_others', [['number' => 1, 'orders' => [$o->name]]]);

        ($this->mover)($tarde, 1)->assertOk();
        expect(CarrerasBase::partes())->toBe([1.5, 1.5]);
        DB::table('agency_trips')->where('order_id', $tarde->id)->update(['courier_run' => null, 'courier_run_usd' => null]);
        CarrerasBase::ajuste(4);
        ($this->mover)($tarde, null)->assertOk();
        expect(CarrerasBase::partes())->toBe([4.0, 3.0])->and(CarrerasBase::carrera($tarde)->courier_run)->toBe(2);
    });

    it('lo que no se puede, y por qué', function () {
        [$a, $b] = CarrerasBase::salen(2);
        ($this->mover)($a, 1)->assertStatus(422)->assertJsonPath('message', 'Ya va en ese viaje.');
        ($this->mover)($a, 7)->assertStatus(422)->assertJsonPath('message', 'Ese viaje ya no tiene pedidos: recarga la página.');
        $this->postJson('/api/agency-trips/' . CarrerasBase::carrera($a)->id . '/courier-run', [])->assertStatus(422)->assertJsonPath('message', 'Elige en cuál viaje salió.');
        ($this->mover)($a, null)->assertOk();
        foreach ([$a, $b] as $sola) {
            ($this->mover)($sola, null)->assertStatus(422)->assertJsonPath('message', 'Ya va sola.');
        }
        CarrerasBase::pasar($a, 'Asignado a repartidor');
        ($this->mover)($a, 1)->assertStatus(422)->assertJsonPath('message', 'Esa carrera está anulada.');
        // el viaje de otra agencia no se ve ni se elige
        [$otra] = CarrerasBase::salen(1, ['agency_id' => 6]);
        $this->getJson("/api/orders/{$otra->id}/trips")->assertJsonPath('data.trips.0.courier_run.others', []);

        expect(CarrerasBase::partes())->toBe([3.0]);
    });

    it('solo el Admin: Master ve las carreras, sin los otros viajes', function () {
        [$a, $b] = CarrerasBase::salen(2);
        ($this->mover)($a, null)->assertOk();
        foreach ([PedidosBase::rol('Master'), User::find(5), PedidosBase::rol('Gerente'), PedidosBase::rol('Vendedor')] as $i => $u) {
            Sanctum::actingAs($u);
            ($this->mover)($b, 2)->assertForbidden();
            if ($i === 0) {
                $this->getJson("/api/orders/{$b->id}/trips")->assertOk()->assertJsonPath('data.trips.0.courier_run.number', 1)->assertJsonMissingPath('data.trips.0.courier_run.others');
            }
        }
        expect(CarrerasBase::partes())->toBe([3.0, 3.0]);
    });

    it('sin la migración, lo dice', function () {
        [$a] = CarrerasBase::salen(1);
        Schema::table('agency_trips', fn ($t) => $t->dropColumn(['courier_run', 'courier_run_usd']));
        app()->forgetInstance('schema-check:agency_trips.courier_run');

        ($this->mover)($a, null)->assertStatus(422)->assertJsonPath('message', 'Todavía no se puede: falta actualizar la base de datos.');
        $this->getJson("/api/orders/{$a->id}/trips")->assertOk()->assertJsonMissingPath('data.trips.0.courier_others');
    });
});
