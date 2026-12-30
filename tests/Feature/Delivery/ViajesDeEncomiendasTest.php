<?php

use App\Models\Order;
use App\Models\User;
use App\Services\Agencies\CourierCalendar;
use App\Services\Agencies\CourierRuns;
use App\Services\Agencies\CourierTrips;
use App\Services\Announcements\Announcements;
use App\Services\Business\Holidays;
use App\Services\Storefront\StorefrontCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\CarrerasBase;
use Tests\Support\CostosBase;
use Tests\Support\PedidosBase;

// Dueño, 30/12/2026 (FICHA-ENCOMIENDAS-DOS-VIAJES, paso 1): «necesito que todas las encomiendas se hagan en un único viaje… serían dos
// motorizados: uno que va a MRW y uno que va a Zoom», a las 11 de la mañana. La lista se cierra a las 10. La agencia (5) cobra $3.

beforeEach(function () {
    Carbon::setTestNow('2026-12-29 11:00:00'); // martes
    CarrerasBase::esquema();
    CarrerasBase::viajes();
    PedidosBase::stock(5, 50, 100);
    $this->agencia = User::find(5);
    Sanctum::actingAs($this->agencia);
});

afterEach(fn () => Carbon::setTestNow());

/** Una encomienda pagada y con sus datos que le llegó a la agencia en ese momento. */
function paquete(string $company = 'MRW', string $llego = '2026-12-29 09:00:00', array $extra = [], string $estado = 'Asignar a agencia'): Order
{
    $o = PedidosBase::pedidoEn($estado, $extra + ['courier_shipment' => true, 'courier_company' => $company, 'agency_id' => 5, 'city_id' => 103,
        'prepaid_at' => '2026-12-28 15:00:00', 'location' => 'https://maps.app.goo.gl/oficina', 'courier_recipient_name' => 'María Prueba',
        'courier_recipient_id_number' => 'V-12345678', 'courier_recipient_phone' => '+584120000000', 'received_at' => $llego]);
    PedidosBase::linea($o, 50);
    DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $o->id, 'from_status_id' => PedidosBase::estado('Llamado 1'), 'to_status_id' => $o->status_id, 'created_at' => $llego]);

    return $o;
}

/** @return Order[] */
function paquetes(int $n, string $company = 'MRW'): array
{
    return array_map(fn () => paquete($company), range(1, $n));
}

function sale($test, string $company = 'MRW', array $extra = [])
{
    return $test->postJson('/api/courier-trips/leave', $extra + ['company' => $company, 'rider_name' => 'Pedro Pérez']);
}

function estados(array $orders): array
{
    return array_map(fn (Order $o) => PedidosBase::ESTADOS[(int) $o->fresh()->status_id], $orders);
}

function tarjeta($test, string $company = 'MRW', int $extra = 0): ?array
{
    return collect($test->getJson('/api/courier-trips')->assertOk()->json('agencies.0.trips'))->first(fn ($t) => $t['company'] === $company && $t['extra'] === $extra);
}

/** @return list<string> */
function nombres(array $orders): array
{
    return array_map(fn (Order $o) => $o->number_label, $orders);
}

describe('el día en que sale', function () {
    it('10:00 cierra la lista: a las 9:59 y a las 10:00 sale hoy; a las 10:01, el próximo día de trabajo', function (string $listo, string $sale) {
        DB::table('settings')->updateOrInsert(['key' => Holidays::SETTING], ['value' => json_encode(['2026-12-31', '2027-01-01'])]);
        Holidays::forget();
        expect(CourierCalendar::fromSettings()->dayFor(Carbon::parse($listo))->toDateString())->toBe($sale);
    })->with([
        ['2026-12-29 09:59:00', '2026-12-29'], ['2026-12-29 10:00:00', '2026-12-29'], ['2026-12-29 10:01:00', '2026-12-30'],
        ['2026-12-30 16:00:00', '2027-01-04'], // miércoles en la tarde: el jueves y el viernes son feriados
        ['2026-12-25 10:30:00', '2026-12-28'], // viernes en la tarde
        ['2026-12-26 08:00:00', '2026-12-28'], ['2026-12-27 23:59:00', '2026-12-28'], ['2026-12-28 00:10:00', '2026-12-28'], // sábado, domingo y lunes temprano
    ]);

    it('es la hora de Venezuela, también con la computadora en otra zona', function () {
        // 14:30 en Lisboa = 10:30 en Caracas: ya cerró
        expect(CourierCalendar::fromSettings()->dayFor(Carbon::parse('2026-12-29 14:30:00', 'Europe/Lisbon'))->toDateString())->toBe('2026-12-30')
            ->and(CourierCalendar::fromSettings()->dayFor(Carbon::parse('2026-12-29 13:30:00', 'Europe/Lisbon'))->toDateString())->toBe('2026-12-29');
    });

    it('los días se dicen en palabras', function () {
        expect(CourierCalendar::label(Carbon::parse('2026-12-29 11:00')))->toBe('hoy')->and(CourierCalendar::label(Carbon::parse('2026-12-30')))->toBe('mañana')
            ->and(CourierCalendar::label(Carbon::parse('2027-01-04')))->toBe('el lunes 04/01')->and(CourierCalendar::clock('11:00'))->toBe('11:00 AM')->and(CourierCalendar::clock('13:30'))->toBe('1:30 PM');
    });
});

describe('«Sale el viaje»', function () {
    it('pasan todas juntas a «En ruta» con un motorizado, y cada empresa por su lado', function (int $n) {
        $mrw = paquetes($n);
        $zoom = paquetes(2, 'Zoom');

        expect(tarjeta($this)['state'])->toBe('open')->and(tarjeta($this)['packages'])->toHaveCount($n);
        sale($this)->assertOk()->assertJson(['status' => true, 'stayed' => []])->assertJsonCount($n, 'left')
            ->assertJsonPath('message', 'Salió el viaje a MRW con ' . ($n === 1 ? '1 encomienda' : "{$n} encomiendas") . '. Las lleva Pedro Pérez.');

        expect(array_unique(estados($mrw)))->toBe(['En ruta'])->and(array_unique(estados($zoom)))->toBe(['Asignar a agencia'])
            ->and(Order::whereIn('id', array_column($mrw, 'id'))->pluck('rider_name')->unique()->all())->toBe(['Pedro Pérez'])
            ->and(DB::table('agency_trips')->whereNull('voided_at')->sum('price_usd'))->toEqual(3)
            ->and(DB::table('courier_trips')->count())->toBe(1);
        $card = tarjeta($this);
        expect($card['state'])->toBe('left')->and($card['left']['at'])->toBe('11:00 AM')->and($card['left']['rider'])->toBe('Pedro Pérez')
            ->and(array_column($card['left']['orders'], 'name'))->toBe(nombres($mrw))->and($card['packages'])->toBe([]);
    })->with([1, 5, 11]);

    it('la lista del viaje no depende del dinero: con la agencia en $0 o su carrera anulada, sigue completa', function () {
        DB::table('users')->where('id', 5)->update(['delivery_cost' => 0]);
        $o = paquetes(3);
        sale($this)->assertOk();
        DB::table('agency_trips')->where('order_id', $o[0]->id)->update(['voided_at' => now()]);
        expect(array_column(tarjeta($this)['left']['orders'], 'name'))->toBe(nombres($o))->and(tarjeta($this)['left']['orders'][0])
            ->toBe(['id' => $o[0]->id, 'name' => $o[0]->number_label, 'guide' => false, 'status' => 'En ruta']);
    });

    it('$3 entre 5 a MRW y $3 entre 4 a Zoom: dos carreras, no una ni nueve', function () {
        paquetes(5);
        paquetes(4, 'Zoom');
        sale($this)->assertOk();
        sale($this, 'Zoom', ['rider_name' => 'Luis'])->assertOk();

        expect(CarrerasBase::partes())->toBe([0.6, 0.6, 0.6, 0.6, 0.6, 0.75, 0.75, 0.75, 0.75])->and(CarrerasBase::ganancias())->toBe(CarrerasBase::partes())
            ->and(DB::table('agency_trips')->orderBy('id')->pluck('courier_run')->unique()->values()->all())->toEqual([1, 2])
            ->and(CourierRuns::countTrips(\App\Models\AgencyTrip::all()))->toBe(2)
            ->and(DB::table('order_activity_logs')->where('action', 'agency_trip')->where('description', 'like', 'Va en el viaje a Zoom de PYP de hoy: $3,00 en total%')->count())->toBe(4);
    });

    it('antes de que cierre la lista no sale; sin ninguna lista, tampoco', function () {
        $o = paquetes(2);
        Carbon::setTestNow('2026-12-29 09:30:00');
        expect(tarjeta($this)['state'])->toBe('building');
        sale($this)->assertStatus(422)->assertJson(['message' => 'La lista se cierra a las 10:00 AM: desde esa hora puede salir el viaje.']);
        sale($this, 'Zoom')->assertStatus(422)->assertJson(['message' => 'No hay ninguna encomienda de Zoom lista para salir ahora.']);
        expect(estados($o))->toBe(['Asignar a agencia', 'Asignar a agencia'])->and(tarjeta($this, 'Zoom'))->toBeNull();
        Carbon::setTestNow('2026-12-29 10:00:00');
        sale($this)->assertOk()->assertJsonCount(2, 'left');
    });

    it('la que llegó o se pagó después de las 10 sale mañana; la de ayer que no salió va en el de hoy', function () {
        $ayer = paquete('MRW', '2026-12-28 09:00:00');
        $tarde = paquete('MRW', '2026-12-29 10:01:00');
        $pagoTarde = paquete('MRW', '2026-12-29 08:00:00', ['prepaid_at' => '2026-12-29 10:30:00']);

        $card = tarjeta($this);
        expect(array_column($card['packages'], 'name'))->toBe(nombres([$ayer]))->and(array_column($card['later'], 'name'))->toBe(nombres([$tarde, $pagoTarde]))
            ->and(array_unique(array_column($card['later'], 'day')))->toBe(['mañana']);
        sale($this)->assertOk()->assertJsonCount(1, 'left');
        expect(estados([$ayer, $tarde, $pagoTarde]))->toBe(['En ruta', 'Asignar a agencia', 'Asignar a agencia']);
        // al día siguiente, las que esperaban
        Carbon::setTestNow('2026-12-30 11:00:00');
        sale($this)->assertOk()->assertJsonCount(2, 'left');
        expect(CarrerasBase::partes())->toBe([3.0, 1.5, 1.5]);
    });

    it('sin motorizado no sale ninguna, y lo pide como siempre', function () {
        $o = paquetes(2);
        sale($this, 'MRW', ['rider_name' => ''])->assertStatus(422)->assertJson(['rider_name_required' => true]);
        expect(array_unique(estados($o)))->toBe(['Asignar a agencia'])->and(DB::table('courier_trips')->count())->toBe(0)->and(DB::table('agency_trips')->count())->toBe(0);
    });

    it('una sin stock se queda y dice por qué; las demás salen. Media hora después todavía se suma, con el mismo motorizado', function () {
        [$a, $b] = paquetes(2);
        $sin = paquete();
        DB::table('order_products')->where('order_id', $sin->id)->update(['product_id' => 77]);

        sale($this)->assertOk()->assertJsonCount(2, 'left')->assertJsonPath('stayed.0.name', $sin->number_label)
            ->assertJsonPath('stayed.0.why', 'No hay suficiente stock en el almacén para procesar esta orden.');
        expect(estados([$a, $b, $sin]))->toBe(['En ruta', 'En ruta', 'Asignar a agencia'])->and(CarrerasBase::partes())->toBe([1.5, 1.5]);

        PedidosBase::stock(5, 77, 5);
        Carbon::setTestNow('2026-12-29 11:20:00');
        expect(tarjeta($this)['left']['joins'])->toBeTrue();
        sale($this, 'MRW', ['rider_name' => 'Otro'])->assertOk()->assertJsonCount(1, 'left');
        expect($sin->fresh()->rider_name)->toBe('Pedro Pérez')->and(CarrerasBase::partes())->toBe([1.0, 1.0, 1.0]);
    });

    it('pasada la media hora ya no: queda para el próximo', function () {
        paquete();
        $sin = paquete();
        DB::table('order_products')->where('order_id', $sin->id)->update(['product_id' => 77]);
        sale($this)->assertOk();
        PedidosBase::stock(5, 77, 5);
        Carbon::setTestNow('2026-12-29 11:31:00');
        expect(tarjeta($this)['later'][0])->toMatchArray(['name' => $sin->number_label, 'day' => 'mañana']);
        sale($this)->assertStatus(422)->assertJson(['message' => 'El viaje a MRW de hoy ya salió. Lo que falta sale en el próximo.']);
    });

    it('tocarlo dos veces no saca otra carrera, y dos a la vez esperan', function () {
        paquetes(3);
        sale($this)->assertOk();
        sale($this)->assertStatus(422);
        expect(DB::table('agency_trips')->count())->toBe(3)->and(CarrerasBase::partes())->toBe([1.0, 1.0, 1.0]);
    });

    it('la que vuelve de «Novedades» por la oficina cerrada sale otra vez en el viaje', function () {
        $o = paquete('Zoom', '2026-12-29 09:30:00', ['novedad_type' => 'Cliente no atendio'], 'Novedad Solucionada');
        $vieja = paquete('Zoom', '2026-11-01 09:30:00', ['prepaid_at' => '2026-10-31 15:00:00'], 'Novedad Solucionada'); // olvidada hace casi dos meses
        $pagadaAyer = paquete('Zoom', '2026-11-01 09:30:00', [], 'Novedad Solucionada');
        sale($this, 'Zoom')->assertOk()->assertExactJsonStructure(['status', 'left', 'stayed', 'message', 'agencies'])->assertJsonPath('left', nombres([$o, $pagadaAyer]));
        expect(estados([$o, $vieja, $pagadaAyer]))->toBe(['En ruta', 'Novedad Solucionada', 'En ruta']);
    });
});

describe('la pieza que salió y no se ha confirmado', function () {
    it('esa se queda con su pregunta y las demás salen; con la respuesta, sale con el mismo motorizado', function (string $answer) {
        \App\Models\Setting::set(\App\Services\Inventory\CustodyCases::SETTING_SWITCH, '2026-12-27 08:00:00');
        Carbon::setTestNow('2026-12-28 11:00:00');
        $vuelta = paquete('MRW', '2026-12-28 09:00:00', ['prepaid_at' => '2026-12-27 10:00:00']);
        sale($this)->assertOk();
        Carbon::setTestNow('2026-12-28 12:00:00');
        $this->putJson("/api/orders/{$vuelta->id}/status", ['status' => 'Novedades', 'novedad_type' => 'No atendió', 'novedad_description' => 'La oficina está cerrada'])->assertOk();
        $vuelta->refresh()->update(['status_id' => PedidosBase::estado('Novedad Solucionada')]);
        Carbon::setTestNow('2026-12-29 11:00:00');
        $otra = paquete();

        $r = sale($this)->assertOk()->assertJsonPath('left', nombres([$otra]))->assertJsonPath('stayed.0.id', $vuelta->id);
        expect($r->json('stayed.0.hold.message'))->toBe("Antes de salir: ¿está aquí la Producto 50 del {$vuelta->number_label}?")->and($r->json('stayed.0.hold.pieces'))->toHaveCount(1);

        sale($this, 'MRW', ['answers' => [$vuelta->id => 'quizás']])->assertStatus(422);
        sale($this, 'MRW', ['answers' => [$vuelta->id => $answer]])->assertOk()->assertJsonPath('left', nombres([$vuelta]))->assertJsonPath('stayed', []);
        expect(estados([$vuelta, $otra]))->toBe(['En ruta', 'En ruta'])->and(CarrerasBase::partes())->toBe([3.0, 1.5, 1.5]);
    })->with(['here', 'not_back']);
});

describe('lo que falta', function () {
    it('sin empresa, sin pago o sin cédula no sale, y dice qué falta', function () {
        $sinEmpresa = paquete('MRW', '2026-12-29 09:00:00', ['courier_company' => null]);
        $sinPago = paquete('MRW', '2026-12-29 09:00:00', ['prepaid_at' => null]);
        $sinCedula = paquete('Zoom', '2026-12-29 09:00:00', ['courier_recipient_id_number' => null]);
        $buena = paquete();
        $cambio = paquete('MRW', '2026-12-29 09:00:00', ['prepaid_at' => null, 'is_exchange' => true]); // un cambio no se cobra

        $data = $this->getJson('/api/courier-trips')->assertOk()->json('agencies.0');
        expect(array_column($data['held'], 'why', 'name'))->toBe([$sinEmpresa->number_label => 'falta elegir si va por MRW o por Zoom.',
            $sinPago->number_label => 'falta el pago completo con su comprobante.', $sinCedula->number_label => 'faltan los datos de la encomienda: nombre, cédula y teléfono de quien la recibe.'])
            ->and($data['trips'])->toHaveCount(1);
        sale($this)->assertOk()->assertJson(['left' => nombres([$buena, $cambio])]);
    });

    it('con el comprobante sin aprobar se queda; al aprobarlo entra sola en el viaje', function () {
        config(['services.openai.key' => 'de-prueba']);
        \App\Models\Setting::set(\App\Services\Payments\ReceiptMode::SETTING, 'enforce');
        $dudosa = paquete();
        $check = \Tests\Support\ComprobantesBase::revision($dudosa, 'fail', [\Tests\Support\ComprobantesBase::aviso('amount', 'El comprobante no cuadra con el pago.', 'fail')]);
        $buena = paquete();
        \Tests\Support\ComprobantesBase::revision($buena, 'ok');

        expect($this->getJson('/api/courier-trips')->json('agencies.0.held'))->toBe([['id' => $dudosa->id, 'name' => $dudosa->number_label, 'why' => 'falta que se apruebe el comprobante de su pago.']]);
        sale($this)->assertOk()->assertJsonPath('left', nombres([$buena]));
        $check->forceFill(['reviewed_by' => 1, 'reviewed_at' => now()])->save();
        sale($this)->assertOk()->assertJsonPath('left', nombres([$dudosa]));
    });

    it('el pedido no promete una hora que ya pasó: dice que se atrasó, o que el viaje salió sin él', function () {
        $sinStock = paquete();
        DB::table('order_products')->where('order_id', $sinStock->id)->update(['product_id' => 51]); // de este no hay
        $otro = paquete();
        Carbon::setTestNow('2026-12-29 11:40:00');
        $texto = fn (Order $o) => app(CourierTrips::class)->forOrder($o->fresh())['text'];
        expect($texto($otro))->toBe('Sale hoy, en el viaje a MRW. Era a las 11:00 AM y todavía no ha salido.');
        expect(sale($this)->assertOk()->json('stayed'))->toHaveCount(1)
            ->and($texto($sinStock))->toBe('El viaje a MRW salió a las 11:40 AM sin esta encomienda. Si no la suman, sale mañana.');
        Carbon::setTestNow('2026-12-29 12:15:00');
        expect($texto($sinStock))->toBe('Sale mañana a las 11:00 AM, en el viaje a MRW.');
    });

    it('la vendedora ve cuándo sale su encomienda', function () {
        $vendedora = PedidosBase::rol('Vendedor', 'Ana', 20);
        $hoy = paquete('MRW', '2026-12-29 09:00:00', ['agent_id' => 20]);
        $manana = paquete('Zoom', '2026-12-29 12:00:00', ['agent_id' => 20]);
        $falta = paquete('Zoom', '2026-12-29 09:00:00', ['agent_id' => 20, 'prepaid_at' => null]);
        $texto = fn (Order $o) => app(CourierTrips::class)->forOrder($o->fresh());

        expect($texto($hoy))->toBe(['ok' => true, 'text' => 'Sale hoy a las 11:00 AM, en el viaje a MRW.'])
            ->and($texto($manana))->toBe(['ok' => true, 'text' => 'Sale mañana a las 11:00 AM, en el viaje a Zoom.'])
            ->and($texto($falta))->toBe(['ok' => false, 'text' => 'Todavía no sale: falta el pago completo con su comprobante.']);
        sale($this)->assertOk();
        expect($texto($hoy))->toBeNull();
    });
});

describe('sueltas no, salvo el viaje extra', function () {
    it('la agencia no saca una sola; el Admin sí, y un domicilio sale como siempre', function () {
        $o = paquete();
        foreach (['Asignado a repartidor', 'En ruta'] as $estado) {
            $this->putJson("/api/orders/{$o->id}/status", ['status' => $estado, 'rider_name' => 'Pedro'])->assertStatus(422)->assertJson(['courier_trip' => true]);
        }
        $menu = array_column($this->getJson("/api/orders/{$o->id}/available-statuses")->assertOk()->json('statuses'), 'description');
        expect($menu)->not->toContain('Asignado a repartidor')->toContain('Novedades');

        $casa = PedidosBase::pedidoEn('Asignar a agencia', ['agency_id' => 5]);
        PedidosBase::linea($casa, 50);
        $this->putJson("/api/orders/{$casa->id}/status", ['status' => 'Asignado a repartidor', 'rider_name' => 'Pedro'])->assertOk();

        Sanctum::actingAs(User::find(1));
        $this->putJson("/api/orders/{$o->id}/status", ['status' => 'En ruta'])->assertOk();
        expect(DB::table('agency_trips')->where('order_id', $o->id)->value('courier_company'))->toBe('MRW');
    });

    it('el viaje extra lo permite solo el Admin: sale lo que esperaba a mañana y es otra carrera', function () {
        paquetes(3);
        sale($this)->assertOk();
        $tarde = [paquete('MRW', '2026-12-29 10:30:00'), paquete('MRW', '2026-12-29 10:45:00')];
        Carbon::setTestNow('2026-12-29 14:00:00');
        $this->postJson('/api/courier-trips/extra', ['agency_id' => 5, 'company' => 'MRW'])->assertForbidden();
        sale($this, 'MRW', ['extra' => true])->assertStatus(422);

        Sanctum::actingAs(User::find(1));
        expect(tarjeta($this)['can_allow'])->toBeTrue();
        $this->postJson('/api/courier-trips/extra', ['agency_id' => 5, 'company' => 'MRW'])->assertOk();
        $this->postJson('/api/courier-trips/extra', ['agency_id' => 5, 'company' => 'MRW'])->assertOk(); // otra vez: el mismo
        $this->postJson('/api/courier-trips/extra', ['agency_id' => 5, 'company' => 'Zoom'])->assertStatus(422)->assertJson(['message' => 'No hay ninguna encomienda de Zoom esperando.']);
        expect(DB::table('courier_trips')->where('extra', 1)->count())->toBe(1);

        Sanctum::actingAs($this->agencia);
        expect(tarjeta($this)['later'])->toBe([]) // ya no dice que salen otro día
            ->and(tarjeta($this, 'MRW', 1)['state'])->toBe('open')->and(app(CourierTrips::class)->forOrder($tarde[0]->fresh())['text'])->toBe('Sale hoy, en el viaje extra a MRW.');
        sale($this, 'MRW', ['extra' => true, 'rider_name' => 'Luis'])->assertOk()->assertJson(['left' => nombres($tarde)]);
        expect(CarrerasBase::partes())->toBe([1.0, 1.0, 1.0, 1.5, 1.5])->and(tarjeta($this, 'MRW', 1)['left']['rider'])->toBe('Luis')
            ->and(array_column(tarjeta($this, 'MRW', 1)['left']['orders'], 'name'))->toBe(nombres($tarde))->and(CourierRuns::$extra)->toBe(0);
    });

    it('no hay viaje extra si el del día todavía no ha salido; un sábado sí se puede', function () {
        paquetes(2);
        Sanctum::actingAs(User::find(1));
        $this->postJson('/api/courier-trips/extra', ['agency_id' => 5, 'company' => 'MRW'])->assertStatus(422);
        Carbon::setTestNow('2027-01-02 09:00:00'); // sábado
        $this->postJson('/api/courier-trips/extra', ['agency_id' => 5, 'company' => 'MRW'])->assertOk();
        Sanctum::actingAs($this->agencia);
        sale($this)->assertStatus(422);
        sale($this, 'MRW', ['extra' => true])->assertOk()->assertJsonCount(2, 'left');
    });
});

describe('la foto de la guía', function () {
    it('con el pago en orden pasa sola a «Entregado», la suba quien la suba', function (string $rol) {
        $o = paquete('MRW', '2026-12-29 09:00:00', ['payment_receipt' => 'pago.jpg', 'agent_id' => 20]);
        PedidosBase::rol('Vendedor', 'Ana', 20);
        sale($this)->assertOk();
        Sanctum::actingAs(User::find($rol === 'Agencia' ? 5 : 20));

        CostosBase::subir($this, $o)->assertOk()->assertJson(['delivered' => true, 'message' => 'Foto de la guía guardada. El pedido pasó a «Entregado».', 'order' => ['status' => ['description' => 'Entregado']]]);
        expect(estados([$o]))->toBe(['Entregado'])->and(DB::table('agency_trips')->value('result'))->toBe('entregado');
    })->with(['Agencia', 'Vendedor']);

    it('con el pago dudoso guarda la foto, no pasa y dice qué falta', function () {
        $o = paquete();
        sale($this)->assertOk();
        CostosBase::subir($this, $o)->assertOk()->assertJson(['delivered' => false,
            'message' => 'Foto de la guía guardada. Todavía no pasa a «Entregado»: No se puede marcar como entregado sin un comprobante de pago']);
        expect(estados([$o]))->toBe(['En ruta'])->and($o->fresh()->courier_guide_photo)->not->toBeNull();
    });

    it('si el viaje no salió, no lo entrega', function () {
        $o = paquete('MRW', '2026-12-29 09:00:00', ['payment_receipt' => 'pago.jpg']);
        CostosBase::subir($this, $o)->assertOk()->assertJson(['delivered' => false]);
        expect(estados([$o]))->toBe(['Asignar a agencia']);
    });
});

describe('el dinero', function () {
    it('«Salió en otro viaje» sigue igual, y la próxima de esa empresa va en el viaje de su empresa', function () {
        [$a, $b] = paquetes(2);
        $z = paquete('Zoom');
        sale($this)->assertOk();
        sale($this, 'Zoom')->assertOk();
        Sanctum::actingAs(User::find(1));
        // el de Zoom se fue con el de MRW: una sola carrera
        $this->postJson('/api/agency-trips/' . CarrerasBase::carrera($z)->id . '/courier-run', ['run' => 1])->assertOk();
        expect(CarrerasBase::partes())->toBe([1.0, 1.0, 1.0]);
        $this->getJson("/api/orders/{$z->id}/trips")->assertJsonPath('data.trips.0.courier_run.company', 'MRW');
        // otra de Zoom hoy (la saca el Admin): su propio viaje
        CarrerasBase::pasar(paquete('Zoom'), 'En ruta');
        expect(CarrerasBase::partes())->toBe([1.0, 1.0, 1.0, 3.0]);
    });

    it('el cierre: una fila por viaje y una por paquete; uno aprobado no se mueve', function () {
        Carbon::setTestNow('2026-12-22 11:00:00'); // martes
        $m = array_map(fn () => paquete('MRW', '2026-12-22 09:00:00'), range(1, 5));
        $z = array_map(fn () => paquete('Zoom', '2026-12-22 09:00:00'), range(1, 4));
        DB::table('orders')->update(['prepaid_at' => '2026-12-21 10:00:00']);
        sale($this)->assertOk();
        sale($this, 'Zoom')->assertOk();
        $c = CarrerasBase::cierre([[$m[0], 3.0], ...array_map(fn ($o) => [$o, 0.75], $z)]);
        expect(CarrerasBase::casos($c))->toBe([]);

        $antes = CarrerasBase::partes();
        $c->update(['status' => 'aprobado_para_pago', 'approved_at' => now()]);
        DB::table('agency_weekly_closures')->where('id', $c->id)->update(['status' => \App\Models\AgencyWeeklyClosure::READY]);
        CarrerasBase::pasar(paquete('MRW', '2026-12-22 09:00:00'), 'En ruta');
        expect(array_slice(CarrerasBase::partes(), 0, 9))->toBe($antes)->and(DB::table('agency_trips')->latest('id')->value('courier_run'))->toBeNull();
    });

    it('dos viajes que nacieron con el mismo número se separan solos', function () {
        paquetes(2);
        paquetes(2, 'Zoom');
        sale($this)->assertOk();
        sale($this, 'Zoom')->assertOk();
        DB::table('agency_trips')->update(['courier_run' => 1]);
        app(CourierRuns::class)->sync(5, '2026-12-29');
        expect(CarrerasBase::partes())->toBe([1.5, 1.5, 1.5, 1.5])->and(DB::table('agency_trips')->distinct()->count('courier_run'))->toBe(2);
    });

    it('lo que salió hoy antes de publicar sigue en su carrera de siempre', function () {
        StorefrontCatalog::saveSettings(['courier_trips_on' => false]);
        CarrerasBase::salen(2);
        CarrerasBase::salen(2, ['courier_company' => 'Zoom']);
        expect(CarrerasBase::partes())->toBe([0.75, 0.75, 0.75, 0.75]);
        StorefrontCatalog::saveSettings(['courier_trips_on' => true]);
        paquetes(3);
        sale($this)->assertOk();
        expect(CarrerasBase::partes())->toBe([0.75, 0.75, 0.75, 0.75, 1.0, 1.0, 1.0]);
    });
});

describe('quién y cuándo', function () {
    it('la agencia ve solo los suyos, sin precios; Admin, Gerente y Master, todos; la vendedora no', function () {
        paquete();
        paquete('MRW', '2026-12-29 09:00:00', ['agency_id' => 6]);
        $r = $this->getJson('/api/courier-trips')->assertOk()->assertJsonCount(1, 'agencies');
        expect($r->getContent())->not->toContain('usd')->not->toContain('price')->not->toContain('María');
        foreach (['Admin', 'Gerente', 'Master'] as $rol) {
            Sanctum::actingAs(PedidosBase::rol($rol));
            $this->getJson('/api/courier-trips')->assertOk()->assertJsonCount(2, 'agencies');
            sale($this)->assertForbidden();
        }
        foreach (['Vendedor', 'Repartidor', 'Operador logístico'] as $rol) {
            Sanctum::actingAs(PedidosBase::rol($rol));
            $this->getJson('/api/courier-trips')->assertForbidden();
        }
    });

    it('apagado, todo sigue como antes', function () {
        StorefrontCatalog::saveSettings(['courier_trips_on' => false]);
        $o = paquete('MRW', '2026-12-29 09:00:00', ['payment_receipt' => 'pago.jpg']);
        $this->getJson('/api/courier-trips')->assertOk()->assertJson(['on' => false, 'agencies' => []]);
        $this->putJson("/api/orders/{$o->id}/status", ['status' => 'Asignado a repartidor', 'rider_name' => 'Pedro'])->assertOk();
        $this->putJson("/api/orders/{$o->id}/status", ['status' => 'En ruta', 'rider_name' => 'Pedro'])->assertOk();
        CostosBase::subir($this, $o)->assertOk()->assertJson(['message' => 'Foto de la guía guardada.', 'delivered' => null]);
        expect(estados([$o]))->toBe(['En ruta'])->and(DB::table('agency_trips')->value('courier_company'))->toBeNull();
    });

    it('el aviso de «retrasada» no sale por una encomienda que espera su viaje', function () {
        $espera = paquete('MRW', '2026-12-29 08:00:00');
        $casa = PedidosBase::pedidoEn('Asignar a agencia', ['agency_id' => 5, 'received_at' => '2026-12-29 08:00:00']);
        $this->artisan('orders:check-delayed');
        expect($espera->fresh()->delayed_notification_sent_at)->toBeNull()->and($casa->fresh()->delayed_notification_sent_at)->not->toBeNull();
        sale($this)->assertOk();
        $this->artisan('orders:check-delayed');
        expect($espera->fresh()->delayed_notification_sent_at)->toBeNull();
        Carbon::setTestNow('2026-12-29 12:00:00');
        $this->artisan('orders:check-delayed');
        expect($espera->fresh()->delayed_notification_sent_at)->not->toBeNull();
    });
});

describe('el aviso a la agencia', function () {
    beforeEach(fn () => (require database_path('migrations/2026_12_15_061928_create_announcement_reads_table.php'))->up());

    $avisos = fn ($test) => $test->getJson('/api/announcements/pending')->assertOk()->json('data');

    it('le sale de último a la que lleva encomiendas, una sola vez', function () use ($avisos) {
        paquete();
        $claves = $avisos($this);
        expect(end($claves))->toBe(Announcements::TRIPS);
        $this->postJson('/api/announcements/' . Announcements::TRIPS . '/read')->assertOk();
        expect($avisos($this))->not->toContain(Announcements::TRIPS);
        expect(Announcements::receipts([$this->agencia->load('role')])[5])->toMatchArray(['key' => Announcements::TRIPS, 'read_at_text' => '29/12 11:00']);
    });

    it('no le sale a la que no lleva, a la que dejó de llevar, con los viajes apagados ni a otro rol', function () use ($avisos) {
        expect($avisos($this))->not->toContain(Announcements::TRIPS);
        $o = paquete();
        DB::table('orders')->where('id', $o->id)->update(['created_at' => '2026-10-01 09:00:00']);
        expect($avisos($this))->not->toContain(Announcements::TRIPS);
        DB::table('orders')->where('id', $o->id)->update(['created_at' => now(), 'courier_shipment' => false]);
        expect($avisos($this))->not->toContain(Announcements::TRIPS);
        DB::table('orders')->where('id', $o->id)->update(['courier_shipment' => true]);
        expect($avisos($this))->toContain(Announcements::TRIPS);
        StorefrontCatalog::saveSettings(['courier_trips_on' => false]);
        expect($avisos($this))->not->toContain(Announcements::TRIPS);
    });

    it('la guía de los viajes es solo de la agencia, y cada parada se marca una vez', function () {
        expect($this->getJson('/api/announcements/guides')->assertOk()->json('data'))->toBe(['guia-viajes-tarjeta', 'guia-viajes-sale', 'guia-viajes-guias']);
        $this->postJson('/api/announcements/guia-viajes-sale/read')->assertOk();
        expect($this->getJson('/api/announcements/guides')->json('data'))->toBe(['guia-viajes-tarjeta', 'guia-viajes-guias']);
    });

    it('dice las horas y los días que puso el dueño', function (array $dias, string $texto) {
        expect((new CourierCalendar('09:30', '12:00', $dias))->daysLabel())->toBe($texto);
        expect($this->getJson('/api/courier-trips')->json('schedule'))->toBe(['time' => '11:00 AM', 'cutoff' => '10:00 AM', 'days' => 'de lunes a viernes']);
    })->with([[[1, 2, 3, 4, 5], 'de lunes a viernes'], [[1, 3, 5], 'los lunes, miércoles y viernes'], [[6], 'los sábados'], [[6, 7], 'los sábados y domingos'], [[2, 4], 'los martes y jueves']]);
});
