<?php

use App\Models\AgencyRider;
use App\Models\CustodyCase;
use App\Models\Order;
use App\Models\Setting;
use App\Notifications\RiderNoticeNotification;
use App\Services\Agencies\RiderBrakes;
use App\Services\Calendar\Rules\ReminderRules;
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
    return $test->putJson("/api/orders/{$order->id}/status", ['status' => $status, 'rider_id' => $riderId, 'rider_ui' => 's6']);
}

it('con una pieza vencida, el motorizado no lleva un pedido nuevo: el cuadro dice qué tiene y cómo se destraba; otro sí sale', function () {
    $pieza = s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id, 'late_at' => '2026-12-28 19:00:00']);
    $label = '#' . ltrim((string) Order::find($pieza->order_id)->name, '#');
    Sanctum::actingAs($this->agencia);
    $order = s7Pedido();

    $res = s7Sale($this, $order, $this->pedro->id)->assertStatus(422)->assertJson(['rider_name_required' => true]);
    expect($res->json('rider_blocked.message'))->toBe("Pedro tiene 1 pieza sin devolver desde el 28/12 ({$label}). Hasta que vuelva, no puede llevar pedidos nuevos.")
        ->and($res->json('rider_blocked.how'))->toContain('Se destraba cuando la pieza llegue a tu bodega (tócala en «Por recibir») o cuando el dueño decida.')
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

it('el freno sigue al teléfono: el mismo motorizado en otra agencia tampoco sale, sin enseñarle a esa agencia lo de la otra', function () {
    $pieza = s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id, 'late_at' => '2026-12-28 19:00:00']);
    $label = ltrim((string) Order::find($pieza->order_id)->name, '#');
    $pedrito = AgencyRider::create(['agency_id' => 11, 'name' => 'Pedrito', 'phone' => '+58 414 1234567', 'phone_key' => '4141234567']);
    PedidosBase::stock(11, 50, 5);
    Sanctum::actingAs($this->otra);
    $order = PedidosBase::pedidoEn('Asignar a agencia', ['agency_id' => 11]);
    PedidosBase::linea($order, 50);

    // Revisión de la S7 (fidelidad 2, trampa 4, regresiones 2): ni el pedido, ni la fecha, ni la agencia, ni «tu bodega»
    $res = s7Sale($this, $order, $pedrito->id)->assertStatus(422);
    expect($res->json('rider_blocked.short'))->toBe('Tiene que resolver algo con el dueño')
        ->and($res->json('rider_blocked.message'))->toBe('Pedrito tiene algo pendiente que tiene que resolver con el dueño. Por ahora no puede llevar pedidos nuevos.')
        ->and($res->json('rider_blocked.how'))->toBe('Elige a otro motorizado o pide permiso al dueño para que salga hoy.')
        ->and($res->json('rider_blocked.can_ask'))->toBeTrue();
    $todo = json_encode([$res->json(), $this->getJson('/api/custody/riders')->json()], JSON_UNESCAPED_UNICODE);
    foreach ([$label, 'Rapidito', '28/12', 'bodega', 'Por recibir', 'teléfono'] as $dato) {
        expect($todo)->not->toContain($dato);
    }

    // El dueño ve todo, con la agencia del pedido
    Sanctum::actingAs($this->dueno);
    $over = collect($this->getJson('/api/custody/riders/overview')->json('data.riders'))->firstWhere('name', 'Pedrito');
    expect($over['reasons'][0]['text'])->toBe("Pedrito tiene 1 pieza sin devolver desde el 28/12 (#{$label} de Rapidito).");
});

it('lo suyo y lo de otra agencia juntos: la agencia ve lo suyo con su pedido y lo otro sin detalles', function () {
    s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id, 'status' => 'missing', 'no_reason' => 'lost_street', 'answered_at' => '2026-12-20 12:00:00']);
    $pedrito = AgencyRider::create(['agency_id' => 11, 'name' => 'Pedrito', 'phone' => '0414-1234567', 'phone_key' => '4141234567']);
    $suya = PedidosBase::pedidoEn('Cancelado', ['agency_id' => 11, 'name' => '#81818']);
    CustodyCase::create(['kind' => 'return', 'order_id' => $suya->id, 'warehouse_id' => 2, 'agency_id' => 11, 'product_id' => 50, 'quantity' => 1, 'status' => 'lost',
        'decision' => 'lost', 'no_reason' => 'lost_street', 'answered_at' => '2026-12-22 12:00:00', 'rider_name' => 'Pedrito', 'agency_rider_id' => $pedrito->id]);
    PedidosBase::stock(11, 50, 5);
    Sanctum::actingAs($this->otra);
    $order = PedidosBase::pedidoEn('Asignar a agencia', ['agency_id' => 11]);
    PedidosBase::linea($order, 50);

    // Una pérdida en cada agencia: dos en 30 días, frena; a Veloz solo se le dice «algo pendiente»
    $res = s7Sale($this, $order, $pedrito->id)->assertStatus(422);
    expect($res->json('rider_blocked.message'))->toBe('Pedrito tiene algo pendiente que tiene que resolver con el dueño. Por ahora no puede llevar pedidos nuevos.')
        ->and($res->json('rider_blocked.message'))->not->toContain('81818');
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

// Cierre de la .231 (con la P1S2, S2: «la dañada sí volvió»): la pieza que la agencia dio por perdida y después llegó dañada
// (el dueño la confirmó por la agencia) no cuenta como pérdida en la calle
it('la que llegó dañada no cuenta como pérdida en la calle: con una sola pérdida de verdad, sale', function () {
    (require database_path('migrations/2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases.php'))->up();
    Sanctum::actingAs($this->agencia);
    s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id, 'status' => 'missing', 'no_reason' => 'lost_street', 'answered_at' => '2026-12-20 12:00:00']);
    $danada = s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id, 'status' => 'missing', 'no_reason' => 'lost_street',
        'answered_at' => '2026-12-22 12:00:00', 'confirmed_at' => '2026-12-23 09:00:00', 'quantity_damaged' => 1]);
    $danada->forceFill(['damaged_at' => '2026-12-23 09:00:00'])->save();

    s7Sale($this, s7Pedido(), $this->pedro->id)->assertOk();

    // Si no hubiera llegado (sin damaged_at), serían dos pérdidas en 30 días y frenaría
    $danada->forceFill(['damaged_at' => null])->save();
    s7Sale($this, s7Pedido(), $this->pedro->id)->assertStatus(422)->assertJsonPath('rider_blocked.short', '2 perdidas en la calle');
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
    it('lo que la agencia te pasó («La tiene el cliente») y espera tu decisión más de 48 horas deja de frenar, y te avisa una sola vez', function () {
        // La agencia respondió el 26/12 a las 19:00: deja de frenar el 28/12 a las 19:00
        s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id, 'no_reason' => 'client_has', 'answered_at' => '2026-12-26 19:00:00',
            'late_at' => '2026-12-27 19:00:00']);
        Sanctum::actingAs($this->agencia);
        s7Sale($this, s7Pedido(), $this->pedro->id)->assertOk();

        expect(app(RiderBrakes::class)->tick())->toBe(1)->and(app(RiderBrakes::class)->tick())->toBe(0);
        Notification::assertSentToTimes($this->dueno, RiderNoticeNotification::class, 1);

        // «Esperar» cuenta desde que te vuelve a preguntar
        DB::table('custody_cases')->update(['decision' => 'wait', 'wait_until' => '2026-12-28 12:00:00']);
        s7Sale($this, s7Pedido(), $this->pedro->id)->assertStatus(422);
    });

    it('lo vencido que el motorizado tiene (sin respuesta o con el plazo extra vencido) NO deja de frenar: hasta que llegue o decidas (fidelidad 1)', function () {
        // Vencida el 26/12 a las 19:00 y nunca volvió
        $pieza = s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id, 'late_at' => '2026-12-26 19:00:00']);
        Sanctum::actingAs($this->agencia);
        s7Sale($this, s7Pedido(), $this->pedro->id)->assertStatus(422);
        // «El motorizado todavía la tiene», con el plazo extra vencido: igual
        $pieza->update(['no_reason' => 'rider_has', 'answered_at' => '2026-12-26 08:00:00']);
        s7Sale($this, s7Pedido(), $this->pedro->id)->assertStatus(422);
        expect(app(RiderBrakes::class)->tick())->toBe(0);
        Notification::assertNothingSent();

        // Lo que «Falta» (el pedido volvió a salir sin la suya) tampoco
        $pieza->update(['status' => 'reclaimed', 'owed_state' => 'missing', 'owed_qty' => 1, 'owed_missing_at' => '2026-12-25 10:00:00']);
        s7Sale($this, s7Pedido(), $this->pedro->id)->assertStatus(422);

        // Decides «Descontar»: se destraba
        $pieza->update(['owed_state' => 'closed']);
        s7Sale($this, s7Pedido(), $this->pedro->id)->assertOk();
    });

    it('el día que se enciende el freno, todas las piezas que ya no frenan llegan en una sola campanita (fidelidad 7, regresiones 3)', function () {
        foreach (range(1, 6) as $i) {
            s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id, 'no_reason' => 'client_has', 'answered_at' => '2026-12-2' . $i . ' 10:00:00']);
        }

        expect(app(RiderBrakes::class)->tick())->toBe(6)->and(app(RiderBrakes::class)->tick())->toBe(0);
        Notification::assertSentToTimes($this->dueno, RiderNoticeNotification::class, 1);
        Notification::assertSentTo($this->dueno, RiderNoticeNotification::class,
            fn ($n) => $n->toArray($this->dueno)['title'] === '6 piezas ya no frenan a su motorizado' && str_contains($n->toArray($this->dueno)['message'], ' y 1 más.'));
        expect(DB::table('agency_rider_events')->where('kind', 'lapsed')->count())->toBe(6);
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

describe('lo que intenta esquivar el freno', function () {
    it('no se quita a un motorizado frenado, y quitado antes y agregado con otro teléfono sigue frenado y es dudoso (fidelidad 3, trampa 2)', function () {
        foreach (['2026-12-20 12:00:00', '2026-12-22 12:00:00'] as $at) {
            s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id, 'status' => 'lost', 'decision' => 'lost', 'no_reason' => 'lost_street', 'answered_at' => $at]);
        }
        Sanctum::actingAs($this->agencia);
        $this->deleteJson("/api/custody/riders/{$this->pedro->id}")->assertStatus(422)
            ->assertJsonPath('message', 'Todavía no puedes quitar a Pedro de tu lista: 2 perdidas en la calle.');

        // Si ya estaba quitado (la segunda pérdida llegó después), volver a agregarlo con otro teléfono no lo esquiva
        $this->pedro->update(['removed_at' => now()->subDay()]);
        $res = $this->postJson('/api/custody/riders', ['name' => 'Pedro', 'phone' => '0412-9999998'])->assertOk();
        $nuevo = AgencyRider::find($res->json('data.rider.id'));
        expect($nuevo->id)->not->toBe($this->pedro->id)
            ->and($nuevo->flag)->toContain('Lo quitó con el teléfono 0414-1234567 y lo volvió a agregar con otro, con algo pendiente (2 perdidas en la calle)');
        s7Sale($this, s7Pedido(), $nuevo->id)->assertStatus(422)->assertJsonPath('rider_blocked.short', '2 perdidas en la calle');
    });

    it('cambiar el teléfono no le borra el freno que sigue al teléfono de otra agencia, y queda como dudoso (trampa 3)', function () {
        s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id]);
        $pedrito = AgencyRider::create(['agency_id' => 11, 'name' => 'Pedrito', 'phone' => '0414-1234567', 'phone_key' => '4141234567']);
        PedidosBase::stock(11, 50, 5);
        Sanctum::actingAs($this->otra);
        $this->putJson("/api/custody/riders/{$pedrito->id}", ['name' => 'Pedrito', 'phone' => '0416-5550000'])->assertOk();
        expect($pedrito->fresh()->flag)->toContain('Cambió el teléfono que también estaba en Rapidito')
            ->and($pedrito->fresh()->flag)->toContain('mientras tiene algo pendiente');

        $order = PedidosBase::pedidoEn('Asignar a agencia', ['agency_id' => 11]);
        PedidosBase::linea($order, 50);
        s7Sale($this, $order, $pedrito->id)->assertStatus(422);
    });

    it('un pedido que se anotó otro día con el motorizado no se salta el freno al pasar a «En ruta» (trampa 6, regresiones 4)', function () {
        s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id]);
        Sanctum::actingAs($this->agencia);
        $viejo = s7Pedido('Asignado a repartidor', ['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id, 'rider_at' => '2026-12-24 10:00:00']);
        s7Sale($this, $viejo, $this->pedro->id, 'En ruta')->assertStatus(422)->assertJsonPath('rider_blocked.short', '1 pieza sin devolver');

        // La re-entrega de una novedad que salió con él otro día (cambio de ubicación) es una salida nueva
        $novedad = s7Pedido('Novedad Solucionada', ['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id, 'rider_at' => '2026-12-26 10:00:00',
            'novedad_type' => 'Cambio de ubicación']);
        s7Sale($this, $novedad, $this->pedro->id, 'En ruta')->assertStatus(422)->assertJsonPath('rider_blocked.short', '1 pieza sin devolver');
        // Con otro motorizado, salen
        s7Sale($this, $viejo->fresh(), $this->juan->id, 'En ruta')->assertOk();
        s7Sale($this, $novedad->fresh(), $this->juan->id, 'En ruta')->assertOk();
    });

    it('los nombres de antes de la S6 frenados también cuentan para el dudoso; agregar a ese mismo con su teléfono no es dudoso y ya puede pedir permiso (trampa 9)', function () {
        s7Pieza(['rider_name' => 'Carlos']); // de antes de la lista, solo el nombre
        s7Pedido('Entregado', ['rider_name' => 'Carlos', 'rider_at' => now()->subDays(3)]);
        Sanctum::actingAs($this->agencia);
        $carlos = collect($this->getJson('/api/custody/riders')->json('data.riders'))->firstWhere('name', 'Carlos');
        expect($carlos['needs_phone'])->toBeTrue()->and($carlos['brake']['blocked'])->toBeTrue();

        $pablo = $this->postJson('/api/custody/riders', ['name' => 'Pablo', 'phone' => '0416-5550001'])->json('data.rider.id');
        expect(AgencyRider::find($pablo)->flag)->toBe('Lo agregó mientras Carlos está frenado.');

        $id = $this->postJson('/api/custody/riders', ['name' => 'Carlos', 'phone' => '0416-5550002'])->json('data.rider.id');
        expect(AgencyRider::find($id)->flag)->toBeNull();
        $nuevo = collect($this->getJson('/api/custody/riders')->json('data.riders'))->firstWhere('name', 'Carlos');
        expect($nuevo['id'])->toBe($id)->and($nuevo['brake']['blocked'])->toBeTrue()->and($nuevo['brake']['can_ask'])->toBeTrue();
    });
});

it('el motivo del dueño para «Dejar salir hoy» no le llega a la agencia (fidelidad 6, trampa 5)', function () {
    s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id]);
    Sanctum::actingAs($this->dueno);
    $this->postJson("/api/custody/riders/{$this->pedro->id}/pass", ['reason' => 'Sospecho de la agencia, pero hoy lo dejo'])->assertOk();
    expect(collect($this->getJson('/api/custody/riders/overview')->json('data.riders'))->firstWhere('name', 'Pedro')['pass']['reason'])
        ->toBe('Sospecho de la agencia, pero hoy lo dejo');

    Sanctum::actingAs($this->agencia);
    $pedro = collect($this->getJson('/api/custody/riders')->json('data.riders'))->firstWhere('name', 'Pedro');
    expect(array_keys($pedro['brake']['pass']))->toBe(['at'])
        ->and(json_encode($this->getJson('/api/custody/riders')->json(), JSON_UNESCAPED_UNICODE))->not->toContain('Sospecho');
});

it('«Pedir permiso» sale en «Tu día» › «Seguridad del inventario» hasta que lo decides (fidelidad 5)', function () {
    s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id]);
    $today = now()->toDateString();
    expect(ReminderRules::occurrence('inventory_security', $today, $today, ['rider_permits' => RiderBrakes::forDay()])['hidden'] ?? false)->toBeTrue();

    Sanctum::actingAs($this->agencia);
    $this->postJson("/api/custody/riders/{$this->pedro->id}/ask", ['reason' => 'Es el único que conoce la zona'])->assertOk();
    $o = ReminderRules::occurrence('inventory_security', $today, $today, ['rider_permits' => RiderBrakes::forDay(), 'inventory_security' => ['count' => 0, 'items' => []]]);
    expect($o['title'])->toBe('Seguridad del inventario: 1 por decidir')
        ->and($o['lines'][0])->toBe(['label' => 'Pedro · Rapidito', 'value' => 'Pide permiso', 'note' => '«Es el único que conoce la zona» · 1 pieza sin devolver'])
        ->and($o['actions'])->toBe([['label' => 'Ver los permisos', 'link' => '/piezas-en-la-calle']]);

    Sanctum::actingAs($this->dueno);
    $this->postJson("/api/custody/riders/{$this->pedro->id}/pass", ['reason' => 'Hoy sí'])->assertOk();
    expect(RiderBrakes::forDay()['count'])->toBe(0);
});

it('un motorizado nuevo en una agencia que tiene a otro frenado es dudoso', function () {
    s7Pieza(['rider_name' => 'Pedro', 'agency_rider_id' => $this->pedro->id]);
    Sanctum::actingAs($this->agencia);
    $id = $this->postJson('/api/custody/riders', ['name' => 'Pablo', 'phone' => '0416-5550000'])->assertOk()->json('data.rider.id');

    expect(AgencyRider::find($id)->flag)->toBe('Lo agregó mientras Pedro está frenado.');
});
