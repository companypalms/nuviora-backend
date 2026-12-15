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
// 13: «Obligatorio; lo agrega la agencia y a ti solo te avisa de los dudosos»): cada agencia tiene su lista «Mis motorizados»
// con nombre y teléfono; el cuadro «¿Qué motorizado lo lleva?» elige de esa lista o agrega uno nuevo con su teléfono. El mismo
// teléfono en otra agencia es «dudoso» y, pasada la primera semana, le avisa al dueño. Con el flujo de verdad (el controlador y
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

/** El cambio de estado como lo manda el panel de la S6 (con rider_ui=s6); $oldPanel: el panel de antes de publicar, sin la marca. */
function s6Sale($test, Order $order, string $status, array $body = [], bool $oldPanel = false)
{
    return $test->putJson("/api/orders/{$order->id}/status", ['status' => $status] + $body + ($oldPanel ? [] : ['rider_ui' => 's6']));
}

it('la migración enciende la lista con teléfono al publicar y deja el freno de la S7 con su fecha, dos semanas después', function () {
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

it('el teléfono se escribe siempre igual: «0414-1234567», «+58 414 1234567» y «584141234567» son el mismo', function () {
    foreach (['0414-1234567', '+58 414 1234567', '584141234567', '4141234567', '(0414) 123.45.67', '0058 414 1234567'] as $raw) {
        expect(AgencyRiderList::phone($raw))->toBe(['phone' => '0414-1234567', 'key' => '4141234567', 'foreign' => false]);
    }
    expect(AgencyRiderList::phone('0212 555 1234'))->toBe(['phone' => '0212-5551234', 'key' => '2125551234', 'foreign' => false]);
    // Revisión de la S7 (fidelidad 11): uno de otro país, solo con su código (y queda como dudoso)
    expect(AgencyRiderList::phone('+57 300 123 4567'))->toBe(['phone' => '+573001234567', 'key' => '3001234567', 'foreign' => true]);
    // …y uno inventado no sirve: sin código de Venezuela, sin operadora de verdad o con los 7 números iguales
    foreach (['', '123', 'abc', '0414-12', null, ['x'], '1111111111', '573001234567', '0499-1234567', '0414-1111111', '0424 000 0000', '5841411111111'] as $bad) {
        expect(AgencyRiderList::phone($bad))->toBeNull();
    }
    foreach (['0412-1234567', '0416-1234567', '0422-1234567', '0424-1234567', '0426-1234567', '0261-7654321'] as $ok) {
        expect(AgencyRiderList::phone($ok))->not->toBeNull();
    }
});

describe('«Mis motorizados»: la agencia administra su lista', function () {
    it('agrega con nombre y teléfono; el mismo teléfono o el mismo nombre no se repiten en su lista', function () {
        Sanctum::actingAs($this->agencia);
        $this->postJson('/api/custody/riders', ['name' => '  pedro   pérez ', 'phone' => '0414 123 4567'])->assertOk()
            ->assertJsonPath('data.rider.name', 'Pedro Pérez')->assertJsonPath('data.rider.phone', '0414-1234567');
        // Lo mismo otra vez: no se duplica
        $this->postJson('/api/custody/riders', ['name' => 'Pedro Pérez', 'phone' => '+58 414 1234567'])->assertOk();
        expect(AgencyRider::count())->toBe(1);

        $this->postJson('/api/custody/riders', ['name' => 'Juan', 'phone' => '04141234567'])->assertStatus(422)
            ->assertJsonPath('message', 'Ese teléfono ya está en tu lista como Pedro Pérez.');
        $this->postJson('/api/custody/riders', ['name' => 'PEDRO PÉREZ', 'phone' => '0424-9876543'])->assertStatus(422)
            ->assertJsonPath('message', 'Pedro Pérez ya está en tu lista con el teléfono 0414-1234567. Si cambió de teléfono, corrígelo en «Mis motorizados».');
        $this->postJson('/api/custody/riders', ['name' => 'Luis', 'phone' => '123'])->assertStatus(422)->assertJsonPath('message', AgencyRiderList::PHONE_BAD);
        $this->postJson('/api/custody/riders', ['name' => 'x', 'phone' => '0414-7777777'])->assertStatus(422)
            ->assertJsonPath('message', 'Escribe el nombre del motorizado (al menos 2 letras).');
        expect(AgencyRider::count())->toBe(1);
    });

    it('corrige el nombre o el teléfono (queda cómo era) y no puede tocar los de otra agencia', function () {
        Sanctum::actingAs($this->agencia);
        $id = $this->postJson('/api/custody/riders', ['name' => 'Pedro', 'phone' => '0414-1234567'])->json('data.rider.id');
        $this->putJson("/api/custody/riders/{$id}", ['name' => 'Pedro Pérez', 'phone' => '0414-1234568'])->assertOk()
            ->assertJsonPath('data.rider.name', 'Pedro Pérez')->assertJsonPath('data.rider.phone', '0414-1234568');
        $edit = DB::table('agency_rider_events')->where('agency_rider_id', $id)->where('kind', 'edit')->sole();
        expect(json_decode($edit->data, true))->toBe(['name' => 'Pedro', 'phone' => '0414-1234567']);

        Sanctum::actingAs($this->otra);
        $this->putJson("/api/custody/riders/{$id}", ['name' => 'Otro', 'phone' => '0414-0000000'])->assertNotFound();
        $this->deleteJson("/api/custody/riders/{$id}")->assertNotFound();
        expect(AgencyRider::find($id)->name)->toBe('Pedro Pérez');
    });

    it('no quita a un motorizado que todavía tiene piezas por devolver o un pedido en la calle; quitado, su historia vuelve si lo agrega otra vez', function () {
        Sanctum::actingAs($this->agencia);
        $id = $this->postJson('/api/custody/riders', ['name' => 'Pedro', 'phone' => '0414-1234567'])->json('data.rider.id');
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

        $this->postJson('/api/custody/riders', ['name' => 'pedro', 'phone' => '04141234567'])->assertOk()->assertJsonPath('data.rider.id', $id);
        expect(AgencyRider::find($id)->removed_at)->toBeNull();
    });
});

describe('el cuadro «¿Qué motorizado lo lleva?»', function () {
    it('trae «Mis motorizados» y, al final, los nombres de antes sin teléfono; la agencia y el dueño ven los teléfonos, el Gerente no', function () {
        // Pedro y Ana salieron antes de la S6 (solo el nombre, .224)
        s6Pedido('Entregado', ['rider_name' => 'Ana', 'rider_at' => now()->subDays(3)]);
        s6Pedido('Entregado', ['rider_name' => 'Pedro', 'rider_at' => now()->subDays(2)]);
        AgencyRider::create(['agency_id' => 10, 'name' => 'Pedro', 'phone' => '0414-1234567', 'phone_key' => '4141234567']);
        AgencyRider::create(['agency_id' => 11, 'name' => 'Zoe', 'phone' => '0414-7654321', 'phone_key' => '4147654321']); // de la otra

        Sanctum::actingAs($this->agencia);
        $data = $this->getJson('/api/custody/riders?agency_id=11')->assertOk()->json('data');
        expect($data['agency_id'])->toBe(10)->and($data['phone_required'])->toBeTrue()
            ->and(array_map(fn ($r) => [$r['name'], $r['phone'], $r['needs_phone']], $data['riders']))->toBe([['Pedro', '0414-1234567', false], ['Ana', null, true]])
            ->and($data['names'])->toBe(['Pedro', 'Ana'])
            ->and($data['brake'])->toMatchArray(['on' => false, 'scheduled' => true]);

        Sanctum::actingAs($this->dueno);
        expect($this->getJson('/api/custody/riders?agency_id=10')->json('data.riders.0.phone'))->toBe('0414-1234567');
        Sanctum::actingAs(PedidosBase::rol('Gerente', 'Gema'));
        expect(collect($this->getJson('/api/custody/riders?agency_id=10')->json('data.riders'))->pluck('phone')->filter()->all())->toBe([]);
    });

    it('la agencia saca el pedido con uno de su lista; el pedido y la carrera guardan cuál', function () {
        Sanctum::actingAs($this->agencia);
        $id = $this->postJson('/api/custody/riders', ['name' => 'Pedro', 'phone' => '0414-1234567'])->json('data.rider.id');
        $order = s6Pedido();

        s6Sale($this, $order, 'Asignado a repartidor', ['rider_id' => $id])->assertOk();
        expect($order->fresh()->rider_name)->toBe('Pedro')->and((int) $order->fresh()->agency_rider_id)->toBe($id);

        // De «Asignado a repartidor» a «En ruta» con el mismo; la carrera lo guarda
        s6Sale($this, $order->fresh(), 'En ruta', ['rider_id' => $id])->assertOk();
        $trip = DB::table('agency_trips')->where('order_id', $order->id)->sole();
        expect($trip->rider_name)->toBe('Pedro')->and((int) $trip->agency_rider_id)->toBe($id);
    });

    it('un nombre que no está en la lista pide su teléfono; con él, queda en la lista y el pedido sale', function () {
        Sanctum::actingAs($this->agencia);
        $order = s6Pedido();

        s6Sale($this, $order, 'Asignado a repartidor', ['rider_name' => 'luis'])->assertStatus(422)
            ->assertJson(['message' => 'Escribe el teléfono de Luis: queda en «Mis motorizados» para la próxima vez.', 'rider_name_required' => true, 'rider_phone_required' => true]);
        s6Sale($this, $order, 'Asignado a repartidor', ['rider_name' => 'luis', 'rider_phone' => '12'])->assertStatus(422)
            ->assertJson(['message' => AgencyRiderList::PHONE_BAD, 'rider_phone_required' => true]);
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Asignar a agencia'));

        s6Sale($this, $order, 'Asignado a repartidor', ['rider_name' => 'luis', 'rider_phone' => '0412 555 0000'])->assertOk();
        $luis = AgencyRider::where('agency_id', 10)->sole();
        expect([$luis->name, $luis->phone])->toBe(['Luis', '0412-5550000'])
            ->and((int) $order->fresh()->agency_rider_id)->toBe($luis->id)->and($order->fresh()->rider_name)->toBe('Luis');

        // La próxima vez basta el nombre (o el botón)
        $otro = s6Pedido();
        s6Sale($this, $otro, 'Asignado a repartidor', ['rider_name' => 'LUIS'])->assertOk();
        expect((int) $otro->fresh()->agency_rider_id)->toBe($luis->id);
    });

    it('el motorizado de otra agencia (o uno quitado) no vale', function () {
        $zoe = AgencyRider::create(['agency_id' => 11, 'name' => 'Zoe', 'phone' => '0414-7654321', 'phone_key' => '4147654321']);
        Sanctum::actingAs($this->agencia);
        $order = s6Pedido();

        s6Sale($this, $order, 'Asignado a repartidor', ['rider_id' => $zoe->id])->assertStatus(422)
            ->assertJson(['message' => AgencyRiderList::NOT_IN_LIST, 'rider_name_required' => true]);
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Asignar a agencia'));
    });

    it('si el pedido pasa a otra agencia, olvida al motorizado de la lista', function () {
        Sanctum::actingAs($this->agencia);
        $id = $this->postJson('/api/custody/riders', ['name' => 'Pedro', 'phone' => '0414-1234567'])->json('data.rider.id');
        $order = s6Pedido();
        s6Sale($this, $order, 'Asignado a repartidor', ['rider_id' => $id])->assertOk();

        $order->refresh()->update(['agency_id' => 11]);
        expect($order->fresh()->agency_rider_id)->toBeNull()->and($order->fresh()->rider_name)->toBeNull();
    });

    it('con el panel de antes de publicar (sin rider_ui), un nombre nuevo sale como en la .224 en vez de trabarse pidiendo el teléfono (trampa 1)', function () {
        Sanctum::actingAs($this->agencia);
        $order = s6Pedido();

        s6Sale($this, $order, 'Asignado a repartidor', ['rider_name' => 'Mario'], oldPanel: true)->assertOk();
        expect($order->fresh()->rider_name)->toBe('Mario')->and($order->fresh()->agency_rider_id)->toBeNull()->and(AgencyRider::count())->toBe(0);
        // Con el panel nuevo, ese mismo nombre pide su teléfono una vez
        s6Sale($this, s6Pedido(), 'Asignado a repartidor', ['rider_name' => 'Mario'])->assertStatus(422)->assertJson(['rider_phone_required' => true]);
        // Un nombre que ya está en la lista lo usa también desde el panel viejo
        $luis = AgencyRider::create(['agency_id' => 10, 'name' => 'Luis', 'phone' => '0412-5550000', 'phone_key' => '4125550000']);
        $otro = s6Pedido();
        s6Sale($this, $otro, 'Asignado a repartidor', ['rider_name' => 'luis'], oldPanel: true)->assertOk();
        expect((int) $otro->fresh()->agency_rider_id)->toBe($luis->id);
    });

    it('el dueño apaga y enciende la lista con teléfono desde «Piezas en la calle» (queda en la auditoría); la agencia no puede', function () {
        Schema::create('inventory_audit_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('action'), $t->string('entity_type'),
            $t->unsignedBigInteger('entity_id')->nullable(), $t->json('before')->nullable(), $t->json('after')->nullable(), $t->string('reason', 500)->nullable(), $t->timestamps()]);
        Sanctum::actingAs($this->agencia);
        $this->postJson('/api/custody/riders/list', ['on' => false])->assertForbidden();

        Sanctum::actingAs($this->dueno);
        $this->getJson('/api/custody/riders/overview')->assertOk()->assertJsonPath('data.list.on', true);
        $this->postJson('/api/custody/riders/list', ['on' => false])->assertOk()->assertJsonPath('data.on', false);
        expect(AgencyRiderList::on())->toBeFalse();
        Sanctum::actingAs($this->agencia);
        s6Sale($this, s6Pedido(), 'Asignado a repartidor', ['rider_name' => 'Mario'])->assertOk(); // apagada: solo el nombre

        Sanctum::actingAs($this->dueno);
        $this->postJson('/api/custody/riders/list', ['on' => true])->assertOk()->assertJsonPath('data.on', true);
        expect(DB::table('inventory_audit_logs')->pluck('action')->all())->toBe(['rider_list_off', 'rider_list_on']);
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

describe('los dudosos: al dueño solo le avisan ellos, y la primera semana nada', function () {
    it('el mismo teléfono en otra agencia queda marcado, sin campanita la primera semana', function () {
        AgencyRider::create(['agency_id' => 11, 'name' => 'Pedrito', 'phone' => '0414-1234567', 'phone_key' => '4141234567']);
        Sanctum::actingAs($this->agencia);
        $id = $this->postJson('/api/custody/riders', ['name' => 'Pedro', 'phone' => '0414-1234567'])->assertOk()->json('data.rider.id');

        expect(AgencyRider::find($id)->flag)->toBe('El mismo teléfono está en Veloz como Pedrito.');
        Notification::assertNothingSent();
        // Uno sin nada raro no se marca
        $ana = $this->postJson('/api/custody/riders', ['name' => 'Ana', 'phone' => '0424-1112233'])->json('data.rider.id');
        expect(AgencyRider::find($ana)->flag)->toBeNull();

        Sanctum::actingAs($this->dueno);
        $this->getJson('/api/custody/riders/overview')->assertOk()
            ->assertJsonPath('data.dubious.0.name', 'Pedro')->assertJsonPath('data.dubious.0.agency', 'Rapidito')
            ->assertJsonPath('data.dubious.0.flag', 'El mismo teléfono está en Veloz como Pedrito.')
            ->assertJsonPath('data.list.quiet_until', '22/12');
        $this->postJson("/api/custody/riders/{$id}/reviewed")->assertOk();
        expect($this->getJson('/api/custody/riders/overview')->json('data.dubious'))->toBe([]);
    });

    it('pasada la primera semana, el dudoso le llega al dueño con la campanita (y a nadie más)', function () {
        Carbon::setTestNow('2026-12-22 10:30:00');
        AgencyRider::create(['agency_id' => 11, 'name' => 'Pedro', 'phone' => '0414-1234567', 'phone_key' => '4141234567']);
        Sanctum::actingAs($this->agencia);
        $this->postJson('/api/custody/riders', ['name' => 'Pedro', 'phone' => '+584141234567'])->assertOk();

        Notification::assertSentTo($this->dueno, RiderNoticeNotification::class,
            fn ($n) => str_contains($n->toArray($this->dueno)['message'], 'Rapidito agregó a Pedro (0414-1234567): El mismo teléfono está en Veloz.'));
        Notification::assertNotSentTo($this->agencia, RiderNoticeNotification::class);
    });

    it('cambiar el teléfono por el de un motorizado de otra agencia también lo marca', function () {
        Carbon::setTestNow('2026-12-23 09:00:00');
        AgencyRider::create(['agency_id' => 11, 'name' => 'Pedro', 'phone' => '0414-1234567', 'phone_key' => '4141234567']);
        Sanctum::actingAs($this->agencia);
        $id = $this->postJson('/api/custody/riders', ['name' => 'Juan', 'phone' => '0424-2223344'])->json('data.rider.id');
        expect(AgencyRider::find($id)->flag)->toBeNull();

        $this->putJson("/api/custody/riders/{$id}", ['name' => 'Juan', 'phone' => '04141234567'])->assertOk();
        expect(AgencyRider::find($id)->flag)->toBe('El mismo teléfono está en Veloz como Pedro.');
        Notification::assertSentTo($this->dueno, RiderNoticeNotification::class);
    });

    it('la agencia no ve los motorizados de otra agencia ni la lista del dueño', function () {
        Sanctum::actingAs($this->agencia);
        $this->getJson('/api/custody/riders/overview')->assertForbidden();
        $this->postJson('/api/custody/riders/brake', ['on' => true])->assertForbidden();
        Sanctum::actingAs($this->dueno);
        $this->postJson('/api/custody/riders', ['name' => 'Pedro', 'phone' => '0414-1234567'])->assertForbidden(); // la lista es de la agencia
    });
});

it('sin la migración de la S6 (el código llega antes), todo sigue como en la .224', function () {
    foreach (['agency_rider_events', 'agency_agreements', 'agency_riders'] as $table) {
        Schema::drop($table);
    }
    Sanctum::actingAs($this->agencia);
    $order = s6Pedido();

    s6Sale($this, $order, 'Asignado a repartidor', ['rider_name' => 'Pedro'])->assertOk();
    expect($order->fresh()->rider_name)->toBe('Pedro');
    $this->getJson('/api/custody/riders')->assertOk()->assertJsonPath('data.names', ['Pedro'])->assertJsonPath('data.phone_required', false);
});
