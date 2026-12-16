<?php

use App\Models\CustodyCase;
use App\Models\Order;
use App\Models\Setting;
use App\Services\Inventory\CustodyCases;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PedidosBase;

// .224 «Lo que el motorizado no ha devuelto» (dueño, 14/12/2026, aprobado con el motorizado OBLIGATORIO para la agencia: «debe
// ser algo muy utilizable, muy fácil de entender, muy visible, que el motorizado no ha devuelto»): la agencia dice qué
// motorizado lleva cada pedido al pasarlo a «Asignado a repartidor» o a «En ruta». Sin nombre no sale; Admin y Gerente
// pueden dejarlo vacío. El nombre queda en el pedido y en la carrera. En la base en memoria (no toca la base local).

const SIN_MOTORIZADO_224 = 'Elige el motorizado que lleva el pedido.';

beforeEach(function () {
    PedidosBase::esquema();
    PedidosBase::fingir();
    $this->agencia = PedidosBase::rol('Agencia', 'Rapidito', 10);
    PedidosBase::stock(10, 50, 20);
});

function sale224($test, Order $order, string $status, ?string $rider = null)
{
    return $test->putJson("/api/orders/{$order->id}/status", ['status' => $status] + ($rider !== null ? ['rider_name' => $rider] : []));
}

/** Un pedido de la agencia 10 en ese estado, con una pieza del producto 50 (hay stock). */
function pedido224(string $estado, array $extra = []): Order
{
    $order = PedidosBase::pedidoEn($estado, $extra + ['agency_id' => 10]);
    PedidosBase::linea($order, 50);

    return $order;
}

describe('la agencia no lo saca sin el motorizado', function () {
    it('a «Asignado a repartidor» y a «En ruta» pide el nombre; con él, sale y queda limpio en el pedido', function () {
        Sanctum::actingAs($this->agencia);
        $order = pedido224('Asignar a agencia');

        sale224($this, $order, 'Asignado a repartidor')->assertStatus(422)->assertJson(['message' => SIN_MOTORIZADO_224, 'rider_name_required' => true]);
        sale224($this, $order, 'Asignado a repartidor', "   \t ")->assertStatus(422)->assertJson(['message' => SIN_MOTORIZADO_224]);
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Asignar a agencia'))->and($order->fresh()->rider_name)->toBeNull();

        sale224($this, $order, 'Asignado a repartidor', '  pedro   pérez ')->assertOk();
        $fresh = $order->fresh();
        expect($fresh->status_id)->toBe(PedidosBase::estado('Asignado a repartidor'))
            ->and($fresh->rider_name)->toBe('Pedro Pérez')->and($fresh->rider_at)->not->toBeNull();

        // De «Asignado a repartidor» a «En ruta» también lo pide (el panel lo trae ya puesto)
        sale224($this, $order, 'En ruta')->assertStatus(422)->assertJson(['message' => SIN_MOTORIZADO_224]);
        expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Asignado a repartidor'));
        sale224($this, $order, 'En ruta', 'Luis')->assertOk();
        expect($order->fresh()->rider_name)->toBe('Luis')->and($order->fresh()->status_id)->toBe(PedidosBase::estado('En ruta'));
    });

    it('de «Novedad Solucionada» a «En ruta» también; los otros frenos van antes', function () {
        Sanctum::actingAs($this->agencia);
        $noAtendio = pedido224('Novedad Solucionada', ['novedad_type' => 'Cliente no atendio']);
        sale224($this, $noAtendio, 'En ruta')->assertStatus(422)
            ->assertJson(['message' => '⛔ SOLO se puede volver a poner "En Ruta" si la novedad fue por "Cambio de ubicación".']);

        $ubicacion = pedido224('Novedad Solucionada', ['novedad_type' => 'Cambio de ubicacion']);
        sale224($this, $ubicacion, 'En ruta')->assertStatus(422)->assertJson(['message' => SIN_MOTORIZADO_224]);
        sale224($this, $ubicacion, 'En ruta', 'María')->assertOk();
        expect($ubicacion->fresh()->rider_name)->toBe('María');

        // A «Novedades» no hace falta
        $enRuta = pedido224('En ruta');
        sale224($this, $enRuta, 'Novedades')->assertOk();
    });

    it('el mismo motorizado con otras mayúsculas o espacios es el mismo: se usa el nombre que ya existe', function () {
        Sanctum::actingAs($this->agencia);
        $a = pedido224('Asignar a agencia');
        $b = pedido224('Asignar a agencia');
        $c = pedido224('Asignar a agencia');
        sale224($this, $a, 'Asignado a repartidor', 'José Luis')->assertOk();
        sale224($this, $b, 'Asignado a repartidor', 'JOSÉ   LUIS')->assertOk();
        sale224($this, $c, 'Asignado a repartidor', 'josé luis')->assertOk();

        expect([$a->fresh()->rider_name, $b->fresh()->rider_name, $c->fresh()->rider_name])->toBe(['José Luis', 'José Luis', 'José Luis']);

        $d = pedido224('Asignar a agencia');
        sale224($this, $d, 'Asignado a repartidor', str_repeat('a', 61))->assertStatus(422)
            ->assertJson(['message' => 'El nombre del motorizado es muy largo (máximo 60 letras).']);
    });
});

it('revisión de la .224: un nombre de relleno no vale («x», «.», «123», «-», «Sin motorizado anotado»)', function () {
    Sanctum::actingAs($this->agencia);
    $order = pedido224('Asignar a agencia');

    foreach (['x', '.', '123', '-', ' ñ ', '1 2 3 4'] as $relleno) {
        sale224($this, $order, 'Asignado a repartidor', $relleno)->assertStatus(422)
            ->assertJson(['message' => 'Escribe el nombre del motorizado (al menos 2 letras).', 'rider_name_required' => true]);
    }
    sale224($this, $order, 'Asignado a repartidor', 'sin MOTORIZADO  anotado')->assertStatus(422)
        ->assertJson(['message' => 'Escribe el nombre del motorizado que lo lleva (no «Sin motorizado anotado»).', 'rider_name_required' => true]);
    expect($order->fresh()->status_id)->toBe(PedidosBase::estado('Asignar a agencia'))->and($order->fresh()->rider_name)->toBeNull();

    // Dos letras ya es un nombre (un apodo corto): «Jo», «Ñu 2»
    sale224($this, $order, 'Asignado a repartidor', 'Jo')->assertOk();
    expect($order->fresh()->rider_name)->toBe('Jo');
});

describe('Admin y Gerente', function () {
    it('pueden dejarlo vacío; si lo escriben, se guarda; de «Asignado» a «En ruta» sin nombre sigue el mismo', function () {
        Sanctum::actingAs(PedidosBase::rol('Admin'));
        $sinNombre = pedido224('Asignar a agencia', ['rider_name' => 'Viejo', 'rider_at' => now()->subDays(3)]);
        sale224($this, $sinNombre, 'Asignado a repartidor')->assertOk();
        expect($sinNombre->fresh()->rider_name)->toBeNull(); // una salida nueva sin nombre: no se sabe quién lo lleva

        $conNombre = pedido224('Asignar a agencia');
        sale224($this, $conNombre, 'Asignado a repartidor', 'luis')->assertOk();
        expect($conNombre->fresh()->rider_name)->toBe('Luis');

        Sanctum::actingAs(PedidosBase::rol('Gerente'));
        $sigue = pedido224('Asignado a repartidor', ['rider_name' => 'Pedro', 'rider_at' => now()->subHour()]);
        sale224($this, $sigue, 'En ruta')->assertOk();
        expect($sigue->fresh()->rider_name)->toBe('Pedro')->and($sigue->fresh()->status_id)->toBe(PedidosBase::estado('En ruta'));
    });
});

it('al asignar un repartidor de la lista, su nombre queda como el motorizado', function () {
    $repartidor = PedidosBase::rol('Repartidor', 'Carlos Ruiz');
    Sanctum::actingAs(PedidosBase::rol('Gerente')); // «Asignar Repartidor» es del Admin, el Gerente y el Master
    $order = pedido224('Asignar a agencia');

    $this->putJson("/api/orders/{$order->id}/assign-deliverer", ['deliverer_id' => $repartidor->id])->assertOk();

    expect($order->fresh()->rider_name)->toBe('Carlos Ruiz')->and($order->fresh()->status_id)->toBe(PedidosBase::estado('Asignado a repartidor'));
});

it('revisión de la .224: la agencia (y la vendedora) no pueden usar «Asignar Repartidor» para saltarse el flujo ni cambiar el motorizado', function () {
    $repartidor = PedidosBase::rol('Repartidor', 'Juan');
    $order = pedido224('En ruta', ['rider_name' => 'Pedro', 'rider_at' => now()->subHour()]);

    Sanctum::actingAs($this->agencia);
    $this->putJson("/api/orders/{$order->id}/assign-deliverer", ['deliverer_id' => $repartidor->id, 'rider_name' => 'Juan'])->assertForbidden();
    Sanctum::actingAs(PedidosBase::rol('Vendedor', 'Gigi'));
    $this->putJson("/api/orders/{$order->id}/assign-deliverer", ['deliverer_id' => $repartidor->id])->assertForbidden();

    expect($order->fresh()->status_id)->toBe(PedidosBase::estado('En ruta'))->and($order->fresh()->rider_name)->toBe('Pedro');
});

it('cada salida guarda su motorizado en la carrera de la agencia', function () {
    PedidosBase::fingir(true); // con los observers: la carrera nace al pasar a «En ruta» (AgencyTrips)
    Schema::create('earnings', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->unsignedBigInteger('user_id'), $t->string('role_type'),
        $t->decimal('amount_usd', 10, 2), $t->string('currency')->nullable(), $t->decimal('rate', 14, 4)->nullable(), $t->date('earning_date'), $t->timestamps()]);
    Sanctum::actingAs($this->agencia);
    $order = pedido224('Asignado a repartidor', ['rider_name' => 'Pedro', 'rider_at' => now()->subHour()]);

    sale224($this, $order, 'En ruta', 'pedro')->assertOk();

    $trip = DB::table('agency_trips')->where('order_id', $order->id)->sole();
    expect($trip->rider_name)->toBe('Pedro')->and((int) $trip->agency_id)->toBe(10);
});

it('revisión de la .224: el nombre del motorizado no viaja a n8n, pero el panel sí lo recibe', function () {
    PedidosBase::fingir(true); // con los observers: n8n (de mentira) recibe el cambio de estado
    Schema::create('earnings', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->unsignedBigInteger('user_id'), $t->string('role_type'),
        $t->decimal('amount_usd', 10, 2), $t->string('currency')->nullable(), $t->decimal('rate', 14, 4)->nullable(), $t->date('earning_date'), $t->timestamps()]);
    Sanctum::actingAs($this->agencia);
    $order = pedido224('Asignar a agencia');

    sale224($this, $order, 'Asignado a repartidor', 'Pedro')->assertOk()->assertJsonPath('order.rider_name', 'Pedro');

    // Lo que de verdad sale hacia n8n (el pedido convertido a JSON)
    $sent = fn ($req) => json_decode(json_encode($req->data()), true)['data'] ?? [];
    Http::assertSent(fn ($req) => $req->url() === PedidosBase::N8N && (int) ($sent($req)['id'] ?? 0) === $order->id
        && !array_key_exists('rider_name', $sent($req)) && !array_key_exists('rider_at', $sent($req)));
    Http::assertNotSent(fn ($req) => str_contains(json_encode($req->data()), 'Pedro'));
});

it('revisión de la .224: el historial del pedido dice el motorizado en palabras (no «rider_name» ni «rider_at»)', function () {
    PedidosBase::fingir(true);
    Schema::create('earnings', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->unsignedBigInteger('user_id'), $t->string('role_type'),
        $t->decimal('amount_usd', 10, 2), $t->string('currency')->nullable(), $t->decimal('rate', 14, 4)->nullable(), $t->date('earning_date'), $t->timestamps()]);
    Sanctum::actingAs($this->agencia);
    $order = pedido224('Asignar a agencia');

    sale224($this, $order, 'Asignado a repartidor', 'Pedro')->assertOk();
    sale224($this, $order, 'En ruta', 'Juan')->assertOk();

    $log = DB::table('order_activity_logs')->where('order_id', $order->id)->orderBy('id')->pluck('description')->implode(' | ');
    expect($log)->toContain("Anotó el motorizado: 'Pedro'")->toContain("Cambió el motorizado de 'Pedro' a 'Juan'")
        ->not->toContain('rider_name')->not->toContain('rider_at');
});

it('si el pedido pasa a otra agencia, su motorizado se borra (cada agencia ve solo sus nombres)', function () {
    PedidosBase::fingir(true);
    PedidosBase::rol('Agencia', 'Veloz', 11);
    $order = pedido224('Asignar a agencia', ['rider_name' => 'Pedro', 'rider_at' => now()->subHour()]);

    $order->update(['agency_id' => 11]);

    expect($order->fresh()->rider_name)->toBeNull()->and($order->fresh()->rider_at)->toBeNull();
});

it('revisión de la .224: si el pedido cuya pieza tiene Pedro vuelve a salir con María, Pedro la sigue debiendo y falta una pieza (con el flujo de verdad)', function () {
    PedidosBase::fingir(true); // con los observers: el stock, el caso «Por devolver» y la marca de lo que se debe
    Schema::create('earnings', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->unsignedBigInteger('user_id'), $t->string('role_type'),
        $t->decimal('amount_usd', 10, 2), $t->string('currency')->nullable(), $t->decimal('rate', 14, 4)->nullable(), $t->date('earning_date'), $t->timestamps()]);
    // «Por devolver» encendido (.218), con su tabla y sus columnas de la .224
    (require database_path('migrations/2026_12_05_210000_create_custody_cases_table.php'))->up();
    (require database_path('migrations/2026_12_14_154704_add_rider_name_to_orders_trips_and_custody.php'))->up();
    (require database_path('migrations/2026_12_14_171035_add_owed_to_custody_cases.php'))->up();
    (require database_path('migrations/2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases.php'))->up(); // P1S2: la «Falta» apartada y lo dañado con foto
    Setting::set(CustodyCases::SETTING_SWITCH, now()->subDay()->format('Y-m-d H:i:s'));
    $stock = fn () => (int) DB::table('inventories')->where('product_id', 50)->value('quantity');

    Sanctum::actingAs($this->agencia);
    $order = pedido224('Asignar a agencia');
    sale224($this, $order, 'Asignado a repartidor', 'Pedro')->assertOk();
    sale224($this, $order, 'En ruta', 'Pedro')->assertOk();
    expect($stock())->toBe(19);

    // El cliente no atiende y la vendedora lo pasa a «Llamado 1»: la pieza queda «Por devolver» a nombre de Pedro
    $this->travel(2)->hours();
    $order->refresh()->update(['status_id' => PedidosBase::estado('Llamado 1')]);
    $case = CustodyCase::where('order_id', $order->id)->sole();
    expect($case->rider_name)->toBe('Pedro')->and($case->status)->toBe('pending');

    // Al día siguiente se vuelve a mandar sin que la agencia confirmara la pieza: el pedido la usa otra vez (el stock, como antes)
    $this->travel(1)->days();
    $order->refresh()->update(['status_id' => PedidosBase::estado('Asignar a agencia')]);
    expect($case->fresh()->owed_state)->toBe('open')->and($stock())->toBe(19);

    // La agencia lo saca con María: María lleva otra pieza del estante y Pedro todavía tiene la suya
    sale224($this, $order->fresh(), 'Asignado a repartidor', 'María')->assertOk();
    expect($case->fresh())->owed_state->toBe('missing')->owed_rider->toBe('María')
        ->and($stock())->toBe(19); // el stock no cambia (en el estante hay una menos de las que cuenta el sistema)

    $pedro = collect($this->getJson('/api/custody/rider-bar')->assertOk()->json('data.owed.riders'))->firstWhere('rider', 'Pedro');
    expect($pedro['items'][0])->toMatchArray(['owed' => true, 'status' => 'owed_missing', 'signal_label' => 'Falta'])
        ->and($pedro['items'][0]['question'])->toContain('la tiene Pedro: ¿ya te la trajo?');
});

it('revisión de la .224: si la agencia lo asigna a Pedro y lo saca «En ruta» con María, Pedro sigue debiendo la suya (con el flujo de verdad)', function () {
    PedidosBase::fingir(true);
    Schema::create('earnings', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->unsignedBigInteger('user_id'), $t->string('role_type'),
        $t->decimal('amount_usd', 10, 2), $t->string('currency')->nullable(), $t->decimal('rate', 14, 4)->nullable(), $t->date('earning_date'), $t->timestamps()]);
    (require database_path('migrations/2026_12_05_210000_create_custody_cases_table.php'))->up();
    (require database_path('migrations/2026_12_14_154704_add_rider_name_to_orders_trips_and_custody.php'))->up();
    (require database_path('migrations/2026_12_14_171035_add_owed_to_custody_cases.php'))->up();
    (require database_path('migrations/2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases.php'))->up(); // P1S2: la «Falta» apartada y lo dañado con foto
    Setting::set(CustodyCases::SETTING_SWITCH, now()->subDay()->format('Y-m-d H:i:s'));

    Sanctum::actingAs($this->agencia);
    $order = pedido224('Asignar a agencia');
    sale224($this, $order, 'Asignado a repartidor', 'Pedro')->assertOk();
    sale224($this, $order, 'En ruta', 'Pedro')->assertOk();
    $this->travel(2)->hours();
    $order->refresh()->update(['status_id' => PedidosBase::estado('Llamado 1')]);
    $this->travel(1)->days();
    $order->refresh()->update(['status_id' => PedidosBase::estado('Asignar a agencia')]);
    $case = CustodyCase::where('order_id', $order->id)->sole();
    expect($case->owed_state)->toBe('open');

    // La asigna a Pedro y cinco minutos después la saca «En ruta» con María. S1 (inventario-4, con el «sí» del dueño del
    // 15/12/2026): la pieza ya estaba vencida (volvió ayer y nadie la confirmó), así que con Pedro tampoco se quita sola
    // (antes se quitaba): sigue preguntando «¿ya te la trajo?»
    $this->travel(10)->minutes();
    sale224($this, $order->fresh(), 'Asignado a repartidor', 'Pedro')->assertOk();
    expect($case->fresh()->owed_state)->toBe('open');
    $this->travel(5)->minutes();
    sale224($this, $order->fresh(), 'En ruta', 'María')->assertOk();
    expect($case->fresh())->owed_state->toBe('missing')->owed_rider->toBe('María');

    $pedro = collect($this->getJson('/api/custody/rider-bar')->assertOk()->json('data.owed.riders'))->firstWhere('rider', 'Pedro');
    expect($pedro['items'][0])->toMatchArray(['owed' => true, 'status' => 'owed_missing', 'signal_label' => 'Falta']);
});

describe('la lista de motorizados de la agencia', function () {
    beforeEach(function () {
        PedidosBase::rol('Agencia', 'Veloz', 11);
        pedido224('En ruta', ['rider_name' => 'Pedro', 'rider_at' => now()->subHour()]);
        pedido224('Entregado', ['rider_name' => 'María', 'rider_at' => now()->subDays(2)]);
        pedido224('Entregado', ['rider_name' => 'Viejo', 'rider_at' => now()->subDays(100)]); // hace más de 90 días
        PedidosBase::pedidoEn('En ruta', ['agency_id' => 11, 'rider_name' => 'Intruso', 'rider_at' => now()->subMinutes(5)]);
        DB::table('agency_trips')->insert([
            ['order_id' => 1, 'agency_id' => 10, 'rider_name' => 'José', 'trip_date' => now()->toDateString(), 'created_at' => now()->subMinutes(30)],
            ['order_id' => 2, 'agency_id' => 10, 'rider_name' => 'pedro', 'trip_date' => now()->subDays(5)->toDateString(), 'created_at' => now()->subDays(5)],
            ['order_id' => 3, 'agency_id' => 11, 'rider_name' => 'Otro', 'trip_date' => now()->toDateString(), 'created_at' => now()],
        ]);
    });

    it('la agencia ve solo los suyos, de los últimos 90 días, el más reciente primero y sin repetir', function () {
        Sanctum::actingAs($this->agencia);

        $this->getJson('/api/custody/riders')->assertOk()->assertJsonPath('data.names', ['José', 'Pedro', 'María']);
        $this->getJson('/api/custody/riders?agency_id=11')->assertOk()->assertJsonPath('data.names', ['José', 'Pedro', 'María']);

        // Con el pedido, el motorizado que ya tiene (el panel lo trae puesto al pasar a «En ruta»); el de otra agencia, no
        $mio = pedido224('Asignado a repartidor', ['rider_name' => 'José', 'rider_at' => now()->subMinutes(40)]);
        $ajeno = PedidosBase::pedidoEn('Asignado a repartidor', ['agency_id' => 11, 'rider_name' => 'Intruso']);
        $this->getJson("/api/custody/riders?order_id={$mio->id}")->assertJsonPath('data.current', 'José');
        $this->getJson("/api/custody/riders?order_id={$ajeno->id}")->assertJsonPath('data.current', null)->assertJsonPath('data.agency_id', 10);
    });

    it('revisión de la .224: el motorizado viene puesto solo si el pedido está hoy en «Asignado a repartidor» (no el de una salida vieja)', function () {
        Sanctum::actingAs($this->agencia);
        // Pedro lo llevó ayer, el pedido volvió y hoy está otra vez en «Asignar a agencia» (o en «Novedad Solucionada»)
        $vuelto = pedido224('Asignar a agencia', ['rider_name' => 'Pedro', 'rider_at' => now()->subDay()]);
        $solucionada = pedido224('Novedad Solucionada', ['rider_name' => 'Pedro', 'rider_at' => now()->subDay(), 'novedad_type' => 'Cambio de ubicacion']);
        $this->getJson("/api/custody/riders?order_id={$vuelto->id}")->assertOk()->assertJsonPath('data.current', null)
            ->assertJsonPath('data.names', ['José', 'Pedro', 'María']);
        $this->getJson("/api/custody/riders?order_id={$solucionada->id}")->assertOk()->assertJsonPath('data.current', null);
    });

    it('el Gerente la ve por agencia; la vendedora no', function () {
        Sanctum::actingAs(PedidosBase::rol('Gerente'));
        $this->getJson('/api/custody/riders?agency_id=11')->assertOk()->assertJsonPath('data.names', ['Otro', 'Intruso']);
        $this->getJson('/api/custody/riders')->assertOk()->assertJsonPath('data.names', []);

        Sanctum::actingAs(PedidosBase::rol('Vendedor', 'Gigi'));
        $this->getJson('/api/custody/riders?agency_id=10')->assertForbidden();
    });
});

it('revisión en pantalla: al cambiar el estado, la respuesta a la agencia no trae la ficha de la vendedora', function () {
    PedidosBase::rol('Vendedor', 'Valentina', 31);
    $order = pedido224('Asignar a agencia', ['agent_id' => 31]);

    Sanctum::actingAs($this->agencia);
    $res = sale224($this, $order, 'Asignado a repartidor', 'Pedro')->assertOk();

    expect($res->json('order.agent'))->toBeNull()
        ->and($res->getContent())->not->toContain('Valentina')
        ->and($res->getContent())->not->toContain('valentina.');
});
