<?php

use App\Models\AgencyRider;
use App\Models\CustodyCase;
use App\Models\Order;
use App\Models\Setting;
use App\Services\Agencies\RiderBrakes;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\OrderStock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// Arreglo de la .232 (motorizado sin teléfono, decisión del dueño del 15/12/2026). La revisión en el navegador encontró que si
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
