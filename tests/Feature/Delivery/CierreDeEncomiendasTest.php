<?php

use App\Models\AccountPayable;
use App\Models\AgencyClosureRow;
use App\Models\AgencyWeeklyClosure;
use App\Models\DeliveryCheck;
use App\Models\User;
use App\Services\Agencies\AgencyTrips;
use App\Services\Agencies\CourierRuns;
use App\Services\Clients\UnreportedSales;
use App\Services\Delivery\Closures\ClosureAi;
use App\Services\Delivery\Closures\ClosureGap;
use App\Services\Delivery\Closures\ClosureMatcher;
use App\Services\Delivery\Closures\ClosureProcessor;
use App\Services\Delivery\Closures\ClosureReview;
use App\Services\EarningsService;
use App\Services\Inventory\Watch\TheftAlarms;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CarrerasBase;
use Tests\Support\PedidosBase;

// Dueño, 22/12/2026 (FICHA-COSTOS-ENCOMIENDAS, paso 2): en el cierre de la semana, las encomiendas de un día son una sola carrera. Sus
// filas se comparan juntas con el precio del viaje, la cobre la agencia en una fila o repartida, y nunca se paga dos veces.

beforeEach(function () {
    Carbon::setTestNow('2026-12-22 10:00:00'); // martes; la semana es del 21 al 27
    CarrerasBase::esquema();
    Sanctum::actingAs(User::find(1));
});

afterEach(fn () => Carbon::setTestNow());

/** La diferencia por partes suma lo mismo que lo que cobran menos lo que calcula el sistema. */
function cieBrecha(AgencyWeeklyClosure $c): float
{
    return round(array_sum(array_column(ClosureGap::parts($c->rows()->with('discrepancy')->get()
        ->map(fn ($r) => ['kind' => $r->discrepancy?->kind, 'reported' => $r->reported_cost, 'expected' => $r->expected_cost])->all()), 'amount')), 2);
}

it('las filas de una misma carrera se comparan juntas', function (int $n, array $montos, array $casos, float $sistema, ?float $ajuste = null) {
    CarrerasBase::ajuste($ajuste);
    $o = CarrerasBase::salen($n);
    $c = CarrerasBase::cierre(array_map(fn ($m, $i) => [$o[$i], $m], $montos, array_keys($montos)));

    expect(CarrerasBase::casos($c))->toEqual($casos)->and($c->expected_total)->toBe($sistema)
        ->and($c->status)->toBe($casos === [] ? 'listo_pago' : 'pendiente_revision')
        ->and($c->summary['trips_without_row'])->toBe(0)
        ->and(round($c->reported_total - $c->expected_total, 2))->toBe(round(array_sum($montos) - $sistema, 2))
        ->and(abs(round(array_sum($montos) - $sistema, 2)) < 0.005 ? 0.0 : cieBrecha($c))->toBe(round(array_sum($montos) - $sistema, 2));
    if ($casos === []) {
        expect($c->final_approved_total)->toBe(round(array_sum($montos), 2));
    }
})->with([
    'una fila de $3' => [4, [3.0], [], 3.0],
    '4 de $0,75' => [4, [0.75, 0.75, 0.75, 0.75], [], 3.0],
    '4 de $3' => [4, [3.0, 3.0, 3.0, 3.0], [[3, 'duplicate', 3.0], [4, 'duplicate', 3.0], [5, 'duplicate', 3.0]], 3.0],
    'una de $3 y 3 vacías' => [4, [null, 3.0, null, null], [], 3.0],
    '3 de $0,75' => [4, [0.75, 0.75, 0.75], [[2, 'amount', -0.75]], 3.0],
    'una de $0 y una de $5' => [4, [0.0, 5.0], [[3, 'amount', 2.0]], 3.0],
    '4 de $1' => [4, [1.0, 1.0, 1.0, 1.0], [[2, 'amount', 1.0]], 3.0],
    '7 de $0,43' => [7, [0.43, 0.43, 0.43, 0.43, 0.43, 0.43, 0.43], [], 3.0],
    '$10 entre 3, 3 filas de $3,33' => [3, [3.33, 3.33, 3.33], [], 10.0, 10.0],
    'ninguna con monto' => [2, [null, null], [[2, 'amount', null]], 3.0],
    'las demás suman más que el viaje' => [3, [5.0, 2.0, 2.0], [[2, 'amount', 2.0], [3, 'duplicate', 2.0], [4, 'duplicate', 2.0]], 3.0],
]);

it('4 de $1: con «Agencia» se pagan $4; con «Sistema», $3', function () {
    $o = CarrerasBase::salen(4);
    $c = CarrerasBase::cierre(array_map(fn ($x) => [$x, 1.0], $o));
    $d = $c->discrepancies()->first();
    app(ClosureReview::class)->resolve($d, 'agency', null, null, 1);
    expect($c->fresh()->final_approved_total)->toBe(4.0);
    app(ClosureReview::class)->reopen($d->fresh(), 1);
    app(ClosureReview::class)->resolve($d->fresh(), 'system', null, null, 1);
    expect($c->fresh()->final_approved_total)->toBe(3.0)->and(CarrerasBase::costos($o))->toBe([0.75, 0.75, 0.75, 0.75]);
});

it('4 de $3 resueltas con «Sistema»: se pagan $3 y cada pedido lleva $0,75 definitivo', function () {
    $o = CarrerasBase::salen(4);
    $c = CarrerasBase::cierre(array_map(fn ($x) => [$x, 3.0], $o));
    expect($c->discrepancies()->first()->reason)->toBe('Las encomiendas de ese día son una sola carrera de $3,00, y ya se cobra en la fila 2.');
    foreach ($c->discrepancies()->get() as $d) {
        $this->postJson("/api/delivery/closure-discrepancies/{$d->id}/resolve", ['option' => 'system'])->assertOk();
    }

    expect($c->fresh()->status)->toBe('listo_pago')->and($c->fresh()->final_approved_total)->toBe(3.0)->and(CarrerasBase::costos($o))->toBe([0.75, 0.75, 0.75, 0.75])
        ->and(DB::table('order_financials')->pluck('delivery_final_trips')->map(fn ($v) => (int) $v)->all())->toBe([1, 1, 1, 1]);
});

it('aprobado en $5: $1,25 cada uno, y el cierre, el P&L, la revisión de los números y la caja suman $5', function () {
    $o = CarrerasBase::salen(4);
    $c = CarrerasBase::cierre([[$o[0], 5.0]]);
    expect($c->discrepancies()->first()->reason)->toBe('Las encomiendas de ese día son una sola carrera de $3,00. La agencia cobra $5,00.')
        ->and(CarrerasBase::delivery())->toBe([3.0, 3.0]); // provisional
    CarrerasBase::costos($o);
    DB::table('order_financials')->update(['stale_at' => null]);
    app(ClosureReview::class)->approveAll($c, null, null, 1);
    expect(DB::table('order_financials')->whereNotNull('stale_at')->count())->toBe(4); // se recalculan todos, no solo el de la fila

    expect(CarrerasBase::costos($o))->toBe([1.25, 1.25, 1.25, 1.25])->and($c->fresh()->final_approved_total)->toBe(5.0)->and(CarrerasBase::delivery())->toBe([5.0, 5.0])
        ->and(AccountPayable::where('source_id', $c->id)->value('amount'))->toBe(5.0);
    $this->getJson("/api/finance/profitability/orders/{$o[3]->id}")->assertOk()->assertJsonPath('trips.0.cost', 1.25)
        ->assertJsonPath('trips.0.source', 'Definitivo: su parte de lo aprobado en el cierre del 21/12 al 27/12');
    $c->fresh()->update(['status' => 'pagado']);
    expect(CarrerasBase::delivery())->toBe([5.0, 5.0]);
});

it('la fila de una encomienda que se anuló la pagan las que quedan', function () {
    $o = CarrerasBase::salen(2);
    $c = CarrerasBase::cierre([[$o[0], 5.0]]);
    CarrerasBase::pasar($o[0], 'Asignado a repartidor');
    app(ClosureReview::class)->approveAll($c, null, null, 1);

    expect(CarrerasBase::costos($o))->toBe([0.0, 5.0])->and(CarrerasBase::delivery())->toBe([5.0, 5.0]);
});

it('enlazar a mano compara otra vez el viaje entero, y pide reabrir el caso resuelto de otra de sus filas', function () {
    $o = CarrerasBase::salen(3);
    $c = CarrerasBase::cierre([[$o[0], 5.0], ['MRW', 3.0], ['Zoom', 1.0]]);
    expect(CarrerasBase::casos($c))->toEqual([[2, 'amount', 2.0], [3, 'unmatched', null], [4, 'unmatched', null]]);
    [$f1, $f2, $f3] = $c->rows()->get()->all();
    $link = fn (AgencyClosureRow $r, $order) => $this->postJson("/api/delivery/closure-rows/{$r->id}/link", ['trip_id' => CarrerasBase::carrera($order)->id]);

    $link($f2, $o[1])->assertOk();
    expect(CarrerasBase::casos($c))->toEqual([[2, 'duplicate', 5.0], [4, 'unmatched', null]]);
    app(ClosureReview::class)->resolve($f1->fresh()->discrepancy, 'system', null, null, 1);
    $link($f3, $o[2])->assertStatus(422)->assertJsonPath('message', 'Reabre primero el caso de la fila 2: va en la misma carrera de encomiendas.');
    expect($f3->fresh()->match_status)->toBe('unmatched');
    app(ClosureReview::class)->reopen($f1->fresh()->discrepancy, 1);
    $link($f3, $o[2])->assertOk();
    expect(CarrerasBase::casos($c))->toEqual([[2, 'duplicate', 5.0], [4, 'duplicate', 1.0]])->and($c->fresh()->expected_total)->toBe(3.0);
});

it('una carrera de encomiendas cobrada en otro cierre no se paga otra vez, aunque la fila sea de otro de sus pedidos', function () {
    $o = CarrerasBase::salen(2);
    CarrerasBase::cierre([[$o[0], 3.0]]);
    $otro = AgencyWeeklyClosure::create(['agency_id' => 5, 'period_start' => '2026-12-28', 'period_end' => '2027-01-03', 'status' => 'pendiente_revision']);
    $file = DB::table('agency_closure_files')->insertGetId(['closure_id' => $otro->id, 'version' => 1, 'path' => 'x', 'original_name' => 'x.csv']);
    $row = AgencyClosureRow::create(['closure_id' => $otro->id, 'file_id' => $file, 'position' => 2, 'raw_data' => [], 'reported_cost' => 3, 'match_status' => 'unmatched', 'is_current' => true]);
    app(ClosureReview::class)->link($row, CarrerasBase::carrera($o[1]), 1, app(ClosureMatcher::class));

    expect(CarrerasBase::casos($otro))->toEqual([[2, 'duplicate', 3.0]])->and($otro->discrepancies()->first()->reason)->toBe('Esta carrera ya se cobró en el cierre de la semana 21/12–27/12.');
});

it('aprobado o pagado: no se anula, y el que vuelve queda «No salió» sin mover dinero ni alarmas', function (string $estado) {
    $o = CarrerasBase::salen(3);
    $c = CarrerasBase::cierre([[$o[0], 3.0]]);
    $c->update(['status' => $estado]);
    $this->postJson('/api/agency-trips/' . CarrerasBase::carrera($o[0])->id . '/void', ['reason' => 'No salió'])->assertStatus(422)
        ->assertJsonPath('message', 'El cierre de esa semana ya está aprobado: esta carrera ya no se cambia.');
    $this->getJson("/api/orders/{$o[0]->id}/trips")->assertJsonPath('data.trips.0.courier_run.frozen', true);

    CarrerasBase::pasar($o[1], 'Asignado a repartidor');
    $o[2]->update(['courier_shipment' => false]);
    expect(CarrerasBase::carrera($o[1])->result)->toBe('no_salio')->and($o[1]->fresh()->status_id)->toBe(PedidosBase::estado('Asignado a repartidor'))
        ->and(CarrerasBase::partes())->toBe([1.0, 1.0, 1.0])->and(CarrerasBase::ganancias())->toBe([1.0, 1.0, 1.0])->and(CarrerasBase::costos($o))->toBe([1.0, 1.0, 1.0]);
    $departed = (new ReflectionMethod(TheftAlarms::class, 'departed'))->invoke(null, DB::table('agency_trips'));
    expect($departed->pluck('order_id')->all())->toBe([$o[0]->id, $o[2]->id]);

    // la que sale después, con esa semana ya aprobada, es una carrera normal
    [$d] = CarrerasBase::salen(1);
    expect(CarrerasBase::carrera($d)->courier_run)->toBeNull()->and(CarrerasBase::carrera($d)->price_usd)->toBe(3.0)->and(CarrerasBase::partes())->toBe([1.0, 1.0, 1.0, 3.0]);
})->with(['listo_pago', 'pagado']);

it('la anulación mira el cierre ella misma: el que se aprobó un instante antes no se pierde', function () {
    $o = CarrerasBase::salen(2);
    $c = CarrerasBase::cierre([[$o[0], 5.0]]);
    $trip = CarrerasBase::carrera($o[0]); // leída antes de aprobar
    app(ClosureReview::class)->approveAll($c, null, null, 1);
    expect(fn () => app(AgencyTrips::class)->void($trip, 1, 'No salió'))->toThrow(DomainException::class, 'El cierre de esa semana ya está aprobado')
        ->and(CarrerasBase::carrera($o[0])->voided_at)->toBeNull()->and(CarrerasBase::ganancias())->toBe([1.5, 1.5]);
});

it('sin archivo, el provisional es una carrera y se cuenta una', function () {
    CarrerasBase::salen(4);
    Carbon::setTestNow('2026-12-29 10:00:00');
    app(ClosureProcessor::class)->openWeeks();
    $c = AgencyWeeklyClosure::first();
    expect($c->trips_count)->toBe(1)->and($c->provisionalTotal())->toBe(3.0);

    $this->postJson('/api/delivery/closures', ['agency_id' => 6, 'week' => '2026-12-22'])->assertOk();
    expect(AgencyWeeklyClosure::where('agency_id', 6)->value('trips_count'))->toBe(0);
});

it('una fila que solo dice «MRW» nunca se aprueba sola', function () {
    CarrerasBase::salen(2);
    $c = CarrerasBase::cierre([['MRW', 3.0]]);

    expect(CarrerasBase::casos($c))->toEqual([[2, 'unmatched', null]])->and($c->status)->toBe('pendiente_revision')->and($c->summary['trips_without_row'])->toBe(1);
});

it('una encomienda sola se compara con la carrera ($3), no con el tarifario por distancia', function () {
    [$o] = CarrerasBase::salen(1);
    DB::table('order_delivery_routes')->insert(['id' => 1, 'order_id' => $o->id, 'agency_id' => 5, 'calculation_status' => 'calculated', 'expected_cost' => 2.5]);
    DB::table('agency_trips')->update(['delivery_route_id' => 1]);

    expect(CarrerasBase::casos(CarrerasBase::cierre([[$o, 2.5]])))->toEqual([[2, 'amount', -0.5]])->and(CarrerasBase::costos([$o]))->toBe([3.0]);
});

it('la tolerancia de la agencia vale para el viaje entero, y los domicilios siguen fila por fila', function () {
    $o = CarrerasBase::salen(2);
    [$casa] = CarrerasBase::salen(1, ['courier_shipment' => false]);
    $c = CarrerasBase::cierre([[$o[0], 1.7], [$casa, 3.0], [$o[1], 1.7]], 0.5);

    expect(CarrerasBase::casos($c))->toEqual([[3, 'no_expected', null]])->and($c->expected_total)->toBe(3.0);
});

it('la pantalla del cierre dice el viaje de cada fila, y al enlazar, el precio del viaje', function () {
    $o = CarrerasBase::salen(2);
    $c = CarrerasBase::cierre([[$o[0], 3.0], ['MRW', 1.0]]);
    $run = ['number' => 1, 'total_usd' => 3, 'orders' => [$o[0]->name, $o[1]->name]];

    $trips = $this->getJson("/api/delivery/closures/{$c->id}/trips")->assertOk()->json('trips');
    expect($trips[1]['courier_run'])->toEqual($run)->and($trips[1]['expected_cost'])->toEqual(3);
    $rows = $this->getJson("/api/delivery/closures/{$c->id}")->assertOk()->json('rows');
    expect($rows[0]['courier_run'])->toEqual($run)->and($rows[1]['courier_run'])->toBeNull();
});

it('el archivo de la agencia, de punta a punta: reparte lo que quedó pendiente y compara', function () {
    config(['queue.default' => 'no-existe']);
    $o = CarrerasBase::salen(2); // la cola no corrió: siguen en $3 cada una
    expect(CarrerasBase::partes())->toBe([3.0, 3.0]);
    config(['queue.default' => 'sync']);
    Illuminate\Support\Facades\Storage::fake('local');
    $c = AgencyWeeklyClosure::create(['agency_id' => 5, 'period_start' => '2026-12-21', 'period_end' => '2026-12-27', 'status' => 'pendiente_archivo']);
    $csv = "Orden,Fecha,Cliente,Monto\n" . implode("\n", array_map(fn ($x) => "{$x->name},22/12/2026,Maria Prueba,3", $o)) . "\n";
    app(ClosureProcessor::class)->upload($c, Illuminate\Http\UploadedFile::fake()->createWithContent('cierre.csv', $csv), 1, false);

    expect($c->fresh()->processing_error)->toBeNull()->and(CarrerasBase::casos($c->fresh()))->toEqual([[3, 'duplicate', 3.0]])
        ->and($c->fresh()->expected_total)->toBe(3.0)->and(CarrerasBase::partes())->toBe([1.5, 1.5]);
});

it('la que sale mientras se empareja el archivo queda repartida antes de aprobar el cierre', function () {
    $o = CarrerasBase::salen(2);
    // La IA puede tardar: en ese rato sale otra, y la cola todavía no la reparte
    app()->bind(ClosureMatcher::class, fn ($app) => new class($app->make(ClosureAi::class)) extends ClosureMatcher {
        public function match(AgencyWeeklyClosure $closure, Collection $rows): array
        {
            $match = parent::match($closure, $rows);
            config(['queue.default' => 'no-existe']);
            CarrerasBase::salen(1);
            config(['queue.default' => 'sync']);
            expect(CarrerasBase::partes())->toBe([1.5, 1.5, 3.0]);

            return $match;
        }
    });
    Illuminate\Support\Facades\Storage::fake('local');
    $c = AgencyWeeklyClosure::create(['agency_id' => 5, 'period_start' => '2026-12-21', 'period_end' => '2026-12-27', 'status' => 'pendiente_archivo']);
    $csv = "Orden,Fecha,Cliente,Monto\n{$o[0]->name},22/12/2026,Maria Prueba,3\n";
    app(ClosureProcessor::class)->upload($c, Illuminate\Http\UploadedFile::fake()->createWithContent('cierre.csv', $csv), 1, false);

    expect($c->fresh()->processing_error)->toBeNull()->and($c->fresh()->status)->toBe('listo_pago')->and($c->fresh()->final_approved_total)->toBe(3.0)
        ->and(CarrerasBase::partes())->toBe([1.0, 1.0, 1.0])->and(CarrerasBase::ganancias())->toBe([1.0, 1.0, 1.0])
        ->and(app(EarningsService::class)->calculateAgencySettlement(Carbon::parse('2026-12-21'), Carbon::parse('2026-12-28'))[0]['total_shipping_cost'])->toBe(3.0);
});

it('una que vuelve y sale otro día de la semana: cada fila va a su viaje, con o sin fecha y en cualquier orden', function (array $filas) {
    [$x, $y] = CarrerasBase::salen(2);
    CarrerasBase::pasar($x, 'Novedades');
    Carbon::setTestNow('2026-12-23 10:00:00');
    CarrerasBase::pasar($x, 'En ruta');
    $c = CarrerasBase::cierre(array_map(fn ($f) => [$f[0] === 'x' ? $x : $y, 3.0, $f[1] ?? null], $filas));

    expect(CarrerasBase::casos($c))->toBe([])->and($c->expected_total)->toBe(6.0)->and($c->status)->toBe('listo_pago')
        ->and($c->summary['trips_without_row'])->toBe(0)->and(CarrerasBase::costos([$x, $y]))->toBe([4.5, 1.5]);
})->with([
    'con fecha' => [[['y', '2026-12-22'], ['x', '2026-12-23']]],
    'con fecha, al revés' => [[['x', '2026-12-23'], ['y', '2026-12-22']]],
    'sin fecha' => [[['y'], ['x']]],
    'sin fecha, al revés' => [[['x'], ['y']]],
]);

it('sin fecha, cada fila va al viaje donde su parte es lo que cobra', function (bool $alReves) {
    [$x, $a, $b, $c] = CarrerasBase::salen(4);
    CarrerasBase::pasar($x, 'Novedades');
    Carbon::setTestNow('2026-12-23 10:00:00');
    CarrerasBase::pasar($x, 'En ruta');
    $filas = [[$x, 0.75], [$a, 0.75], [$b, 0.75], [$c, 0.75], [$x, 3.0]];
    $cierre = CarrerasBase::cierre($alReves ? array_reverse($filas) : $filas);

    expect(CarrerasBase::casos($cierre))->toBe([])->and($cierre->expected_total)->toBe(6.0)->and($cierre->final_approved_total)->toBe(6.0)
        ->and($cierre->status)->toBe('listo_pago')->and($cierre->summary['trips_without_row'])->toBe(0);
})->with(['en ese orden' => false, 'al revés' => true]);

it('la que salió dos veces el mismo día va en un solo viaje: no le quita el suyo a la que salió otro día', function (bool $alReves) {
    [$z, $x] = CarrerasBase::salen(2);
    CarrerasBase::pasar($z, 'Novedades');
    CarrerasBase::pasar($z, 'En ruta');
    CarrerasBase::pasar($x, 'Novedades');
    Carbon::setTestNow('2026-12-23 10:00:00');
    CarrerasBase::pasar($x, 'En ruta');
    expect(CarrerasBase::partes())->toBe([1.5, 1.5, 0.0, 3.0]);
    $filas = [[$x, 3.0], [$z, 3.0]];
    $cierre = CarrerasBase::cierre($alReves ? array_reverse($filas) : $filas);

    expect(CarrerasBase::casos($cierre))->toBe([])->and($cierre->expected_total)->toBe(6.0)->and($cierre->final_approved_total)->toBe(6.0)
        ->and($cierre->status)->toBe('listo_pago')->and($cierre->summary['trips_without_row'])->toBe(0);
})->with(['en ese orden' => false, 'al revés' => true]);

it('la que salió dos días, cobrada los dos: una fila sin fecha y otra con la suya', function () {
    [$x] = CarrerasBase::salen(1);
    CarrerasBase::pasar($x, 'Novedades');
    Carbon::setTestNow('2026-12-23 10:00:00');
    CarrerasBase::pasar($x, 'En ruta');
    $c = CarrerasBase::cierre([[$x, 3.0], [$x, 3.0, '2026-12-22'], [$x, 3.0]]);

    expect(CarrerasBase::casos($c))->toEqual([[4, 'duplicate', 3.0]])->and($c->expected_total)->toBe(6.0);
});

it('un domicilio que salió dos días sigue como siempre: la primera carrera libre, en el orden del archivo', function () {
    [$x] = CarrerasBase::salen(1, ['courier_shipment' => false]);
    CarrerasBase::pasar($x, 'Novedades');
    Carbon::setTestNow('2026-12-23 10:00:00');
    CarrerasBase::pasar($x, 'En ruta');
    $c = CarrerasBase::cierre([[$x, 3.0, '2026-12-23'], [$x, 3.0, '2026-12-22']]);

    expect($c->rows()->orderBy('position')->pluck('matched_trip_id')->all())->toBe(DB::table('agency_trips')->orderBy('id')->pluck('id')->all());
});

it('un viaje cobrado en el cierre de otra semana, ya aprobado, tampoco se mueve', function () {
    Carbon::setTestNow('2026-12-18 10:00:00');
    [$a, $b] = CarrerasBase::salen(2);
    Carbon::setTestNow('2026-12-22 10:00:00');
    $c = CarrerasBase::cierre([['MRW', 3.0]]);
    app(ClosureReview::class)->link($c->rows()->first(), CarrerasBase::carrera($a), 1, app(ClosureMatcher::class));
    expect($c->fresh()->status)->toBe('listo_pago');
    $c->fresh()->update(['status' => 'pagado']);

    $this->getJson("/api/orders/{$a->id}/trips")->assertJsonPath('data.trips.0.courier_run.frozen', true);
    // y una venta no reportada tampoco la anula: se suma al cobro, como las de una semana ya aprobada
    [$anula, $aprobadas] = (new ReflectionMethod(UnreportedSales::class, 'tripsOf'))->invoke(app(UnreportedSales::class), new DeliveryCheck(['order_id' => $a->id]));
    expect($anula)->toHaveCount(0)->and($aprobadas)->toHaveCount(1);
    foreach ([$a, $b] as $o) {
        $this->postJson('/api/agency-trips/' . CarrerasBase::carrera($o)->id . '/void', ['reason' => 'No salió'])->assertStatus(422);
        CarrerasBase::pasar($o, 'Asignado a repartidor');
    }
    expect(CarrerasBase::carrera($a)->result)->toBe('no_salio')->and(CarrerasBase::partes())->toBe([1.5, 1.5])->and(CarrerasBase::costos([$a, $b]))->toBe([1.5, 1.5]);
});

it('la que alcanza a entrar al viaje justo cuando se aprueba el cierre queda como una carrera normal', function () {
    $o = CarrerasBase::salen(2);
    CarrerasBase::cierre([[$o[0], 3.0]]); // cuadra: aprobado solo
    Carbon::setTestNow('2026-12-22 10:00:05');
    [$tarde] = CarrerasBase::salen(1);
    // leyó «sin aprobar» antes de tiempo y nació dentro del viaje, con otro precio
    DB::table('agency_trips')->where('order_id', $tarde->id)->update(['courier_run' => 1, 'courier_run_usd' => 6, 'price_usd' => 6]);
    DB::table('earnings')->where('id', CarrerasBase::carrera($tarde)->earning_id)->update(['amount_usd' => 6]);
    app(CourierRuns::class)->sync(5, '2026-12-22');

    expect(CarrerasBase::carrera($tarde)->courier_run)->toBeNull()->and(CarrerasBase::partes())->toBe([1.5, 1.5, 3.0])->and(CarrerasBase::ganancias())->toBe([1.5, 1.5, 3.0])
        ->and(CarrerasBase::carrera($o[0])->courier_run)->toBe(1);
});

it('la que quedó «No salió» y sale otro día es su primera entrega, no una re-entrega', function () {
    [$o] = CarrerasBase::salen(1);
    CarrerasBase::cierre([[$o, 3.0]]);
    CarrerasBase::pasar($o, 'Asignado a repartidor');
    Carbon::setTestNow('2026-12-29 10:00:00');
    CarrerasBase::pasar($o, 'En ruta');
    expect(CarrerasBase::carrera($o)->type)->toBe('normal');

    CarrerasBase::pasar($o, 'Novedades');
    CarrerasBase::pasar($o, 'En ruta');
    expect(CarrerasBase::carrera($o)->type)->toBe('reentrega');
});

describe('«Salió en otro viaje», con el cierre', function () {
    beforeEach(fn () => $this->mover = fn ($o, ?int $run) => $this->postJson('/api/agency-trips/' . CarrerasBase::carrera($o)->id . '/courier-run', ['run' => $run]));

    it('dos filas de $3 y se separa una: el caso se va y el sistema calcula $6; mover no aprueba el cierre, y se puede devolver', function () {
        $o = CarrerasBase::salen(3);
        $c = CarrerasBase::cierre([[$o[0], 3.0], [$o[1], 3.0]]);
        expect(CarrerasBase::casos($c))->toEqual([[3, 'duplicate', 3.0]]);
        $avisa = 'Listo: las carreras se repartieron de nuevo. Ya no quedan casos en el cierre de la semana 21–27 diciembre: falta que lo apruebes.';
        ($this->mover)($o[1], null)->assertOk()->assertJsonPath('message', $avisa);
        expect(CarrerasBase::casos($c))->toBe([])->and($c->fresh()->status)->toBe('pendiente_revision')->and($c->fresh()->final_approved_total)->toBeNull()->and($c->fresh()->approved_by)->toBeNull();

        // se equivocó: la devuelve, y el cobro vuelve a ser doble
        ($this->mover)($o[1], 1)->assertOk()->assertJsonPath('message', 'Listo: las carreras se repartieron de nuevo.');
        expect(CarrerasBase::casos($c))->toEqual([[3, 'duplicate', 3.0]])->and($c->fresh()->expected_total)->toBe(3.0);

        // era de verdad otro viaje: la separa y aprueba el cierre con su botón
        ($this->mover)($o[1], null)->assertOk();
        $this->getJson("/api/delivery/closures/{$c->id}")->assertJsonPath('closure.approve_all', ['cases' => 0, 'reported' => 0, 'total' => 6]);
        $this->postJson("/api/delivery/closures/{$c->id}/approve", ['option' => 'agency'])->assertOk();
        $c->refresh();
        expect($c->expected_total)->toBe(6.0)->and($c->final_approved_total)->toBe(6.0)->and($c->status)->toBe('listo_pago')
            ->and($c->approved_by)->toEqual(1)->and($c->trips_count)->toBe(2)->and($c->summary['trips_without_row'])->toBe(0)
            ->and(CarrerasBase::costos($o))->toBe([1.5, 3.0, 1.5])->and(CarrerasBase::delivery())->toBe([6.0, 6.0]);
        // queda en el historial de ese cierre
        expect(DB::table('delivery_audit_logs')->where('after->closure_id', $c->id)->where('action', 'courier_trip_moved')->count())->toBe(3);
        ($this->mover)($o[1], 1)->assertStatus(422);
    });

    it('con otro caso abierto se puede devolver, y el cobro vuelve a ser doble', function () {
        $o = CarrerasBase::salen(2);
        $c = CarrerasBase::cierre([[$o[0], 3.0], [$o[1], 3.0], ['MRW', 1.0]]);
        ($this->mover)($o[1], null)->assertOk();
        expect(CarrerasBase::casos($c))->toEqual([[4, 'unmatched', null]])->and($c->fresh()->expected_total)->toBe(6.0)->and($c->fresh()->status)->toBe('pendiente_revision');
        ($this->mover)($o[1], 1)->assertOk();
        expect(CarrerasBase::casos($c))->toEqual([[3, 'duplicate', 3.0], [4, 'unmatched', null]])->and($c->fresh()->expected_total)->toBe(3.0)->and($c->fresh()->trips_count)->toBe(1);
    });

    it('con el caso resuelto pide reabrirlo; reabierto, se separa y da $6', function () {
        $o = CarrerasBase::salen(2);
        $c = CarrerasBase::cierre([[$o[0], 3.0], [$o[1], 3.0], ['MRW', 1.0]]);
        $d = $c->discrepancies()->where('kind', 'duplicate')->first();
        app(ClosureReview::class)->resolve($d, 'system', null, null, 1);
        ($this->mover)($o[0], null)->assertStatus(422)->assertJsonPath('message', 'Reabre primero el caso de la fila 3 del cierre.');
        expect(CarrerasBase::partes())->toBe([1.5, 1.5]);
        app(ClosureReview::class)->reopen($d->fresh(), 1);
        ($this->mover)($o[0], null)->assertOk();

        expect($c->fresh()->expected_total)->toBe(6.0)->and(CarrerasBase::partes())->toBe([3.0, 3.0]);
    });

    it('aprobado o pagado, nada se mueve', function (string $estado) {
        $o = CarrerasBase::salen(2);
        $c = CarrerasBase::cierre([[$o[0], 3.0]]);
        $c->update(['status' => $estado]);
        ($this->mover)($o[0], null)->assertStatus(422)->assertJsonPath('message', 'El cierre de esa semana ya está aprobado: esta carrera ya no se cambia.');
        expect(CarrerasBase::partes())->toBe([1.5, 1.5])->and($c->fresh()->final_approved_total)->toBe(3.0);
    })->with(['listo_pago', 'pagado']);

    it('una que todavía no va en un viaje, cobrada en el cierre aprobado de otra semana, tampoco se mueve', function () {
        Carbon::setTestNow('2026-12-18 10:00:00');
        [$a] = CarrerasBase::salen(1, ['courier_shipment' => false]);
        Carbon::setTestNow('2026-12-22 10:00:00');
        $a->update(['courier_shipment' => true]);
        $c = CarrerasBase::cierre([['MRW', 3.0]]);
        app(ClosureReview::class)->link($c->rows()->first(), CarrerasBase::carrera($a), 1, app(ClosureMatcher::class));
        app(ClosureReview::class)->approveAll($c->fresh(), null, null, 1);

        ($this->mover)($a, null)->assertStatus(422);
        $this->getJson("/api/orders/{$a->id}/trips")->assertJsonMissingPath('data.trips.0.courier_others');
    });

    it('sin archivo, el cierre sigue esperando y el provisional suma los dos viajes', function () {
        $o = CarrerasBase::salen(2);
        $c = AgencyWeeklyClosure::create(['agency_id' => 5, 'period_start' => '2026-12-21', 'period_end' => '2026-12-27', 'status' => 'pendiente_archivo', 'trips_count' => 1]);
        ($this->mover)($o[0], null)->assertOk();

        expect($c->fresh()->status)->toBe('pendiente_archivo')->and($c->fresh()->trips_count)->toBe(2)->and($c->fresh()->provisionalTotal())->toBe(6.0);
    });

    it('al aprobar después de separar, toda la semana queda repartida', function () {
        config(['queue.default' => 'no-existe']);
        $o = CarrerasBase::salen(2);
        $c = CarrerasBase::cierre([[$o[0], 3.0], [$o[1], 3.0]]);
        Carbon::setTestNow('2026-12-23 10:00:00');
        CarrerasBase::salen(2);
        expect(CarrerasBase::partes('2026-12-23'))->toBe([3.0, 3.0]);
        ($this->mover)($o[1], null)->assertOk();
        app(ClosureReview::class)->approveAll($c->fresh(), null, null, 1);

        expect($c->fresh()->status)->toBe('listo_pago')->and(CarrerasBase::partes())->toBe([3.0, 3.0, 1.5, 1.5]);
    });

    it('con dos viajes ese día, el motivo del caso habla de ese viaje', function () {
        $o = CarrerasBase::salen(3);
        $c = CarrerasBase::cierre([[$o[0], 3.0], [$o[1], 3.0], [$o[2], 3.0]]);
        ($this->mover)($o[2], null)->assertOk();

        expect(CarrerasBase::casos($c))->toEqual([[3, 'duplicate', 3.0]])->and($c->discrepancies()->first()->reason)->toBe('Las encomiendas de ese viaje son una sola carrera de $3,00, y ya se cobra en la fila 2.');
    });

    it('la que salió dos veces ese día, separada antes o después del archivo: cada fila va con su viaje', function (bool $antes, bool $alReves) {
        [$x, $a, $b] = CarrerasBase::salen(3);
        CarrerasBase::pasar($x, 'Novedades');
        CarrerasBase::pasar($x, 'En ruta');
        $filas = [[$x, 1.0, '2026-12-22'], [$a, 1.0, '2026-12-22'], [$b, 1.0, '2026-12-22'], [$x, 3.0, '2026-12-22']];
        $antes ? ($this->mover)($x, null)->assertOk() : null;
        $c = CarrerasBase::cierre($alReves ? array_reverse($filas) : $filas);
        $antes ?: ($this->mover)($x, null)->assertOk();

        expect(CarrerasBase::casos($c))->toBe([])->and($c->fresh()->expected_total)->toBe(6.0)->and($c->fresh()->status)->toBe($antes ? 'listo_pago' : 'pendiente_revision')
            ->and($c->fresh()->summary['trips_without_row'])->toBe(0);
    })->with(['antes' => true, 'después' => false])->with(['en ese orden' => false, 'al revés' => true]);

    it('la que salió dos veces y se cobra en una sola fila: separada antes o después del archivo, el sistema calcula lo mismo', function (bool $antes, bool $alReves, int $salida, float $cobra) {
        [$x, $a] = CarrerasBase::salen(2);
        CarrerasBase::pasar($x, 'Novedades');
        CarrerasBase::pasar($x, 'En ruta');
        $ids = DB::table('agency_trips')->where('order_id', $x->id)->orderBy('id')->pluck('id');
        $separar = fn () => $this->postJson("/api/agency-trips/{$ids[$salida]}/courier-run", ['run' => null])->assertOk();
        $antes ? $separar() : null;
        $filas = [[$x, $cobra], [$a, 3.0]];
        $c = CarrerasBase::cierre($alReves ? array_reverse($filas) : $filas);
        $antes ?: $separar();

        expect(CarrerasBase::casos($c))->toEqual($cobra === 3.0 ? [] : [[$alReves ? 3 : 2, 'amount', $cobra - 3]])->and($c->fresh()->expected_total)->toBe(6.0)
            ->and($c->fresh()->summary['trips_without_row'])->toBe(0);
        if (!$antes) { // devolverla deja un solo viaje, cobrado dos veces
            $this->postJson("/api/agency-trips/{$ids[$salida]}/courier-run", ['run' => 1])->assertOk();
            expect($c->fresh()->expected_total)->toBe(3.0)->and(CarrerasBase::casos($c))->toHaveCount(1);
        }
    })->with(['antes' => true, 'después' => false])->with(['en ese orden' => false, 'al revés' => true])->with(['la primera' => 0, 'la segunda' => 1])->with(['cobra $3' => 3.0, 'cobra $2' => 2.0]);

    it('la fila enlazada a mano no cambia de salida al separar', function () {
        [$x, $a] = CarrerasBase::salen(2);
        CarrerasBase::pasar($x, 'Novedades');
        CarrerasBase::pasar($x, 'En ruta');
        $primera = App\Models\AgencyTrip::where('order_id', $x->id)->first();
        $c = CarrerasBase::cierre([[$x, 3.0], [$a, 3.0]]);
        app(ClosureReview::class)->link($c->rows()->first(), $primera, 1, app(ClosureMatcher::class));
        ($this->mover)($x, null)->assertOk();

        expect($c->rows()->first()->matched_trip_id)->toBe($primera->id)->and(CarrerasBase::casos($c))->toEqual([[3, 'duplicate', 3.0]]);
    });

    it('dos cierres pendientes que cobran el mismo viaje: se paga en el primero; separadas, cada uno paga el suyo', function () {
        $o = CarrerasBase::salen(2);
        $c = CarrerasBase::cierre([[$o[0], 3.0], ['MRW', 1.0]]);
        $otro = AgencyWeeklyClosure::create(['agency_id' => 5, 'period_start' => '2026-12-28', 'period_end' => '2027-01-03', 'status' => 'pendiente_revision']);
        $file = DB::table('agency_closure_files')->insertGetId(['closure_id' => $otro->id, 'version' => 1, 'path' => 'x', 'original_name' => 'x.csv']);
        $fila = fn (int $pos) => AgencyClosureRow::create(['closure_id' => $otro->id, 'file_id' => $file, 'position' => $pos, 'raw_data' => [], 'reported_cost' => 3, 'match_status' => 'unmatched', 'is_current' => true]);
        [$f] = [$fila(2), $fila(3)];
        app(ClosureReview::class)->evaluate($otro);
        app(ClosureReview::class)->link($f, CarrerasBase::carrera($o[1]), 1, app(ClosureMatcher::class));
        $doble = [[2, 'duplicate', 3.0], [3, 'unmatched', null]];
        expect(CarrerasBase::casos($otro))->toEqual($doble);

        ($this->mover)($o[1], null)->assertOk();
        expect(CarrerasBase::casos($otro))->toEqual([[3, 'unmatched', null]])->and(CarrerasBase::casos($c))->toEqual([[3, 'unmatched', null]]);
        ($this->mover)($o[1], 1)->assertOk();
        expect(CarrerasBase::casos($otro))->toEqual($doble)->and(CarrerasBase::casos($c))->toEqual([[3, 'unmatched', null]]);
    });
});
