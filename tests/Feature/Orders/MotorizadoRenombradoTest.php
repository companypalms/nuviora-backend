<?php

use App\Events\OrderUpdated;
use App\Models\AgencyRider;
use App\Models\AgencyRiderEvent;
use App\Models\CustodyCase;
use App\Models\Order;
use App\Models\Setting;
use App\Services\Agencies\AgencyRiderList;
use App\Services\Agencies\RiderBrakes;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\OrderStock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// Arreglo de la .232 (.237; motorizado sin teléfono, decisión del dueño del 15/12/2026). La revisión en el navegador encontró que si
// la agencia corrige «Pedro» a «Pedro G.» y DESPUÉS agrega un «Pedro» nuevo (otra persona), la misma pieza (#P222-60) quedaba
// cargada a los dos: en «Mis motorizados», en el cuadro de despacho y en la pantalla del dueño (los dos «Se frenaría»), porque
// el freno reconocía al motorizado por su nombre y por sus nombres de antes. Desde que el freno empezara, pararía a un
// inocente. Ahora cada pieza tiene UN solo motorizado: si la salida guardó la fila de «Mis motorizados» (agency_rider_id), esa
// fila; si solo tiene el nombre (las de antes de la lista), la fila que tenía ese nombre entonces, o la primera que lo tuvo (la
// renombrada). El «Pedro» nuevo no hereda lo de antes de existir. Con el flujo de verdad (el controlador y los observers), en
// la base en memoria.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00'); // martes, hora de Venezuela
    PedidosBase::esquema();
    PedidosBase::fingir(true); // con los observers: la carrera, el stock y la custodia
    Schema::create('earnings', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->unsignedBigInteger('user_id'), $t->string('role_type'),
        $t->decimal('amount_usd', 10, 2), $t->string('currency')->nullable(), $t->decimal('rate', 14, 4)->nullable(), $t->date('earning_date'), $t->timestamps()]);
    (require database_path('migrations/2026_12_05_210000_create_custody_cases_table.php'))->up();
    (require database_path('migrations/2026_12_14_154704_add_rider_name_to_orders_trips_and_custody.php'))->up();
    (require database_path('migrations/2026_12_14_171035_add_owed_to_custody_cases.php'))->up();
    (require database_path('migrations/2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases.php'))->up();
    (require database_path('migrations/2026_12_15_090445_s7_agency_riders_brake_and_agreement.php'))->up(); // el freno, con su fecha: 29/12
    Setting::set(CustodyCases::SETTING_SWITCH, now()->subDay()->format('Y-m-d H:i:s')); // «Por devolver» encendido
    $this->agencia = PedidosBase::rol('Agencia', 'Rapidito', 10);
    $this->dueno = PedidosBase::rol('Admin', 'Dueño', 1);
    $this->bodega = PedidosBase::stock(10, 50, 20);
});

afterEach(fn () => Carbon::setTestNow());

function mrPedido(string $estado = 'Asignar a agencia', array $extra = []): Order
{
    $order = PedidosBase::pedidoEn($estado, $extra + ['agency_id' => 10]);
    PedidosBase::linea($order, 50);

    return $order;
}

function mrEstado($test, Order $order, string $status, array $body = [])
{
    return $test->putJson("/api/orders/{$order->id}/status", ['status' => $status] + $body);
}

/** Una pieza vencida que no volvió, directo en la base (como la #P222-60 de la revisión). */
function mrPieza($test, string $pedido, array $extra = []): CustodyCase
{
    $order = mrPedido('Cancelado', ['name' => $pedido, 'rider_name' => $extra['rider_name'] ?? null, 'rider_at' => $extra['left_at'] ?? now()->subDays(2)]);

    return CustodyCase::create($extra + ['kind' => 'return', 'order_id' => $order->id, 'warehouse_id' => $test->bodega, 'agency_id' => 10, 'product_id' => 50,
        'quantity' => 1, 'status' => 'late', 'left_at' => now()->subDays(2), 'due_at' => now()->subDays(2), 'late_at' => '2026-12-14 14:00:00']);
}

/** La agencia agrega a «Pedro» a su lista (la primera fila con ese nombre). */
function mrAgregaPedro($test): int
{
    Sanctum::actingAs($test->agencia);

    return (int) $test->postJson('/api/custody/riders', ['name' => 'Pedro'])->assertOk()->json('data.rider.id');
}

/** La agencia corrige a Pedro a «Pedro G.» y DESPUÉS agrega a otro «Pedro» (otra persona): [Pedro G., el Pedro nuevo]. */
function mrRenombraYAgrega($test, int $pedroId): array
{
    Sanctum::actingAs($test->agencia);
    $test->travel(5)->minutes();
    $test->putJson("/api/custody/riders/{$pedroId}", ['name' => 'Pedro G.'])->assertOk()->assertJsonPath('message', 'Listo: quedó corregido.');
    $test->travel(5)->minutes();
    $nuevo = $test->postJson('/api/custody/riders', ['name' => 'Pedro'])->assertOk()
        ->assertJsonPath('message', 'Pedro quedó en tu lista.')->assertJsonPath('data.already', false)->json('data.rider.id');
    expect((int) $nuevo)->not->toBe($pedroId);

    return [AgencyRider::find($pedroId), AgencyRider::find($nuevo)];
}

/** El pedido sale con Pedro (de la lista), lo cancelan y la vendedora lo vuelve a mandar: la misma pieza sigue debiéndose. */
function mrVuelveAUsar($test, int $riderId): Order
{
    Sanctum::actingAs($test->agencia);
    $order = mrPedido();
    mrEstado($test, $order, 'Asignado a repartidor', ['rider_id' => $riderId])->assertOk();
    mrEstado($test, $order->fresh(), 'En ruta', ['rider_id' => $riderId])->assertOk();
    foreach (['Cancelado', 'Asignar a agencia'] as $estado) { // como en el sistema: el registro y el stock (sin los avisos al cliente)
        DB::table('orders')->where('id', $order->id)->update(['status_id' => PedidosBase::estado($estado), 'updated_at' => now()]);
        DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $order->id, 'to_status_id' => PedidosBase::estado($estado), 'user_id' => 1,
            'created_at' => now(), 'updated_at' => now()]);
        app(OrderStock::class)->sync(Order::find($order->id));
    }
    $case = CustodyCase::where('order_id', $order->id)->sole();
    expect($case->owed_state)->toBe('open')->and((int) $case->agency_rider_id)->toBe($riderId);

    return $order->fresh();
}

/** Lo que el cuadro «¿Qué motorizado lo lleva?» (y «Mis motorizados») dice de cada uno, por nombre. */
function mrCuadro($test): \Illuminate\Support\Collection
{
    Sanctum::actingAs($test->agencia);

    return collect($test->getJson('/api/custody/riders')->assertOk()->json('data.riders'))->keyBy('name');
}

describe('el caso de la revisión: renombrar a Pedro y agregar otro «Pedro»', function () {
    it('la pieza de antes de la lista (solo «Pedro») es de Pedro G.: el Pedro nuevo no la hereda en «Mis motorizados», el cuadro, la pantalla del dueño, la barra ni «Por recibir»', function () {
        $pieza = mrPieza($this, '#P222-60', ['rider_name' => 'Pedro']); // de antes de la lista: sin la fila
        $pedroId = mrAgregaPedro($this);
        [$pedroG, $nuevo] = mrRenombraYAgrega($this, $pedroId);

        // «Mis motorizados» y el cuadro de despacho (la misma lista): «Se frenaría» solo Pedro G.
        $cuadro = mrCuadro($this);
        expect($cuadro->keys()->all())->toBe(['Pedro', 'Pedro G.']) // ningún nombre de antes suelto
            ->and($cuadro['Pedro G.']['id'])->toBe($pedroG->id)
            ->and($cuadro['Pedro G.']['brake'])->toMatchArray(['blocked' => false, 'short' => '1 pieza sin devolver',
                'warning' => 'Pedro G. tiene 1 pieza sin devolver desde el 14/12 (#P222-60). Desde el 29/12, mientras tenga eso, no podrá llevar pedidos nuevos.'])
            ->and($cuadro['Pedro']['id'])->toBe($nuevo->id)
            ->and($cuadro['Pedro']['brake'])->toBeNull();

        // La pantalla del dueño («Piezas en la calle» › «Motorizados»): solo Pedro G.
        Sanctum::actingAs($this->dueno);
        $dueno = $this->getJson('/api/custody/riders/overview')->assertOk()->json('data.riders');
        expect(collect($dueno)->pluck('id')->all())->toBe([$pedroG->id])
            ->and($dueno[0]['name'])->toBe('Pedro G.')->and($dueno[0]['short'])->toBe('1 pieza sin devolver')
            ->and($dueno[0]['reasons'][0]['text'])->toBe('Pedro G. tiene 1 pieza sin devolver desde el 14/12 (#P222-60).');
        // …y la pieza dice quién la tiene hoy
        $this->getJson("/api/custody/cases/{$pieza->id}")->assertOk()->assertJsonPath('data.rider', 'Pedro G.');

        // La barra de arriba de la agencia: el nombre de hoy de esa fila (antes seguía diciendo «Pedro 1»)
        Sanctum::actingAs($this->agencia);
        $barra = $this->getJson('/api/custody/rider-bar')->assertOk()->json('data.owed');
        expect($barra['summary'])->toBe('Pedro G. no ha devuelto 1 pieza')
            ->and(collect($barra['riders'])->map(fn ($g) => [$g['rider'], $g['rider_id'], $g['pieces']])->all())->toBe([['Pedro G.', $pedroG->id, 1]]);

        // «Por recibir»: «Lo tiene: Pedro G.»
        expect($this->getJson('/api/custody/agency')->assertOk()->json('data.0.pieces.0.rider'))->toBe('Pedro G.');

        // Al Pedro nuevo se lo puede quitar (no debe nada); a Pedro G., no
        $this->deleteJson("/api/custody/riders/{$pedroG->id}")->assertStatus(422)
            ->assertJsonPath('message', 'Pedro G. todavía tiene 1 pieza por devolver. Cuando vuelvan, lo puedes quitar.');
        $this->deleteJson("/api/custody/riders/{$nuevo->id}")->assertOk()->assertJsonPath('message', 'Pedro salió de tu lista.');
    });

    it('la pieza que guardó la fila (desde la .231) es de esa fila: el pedido en la calle de Pedro G. no traba al Pedro nuevo', function () {
        $pedroId = mrAgregaPedro($this);
        $order = mrPedido();
        mrEstado($this, $order, 'Asignado a repartidor', ['rider_id' => $pedroId])->assertOk();
        expect($order->fresh()->rider_name)->toBe('Pedro')->and((int) $order->fresh()->agency_rider_id)->toBe($pedroId);
        $pieza = mrPieza($this, '#7001', ['rider_name' => 'Pedro', 'agency_rider_id' => $pedroId]);
        [$pedroG, $nuevo] = mrRenombraYAgrega($this, $pedroId);

        $cuadro = mrCuadro($this);
        expect($cuadro['Pedro G.']['brake']['short'])->toBe('1 pieza sin devolver')->and($cuadro['Pedro']['brake'])->toBeNull();
        $barra = $this->getJson('/api/custody/rider-bar')->assertOk()->json('data.owed');
        expect($barra['summary'])->toBe('Pedro G. no ha devuelto 1 pieza');

        // El Pedro nuevo no lleva ese pedido (salió con Pedro G. cuando se llamaba Pedro): se lo puede quitar
        $this->deleteJson("/api/custody/riders/{$nuevo->id}")->assertOk();
        // Pedro G., no: tiene la pieza y lleva el pedido
        $pieza->update(['status' => 'returned', 'quantity_back' => 1]);
        $this->deleteJson("/api/custody/riders/{$pedroG->id}")->assertStatus(422)
            ->assertJsonPath('message', "Pedro G. todavía lleva el pedido {$order->fresh()->number_label}. Cuando lo entregue o vuelva, lo puedes quitar.");
    });

    it('lo que salió solo con el nombre «Pedro» DESPUÉS de que existe el Pedro nuevo es del Pedro nuevo, no de Pedro G.', function () {
        $pedroId = mrAgregaPedro($this);
        [$pedroG, $nuevo] = mrRenombraYAgrega($this, $pedroId);
        $this->travel(10)->minutes();
        mrPieza($this, '#7002', ['rider_name' => 'Pedro', 'left_at' => now()->subMinutes(5)]); // solo el nombre, ya con el Pedro nuevo en la lista

        $cuadro = mrCuadro($this);
        expect($cuadro['Pedro']['brake']['short'])->toBe('1 pieza sin devolver')->and($cuadro['Pedro G.']['brake'])->toBeNull();
        expect($this->getJson('/api/custody/rider-bar')->assertOk()->json('data.owed.riders.0'))->toMatchArray(['rider' => 'Pedro', 'rider_id' => $nuevo->id]);
    });
});

describe('con el freno encendido', function () {
    beforeEach(fn () => Setting::set(RiderBrakes::SETTING, now()->subHour()->format('Y-m-d H:i:s')));

    it('frena a Pedro G. y deja salir al Pedro nuevo (elegido de la lista o escrito), con la pieza de la fila y la de antes de la lista', function () {
        mrPieza($this, '#P222-60', ['rider_name' => 'Pedro']); // de antes de la lista
        $pedroId = mrAgregaPedro($this);
        mrPieza($this, '#7003', ['rider_name' => 'Pedro', 'agency_rider_id' => $pedroId]); // con la fila
        [$pedroG, $nuevo] = mrRenombraYAgrega($this, $pedroId);

        $res = mrEstado($this, mrPedido(), 'Asignado a repartidor', ['rider_id' => $pedroG->id])->assertStatus(422);
        expect($res->json('rider_blocked'))->toMatchArray(['rider_id' => $pedroG->id, 'name' => 'Pedro G.', 'short' => '2 piezas sin devolver']);

        mrEstado($this, mrPedido(), 'Asignado a repartidor', ['rider_id' => $nuevo->id])->assertOk();
        $escrito = mrPedido();
        mrEstado($this, $escrito, 'Asignado a repartidor', ['rider_name' => 'pedro'])->assertOk(); // escrito: es el de la lista, el nuevo
        expect((int) $escrito->fresh()->agency_rider_id)->toBe($nuevo->id);

        // El dueño ve solo a Pedro G. frenado
        Sanctum::actingAs($this->dueno);
        $dueno = $this->getJson('/api/custody/riders/overview')->assertOk()->json('data.riders');
        expect(collect($dueno)->map(fn ($r) => [$r['name'], $r['blocked']])->all())->toBe([['Pedro G.', true]]);
    });

    it('«Dejar salir hoy» a Pedro G. no es un permiso para el Pedro nuevo, ni al revés', function () {
        $pedroId = mrAgregaPedro($this);
        mrPieza($this, '#7004', ['rider_name' => 'Pedro', 'agency_rider_id' => $pedroId]);
        [$pedroG, $nuevo] = mrRenombraYAgrega($this, $pedroId);
        $this->travel(5)->minutes();
        mrPieza($this, '#7005', ['rider_name' => 'Pedro', 'agency_rider_id' => $nuevo->id]);

        Sanctum::actingAs($this->dueno);
        $this->postJson("/api/custody/riders/{$pedroG->id}/pass", ['reason' => 'Trae la pieza hoy'])->assertOk();
        $cuadro = mrCuadro($this);
        expect($cuadro['Pedro G.']['brake']['blocked'])->toBeFalse()->and($cuadro['Pedro']['brake']['blocked'])->toBeTrue();
    });

    it('el nuevo que se agrega mientras Pedro G. está frenado es dudoso (lo ve el dueño)', function () {
        mrPieza($this, '#P222-60', ['rider_name' => 'Pedro']);
        $pedroId = mrAgregaPedro($this);
        [, $nuevo] = mrRenombraYAgrega($this, $pedroId);

        expect($nuevo->flag)->toBe('Lo agregó mientras Pedro G. está frenado.');
    });
});

describe('la pieza que el pedido vuelve a usar (la barra pregunta «¿ya te la trajo?»)', function () {
    it('volver a salir con el Pedro nuevo no la quita (falta: Pedro G. todavía tiene la suya); con Pedro G., sí: es la misma pieza', function () {
        $pedroId = mrAgregaPedro($this);
        $uno = mrVuelveAUsar($this, $pedroId);
        $dos = mrVuelveAUsar($this, $pedroId);
        [$pedroG, $nuevo] = mrRenombraYAgrega($this, $pedroId);

        $barra = $this->getJson('/api/custody/rider-bar')->assertOk()->json('data.owed');
        expect(collect($barra['riders'])->pluck('rider')->all())->toBe(['Pedro G.'])
            ->and($barra['riders'][0]['items'][0]['question'])->toContain('la tiene Pedro G.: ¿ya te la trajo?');

        mrEstado($this, $uno, 'Asignado a repartidor', ['rider_id' => $nuevo->id])->assertOk();
        expect(CustodyCase::where('order_id', $uno->id)->sole()->owed_state)->toBe('missing');

        mrEstado($this, $dos, 'Asignado a repartidor', ['rider_id' => $pedroG->id])->assertOk();
        expect(CustodyCase::where('order_id', $dos->id)->sole())->owed_state->toBe('closed')->owed_closed_how->toBe('same_rider');
    });

    it('la novedad del mismo día: con el Pedro nuevo pregunta si la pieza está; con Pedro G. sale sin preguntas (es la misma salida)', function () {
        $pedroId = mrAgregaPedro($this);
        $order = mrPedido();
        mrEstado($this, $order, 'Asignado a repartidor', ['rider_id' => $pedroId])->assertOk();
        mrEstado($this, $order->fresh(), 'En ruta', ['rider_id' => $pedroId])->assertOk();
        $this->travel(1)->hours();
        mrEstado($this, $order->fresh(), 'Novedades', ['novedad_type' => 'No atendió', 'novedad_description' => 'no contestó'])->assertOk();
        $case = CustodyCase::where('order_id', $order->id)->sole();
        $order->refresh()->update(['status_id' => PedidosBase::estado('Asignar a agencia')]);
        [$pedroG, $nuevo] = mrRenombraYAgrega($this, $pedroId);

        $res = mrEstado($this, $order->fresh(), 'Asignado a repartidor', ['rider_id' => $nuevo->id])->assertStatus(422)->assertJson(['street_hold_required' => true]);
        expect($res->json('pieces.0.rider'))->toBe('Pedro G.'); // «Salió con Pedro G.»

        mrEstado($this, $order->fresh(), 'Asignado a repartidor', ['rider_id' => $pedroG->id])->assertOk();
        expect($case->fresh())->owed_state->toBe('closed')->owed_closed_how->toBe('same_rider');
    });
});

it('sin la lista (el código llega antes que la migración), todo sigue por el nombre, como en la .224', function () {
    foreach (['agency_rider_events', 'agency_agreements', 'agency_riders'] as $table) {
        Schema::drop($table);
    }
    mrPieza($this, '#7006', ['rider_name' => 'Pedro']);
    Sanctum::actingAs($this->agencia);

    $barra = $this->getJson('/api/custody/rider-bar')->assertOk()->json('data.owed');
    expect($barra['summary'])->toBe('Pedro no ha devuelto 1 pieza')->and($barra['riders'][0]['rider_id'])->toBeNull();
    expect($this->getJson('/api/custody/agency')->assertOk()->json('data.0.pieces.0.rider'))->toBe('Pedro');
    expect(DB::table('custody_cases')->count())->toBe(1);
});

// Revisión del arreglo (15/12/2026): lo que encontró la revisión del código, cada caso con el flujo de verdad. 1) el cuadro de
// «En ruta» traía elegido al «Pedro» nuevo en un pedido de Pedro G.; 2) con «Anotar al motorizado nuevo en la lista» apagado,
// escribir el nombre de antes esquivaba el freno; 3) los textos de «Piezas en la calle», del historial y de las campanitas
// decían el nombre con que salió la pieza; 4) ponerle a una fila el nombre de otra que se quitó le cargaba lo nuevo a la
// quitada; 5) la tarjeta del tablero seguía diciendo «Lo lleva: Pedro». Y la misma pieza contada dos veces si el pedido sale
// con Pedro G. y vuelve. La 6 (las alarmas de robo) está en tests/Feature/Inventory/AlarmasDeRoboTest.php.
describe('revisión del arreglo', function () {
    it('1: el cuadro de «En ruta» de un pedido de Pedro G. (asignado cuando se llamaba «Pedro», con la fila o solo con el nombre) trae a Pedro G., no al Pedro nuevo', function () {
        $pedroId = mrAgregaPedro($this);
        $conFila = mrPedido();
        mrEstado($this, $conFila, 'Asignado a repartidor', ['rider_id' => $pedroId])->assertOk();
        $soloNombre = mrPedido('Asignado a repartidor', ['rider_name' => 'Pedro', 'rider_at' => now()->subHour()]); // de antes de la lista
        [$pedroG, $nuevo] = mrRenombraYAgrega($this, $pedroId);

        foreach ([$conFila, $soloNombre] as $order) {
            $data = $this->getJson("/api/custody/riders?order_id={$order->id}")->assertOk()->json('data');
            expect($data['current'])->toBe('Pedro G.')->and($data['current_id'])->toBe($pedroG->id)
                ->and(collect($data['riders'])->map(fn ($r) => [$r['id'], $r['name']])->all())->toBe([[$nuevo->id, 'Pedro'], [$pedroG->id, 'Pedro G.']]);
        }
        // Un pedido que no está en «Asignado a repartidor» no trae a nadie puesto (como antes)
        expect($this->getJson('/api/custody/riders?order_id=' . mrPedido()->id)->assertOk()->json('data'))->toMatchArray(['current' => null, 'current_id' => null]);
    });

    it('2: con la lista apagada, escribir «Pedro» (el nombre de antes de Pedro G.) es Pedro G.: lo frena igual, con su permiso del día, y el pedido es suyo', function () {
        Setting::set(RiderBrakes::SETTING, now()->subHour()->format('Y-m-d H:i:s'));
        mrPieza($this, '#P222-60', ['rider_name' => 'Pedro']); // de antes de la lista
        $pedroId = mrAgregaPedro($this);
        Setting::set(AgencyRiderList::SETTING, ''); // el dueño apagó «Anotar al motorizado nuevo en la lista»
        $this->travel(5)->minutes();
        $this->putJson("/api/custody/riders/{$pedroId}", ['name' => 'Pedro G.'])->assertOk();
        $this->travel(5)->minutes();

        $escrito = mrPedido();
        $res = mrEstado($this, $escrito, 'Asignado a repartidor', ['rider_name' => 'Pedro'])->assertStatus(422); // antes: salía
        expect($res->json('rider_blocked'))->toMatchArray(['rider_id' => $pedroId, 'name' => 'Pedro G.', 'short' => '1 pieza sin devolver', 'can_ask' => true])
            ->and($res->json('message'))->toStartWith('Pedro G. tiene 1 pieza sin devolver desde el 14/12 (#P222-60).');
        expect(AgencyRider::count())->toBe(1)->and($escrito->fresh()->rider_name)->toBeNull();

        // El dueño deja salir hoy a Pedro G.: escrito «Pedro» también sale, y el pedido es de Pedro G. (no se lo puede quitar)
        Sanctum::actingAs($this->dueno);
        $this->postJson("/api/custody/riders/{$pedroId}/pass", ['reason' => 'Trae la pieza hoy'])->assertOk();
        Sanctum::actingAs($this->agencia);
        mrEstado($this, $escrito->fresh(), 'Asignado a repartidor', ['rider_name' => 'Pedro'])->assertOk();
        expect($escrito->fresh())->rider_name->toBe('Pedro')->agency_rider_id->toBeNull();
        CustodyCase::query()->update(['status' => 'returned', 'quantity_back' => 1]); // la pieza vieja ya volvió
        $this->deleteJson("/api/custody/riders/{$pedroId}")->assertStatus(422)
            ->assertJsonPath('message', "Pedro G. todavía lleva el pedido {$escrito->fresh()->number_label}. Cuando lo entregue o vuelva, lo puedes quitar.");
    });

    it('3: «Piezas en la calle» y el historial dicen el nombre de hoy de quien tiene la pieza que falta (Pedro G.), no el «Pedro» con que salió', function () {
        $pedroId = mrAgregaPedro($this);
        $uno = mrVuelveAUsar($this, $pedroId);
        [$pedroG, $nuevo] = mrRenombraYAgrega($this, $pedroId);
        mrEstado($this, $uno, 'Asignado a repartidor', ['rider_id' => $nuevo->id])->assertOk(); // sale con el Pedro nuevo: falta la de Pedro G.
        $case = CustodyCase::where('order_id', $uno->id)->sole();
        expect($case->owed_state)->toBe('missing');

        Sanctum::actingAs($this->dueno);
        $data = $this->getJson("/api/custody/cases/{$case->id}")->assertOk()->json('data');
        expect($data['rider'])->toBe('Pedro G.')
            ->and($data['owed']['text'])->toBe('Volvió a salir con Pedro: Pedro G. todavía tiene la suya. Falta una pieza: ya está apartada del estante (no se vende).');
        expect(collect($case->events)->pluck('text')->filter(fn ($t) => str_contains($t, 'todavía tiene la suya'))->values()->all())
            ->toBe(['Volvió a salir con Pedro: Pedro G. todavía tiene la suya y el sistema la cuenta en la bodega. Falta una pieza: la decide el dueño.']);

        // El dueño decide «Apareció»: el historial también dice Pedro G.
        $this->postJson("/api/custody/cases/{$case->id}/decide", ['decision' => 'found', 'owed' => true])->assertOk();
        expect($this->getJson("/api/custody/cases/{$case->id}")->assertOk()->json('data.owed.text'))->toStartWith('El dueño decidió «Apareció»: Pedro G. la trajo');
        expect(collect($case->fresh()->events)->last()['text'])->toContain('Pedro G.');
    });

    it('3: la campanita «ya no frena» dice el nombre de hoy del motorizado (Pedro G.)', function () {
        Setting::set(RiderBrakes::SETTING, now()->subHour()->format('Y-m-d H:i:s'));
        mrPieza($this, '#P222-60', ['rider_name' => 'Pedro', 'no_reason' => 'client_has', 'answered_at' => now()->subHours(50)]); // de antes de la lista
        $pedroId = mrAgregaPedro($this);
        mrRenombraYAgrega($this, $pedroId);

        expect(app(RiderBrakes::class)->tick())->toBe(1)
            ->and(AgencyRiderEvent::where('kind', 'lapsed')->sole()->reason)
            ->toBe('La pieza del #P222-60 (Pedro G., Rapidito) espera tu decisión hace más de 2 días: ya no frena a Pedro G.');
    });

    it('4: si la agencia le pone «Pedro» a otro después de quitar al primero, lo que sale solo con «Pedro» es del de hoy: su venta cobrada lo frena y el dueño lo ve', function () {
        Setting::set(RiderBrakes::SETTING, now()->subHour()->format('Y-m-d H:i:s'));
        $quitado = mrAgregaPedro($this);
        $this->deleteJson("/api/custody/riders/{$quitado}")->assertOk();
        $this->travel(5)->minutes();
        $juan = (int) $this->postJson('/api/custody/riders', ['name' => 'Juan'])->assertOk()->json('data.rider.id');
        $this->putJson("/api/custody/riders/{$juan}", ['name' => 'Pedro'])->assertOk(); // edit() lo deja: el primero está quitado
        $this->travel(5)->minutes();

        // Las ventas no reportadas cobradas (delivery_checks guarda solo el nombre): una de cuando solo el quitado se llamaba «Pedro»
        // y otra de hoy, ya con Juan llamándose «Pedro»
        Schema::create('delivery_checks', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('agency_id')->nullable(),
            $t->string('rider_name', 80)->nullable(), $t->timestamp('left_at')->nullable(), $t->string('decision', 16)->nullable(), $t->timestamp('decided_at')->nullable(), $t->timestamps()]);
        foreach (['#55528' => now()->subMinutes(9), '#55529' => now()->subMinutes(2)] as $pedido => $left) {
            DB::table('delivery_checks')->insert(['order_id' => mrPedido('Cancelado', ['name' => $pedido])->id, 'agency_id' => 10, 'rider_name' => 'Pedro',
                'left_at' => $left, 'decision' => 'charge', 'decided_at' => now(), 'created_at' => now()]);
        }

        $res = mrEstado($this, mrPedido(), 'Asignado a repartidor', ['rider_id' => $juan])->assertStatus(422); // antes: salía
        expect($res->json('rider_blocked'))->toMatchArray(['rider_id' => $juan, 'name' => 'Pedro', 'short' => '1 entrega no reportada'])
            ->and($res->json('message'))->toContain('(#55529, 15/12)');
        Sanctum::actingAs($this->dueno);
        $dueno = $this->getJson('/api/custody/riders/overview')->assertOk()->json('data.riders');
        expect(collect($dueno)->map(fn ($r) => [$r['id'], $r['name'], $r['blocked'], $r['short']])->all())->toBe([[$juan, 'Pedro', true, '1 entrega no reportada']]);
    });

    it('5: la tarjeta del tablero de la agencia (la lista y el aviso en vivo) dice «Lo lleva» con el nombre de hoy', function () {
        $pedroId = mrAgregaPedro($this);
        $order = mrPedido();
        mrEstado($this, $order, 'Asignado a repartidor', ['rider_id' => $pedroId])->assertOk();
        $suelto = mrPedido('Asignado a repartidor', ['rider_name' => 'Luis', 'rider_at' => now()]); // un nombre que nunca estuvo en la lista
        mrRenombraYAgrega($this, $pedroId);

        $tarjetas = collect($this->getJson('/api/kanban-data')->assertOk()->json('data')['Asignado a repartidor']['items'])->keyBy('id');
        expect($tarjetas[$order->id])->toMatchArray(['rider_name' => 'Pedro', 'rider_label' => 'Pedro G.'])
            ->and($tarjetas[$order->id]['rider_label_at'])->toBe($tarjetas[$order->id]['rider_at'])
            ->and($tarjetas[$suelto->id])->toMatchArray(['rider_name' => 'Luis', 'rider_label' => 'Luis']);
        expect((new OrderUpdated($order->fresh()))->broadcastWith()['order'])->toMatchArray(['rider_name' => 'Pedro', 'rider_label' => 'Pedro G.']);
        expect((new OrderUpdated(mrPedido()))->broadcastWith()['order'])->not->toHaveKey('rider_label'); // sin motorizado, nada
    });

    it('la pieza que Pedro G. ya debía (vencida) no se cuenta dos veces si el pedido sale con él y vuelve como novedad', function () {
        $pedroId = mrAgregaPedro($this);
        $order = mrPedido();
        mrEstado($this, $order, 'Asignado a repartidor', ['rider_id' => $pedroId])->assertOk();
        mrEstado($this, $order->fresh(), 'En ruta', ['rider_id' => $pedroId])->assertOk();
        $pasa = function (string $estado) use ($order) { // como en el sistema: el registro y el stock (sin los avisos al cliente)
            DB::table('orders')->where('id', $order->id)->update(['status_id' => PedidosBase::estado($estado), 'updated_at' => now()]);
            DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $order->id, 'to_status_id' => PedidosBase::estado($estado), 'user_id' => 1,
                'created_at' => now(), 'updated_at' => now()]);
            app(OrderStock::class)->sync(Order::find($order->id));
        };
        $pasa('Cancelado');
        $debe = CustodyCase::where('order_id', $order->id)->sole();
        $this->travel(3)->days();                       // se le venció el plazo
        $pasa('Asignar a agencia');                      // la vendedora lo vuelve a mandar: usa la misma pieza
        expect($debe->fresh()->owed_state)->toBe('open');
        [$pedroG] = mrRenombraYAgrega($this, $pedroId);

        mrEstado($this, $order->fresh(), 'Asignado a repartidor', ['rider_id' => $pedroG->id])->assertOk();
        expect($debe->fresh()->owed_state)->toBe('open'); // vencida: con el mismo motorizado no se quita sola
        mrEstado($this, $order->fresh(), 'En ruta', ['rider_id' => $pedroG->id])->assertOk();
        $this->travel(1)->hours();
        mrEstado($this, $order->fresh(), 'Novedades', ['novedad_type' => 'No atendió', 'novedad_description' => 'no contestó'])->assertOk();

        // Una sola pieza: la tarjeta nueva («Por confirmar», de Pedro G.) toma la que debía (antes «Pedro» y «Pedro G.» no se juntaban)
        expect($debe->fresh()->owed_closed_how)->toBe('merged');
        $barra = $this->getJson('/api/custody/rider-bar')->assertOk()->json('data.owed');
        expect($barra['pieces'])->toBe(1)->and($barra['summary'])->toBe('Pedro G. tiene 1 pieza por confirmar');
    });
});
