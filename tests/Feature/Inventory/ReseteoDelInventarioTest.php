<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\CustodyCase;
use App\Models\Setting;
use App\Models\StockCount;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\LedgerCheck;
use App\Services\Inventory\InventoryReset;
use App\Services\Inventory\OrderStock;
use App\Services\Inventory\PuntoCero;
use App\Services\Inventory\StockCounts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

// El reseteo del inventario (dueño, 23/12/2026): el cierre de las 11:30 p. m. y el inventario completo, solos (Inventory\InventoryReset).

beforeEach(function () {
    Carbon::setTestNow('2026-12-12 19:30:00'); // sábado
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('users', fn ($t) => [$t->id(), $t->string('names'), $t->string('email')->nullable(), $t->string('password')->default('x'),
        $t->unsignedBigInteger('role_id')->nullable(), $t->timestamp('deactivated_at')->nullable(),
        $t->time('agency_works_from')->nullable(), $t->time('agency_works_until')->nullable(), $t->json('agency_schedule')->nullable(), $t->timestamps()]);
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title')->nullable(), $t->string('name')->nullable(), $t->string('showable_name')->nullable(), $t->timestamps()]);
    Schema::create('product_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('title'), $t->string('key'),
        $t->boolean('is_active')->default(true), $t->timestamps()]);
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
    Schema::create('inventory_audit_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('action'), $t->string('entity_type'),
        $t->unsignedBigInteger('entity_id')->nullable(), $t->json('before')->nullable(), $t->json('after')->nullable(), $t->string('reason', 500)->nullable(), $t->timestamp('created_at')->nullable()]);
    Schema::create('inventory_transfers', fn ($t) => [$t->id(), $t->unsignedBigInteger('from_warehouse_id'), $t->unsignedBigInteger('to_warehouse_id'),
        $t->string('status')->default('pending'), $t->unsignedBigInteger('purchase_id')->nullable(), $t->string('notes', 500)->nullable(),
        $t->timestamp('dispatched_at')->nullable(), $t->unsignedBigInteger('dispatched_by')->nullable(), $t->timestamp('received_at')->nullable(),
        $t->unsignedBigInteger('received_by')->nullable(), $t->timestamp('cancelled_at')->nullable(), $t->unsignedBigInteger('cancelled_by')->nullable(),
        $t->string('cancel_reason', 500)->nullable(), $t->unsignedBigInteger('created_by')->nullable(), $t->timestamps()]);
    Schema::create('inventory_transfer_lines', fn ($t) => [$t->id(), $t->unsignedBigInteger('transfer_id'), $t->unsignedBigInteger('product_id'),
        $t->unsignedBigInteger('variant_id')->nullable(), $t->integer('quantity'), $t->unsignedBigInteger('dispatch_movement_id')->nullable(),
        $t->unsignedBigInteger('receive_movement_id')->nullable(), $t->timestamps()]);
    Schema::create('suppliers', fn ($t) => [$t->id(), $t->string('name'), $t->boolean('is_active')->default(true), $t->timestamps()]);
    Schema::create('inventory_purchases', fn ($t) => [$t->id(), $t->unsignedBigInteger('supplier_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('warehouse_id'),
        $t->integer('quantity'), $t->decimal('total_amount', 14, 2), $t->string('currency', 5), $t->decimal('rate', 14, 4)->default(1), $t->decimal('total_usd', 14, 2),
        $t->decimal('unit_cost_usd', 14, 4), $t->string('payment_type', 10)->nullable(), $t->timestamp('purchased_at')->nullable(), $t->date('due_date')->nullable(),
        $t->string('terms', 500)->nullable(), $t->string('receipt_path')->nullable(), $t->text('notes')->nullable(), $t->unsignedBigInteger('created_by')->nullable(),
        $t->string('status', 20)->default('received'), $t->date('expected_at')->nullable(), $t->timestamp('received_at')->nullable(), $t->integer('expected_quantity')->nullable(),
        $t->decimal('expected_total_amount', 14, 2)->nullable(), $t->json('expected_variants')->nullable(), $t->timestamp('cancelled_at')->nullable(),
        $t->unsignedBigInteger('cancelled_by')->nullable(), $t->string('cancel_reason', 500)->nullable(), $t->timestamps()]);
    Schema::create('accounts_payable', fn ($t) => [$t->id(), $t->string('payee_type', 20), $t->unsignedBigInteger('supplier_id')->nullable(), $t->unsignedBigInteger('agency_id')->nullable(),
        $t->string('payee_name')->nullable(), $t->string('source_type', 30)->nullable(), $t->unsignedBigInteger('source_id')->nullable(), $t->string('description'),
        $t->string('currency', 5), $t->decimal('amount', 14, 2), $t->decimal('rate', 14, 4)->default(1), $t->decimal('amount_usd', 14, 2), $t->decimal('paid_amount', 14, 2)->default(0),
        $t->decimal('paid_usd', 14, 2)->default(0), $t->date('issued_at'), $t->date('due_date')->nullable(), $t->string('terms', 500)->nullable(),
        $t->unsignedBigInteger('created_by')->nullable(), $t->timestamps()]);
    Schema::create('financial_audit_logs', fn ($t) => [$t->id(), $t->string('action', 40), $t->string('subject_type', 40), $t->unsignedBigInteger('subject_id')->nullable(),
        $t->json('before')->nullable(), $t->json('after')->nullable(), $t->string('reason', 500)->nullable(), $t->unsignedBigInteger('user_id')->nullable(), $t->timestamp('created_at')->nullable()]);
    Schema::create('orders', fn ($t) => [$t->id(), $t->string('name')->nullable(), $t->unsignedBigInteger('status_id')->nullable(), $t->unsignedBigInteger('agency_id')->nullable(),
        $t->unsignedBigInteger('warehouse_id')->nullable(), $t->timestamps()]);
    Schema::create('order_products', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id')->nullable(),
        $t->integer('quantity')->default(1), $t->timestamps()]);
    Schema::create('notifications', fn ($t) => [$t->uuid('id')->primary(), $t->string('type'), $t->morphs('notifiable'), $t->text('data'), $t->timestamp('read_at')->nullable(), $t->timestamps()]);
    Schema::create('logistics_orders', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('rider_id')->nullable(),
        $t->unsignedBigInteger('pickup_rider_id')->nullable(), $t->timestamp('departed_at')->nullable(), $t->string('status')->nullable(), $t->timestamps()]);
    Schema::create('order_tracking_comprehensive_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('from_status_id')->nullable(),
        $t->unsignedBigInteger('to_status_id'), $t->unsignedBigInteger('seller_id')->nullable(), $t->unsignedBigInteger('user_id')->nullable(),
        $t->boolean('was_unassigned')->default(false), $t->boolean('was_reassigned')->default(false), $t->unsignedBigInteger('previous_seller_id')->nullable(),
        $t->text('description')->nullable(), $t->timestamps()]);
    Schema::create('order_activity_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id')->nullable(),
        $t->string('actor_role')->nullable(), $t->string('action'), $t->text('description')->nullable(), $t->text('properties')->nullable(), $t->timestamps()]);
    (require database_path('migrations/2026_12_05_210000_create_custody_cases_table.php'))->up(); // .202
    (require database_path('migrations/2026_12_14_171035_add_owed_to_custody_cases.php'))->up(); // revisión de la .224: lo que el motorizado todavía debe
    (require database_path('migrations/2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases.php'))->up(); // P1S2: la «Falta» apartada y lo dañado con foto
    (require database_path('migrations/2026_12_05_230000_add_signed_receipts.php'))->up();         // .204
    (require database_path('migrations/2026_12_05_235000_create_stock_counts.php'))->up();

    foreach (['Nuevo', 'Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Entregado', 'Cancelado'] as $i => $name) {
        DB::table('statuses')->insert(['id' => $i + 1, 'description' => $name]);
    }
    DB::table('roles')->insert([['id' => 1, 'description' => 'Admin'], ['id' => 4, 'description' => 'Agencia']]);
    // PYP trabaja de lunes a sábado de 9 a 7; el domingo no
    $week = json_encode(array_fill_keys(range(1, 6), ['09:00', '19:00']) + [7 => null]);
    DB::table('users')->insert([['id' => 1, 'names' => 'Dueño', 'email' => 'a@x', 'role_id' => 1, 'agency_schedule' => null], ['id' => 4, 'names' => 'PYP', 'email' => 'p@x', 'role_id' => 4, 'agency_schedule' => $week],
        ['id' => 5, 'names' => 'Dalgo', 'email' => 'd@x', 'role_id' => 4, 'agency_schedule' => null]]);
    DB::table('warehouse_types')->insert([['id' => 1, 'code' => 'MAIN'], ['id' => 2, 'code' => 'AGENCY'], ['id' => 3, 'code' => 'TRANSIT']]);
    DB::table('warehouses')->insert([
        ['id' => 1, 'warehouse_type_id' => 1, 'code' => 'MAIN-001', 'name' => 'Almacén Principal', 'is_main' => true, 'user_id' => null, 'city_id' => null],
        ['id' => 2, 'warehouse_type_id' => 2, 'code' => 'AG-PYP', 'name' => 'Bodega Agencia: PYP', 'is_main' => false, 'user_id' => 4, 'city_id' => 1],
        ['id' => 3, 'warehouse_type_id' => 2, 'code' => 'AG-DALGO', 'name' => 'Bodega Agencia: Dalgo', 'is_main' => false, 'user_id' => 5, 'city_id' => 2],
        ['id' => 9, 'warehouse_type_id' => 3, 'code' => Warehouse::TRANSIT_CODE, 'name' => 'En tránsito', 'is_main' => false, 'user_id' => null, 'city_id' => null],
    ]);
    (new ReflectionProperty(Warehouse::class, 'transitId'))->setValue(null, null);
    DB::table('products')->insert([['id' => 50, 'title' => 'Solo Brillo'], ['id' => 60, 'title' => 'Comprimax'], ['id' => 70, 'title' => 'Releev']]);
    DB::table('product_variants')->insert([['id' => 601, 'product_id' => 60, 'title' => 'S', 'key' => 's'], ['id' => 602, 'product_id' => 60, 'title' => 'M', 'key' => 'm']]);
    // PYP: 20 Solo Brillo, 10 Comprimax (5 S y 5 M) y Releev en 0; el principal, 30 Solo Brillo. Con sus entradas (el libro cuadra)
    DB::table('inventories')->insert([['warehouse_id' => 2, 'product_id' => 50, 'quantity' => 20], ['warehouse_id' => 2, 'product_id' => 60, 'quantity' => 10],
        ['warehouse_id' => 2, 'product_id' => 70, 'quantity' => 0], ['warehouse_id' => 1, 'product_id' => 50, 'quantity' => 30]]);
    DB::table('inventory_variants')->insert([['warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 601, 'quantity' => 5], ['warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 602, 'quantity' => 5]]);
    DB::table('inventory_movements')->insert([
        ['product_id' => 50, 'to_warehouse_id' => 2, 'quantity' => 20, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
        ['product_id' => 60, 'to_warehouse_id' => 2, 'quantity' => 10, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
        ['product_id' => 50, 'to_warehouse_id' => 1, 'quantity' => 30, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
    ]);
    if (!Schema::hasColumn('custody_cases', 'rider_name')) {
        Schema::table('custody_cases', fn ($t) => $t->string('rider_name')->nullable());
    }
    Setting::set(PuntoCero::SETTING, now()->subDays(3)->format('Y-m-d H:i:s'));
    $this->withoutMiddleware(EnforceAgencyChatGate::class);
    Sanctum::actingAs(User::find(1));
});

afterEach(fn () => Carbon::setTestNow());

function riPlan(): void
{
    DB::table('settings')->where('key', PuntoCero::SETTING)->delete(); // como en el real: sin punto cero
    Setting::set(InventoryReset::SETTING, ['close_at' => '2026-12-23 23:30:00', 'count_at' => '2026-12-24 07:00:00', 'due_at' => '2026-12-24 20:00:00']);
}

function riTick(string $at): array
{
    Carbon::setTestNow($at);

    return app(InventoryReset::class)->tick();
}

function riStock(int $p, ?int $v = null): array
{
    $row = $v ? DB::table('inventory_variants')->where('warehouse_id', 2)->where('variant_id', $v)->first() : DB::table('inventories')->where('warehouse_id', 2)->where('product_id', $p)->first();

    return [(int) $row->quantity, (int) $row->defective_stock];
}

it('sin fechas no hace nada; con ellas, cada paso sale una sola vez y a su hora', function () {
    expect(app(InventoryReset::class)->tick())->toMatchArray(['closed' => null, 'opened' => 0]);
    riPlan();
    expect(riTick('2026-12-23 20:00:00'))->toMatchArray(['closed' => null, 'opened' => 0])
        ->and(riTick('2026-12-23 23:30:00')['closed'])->not->toBeNull()
        ->and(riTick('2026-12-23 23:35:00')['closed'])->toBeNull()
        ->and(riTick('2026-12-24 06:55:00')['opened'])->toBe(0)
        ->and(riTick('2026-12-24 07:00:00')['opened'])->toBe(1)      // Dalgo no tiene nada que contar
        ->and(riTick('2026-12-24 07:05:00'))->toMatchArray(['opened' => 0, 'reminded' => 0])
        ->and(riTick('2026-12-24 08:05:00')['reminded'])->toBe(1)
        ->and(riTick('2026-12-24 08:10:00')['reminded'])->toBe(0)
        ->and(StockCount::where('kind', 'reset')->count())->toBe(1);
});

it('si el servidor estuvo caído toda la noche, el cierre ya no corre al día siguiente', function () {
    riPlan();
    expect(riTick('2026-12-24 09:00:00')['closed'])->toBeNull();
});

it('todo lo que está en revisión pasa a bueno, también lo que tenía una tarjeta abierta; una sola vez', function () {
    riPlan();
    $stock = app(OrderStock::class);
    $stock->intoReview(2, 50, null, 4, 'revisar');
    $stock->intoReview(2, 60, 601, 3, 'revisar');
    DB::table('orders')->insert(['id' => 1, 'name' => '#1', 'status_id' => 6, 'agency_id' => 4]);
    $base = ['order_id' => 1, 'warehouse_id' => 2, 'agency_id' => 4, 'quantity' => 1];
    CustodyCase::create($base + ['kind' => 'return', 'product_id' => 60, 'variant_id' => 601, 'status' => 'pending']);      // con el motorizado
    CustodyCase::create($base + ['kind' => 'count_short', 'product_id' => 50, 'status' => 'missing']);                         // faltó en un conteo
    CustodyCase::create($base + ['kind' => 'return', 'product_id' => 50, 'status' => 'missing', 'damaged_at' => now()]);      // llegó dañada
    CustodyCase::create($base + ['kind' => 'return', 'product_id' => 50, 'status' => 'returned', 'owed_state' => 'missing', 'owed_qty' => 1, 'owed_held' => 1]);
    expect(riTick('2026-12-23 12:00:00')['good'])->toBe(7)
        ->and(riStock(50))->toBe([20, 0])->and(riStock(60, 601))->toBe([5, 0])->and(riStock(60))->toBe([10, 0])
        ->and(CustodyCase::whereIn('status', CustodyCases::OPEN)->count())->toBe(0)
        ->and(CustodyCase::where('owed_state', 'missing')->count())->toBe(0)
        ->and(array_filter(app(LedgerCheck::class)->findings(), fn ($f) => str_starts_with($f['key'], 'ledger|')))->toBe([]);

    // Al abrir el conteo se le vuelve a preguntar solo por la que podía tener un motorizado (la dañada y la que faltó en un conteo, no)
    $riders = Setting::get(InventoryReset::STATE)['cases']['riders'];
    expect(array_map('intval', array_values($riders)))->toBe([1])->and(app(InventoryReset::class)->askAgain($riders))->toBe(1);
    $case = CustodyCase::where('status', 'pending')->sole();
    expect($case->variant_id)->toBe(601)->and($case->remaining())->toBe(1)->and(riStock(60, 601))->toBe([5, 1])
        ->and(app(InventoryReset::class)->askAgain($riders))->toBe(0);
    expect(app(CustodyCases::class)->arrive($case, 1, false, 4)['ok'])->toBeTrue()->and(riStock(60, 601))->toBe([5, 0]);

    // También lo que la agencia contó de menos al recibir una compra (los 60 Cervimax)
    $stock->intoReview(2, 50, null, 2, 'faltó al recibir');
    CustodyCase::create(['quantity' => 2] + $base + ['kind' => 'purchase_short', 'product_id' => 50, 'status' => 'pending']);
    DB::table('settings')->where('key', InventoryReset::STATE)->delete();
    expect(riTick('2026-12-23 12:02:00')['good'])->toBe(2)->and(riStock(50))->toBe([20, 0])
        ->and(Setting::get(InventoryReset::STATE)['cases']['riders'])->toBe([]);

    // Lo que un motorizado deba después sigue su camino normal: no se da por bueno solo
    $stock->intoReview(2, 50, null, 1, 'no volvió');
    CustodyCase::create($base + ['kind' => 'return', 'product_id' => 50, 'status' => 'pending']);
    expect(riTick('2026-12-23 12:05:00')['good'])->toBe(0)->and(riStock(50))->toBe([20, 1]);
});

it('una talla nunca dice más de lo que queda del producto: un pedido sin talla ya apartó esas piezas', function () {
    DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 60)->update(['quantity' => 3]); // 10 menos 7 vendidas sin decir la talla
    expect(App\Services\Inventory\CityStock::bestByVariant([2], [601, 602]))->toBe([601 => 3, 602 => 3])
        ->and(app(App\Services\Inventory\CityStock::class)->bestVariantStock([2], 601))->toBe(3)
        ->and(App\Services\Inventory\CityStock::bestByVariant([], [601]))->toBe([]);
    $row = app(App\Services\Inventory\CityStock::class)->forWarehouses([2], [60])[0];
    expect($row['total'])->toBe(3)->and(array_column($row['variants'], 'available'))->toBe([3, 3]);
});

it('la agencia cuenta a ciegas; si no cuadra ve el número y las pistas; se acepta solo, sin faltantes para el dueño', function () {
    riPlan();
    DB::table('inventories')->where('warehouse_id', 2)->update(['verified_at' => now()]);
    riTick('2026-12-24 07:00:00');
    $card = app(StockCounts::class)->forAgency(4)[0];
    expect($card['label'])->toBe('Inventario completo')->and(json_encode($card))->not->toContain('expected')
        ->and(array_column($card['others'], 'product'))->toBe(['Releev']);
    Sanctum::actingAs(User::find(4));
    $send = fn (array $rows) => $this->postJson("/api/stock-counts/{$card['id']}/submit", ['signed' => true,
        'counts' => array_map(fn ($r) => ['product_id' => $r[0], 'variant_id' => $r[1], 'quantity' => $r[2]], $rows)]);

    // Releev no estaba en la lista (el sistema decía 0) y la agencia lo tiene
    $send([[50, null, 20], [60, 601, 4], [60, 602, 6], [70, null, 2]])->assertOk()->assertJsonPath('data.status', 'recount');
    $again = app(StockCounts::class)->forAgency(4)[0];
    expect(array_column($again['products'], 'product'))->toBe(['Comprimax', 'Releev'])
        ->and($again['products'][0]['sizes'][0])->toMatchArray(['size' => 'S', 'expected' => 5, 'counted' => 4])
        ->and($again['products'][0]['hints'][0])->toContain('Falta en S y sobra en M');

    $send([[60, 601, 5], [60, 602, 5], [70, null, 2]])->assertOk()->assertJsonPath('data.status', 'accepted');
    expect(riStock(50)[0])->toBe(20)->and(riStock(60)[0])->toBe(10)->and(riStock(70)[0])->toBe(2)
        ->and(CustodyCase::where('kind', 'count_short')->count())->toBe(0)
        ->and(DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 50)->value('verified_source'))->toBe('count');
});

it('no se firma con piezas de motorizados sin contestar, y la ventana de la mañana pregunta por todas', function () {
    riPlan();
    riTick('2026-12-24 07:00:00');
    CustodyCase::create(['kind' => 'return', 'order_id' => 1, 'warehouse_id' => 2, 'agency_id' => 4, 'product_id' => 50, 'quantity' => 1, 'status' => 'pending', 'due_at' => '2026-12-24 19:00:00', 'left_at' => now()]);
    $count = StockCount::where('kind', 'reset')->firstOrFail();
    $rows = [['product_id' => 50, 'variant_id' => null, 'quantity' => 20], ['product_id' => 60, 'variant_id' => 601, 'quantity' => 5], ['product_id' => 60, 'variant_id' => 602, 'quantity' => 5]];
    expect(fn () => app(StockCounts::class)->submit($count, $rows, 4, null))->toThrow(ValidationException::class, 'Primero contesta en «Por recibir»');
    expect(app(CustodyCases::class)->morning(4)['pieces'])->toHaveCount(1);
    app(CustodyCases::class)->answer(CustodyCase::first(), false, false, array_key_first(CustodyCases::REASONS), 'x', 4);
    expect(app(StockCounts::class)->submit($count, $rows, 4, null)->status)->not->toBe('open');
});

it('ningún otro conteo borra el inventario sin firmar: ni el del sábado, ni el pedido, ni uno parcial del dueño', function () {
    $counts = app(StockCounts::class);
    $open = fn (int $w) => $counts->open($w, 'reset', now()->subHours(3), now()->subHour(), [50]);
    $reset = $open(2);
    $counts->tick(); // sábado 19:30: la hora del conteo de la semana
    expect($reset->fresh()->status)->toBe('open')->and(StockCount::where('warehouse_id', 2)->where('kind', 'weekly')->exists())->toBeFalse()
        ->and(StockCount::where('warehouse_id', 3)->where('kind', 'weekly')->exists())->toBeTrue();
    expect($counts->requestSpot(2, [50, 60], 'x')->id)->toBe($reset->id)->and($reset->lines()->where('product_id', 60)->count())->toBe(2);
    $counts->ownerEntry(2, [['product_id' => 50, 'variant_id' => null, 'quantity' => 20]], 'x', 1);
    expect($reset->fresh()->status)->toBe('open');
    // El dueño anotó todo lo que faltaba: la ciudad ya no espera
    $counts->ownerEntry(2, [['product_id' => 50, 'variant_id' => null, 'quantity' => 20], ['product_id' => 60, 'variant_id' => 601, 'quantity' => 5], ['product_id' => 60, 'variant_id' => 602, 'quantity' => 5]], 'x', 1);
    expect($reset->fresh()->status)->toBe('cancelled')->and(app(\App\Services\Inventory\InventoryPause::class)->agencies())->toBe([]);
});

it('en la pregunta final la agencia ve lo que tiene y corrige solo lo que cambió: el stock queda así, sin faltantes, y el dueño se entera', function () {
    DB::table('settings')->where('key', PuntoCero::SETTING)->delete();
    $reset = StockCount::create(['warehouse_id' => 2, 'agency_id' => 4, 'kind' => 'reset', 'status' => 'accepted', 'opens_at' => now()->subHours(5), 'due_at' => now(), 'accepted_at' => now()->subHour(), 'accuracy' => 80]);
    DB::table('inventories')->where('warehouse_id', 2)->update(['verified_at' => now()->subHour()]); // ya ciertos: lo que falte no se le cobra
    Sanctum::actingAs(User::find(4));
    $list = collect($this->getJson('/api/stock-counts/ready/amounts')->assertOk()->json('data'))->keyBy('product_id');
    expect($list[50]['sizes'][0]['have'])->toBe(20)->and(collect($list[60]['sizes'])->pluck('have', 'size')->all())->toBe(['S' => 5, 'M' => 5])->and($list[70]['sizes'][0]['have'])->toBe(0);

    $this->postJson('/api/stock-counts/ready/answer', ['changed' => true, 'counts' => []])->assertStatus(422);
    $this->postJson('/api/stock-counts/ready/answer', ['changed' => true, 'counts' => [['product_id' => 999, 'variant_id' => null, 'quantity' => 1]]])->assertStatus(422);
    $this->postJson('/api/stock-counts/ready/answer', ['changed' => true, 'counts' => [['product_id' => 50, 'variant_id' => null, 'quantity' => -1]]])->assertStatus(422);
    expect(StockCount::count())->toBe(1);

    $this->postJson('/api/stock-counts/ready/answer', ['changed' => true, 'counts' => [
        ['product_id' => 50, 'variant_id' => null, 'quantity' => 18], ['product_id' => 60, 'variant_id' => 602, 'quantity' => 6],
        ['product_id' => 60, 'variant_id' => 601, 'quantity' => 5], ['product_id' => 70, 'variant_id' => null, 'quantity' => 2],
    ]])->assertOk()->assertJsonPath('message', 'Listo: 3 cantidades corregidas.');

    expect(riStock(50)[0])->toBe(18)->and(DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 60)->value('quantity'))->toBe(11)
        ->and(DB::table('inventory_variants')->where('warehouse_id', 2)->where('variant_id', 602)->value('quantity'))->toBe(6)
        ->and(DB::table('inventory_variants')->where('warehouse_id', 2)->where('variant_id', 601)->value('quantity'))->toBe(5)
        ->and(DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 70)->value('quantity'))->toBe(2)
        ->and(DB::table('inventories')->where('warehouse_id', 1)->where('product_id', 50)->value('quantity'))->toBe(30)
        ->and(DB::table('custody_cases')->count())->toBe(0);
    $fix = StockCount::where('kind', 'fix')->sole();
    expect($fix->status)->toBe('accepted')->and($fix->accuracy)->toBeNull()->and($fix->lines()->count())->toBe(3);
    $told = json_decode(DB::table('notifications')->where('notifiable_id', 1)->value('data'), true);
    expect($told['title'])->toBe('PYP corrigió 3 cantidades')->and($told['message'])->toContain('Solo Brillo: de 20 a 18')->toContain('Comprimax (talla M): de 5 a 6');

    $this->postJson('/api/stock-counts/ready/answer', ['changed' => true, 'counts' => [['product_id' => 50, 'variant_id' => null, 'quantity' => 1]]])->assertStatus(422); // una sola vez
    expect(DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 50)->value('quantity'))->toBe(18);
});
