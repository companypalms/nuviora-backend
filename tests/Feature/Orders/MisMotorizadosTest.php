<?php

use App\Models\AgencyRider;
use App\Models\Order;
use App\Models\Setting;
use App\Notifications\RiderNoticeNotification;
use App\Services\Agencies\AgencyRiderList;
use App\Services\Agencies\RiderBrakes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// S6 «El motorizado de cada salida», lo que faltaba de la .224 (dueño, 15/12/2026, aprobado con la recomendada de la pregunta
// 13: «Obligatorio; lo agrega la agencia y a ti solo te avisa de los dudosos»): cada agencia tiene su lista «Mis motorizados»;
// el cuadro «¿Qué motorizado lo lleva?» elige de esa lista o escribe el nombre de uno nuevo, que queda en la lista.
// Motorizado sin teléfono (dueño, 15/12/2026: «la agencia nada más debería colocar el nombre del motorizado… no es necesario el
// número de teléfono»): en ningún lugar se pide, se valida, se guarda ni se muestra un teléfono. «Dudoso» es solo el nuevo de
// una agencia que tiene a otro frenado; pasada la primera semana, le avisa al dueño. Con el flujo de verdad (el controlador y
// los observers), en la base en memoria.

const S7_MIGRACION = 'migrations/2026_12_15_090445_s7_agency_riders_brake_and_agreement.php';

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00'); // martes, hora de Venezuela
    PedidosBase::esquema();
    PedidosBase::fingir(true); // con los observers: la carrera y el stock
    Schema::create('earnings', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->unsignedBigInteger('user_id'), $t->string('role_type'),
        $t->decimal('amount_usd', 10, 2), $t->string('currency')->nullable(), $t->decimal('rate', 14, 4)->nullable(), $t->date('earning_date'), $t->timestamps()]);
    (require database_path('migrations/2026_12_05_210000_create_custody_cases_table.php'))->up();
    (require database_path('migrations/2026_12_14_154704_add_rider_name_to_orders_trips_and_custody.php'))->up();
    (require database_path('migrations/2026_12_14_171035_add_owed_to_custody_cases.php'))->up();
    $migration = require database_path(S7_MIGRACION);
    $migration->up();
    $migration->up(); // se puede correr dos veces
    $this->agencia = PedidosBase::rol('Agencia', 'Rapidito', 10);
    $this->otra = PedidosBase::rol('Agencia', 'Veloz', 11);
    $this->dueno = PedidosBase::rol('Admin', 'Dueño', 1);
    PedidosBase::stock(10, 50, 20);
});

afterEach(fn () => Carbon::setTestNow());

function s6Pedido(string $estado = 'Asignar a agencia', array $extra = []): Order
{
    $order = PedidosBase::pedidoEn($estado, $extra + ['agency_id' => 10]);
    PedidosBase::linea($order, 50);

    return $order;
}

/** El cambio de estado como lo manda el panel (el nombre o el rider_id, sin teléfono). */
function s6Sale($test, Order $order, string $status, array $body = [])
{
    return $test->putJson("/api/orders/{$order->id}/status", ['status' => $status] + $body);
}

/** Un motorizado de la lista, directo en la base (solo el nombre: las columnas del teléfono quedan vacías). */
function s6Motorizado(int $agencia, string $nombre): AgencyRider
{
    return AgencyRider::create(['agency_id' => $agencia, 'name' => $nombre, 'phone' => '', 'phone_key' => '']);
}

/** El freno de la S7 ya encendido y Pedro de Rapidito frenado por una pieza vencida que no devolvió. */
function s6PedroFrenado(): AgencyRider
{
    Setting::set(RiderBrakes::SETTING, now()->subHour()->format('Y-m-d H:i:s'));
    $pedro = s6Motorizado(10, 'Pedro');
    $order = s6Pedido('Cancelado', ['name' => '#4242']);
    DB::table('custody_cases')->insert(['kind' => 'return', 'order_id' => $order->id, 'warehouse_id' => 1, 'agency_id' => 10, 'product_id' => 50,
        'quantity' => 1, 'status' => 'late', 'due_at' => now()->subDays(2), 'late_at' => now()->subDay(), 'rider_name' => 'Pedro', 'agency_rider_id' => $pedro->id]);

    return $pedro;
}

it('la migración enciende «anotar al motorizado nuevo en la lista» al publicar y deja el freno de la S7 con su fecha, dos semanas después', function () {
    expect(Setting::get(AgencyRiderList::SETTING))->toBe('2026-12-15 10:00:00')
        ->and(Setting::get(RiderBrakes::SETTING))->toBe('2026-12-29 10:00:00')
        ->and(AgencyRiderList::on())->toBeTrue()
        ->and(RiderBrakes::on())->toBeFalse()
        ->and(RiderBrakes::state())->toMatchArray(['on' => false, 'scheduled' => true, 'date_text' => '29/12']);
    foreach (['orders', 'agency_trips', 'custody_cases'] as $table) {
        expect(Schema::hasColumn($table, 'agency_rider_id'))->toBeTrue();
    }
    // Correrla otra vez no mueve las fechas
    Carbon::setTestNow('2026-12-16 08:00:00');
    (require database_path(S7_MIGRACION))->up();
    expect(Setting::get(RiderBrakes::SETTING))->toBe('2026-12-29 10:00:00');
});

it('nunca se pide ni se guarda un teléfono: si llega uno, se ignora', function () {
    Sanctum::actingAs($this->agencia);
    $res = $this->postJson('/api/custody/riders', ['name' => 'Pedro', 'phone' => '0414-1234567'])->assertOk();

    expect(array_keys($res->json('data.rider')))->toBe(['id', 'name']);
    $row = DB::table('agency_riders')->sole();
    expect([$row->name, $row->phone, $row->phone_key])->toBe(['Pedro', '', '']);

    // Corregirlo con un teléfono tampoco lo guarda
    $this->putJson("/api/custody/riders/{$row->id}", ['name' => 'Pedro Pérez', 'phone' => '0414-7654321'])->assertOk();
    $row = DB::table('agency_riders')->sole();
    expect([$row->name, $row->phone, $row->phone_key])->toBe(['Pedro Pérez', '', '']);
});

describe('«Mis motorizados»: la agencia administra su lista, solo con nombres', function () {
    it('agrega solo con el nombre; «pedro» y «Pedro» son el mismo y no se repite en su lista', function () {
        Sanctum::actingAs($this->agencia);
        $res = $this->postJson('/api/custody/riders', ['name' => '  pedro   pérez '])->assertOk()->assertJsonPath('message', 'Pedro Pérez quedó en tu lista.');
        $id = AgencyRider::sole()->id;
        expect($res->json('data.rider'))->toBe(['id' => $id, 'name' => 'Pedro Pérez'])->and($res->json('data.already'))->toBeFalse();
        // Lo mismo otra vez: no se duplica, devuelve el mismo. Revisión del cambio (pantallas): sin teléfono, el nombre es lo
        // único que los separa: «already» (el panel no dice «listo») y el mensaje le recuerda cómo distinguir a un segundo Pedro
        $this->postJson('/api/custody/riders', ['name' => 'PEDRO PÉREZ'])->assertOk()
            ->assertJsonPath('message', 'Pedro Pérez ya está en tu lista. Si es otro motorizado, agrégale algo que lo distinga, como la inicial de su apellido.')
            ->assertJsonPath('data.rider.id', $id)->assertJsonPath('data.already', true);
        expect(AgencyRider::count())->toBe(1);

        // Los errores del nombre
        $this->postJson('/api/custody/riders', [])->assertStatus(422)->assertJsonPath('message', 'Escribe el nombre del motorizado.');
        $this->postJson('/api/custody/riders', ['name' => 'x'])->assertStatus(422)->assertJsonPath('message', 'Escribe el nombre del motorizado (al menos 2 letras).');
        $this->postJson('/api/custody/riders', ['name' => str_repeat('a', 61)])->assertStatus(422)
            ->assertJsonPath('message', 'El nombre del motorizado es muy largo (máximo 60 letras).');
        $this->postJson('/api/custody/riders', ['name' => 'sin motorizado anotado'])->assertStatus(422)
            ->assertJsonPath('message', 'Escribe el nombre del motorizado que lo lleva (no «Sin motorizado anotado»).');
        expect(AgencyRider::count())->toBe(1);
    });

    it('corrige el nombre (queda cómo era) y no puede tocar los de otra agencia', function () {
        Sanctum::actingAs($this->agencia);
        $id = $this->postJson('/api/custody/riders', ['name' => 'Pedro'])->json('data.rider.id');
        $juan = $this->postJson('/api/custody/riders', ['name' => 'Juan'])->json('data.rider.id');
        $this->putJson("/api/custody/riders/{$id}", ['name' => 'Pedro'])->assertOk()->assertJsonPath('message', 'Sin cambios.');
        $this->putJson("/api/custody/riders/{$id}", ['name' => 'juan'])->assertStatus(422)->assertJsonPath('message', 'Juan ya está en tu lista.');
        $this->putJson("/api/custody/riders/{$id}", ['name' => 'x'])->assertStatus(422)->assertJsonPath('message', 'Escribe el nombre del motorizado (al menos 2 letras).');
        $this->putJson("/api/custody/riders/{$id}", ['name' => 'Pedro Pérez'])->assertOk()->assertJsonPath('message', 'Listo: quedó corregido.')
            ->assertJsonPath('data.rider', ['id' => $id, 'name' => 'Pedro Pérez']);
        $edit = DB::table('agency_rider_events')->where('agency_rider_id', $id)->where('kind', 'edit')->sole();
        expect(json_decode($edit->data, true))->toBe(['name' => 'Pedro'])->and($edit->reason)->toBe('Antes: Pedro.');

        Sanctum::actingAs($this->otra);
        $this->putJson("/api/custody/riders/{$id}", ['name' => 'Otro'])->assertNotFound()->assertJsonPath('message', 'Ese motorizado no está en tu lista.');
        $this->deleteJson("/api/custody/riders/{$id}")->assertNotFound();
        expect(AgencyRider::find($id)->name)->toBe('Pedro Pérez')->and(AgencyRider::find($juan)->name)->toBe('Juan');
    });

    it('no quita a un motorizado que todavía tiene piezas por devolver o un pedido en la calle; quitado, vuelve con su historia si lo agrega otra vez', function () {
        Sanctum::actingAs($this->agencia);
        $id = $this->postJson('/api/custody/riders', ['name' => 'Pedro'])->json('data.rider.id');
        $order = s6Pedido();
        s6Sale($this, $order, 'Asignado a repartidor', ['rider_id' => $id])->assertOk();
        $this->deleteJson("/api/custody/riders/{$id}")->assertStatus(422)
            ->assertJsonPath('message', "Pedro todavía lleva el pedido {$order->fresh()->number_label}. Cuando lo entregue o vuelva, lo puedes quitar.");

        DB::table('custody_cases')->insert(['kind' => 'return', 'order_id' => $order->id, 'warehouse_id' => 1, 'agency_id' => 10, 'product_id' => 50,
            'quantity' => 2, 'status' => 'pending', 'rider_name' => 'Pedro', 'agency_rider_id' => $id]);
        DB::table('orders')->where('id', $order->id)->update(['status_id' => PedidosBase::estado('Cancelado')]); // sin los observers
        $this->deleteJson("/api/custody/riders/{$id}")->assertStatus(422)
            ->assertJsonPath('message', 'Pedro todavía tiene 2 piezas por devolver. Cuando vuelvan, lo puedes quitar.');

        DB::table('custody_cases')->update(['status' => 'returned', 'quantity_back' => 2]);
        $this->deleteJson("/api/custody/riders/{$id}")->assertOk()->assertJsonPath('message', 'Pedro salió de tu lista.');
        expect($this->getJson('/api/custody/riders')->json('data.riders'))->toBe([]); // ni como nombre de antes
        expect(AgencyRider::find($id)->removed_at)->not->toBeNull(); // no se borra

        $this->postJson('/api/custody/riders', ['name' => 'pedro'])->assertOk()
            ->assertJsonPath('message', 'Pedro volvió a tu lista.')->assertJsonPath('data.rider.id', $id);
        expect(AgencyRider::find($id)->removed_at)->toBeNull()->and(AgencyRider::count())->toBe(1);
    });
});

describe('el cuadro «¿Qué motorizado lo lleva?»', function () {
    it('trae «Mis motorizados» y, al final, los nombres de antes (id null); la agencia, el dueño y el Gerente ven lo mismo, sin teléfonos', function () {
        // Pedro y Ana salieron antes de la S6 (solo el nombre, .224)
        s6Pedido('Entregado', ['rider_name' => 'Ana', 'rider_at' => now()->subDays(3)]);
        s6Pedido('Entregado', ['rider_name' => 'Pedro', 'rider_at' => now()->subDays(2)]);
        $pedro = s6Motorizado(10, 'Pedro');
        s6Motorizado(11, 'Zoe'); // de la otra
        $esperado = [['id' => $pedro->id, 'name' => 'Pedro', 'brake' => null], ['id' => null, 'name' => 'Ana', 'brake' => null]];

        Sanctum::actingAs($this->agencia);
        $res = $this->getJson('/api/custody/riders?agency_id=11')->assertOk()->assertJsonMissingPath('data.phone_required')
            ->assertJsonPath('data.list_on', true);
        expect($res->json('data.agency_id'))->toBe(10)
            ->and($res->json('data.riders'))->toBe($esperado)
            ->and($res->json('data.names'))->toBe(['Pedro', 'Ana'])
            ->and($res->json('data.brake'))->toMatchArray(['on' => false, 'scheduled' => true]);

        foreach ([$this->dueno, PedidosBase::rol('Gerente', 'Gema')] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/custody/riders?agency_id=10')->assertOk()->assertJsonMissingPath('data.phone_required')
                ->assertJsonPath('data.riders', $esperado);
        }
    });

    it('la agencia saca el pedido con uno de su lista; el pedido y la carrera guardan cuál', function () {
        Sanctum::actingAs($this->agencia);
        $id = $this->postJson('/api/custody/riders', ['name' => 'Pedro'])->json('data.rider.id');
        $order = s6Pedido();

        s6Sale($this, $order, 'Asignado a repartidor', ['rider_id' => $id])->assertOk();
        expect($order->fresh()->rider_name)->toBe('Pedro')->and((int) $order->fresh()->agency_rider_id)->toBe($id);

        // De «Asignado a repartidor» a «En ruta» con el mismo; la carrera lo guarda
        s6Sale($this, $order->fresh(), 'En ruta', ['rider_id' => $id])->assertOk();
        $trip = DB::table('agency_trips')->where('order_id', $order->id)->sole();
        expect($trip->rider_name)->toBe('Pedro')->and((int) $trip->agency_rider_id)->toBe($id);
    });

    it('un nombre que no está en la lista queda en ella solo, sin pedir nada, y el pedido sale', function () {
        Sanctum::actingAs($this->agencia);
        $order = s6Pedido();

        $res = s6Sale($this, $order, 'Asignado a repartidor', ['rider_name' => 'luis'])->assertOk();
        expect($res->json())->not->toHaveKey('rider_phone_required');
        $luis = AgencyRider::where('agency_id', 10)->sole();
        expect([$luis->name, $luis->phone, $luis->phone_key])->toBe(['Luis', '', ''])
            ->and((int) $order->fresh()->agency_rider_id)->toBe($luis->id)->and($order->fresh()->rider_name)->toBe('Luis');

        // La próxima vez es el mismo (también escrito distinto); un teléfono que llegue se ignora
        $otro = s6Pedido();
        s6Sale($this, $otro, 'Asignado a repartidor', ['rider_name' => 'LUIS', 'rider_phone' => '0412 555 0000'])->assertOk();
        expect((int) $otro->fresh()->agency_rider_id)->toBe($luis->id)
            ->and(AgencyRider::count())->toBe(1)->and($luis->fresh()->phone)->toBe('');
        // Uno nuevo con un teléfono que llegue: queda solo su nombre
        s6Sale($this, s6Pedido(), 'Asignado a repartidor', ['rider_name' => 'Mario', 'rider_phone' => '0414-1234567'])->assertOk();
        expect(AgencyRider::where('name', 'Mario')->sole()->phone)->toBe('');

        // Sin nombre, la agencia no lo saca (como desde la .224)
        s6Sale($this, s6Pedido(), 'Asignado a repartidor')->assertStatus(422)
            ->assertExactJson(['status' => false, 'message' => 'Elige el motorizado que lleva el pedido.', 'rider_name_required' => true]);
    });

    it('el motorizado de otra agencia (o uno quitado) no vale', function () {
        $zoe = s6Motorizado(11, 'Zoe');
        Sanctum::actingAs($this->agencia);
        $order = s6Pedido();

        s6Sale($this, $order, 'Asignado a repartidor', ['rider_id' => $zoe->id])->assertStatus(422)
            ->assertJson(['message' => AgencyRiderList::NOT_IN_LIST, 'rider_name_required' => true]);
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Asignar a agencia'));
    });

    it('si el pedido pasa a otra agencia, olvida al motorizado de la lista', function () {
        Sanctum::actingAs($this->agencia);
        $id = $this->postJson('/api/custody/riders', ['name' => 'Pedro'])->json('data.rider.id');
        $order = s6Pedido();
        s6Sale($this, $order, 'Asignado a repartidor', ['rider_id' => $id])->assertOk();

        $order->refresh()->update(['agency_id' => 11]);
        expect($order->fresh()->agency_rider_id)->toBeNull()->and($order->fresh()->rider_name)->toBeNull();
    });

    it('con o sin la marca del panel de antes (rider_ui), un nombre nuevo sale igual y queda en la lista', function () {
        Sanctum::actingAs($this->agencia);
        $sin = s6Pedido();
        s6Sale($this, $sin, 'Asignado a repartidor', ['rider_name' => 'Mario'])->assertOk();
        $con = s6Pedido();
        s6Sale($this, $con, 'Asignado a repartidor', ['rider_name' => 'mario', 'rider_ui' => 's6'])->assertOk();

        $mario = AgencyRider::where('agency_id', 10)->sole();
        expect($mario->name)->toBe('Mario')
            ->and((int) $sin->fresh()->agency_rider_id)->toBe($mario->id)->and((int) $con->fresh()->agency_rider_id)->toBe($mario->id);
    });

    it('el dueño apaga y enciende «anotar al motorizado nuevo en la lista» (queda en la auditoría); la agencia no puede', function () {
        Schema::create('inventory_audit_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('action'), $t->string('entity_type'),
            $t->unsignedBigInteger('entity_id')->nullable(), $t->json('before')->nullable(), $t->json('after')->nullable(), $t->string('reason', 500)->nullable(), $t->timestamps()]);
        Sanctum::actingAs($this->agencia);
        $this->postJson('/api/custody/riders/list', ['on' => false])->assertForbidden();

        Sanctum::actingAs($this->dueno);
        $this->getJson('/api/custody/riders/overview')->assertOk()->assertJsonPath('data.list.on', true);
        $this->postJson('/api/custody/riders/list', ['on' => false])->assertOk()->assertJsonPath('data.on', false)
            ->assertJsonPath('message', 'Listo: las agencias sacan el pedido solo con el nombre del motorizado, sin guardarlo en su lista.');
        expect(AgencyRiderList::on())->toBeFalse();
        Sanctum::actingAs($this->agencia);
        // Revisión del cambio sin teléfono (rastro, regresiones y pantallas): el cuadro sabe que está apagado y no promete
        // «queda en tu lista»
        $this->getJson('/api/custody/riders')->assertOk()->assertJsonPath('data.list_on', false);
        $order = s6Pedido();
        s6Sale($this, $order, 'Asignado a repartidor', ['rider_name' => 'Mario'])->assertOk(); // apagado: solo el nombre
        expect($order->fresh()->rider_name)->toBe('Mario')->and(AgencyRider::count())->toBe(0);

        Sanctum::actingAs($this->dueno);
        $this->postJson('/api/custody/riders/list', ['on' => true])->assertOk()->assertJsonPath('data.on', true)
            ->assertJsonPath('message', 'Listo: el motorizado nuevo que escribe una agencia queda en su lista «Mis motorizados».');
        expect(DB::table('inventory_audit_logs')->pluck('action')->all())->toBe(['rider_list_off', 'rider_list_on']);
        Sanctum::actingAs($this->agencia);
        $this->getJson('/api/custody/riders')->assertOk()->assertJsonPath('data.list_on', true);
    });

    it('con la lista apagada, la agencia saca el pedido solo con el nombre, como en la .224', function () {
        Setting::set(AgencyRiderList::SETTING, '');
        Sanctum::actingAs($this->agencia);
        $order = s6Pedido();

        s6Sale($this, $order, 'Asignado a repartidor', ['rider_name' => 'Mario'])->assertOk();
        expect($order->fresh()->rider_name)->toBe('Mario')->and($order->fresh()->agency_rider_id)->toBeNull()->and(AgencyRider::count())->toBe(0);
    });

    it('el Admin puede seguir dejándolo vacío o escribiendo solo el nombre', function () {
        Sanctum::actingAs($this->dueno);
        $vacio = s6Pedido();
        s6Sale($this, $vacio, 'Asignado a repartidor')->assertOk();
        $nombre = s6Pedido();
        s6Sale($this, $nombre, 'Asignado a repartidor', ['rider_name' => 'Mario'])->assertOk();

        expect($vacio->fresh()->rider_name)->toBeNull()->and($nombre->fresh()->rider_name)->toBe('Mario')->and(AgencyRider::count())->toBe(0);
    });
});

describe('los dudosos: solo el nuevo de una agencia con otro frenado; al dueño solo le avisan ellos, y la primera semana nada', function () {
    it('el mismo nombre en otra agencia NO es dudoso: cada agencia tiene su lista (hay muchos «Pedro»)', function () {
        s6Motorizado(11, 'Pedro');
        Sanctum::actingAs($this->agencia);
        $id = $this->postJson('/api/custody/riders', ['name' => 'Pedro'])->assertOk()->json('data.rider.id');

        expect(AgencyRider::find($id)->flag)->toBeNull()->and(AgencyRider::count())->toBe(2);
        Notification::assertNothingSent();
    });

    it('el nuevo de una agencia que tiene a otro frenado queda marcado, sin campanita la primera semana; el dueño lo revisa', function () {
        s6PedroFrenado();
        Sanctum::actingAs($this->agencia);
        $id = $this->postJson('/api/custody/riders', ['name' => 'Pablo'])->assertOk()->json('data.rider.id');

        expect(AgencyRider::find($id)->flag)->toBe('Lo agregó mientras Pedro está frenado.');
        Notification::assertNothingSent();

        Sanctum::actingAs($this->dueno);
        $this->getJson('/api/custody/riders/overview')->assertOk()
            ->assertJsonPath('data.dubious.0.name', 'Pablo')->assertJsonPath('data.dubious.0.agency', 'Rapidito')
            ->assertJsonPath('data.dubious.0.flag', 'Lo agregó mientras Pedro está frenado.')
            ->assertJsonMissingPath('data.dubious.0.phone')
            ->assertJsonPath('data.list.quiet_until', '22/12');
        $this->postJson("/api/custody/riders/{$id}/reviewed")->assertOk();
        expect($this->getJson('/api/custody/riders/overview')->json('data.dubious'))->toBe([]);
    });

    it('pasada la primera semana, el dudoso le llega al dueño con la campanita (y a nadie más)', function () {
        Carbon::setTestNow('2026-12-22 10:30:00');
        s6PedroFrenado();
        Sanctum::actingAs($this->agencia);
        $this->postJson('/api/custody/riders', ['name' => 'Pablo'])->assertOk();

        Notification::assertSentTo($this->dueno, RiderNoticeNotification::class, fn ($n) => $n->toArray($this->dueno)['title'] === 'Motorizado dudoso'
            && $n->toArray($this->dueno)['message'] === 'Rapidito agregó a Pablo: Lo agregó mientras Pedro está frenado. Revísalo en «Piezas en la calle».');
        Notification::assertNotSentTo($this->agencia, RiderNoticeNotification::class);
    });

    it('corregir el nombre no lo marca dudoso ni avisa', function () {
        Carbon::setTestNow('2026-12-23 09:00:00');
        Sanctum::actingAs($this->agencia);
        $id = $this->postJson('/api/custody/riders', ['name' => 'Juan'])->json('data.rider.id');
        s6PedroFrenado();

        $this->putJson("/api/custody/riders/{$id}", ['name' => 'Juan Carlos'])->assertOk();
        expect(AgencyRider::find($id)->flag)->toBeNull();
        Notification::assertNothingSent();
    });

    it('la agencia no ve los motorizados de otra agencia ni la lista del dueño', function () {
        Sanctum::actingAs($this->agencia);
        $this->getJson('/api/custody/riders/overview')->assertForbidden();
        $this->postJson('/api/custody/riders/brake', ['on' => true])->assertForbidden();
        Sanctum::actingAs($this->dueno);
        $this->postJson('/api/custody/riders', ['name' => 'Pedro'])->assertForbidden(); // la lista es de la agencia
    });
});

it('en ningún lugar se pide ni se muestra un teléfono del motorizado', function () {
    Carbon::setTestNow('2026-12-22 10:30:00');
    s6Pedido('Entregado', ['rider_name' => 'Ana', 'rider_at' => now()->subDays(2)]); // un nombre de antes
    $pedro = s6PedroFrenado();
    Sanctum::actingAs($this->agencia);
    $todo = [];
    $todo[] = $this->postJson('/api/custody/riders', ['name' => 'Pablo', 'phone' => '0414-1234567'])->assertOk()->json(); // dudoso
    $todo[] = $this->putJson('/api/custody/riders/' . $todo[0]['data']['rider']['id'], ['name' => 'Pablo G.', 'phone' => '0414-7654321'])->assertOk()->json();
    $todo[] = $this->getJson('/api/custody/riders')->assertOk()->json();
    $todo[] = s6Sale($this, s6Pedido(), 'Asignado a repartidor')->assertStatus(422)->json();
    $todo[] = s6Sale($this, s6Pedido(), 'Asignado a repartidor', ['rider_id' => $pedro->id])->assertStatus(422)->json(); // frenado
    Sanctum::actingAs($this->dueno);
    $todo[] = $this->getJson('/api/custody/riders?agency_id=10')->assertOk()->json();
    $todo[] = $this->getJson('/api/custody/riders/overview')->assertOk()->json();
    Sanctum::actingAs(PedidosBase::rol('Gerente', 'Gema'));
    $todo[] = $this->getJson('/api/custody/riders?agency_id=10')->assertOk()->json();

    $texto = mb_strtolower(json_encode($todo, JSON_UNESCAPED_UNICODE));
    expect($texto)->toContain('pablo g.')->toContain('ana')->toContain('lo agregó mientras pedro está frenado');
    foreach (['phone', 'teléfono', 'telefono', '0414-'] as $dato) {
        expect($texto)->not->toContain($dato);
    }
    expect(DB::table('agency_riders')->where('phone', '!=', '')->orWhere('phone_key', '!=', '')->count())->toBe(0);
});

it('sin la migración de la S6 (el código llega antes), todo sigue como en la .224', function () {
    foreach (['agency_rider_events', 'agency_agreements', 'agency_riders'] as $table) {
        Schema::drop($table);
    }
    Sanctum::actingAs($this->agencia);
    $order = s6Pedido();

    s6Sale($this, $order, 'Asignado a repartidor', ['rider_name' => 'Pedro'])->assertOk();
    expect($order->fresh()->rider_name)->toBe('Pedro');
    $this->getJson('/api/custody/riders')->assertOk()->assertJsonPath('data.names', ['Pedro'])->assertJsonMissingPath('data.phone_required')
        ->assertJsonPath('data.list_on', false);
});
