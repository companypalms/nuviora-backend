<?php

use App\Models\CustodyCase;
use App\Models\Order;
use App\Models\Setting;
use App\Services\Inventory\CustodyCases;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// S1 «Las novedades también se confirman», punto 4 (dueño, 15/12/2026, con la opción recomendada): «Volver a salir otro día
// pide confirmar primero». Si el pedido volvió de la calle y nadie tocó «Llegó», antes de «Asignado a repartidor» o «En ruta»
// la agencia responde «¿Está aquí la Wake Easy del #55600?»: «Sí, está aquí» la confirma; «No ha vuelto» le pasa al dueño la
// pieza que no volvió y el pedido sale igual. Con el flujo de verdad (el controlador y los observers), en la base en memoria.

beforeEach(function () {
    PedidosBase::esquema();
    PedidosBase::fingir(true); // con los observers: el stock, la carrera y el caso «Por confirmar»
    Schema::create('earnings', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->unsignedBigInteger('user_id'), $t->string('role_type'),
        $t->decimal('amount_usd', 10, 2), $t->string('currency')->nullable(), $t->decimal('rate', 14, 4)->nullable(), $t->date('earning_date'), $t->timestamps()]);
    (require database_path('migrations/2026_12_05_210000_create_custody_cases_table.php'))->up();
    (require database_path('migrations/2026_12_14_154704_add_rider_name_to_orders_trips_and_custody.php'))->up();
    (require database_path('migrations/2026_12_14_171035_add_owed_to_custody_cases.php'))->up();
    (require database_path('migrations/2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases.php'))->up(); // P1S2: la «Falta» apartada y lo dañado con foto
    Setting::set(CustodyCases::SETTING_SWITCH, now()->subDay()->format('Y-m-d H:i:s'));
    $this->agencia = PedidosBase::rol('Agencia', 'Rapidito', 10);
    PedidosBase::stock(10, 50, 20);
});

function s1Estado($test, Order $order, string $status, array $extra = [])
{
    return $test->putJson("/api/orders/{$order->id}/status", ['status' => $status] + $extra);
}

/** Un pedido de la agencia que salió con Pedro, volvió como novedad y la vendedora lo reprogramó; al día siguiente está otra vez en «Asignar a agencia». */
function s1Vuelto($test): Order
{
    Sanctum::actingAs($test->agencia);
    $order = PedidosBase::pedidoEn('Asignar a agencia', ['agency_id' => 10]);
    PedidosBase::linea($order, 50);
    s1Estado($test, $order, 'Asignado a repartidor', ['rider_name' => 'Pedro'])->assertOk();
    s1Estado($test, $order->fresh(), 'En ruta', ['rider_name' => 'Pedro'])->assertOk();
    $test->travel(2)->hours();
    s1Estado($test, $order->fresh(), 'Novedades', ['novedad_type' => 'No atendió', 'novedad_description' => 'no contestó'])->assertOk();
    $order->refresh()->update(['status_id' => PedidosBase::estado('Programado para otro dia')]);
    $test->travel(1)->days();
    $order->refresh()->update(['status_id' => PedidosBase::estado('Asignar a agencia')]);

    return $order->fresh();
}

function s1Stock50(): int
{
    return (int) DB::table('inventories')->where('product_id', 50)->value('quantity');
}

it('la novedad abre «Por confirmar» (la pieza sigue apartada) y, otro día, la agencia no lo saca sin responder si la pieza está', function () {
    $order = s1Vuelto($this);
    $case = CustodyCase::where('order_id', $order->id)->sole();
    expect($case->kind)->toBe('street_hold')->and($case->rider_name)->toBe('Pedro')->and(s1Stock50())->toBe(19);

    Sanctum::actingAs($this->agencia);
    $res = s1Estado($this, $order, 'Asignado a repartidor', ['rider_name' => 'Pedro'])->assertStatus(422)
        ->assertJson(['street_hold_required' => true, 'message' => "Antes de salir: ¿está aquí la Producto 50 del {$order->number_label}?"]);
    expect($res->json('pieces.0'))->toMatchArray(['case_id' => $case->id, 'rider' => 'Pedro', 'product' => 'Producto 50', 'quantity' => 1])
        ->and($order->fresh()->status_id)->toBe(PedidosBase::estado('Asignar a agencia'));

    // Una respuesta que no es de las dos, tampoco
    s1Estado($this, $order, 'Asignado a repartidor', ['rider_name' => 'Pedro', 'street_hold_answer' => 'quizás'])->assertStatus(422)
        ->assertJson(['street_hold_required' => true]);

    // «Sí, está aquí»: la confirma y el pedido sale con ella
    s1Estado($this, $order, 'Asignado a repartidor', ['rider_name' => 'Pedro', 'street_hold_answer' => 'here'])->assertOk();
    expect($case->fresh()->status)->toBe('returned')->and((int) $case->fresh()->confirmed_by)->toBe($this->agencia->id)
        ->and(collect($case->fresh()->events)->pluck('text')->implode(' | '))->toContain('Sí, está aquí')
        ->and($order->fresh()->status_id)->toBe(PedidosBase::estado('Asignado a repartidor'))
        ->and(s1Stock50())->toBe(19);

    // Ya confirmada: «En ruta» no vuelve a preguntar
    s1Estado($this, $order->fresh(), 'En ruta', ['rider_name' => 'Pedro'])->assertOk();
});

it('«No ha vuelto»: el pedido sale con María y la pieza de Pedro le llega al dueño como «Falta» (P1S2: apartada del estante)', function () {
    $order = s1Vuelto($this);
    $case = CustodyCase::where('order_id', $order->id)->sole();

    Sanctum::actingAs($this->agencia);
    s1Estado($this, $order, 'Asignado a repartidor', ['rider_name' => 'María', 'street_hold_answer' => 'not_back'])->assertOk();
    expect($case->fresh())->status->toBe('reclaimed')->owed_state->toBe('missing')->owed_rider->toBe('María')
        ->and($order->fresh()->status_id)->toBe(PedidosBase::estado('Asignado a repartidor'))
        ->and(s1Stock50())->toBe(19)
        ->and((int) DB::table('inventories')->where('product_id', 50)->value('defective_stock'))->toBe(1); // P1S2: la que falta se aparta (no se vende)

    $pedro = collect($this->getJson('/api/custody/rider-bar')->assertOk()->json('data.owed.riders'))->firstWhere('rider', 'Pedro');
    expect($pedro['items'][0])->toMatchArray(['owed' => true, 'status' => 'owed_missing', 'signal_label' => 'Falta']);
    expect(app(CustodyCases::class)->owedMissing()->pluck('id')->all())->toBe([$case->id]);
});

it('el Gerente lo saca sin responder (no se le pregunta): la pieza sigue preguntando «¿ya te la trajo?» y no se da por vuelta sola', function () {
    $order = s1Vuelto($this);
    $case = CustodyCase::where('order_id', $order->id)->sole();

    Sanctum::actingAs(PedidosBase::rol('Gerente'));
    s1Estado($this, $order, 'Asignado a repartidor', ['rider_name' => 'Pedro'])->assertOk();
    expect($case->fresh())->status->toBe('reclaimed')->owed_state->toBe('open');
});

it('«Postponer Orden» de un pedido que salió también abre «Por confirmar»', function () {
    Sanctum::actingAs($this->agencia);
    $order = PedidosBase::pedidoEn('Asignar a agencia', ['agency_id' => 10]);
    PedidosBase::linea($order, 50);
    s1Estado($this, $order, 'Asignado a repartidor', ['rider_name' => 'Pedro'])->assertOk();
    s1Estado($this, $order->fresh(), 'En ruta', ['rider_name' => 'Pedro'])->assertOk();

    Sanctum::actingAs(PedidosBase::rol('Admin'));
    $this->postJson("/api/orders/{$order->id}/postpone", ['scheduled_for' => now()->addDay()->format('Y-m-d H:i:s'), 'reason' => 'el cliente pidió mañana'])->assertOk();

    $case = CustodyCase::where('order_id', $order->id)->sole();
    expect($case->kind)->toBe('street_hold')->and($case->why)->toBe('Volvió de la calle como «Programado para otro dia»')->and(s1Stock50())->toBe(19);
});

// Revisión de la S1 (15/12/2026): lo que encontraron los revisores, con el flujo de verdad
it('A3 (pedidos-4, decidido el 14/12): la agencia no puede «Postponer Orden»; marca «Novedades»', function () {
    Sanctum::actingAs($this->agencia);
    $order = PedidosBase::pedidoEn('Asignar a agencia', ['agency_id' => 10]);
    PedidosBase::linea($order, 50);
    $this->postJson("/api/orders/{$order->id}/postpone", ['scheduled_for' => now()->addDay()->format('Y-m-d H:i:s'), 'reason' => 'mañana'])
        ->assertForbidden()->assertJson(['message' => 'La agencia no pospone pedidos: si no se pudo entregar, márcalo en «Novedades».']);
    expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Asignar a agencia'))
        ->and(DB::table('order_postponements')->count())->toBe(0);
});

it('B3: si el pedido no llega a guardarse, la respuesta «No ha vuelto» no queda anotada', function () {
    $order = s1Vuelto($this);
    $case = CustodyCase::where('order_id', $order->id)->sole();
    Order::updating(function () {
        throw new RuntimeException('falla al guardar');
    });

    Sanctum::actingAs($this->agencia);
    s1Estado($this, $order, 'Asignado a repartidor', ['rider_name' => 'María', 'street_hold_answer' => 'not_back'])->assertStatus(500);
    expect($case->fresh())->status->toBe('pending')->owed_state->toBeNull();
});

it('m2: sin otra pieza en el estante, «No ha vuelto» no se acepta (el pedido sale cuando el motorizado la traiga)', function () {
    DB::table('inventories')->where('product_id', 50)->update(['quantity' => 1]);
    $order = s1Vuelto($this);
    $case = CustodyCase::where('order_id', $order->id)->sole();

    Sanctum::actingAs($this->agencia);
    $res = s1Estado($this, $order, 'Asignado a repartidor', ['rider_name' => 'Pedro'])->assertStatus(422)->assertJson(['street_hold_required' => true, 'not_back' => false]);
    expect($res->json('pieces.0.other_on_shelf'))->toBeFalse();
    s1Estado($this, $order, 'Asignado a repartidor', ['rider_name' => 'Pedro', 'street_hold_answer' => 'not_back'])->assertStatus(422)
        ->assertJsonMissing(['street_hold_required' => true])
        ->assertJson(['message' => 'No hay otra Producto 50 en el estante: el pedido sale cuando el motorizado traiga la suya. Cuando llegue, responde «Sí, está aquí».']);
    expect($case->fresh()->status)->toBe('pending')->and($order->fresh()->status_id)->toBe(PedidosBase::estado('Asignar a agencia'));
});

it('regresiones 7: el mismo día con Pedro sale sin preguntas y se quita sola; si en esa misma salida la sacan con María, falta', function () {
    \Illuminate\Support\Carbon::setTestNow('2026-12-15 10:00:00');
    Sanctum::actingAs($this->agencia);
    $order = PedidosBase::pedidoEn('Asignar a agencia', ['agency_id' => 10]);
    PedidosBase::linea($order, 50);
    s1Estado($this, $order, 'Asignado a repartidor', ['rider_name' => 'Pedro'])->assertOk();
    s1Estado($this, $order->fresh(), 'En ruta', ['rider_name' => 'Pedro'])->assertOk();
    $this->travel(1)->hours();
    s1Estado($this, $order->fresh(), 'Novedades', ['novedad_type' => 'No atendió', 'novedad_description' => 'no contestó'])->assertOk();
    $case = CustodyCase::where('order_id', $order->id)->sole();
    $order->refresh()->update(['status_id' => PedidosBase::estado('Asignar a agencia')]);

    $this->travel(10)->minutes();
    s1Estado($this, $order->fresh(), 'Asignado a repartidor', ['rider_name' => 'Pedro'])->assertOk(); // la misma pieza: sin preguntas
    expect($case->fresh())->owed_state->toBe('closed')->owed_closed_how->toBe('same_rider');

    $this->travel(5)->minutes();
    s1Estado($this, $order->fresh(), 'En ruta', ['rider_name' => 'María'])->assertOk();
    expect($case->fresh())->owed_state->toBe('missing')->owed_rider->toBe('María');
    \Illuminate\Support\Carbon::setTestNow();
});
