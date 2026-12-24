<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\CustodyCase;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Notifications\CustodyReminderNotification;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\LedgerCheck;
use App\Services\Inventory\OrderStock;
use App\Services\Inventory\PuntoCero;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// S1 «Las novedades también se confirman» (dueño, 15/12/2026: «Primero quiero que hagamos todo lo que acabas de decir porque
// me parece excelente todo lo que falta por hacer. Entonces vamos a hacerlo ya»; motivo, 14/12: «algo muy visible de que si el
// cliente canceló o cambió de producto o X o Y, el producto que el motorizado tiene que regresar a la agencia y no le deja de
// aparecer el aviso a la agencia hasta que el motorizado regrese el producto»). Con las opciones recomendadas del estudio:
// - un pedido que salió y volvió como novedad o reprogramado abre «Por confirmar» en el momento, SIN mover la pieza;
// - una novedad sin marcar la salida («Asignar a agencia» → «Novedades») cuenta como salida («Nunca salió: está en el estante»);
// - el plazo se cuenta desde la salida; con menos de 2 horas para el cierre, 2 horas después de abrir el siguiente día;
// - una pieza vencida o perdida nunca se da por recuperada sola (inventario-4), y «volvió a salir sin confirmar» no es «a tiempo».
// En la base en memoria. PYP trabaja de lunes a sábado de 09:00 a 19:00.

beforeEach(function () {
    Carbon::setTestNow('2026-12-07 10:00:00'); // lunes
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('users', fn ($t) => [$t->id(), $t->string('names'), $t->string('email')->nullable(), $t->string('password')->default('x'),
        $t->unsignedBigInteger('role_id')->nullable(), $t->timestamp('deactivated_at')->nullable(),
        $t->time('agency_works_from')->nullable(), $t->time('agency_works_until')->nullable(), $t->json('agency_schedule')->nullable(),
        $t->boolean('is_lite_view')->default(false), $t->timestamps()]);
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title')->nullable(), $t->string('name')->nullable(), $t->string('showable_name')->nullable(),
        $t->decimal('price', 10, 2)->default(0), $t->timestamps()]);
    Schema::create('product_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('title'), $t->string('key'), $t->timestamps()]);
    Schema::create('warehouse_types', fn ($t) => [$t->id(), $t->string('code'), $t->timestamps()]);
    Schema::create('warehouses', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_type_id')->default(1), $t->unsignedBigInteger('user_id')->nullable(),
        $t->unsignedBigInteger('city_id')->nullable(), $t->string('code')->unique(), $t->string('name'), $t->boolean('is_active')->default(true), $t->boolean('is_main')->default(false), $t->timestamps()]);
    Schema::create('inventories', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('product_id'), $t->integer('quantity')->default(0),
        $t->integer('defective_stock')->default(0), $t->timestamps()]);
    Schema::create('inventory_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id'),
        $t->integer('quantity')->default(0), $t->integer('defective_stock')->default(0), $t->timestamps()]);
    Schema::create('inventory_movements', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id')->nullable(),
        $t->unsignedBigInteger('from_warehouse_id')->nullable(), $t->unsignedBigInteger('to_warehouse_id')->nullable(), $t->integer('quantity'), $t->string('size')->nullable(),
        $t->string('movement_type'), $t->string('status')->default('completed'), $t->string('reference_type')->nullable(), $t->unsignedBigInteger('reference_id')->nullable(),
        $t->unsignedBigInteger('user_id')->nullable(), $t->text('notes')->nullable(), $t->json('details')->nullable(), $t->string('reason')->nullable(),
        $t->unsignedBigInteger('trip_id')->nullable(), $t->timestamps()]);
    Schema::create('clients', fn ($t) => [$t->id(), $t->string('first_name')->nullable(), $t->timestamps()]);
    Schema::create('orders', fn ($t) => [$t->id(), $t->string('name')->nullable(), $t->unsignedBigInteger('status_id'), $t->unsignedBigInteger('client_id')->nullable(),
        $t->unsignedBigInteger('agent_id')->nullable(), $t->unsignedBigInteger('agency_id')->nullable(), $t->unsignedBigInteger('deliverer_id')->nullable(),
        $t->unsignedBigInteger('warehouse_id')->nullable(), $t->timestamp('prepaid_at')->nullable(), $t->boolean('is_return')->default(false),
        $t->boolean('is_exchange')->default(false), $t->timestamp('cancelled_at')->nullable(), $t->dateTime('scheduled_for')->nullable(), $t->timestamps()]);
    Schema::create('order_products', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id')->nullable(),
        $t->string('size')->nullable(), $t->integer('quantity')->default(1), $t->decimal('price', 10, 2)->default(0), $t->timestamps()]);
    Schema::create('order_tracking_comprehensive_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('from_status_id')->nullable(),
        $t->unsignedBigInteger('to_status_id'), $t->unsignedBigInteger('seller_id')->nullable(), $t->unsignedBigInteger('user_id')->nullable(),
        $t->boolean('was_unassigned')->default(false), $t->boolean('was_reassigned')->default(false), $t->unsignedBigInteger('previous_seller_id')->nullable(),
        $t->text('description')->nullable(), $t->timestamps()]);
    Schema::create('order_activity_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id')->nullable(),
        $t->string('actor_role')->nullable(), $t->string('action'), $t->text('description')->nullable(), $t->text('properties')->nullable(), $t->timestamps()]);
    Schema::create('logistics_orders', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('rider_id')->nullable(),
        $t->unsignedBigInteger('pickup_rider_id')->nullable(), $t->timestamp('departed_at')->nullable(), $t->string('status')->nullable(), $t->timestamps()]);
    Schema::create('notifications', fn ($t) => [$t->uuid('id')->primary(), $t->string('type'), $t->morphs('notifiable'), $t->text('data'), $t->timestamp('read_at')->nullable(), $t->timestamps()]);
    (require database_path('migrations/2026_12_05_210000_create_custody_cases_table.php'))->up();
    Schema::create('agency_weekly_closures', fn ($t) => [$t->id(), $t->unsignedBigInteger('agency_id'), $t->date('period_start'), $t->date('period_end'),
        $t->string('status', 24)->default('pendiente_archivo'), $t->decimal('final_approved_total', 12, 2)->nullable(), $t->timestamps()]);
    (require database_path('migrations/2026_12_05_235500_create_agency_charges.php'))->up();
    (require database_path('migrations/2026_12_14_154704_add_rider_name_to_orders_trips_and_custody.php'))->up();
    (require database_path('migrations/2026_12_14_171035_add_owed_to_custody_cases.php'))->up();
    (require database_path('migrations/2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases.php'))->up(); // P1S2: la «Falta» apartada y lo dañado con foto

    foreach (['Nuevo', 'Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Entregado', 'Cancelado', 'Rechazado', 'Programado para otro dia',
        'Reprogramado para hoy', 'Novedad Solucionada', 'Novedades', 'Programado para mas tarde', 'Llamado 1'] as $i => $name) {
        DB::table('statuses')->insert(['id' => $i + 1, 'description' => $name]);
    }
    DB::table('roles')->insert([['id' => 1, 'description' => 'Admin'], ['id' => 4, 'description' => 'Agencia']]);
    $week = json_encode(array_fill_keys(range(1, 6), ['09:00', '19:00']) + [7 => null]);
    DB::table('users')->insert([
        ['id' => 1, 'names' => 'Dueño', 'email' => 'a@x', 'role_id' => 1, 'agency_schedule' => null],
        ['id' => 4, 'names' => 'PYP', 'email' => 'p@x', 'role_id' => 4, 'agency_schedule' => $week],
        ['id' => 5, 'names' => 'Dalgo', 'email' => 'd@x', 'role_id' => 4, 'agency_schedule' => $week],
    ]);
    DB::table('warehouse_types')->insert([['id' => 1, 'code' => 'MAIN'], ['id' => 2, 'code' => 'AGENCY'], ['id' => 3, 'code' => 'TRANSIT']]);
    DB::table('warehouses')->insert([
        ['id' => 1, 'warehouse_type_id' => 1, 'code' => 'MAIN-001', 'name' => 'Almacén Principal', 'is_main' => true, 'user_id' => null, 'city_id' => null],
        ['id' => 2, 'warehouse_type_id' => 2, 'code' => 'AG-PYP', 'name' => 'Bodega Agencia: PYP', 'is_main' => false, 'user_id' => 4, 'city_id' => 1],
        ['id' => 3, 'warehouse_type_id' => 2, 'code' => 'AG-DALGO', 'name' => 'Bodega Agencia: Dalgo', 'is_main' => false, 'user_id' => 5, 'city_id' => 2],
        ['id' => 9, 'warehouse_type_id' => 3, 'code' => Warehouse::TRANSIT_CODE, 'name' => 'En tránsito', 'is_main' => false, 'user_id' => null, 'city_id' => null],
    ]);
    (new ReflectionProperty(Warehouse::class, 'transitId'))->setValue(null, null);
    DB::table('products')->insert([['id' => 50, 'title' => 'Wake Easy', 'price' => 20], ['id' => 60, 'title' => 'Comprimax', 'price' => 30]]);
    DB::table('product_variants')->insert([['id' => 601, 'product_id' => 60, 'title' => 'S', 'key' => 's'], ['id' => 602, 'product_id' => 60, 'title' => 'M', 'key' => 'm']]);
    DB::table('clients')->insert(['id' => 9, 'first_name' => 'Ana']);
    DB::table('inventories')->insert([['warehouse_id' => 2, 'product_id' => 50, 'quantity' => 20], ['warehouse_id' => 2, 'product_id' => 60, 'quantity' => 10]]);
    DB::table('inventory_variants')->insert([['warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 601, 'quantity' => 5], ['warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 602, 'quantity' => 5]]);
    DB::table('inventory_movements')->insert([
        ['product_id' => 50, 'to_warehouse_id' => 2, 'quantity' => 20, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
        ['product_id' => 60, 'to_warehouse_id' => 2, 'quantity' => 10, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
    ]);
    // «Por devolver» encendido con su interruptor (.218), sin el punto cero: como en el sistema real desde el 15/12/2026
    Setting::set(PuntoCero::SETTING, '');
    Setting::set(CustodyCases::SETTING_SWITCH, now()->subDay()->format('Y-m-d H:i:s'));
    $this->withoutMiddleware(EnforceAgencyChatGate::class);
});

afterEach(fn () => Carbon::setTestNow());

/** Un pedido de PYP con sus líneas [[producto, talla]] que pasa por estos estados (el registro y el stock); $rider, el motorizado anotado. */
function s1Pedido(int $id, array $estados, ?string $rider = null, array $lineas = [[50, null]]): Order
{
    $st = DB::table('statuses')->pluck('id', 'description');
    DB::table('orders')->insert(['id' => $id, 'name' => "#{$id}", 'status_id' => $st['Nuevo'], 'agency_id' => 4, 'client_id' => 9,
        'rider_name' => $rider, 'rider_at' => $rider ? now() : null, 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
    foreach ($lineas as [$product, $variant]) {
        DB::table('order_products')->insert(['order_id' => $id, 'product_id' => $product, 'variant_id' => $variant, 'quantity' => 1]);
    }
    foreach ($estados as $estado) {
        s1Pasa($id, $estado);
    }

    return Order::find($id);
}

/** El pedido pasa a ese estado, como en el sistema: su historial (con el estado de antes) y su stock. */
function s1Pasa(int $id, string $estado): void
{
    $st = DB::table('statuses')->pluck('id', 'description');
    $from = (int) DB::table('orders')->where('id', $id)->value('status_id');
    DB::table('orders')->where('id', $id)->update(['status_id' => $st[$estado], 'updated_at' => now()]);
    DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $id, 'from_status_id' => $from, 'to_status_id' => $st[$estado], 'user_id' => 1,
        'created_at' => now(), 'updated_at' => now()]);
    app(OrderStock::class)->sync(Order::find($id));
}

/** Sale con ese motorizado anotado en esta salida. */
function s1Sale(int $id, string $estado, ?string $rider): void
{
    DB::table('orders')->where('id', $id)->update(['rider_name' => $rider, 'rider_at' => $rider !== null ? now() : null]);
    s1Pasa($id, $estado);
}

function s1Hora(string $at): void
{
    Carbon::setTestNow($at);
}

/** [total, en revisión] del producto en la bodega de PYP. */
function s1Stock(int $product = 50): array
{
    $inv = DB::table('inventories')->where('warehouse_id', 2)->where('product_id', $product)->first();

    return [(int) $inv->quantity, (int) $inv->defective_stock];
}

/** La pieza «Por confirmar» (o lo que sea ahora) del pedido. */
function s1Caso(int $order, int $product = 50): CustodyCase
{
    return CustodyCase::where('order_id', $order)->where('product_id', $product)->orderBy('id')->firstOrFail();
}

function s1Apartadas(int $order): int
{
    return (int) app(OrderStock::class)->held(Order::find($order))->sum('quantity');
}

function s1Barra($test, int $agencia = 4): array
{
    Sanctum::actingAs(User::find($agencia));

    return $test->getJson('/api/custody/rider-bar')->assertOk()->json('data');
}

describe('S1: las novedades y los reprogramados abren «Por confirmar» sin mover la pieza', function () {
    it('una novedad del pedido que salió abre «Por confirmar» en el momento; la pieza sigue apartada y «Llegó» solo anota quién y cuándo', function () {
        s1Pedido(1, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta'], 'Pedro');
        expect(s1Stock())->toBe([19, 0]);
        s1Hora('2026-12-07 14:00:00');
        s1Pasa(1, 'Novedades');

        $c = s1Caso(1);
        expect($c->kind)->toBe('street_hold')->and($c->status)->toBe('pending')->and($c->rider_name)->toBe('Pedro')
            ->and($c->why)->toBe('Volvió de la calle como «Novedades»')
            ->and($c->left_at->format('Y-m-d H:i'))->toBe('2026-12-07 10:00')
            ->and($c->due_at->format('Y-m-d H:i'))->toBe('2026-12-07 19:00')
            ->and(s1Stock())->toBe([19, 0])          // la pieza no se mueve: no está en revisión ni vuelve a la venta
            ->and(s1Apartadas(1))->toBe(1);           // el pedido la sigue apartando (no cae en «Sin Stock»)

        // En «Por recibir» de PYP, una tarjeta «Por confirmar» (sin montos)
        Sanctum::actingAs(User::find(4));
        $cards = $this->getJson('/api/custody/agency')->assertOk()->json('data');
        expect($cards)->toHaveCount(1)->and($cards[0])->toMatchArray(['order' => '#1', 'kind' => 'street_hold', 'why' => 'Volvió de la calle como «Novedades»'])
            ->and($cards[0]['pieces'][0])->toMatchArray(['kind' => 'street_hold', 'rider' => 'Pedro', 'never_left' => false])
            ->and($cards[0]['pieces'][0])->not->toHaveKeys(['value', 'sale_value', 'unit_cost']);

        // 16:00: el motorizado vuelve y la agencia toca «Llegó»
        s1Hora('2026-12-07 16:00:00');
        $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => $c->id, 'qty' => 1, 'condition' => 'good']]])->assertOk()
            ->assertJsonPath('message', 'Listo: la pieza está en la bodega, apartada para su pedido.');
        $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => $c->id, 'qty' => 1, 'condition' => 'bad']]])->assertStatus(422);
        $c->refresh();
        expect($c->status)->toBe('returned')->and((int) $c->confirmed_by)->toBe(4)->and($c->confirmed_at->format('H:i'))->toBe('16:00')
            ->and(s1Stock())->toBe([19, 0])->and(s1Apartadas(1))->toBe(1)
            ->and($this->getJson('/api/custody/agency')->json('data'))->toBe([]);

        // Dentro del minuto se deshace (sin tocar el stock)
        $this->postJson('/api/custody/undo', ['case_ids' => [$c->id]])->assertOk();
        expect(s1Caso(1)->status)->toBe('pending')->and(s1Stock())->toBe([19, 0]);
        expect(collect(app(LedgerCheck::class)->findings())->pluck('key')->all())->toBe([]);
    });

    it('también un «Programado para otro dia», un «Programado para mas tarde» y un «Reprogramado para hoy»; la novedad que nunca salió, no', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta', 'Programado para otro dia'], 'Pedro');
        s1Pedido(2, ['Asignar a agencia', 'En ruta', 'Programado para mas tarde'], 'María');
        s1Pedido(3, ['Asignar a agencia', 'En ruta', 'Reprogramado para hoy'], 'Luis');
        s1Pedido(4, ['Asignar a agencia', 'Programado para otro dia'], 'Pedro'); // nunca salió de la bodega

        expect([s1Caso(1)->why, s1Caso(2)->why, s1Caso(3)->why])
            ->toBe(['Volvió de la calle como «Programado para otro dia»', 'Volvió de la calle como «Programado para mas tarde»', 'Volvió de la calle como «Reprogramado para hoy»'])
            ->and(CustodyCase::where('order_id', 4)->exists())->toBeFalse()
            ->and(s1Stock())->toBe([16, 0])->and(s1Apartadas(1) + s1Apartadas(2) + s1Apartadas(3) + s1Apartadas(4))->toBe(4);

        // Una sola tarjeta por salida: pasar de «Novedades» a «Novedad Solucionada» y a «Programado» no abre otra
        s1Pasa(1, 'Novedades');
        s1Pasa(1, 'Novedad Solucionada');
        expect(CustodyCase::where('order_id', 1)->count())->toBe(1);
    });

    it('apagado «Por devolver», no abre nada (como hoy)', function () {
        Setting::set(CustodyCases::SETTING_SWITCH, '');
        s1Pedido(1, ['Asignar a agencia', 'En ruta', 'Novedades'], 'Pedro');
        expect(CustodyCase::count())->toBe(0)->and(s1Apartadas(1))->toBe(1);
    });

    it('una novedad sin marcar la salida («Asignar a agencia» → «Novedades») cuenta como salida; «Nunca salió: está en el estante» la cierra', function () {
        // El nombre del pedido es de una salida vieja: la pieza no se le carga a nadie («Sin motorizado anotado»)
        s1Pedido(1, ['Asignar a agencia', 'Novedades'], 'Pedro');
        $c = s1Caso(1);
        expect($c->kind)->toBe('street_hold')->and($c->rider_name)->toBeNull()
            ->and($c->why)->toBe('Pasó a «Novedades» sin marcar la salida')
            ->and(s1Stock())->toBe([19, 0]);

        Sanctum::actingAs(User::find(4));
        expect($this->getJson('/api/custody/agency')->json('data.0.pieces.0.never_left'))->toBeTrue();
        s1Hora('2026-12-07 10:30:00');
        $this->postJson('/api/custody/never-left', ['case_ids' => [$c->id]])->assertOk();
        expect(s1Caso(1)->status)->toBe('never_left')->and((int) s1Caso(1)->confirmed_by)->toBe(4)
            ->and(collect(s1Caso(1)->events)->last()['text'])->toContain('nunca salió');

        // La pieza está en el estante: si el pedido se cancela, vuelve directo a la venta (no queda «Por devolver»)
        s1Hora('2026-12-07 11:00:00');
        s1Pasa(1, 'Cancelado');
        expect(s1Stock())->toBe([20, 0])->and(CustodyCase::where('order_id', 1)->count())->toBe(1);
    });

    it('«Nunca salió» solo vale para la novedad sin salida marcada, solo la agencia de la pieza, y el dueño con un motivo', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta', 'Novedades'], 'Pedro');
        s1Pedido(2, ['Asignar a agencia', 'Novedades']);
        Sanctum::actingAs(User::find(4));
        $this->postJson('/api/custody/never-left', ['case_ids' => [s1Caso(1)->id]])->assertStatus(422);
        Sanctum::actingAs(User::find(5));
        $this->postJson('/api/custody/never-left', ['case_ids' => [s1Caso(2)->id]])->assertStatus(403);
        Sanctum::actingAs(User::find(1));
        $this->postJson('/api/custody/never-left', ['case_ids' => [s1Caso(2)->id]])->assertStatus(422);
        $this->postJson('/api/custody/never-left', ['case_ids' => [s1Caso(2)->id], 'note' => 'la agencia me llamó'])->assertOk();
        expect(s1Caso(1)->status)->toBe('pending')->and(s1Caso(2)->status)->toBe('never_left');
    });

    it('si el pedido se cancela con la pieza por confirmar, el mismo caso pasa a ser el «Por devolver» de hoy, con el plazo que ya tenía', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta'], 'Pedro');
        s1Hora('2026-12-07 14:00:00');
        s1Pasa(1, 'Novedades');
        $id = s1Caso(1)->id;

        s1Hora('2026-12-08 10:00:00'); // al día siguiente la vendedora lo cancela
        s1Pasa(1, 'Cancelado');
        $c = s1Caso(1);
        expect($c->id)->toBe($id)->and(CustodyCase::where('order_id', 1)->count())->toBe(1)
            ->and($c->kind)->toBe('return')->and($c->status)->toBe('pending')->and($c->why)->toBe('El pedido se canceló')
            ->and($c->due_at->format('Y-m-d H:i'))->toBe('2026-12-07 19:00')   // el plazo de antes: ya venció
            ->and($c->rider_name)->toBe('Pedro')
            ->and(s1Stock())->toBe([20, 1]);                                    // ahora sí: en revisión, no se vende
    });

    it('se cierra sola con «Entregado» (la re-entrega desde «Novedad Solucionada»)', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta', 'Novedades', 'Novedad Solucionada'], 'Pedro');
        s1Hora('2026-12-07 12:00:00');
        s1Pasa(1, 'Entregado');
        expect(s1Caso(1)->status)->toBe('delivered')->and(s1Stock())->toBe([19, 0])
            ->and(s1Barra($this)['owed']['pieces'])->toBe(0);
    });

    it('confirmada en la bodega, si después el pedido vuelve a salir y vuelve, abre otra tarjeta desde esa salida', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta', 'Novedades'], 'Pedro');
        s1Hora('2026-12-07 11:00:00');
        app(CustodyCases::class)->arrive(s1Caso(1), 1, false, 4);
        s1Pasa(1, 'Programado para otro dia');
        expect(CustodyCase::where('order_id', 1)->count())->toBe(1); // ya volvió: no abre otra

        s1Hora('2026-12-08 09:30:00');
        s1Pasa(1, 'Reprogramado para hoy');
        s1Pasa(1, 'Asignar a agencia');
        s1Sale(1, 'Asignado a repartidor', 'María');
        s1Hora('2026-12-08 12:00:00');
        s1Pasa(1, 'Novedades');
        $nuevo = CustodyCase::where('order_id', 1)->orderByDesc('id')->first();
        expect(CustodyCase::where('order_id', 1)->count())->toBe(2)->and($nuevo->rider_name)->toBe('María')
            ->and($nuevo->left_at->format('Y-m-d H:i'))->toBe('2026-12-08 09:30')
            ->and($nuevo->due_at->format('Y-m-d H:i'))->toBe('2026-12-08 19:00');
    });
});

describe('S1: el plazo se cuenta desde la salida', function () {
    it('con menos de 2 horas para el cierre, vence 2 horas después de abrir el siguiente día de trabajo', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta'], 'Pedro');
        s1Hora('2026-12-07 18:20:00');
        s1Pasa(1, 'Novedades');
        expect(s1Caso(1)->due_at->format('Y-m-d H:i'))->toBe('2026-12-08 11:00');

        // El sábado a las 18:20: el siguiente día de trabajo es el lunes (el domingo no trabaja)
        s1Hora('2026-12-12 10:00:00');
        s1Pedido(2, ['Asignar a agencia', 'En ruta'], 'Pedro');
        s1Hora('2026-12-12 18:20:00');
        s1Pasa(2, 'Novedades');
        expect(s1Caso(2)->due_at->format('Y-m-d H:i'))->toBe('2026-12-14 11:00');

        // Con 2 horas o más, el cierre de ese día
        s1Hora('2026-12-14 10:00:00');
        s1Pedido(3, ['Asignar a agencia', 'En ruta'], 'Pedro');
        s1Hora('2026-12-14 17:00:00');
        s1Pasa(3, 'Novedades');
        expect(s1Caso(3)->due_at->format('Y-m-d H:i'))->toBe('2026-12-14 19:00');
    });

    it('un pedido que se quedó «En ruta» de un día para otro nace vencido; vale también para los rechazos y las cancelaciones', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta'], 'Pedro');
        s1Pedido(2, ['Asignar a agencia', 'En ruta'], 'María');
        s1Pedido(3, ['Asignar a agencia', 'En ruta'], 'Luis');
        s1Hora('2026-12-08 10:00:00');
        s1Pasa(1, 'Novedades');
        s1Pasa(2, 'Rechazado');
        expect(s1Caso(1)->due_at->format('Y-m-d H:i'))->toBe('2026-12-07 19:00')
            ->and(s1Caso(2)->due_at->format('Y-m-d H:i'))->toBe('2026-12-07 19:00');
        expect(s1Barra($this)['owed']['overdue_pieces'])->toBe(2);

        // Un rechazo de la última hora también pasa a la mañana siguiente
        s1Hora('2026-12-07 18:30:00');
        CustodyCase::query()->delete();
        s1Pasa(3, 'Rechazado');
        expect(s1Caso(3)->due_at->format('Y-m-d H:i'))->toBe('2026-12-08 11:00');
    });
});

describe('S1: la barra de la agencia y «Piezas en la calle»', function () {
    it('la barra: «Pedro tiene 1 pieza por confirmar», ámbar en plazo y roja vencida; la novedad no se repite abajo', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta'], 'Pedro');
        s1Hora('2026-12-07 14:00:00');
        s1Pasa(1, 'Novedades');

        $owed = s1Barra($this)['owed'];
        expect($owed['pieces'])->toBe(1)->and($owed['to_confirm'])->toBe(1)->and($owed['summary'])->toBe('Pedro tiene 1 pieza por confirmar')
            ->and($owed['riders'][0])->toMatchArray(['rider' => 'Pedro', 'pieces' => 1, 'to_confirm' => 1])
            ->and($owed['riders'][0]['items'][0])->toMatchArray(['kind' => 'street_hold', 'status' => 'pending', 'signal' => 'amber',
                'signal_label' => 'Vence hoy 7:00 p. m.', 'in_column' => true, 'why' => 'Volvió de la calle como «Novedades»'])
            ->and($owed['riders'][0]['items'][0])->not->toHaveKeys(['value', 'sale_value', 'unit_cost']);

        // Con otra que sí se canceló: «Pedro no ha devuelto 2 piezas (1 por confirmar)»
        s1Pedido(2, ['Asignar a agencia', 'En ruta', 'Cancelado'], 'Pedro');
        expect(s1Barra($this)['owed']['summary'])->toBe('Pedro no ha devuelto 2 piezas (1 por confirmar)');

        // Pasó el cierre: roja, y la novedad no sale también en «después del cierre» (ya está arriba)
        s1Hora('2026-12-07 19:05:00');
        $bar = s1Barra($this);
        expect($bar['owed']['overdue_pieces'])->toBe(2)->and($bar['street']['count'])->toBe(0)
            ->and(collect($bar['owed']['riders'][0]['items'])->firstWhere('order_id', 1))->toMatchArray(['signal' => 'red', 'signal_label' => 'Vencida']);
    });

    it('«Piezas en la calle» del dueño: el motivo nuevo, «Por confirmar» en «Por devolver»; vencida, «Te toca decidir» con «Ya volvió» y «Esperar» (sin mover el stock)', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta'], 'Pedro');
        s1Hora('2026-12-07 14:00:00');
        s1Pasa(1, 'Novedades');
        $id = s1Caso(1)->id;

        Sanctum::actingAs(User::find(1));
        $data = $this->getJson('/api/custody/overview')->assertOk()->json('data');
        expect(collect($data['open'])->firstWhere('id', $id))->toMatchArray(['kind' => 'street_hold', 'why' => 'Volvió de la calle como «Novedades»', 'rider' => 'Pedro'])
            ->and($data['scoreboard']['to_return'])->toBe(1);

        // Nadie confirmó: vence, al día siguiente le llega al dueño
        s1Hora('2026-12-07 19:05:00');
        app(CustodyCases::class)->tick();
        s1Hora('2026-12-09 09:30:00');
        app(CustodyCases::class)->tick();
        expect(s1Caso(1)->status)->toBe('late');
        s1Hora('2026-12-10 09:30:00');
        $row = collect($this->getJson('/api/custody/overview')->json('data.to_decide'))->firstWhere('id', $id);
        expect(array_column($row['decisions'], 'key'))->toBe(['found', 'wait'])->and(array_column($row['decisions'], 'label'))->toBe(['Ya volvió', 'Esperar']);
        $this->postJson("/api/custody/cases/{$id}/decide", ['decision' => 'lost'])->assertStatus(422); // movería el stock
        $this->postJson("/api/custody/cases/{$id}/decide", ['decision' => 'found'])->assertOk();
        expect(s1Caso(1)->status)->toBe('found')->and(s1Stock())->toBe([19, 0])->and(s1Apartadas(1))->toBe(1);
    });

    it('al cierre le avisa a la agencia; al día siguiente la ventana pregunta también por las piezas por confirmar («Sí, está aquí» no mueve el stock)', function () {
        Notification::fake();
        s1Pedido(1, ['Asignar a agencia', 'En ruta', 'Novedades'], 'Pedro');
        s1Hora('2026-12-07 19:05:00');
        expect(app(CustodyCases::class)->tick()['due'])->toBe(1);
        Notification::assertSentTo(User::find(4), CustodyReminderNotification::class);

        s1Hora('2026-12-08 09:10:00');
        Sanctum::actingAs(User::find(4));
        $pieces = $this->getJson('/api/custody/morning')->assertOk()->json('data.pieces');
        expect($pieces)->toHaveCount(1)->and($pieces[0]['kind'])->toBe('street_hold');
        $this->postJson('/api/custody/answer', ['answers' => [['case_id' => $pieces[0]['id'], 'arrived' => true, 'condition' => 'good']]])->assertOk();
        expect(s1Caso(1)->status)->toBe('returned')->and(s1Stock())->toBe([19, 0])->and(s1Apartadas(1))->toBe(1);
    });

    it('«Tu día» del dueño cuenta las piezas por confirmar que no volvieron', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta', 'Novedades'], 'Pedro');
        s1Hora('2026-12-09 09:30:00');
        app(CustodyCases::class)->tick();
        s1Hora('2026-12-10 09:30:00');
        $hoy = now()->toDateString();
        $o = ReminderRules::occurrence('custody_missing', $hoy, $hoy, ['custody_missing' => app(CustodyCases::class)->ownerFacts()]);
        expect($o['title'])->toStartWith('1 pieza no ha vuelto a su agencia');
    });
});

describe('S1: volver a salir pide confirmar primero', function () {
    it('el mismo día y con el mismo motorizado sale sin preguntas: es la misma pieza', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta', 'Novedades', 'Novedad Solucionada'], 'Pedro');
        $custody = app(CustodyCases::class);
        $order = Order::find(1);
        expect($custody->holdQuestion($order, 'Novedad Solucionada', 'En ruta', 'Pedro'))->toBeNull();

        s1Hora('2026-12-07 12:00:00');
        s1Sale(1, 'En ruta', 'pedro');
        $c = s1Caso(1);
        expect($c->status)->toBe('reclaimed')->and($c->owed_state)->toBe('closed')->and($c->owed_closed_how)->toBe('same_rider')
            ->and(s1Barra($this)['owed']['pieces'])->toBe(0)->and(s1Stock())->toBe([19, 0]);
    });

    it('otro día, o con otro motorizado, hay que responder: «Sí, está aquí» la confirma; «No ha vuelto» te la pasa como pieza que falta (sin mover el stock)', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta'], 'Pedro');
        s1Pedido(2, ['Asignar a agencia', 'En ruta'], 'Pedro');
        s1Pedido(3, ['Asignar a agencia', 'En ruta'], 'Pedro');
        s1Hora('2026-12-07 14:00:00');
        foreach ([1, 2, 3] as $id) {
            s1Pasa($id, 'Novedades');
            s1Pasa($id, 'Programado para otro dia');
        }
        $custody = app(CustodyCases::class);

        // El mismo día con María también pregunta (Pedro pudo haberla traído o no)
        $ask = $custody->holdQuestion(Order::find(3), 'Programado para otro dia', 'Asignado a repartidor', 'María');
        expect($ask['message'])->toBe('Antes de salir: ¿está aquí la Wake Easy del #3?')->and($ask['pieces'][0])->toMatchArray(['rider' => 'Pedro', 'product' => 'Wake Easy']);

        s1Hora('2026-12-08 08:30:00');
        foreach ([1, 2] as $id) {
            s1Pasa($id, 'Reprogramado para hoy');
            s1Pasa($id, 'Asignar a agencia');
        }
        $ask1 = $custody->holdQuestion(Order::find(1), 'Asignar a agencia', 'Asignado a repartidor', 'Pedro');
        expect($ask1)->not->toBeNull()->and($ask1['cases'])->toHaveCount(1);

        // «Sí, está aquí»: la confirma (llegó, tarde) y el pedido sale con ella
        $custody->answerHold($ask1['cases'], 'here', 4, 'Pedro');
        s1Sale(1, 'Asignado a repartidor', 'Pedro');
        expect(s1Caso(1)->status)->toBe('returned')->and(s1Caso(1)->owed_state)->toBeNull();

        // «No ha vuelto»: falta una pieza (la tiene Pedro); el pedido sale con María. P1S2: la que falta se aparta del estante
        $ask2 = $custody->holdQuestion(Order::find(2), 'Asignar a agencia', 'Asignado a repartidor', 'María');
        $custody->answerHold($ask2['cases'], 'not_back', 4, 'María');
        s1Sale(2, 'Asignado a repartidor', 'María');
        $c = s1Caso(2);
        expect($c->status)->toBe('reclaimed')->and($c->owed_state)->toBe('missing')->and($c->owed_rider)->toBe('María')
            ->and(s1Stock())->toBe([17, 1]);
        $pedro = collect(s1Barra($this)['owed']['riders'])->firstWhere('rider', 'Pedro');
        expect($pedro['items'][0])->toMatchArray(['order_id' => 2, 'status' => 'owed_missing', 'signal_label' => 'Falta'])
            ->and($pedro['items'][0]['note'])->toBe('Respondiste «No ha vuelto» antes de que saliera otra vez: Pedro todavía tiene la suya. Lo sabe el dueño.');
        Sanctum::actingAs(User::find(1));
        $row = collect($this->getJson('/api/custody/overview')->json('data.to_decide'))->firstWhere('id', $c->id);
        expect($row['status'])->toBe('owed_missing')->and(array_column($row['decisions'], 'key'))->toBe(['found', 'lost', 'charge', 'wait']); // P1S2
    });

    it('si sale otro día sin responder (el dueño, o un camino sin la pregunta), sigue preguntando «¿ya te la trajo?» y no se quita sola aunque sea con Pedro', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta', 'Novedades', 'Programado para otro dia'], 'Pedro');
        s1Hora('2026-12-08 09:30:00');
        s1Pasa(1, 'Reprogramado para hoy');
        s1Pasa(1, 'Asignar a agencia');
        s1Sale(1, 'Asignado a repartidor', 'Pedro');
        $c = s1Caso(1);
        expect($c->status)->toBe('reclaimed')->and($c->owed_state)->toBe('open');
        s1Sale(1, 'En ruta', 'Pedro');
        expect(s1Caso(1)->owed_state)->toBe('open')
            ->and(collect(s1Barra($this)['owed']['riders'][0]['items'])->firstWhere('order_id', 1))->toMatchArray(['owed' => true, 'signal' => 'red']);
    });
});

describe('S1: inventario-4, lo vencido nunca se da por recuperado solo', function () {
    it('una pieza «Por devolver» vencida que el pedido vuelve a usar no se quita sola aunque salga con el mismo motorizado', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta', 'Rechazado'], 'Pedro');
        s1Hora('2026-12-08 10:00:00');                 // venció ayer a las 19:00
        s1Pasa(1, 'Asignar a agencia');
        expect(s1Caso(1)->owed_state)->toBe('open');
        s1Sale(1, 'Asignado a repartidor', 'Pedro');
        expect(s1Caso(1)->owed_state)->toBe('open');   // antes se quitaba sola
        // Pero si sale con otro motorizado, falta (como en la .224)
        s1Sale(1, 'En ruta', 'María');
        expect(s1Caso(1)->owed_state)->toBe('missing');
    });

    it('«a tiempo»: lo confirmado antes del plazo; «volvió a salir sin confirmar» ya no cuenta, y lo entregado y «Nunca salió» no se miden', function () {
        $mk = fn (string $kind, string $status, ?string $confirmed) => new CustodyCase(['kind' => $kind, 'status' => $status,
            'due_at' => Carbon::parse('2026-12-07 19:00:00'), 'confirmed_at' => $confirmed ? Carbon::parse($confirmed) : null]);
        $cases = collect([
            $mk('return', 'returned', '2026-12-07 18:00:00'),     // a tiempo
            $mk('street_hold', 'returned', '2026-12-07 16:00:00'), // a tiempo
            $mk('street_hold', 'never_left', '2026-12-07 10:30:00'), // nunca salió: no se mide, se cuenta aparte (revisión de la S1)
            $mk('return', 'reclaimed', '2026-12-07 12:00:00'),    // volvió a salir sin confirmar: no
            $mk('return', 'returned', '2026-12-08 10:00:00'),     // tarde
            $mk('street_hold', 'delivered', '2026-12-07 12:00:00'), // se entregó: no es una devolución
        ]);
        expect(CustodyCases::onTime($cases))->toBe(['on_time' => 2, 'total' => 4, 'never_left' => 1]);
    });
});

// Revisión de la S1 (15/12/2026): lo que encontraron los tres revisores (casos, trampa y regresiones) y se arregló. Cada caso
// falló antes del arreglo.
describe('Revisión de la S1: lo que encontraron los revisores', function () {
    it('G1: «No ha vuelto» no se borra solo aunque el pedido salga con el mismo motorizado dentro del plazo', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta'], 'Pedro');
        s1Hora('2026-12-07 18:20:00');
        s1Pasa(1, 'Novedades');                  // vence el martes a las 11:00
        s1Pasa(1, 'Programado para otro dia');
        s1Hora('2026-12-08 09:30:00');
        s1Pasa(1, 'Reprogramado para hoy');
        s1Pasa(1, 'Asignar a agencia');
        $custody = app(CustodyCases::class);
        $ask = $custody->holdQuestion(Order::find(1), 'Asignar a agencia', 'Asignado a repartidor', 'Pedro');
        $custody->answerHold($ask['cases'], 'not_back', 4, 'Pedro');
        s1Sale(1, 'Asignado a repartidor', 'Pedro');
        s1Sale(1, 'En ruta', 'Pedro');
        $c = s1Caso(1);
        expect($c->owed_state)->toBe('missing')->and($c->owed_note)->toBe(CustodyCases::NOT_BACK_NOTE)
            ->and($custody->owedMissing()->pluck('id')->all())->toBe([$c->id]);
    });

    it('G1: tampoco si en la ventana de la mañana respondió «El motorizado todavía la tiene»', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta', 'Novedades', 'Programado para otro dia'], 'Pedro'); // vence el lunes 19:00
        s1Hora('2026-12-08 09:10:00');
        Sanctum::actingAs(User::find(4));
        $this->postJson('/api/custody/answer', ['answers' => [['case_id' => s1Caso(1)->id, 'arrived' => false, 'reason' => 'rider_has']]])->assertOk();
        expect(s1Caso(1)->status)->toBe('extended');                      // plazo extra hasta el martes 19:00
        s1Pasa(1, 'Reprogramado para hoy');
        s1Pasa(1, 'Asignar a agencia');
        $custody = app(CustodyCases::class);
        $ask = $custody->holdQuestion(Order::find(1), 'Asignar a agencia', 'Asignado a repartidor', 'Pedro');
        expect($ask['pieces'][0]['said'])->toBe('El motorizado todavía la tiene');
        $custody->answerHold($ask['cases'], 'not_back', 4, 'Pedro');
        s1Sale(1, 'Asignado a repartidor', 'Pedro');
        expect(s1Caso(1)->owed_state)->toBe('missing')->and($custody->owedMissing())->toHaveCount(1);
    });

    it('G2: re-entregar desde «Novedad Solucionada» otro día pide confirmar; sin respuesta, lo vencido no se da por entregado', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta', 'Novedades'], 'Pedro'); // lunes 10:00: vence a las 19:00
        s1Pedido(2, ['Asignar a agencia', 'En ruta', 'Novedades'], 'Pedro');
        $custody = app(CustodyCases::class);
        // El mismo día y con el mismo motorizado: sin preguntas, se cierra entregada
        s1Hora('2026-12-07 12:00:00');
        s1Pasa(1, 'Novedad Solucionada');
        expect($custody->holdQuestion(Order::find(1), 'Novedad Solucionada', 'Entregado', 'Pedro'))->toBeNull();
        s1Pasa(1, 'Entregado');
        expect(s1Caso(1)->status)->toBe('delivered');

        // Otro día: antes de marcarlo entregado, pregunta si la pieza volvió
        s1Hora('2026-12-08 10:00:00');
        s1Pasa(2, 'Novedad Solucionada');
        $ask = $custody->holdQuestion(Order::find(2), 'Novedad Solucionada', 'Entregado', 'Pedro');
        expect($ask)->not->toBeNull()->and($ask['delivering'])->toBeTrue()
            ->and($ask['message'])->toBe('Antes de marcarlo entregado: ¿volvió a la bodega la Wake Easy del #2?');
        // Sin respuesta (el dueño o el Gerente): vencida, no se da por entregada; le llega al dueño como pieza que falta
        s1Pasa(2, 'Entregado');
        $c = s1Caso(2);
        expect($c->status)->not->toBe('delivered')->and($c->owed_state)->toBe('missing')
            ->and($custody->owedMissing()->pluck('order_id')->all())->toBe([2]);
    });

    it('A1 y trampa M1: después de un «Llegó» honesto, la re-entrega desde «Novedad Solucionada» que no se entrega cuenta como salida (sin «Nunca salió»)', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta'], 'Pedro');
        s1Pedido(2, ['Asignar a agencia', 'En ruta'], 'Pedro');
        s1Hora('2026-12-07 14:00:00');
        s1Pasa(1, 'Novedades');
        s1Pasa(2, 'Novedades');
        s1Hora('2026-12-07 14:30:00');
        foreach ([1, 2] as $id) {
            app(CustodyCases::class)->arrive(s1Caso($id), 1, false, 4); // es verdad: llegó
        }
        s1Hora('2026-12-07 15:00:00');
        s1Pasa(1, 'Novedad Solucionada');
        s1Pasa(2, 'Novedad Solucionada');

        // El 1: Pedro sale otra vez con la pieza (sin estado de calle), dice «no lo quiso» y la vendedora cancela: «Por devolver»
        s1Hora('2026-12-07 16:30:00');
        s1Pasa(1, 'Cancelado');
        $r = CustodyCase::where('order_id', 1)->where('kind', 'return')->sole();
        expect($r->status)->toBe('pending')->and($r->rider_name)->toBeNull()->and(s1Stock())->toBe([19, 1]);

        // El 2: la agencia marca la novedad otra vez: «Por confirmar» de la re-entrega, sin «Nunca salió»
        s1Pasa(2, 'Novedades');
        $h = CustodyCase::where('order_id', 2)->where('status', 'pending')->sole();
        expect($h->kind)->toBe('street_hold')->and(CustodyCases::skipped($h))->toBeFalse()->and($h->rider_name)->toBeNull()
            ->and($h->why)->toBe('La re-entrega volvió como «Novedades»');
        Sanctum::actingAs(User::find(4));
        $this->postJson('/api/custody/never-left', ['case_ids' => [$h->id]])->assertStatus(422);
    });

    it('A2 y M5: lo ya confirmado de un pedido vuelve a la venta y solo lo que falta queda «Por devolver»', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta'], 'Pedro', [[50, null], [60, 601]]);
        s1Pedido(2, ['Asignar a agencia', 'En ruta'], 'Pedro', [[50, null], [50, null]]);
        s1Hora('2026-12-07 14:00:00');
        s1Pasa(1, 'Novedades');
        s1Pasa(2, 'Novedades');
        $custody = app(CustodyCases::class);
        $custody->arrive(s1Caso(1, 50), 1, false, 4); // del #1, solo la Wake Easy
        $custody->arrive(s1Caso(2, 50), 1, false, 4); // del #2, una de las dos
        s1Hora('2026-12-07 15:00:00');
        s1Pasa(1, 'Cancelado');
        s1Pasa(2, 'Cancelado');

        // #1: la Comprimax queda en revisión «Por devolver», con su plazo; ninguna «Por confirmar» abierta en un pedido cancelado
        $comp = s1Caso(1, 60);
        expect($comp->kind)->toBe('return')->and($comp->status)->toBe('pending')->and($comp->due_at->format('H:i'))->toBe('19:00')
            ->and(s1Stock(60))->toBe([10, 1])
            ->and(CustodyCase::where('kind', 'street_hold')->whereIn('status', CustodyCases::OPEN)->exists())->toBeFalse();
        // #2: la confirmada no se confirma dos veces
        $two = s1Caso(2, 50);
        expect($two->kind)->toBe('return')->and((int) $two->quantity)->toBe(2)->and((int) $two->quantity_back)->toBe(1)->and($two->remaining())->toBe(1);
        // Wake Easy: vuelven las 3; en revisión, solo la del #2 que no ha llegado
        expect(s1Stock(50))->toBe([20, 1]);
    });

    it('M1: una novedad o un rechazo después del cierre, el mismo día de la salida, vence 2 horas después de abrir; de un día para otro, nace vencida', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta'], 'Pedro');
        s1Pedido(2, ['Asignar a agencia', 'En ruta'], 'Pedro');
        s1Pedido(3, ['Asignar a agencia', 'En ruta'], 'Pedro');
        s1Hora('2026-12-07 19:30:00');
        s1Pasa(1, 'Novedades');
        s1Pasa(2, 'Rechazado');
        expect(s1Caso(1)->due_at->format('Y-m-d H:i'))->toBe('2026-12-08 11:00')
            ->and(s1Caso(2)->due_at->format('Y-m-d H:i'))->toBe('2026-12-08 11:00');
        // El martes a las 8:30, antes de abrir: se quedó «En ruta» de un día para otro
        s1Hora('2026-12-08 08:30:00');
        s1Pasa(3, 'Novedades');
        expect(s1Caso(3)->due_at->format('Y-m-d H:i'))->toBe('2026-12-07 19:00');
    });

    it('M2 y m1: apagado no abre nada nuevo, pero lo que ya estaba «Por confirmar» se cierra; y la novedad sin salida no sale en la barra', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta', 'Novedades'], 'Pedro');
        s1Pedido(2, ['Asignar a agencia', 'En ruta', 'Novedades'], 'Pedro');
        Setting::set(CustodyCases::SETTING_SWITCH, '');
        s1Hora('2026-12-07 12:00:00');
        s1Pasa(1, 'Novedad Solucionada');
        s1Pasa(1, 'Entregado');
        s1Pasa(2, 'Cancelado');
        // La del #2 vuelve sola a la venta (apagado), pero nadie confirmó que Pedro la trajo: lo decide el dueño
        expect(s1Caso(1)->status)->toBe('delivered')
            ->and(s1Caso(2)->status)->toBe('released')->and(s1Caso(2)->owed_state)->toBe('missing')
            ->and(s1Stock())->toBe([19, 1]) // P1S2: la que falta se aparta (también con «Por devolver» apagado: el caso ya existía)
            ->and(s1Barra($this)['owed']['to_confirm'])->toBe(0);

        // La novedad marcada sin salir no sale en la barra como si estuviera con el motorizado
        s1Hora('2026-12-07 19:30:00');
        s1Pedido(3, ['Asignar a agencia', 'Novedades'], 'Pedro');
        expect(CustodyCase::where('order_id', 3)->exists())->toBeFalse()
            ->and(collect(s1Barra($this)['street']['orders'])->pluck('order_id')->all())->not->toContain(3);
    });

    it('M3: la pieza que el motorizado ya debía no se cuenta dos veces si el pedido vuelve como novedad o se rechaza otra vez', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta', 'Rechazado'], 'Pedro'); // «Por devolver», vence el lunes 19:00
        s1Hora('2026-12-08 10:00:00');
        s1Pasa(1, 'Asignar a agencia');                                        // usa la misma pieza: «¿ya te la trajo?» (vencida)
        s1Sale(1, 'Asignado a repartidor', 'Pedro');
        s1Hora('2026-12-08 12:00:00');
        s1Pasa(1, 'Novedades');
        $owed = s1Barra($this)['owed'];
        expect($owed['pieces'])->toBe(1)->and($owed['summary'])->toBe('Pedro tiene 1 pieza por confirmar')->and($owed['overdue_pieces'])->toBe(1);

        // Y si se rechaza otra vez: una sola pieza «Por devolver», vencida, y nada de «El pedido la soltó sin volver a salir»
        s1Pasa(1, 'Rechazado');
        expect(s1Barra($this)['owed']['pieces'])->toBe(1)->and(app(CustodyCases::class)->owedMissing())->toHaveCount(0)
            ->and(CustodyCase::where('order_id', 1)->whereIn('status', CustodyCases::OPEN)->sole()->due_at->format('Y-m-d H:i'))->toBe('2026-12-07 19:00')
            ->and(s1Stock())->toBe([20, 1]);
    });

    it('M4: «a tiempo» no mide «Nunca salió» ni lo que volvió a salir con el mismo motorizado; «Nunca salió» se cuenta aparte', function () {
        $mk = fn (string $kind, string $status, ?string $confirmed, ?string $how = null) => new CustodyCase(['kind' => $kind, 'status' => $status,
            'due_at' => Carbon::parse('2026-12-07 19:00:00'), 'confirmed_at' => $confirmed ? Carbon::parse($confirmed) : null, 'owed_closed_how' => $how]);
        expect(CustodyCases::onTime(collect([
            $mk('street_hold', 'returned', '2026-12-07 16:00:00'),                // a tiempo
            $mk('street_hold', 'never_left', '2026-12-07 10:30:00'),              // nunca salió: no es una devolución
            $mk('street_hold', 'reclaimed', '2026-12-07 13:00:00', 'same_rider'), // salió otra vez con Pedro y la misma pieza: no se mide
            $mk('return', 'reclaimed', '2026-12-07 12:00:00'),                    // volvió a salir sin confirmar: no
        ])))->toBe(['on_time' => 1, 'total' => 2, 'never_left' => 1]);
    });

    it('trampa M2 y M3: lo que la agencia dio por perdido no se pregunta (al salir le llega al dueño), y «Nunca salió» solo vale antes del plazo', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta', 'Novedades', 'Programado para otro dia'], 'Pedro');
        s1Pedido(2, ['Asignar a agencia', 'Novedades']);
        s1Hora('2026-12-08 09:10:00');
        Sanctum::actingAs(User::find(4));
        $this->postJson('/api/custody/answer', ['answers' => [['case_id' => s1Caso(1)->id, 'arrived' => false, 'reason' => 'lost_street']]])->assertOk();
        expect(s1Caso(1)->status)->toBe('missing');
        s1Pasa(1, 'Reprogramado para hoy');
        s1Pasa(1, 'Asignar a agencia');
        expect(app(CustodyCases::class)->holdQuestion(Order::find(1), 'Asignar a agencia', 'Asignado a repartidor', 'Pedro'))->toBeNull();
        s1Sale(1, 'Asignado a repartidor', 'Pedro');
        expect(s1Caso(1)->owed_state)->toBe('missing');

        // «Nunca salió» pasado el plazo ya no se acepta (queda «Llegó»)
        $this->postJson('/api/custody/never-left', ['case_ids' => [s1Caso(2)->id]])->assertStatus(422);
        expect(s1Caso(2)->status)->toBe('pending');
    });

    it('regresiones 2: si el Gerente lo reenvía el mismo día sin escribir el motorizado, no queda una «Falta» falsa', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta'], 'Pedro');
        s1Hora('2026-12-07 14:00:00');
        s1Pasa(1, 'Novedades');
        s1Hora('2026-12-07 14:30:00');
        s1Pasa(1, 'Novedad Solucionada');
        s1Hora('2026-12-07 15:00:00');
        s1Pasa(1, 'En ruta'); // el nombre sigue siendo el de la salida de las 10:00
        $c = s1Caso(1);
        expect($c->owed_state)->toBe('closed')->and($c->owed_closed_how)->toBe('same_rider')
            ->and(app(CustodyCases::class)->owedMissing())->toHaveCount(0);
    });

    it('m2: sin otra pieza en el estante no se ofrece «No ha vuelto»', function () {
        DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 50)->update(['quantity' => 1]);
        s1Pedido(1, ['Asignar a agencia', 'En ruta', 'Novedades', 'Programado para otro dia'], 'Pedro');
        s1Hora('2026-12-08 09:30:00');
        s1Pasa(1, 'Reprogramado para hoy');
        s1Pasa(1, 'Asignar a agencia');
        $ask = app(CustodyCases::class)->holdQuestion(Order::find(1), 'Asignar a agencia', 'Asignado a repartidor', 'Pedro');
        expect($ask['pieces'][0]['other_on_shelf'])->toBeFalse()->and($ask['not_back'])->toBeFalse();
    });

    it('regresiones 1: lo que nace vencido hoy no abre la ventana de la mañana hasta mañana', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta'], 'Pedro');
        s1Hora('2026-12-08 10:00:00');
        s1Pasa(1, 'Rechazado'); // nace vencido: salió ayer
        expect(app(CustodyCases::class)->morning(4)['pieces'])->toBe([]);
        s1Hora('2026-12-09 09:05:00');
        expect(app(CustodyCases::class)->morning(4)['pieces'])->toHaveCount(1);
    });

    it('B2: lo que salió antes de publicar la S1 cuenta su plazo desde que se abre', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta'], 'Pedro'); // lunes 10:00, antes de publicar
        s1Hora('2026-12-08 08:00:00');
        (require database_path('migrations/2026_12_15_072248_s1_publish_marker.php'))->up(); // se publica el martes a las 8:00
        expect(Setting::get(CustodyCases::SETTING_SINCE))->toBe('2026-12-08 08:00:00');
        s1Hora('2026-12-08 09:05:00');
        s1Pasa(1, 'Reprogramado para hoy');
        expect(s1Caso(1)->due_at->format('Y-m-d H:i'))->toBe('2026-12-08 19:00')
            ->and(s1Caso(1)->left_at->format('Y-m-d H:i'))->toBe('2026-12-07 10:00');
    });

    it('textos: deshacer «Llegó» dice «Por confirmar»; el motivo de la novedad sin salida; el historial del dueño sin lo entregado y con quién confirmó', function () {
        s1Pedido(1, ['Asignar a agencia', 'En ruta', 'Novedades'], 'Pedro');
        $custody = app(CustodyCases::class);
        $custody->arrive(s1Caso(1), 1, false, 4);
        expect($custody->undo(s1Caso(1), 4)['message'])->toBe('Deshecho: vuelve a «Por confirmar».');

        // Una novedad sin salida con «Por devolver» apagado: al encenderlo, se abre al reprogramarla y el motivo es la novedad
        Setting::set(CustodyCases::SETTING_SWITCH, '');
        s1Pedido(2, ['Asignar a agencia', 'Novedades']);
        Setting::set(CustodyCases::SETTING_SWITCH, now()->format('Y-m-d H:i:s'));
        s1Pasa(2, 'Reprogramado para hoy');
        expect(s1Caso(2)->why)->toBe('Pasó a «Novedades» sin marcar la salida');

        // «Piezas en la calle»: lo entregado no llena el historial; lo confirmado dice quién y a cuánto de abrirse
        s1Pedido(3, ['Asignar a agencia', 'En ruta', 'Novedades', 'Novedad Solucionada', 'Entregado'], 'Pedro');
        s1Hora('2026-12-07 10:03:00');
        $custody->arrive(s1Caso(1), 1, false, 4);
        Sanctum::actingAs(User::find(1));
        $history = collect($this->getJson('/api/custody/overview')->json('data.history'));
        expect($history->pluck('order_id')->all())->not->toContain(3)
            ->and($history->firstWhere('order_id', 1))->toMatchArray(['confirmed_by' => 'PYP', 'confirmed_after' => '3 min']);
    });
});
