<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\AgencyCharge;
use App\Models\CustodyCase;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Notifications\CustodyReminderNotification;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\OrderStock;
use App\Services\Inventory\PuntoCero;
use App\Services\Inventory\StockCounts;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

// P1S2, S2 «Lo perdido y lo dañado no se cierran solos» (estudio de seguridad, pregunta 6; dueño, 15/12/2026: aprobó hacer todo lo
// que falta con las opciones recomendadas): «Se perdió en la calle» y «Llegó dañada» se quedan en la lista de la agencia (en
// gris) hasta que decide el dueño; «Llegó dañada» (y el «Llegó» de la pieza de un cambio) pide una foto; «La tiene el cliente» y
// «Se perdió en la calle» le llegan al dueño con la campanita; el plazo extra solo se gana respondiendo a tiempo; y los menores
// inventario-6 (apagar «Por devolver» solo deja de abrir casos nuevos) e inventario-21 («Revisar» no vende la pieza de un cambio
// que no llegó), aprobados en la pregunta 5. En la base en memoria.

beforeEach(function () {
    Carbon::setTestNow('2026-12-07 15:00:00'); // lunes; PYP trabaja de lunes a sábado de 09:00 a 19:00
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
    // .224: el motorizado de cada salida (pedido) y de cada pieza (caso)
    (require database_path('migrations/2026_12_14_154704_add_rider_name_to_orders_trips_and_custody.php'))->up();
    // Revisión de la .224: lo que el motorizado todavía debe de un pedido que volvió a salir con su pieza (reclaim)
    (require database_path('migrations/2026_12_14_171035_add_owed_to_custody_cases.php'))->up();
    (require database_path('migrations/2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases.php'))->up(); // P1S2: la «Falta» apartada y lo dañado con foto

    foreach (['Nuevo', 'Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Entregado', 'Cancelado', 'Rechazado', 'Programado para otro dia',
        'Reprogramado para hoy', 'Novedad Solucionada', 'Novedades'] as $i => $name) {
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
    DB::table('products')->insert([['id' => 50, 'title' => 'Solo Brillo', 'price' => 20], ['id' => 60, 'title' => 'Comprimax', 'price' => 30]]);
    DB::table('product_variants')->insert([['id' => 601, 'product_id' => 60, 'title' => 'S', 'key' => 's'], ['id' => 602, 'product_id' => 60, 'title' => 'M', 'key' => 'm']]);
    DB::table('clients')->insert(['id' => 9, 'first_name' => 'Ana']);
    DB::table('inventories')->insert([['warehouse_id' => 2, 'product_id' => 50, 'quantity' => 20], ['warehouse_id' => 2, 'product_id' => 60, 'quantity' => 10],
        ['warehouse_id' => 3, 'product_id' => 50, 'quantity' => 20]]);
    DB::table('inventory_variants')->insert([['warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 601, 'quantity' => 5], ['warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 602, 'quantity' => 5]]);
    DB::table('inventory_movements')->insert([
        ['product_id' => 50, 'to_warehouse_id' => 2, 'quantity' => 20, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
        ['product_id' => 60, 'to_warehouse_id' => 2, 'quantity' => 10, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
        ['product_id' => 50, 'to_warehouse_id' => 3, 'quantity' => 20, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
    ]);
    // «Por devolver» encendido con su interruptor (.218), sin el punto cero
    Setting::set(PuntoCero::SETTING, '');
    Setting::set(CustodyCases::SETTING_SWITCH, now()->subDay()->format('Y-m-d H:i:s'));
    $this->withoutMiddleware(EnforceAgencyChatGate::class);
    Storage::fake('local'); // S2: las fotos, en la carpeta privada
});

afterEach(fn () => Carbon::setTestNow());

/** Un pedido de PYP que pasa por estos estados (el registro y el stock, como en el sistema); $rider, el motorizado anotado. */
function pdPedidoS2(int $id, array $estados, ?string $rider = 'Pedro', array $lineas = [[50, null]]): Order
{
    $st = DB::table('statuses')->pluck('id', 'description');
    DB::table('orders')->insert(['id' => $id, 'name' => "#{$id}", 'status_id' => $st['Nuevo'], 'agency_id' => 4, 'client_id' => 9,
        'rider_name' => $rider, 'rider_at' => $rider ? now() : null, 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
    foreach ($lineas as [$product, $variant]) {
        DB::table('order_products')->insert(['order_id' => $id, 'product_id' => $product, 'variant_id' => $variant, 'quantity' => 1]);
    }
    $st = DB::table('statuses')->pluck('id', 'description');
    foreach ($estados as $estado) {
        DB::table('orders')->where('id', $id)->update(['status_id' => $st[$estado], 'updated_at' => now()]);
        DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $id, 'to_status_id' => $st[$estado], 'user_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        app(OrderStock::class)->sync(Order::find($id));
    }

    return Order::find($id);
}

function pdCasoS2(int $order, int $product = 50): CustodyCase
{
    return CustodyCase::where('order_id', $order)->where('product_id', $product)->orderBy('id')->firstOrFail();
}

/** [total, en revisión] del producto en la bodega de PYP. */
function pdStockS2(int $product = 50): array
{
    $inv = DB::table('inventories')->where('warehouse_id', 2)->where('product_id', $product)->first();

    return [(int) $inv->quantity, (int) $inv->defective_stock];
}

/** La agencia sube la foto de esa pieza. */
function pdFotoS2($test, int $caseId)
{
    Sanctum::actingAs(User::find(4));

    return $test->post("/api/custody/cases/{$caseId}/photo", ['photo' => UploadedFile::fake()->image('pieza.jpg', 600, 400)], ['Accept' => 'application/json']);
}

/** La columna «Por recibir» de PYP, como la lee el panel. */
function pdColumnaS2($test): array
{
    Sanctum::actingAs(User::find(4));

    return $test->getJson('/api/custody/agency')->assertOk()->json('data');
}

describe('S2: «Se perdió en la calle» no se cierra solo', function () {
    it('sigue en «Por recibir» de la agencia, en gris («Lo decide el dueño»), sin recordatorios, hasta que decide el dueño', function () {
        Notification::fake();
        pdPedidoS2(1, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        Carbon::setTestNow('2026-12-08 09:10:00');
        Sanctum::actingAs(User::find(4));
        $this->postJson('/api/custody/answer', ['answers' => [['case_id' => pdCasoS2(1)->id, 'arrived' => false, 'reason' => 'lost_street']]])->assertOk();
        expect(pdCasoS2(1)->status)->toBe('missing');

        $cards = pdColumnaS2($this);
        expect($cards)->toHaveCount(1)
            ->and($cards[0])->toMatchArray(['kind' => 'owner', 'order' => '#1', 'overdue' => false])
            ->and($cards[0]['pieces'][0])->toMatchArray(['owner_decides' => true, 'no_reason' => 'lost_street', 'damaged' => false]);

        // Sin recordatorios: el que decide es el dueño
        Carbon::setTestNow('2026-12-08 12:00:00');
        app(CustodyCases::class)->tick();
        Notification::assertNotSentTo(User::find(4), CustodyReminderNotification::class, fn ($n) => $n->toArray(User::find(4))['title'] === 'Siguen sin llegar');

        // El dueño decide: sale de la lista de la agencia
        app(CustodyCases::class)->decide(pdCasoS2(1), 'lost', 1);
        expect(pdColumnaS2($this))->toBe([]);
    });

    it('«Se perdió en la calle» y «La tiene el cliente» le llegan al dueño con la campanita, en el momento', function () {
        Notification::fake();
        pdPedidoS2(1, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        pdPedidoS2(2, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        pdPedidoS2(3, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        Carbon::setTestNow('2026-12-08 09:10:00');
        Sanctum::actingAs(User::find(4));
        $this->postJson('/api/custody/answer', ['answers' => [
            ['case_id' => pdCasoS2(1)->id, 'arrived' => false, 'reason' => 'lost_street'],
            ['case_id' => pdCasoS2(2)->id, 'arrived' => false, 'reason' => 'client_has'],
            ['case_id' => pdCasoS2(3)->id, 'arrived' => false, 'reason' => 'rider_has'],
        ]])->assertOk();

        Notification::assertSentToTimes(User::find(1), CustodyReminderNotification::class, 2);
        Notification::assertSentTo(User::find(1), CustodyReminderNotification::class, function ($n) {
            $data = $n->toArray(User::find(1));

            return str_contains($data['message'], '#1') && str_contains($data['message'], 'se perdió o se dañó en la calle')
                && $data['action_url'] === '/piezas-en-la-calle';
        });
        Notification::assertSentTo(User::find(1), CustodyReminderNotification::class,
            fn ($n) => str_contains($n->toArray(User::find(1))['message'], '#2') && str_contains($n->toArray(User::find(1))['message'], 'la tiene el cliente'));
        Notification::assertNotSentTo(User::find(4), CustodyReminderNotification::class); // a la agencia no le llega nada de esto
    });
});

describe('S2: «Llegó dañada» pide una foto y lo decide el dueño', function () {
    it('sin foto no se confirma; con foto queda en revisión, sigue abierta y en gris para la agencia; al dueño le llega con la foto', function () {
        Notification::fake();
        pdPedidoS2(1, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        $case = pdCasoS2(1);
        Sanctum::actingAs(User::find(4));
        $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => $case->id, 'qty' => 1, 'condition' => 'bad']]])->assertStatus(422)
            ->assertJson(['message' => 'Toma una foto de la pieza mala antes de confirmarla.']);
        expect(pdCasoS2(1)->status)->toBe('pending');

        pdFotoS2($this, $case->id)->assertOk();
        $case->refresh();
        expect($case->photo_path)->not->toBeNull()->and(Storage::disk('local')->exists($case->photo_path))->toBeTrue();
        $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => $case->id, 'qty' => 1, 'condition' => 'bad']]])->assertOk();

        $case->refresh();
        expect($case->status)->toBe('missing')->and($case->damaged_at)->not->toBeNull()->and((int) $case->quantity_damaged)->toBe(1)
            ->and($case->remaining())->toBe(1)
            ->and(pdStockS2())->toBe([20, 1]); // en revisión: no se vende

        // La agencia: en gris, «Llegó dañada», hasta que decida el dueño; su barra ya no la cuenta (sí llegó)
        $piece = pdColumnaS2($this)[0]['pieces'][0];
        expect($piece)->toMatchArray(['owner_decides' => true, 'damaged' => true]);
        expect($this->getJson('/api/custody/rider-bar')->json('data.owed.pieces'))->toBe(0);

        // El dueño: la campanita, «Te toca decidir» con la foto, y la foto
        Notification::assertSentTo(User::find(1), CustodyReminderNotification::class, fn ($n) => str_contains($n->toArray(User::find(1))['message'], 'llegó dañada'));
        Sanctum::actingAs(User::find(1));
        $row = collect($this->getJson('/api/custody/overview')->json('data.to_decide'))->firstWhere('id', $case->id);
        expect($row)->toMatchArray(['damaged' => true, 'photo' => true])
            ->and(array_column($row['decisions'], 'key'))->toBe(['found', 'lost', 'charge', 'wait'])
            ->and(array_column($row['decisions'], 'label'))->toBe(['Está buena, a la venta', 'Pérdida', 'Descontar a la agencia', 'Esperar']);
        $this->get("/api/custody/cases/{$case->id}/photo")->assertOk();

        // La agencia no ve la foto por esa ruta (es del dueño)
        Sanctum::actingAs(User::find(4));
        $this->get("/api/custody/cases/{$case->id}/photo", ['Accept' => 'application/json'])->assertForbidden();
    });

    it('el dueño la descuenta a la agencia (sale del stock), la da por pérdida o la devuelve a la venta', function () {
        foreach ([1, 2, 3] as $id) {
            pdPedidoS2($id, ['Asignar a agencia', 'En ruta', 'Rechazado']);
            pdFotoS2($this, pdCasoS2($id)->id)->assertOk();
            $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => pdCasoS2($id)->id, 'qty' => 1, 'condition' => 'bad']]])->assertOk();
        }
        expect(pdStockS2())->toBe([20, 3]);
        Sanctum::actingAs(User::find(1));
        $this->postJson('/api/custody/cases/' . pdCasoS2(1)->id . '/decide', ['decision' => 'charge'])->assertOk();
        $this->postJson('/api/custody/cases/' . pdCasoS2(2)->id . '/decide', ['decision' => 'lost'])->assertOk();
        $this->postJson('/api/custody/cases/' . pdCasoS2(3)->id . '/decide', ['decision' => 'found'])->assertOk()->assertJson(['message' => 'Está buena, a la venta: listo.']);

        expect([pdCasoS2(1)->status, pdCasoS2(2)->status, pdCasoS2(3)->status])->toBe(['charged', 'lost', 'found'])
            ->and(pdStockS2())->toBe([18, 0])
            ->and(AgencyCharge::sole()->amount_usd)->toEqual(20.0)
            ->and(DB::table('inventory_movements')->where('reference_type', \App\Http\Controllers\DefectiveStockController::REFERENCE)->where('movement_type', 'out')->pluck('notes')->implode(' '))
            ->toContain('llegó dañada')->not->toContain('no volvió'); // la pieza estaba en el estante: el justificante la cuenta como baja
    });

    it('lo que debería haber en el estante la cuenta (está ahí, dañada): el conteo no la da por faltante', function () {
        pdPedidoS2(1, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        expect(app(StockCounts::class)->expected(2)['50|0'])->toBe(19); // por devolver: no está en el estante
        pdFotoS2($this, pdCasoS2(1)->id)->assertOk();
        $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => pdCasoS2(1)->id, 'qty' => 1, 'condition' => 'bad']]])->assertOk();
        expect(app(StockCounts::class)->expected(2)['50|0'])->toBe(20); // ya llegó (dañada): sí está
    });

    it('se deshace dentro del minuto: vuelve a «Por devolver»', function () {
        pdPedidoS2(1, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        $id = pdCasoS2(1)->id;
        pdFotoS2($this, $id)->assertOk();
        $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => $id, 'qty' => 1, 'condition' => 'bad']]])->assertOk();
        $this->postJson('/api/custody/undo', ['case_ids' => [$id]])->assertOk();
        $case = pdCasoS2(1);
        expect($case->status)->toBe('pending')->and($case->damaged_at)->toBeNull()->and((int) $case->quantity_damaged)->toBe(0)
            ->and(pdStockS2())->toBe([20, 1]);
    });

    it('en la ventana del día siguiente también: «Vino dañada» pide la foto', function () {
        pdPedidoS2(1, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        Carbon::setTestNow('2026-12-08 09:10:00');
        $id = pdCasoS2(1)->id;
        Sanctum::actingAs(User::find(4));
        $this->postJson('/api/custody/answer', ['answers' => [['case_id' => $id, 'arrived' => true, 'condition' => 'bad']]])->assertStatus(422)
            ->assertJsonPath("errors.{$id}", 'Toma una foto de la pieza mala antes de confirmarla.');
        pdFotoS2($this, $id)->assertOk();
        $this->postJson('/api/custody/answer', ['answers' => [['case_id' => $id, 'arrived' => true, 'condition' => 'bad']]])->assertOk();
        expect(pdCasoS2(1)->status)->toBe('missing')->and(pdCasoS2(1)->damaged_at)->not->toBeNull();
    });

    it('la foto la sube solo la agencia de la pieza, y tiene que ser una imagen', function () {
        pdPedidoS2(1, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        $id = pdCasoS2(1)->id;
        Sanctum::actingAs(User::find(5));
        $this->post("/api/custody/cases/{$id}/photo", ['photo' => UploadedFile::fake()->image('x.jpg')], ['Accept' => 'application/json'])->assertForbidden();
        Sanctum::actingAs(User::find(4));
        $this->post("/api/custody/cases/{$id}/photo", ['photo' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertStatus(422);
        expect(pdCasoS2(1)->photo_path)->toBeNull();
    });
});

describe('S2: la pieza que se retira en un cambio', function () {
    beforeEach(function () {
        pdPedidoS2(1, ['Asignar a agencia', 'En ruta', 'Entregado'], 'María');
        DB::table('orders')->where('id', 1)->update(['is_exchange' => true]);
        app(OrderStock::class)->intakeDefective(Order::find(1));
        $this->cambio = CustodyCase::where('order_id', 1)->where('kind', 'exchange')->sole();
    });

    it('su «Llegó» pide foto (se puede vender por fuera) y dice que queda en revisión para el dueño', function () {
        Sanctum::actingAs(User::find(4));
        $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => $this->cambio->id, 'qty' => 1, 'condition' => 'good']]])->assertStatus(422)
            ->assertJson(['message' => 'Toma una foto de la pieza que se retiró en el cambio antes de confirmarla.']);
        pdFotoS2($this, $this->cambio->id)->assertOk();
        $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => $this->cambio->id, 'qty' => 1, 'condition' => 'good']]])->assertOk()
            ->assertJson(['message' => 'Llegó: queda en revisión para el dueño.']);
        expect($this->cambio->fresh()->status)->toBe('returned');

        // El dueño por la agencia (con su motivo) no necesita foto
        pdPedidoS2(2, ['Asignar a agencia', 'En ruta', 'Entregado'], 'María');
        DB::table('orders')->where('id', 2)->update(['is_exchange' => true]);
        app(OrderStock::class)->intakeDefective(Order::find(2));
        Sanctum::actingAs(User::find(1));
        $otro = CustodyCase::where('order_id', 2)->where('kind', 'exchange')->sole();
        $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => $otro->id, 'qty' => 1, 'condition' => 'good']], 'note' => 'me la mostró por video'])->assertOk();
    });

    it('«Revisar» no la puede poner a la venta antes de que llegue (inventario-21)', function () {
        Sanctum::actingAs(User::find(1));
        $this->postJson('/api/inventory/defective/resolve', ['warehouse_id' => 2, 'product_id' => 50, 'quantity' => 1, 'action' => 'restock'])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Por devolver'));
        expect(pdStockS2())->toBe([20, 1]);
    });
});

describe('S2: el plazo extra solo se gana respondiendo a tiempo', function () {
    it('si la agencia dejó pasar un día sin responder, «El motorizado todavía la tiene» no le da plazo extra', function () {
        pdPedidoS2(1, ['Asignar a agencia', 'En ruta', 'Rechazado']); // vence el lunes a las 19:00
        pdPedidoS2(2, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        Carbon::setTestNow('2026-12-08 09:10:00');
        Sanctum::actingAs(User::find(4));
        $this->postJson('/api/custody/answer', ['answers' => [['case_id' => pdCasoS2(1)->id, 'arrived' => false, 'reason' => 'rider_has']]])->assertOk();
        expect(pdCasoS2(1)->status)->toBe('extended')->and(pdCasoS2(1)->extended_until->format('Y-m-d H:i'))->toBe('2026-12-08 19:00');

        // El #2 nadie lo respondió: el miércoles ya está vencida
        Carbon::setTestNow('2026-12-09 09:10:00');
        app(CustodyCases::class)->tick();
        expect(pdCasoS2(2)->status)->toBe('late');
        $this->postJson('/api/custody/answer', ['answers' => [['case_id' => pdCasoS2(2)->id, 'arrived' => false, 'reason' => 'rider_has']]])->assertOk();
        $case = pdCasoS2(2);
        expect($case->status)->toBe('late')->and($case->extended_until)->toBeNull()->and($case->no_reason)->toBe('rider_has')
            ->and(collect($case->events)->last()['text'])->toContain('sin plazo extra');
    });
});

describe('S2: apagar «Por devolver» solo deja de abrir casos nuevos (inventario-6)', function () {
    it('lo que ya estaba abierto sigue venciendo, recordándole a la agencia y llegándole al dueño', function () {
        Notification::fake();
        pdPedidoS2(1, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        Setting::set(CustodyCases::SETTING_SWITCH, ''); // el dueño lo apaga
        pdPedidoS2(2, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        expect(CustodyCase::where('order_id', 2)->exists())->toBeFalse(); // lo nuevo vuelve solo, como antes

        Carbon::setTestNow('2026-12-07 19:05:00');
        expect(app(CustodyCases::class)->tick()['due'])->toBe(1);
        Carbon::setTestNow('2026-12-09 09:10:00');
        $out = app(CustodyCases::class)->tick();
        expect($out['late'])->toBe(1)->and($out['reminded'])->toBe(1);
        Carbon::setTestNow('2026-12-10 09:10:00');
        expect(app(CustodyCases::class)->needsOwner()->pluck('order_id')->all())->toBe([1]);
    });
});

// ── Revisión de la P1S2 (las tres revisiones del 15/12/2026) ────────────────────────────────────────────────────────────

/** La pieza del pedido llega dañada, con su foto. */
function pdDanadaS2($test, int $order): CustodyCase
{
    pdFotoS2($test, pdCasoS2($order)->id)->assertOk();
    $test->postJson('/api/custody/arrive', ['lines' => [['case_id' => pdCasoS2($order)->id, 'qty' => 1, 'condition' => 'bad']]])->assertOk();

    return pdCasoS2($order);
}

describe('revisión de la P1S2: lo dañado y lo perdido', function () {
    it('si el pedido se vuelve a mandar, no usa la pieza dañada que espera al dueño: toma otra del estante (trampa 1, GRAVE)', function () {
        pdPedidoS2(1, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        $danada = pdDanadaS2($this, 1);
        expect(pdStockS2())->toBe([20, 1]);

        $st = DB::table('statuses')->pluck('id', 'description');
        DB::table('orders')->where('id', 1)->update(['status_id' => $st['Asignar a agencia']]);
        DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => 1, 'to_status_id' => $st['Asignar a agencia'], 'user_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        app(OrderStock::class)->sync(Order::find(1));

        $danada->refresh();
        expect(pdStockS2())->toBe([19, 1])                     // el pedido tomó otra; la dañada sigue en revisión
            ->and($danada->status)->toBe('missing')->and($danada->damaged_at)->not->toBeNull()
            ->and($danada->owed_state)->toBeNull()             // la barra no le pregunta a la agencia por una pieza que sí llegó
            ->and(app(CustodyCases::class)->needsOwner()->pluck('id')->all())->toContain($danada->id);
        Sanctum::actingAs(User::find(1));
        $this->postJson("/api/custody/cases/{$danada->id}/decide", ['decision' => 'charge'])->assertOk();
        expect(pdStockS2())->toBe([18, 0]);
    });

    it('la agencia no puede cerrar por su cuenta lo que dijo que se perdió en la calle; el dueño sí (trampa 2)', function () {
        pdPedidoS2(1, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        Carbon::setTestNow('2026-12-08 09:10:00');
        $id = pdCasoS2(1)->id;
        Sanctum::actingAs(User::find(4));
        $this->postJson('/api/custody/answer', ['answers' => [['case_id' => $id, 'arrived' => false, 'reason' => 'lost_street']]])->assertOk();
        $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => $id, 'qty' => 1, 'condition' => 'good']]])->assertStatus(422)
            ->assertJson(['message' => 'Esa pieza la decide el dueño.']);
        expect(pdCasoS2(1)->status)->toBe('missing')->and(pdStockS2())->toBe([20, 1]);

        Sanctum::actingAs(User::find(1));
        $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => $id, 'qty' => 1, 'condition' => 'good']], 'note' => 'la trajo el motorizado'])->assertOk();
        expect(pdCasoS2(1)->status)->toBe('returned')->and(pdStockS2())->toBe([20, 0]);
    });

    it('«Por devolver» de «Piezas en la calle» no cuenta la dañada que el dueño dejó en «Esperar» (ya llegó), y la muestra con sus decisiones (trampa 11, fidelidad 4)', function () {
        pdPedidoS2(1, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        $danada = pdDanadaS2($this, 1);
        Sanctum::actingAs(User::find(1));
        $this->postJson("/api/custody/cases/{$danada->id}/decide", ['decision' => 'wait'])->assertOk();
        $data = $this->getJson('/api/custody/overview')->assertOk()->json('data');
        $row = collect($data['open'])->firstWhere('id', $danada->id);
        expect($data['scoreboard']['to_return'])->toBe(0)
            ->and($row)->toMatchArray(['damaged' => true])
            ->and(array_column($row['decisions'], 'label'))->toBe(['Está buena, a la venta', 'Pérdida', 'Descontar a la agencia', 'Esperar']);
    });

    it('la agencia no recibe las decisiones del dueño ni lo que debe el motorizado en su columna (trampa 6c)', function () {
        pdPedidoS2(1, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        pdDanadaS2($this, 1);
        $piece = pdColumnaS2($this)[0]['pieces'][0];
        expect($piece)->not->toHaveKeys(['decisions', 'decision', 'owed', 'photo_repeated', 'value', 'sale_value']);
    });

    it('una foto nueva reemplaza la anterior también en el disco; la misma foto en otro pedido se le avisa al dueño (trampa 5)', function () {
        pdPedidoS2(1, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        pdPedidoS2(2, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        $a = pdCasoS2(1)->id;
        $b = pdCasoS2(2)->id;
        Sanctum::actingAs(User::find(4));
        $foto = fn () => UploadedFile::fake()->image('pieza.jpg', 300, 200);
        $this->post("/api/custody/cases/{$a}/photo", ['photo' => $foto()], ['Accept' => 'application/json'])->assertOk();
        $primera = pdCasoS2(1)->photo_path;
        $this->post("/api/custody/cases/{$a}/photo", ['photo' => UploadedFile::fake()->image('otra.jpg', 320, 240)], ['Accept' => 'application/json'])->assertOk();
        expect(Storage::disk('local')->exists($primera))->toBeFalse()->and(Storage::disk('local')->exists(pdCasoS2(1)->photo_path))->toBeTrue()
            ->and(count(Storage::disk('local')->allFiles("custody/{$a}")))->toBe(1);

        // la misma foto que en el #1, en la pieza del #2
        $this->post("/api/custody/cases/{$a}/photo", ['photo' => $foto()], ['Accept' => 'application/json'])->assertOk();
        $this->post("/api/custody/cases/{$b}/photo", ['photo' => $foto()], ['Accept' => 'application/json'])->assertOk();
        expect(collect(pdCasoS2(2)->events)->last()['kind'])->toBe('photo_repeated');
        $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => $b, 'qty' => 1, 'condition' => 'bad']]])->assertOk();
        Sanctum::actingAs(User::find(1));
        $row = collect($this->getJson('/api/custody/overview')->json('data.to_decide'))->firstWhere('id', $b);
        expect($row['photo_repeated'])->toBeTrue();
        // la agencia no ve ese aviso en su justificante
        Sanctum::actingAs(User::find(4));
        expect(json_encode($this->getJson("/api/custody/cases/{$b}/statement")->json('data.history'), JSON_UNESCAPED_UNICODE))->not->toContain('misma foto');
    });

    it('la foto tiene un límite: 20 por minuto (trampa 5)', function () {
        pdPedidoS2(1, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        $id = pdCasoS2(1)->id;
        Sanctum::actingAs(User::find(4));
        foreach (range(1, 20) as $i) {
            $this->post("/api/custody/cases/{$id}/photo", ['photo' => UploadedFile::fake()->image("p{$i}.jpg", 20 + $i, 20)], ['Accept' => 'application/json'])->assertOk();
        }
        $this->post("/api/custody/cases/{$id}/photo", ['photo' => UploadedFile::fake()->image('p21.jpg', 60, 20)], ['Accept' => 'application/json'])->assertStatus(429);
    });

    it('«Tu día» dice lo de cada pieza: la dañada con «Está buena, a la venta» (fidelidad 7, regresiones 7)', function () {
        pdPedidoS2(1, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        pdDanadaS2($this, 1);
        $hoy = now()->toDateString();
        $o = \App\Services\Calendar\Rules\ReminderRules::occurrence('custody_missing', $hoy, $hoy, ['custody_missing' => app(CustodyCases::class)->ownerFacts()]);
        expect($o['details'])->toContain('La que llegó dañada: mira la foto y elige «Está buena, a la venta»')
            ->not->toContain('Para cada una: «Apareció»')->not->toContain('apartada');
    });
});

describe('revisión de la P1S2: la pieza de un cambio en la ventana del día siguiente (ALTA, las tres revisiones)', function () {
    it('«Sí, está aquí» sin marcarla dañada pide la foto, y con la foto se confirma (la ventana ya no traba a la agencia)', function () {
        pdPedidoS2(1, ['Asignar a agencia', 'En ruta', 'Entregado'], 'María');
        DB::table('orders')->where('id', 1)->update(['is_exchange' => true]);
        app(OrderStock::class)->intakeDefective(Order::find(1));
        $cambio = CustodyCase::where('order_id', 1)->where('kind', 'exchange')->sole();

        Carbon::setTestNow('2026-12-08 09:10:00');
        Sanctum::actingAs(User::find(4));
        expect(collect($this->getJson('/api/custody/morning')->assertOk()->json('data.pieces'))->pluck('id')->all())->toContain($cambio->id);
        $this->postJson('/api/custody/answer', ['answers' => [['case_id' => $cambio->id, 'arrived' => true, 'condition' => 'good']]])->assertStatus(422)
            ->assertJsonPath("errors.{$cambio->id}", 'Toma una foto de la pieza que se retiró en el cambio antes de confirmarla.');
        pdFotoS2($this, $cambio->id)->assertOk();
        $this->postJson('/api/custody/answer', ['answers' => [['case_id' => $cambio->id, 'arrived' => true, 'condition' => 'good']]])->assertOk();
        expect($cambio->fresh()->status)->toBe('returned')->and($this->getJson('/api/custody/morning')->json('data.pieces'))->toBe([]);
    });
});

describe('revisión de la P1S2: si el código llega antes que la migración (fidelidad 10)', function () {
    it('sin las columnas nuevas los pedidos se mueven igual; la migración sube, baja y vuelve a subir', function () {
        $migration = require database_path('migrations/2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases.php');
        $migration->down();
        expect(Schema::hasColumn('custody_cases', 'owed_out_due'))->toBeFalse()->and(Schema::hasColumn('custody_cases', 'damaged_at'))->toBeFalse();

        pdPedidoS2(1, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        $st = DB::table('statuses')->pluck('id', 'description');
        DB::table('orders')->where('id', 1)->update(['status_id' => $st['Asignar a agencia'], 'rider_name' => 'María', 'rider_at' => now()]);
        app(OrderStock::class)->sync(Order::find(1));
        expect(pdStockS2())->toBe([19, 0]);
        app(CustodyCases::class)->tick();
        app(CustodyCases::class)->overview();

        $migration->up();
        $migration->up(); // dos veces: no pasa nada
        expect(Schema::hasColumn('custody_cases', 'owed_out_due'))->toBeTrue()->and(Schema::hasColumn('custody_cases', 'photo_sha1'))->toBeTrue();
    });
});
