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
use App\Services\Inventory\HoldRelease;
use App\Services\Inventory\LedgerCheck;
use App\Services\Inventory\OrderStock;
use App\Services\Inventory\PuntoCero;
use App\Services\Inventory\Receipts;
use App\Services\Inventory\StockCounts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// .202 (dueño, 05/12/2026: "todo motorizado que salga con una orden tiene que regresar a la agencia con los productos que
// están en esa orden si no entregó… sí o sí"; "debe haber una forma de asegurarnos de que siempre se marque"): lo que salió
// con el motorizado vuelve «Por devolver» y solo vuelve a la venta cuando la agencia toca «Llegó»; al día siguiente, la
// ventana; vencido el plazo extra, cada hora a la agencia y después al dueño, que es el único que cierra lo que no vuelve.

beforeEach(function () {
    Carbon::setTestNow('2026-12-07 15:00:00'); // lunes
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('users', fn ($t) => [$t->id(), $t->string('names'), $t->string('email')->nullable(), $t->string('password')->default('x'),
        $t->unsignedBigInteger('role_id')->nullable(), $t->timestamp('deactivated_at')->nullable(),
        $t->time('agency_works_from')->nullable(), $t->time('agency_works_until')->nullable(), $t->json('agency_schedule')->nullable(), $t->timestamps()]);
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
        $t->unsignedBigInteger('agent_id')->nullable(), $t->unsignedBigInteger('agency_id')->nullable(), $t->unsignedBigInteger('warehouse_id')->nullable(),
        $t->timestamp('prepaid_at')->nullable(), $t->boolean('is_return')->default(false), $t->boolean('is_exchange')->default(false),
        $t->timestamp('cancelled_at')->nullable(), $t->dateTime('scheduled_for')->nullable(), $t->timestamps()]);
    Schema::create('order_products', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id')->nullable(),
        $t->string('size')->nullable(), $t->integer('quantity')->default(1), $t->timestamps()]);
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
    (require database_path('migrations/2026_12_14_171035_add_owed_to_custody_cases.php'))->up(); // revisión de la .224: lo que el motorizado todavía debe
    (require database_path('migrations/2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases.php'))->up(); // P1S2: la «Falta» apartada y lo dañado con foto
    // .206: «Descontar a la agencia» deja el descuento para su cierre
    Schema::create('agency_weekly_closures', fn ($t) => [$t->id(), $t->unsignedBigInteger('agency_id'), $t->date('period_start'), $t->date('period_end'),
        $t->string('status', 24)->default('pendiente_archivo'), $t->decimal('final_approved_total', 12, 2)->nullable(), $t->timestamps()]);
    (require database_path('migrations/2026_12_05_235500_create_agency_charges.php'))->up();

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
    DB::table('products')->insert([['id' => 50, 'title' => 'Solo Brillo'], ['id' => 60, 'title' => 'Comprimax']]);
    DB::table('product_variants')->insert([['id' => 601, 'product_id' => 60, 'title' => 'S', 'key' => 's'], ['id' => 602, 'product_id' => 60, 'title' => 'M', 'key' => 'm']]);
    DB::table('clients')->insert(['id' => 9, 'first_name' => 'Ana']);
    DB::table('inventories')->insert([['warehouse_id' => 2, 'product_id' => 50, 'quantity' => 20], ['warehouse_id' => 2, 'product_id' => 60, 'quantity' => 10]]);
    DB::table('inventory_variants')->insert([['warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 601, 'quantity' => 5], ['warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 602, 'quantity' => 5]]);
    DB::table('inventory_movements')->insert([
        ['product_id' => 50, 'to_warehouse_id' => 2, 'quantity' => 20, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
        ['product_id' => 60, 'to_warehouse_id' => 2, 'quantity' => 10, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
    ]);
    Setting::set(PuntoCero::SETTING, now()->subDay()->format('Y-m-d H:i:s'));
    $this->withoutMiddleware(EnforceAgencyChatGate::class);
});

afterEach(fn () => Carbon::setTestNow());

/** Un pedido de PYP con sus líneas [[producto, talla]] que pasa por estos estados, como en el sistema (el registro y el stock). */
function pdPedido(int $id, array $estados, array $lineas = [[50, null]]): Order
{
    $st = DB::table('statuses')->pluck('id', 'description');
    DB::table('orders')->insert(['id' => $id, 'name' => "#{$id}", 'status_id' => $st['Nuevo'], 'agency_id' => 4, 'client_id' => 9,
        'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
    foreach ($lineas as [$product, $variant]) {
        DB::table('order_products')->insert(['order_id' => $id, 'product_id' => $product, 'variant_id' => $variant, 'quantity' => 1]);
    }
    foreach ($estados as $estado) {
        pdPasa($id, $estado);
    }

    return Order::find($id);
}

function pdPasa(int $id, string $estado): void
{
    $st = DB::table('statuses')->pluck('id', 'description');
    DB::table('orders')->where('id', $id)->update(['status_id' => $st[$estado], 'updated_at' => now()]);
    DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $id, 'to_status_id' => $st[$estado], 'user_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
    app(OrderStock::class)->sync(Order::find($id));
}

/** [total, en revisión] de un producto en PYP. */
function pdStock(int $product = 50): array
{
    $i = DB::table('inventories')->where('warehouse_id', 2)->where('product_id', $product)->first();

    return [(int) $i->quantity, (int) $i->defective_stock];
}

function pdCaso(int $order, int $product = 50): CustodyCase
{
    return CustodyCase::where('order_id', $order)->where('product_id', $product)->firstOrFail();
}

describe('qué queda por devolver', function () {
    it('lo que salió con el motorizado vuelve «Por devolver» (no a la venta); lo que nunca salió, directo', function () {
        pdPedido(1, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Cancelado']);
        expect(pdStock())->toBe([20, 1]); // el total vuelve, pero en revisión: no se vende
        $c = pdCaso(1);
        expect($c->status)->toBe('pending')->and($c->why)->toBe('El pedido se canceló')->and($c->remaining())->toBe(1)
            ->and($c->due_at->format('Y-m-d H:i'))->toBe('2026-12-07 19:00')
            ->and($c->left_at)->not->toBeNull();

        pdPedido(2, ['Asignar a agencia', 'Cancelado']); // nunca salió de la bodega
        expect(pdStock())->toBe([20, 1])->and(CustodyCase::where('order_id', 2)->exists())->toBeFalse();

        Setting::set(PuntoCero::SETTING, ''); // antes del punto cero, como hoy
        pdPedido(3, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        expect(pdStock())->toBe([20, 1])->and(CustodyCase::where('order_id', 3)->exists())->toBeFalse();

        expect(collect(app(LedgerCheck::class)->findings())->pluck('key')->all())->toBe([]);
    });

    it('un pedido de varias piezas abre una por producto y talla; la tarjeta las junta', function () {
        pdPedido(1, ['Asignar a agencia', 'En ruta', 'Rechazado'], [[50, null], [60, 602]]);
        expect(CustodyCase::where('order_id', 1)->count())->toBe(2)->and(pdStock(60))->toBe([10, 1])
            ->and((int) DB::table('inventory_variants')->where('variant_id', 602)->value('defective_stock'))->toBe(1);

        Sanctum::actingAs(User::find(4));
        $cards = $this->getJson('/api/custody/agency')->assertOk()->json('data');
        expect($cards)->toHaveCount(1)->and($cards[0]['order'])->toBe('#1')->and($cards[0]['client'])->toBe('Ana')
            ->and($cards[0]['why'])->toBe('Rechazado en la puerta')->and(collect($cards[0]['pieces'])->pluck('size')->all())->toBe([null, 'M']);
    });

    it('si el pedido vuelve a salir, usa su misma pieza', function () {
        pdPedido(1, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        expect(pdStock())->toBe([20, 1]);
        pdPasa(1, 'En ruta');
        expect(pdStock())->toBe([19, 0])->and(pdCaso(1)->status)->toBe('reclaimed');
    });

    it('a las 48 horas, la pieza que estaba en la calle queda «Por devolver»', function () {
        pdPedido(1, ['Asignar a agencia', 'En ruta', 'Novedades']);
        DB::table('inventory_movements')->where('reference_type', 'Order')->update(['created_at' => now()->subHours(49)]);
        DB::table('order_tracking_comprehensive_logs')->update(['created_at' => now()->subHours(49)]);
        expect(app(HoldRelease::class)->run())->toBe(1)->and(pdStock())->toBe([20, 1])
            ->and(pdCaso(1)->why)->toBe('Pasaron 48 horas sin entregarse');
    });

    it('la pieza que retira la agencia en un cambio también se confirma', function () {
        $o = pdPedido(1, ['Asignar a agencia', 'En ruta', 'Entregado']);
        DB::table('orders')->where('id', 1)->update(['is_exchange' => true]);
        expect(app(OrderStock::class)->intakeDefective(Order::find(1)))->toBe(1);
        $c = CustodyCase::where('order_id', 1)->where('kind', 'exchange')->firstOrFail();
        expect($c->status)->toBe('pending');
        // P1S2 (S2): su «Llegó» pide la foto de la pieza (sus pruebas, en PerdidoYDanadoTest)
        expect(app(CustodyCases::class)->arrive($c, 1, false, 4)['ok'])->toBeFalse();
        DB::table('custody_cases')->where('id', $c->id)->update(['photo_path' => 'custody/x.jpg', 'photo_at' => now()]);
        app(CustodyCases::class)->arrive($c->fresh(), 1, false, 4);
        expect($c->fresh()->status)->toBe('returned')->and(pdStock())->toBe([20, 1]); // sigue en revisión: es la defectuosa
    });
});

describe('la agencia confirma', function () {
    it('«Llegó» la devuelve a la venta al instante; dañada queda en revisión; se deshace dentro del minuto', function () {
        pdPedido(1, ['Asignar a agencia', 'En ruta', 'Rechazado'], [[50, null], [60, 602]]);
        Sanctum::actingAs(User::find(4));
        $brillo = pdCaso(1, 50);
        $chaleco = pdCaso(1, 60);
        // P1S2 (S2): la dañada pide su foto (la agencia la sube antes; sus pruebas, en PerdidoYDanadoTest)
        DB::table('custody_cases')->where('id', $chaleco->id)->update(['photo_path' => 'custody/x.jpg', 'photo_at' => now()]);
        $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => $brillo->id, 'qty' => 1, 'condition' => 'good'], ['case_id' => $chaleco->id, 'qty' => 1, 'condition' => 'bad']]])->assertOk();

        expect(pdStock(50))->toBe([20, 0])->and(pdStock(60))->toBe([10, 1])
            ->and($brillo->fresh()->status)->toBe('returned')->and($chaleco->fresh()->quantity_damaged)->toBe(1)
            ->and($chaleco->fresh()->status)->toBe('missing'); // P1S2 (S2): la dañada la decide el dueño

        $this->postJson('/api/custody/undo', ['case_ids' => [$brillo->id]])->assertOk();
        expect(pdStock(50))->toBe([20, 1])->and($brillo->fresh()->status)->toBe('pending');

        $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => $brillo->id, 'qty' => 1, 'condition' => 'good']]])->assertOk();
        Carbon::setTestNow(now()->addSeconds(61));
        $this->postJson('/api/custody/undo', ['case_ids' => [$brillo->id]])->assertStatus(422);
        expect(collect(app(LedgerCheck::class)->findings())->pluck('key')->all())->toBe([]);
    });

    it('cada agencia solo toca lo suyo; el dueño confirma por la agencia con un motivo; nadie más que el dueño decide', function () {
        pdPedido(1, ['Asignar a agencia', 'En ruta', 'Cancelado']);
        $c = pdCaso(1);
        Sanctum::actingAs(User::find(5));
        $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => $c->id, 'qty' => 1, 'condition' => 'good']]])->assertStatus(403);
        expect($this->getJson('/api/custody/agency')->json('data'))->toBe([]);
        $this->postJson("/api/custody/cases/{$c->id}/decide", ['decision' => 'lost'])->assertStatus(403);

        Sanctum::actingAs(User::find(1));
        $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => $c->id, 'qty' => 1, 'condition' => 'good']]])->assertStatus(422);
        $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => $c->id, 'qty' => 1, 'condition' => 'good']], 'note' => 'la agencia me escribió'])->assertOk();
        expect($c->fresh()->status)->toBe('returned')->and(pdStock())->toBe([20, 0]);
    });

    it('«Revisar» no toca lo que está por devolver', function () {
        pdPedido(1, ['Asignar a agencia', 'En ruta', 'Cancelado']);
        Sanctum::actingAs(User::find(1));
        $this->postJson('/api/inventory/defective/resolve', ['warehouse_id' => 2, 'product_id' => 50, 'quantity' => 1, 'action' => 'restock'])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Por devolver'));
        expect(pdStock())->toBe([20, 1]);
    });
});

describe('la ventana del día siguiente, los recordatorios y el dueño', function () {
    it('al cierre avisa una vez; al día siguiente la ventana pregunta por cada pieza', function () {
        Notification::fake();
        pdPedido(1, ['Asignar a agencia', 'En ruta', 'Cancelado']);
        pdPedido(2, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        pdPedido(3, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        pdPedido(4, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        pdPedido(5, ['Asignar a agencia', 'En ruta', 'Rechazado']);

        Carbon::setTestNow('2026-12-07 19:05:00');
        expect(app(CustodyCases::class)->tick()['due'])->toBe(5);
        expect(app(CustodyCases::class)->tick()['due'])->toBe(0);
        Notification::assertSentToTimes(User::find(4), CustodyReminderNotification::class, 1);

        Carbon::setTestNow('2026-12-08 09:10:00');
        Sanctum::actingAs(User::find(4));
        expect($this->getJson('/api/custody/morning')->json('data.pieces'))->toHaveCount(5);
        $ids = fn ($o) => pdCaso($o)->id;
        $this->postJson('/api/custody/answer', ['answers' => [['case_id' => $ids(1), 'arrived' => false, 'reason' => 'other']]])->assertStatus(422); // "Otro" pide qué pasó
        $this->postJson('/api/custody/answer', ['answers' => [
            ['case_id' => $ids(1), 'arrived' => true, 'condition' => 'good'],
            ['case_id' => $ids(2), 'arrived' => false, 'reason' => 'rider_has'],
            ['case_id' => $ids(3), 'arrived' => false, 'reason' => 'lost_street'],
            ['case_id' => $ids(4), 'arrived' => false, 'reason' => 'client_has'],
            ['case_id' => $ids(5), 'arrived' => false, 'reason' => 'other', 'note' => 'el motorizado está enfermo'],
        ]])->assertOk();
        expect([pdCaso(1)->status, pdCaso(2)->status, pdCaso(3)->status, pdCaso(4)->status, pdCaso(5)->status])->toBe(['returned', 'extended', 'missing', 'extended', 'extended'])
            ->and(pdCaso(2)->extended_until->format('Y-m-d H:i'))->toBe('2026-12-08 19:00')
            ->and($this->getJson('/api/custody/morning')->json('data.pieces'))->toBe([]);
        // Lo perdido en la calle y lo que tiene el cliente le llegan al dueño en el momento
        expect(app(CustodyCases::class)->needsOwner()->pluck('order_id')->sort()->values()->all())->toBe([3, 4]);
    });

    it('vencido el plazo extra: cada hora a la agencia mientras trabaja, y al día siguiente al dueño', function () {
        Notification::fake();
        pdPedido(1, ['Asignar a agencia', 'En ruta', 'Cancelado']);
        Carbon::setTestNow('2026-12-08 09:10:00');
        app(CustodyCases::class)->answer(pdCaso(1), false, false, 'rider_has', null, 4);

        Carbon::setTestNow('2026-12-08 19:05:00');
        $out = app(CustodyCases::class)->tick();
        expect($out['late'])->toBe(1)->and($out['reminded'])->toBe(0); // ya cerró: no se le recuerda de noche
        Carbon::setTestNow('2026-12-09 09:00:00');
        expect(app(CustodyCases::class)->tick()['reminded'])->toBe(1);
        Carbon::setTestNow('2026-12-09 09:30:00');
        expect(app(CustodyCases::class)->tick()['reminded'])->toBe(0);
        Carbon::setTestNow('2026-12-09 10:00:00');
        expect(app(CustodyCases::class)->tick()['reminded'])->toBe(1);
        expect(pdCaso(1)->reminders)->toBe(2);

        // Al día siguiente de vencer, al dueño
        $hoy = now()->toDateString();
        $o = ReminderRules::occurrence('custody_missing', $hoy, $hoy, ['custody_missing' => app(CustodyCases::class)->ownerFacts()]);
        expect($o['title'])->toStartWith('1 pieza no ha vuelto a su agencia')->and($o['lines'][0]['value'])->toBe('PYP')
            ->and($o['lines'][0]['note'])->toContain('el motorizado todavía la tiene');
    });

    it('solo el dueño cierra lo que no vuelve: apareció, pérdida, descontar o esperar', function () {
        foreach ([1, 2, 3, 4] as $id) {
            pdPedido($id, ['Asignar a agencia', 'En ruta', 'Cancelado']);
        }
        expect(pdStock())->toBe([20, 4]);
        $custody = app(CustodyCases::class);
        $custody->decide(pdCaso(1), 'found', 1, null);
        $custody->decide(pdCaso(2), 'lost', 1, 'no apareció');
        $custody->decide(pdCaso(3), 'charge', 1, null);
        $custody->decide(pdCaso(4), 'wait', 1, null);

        expect([pdCaso(1)->status, pdCaso(2)->status, pdCaso(3)->status, pdCaso(4)->status])->toBe(['found', 'lost', 'charged', 'pending'])
            ->and(pdCaso(4)->wait_until->toDateString())->toBe('2026-12-09')
            ->and(pdStock())->toBe([18, 1]) // apareció vuelve a la venta; pérdida y descontar salen; esperar sigue por devolver
            ->and(DB::table('inventory_movements')->where('reference_type', \App\Http\Controllers\DefectiveStockController::REFERENCE)->where('movement_type', 'out')->count())->toBe(2);

        // En el día de pago, lo descontado sale en «Pagar a las agencias»
        expect(app(CustodyCases::class)->unreturnedByAgency()['PYP']['charged'])->toBe(1);
    });
});

// .218 (dueño, 09/12/2026: «No vamos a tener limpieza ni punto cero»; «con interruptor… solo por devolver… apruebo»)
describe('el interruptor de «Por devolver» sin el punto cero', function () {
    beforeEach(function () {
        Setting::set(PuntoCero::SETTING, '');
        Schema::create('inventory_audit_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('action'), $t->string('entity_type'),
            $t->unsignedBigInteger('entity_id')->nullable(), $t->json('before')->nullable(), $t->json('after')->nullable(), $t->string('reason', 500)->nullable(), $t->timestamp('created_at')->nullable()]);
    });

    it('apagado vuelve todo solo, como antes; encendido, lo que salió con el motorizado queda «Por devolver»', function () {
        pdPedido(1, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        expect(CustodyCase::where('order_id', 1)->exists())->toBeFalse()->and(pdStock())->toBe([20, 0]);

        Sanctum::actingAs(User::find(4));                       // la agencia no lo puede encender
        $this->postJson('/api/custody/switch', ['on' => true])->assertForbidden();
        Sanctum::actingAs(User::find(1));
        $this->getJson('/api/custody/overview')->assertOk()->assertJsonPath('data.switch.on', false);
        $this->postJson('/api/custody/switch', ['on' => true])->assertOk()->assertJsonPath('data.on', true)->assertJsonPath('data.by_punto_cero', false);
        expect(DB::table('inventory_audit_logs')->where('action', 'custody_returns_on')->count())->toBe(1);

        pdPedido(2, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        expect(pdCaso(2)->status)->toBe('pending')->and(pdStock())->toBe([20, 1]);
        pdPedido(3, ['Asignar a agencia', 'Cancelado']);       // nunca salió de la bodega: directo
        expect(CustodyCase::where('order_id', 3)->exists())->toBeFalse();

        // Lo demás sigue esperando el punto cero: lo que llega no se cuenta, nada se suelta a las 48 horas, «Programado» guarda su pieza
        expect(Receipts::needsCount(2))->toBeFalse()->and(StockCounts::enabled())->toBeFalse();
        pdPedido(4, ['Asignar a agencia', 'Programado para otro dia']);
        DB::table('inventory_movements')->where('reference_id', 4)->update(['created_at' => now()->subHours(49)]);
        expect(app(HoldRelease::class)->run())->toBe(0)->and((int) app(OrderStock::class)->held(Order::find(4))->sum('quantity'))->toBe(1);

        // Apagado otra vez: lo que ya estaba por devolver sigue; lo nuevo vuelve solo
        $this->postJson('/api/custody/switch', ['on' => false])->assertOk()->assertJsonPath('data.on', false);
        expect(pdCaso(2)->status)->toBe('pending');
        pdPedido(5, ['Asignar a agencia', 'En ruta', 'Rechazado']);
        expect(CustodyCase::where('order_id', 5)->exists())->toBeFalse();
    });

    it('la revisión de la noche ya no avisa los apartados viejos de pedidos cerrados; los nuevos sí', function () {
        $cerrar = fn (int $id) => DB::table('orders')->where('id', $id)->update(['status_id' => DB::table('statuses')->where('description', 'Cancelado')->value('id')]);
        $aviso = fn () => collect(app(LedgerCheck::class)->findings())->firstWhere('key', 'hold_closed|2')['size'] ?? 0;
        pdPedido(6, ['Asignar a agencia']);
        $cerrar(6);                                              // el error viejo: cancelado sin devolver su pieza
        expect($aviso())->toBe(0);
        Carbon::setTestNow('2026-12-11 10:00:00');
        pdPedido(7, ['Asignar a agencia']);
        $cerrar(7);                                              // uno nuevo: sí se avisa
        expect($aviso())->toBe(1);
        Setting::set(PuntoCero::SETTING, now()->format('Y-m-d H:i:s'));
        expect($aviso())->toBe(2);                               // con el punto cero se avisan todos, como antes
    });
});

// n8n-6 · Feriados (dueño, 15/12/2026: «No voy a trabajar ninguno de los 4 días de los feriados que tocan, es decir, ni 24, ni
// 25, ni 31, ni primero»): ni las vendedoras ni las agencias trabajan. Para «Por devolver» un feriado es como un domingo: no
// cuenta para el plazo, no se le recuerda nada a la agencia y «Tu día» no avisa lo que sigue en la calle.
describe('n8n-6: un feriado no castiga a la agencia', function () {
    beforeEach(function () {
        Setting::set(\App\Services\Business\Holidays::SETTING, ['2026-12-24', '2026-12-25', '2026-12-31', '2027-01-01']);
        \App\Services\Business\Holidays::forget();
    });

    it('lo que vuelve el 23 de noche vence el sábado 26 al cierre (no el 24)', function () {
        Carbon::setTestNow('2026-12-23 20:00:00');
        pdPedido(1, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Cancelado']);
        expect(pdCaso(1)->due_at->format('Y-m-d H:i'))->toBe('2026-12-26 19:00');
    });

    it('vencido el plazo extra: los feriados no se le recuerda cada hora; el sábado 26 sí', function () {
        Notification::fake();
        Carbon::setTestNow('2026-12-22 15:00:00');
        pdPedido(1, ['Asignar a agencia', 'En ruta', 'Cancelado']);
        Carbon::setTestNow('2026-12-23 09:10:00');
        app(CustodyCases::class)->answer(pdCaso(1), false, false, 'rider_has', null, 4);
        expect(pdCaso(1)->extended_until->format('Y-m-d H:i'))->toBe('2026-12-23 19:00');

        Carbon::setTestNow('2026-12-23 19:05:00');
        expect(app(CustodyCases::class)->tick()['late'])->toBe(1);
        foreach (['2026-12-24 09:00:00', '2026-12-24 15:00:00', '2026-12-25 10:00:00'] as $at) {
            Carbon::setTestNow($at);
            expect(app(CustodyCases::class)->tick()['reminded'])->toBe(0);
        }
        Carbon::setTestNow('2026-12-26 09:00:00');
        expect(app(CustodyCases::class)->tick()['reminded'])->toBe(1)->and(pdCaso(1)->reminders)->toBe(1);
    });

    // Revisión de la n8n-6: el día sin responder (pending → «Vencida») no cuenta los feriados. Antes, lo que vencía el 23 a las
    // 19:00 pasaba a «Vencida» el 24 a las 19:15 y el 26 la agencia perdía el plazo extra, se le retenía la pieza desde el 25
    // y el motorizado amanecía frenado, sin un solo día de trabajo para responder
    it('lo que vencía el 23 a las 19:00 no pasa a «Vencida» en los feriados: el 26 la agencia gana el plazo extra', function () {
        Notification::fake();
        Carbon::setTestNow('2026-12-23 10:00:00');
        pdPedido(1, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta']);
        Carbon::setTestNow('2026-12-23 15:00:00');
        pdPasa(1, 'Cancelado');
        expect(pdCaso(1)->due_at->format('Y-m-d H:i'))->toBe('2026-12-23 19:00');

        Carbon::setTestNow('2026-12-23 19:05:00');
        expect(app(CustodyCases::class)->tick()['due'])->toBe(1);
        // el aviso del cierre no dice «Mañana» (es feriado): dice el día en que se le pregunta
        Notification::assertSentTo(User::find(4), CustodyReminderNotification::class,
            fn ($n) => str_contains($n->toArray(User::find(4))['message'], 'El sábado 26/12, al abrir el sistema, te preguntamos'));
        foreach (['2026-12-24 19:15:00', '2026-12-25 05:00:00', '2026-12-25 19:15:00', '2026-12-26 05:00:00', '2026-12-26 09:00:00'] as $at) {
            Carbon::setTestNow($at);
            expect(app(CustodyCases::class)->tick()['late'])->toBe(0)
                ->and(pdCaso(1)->status)->toBe('pending')
                ->and(\App\Services\Inventory\AgencyHolds::isOverdue(pdCaso(1)))->toBeFalse(); // no se retiene
        }

        Carbon::setTestNow('2026-12-26 09:10:00');
        expect(app(CustodyCases::class)->answer(pdCaso(1), false, false, 'rider_has', null, 4)['message'])->toBe('Anotado: tiene plazo hasta el cierre de hoy.')
            ->and(pdCaso(1)->status)->toBe('extended')
            ->and(pdCaso(1)->extended_until->format('Y-m-d H:i'))->toBe('2026-12-26 19:00');
    });

    it('sin respuesta, vence al pasar el día de trabajo que sigue al feriado (el 26 a las 19:00; el 30 → el 2/1)', function () {
        Notification::fake();
        Carbon::setTestNow('2026-12-23 15:00:00');
        pdPedido(1, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Cancelado']);
        Carbon::setTestNow('2026-12-26 19:00:00');
        expect(app(CustodyCases::class)->tick()['late'])->toBe(0);
        Carbon::setTestNow('2026-12-26 19:15:00');
        expect(app(CustodyCases::class)->tick()['late'])->toBe(1)->and(pdCaso(1)->status)->toBe('late');

        expect(CustodyCases::lateAt(Carbon::parse('2026-12-30 19:00:00'))->format('Y-m-d H:i'))->toBe('2027-01-02 19:00')
            ->and(CustodyCases::lateAt(Carbon::parse('2026-12-14 19:00:00'))->format('Y-m-d H:i'))->toBe('2026-12-15 19:00') // un día normal: como siempre
            ->and(CustodyCases::lateAt(Carbon::parse('2026-12-19 19:00:00'))->format('Y-m-d H:i'))->toBe('2026-12-20 19:00'); // el domingo no cambia
    });

    it('«N pedidos siguen en la calle» no sale en «Tu día» un feriado; vuelve el siguiente día de trabajo', function () {
        Carbon::setTestNow('2026-12-23 10:00:00');
        pdPedido(1, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta']);
        Carbon::setTestNow('2026-12-24 10:00:00');
        expect(array_column(app(HoldRelease::class)->streetOverdue(), 'id'))->toBe([1])
            ->and(app(HoldRelease::class)->streetToRemind())->toBe([]);
        Carbon::setTestNow('2026-12-26 10:00:00');
        expect(array_column(app(HoldRelease::class)->streetToRemind(), 'id'))->toBe([1]);
    });
});
