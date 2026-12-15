<?php

use App\Models\AgencyRider;
use App\Models\CustodyCase;
use App\Models\Order;
use App\Models\Setting;
use App\Notifications\RiderNoticeNotification;
use App\Services\Agencies\RiderBrakes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// S7 «Sin devolver, no sale» (dueño, 15/12/2026, aprobado con las recomendadas de las preguntas 13 y 14): un motorizado (por
// su teléfono) con una pieza vencida sin devolver, una venta no reportada cobrada en 30 días o una SEGUNDA pérdida en la calle
// en 30 días no lleva pedidos nuevos. La primera pérdida no frena. El freno nace con su fecha, dos semanas después de publicar,
// y el dueño lo enciende antes o lo apaga; deja salir hoy con un motivo, y lo que espera su decisión más de 48 horas deja de
// frenar. Con el flujo de verdad (el controlador y los observers), en la base en memoria.

beforeEach(function () {
    Carbon::setTestNow('2026-12-29 10:00:00'); // martes
    PedidosBase::esquema();
    PedidosBase::fingir(true);
    Schema::create('earnings', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->unsignedBigInteger('user_id'), $t->string('role_type'),
        $t->decimal('amount_usd', 10, 2), $t->string('currency')->nullable(), $t->decimal('rate', 14, 4)->nullable(), $t->date('earning_date'), $t->timestamps()]);
    (require database_path('migrations/2026_12_05_210000_create_custody_cases_table.php'))->up();
    (require database_path('migrations/2026_12_14_154704_add_rider_name_to_orders_trips_and_custody.php'))->up();
    (require database_path('migrations/2026_12_14_171035_add_owed_to_custody_cases.php'))->up();
    (require database_path('migrations/2026_12_15_090445_s7_agency_riders_brake_and_agreement.php'))->up();
    Setting::set(RiderBrakes::SETTING, '2026-12-29 09:00:00'); // ya llegó su fecha
    $this->agencia = PedidosBase::rol('Agencia', 'Rapidito', 10);
    $this->otra = PedidosBase::rol('Agencia', 'Veloz', 11);
    $this->dueno = PedidosBase::rol('Admin', 'Dueño', 1);
    PedidosBase::stock(10, 50, 20);
    $this->pedro = AgencyRider::create(['agency_id' => 10, 'name' => 'Pedro', 'phone' => '0414-1234567', 'phone_key' => '4141234567']);
    $this->juan = AgencyRider::create(['agency_id' => 10, 'name' => 'Juan', 'phone' => '0424-7654321', 'phone_key' => '4247654321']);
});

afterEach(fn () => Carbon::setTestNow());

function s7Pedido(string $estado = 'Asignar a agencia', array $extra = []): Order
{
    $order = PedidosBase::pedidoEn($estado, $extra + ['agency_id' => 10]);
    PedidosBase::linea($order, 50);

    return $order;
}

/** Una pieza de un pedido de la agencia que el motorizado tenía (vencida, perdida…), directo en la base. */
function s7Pieza(array $extra): CustodyCase
{
    $order = s7Pedido('Cancelado', ['name' => '#' . random_int(10000, 99999)]);

    return CustodyCase::create($extra + ['kind' => 'return', 'order_id' => $order->id, 'warehouse_id' => 1, 'agency_id' => 10, 'product_id' => 50,
        'quantity' => 1, 'status' => 'late', 'left_at' => now()->subDays(2), 'due_at' => now()->subDays(2), 'late_at' => now()->subHours(20)]);
}

function s7Sale($test, Order $order, int $riderId, string $status = 'Asignado a repartidor')
{
    return $test->putJson("/api/orders/{$order->id}/status", ['status' => $status, 'rider_id' => $riderId]);
}

it('con una pieza vencida, el motorizado no lleva un pedido nuevo: el cuadro dice qué tiene y cómo se destraba; otro sí sale', function () {
    $pieza = s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id, 'late_at' => '2026-12-28 19:00:00']);
    $label = '#' . ltrim((string) Order::find($pieza->order_id)->name, '#');
    Sanctum::actingAs($this->agencia);
    $order = s7Pedido();

    $res = s7Sale($this, $order, $this->pedro->id)->assertStatus(422)->assertJson(['rider_name_required' => true]);
    expect($res->json('rider_blocked.message'))->toBe("Pedro tiene 1 pieza sin devolver desde el 28/12 ({$label}). Hasta que vuelva, no puede llevar pedidos nuevos.")
        ->and($res->json('rider_blocked.how'))->toContain('Se destraba solo cuando la pieza llegue a tu bodega')
        ->and($res->json('rider_blocked.can_ask'))->toBeTrue()
        ->and($order->fresh()->status_id)->toBe(PedidosBase::estado('Asignar a agencia'));

    // El cuadro ya lo dice antes de elegirlo
    $riders = collect($this->getJson('/api/custody/riders')->json('data.riders'))->keyBy('name');
    expect($riders['Pedro']['brake'])->toMatchArray(['blocked' => true, 'short' => '1 pieza sin devolver'])
        ->and($riders['Juan']['brake'])->toBeNull();

    s7Sale($this, $order, $this->juan->id)->assertOk(); // la entrega no se frena: sale con Juan

    // Cuando la pieza llega, Pedro vuelve a salir
    $pieza->update(['status' => 'returned', 'quantity_back' => 1]);
    s7Sale($this, s7Pedido(), $this->pedro->id)->assertOk();
});

it('el freno sigue al teléfono: el mismo motorizado en otra agencia tampoco sale', function () {
    s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id]);
    $pedrito = AgencyRider::create(['agency_id' => 11, 'name' => 'Pedrito', 'phone' => '+58 414 1234567', 'phone_key' => '4141234567']);
    PedidosBase::stock(11, 50, 5);
    Sanctum::actingAs($this->otra);
    $order = PedidosBase::pedidoEn('Asignar a agencia', ['agency_id' => 11]);
    PedidosBase::linea($order, 50);

    s7Sale($this, $order, $pedrito->id)->assertStatus(422)->assertJsonPath('rider_blocked.short', '1 pieza sin devolver');
});

it('las piezas de antes de la S6 (solo el nombre) también frenan, y el nombre corregido no lo esquiva', function () {
    s7Pieza(['rider_name' => 'Pedro']); // de antes de la lista: sin agency_rider_id
    Sanctum::actingAs($this->agencia);
    $this->putJson("/api/custody/riders/{$this->pedro->id}", ['name' => 'Pedro Pérez', 'phone' => '0414-1234567'])->assertOk();

    s7Sale($this, s7Pedido(), $this->pedro->id)->assertStatus(422)->assertJsonPath('rider_blocked.short', '1 pieza sin devolver');
});

it('la primera pérdida en la calle no frena; la segunda en 30 días sí, hasta que la primera de las dos cumpla 30 días', function () {
    Sanctum::actingAs($this->agencia);
    s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id, 'status' => 'missing', 'no_reason' => 'lost_street', 'answered_at' => '2026-12-10 12:00:00']);
    s7Sale($this, s7Pedido(), $this->pedro->id)->assertOk();

    $otra = s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id, 'status' => 'lost', 'decision' => 'lost', 'no_reason' => 'lost_street',
        'answered_at' => '2026-12-20 12:00:00']);
    $res = s7Sale($this, s7Pedido(), $this->pedro->id)->assertStatus(422);
    expect($res->json('rider_blocked.message'))->toStartWith('Pedro perdió 2 piezas en la calle en 30 días')
        ->toEndWith('Hasta el 09/01 no puede llevar pedidos nuevos.');

    // Si una «apareció», ya no es una pérdida
    $otra->update(['status' => 'found', 'decision' => 'found']);
    s7Sale($this, s7Pedido(), $this->pedro->id)->assertOk();

    // Pasados los 30 días de la primera, dos pérdidas viejas no frenan
    $otra->update(['status' => 'lost', 'decision' => 'lost']);
    Carbon::setTestNow('2027-01-09 12:01:00'); // la del 10/12 a las 12:00 cumplió 30 días
    s7Sale($this, s7Pedido(), $this->pedro->id)->assertOk();
});

it('una venta no reportada cobrada en 30 días frena (sin decir cómo se comprobó); la S5 sin publicar no rompe nada', function () {
    Sanctum::actingAs($this->agencia);
    s7Sale($this, s7Pedido(), $this->pedro->id)->assertOk(); // sin la tabla de la S5

    Schema::create('delivery_checks', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('agency_id')->nullable(),
        $t->string('rider_name', 80)->nullable(), $t->string('decision', 16)->nullable(), $t->timestamp('decided_at')->nullable(), $t->timestamps()]);
    $vendido = s7Pedido('Cancelado', ['name' => '#55529']);
    DB::table('delivery_checks')->insert(['order_id' => $vendido->id, 'agency_id' => 10, 'rider_name' => 'Pedro', 'decision' => 'charge', 'decided_at' => '2026-12-20 10:00:00']);

    $res = s7Sale($this, s7Pedido(), $this->pedro->id)->assertStatus(422);
    expect($res->json('rider_blocked.message'))->toBe('Pedro tiene un pedido que se comprobó entregado sin reportarlo (#55529, 20/12). Hasta el 19/01 no puede llevar pedidos nuevos.')
        ->not->toContain('cliente')->not->toContain('$');

    // Un cobro deshecho (o de hace más de 30 días) ya no frena
    DB::table('delivery_checks')->update(['decision' => null]);
    s7Sale($this, s7Pedido(), $this->pedro->id)->assertOk();
});

it('con el freno todavía en su fecha, nada se frena: el cuadro avisa lo que pasará desde ese día', function () {
    Setting::set(RiderBrakes::SETTING, '2027-01-05 10:00:00');
    s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id, 'late_at' => '2026-12-28 19:00:00']);
    Sanctum::actingAs($this->agencia);

    $pedro = collect($this->getJson('/api/custody/riders')->json('data.riders'))->firstWhere('name', 'Pedro');
    expect($pedro['brake']['blocked'])->toBeFalse()
        ->and($pedro['brake']['warning'])->toEndWith('Desde el 05/01, mientras tenga eso, no podrá llevar pedidos nuevos.');
    s7Sale($this, s7Pedido(), $this->pedro->id)->assertOk();
});

it('el mismo pedido que ya lleva sigue (de «Asignado a repartidor» a «En ruta»), y la pieza de ese mismo pedido no lo frena', function () {
    Sanctum::actingAs($this->agencia);
    $order = s7Pedido();
    s7Sale($this, $order, $this->pedro->id)->assertOk();
    s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id]); // vence otra pieza mientras tanto

    s7Sale($this, $order->fresh(), $this->pedro->id, 'En ruta')->assertOk();

    // La pieza «Por confirmar» vencida de un pedido reprogramado no lo frena para volver a sacar ese mismo pedido
    DB::table('custody_cases')->delete();
    $vuelto = s7Pedido('Asignar a agencia', ['name' => '#777']);
    CustodyCase::create(['kind' => 'street_hold', 'order_id' => $vuelto->id, 'warehouse_id' => 1, 'agency_id' => 10, 'product_id' => 50, 'quantity' => 1,
        'status' => 'late', 'late_at' => now()->subHours(3), 'rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id]);
    $res = s7Sale($this, $vuelto, $this->pedro->id);
    expect($res->json('rider_blocked'))->toBeNull();
    // …pero para un pedido nuevo, sí
    s7Sale($this, s7Pedido(), $this->pedro->id)->assertStatus(422);
});

it('solo frena a la agencia: el Admin saca el pedido con el mismo motorizado', function () {
    s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id]);
    Sanctum::actingAs($this->dueno);

    s7Sale($this, s7Pedido(), $this->pedro->id)->assertOk();
});

describe('el permiso: «Pedir permiso» de la agencia y «Dejar salir hoy» del dueño', function () {
    it('la agencia pide permiso con un motivo (le llega al dueño, una vez al día); el dueño lo deja salir hoy y mañana vuelve a frenar', function () {
        s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id]);
        Sanctum::actingAs($this->agencia);
        $this->postJson("/api/custody/riders/{$this->pedro->id}/ask", ['reason' => ''])->assertStatus(422)->assertJsonPath('message', 'Escribe por qué lo necesitas hoy.');
        $this->postJson("/api/custody/riders/{$this->pedro->id}/ask", ['reason' => 'Es el único que conoce la zona'])->assertOk();
        $this->postJson("/api/custody/riders/{$this->pedro->id}/ask", ['reason' => 'Otra vez'])->assertStatus(422)
            ->assertJsonPath('message', 'Ya pediste permiso hoy. El dueño lo está revisando.');
        $this->postJson("/api/custody/riders/{$this->juan->id}/ask", ['reason' => 'Por si acaso'])->assertStatus(422)
            ->assertJsonPath('message', 'Juan puede salir: no hace falta pedir permiso.');
        Notification::assertSentTo($this->dueno, RiderNoticeNotification::class,
            fn ($n) => str_contains($n->toArray($this->dueno)['message'], 'Rapidito pide que Pedro salga hoy: «Es el único que conoce la zona». 1 pieza sin devolver.'));

        Sanctum::actingAs($this->dueno);
        $over = $this->getJson('/api/custody/riders/overview')->assertOk()->json('data');
        expect($over['riders'][0])->toMatchArray(['name' => 'Pedro', 'phone' => '0414-1234567', 'agency' => 'Rapidito', 'blocked' => true])
            ->and($over['riders'][0]['asked'])->toMatchArray(['reason' => 'Es el único que conoce la zona', 'answered' => false]);
        $this->postJson("/api/custody/riders/{$this->pedro->id}/pass", ['reason' => ''])->assertStatus(422);
        $this->postJson("/api/custody/riders/{$this->pedro->id}/pass", ['reason' => 'Hablé con la agencia: la trae mañana'])->assertOk();
        Notification::assertSentTo($this->agencia, RiderNoticeNotification::class, fn ($n) => str_contains($n->toArray($this->agencia)['message'], 'El dueño dejó salir hoy a Pedro.'));

        Sanctum::actingAs($this->agencia);
        s7Sale($this, s7Pedido(), $this->pedro->id)->assertOk();
        expect(collect($this->getJson('/api/custody/riders')->json('data.riders'))->firstWhere('name', 'Pedro')['brake'])
            ->toMatchArray(['blocked' => false, 'short' => '1 pieza sin devolver'])->pass->not->toBeNull();

        Carbon::setTestNow('2026-12-30 09:00:00');
        s7Sale($this, s7Pedido(), $this->pedro->id)->assertStatus(422);
    });
});

describe('tu demora no castiga a la agencia', function () {
    it('la pieza que espera tu decisión más de 48 horas deja de frenar, y te avisa una sola vez', function () {
        // Venció el 26/12: te llega el 27/12 a las 0:00; deja de frenar el 29/12 a las 0:00
        s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id, 'late_at' => '2026-12-26 19:00:00']);
        Sanctum::actingAs($this->agencia);
        s7Sale($this, s7Pedido(), $this->pedro->id)->assertOk();

        expect(app(RiderBrakes::class)->tick())->toBe(1)->and(app(RiderBrakes::class)->tick())->toBe(0);
        Notification::assertSentToTimes($this->dueno, RiderNoticeNotification::class, 1);

        // «Esperar» cuenta desde que te vuelve a preguntar
        DB::table('custody_cases')->update(['decision' => 'wait', 'wait_until' => '2026-12-28 12:00:00']);
        s7Sale($this, s7Pedido(), $this->pedro->id)->assertStatus(422);
    });

    it('con el freno apagado no avisa nada', function () {
        Setting::set(RiderBrakes::SETTING, '');
        s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id, 'late_at' => '2026-12-20 19:00:00']);

        expect(app(RiderBrakes::class)->tick())->toBe(0);
        Notification::assertNothingSent();
    });
});

it('el dueño enciende ya el freno o lo apaga (queda en la auditoría); nadie más puede', function () {
    Schema::create('inventory_audit_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('action'), $t->string('entity_type'),
        $t->unsignedBigInteger('entity_id')->nullable(), $t->json('before')->nullable(), $t->json('after')->nullable(), $t->string('reason', 500)->nullable(), $t->timestamps()]);
    Setting::set(RiderBrakes::SETTING, '2027-01-05 10:00:00');
    Sanctum::actingAs($this->dueno);

    $this->postJson('/api/custody/riders/brake', ['on' => true])->assertOk()->assertJsonPath('data.on', true)->assertJsonPath('data.from', '2026-12-29 10:00:00');
    $this->postJson('/api/custody/riders/brake', ['on' => false])->assertOk()->assertJsonPath('data.on', false)->assertJsonPath('data.scheduled', false);
    expect(Setting::get(RiderBrakes::SETTING))->toBe('')
        ->and(DB::table('inventory_audit_logs')->pluck('action')->all())->toBe(['rider_brake_on', 'rider_brake_off']);

    // Apagado, una pieza vencida no frena
    s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id]);
    Sanctum::actingAs($this->agencia);
    s7Sale($this, s7Pedido(), $this->pedro->id)->assertOk();
    $this->postJson('/api/custody/riders/brake', ['on' => true])->assertForbidden();
    $this->postJson("/api/custody/riders/{$this->pedro->id}/pass", ['reason' => 'yo mismo'])->assertForbidden();
});

it('un motorizado nuevo en una agencia que tiene a otro frenado es dudoso', function () {
    s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id]);
    Sanctum::actingAs($this->agencia);
    $id = $this->postJson('/api/custody/riders', ['name' => 'Pablo', 'phone' => '0416-5550000'])->assertOk()->json('data.rider.id');

    expect(AgencyRider::find($id)->flag)->toBe('Lo agregó mientras Pedro está frenado.');
});
