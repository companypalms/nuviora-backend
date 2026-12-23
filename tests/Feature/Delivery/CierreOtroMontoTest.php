<?php

use App\Models\AgencyClosureRow;
use App\Models\AgencyTrip;
use App\Models\AgencyWeeklyClosure;
use App\Models\DeliveryCheck;
use App\Models\Order;
use App\Models\User;
use App\Services\Agencies\AgencyTrips;
use App\Services\Clients\UnreportedSales;
use App\Services\Delivery\Closures\ClosureGap;
use App\Services\Delivery\Closures\ClosureMatcher;
use App\Services\Delivery\Closures\ClosureReview;
use App\Services\Delivery\Closures\ClosureShares;
use App\Services\Finance\FinancialCpa;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CarrerasBase;
use Tests\Support\PedidosBase;

// Dueño, 23/12/2026 (FICHA-CINCO-ARREGLOS-DE-DINERO, versión C). «Otro monto…»: la ganancia usa lo que se pagó, repartido entre los pedidos
// del cierre. La carrera anulada que la agencia igual cobra: el sistema dice $0 y decide él; si la paga, la carga su pedido.

beforeEach(function () {
    Carbon::setTestNow('2026-12-22 10:00:00'); // martes; la semana es del 21 al 27
    CarrerasBase::esquema();
    Schema::create('delivery_checks', function ($t) {
        $t->id();
        foreach (['order_id', 'agency_id', 'decided_by', 'charge_id'] as $c) {
            $t->unsignedBigInteger($c)->nullable();
        }
        $t->string('decision')->nullable();
        foreach (['alarm_at', 'left_at', 'decided_at'] as $c) {
            $t->timestamp($c)->nullable();
        }
        $t->json('voided_trips')->nullable();
        $t->timestamps();
    });
    app()->forgetInstance('schema-check:delivery_checks.voided_trips');
    Sanctum::actingAs(User::find(1));
});

afterEach(fn () => Carbon::setTestNow());

/** Un domicilio que salió, con lo que calcula el sistema por su ruta. */
function comDomicilio(float $costo = 3): Order
{
    [$o] = CarrerasBase::salen(1, ['courier_shipment' => false]);
    $ruta = DB::table('order_delivery_routes')->insertGetId(['order_id' => $o->id, 'agency_id' => 5, 'calculation_status' => 'calculated', 'expected_cost' => $costo]);
    DB::table('agency_trips')->where('order_id', $o->id)->update(['delivery_route_id' => $ruta]);

    return $o;
}

function comAprobar($test, AgencyWeeklyClosure $c, ?float $monto = null)
{
    return $test->postJson("/api/delivery/closures/{$c->id}/approve", $monto === null ? ['option' => 'agency'] : ['option' => 'manual', 'amount' => $monto, 'reason' => 'Lo acordado']);
}

function comAnular($test, Order $o, string $porque = 'No se hizo')
{
    return $test->postJson('/api/agency-trips/' . CarrerasBase::carrera($o)->id . '/void', ['reason' => $porque]);
}

/** Lo que guarda cada fila para la ganancia. */
function comPartes(AgencyWeeklyClosure $c): array
{
    return $c->rows()->orderBy('position')->pluck('profit_cost')->all();
}

/** La diferencia por partes suma lo que cobran menos lo que calcula el sistema. */
function comBrecha(AgencyWeeklyClosure $c): float
{
    return round(array_sum(array_column(ClosureGap::parts($c->rows()->with('discrepancy')->get()
        ->map(fn ($r) => ['kind' => $r->discrepancy?->kind, 'reported' => $r->reported_cost, 'expected' => $r->expected_cost])->all()), 'amount')), 2);
}

describe('«Otro monto…»', function () {
    it('$5, $3 y $3 pagados en $9: $4,09, $2,46 y $2,45, y los cuatro lectores dicen lo mismo', function () {
        $o = [comDomicilio(5), comDomicilio(3), comDomicilio(3)];
        $c = CarrerasBase::cierre([[$o[0], 5.0], [$o[1], 3.0], [$o[2], 3.0]]);
        CarrerasBase::costos($o);
        DB::table('order_financials')->update(['stale_at' => null]);
        comAprobar($this, $c, 9)->assertOk();
        expect(DB::table('order_financials')->whereNotNull('stale_at')->count())->toBe(3); // el cierre ya estaba listo: su estado no cambia, y se recalculan igual

        expect(comPartes($c))->toBe([4.09, 2.46, 2.45])->and(CarrerasBase::costos($o))->toBe([4.09, 2.46, 2.45])->and(CarrerasBase::delivery())->toBe([9.0, 9.0])
            ->and($c->rows()->pluck('approved_cost')->all())->toBe([5.0, 3.0, 3.0]); // lo aprobado en cada fila no se toca
        $this->getJson("/api/finance/profitability/orders/{$o[0]->id}")->assertOk()->assertJsonPath('trips.0.cost', 4.09)
            ->assertJsonPath('trips.0.source', 'Definitivo: aprobado en el cierre del 21/12 al 27/12, que pagaste por otro monto: se repartió entre sus pedidos');
        DB::table('accounts_payable')->delete(); // aquí no están las tablas de sus pagos
        $this->getJson("/api/delivery/closures/{$c->id}")->assertJsonPath('rows.0.profit_cost', 4.09)->assertJsonPath('rows.0.approved_cost', 5);
    });

    it('la agencia cobra $5 y acuerdan $3: la ganancia resta $3', function () {
        $o = comDomicilio(3);
        $c = CarrerasBase::cierre([[$o, 5.0]]);
        comAprobar($this, $c, 3)->assertOk();

        expect(CarrerasBase::costos([$o]))->toBe([3.0])->and($c->fresh()->final_approved_total)->toBe(3.0)->and(CarrerasBase::delivery())->toBe([3.0, 3.0]);
    });

    it('un viaje cobrado 4 veces más un domicilio: pesa lo que costaba, no lo que cobraron', function () {
        $e = CarrerasBase::salen(4);
        $d = comDomicilio(5);
        $c = CarrerasBase::cierre([...array_map(fn ($x) => [$x, 3.0], $e), [$d, 5.0]]);
        comAprobar($this, $c, 8)->assertOk();

        expect(comPartes($c))->toBe([3.0, 0.0, 0.0, 0.0, 5.0])->and(CarrerasBase::costos([...$e, $d]))->toBe([0.75, 0.75, 0.75, 0.75, 5.0])->and(CarrerasBase::delivery())->toBe([8.0, 8.0]);
        $this->getJson("/api/finance/profitability/orders/{$e[1]->id}")->assertJsonPath('trips.0.cost', 0.75)
            ->assertJsonPath('trips.0.source', 'Definitivo: su parte de lo aprobado en el cierre del 21/12 al 27/12, que pagaste por otro monto: se repartió entre sus pedidos');
    });

    it('de un monto a otro se reparte desde cero, y con «lo de la agencia» vuelve a lo aprobado', function () {
        $o = [comDomicilio(5), comDomicilio(3)];
        $c = CarrerasBase::cierre([[$o[0], 5.0], [$o[1], 3.0]]);
        comAprobar($this, $c, 4)->assertOk();
        expect(comPartes($c))->toBe([2.5, 1.5]);
        comAprobar($this, $c, 16)->assertOk();
        expect(comPartes($c))->toBe([10.0, 6.0])->and(CarrerasBase::costos($o))->toBe([10.0, 6.0]);
        comAprobar($this, $c)->assertOk();
        expect(comPartes($c))->toBe([null, null])->and(CarrerasBase::costos($o))->toBe([5.0, 3.0])->and($c->fresh()->final_approved_total)->toBe(8.0);
    });

    it('al reabrir un caso, el reparto se borra', function () {
        $o = comDomicilio(3);
        $c = CarrerasBase::cierre([[$o, 5.0]]);
        comAprobar($this, $c, 4)->assertOk();
        expect(comPartes($c))->toBe([4.0]);
        app(ClosureReview::class)->reopen($c->discrepancies()->first(), 1);

        expect(comPartes($c))->toBe([null])->and($c->fresh()->manual_total)->toBeNull()->and(CarrerasBase::costos([$o]))->toBe([3.0]);
    });

    it('las filas sin pedido no llevan parte: la cargan los que existen, y la pantalla lo avisa antes', function () {
        $o = comDomicilio(5);
        $c = CarrerasBase::cierre([[$o, 5.0], ['No sé quién', 5.0]]);
        $this->getJson("/api/delivery/closures/{$c->id}")->assertJsonPath('closure.approve_warnings', ['voided' => ['count' => 0, 'amount' => 0], 'unlinked' => ['count' => 1, 'amount' => 5]]);
        comAprobar($this, $c, 7)->assertOk();

        expect(comPartes($c))->toBe([7.0, 0.0])->and(CarrerasBase::costos([$o]))->toBe([7.0])->and(CarrerasBase::delivery())->toBe([7.0, 7.0]);
    });

    it('ninguna fila tiene pedido: no hay entre quién repartir y no se rompe', function () {
        $c = CarrerasBase::cierre([['No sé quién', 5.0]]);
        comAprobar($this, $c, 4)->assertOk();

        expect(comPartes($c))->toBe([0.0])->and($c->fresh()->final_approved_total)->toBe(4.0);
    });

    it('acordado en $0, montos negativos y todo en $0', function () {
        $o = [comDomicilio(5), comDomicilio(3)];
        $c = CarrerasBase::cierre([[$o[0], 5.0], [$o[1], -3.0]]);
        app(ClosureReview::class)->resolve($c->discrepancies()->first(), 'manual', -3.0, 'Ajuste de la agencia', 1);
        comAprobar($this, $c, 4)->assertOk();
        expect(comPartes($c))->toBe([4.0, 0.0]); // un negativo pesa $0
        comAprobar($this, $c, 0)->assertOk();
        expect(comPartes($c))->toBe([0.0, 0.0])->and(CarrerasBase::costos($o))->toBe([0.0, 0.0]);
    });

    it('la suma da siempre el monto exacto', function (float $total, array $pesos) {
        $partes = ClosureShares::split($total, $pesos);
        expect(round(array_sum($partes), 2))->toBe($total)->and(min($partes))->toBeGreaterThanOrEqual(0.0);
    })->with([
        [10.0, [1 => 3.0, 2 => 3.0, 3 => 3.0]], [0.01, [1 => 5.0, 2 => 3.0]], [0.29, [1 => 0.1, 2 => 0.2, 3 => 0.7]], [1234.56, array_fill(1, 97, 2.35)],
        [57.35, [1 => 0.0, 2 => 4.35, 3 => 1.1]], [1.1, [1 => 1.1]], [0.0, [1 => 1.0, 2 => 2.0]],
    ]);

    it('se reparte antes de los descuentos por piezas perdidas', function () {
        $o = comDomicilio(5);
        $c = CarrerasBase::cierre([[$o, 6.0]]);
        comAprobar($this, $c, 5)->assertOk();
        $c->fresh()->update(['status' => 'pagado', 'payment_amount' => 2.0]); // se le descontaron $3

        expect(CarrerasBase::costos([$o]))->toBe([5.0])->and(CarrerasBase::delivery())->toBe([5.0, 5.0]);
    });

    it('sin la migración, como antes', function () {
        Schema::table('agency_closure_rows', fn ($t) => $t->dropColumn('profit_cost'));
        app()->forgetInstance('schema-check:agency_closure_rows.profit_cost');
        $o = comDomicilio(5);
        $c = CarrerasBase::cierre([[$o, 5.0]]);
        comAprobar($this, $c, 3)->assertOk();

        expect(CarrerasBase::costos([$o]))->toBe([5.0])->and(CarrerasBase::delivery())->toBe([5.0, 5.0]);
        DB::table('accounts_payable')->delete(); // aquí no están las tablas de sus pagos
        $this->getJson("/api/delivery/closures/{$c->id}")->assertOk();
        $this->artisan('cierres:otro-monto')->assertFailed();
    });

    it('los cierres viejos: primero solo cuenta; con --aplicar corrige una vez, sin tocar pagos', function () {
        $o = [comDomicilio(5), comDomicilio(3)];
        $c = CarrerasBase::cierre([[$o[0], 5.0], [$o[1], 3.0]]);
        comAprobar($this, $c, 4)->assertOk();
        $c->fresh()->update(['status' => 'pagado']);
        DB::table('agency_closure_rows')->update(['profit_cost' => null]); // como quedó antes de esta versión
        $debe = DB::table('accounts_payable')->get();

        $this->artisan('cierres:otro-monto')->expectsOutputToContain('Por corregir: 1. La ganancia cambia +$4,00 en total.')->assertSuccessful();
        expect(comPartes($c))->toBe([null, null]);
        $this->artisan('cierres:otro-monto', ['--aplicar' => true])->expectsOutputToContain('Corregidos: 1.')->assertSuccessful();
        expect(comPartes($c))->toBe([2.5, 1.5])->and(CarrerasBase::costos($o))->toBe([2.5, 1.5])->and($c->fresh()->status)->toBe('pagado')->and(DB::table('accounts_payable')->get())->toEqual($debe);
        $this->artisan('cierres:otro-monto')->expectsOutputToContain('No hay ningún cierre con otro monto por corregir.')->assertSuccessful();
    });
});

describe('la carrera anulada', function () {
    it('con el cierre por revisar, su fila vuelve a revisión con $0; si se paga, la carga su pedido', function () {
        $o = comDomicilio(3);
        $x = comDomicilio(4);
        $c = CarrerasBase::cierre([[$o, 3.0], [$x, 5.0]]); // la otra deja el cierre por revisar
        expect(CarrerasBase::casos($c))->toEqual([[3, 'amount', 1.0]]);
        comAnular($this, $o)->assertOk()->assertJsonPath('message', 'Carrera anulada. La agencia ya la cobró: su fila quedó por revisar en el cierre de esa semana, y decides si se paga.');

        $c->refresh();
        expect(CarrerasBase::casos($c))->toEqual([[2, 'amount', 3.0], [3, 'amount', 1.0]])->and($c->expected_total)->toBe(4.0)->and($c->reported_total)->toBe(8.0)
            ->and(comBrecha($c))->toBe(4.0)->and($c->trips_count)->toBe(1)->and($c->status)->toBe('pendiente_revision');
        $d = $c->rows()->where('position', 2)->first()->discrepancy;
        expect($d->expected_cost)->toBe(0.0)->and($d->reason)->toBe('Esta carrera se anuló (No se hizo): el sistema no la paga. Si de verdad se hizo, puedes pagarla.');
        $this->getJson("/api/delivery/closures/{$c->id}")->assertJsonPath('closure.approve_warnings.voided', ['count' => 1, 'amount' => 3])->assertJsonPath('rows.0.voided', true)->assertJsonPath('rows.1.voided', false);

        comAprobar($this, $c)->assertOk(); // «Aprobar lo de la agencia» también paga la anulada
        expect($c->fresh()->final_approved_total)->toBe(8.0)->and(CarrerasBase::costos([$o, $x]))->toBe([3.0, 5.0])->and(CarrerasBase::delivery())->toBe([8.0, 8.0]);
        $this->getJson("/api/finance/profitability/orders/{$o->id}")->assertJsonPath('trips.0.cost', 3)
            ->assertJsonPath('trips.0.source', 'Anulada, pero se le pagó a la agencia en el cierre del 21/12 al 27/12');
    });

    it('si se decide no pagarla, nadie la carga', function () {
        $o = comDomicilio(3);
        $c = CarrerasBase::cierre([[$o, 5.0]]);
        comAnular($this, $o)->assertOk();
        app(ClosureReview::class)->resolve($c->discrepancies()->first(), 'system', null, null, 1);

        expect($c->fresh()->final_approved_total)->toBe(0.0)->and(CarrerasBase::costos([$o]))->toBe([0.0])->and(CarrerasBase::delivery())->toBe([0.0, 0.0]);
        $this->getJson("/api/finance/profitability/orders/{$o->id}")->assertJsonPath('trips.0.source', 'Anulada: no cuenta');
    });

    it('anulada antes de subir el archivo: por número (con o sin su prefijo) o por teléfono, es el mismo caso', function (string $como) {
        $o = comDomicilio(3);
        if ($como === 'teléfono') {
            $cliente = DB::table('clients')->insertGetId(['first_name' => 'Ana', 'phone' => '+584121234567']);
            DB::table('orders')->where('id', $o->id)->update(['client_id' => $cliente]);
        }
        if ($como === 'sin prefijo') {
            DB::table('orders')->where('id', $o->id)->update(['name' => 'WEB-27344']);
        }
        comAnular($this, $o)->assertOk()->assertJsonPath('message', 'Carrera anulada');
        $c = AgencyWeeklyClosure::create(['agency_id' => 5, 'period_start' => '2026-12-21', 'period_end' => '2026-12-27', 'status' => 'procesando']);
        $file = DB::table('agency_closure_files')->insertGetId(['closure_id' => $c->id, 'version' => 1, 'path' => 'x', 'original_name' => 'x.csv']);
        $row = AgencyClosureRow::create(['closure_id' => $c->id, 'file_id' => $file, 'position' => 2, 'raw_data' => [], 'reported_cost' => 3, 'match_status' => 'unmatched', 'is_current' => true]
            + match ($como) { 'teléfono' => ['phone_key' => '04121234567'], 'sin prefijo' => ['order_key' => '27344'], default => ['order_key' => ltrim($o->name, '#')] });
        app(ClosureMatcher::class)->match($c, collect([$row]));
        app(ClosureReview::class)->evaluate($c->fresh());

        expect(CarrerasBase::casos($c))->toEqual([[2, 'amount', 3.0]])->and($c->fresh()->expected_total)->toBe(0.0)->and((int) $row->fresh()->matched_order_id)->toBe($o->id);
        comAprobar($this, $c)->assertOk();
        expect(CarrerasBase::costos([$o]))->toBe([3.0]);
    })->with(['número', 'sin prefijo', 'teléfono']);

    it('si el pedido tiene otra carrera viva esa semana, la fila va a la viva', function () {
        $o = comDomicilio(3);
        comAnular($this, $o)->assertOk();
        CarrerasBase::pasar($o, 'Asignado a repartidor');
        CarrerasBase::pasar($o, 'En ruta');
        $viva = CarrerasBase::carrera($o);
        $c = CarrerasBase::cierre([[$o, 3.0]]);

        expect($viva->voided_at)->toBeNull()->and((int) $c->rows()->first()->matched_trip_id)->toBe($viva->id);
    });

    it('con el cierre aprobado o pagado no se anula, y la pantalla dice por qué, también al Master', function (string $estado) {
        $o = comDomicilio(3);
        $c = CarrerasBase::cierre([[$o, 3.0]]);
        $c->update(['status' => $estado]);
        $porque = 'El cierre de esa semana ya está aprobado: esta carrera ya no se cambia.';
        Sanctum::actingAs(PedidosBase::rol('Master', 'Master', 9));
        comAnular($this, $o)->assertStatus(422)->assertJsonPath('message', $porque);
        $this->getJson("/api/orders/{$o->id}/trips")->assertOk()->assertJsonPath('data.trips.0.void_blocked', $porque)->assertJsonPath('data.count', 1);

        expect(CarrerasBase::carrera($o)->voided_at)->toBeNull()->and(CarrerasBase::ganancias())->toBe([3.0])->and(CarrerasBase::costos([$o]))->toBe([3.0]);
    })->with(['listo_pago', 'pagado']);

    it('cobrada en el cierre aprobado de otra semana: tampoco', function () {
        Carbon::setTestNow('2026-12-18 10:00:00');
        $o = comDomicilio(3);
        Carbon::setTestNow('2026-12-22 10:00:00');
        $this->getJson("/api/orders/{$o->id}/trips")->assertJsonPath('data.trips.0.void_blocked', null);
        $c = CarrerasBase::cierre([['Ana', 3.0]]);
        app(ClosureReview::class)->link($c->rows()->first(), CarrerasBase::carrera($o), 1, app(ClosureMatcher::class));
        app(ClosureReview::class)->approveAll($c->fresh(), null, null, 1);

        comAnular($this, $o)->assertStatus(422);
        $this->getJson("/api/orders/{$o->id}/trips")->assertJsonPath('data.trips.0.void_blocked', 'El cierre de esa semana ya está aprobado: esta carrera ya no se cambia.');
    });

    it('el que vuelve sin salir, con la semana aprobada: si la agencia lo cobró queda «No salió»; si no, se anula como siempre', function () {
        $cobrado = comDomicilio(3);
        $no = comDomicilio(3);
        $c = CarrerasBase::cierre([[$cobrado, 3.0]]);
        expect($c->status)->toBe('listo_pago');
        CarrerasBase::pasar($cobrado, 'Asignado a repartidor');
        CarrerasBase::pasar($no, 'Asignado a repartidor');

        expect(CarrerasBase::carrera($cobrado)->result)->toBe('no_salio')->and(CarrerasBase::carrera($cobrado)->voided_at)->toBeNull()
            ->and(CarrerasBase::carrera($no)->voided_at)->not->toBeNull()->and(CarrerasBase::costos([$cobrado, $no]))->toBe([3.0, 0.0]);
    });

    it('dos personas a la vez: un solo caso, y queda el motivo de la primera', function () {
        $o = comDomicilio(3);
        $c = CarrerasBase::cierre([[$o, 5.0]]);
        [$uno, $dos] = [CarrerasBase::carrera($o), CarrerasBase::carrera($o)]; // las dos la leyeron viva
        app(AgencyTrips::class)->void($uno, 1, 'La primera');
        app(AgencyTrips::class)->void($dos, 1, 'La segunda');

        expect(CarrerasBase::casos($c))->toEqual([[2, 'amount', 5.0]])->and(CarrerasBase::carrera($o)->void_reason)->toBe('La primera')
            ->and(DB::table('order_activity_logs')->where('description', 'like', 'Carrera anulada%')->count())->toBe(1);
    });

    it('un caso ya resuelto vuelve a revisión, y el de antes queda en el historial', function () {
        $o = comDomicilio(3);
        $x = comDomicilio(3);
        $c = CarrerasBase::cierre([[$o, 5.0], [$x, 4.0]]);
        app(ClosureReview::class)->resolve($c->rows()->first()->discrepancy, 'agency', null, null, 1);
        comAnular($this, $o)->assertOk();

        expect($c->rows()->first()->discrepancy->status)->toBe('open')->and($c->rows()->first()->approved_cost)->toBeNull()
            ->and(DB::table('agency_closure_discrepancies')->where('is_current', false)->where('status', 'resolved')->count())->toBe(1);
    });

    it('cobrada dos veces: una por la anulada y la otra repetida', function (bool $encomienda) {
        $o = $encomienda ? CarrerasBase::salen(1)[0] : comDomicilio(3);
        $c = CarrerasBase::cierre([[$o, 3.0], [$o, 3.0]]);
        comAnular($this, $o)->assertOk();

        expect(CarrerasBase::casos($c))->toEqual([[2, 'amount', 3.0], [3, 'duplicate', 3.0]])->and($c->fresh()->expected_total)->toBe(0.0)->and(comBrecha($c))->toBe(6.0);
    })->with(['domicilio' => false, 'encomienda' => true]);

    it('una encomienda con otras vivas no cambia la fila; al anularse la última, vuelve a revisión', function () {
        $o = CarrerasBase::salen(2);
        $c = CarrerasBase::cierre([[$o[0], 5.0]]);
        comAnular($this, $o[0])->assertOk()->assertJsonPath('message', 'Carrera anulada');
        expect(CarrerasBase::casos($c))->toEqual([[2, 'amount', 2.0]]);
        // La fila está a nombre del otro pedido del viaje: igual lo dice
        comAnular($this, $o[1])->assertOk()->assertJsonPath('message', 'Carrera anulada. La agencia ya la cobró: su fila quedó por revisar en el cierre de esa semana, y decides si se paga.');
        expect(CarrerasBase::casos($c))->toEqual([[2, 'amount', 5.0]])->and($c->fresh()->expected_total)->toBe(0.0);
        comAprobar($this, $c)->assertOk();

        expect(CarrerasBase::costos($o))->toBe([5.0, 0.0])->and(CarrerasBase::delivery())->toBe([5.0, 5.0]);
    });

    it('con «Otro monto…», la anulada no pesa, y si después volviera no suma de más', function () {
        $o = comDomicilio(3);
        $x = comDomicilio(5);
        $c = CarrerasBase::cierre([[$o, 4.0], [$x, 5.0]]);
        comAnular($this, $o)->assertOk();
        comAprobar($this, $c, 5)->assertOk();
        $this->artisan('cierres:otro-monto')->expectsOutputToContain('No hay ningún cierre con otro monto por corregir.')->assertSuccessful(); // una parte de $0 también está bien
        expect(ClosureShares::split(5.0, [1 => 0.0, 2 => 5.0]))->toBe([1 => 0.0, 2 => 5.0]);
        expect(comPartes($c))->toBe([0.0, 5.0])->and(CarrerasBase::costos([$o, $x]))->toBe([0.0, 5.0]);
        DB::table('agency_trips')->where('order_id', $o->id)->update(['voided_at' => null]);

        expect(CarrerasBase::costos([$o, $x]))->toBe([0.0, 5.0]);
    });

    it('la anulada que se paga no cuenta como despachada', function () {
        $o = comDomicilio(3);
        $c = CarrerasBase::cierre([[$o, 5.0]]);
        $salieron = function () use ($o) {
            CarrerasBase::costos([$o]);

            $cohorte = (new ReflectionMethod(FinancialCpa::class, 'cohort'))->invoke(app(FinancialCpa::class), Carbon::parse('2026-12-01'), Carbon::parse('2026-12-31'),
                ['cities' => [], 'all' => 0.0, 'trips_only' => ['cities' => [], 'all' => 0.0]], [], null, true);

            return array_sum(array_column($cohorte, 'dispatched'));
        };
        expect((int) $salieron())->toBe(1);
        comAnular($this, $o)->assertOk();
        comAprobar($this, $c)->assertOk();

        expect((int) $salieron())->toBe(0)->and((int) DB::table('order_financials')->value('delivery_trips'))->toBe(1);
    });

    it('el pedido salió dos veces y la agencia cobró una: al anular la primera, la fila pasa a la que sigue viva', function (string $como) {
        $o = comDomicilio(3);
        $ruta = DB::table('agency_trips')->where('order_id', $o->id)->value('delivery_route_id');
        CarrerasBase::pasar($o, 'Novedades');
        CarrerasBase::pasar($o, 'En ruta');
        [$uno, $dos] = AgencyTrip::where('order_id', $o->id)->orderBy('id')->get()->all();
        DB::table('agency_trips')->where('id', $dos->id)->update(['delivery_route_id' => $ruta]);
        $c = CarrerasBase::cierre($como === 'dos filas' ? [[$o, 3.0], [$o, 3.0], ['Otro', 1.0]] : [[$o, 3.0], ['Otro', 1.0]]);
        $fila = $c->rows()->orderBy('position')->first();
        expect((int) $fila->matched_trip_id)->toBe($uno->id);
        if ($como === 'a mano') {
            $fila->update(['match_status' => 'manually_matched']);
        }
        if ($como === 'cobrada en otro cierre') {
            $otro = AgencyWeeklyClosure::create(['agency_id' => 5, 'period_start' => '2026-12-28', 'period_end' => '2027-01-03', 'status' => 'pendiente_revision']);
            $f = DB::table('agency_closure_files')->insertGetId(['closure_id' => $otro->id, 'version' => 1, 'path' => 'y', 'original_name' => 'y.csv']);
            AgencyClosureRow::create(['closure_id' => $otro->id, 'file_id' => $f, 'position' => 2, 'raw_data' => [], 'reported_cost' => 3, 'match_status' => 'matched',
                'matched_trip_id' => $dos->id, 'matched_order_id' => $o->id, 'is_current' => true]);
        }
        $this->postJson("/api/agency-trips/{$uno->id}/void", ['reason' => 'No se hizo'])->assertOk()
            ->assertJsonPath('message', $como === 'una fila' ? 'Carrera anulada' : 'Carrera anulada. La agencia ya la cobró: su fila quedó por revisar en el cierre de esa semana, y decides si se paga.');

        $fila->refresh();
        expect((int) $fila->matched_trip_id)->toBe($como === 'una fila' ? $dos->id : $uno->id)->and($fila->expected_cost)->toBe($como === 'una fila' ? 3.0 : 0.0);
        if ($como === 'una fila') {
            expect(CarrerasBase::casos($c))->toEqual([[3, 'unmatched', null]])->and($c->fresh()->summary['trips_without_row'])->toBe(0);
            comAprobar($this, $c)->assertOk();
            expect(CarrerasBase::costos([$o]))->toBe([3.0]);
        }
    })->with(['una fila', 'dos filas', 'a mano', 'cobrada en otro cierre']);

    it('lo que se lee después: el Master sabe que decide el Admin, el historial no dice que no se paga, y el pedido muestra lo pagado', function () {
        $o = comDomicilio(3);
        $c = CarrerasBase::cierre([[$o, 3.0]]);
        $id = CarrerasBase::carrera($o)->id;
        Sanctum::actingAs(PedidosBase::rol('Master', 'Master', 9));
        $c->update(['status' => 'pendiente_revision']);
        comAnular($this, $o)->assertOk()->assertJsonPath('message', 'Carrera anulada. La agencia ya la cobró: su fila quedó por revisar en el cierre de esa semana, y el Admin decide si se paga.');
        expect(DB::table('order_activity_logs')->where('description', 'like', 'Carrera anulada%')->value('description'))
            ->toBe('Carrera anulada (No se hizo). La agencia ya la cobró: en el cierre de esa semana se decide si se paga.');
        Sanctum::actingAs(User::find(1));
        comAprobar($this, $c)->assertOk();
        $this->getJson("/api/orders/{$o->id}/trips")->assertJsonPath('data.trips.0.id', $id)->assertJsonPath('data.trips.0.paid_usd', 3)->assertJsonPath('data.count', 0);
        Sanctum::actingAs(User::find(9));
        expect($this->getJson("/api/orders/{$o->id}/trips")->json('data.trips.0'))->not->toHaveKey('paid_usd');
    });

    it('volver a procesar el archivo da el mismo caso', function () {
        $o = comDomicilio(3);
        $c = CarrerasBase::cierre([[$o, 5.0]]);
        comAnular($this, $o)->assertOk();
        DB::table('agency_closure_discrepancies')->update(['is_current' => false]);
        $rows = $c->rows()->get()->each(fn ($r) => $r->update(['match_status' => 'unmatched', 'matched_trip_id' => null, 'matched_order_id' => null, 'expected_cost' => null]));
        app(ClosureMatcher::class)->match($c->fresh(), $rows);
        app(ClosureReview::class)->evaluate($c->fresh());

        expect(CarrerasBase::casos($c))->toEqual([[2, 'amount', 5.0]]);
    });
});

describe('la venta no reportada que ya se cobró', function () {
    /** Lo que hace UnreportedSales al cobrar: apunta las carreras y las anula. */
    function comVenta(Order $o): DeliveryCheck
    {
        $c = DeliveryCheck::forceCreate(['order_id' => $o->id, 'agency_id' => 5, 'decision' => 'charge', 'decided_by' => 1, 'voided_trips' => [CarrerasBase::carrera($o)->id]]);
        app(AgencyTrips::class)->void(CarrerasBase::carrera($o), 1, "Venta no reportada de {$o->name}: el cliente dijo que se lo entregaron");

        return $c;
    }

    it('su fila nace decidida en $0, sin preguntar, y «Aprobar lo de la agencia» no la paga', function () {
        $o = comDomicilio(3);
        $x = comDomicilio(3);
        $c = CarrerasBase::cierre([[$o, 3.0], [$x, 4.0]]);
        comVenta($o);
        $d = $c->rows()->first()->discrepancy;
        expect([$d->status, $d->resolution, $d->approved_cost, $d->resolved_by])->toEqual(['resolved', 'system', 0.0, 1])
            ->and($d->reason)->toBe('La carrera se anuló porque ya le cobraste a la agencia esa venta no reportada.');
        $this->getJson("/api/delivery/closures/{$c->id}")->assertJsonPath('closure.approve_warnings.voided.count', 0);
        comAprobar($this, $c)->assertOk();

        expect($c->fresh()->final_approved_total)->toBe(4.0)->and(CarrerasBase::costos([$o, $x]))->toBe([0.0, 4.0]);
    });

    it('cobrada antes del archivo: el cierre espera tu botón, no se aprueba solo', function () {
        $o = comDomicilio(3);
        comVenta($o);
        $c = CarrerasBase::cierre([[$o, 3.0]]);

        expect($c->status)->toBe('pendiente_revision')->and($c->summary['open'])->toBe(0)->and($c->final_approved_total)->toBeNull();
        comAprobar($this, $c)->assertOk();
        expect($c->fresh()->final_approved_total)->toBe(0.0);
    });

    it('al deshacer, la carrera vuelve y su fila se compara con su precio, sin aprobar nada', function (bool $encomienda) {
        $o = $encomienda ? CarrerasBase::salen(1)[0] : comDomicilio(3);
        $c = CarrerasBase::cierre([[$o, 3.0], ['Otro', 1.0]]);
        $check = comVenta($o);
        app(UnreportedSales::class)->undo($check->id, 1);

        $c->refresh();
        expect(CarrerasBase::carrera($o)->voided_at)->toBeNull()->and(CarrerasBase::ganancias())->toBe([3.0])->and(CarrerasBase::casos($c))->toEqual([[3, 'unmatched', null]])
            ->and($c->expected_total)->toBe(3.0)->and($c->trips_count)->toBe(1)->and($c->status)->toBe('pendiente_revision');
    })->with(['domicilio' => false, 'encomienda' => true]);

    it('«Reabrir» en una pestaña vieja no borra lo aprobado', function () {
        $o = comDomicilio(3);
        $c = CarrerasBase::cierre([[$o, 3.0], ['Otro', 1.0]]);
        $check = comVenta($o);
        $viejo = $c->rows()->orderBy('position')->first()->discrepancy;
        app(UnreportedSales::class)->undo($check->id, 1);
        $this->postJson("/api/delivery/closure-discrepancies/{$viejo->id}/reopen")->assertStatus(422)->assertJsonPath('message', 'Ese caso cambió: recarga la página.');
        comAprobar($this, $c)->assertOk();

        expect($c->fresh()->final_approved_total)->toBe(4.0);
    });

    it('al deshacer con el cierre ya aprobado: vuelve al pedido, ese cierre no la paga y el historial lo dice', function () {
        $o = comDomicilio(3);
        $c = CarrerasBase::cierre([[$o, 3.0], ['Otro', 1.0]]);
        $check = comVenta($o);
        comAprobar($this, $c)->assertOk();
        app(UnreportedSales::class)->undo($check->id, 1);

        expect(AgencyTrip::where('order_id', $o->id)->value('voided_at'))->toBeNull()->and($c->fresh()->final_approved_total)->toBe(1.0)->and(CarrerasBase::costos([$o]))->toBe([0.0])
            ->and(DB::table('order_activity_logs')->where('action', 'unreported_sale')->value('description'))->toContain('ahí esa carrera no se le paga a la agencia');
    });
});
