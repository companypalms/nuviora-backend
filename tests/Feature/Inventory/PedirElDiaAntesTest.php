<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\InventoryPurchase;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Business\Holidays;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\Finance\InventoryPurchases;
use App\Services\Replenishment\PlanApproval;
use App\Services\Replenishment\PlanData;
use App\Services\Replenishment\SupplierAnswers;
use App\Services\Replenishment\TripDays;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PlanFixture;

// Pedir la mercancía el día antes de cada viaje (dueño, 24/12/2026: «prográmala»; ficha trabajo/FICHA-PEDIR-EL-DIA-ANTES.md).

beforeEach(function () {
    Carbon::setTestNow('2026-12-28 08:00:00'); // lunes: se pide lo del viaje del martes 29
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
    Schema::create('suppliers', fn ($t) => [$t->id(), $t->string('name'), $t->string('contact_name')->nullable(), $t->string('phone')->nullable(),
        $t->boolean('is_active')->default(true), $t->timestamps()]);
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
    (require database_path('migrations/2026_12_05_210000_create_custody_cases_table.php'))->up(); // .202
    (require database_path('migrations/2026_12_14_171035_add_owed_to_custody_cases.php'))->up(); // revisión de la .224: lo que el motorizado todavía debe
    (require database_path('migrations/2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases.php'))->up(); // P1S2: la «Falta» apartada y lo dañado con foto
    (require database_path('migrations/2026_12_05_230000_add_signed_receipts.php'))->up();
    // inventario-19: las columnas nuevas de la compra (los costos de traerla, lo esperado en USD y el día en que se tocó «Recibir»)
    (require database_path('migrations/2026_12_16_120100_add_landed_costs_and_supplier_measures.php'))->up();
    (require database_path('migrations/2026_12_05_235000_create_stock_counts.php'))->up(); // .205
    Schema::create('cities', fn ($t) => [$t->id(), $t->string('name'), $t->timestamps()]);
    Schema::create('inventory_forecasts', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->decimal('coverage_days', 5, 1)->default(7),
        $t->decimal('safety_days', 5, 1)->default(1), $t->string('algorithm_version', 20)->default('x'), $t->json('settings')->nullable(), $t->longText('result')->nullable(),
        $t->decimal('capital_required_usd', 14, 2)->default(0), $t->string('status', 15)->default('generated'), $t->dateTime('approved_at')->nullable(),
        $t->unsignedBigInteger('approved_by')->nullable(), $t->dateTime('evaluated_at')->nullable(), $t->longText('evaluation')->nullable(), $t->timestamps()]);
    Schema::create('inventory_forecast_lines', fn ($t) => [$t->id(), $t->unsignedBigInteger('forecast_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id')->nullable(),
        $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('city_id')->nullable(), $t->integer('physical')->default(0), $t->integer('reserved')->default(0),
        $t->integer('available')->default(0), $t->integer('in_transit')->default(0), $t->integer('incoming')->default(0), $t->decimal('base_daily', 10, 4)->default(0),
        $t->decimal('forecast_daily', 10, 4)->default(0), $t->decimal('trend_pct', 8, 2)->nullable(), $t->decimal('target_days', 6, 2)->default(0),
        $t->decimal('coverage_days', 8, 2)->nullable(), $t->integer('need_units')->default(0), $t->string('light')->nullable(), $t->integer('score')->default(0),
        $t->string('confidence')->nullable(), $t->json('detail')->nullable(), $t->timestamps()]);
    Schema::create('forecast_purchase_recommendations', fn ($t) => [$t->id(), $t->unsignedBigInteger('forecast_id'), $t->unsignedBigInteger('product_id'),
        $t->unsignedBigInteger('variant_id')->nullable(), $t->integer('ideal_qty'), $t->integer('recommended_qty'), $t->integer('approved_qty')->nullable(),
        $t->unsignedBigInteger('approved_supplier_id')->nullable(), $t->unsignedBigInteger('approved_receiving_warehouse_id')->nullable(),
        $t->decimal('approved_unit_cost_usd', 12, 4)->nullable(), $t->date('approved_expected_at')->nullable(), $t->unsignedBigInteger('inventory_purchase_id')->nullable(),
        $t->decimal('unit_cost_usd', 12, 4)->nullable(), $t->unsignedBigInteger('supplier_id')->nullable(), $t->unsignedBigInteger('receiving_warehouse_id')->nullable(),
        $t->unsignedTinyInteger('score')->default(0), $t->string('reason', 500)->nullable(), $t->json('detail')->nullable(), $t->timestamps()]);
    Schema::create('forecast_transfer_recommendations', fn ($t) => [$t->id(), $t->unsignedBigInteger('forecast_id'), $t->unsignedBigInteger('from_warehouse_id'),
        $t->unsignedBigInteger('to_warehouse_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id')->nullable(), $t->integer('quantity'),
        $t->integer('approved_qty')->nullable(), $t->unsignedBigInteger('approved_from_warehouse_id')->nullable(), $t->unsignedBigInteger('approved_to_warehouse_id')->nullable(),
        $t->unsignedBigInteger('inventory_transfer_id')->nullable(), $t->boolean('depends_on_purchase')->default(false), $t->string('reason', 300)->nullable(), $t->timestamps()]);
    Schema::create('product_city_availability', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('city_id'), $t->boolean('is_available')->default(true), $t->timestamps()]);
    Schema::create('supplier_products', fn ($t) => [$t->id(), $t->unsignedBigInteger('supplier_id'), $t->unsignedBigInteger('product_id'), $t->decimal('lead_time_days', 4, 1)->default(1),
        $t->unsignedBigInteger('city_id')->nullable(), $t->decimal('expected_unit_cost_usd', 12, 4)->nullable(), $t->unsignedBigInteger('receiving_warehouse_id')->nullable(),
        $t->boolean('is_active')->default(true), $t->boolean('is_preferred')->default(false), $t->string('notes', 500)->nullable(), $t->timestamps()]);
    (require database_path('migrations/2026_12_06_010000_add_packs_and_purchase_batches.php'))->up(); // .212
    (require database_path('migrations/2026_12_06_020000_add_plan_versions.php'))->up(); // .213
    (require database_path('migrations/2026_12_06_030000_create_forecast_accuracy_and_coverage.php'))->up(); // .214

    Schema::create('replenishment_routes', fn ($t) => [$t->id(), $t->string('name')->nullable(), $t->unsignedBigInteger('start_city_id')->nullable(), $t->decimal('lead_time_days', 4, 1)->default(1),
        $t->json('usual_days')->nullable(), $t->decimal('cost_usd', 12, 2)->nullable(), $t->boolean('is_active')->default(true), $t->string('notes')->nullable(), $t->timestamps()]);
    DB::table('replenishment_routes')->insert([['id' => 1, 'name' => 'Ruta central', 'usual_days' => null, 'is_active' => true], ['id' => 2, 'name' => 'Otra', 'usual_days' => '[1]', 'is_active' => false]]);
    (require database_path('migrations/2026_12_28_100000_add_supplier_answers.php'))->up();

    foreach (['Nuevo', 'Sin Stock', 'Entregado'] as $i => $name) {
        DB::table('statuses')->insert(['id' => $i + 1, 'description' => $name]);
    }
    DB::table('roles')->insert([['id' => 1, 'description' => 'Admin'], ['id' => 4, 'description' => 'Agencia']]);
    DB::table('users')->insert([['id' => 1, 'names' => 'Dueño', 'email' => 'a@x', 'role_id' => 1], ['id' => 4, 'names' => 'PYP', 'email' => 'p@x', 'role_id' => 4],
        ['id' => 5, 'names' => 'Dalgo', 'email' => 'd@x', 'role_id' => 4]]);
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
    DB::table('suppliers')->insert([['id' => 1, 'name' => 'Importadora Lara', 'phone' => '0414-123.45.67', 'is_active' => true], ['id' => 2, 'name' => 'Distribuidora Sol', 'phone' => '0424-765.43.21', 'is_active' => true],
        ['id' => 3, 'name' => 'Casa Rosa', 'phone' => null, 'is_active' => true], ['id' => 4, 'name' => 'Cerrada', 'phone' => null, 'is_active' => false]]);
    DB::table('supplier_products')->insert([['supplier_id' => 2, 'product_id' => 50, 'expected_unit_cost_usd' => 5.2], ['supplier_id' => 3, 'product_id' => 50, 'expected_unit_cost_usd' => 9],
        ['supplier_id' => 4, 'product_id' => 50, 'expected_unit_cost_usd' => 1], ['supplier_id' => 2, 'product_id' => 60, 'expected_unit_cost_usd' => 5]]);
    // El almacén principal: 30 Solo Brillo y 20 Comprimax (10 S y 10 M), con su entrada (así el libro cuadra)
    DB::table('inventories')->insert([['warehouse_id' => 1, 'product_id' => 50, 'quantity' => 30], ['warehouse_id' => 1, 'product_id' => 60, 'quantity' => 20]]);
    DB::table('inventory_variants')->insert([['warehouse_id' => 1, 'product_id' => 60, 'variant_id' => 601, 'quantity' => 10], ['warehouse_id' => 1, 'product_id' => 60, 'variant_id' => 602, 'quantity' => 10]]);
    DB::table('inventory_movements')->insert([
        ['product_id' => 50, 'to_warehouse_id' => 1, 'quantity' => 30, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
        ['product_id' => 60, 'to_warehouse_id' => 1, 'quantity' => 20, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
    ]);
    $this->withoutMiddleware(EnforceAgencyChatGate::class);
    Sanctum::actingAs(User::find(1));
});

afterEach(fn () => Carbon::setTestNow());

/** Un plan aprobado a esa hora: 16 Solo Brillo (12 van a PYP y 4 a Dalgo) y Comprimax S 10, M 6 (S: 5 a PYP y 5 a Dalgo). */
function odPlan(): array
{
    $id = DB::table('inventory_forecasts')->insertGetId(['settings' => '{}', 'result' => json_encode(['purchases' => [], 'transfers' => []]), 'status' => 'generated', 'created_at' => now(), 'updated_at' => now()]);
    foreach ([[50, null, 16], [60, 601, 10], [60, 602, 6]] as [$p, $v, $q]) {
        DB::table('forecast_purchase_recommendations')->insert(['forecast_id' => $id, 'product_id' => $p, 'variant_id' => $v, 'ideal_qty' => $q, 'recommended_qty' => $q, 'unit_cost_usd' => 5,
            'supplier_id' => 1, 'receiving_warehouse_id' => 1, 'detail' => '{}']);
    }
    foreach ([[50, null, 2, 12], [50, null, 3, 4], [60, 601, 2, 5], [60, 601, 3, 5]] as [$p, $v, $to, $q]) {
        DB::table('forecast_transfer_recommendations')->insert(['forecast_id' => $id, 'from_warehouse_id' => 1, 'to_warehouse_id' => $to, 'product_id' => $p, 'variant_id' => $v, 'quantity' => $q, 'depends_on_purchase' => true]);
    }
    app(PlanApproval::class)->approve($id, DB::table('forecast_purchase_recommendations')->where('forecast_id', $id)->get()->map(fn ($r) => ['id' => $r->id, 'qty' => $r->recommended_qty])->all(),
        DB::table('forecast_transfer_recommendations')->where('forecast_id', $id)->get()->map(fn ($r) => ['id' => $r->id, 'qty' => $r->quantity])->all());

    return [$id, (int) DB::table('inventory_purchases')->where('product_id', 50)->value('id'), (int) DB::table('inventory_purchases')->where('product_id', 60)->value('id')];
}

/** Las piezas que esperan salir hacia cada almacén: "destino|producto|talla" => piezas. */
function odMoves(): array
{
    return DB::table('inventory_transfer_lines as l')->join('inventory_transfers as t', 't.id', '=', 'l.transfer_id')->where('t.status', 'pending')
        ->selectRaw("t.to_warehouse_id || '|' || l.product_id || '|' || COALESCE(l.variant_id, 0) AS k, SUM(l.quantity) AS n")->groupBy('k')->orderBy('k')->pluck('n', 'k')->map(fn ($n) => (int) $n)->all();
}

function odAnswer(int $purchase, array $d)
{
    return test()->postJson("/api/finance/replenishment/purchases/{$purchase}/answer", $d);
}

function odBoard(): array
{
    return test()->getJson('/api/finance/replenishment/batches')->assertOk()->json();
}

// ---- Los días ----

it('la migración pone martes, jueves y sábado en la ruta activa sin días, y enciende el plan; otra vez no cambia nada', function () {
    expect(json_decode(DB::table('replenishment_routes')->where('id', 1)->value('usual_days'), true))->toBe([2, 4, 6])
        ->and(DB::table('replenishment_routes')->where('id', 2)->value('usual_days'))->toBe('[1]')
        ->and((int) app(\App\Services\Replenishment\ReplenishmentConfig::class)->settings()['order_day_plan'])->toBe(1);
    DB::table('replenishment_routes')->where('id', 1)->update(['usual_days' => '[5]']);
    $logs = DB::table('inventory_audit_logs')->count();
    (require database_path('migrations/2026_12_28_100000_add_supplier_answers.php'))->up();
    expect(DB::table('replenishment_routes')->where('id', 1)->value('usual_days'))->toBe('[5]')->and(DB::table('inventory_audit_logs')->count())->toBe($logs);
});

it('se pide el día de trabajo anterior: ni domingo ni feriado, y un feriado no hay viaje', function () {
    $t = app(TripDays::class);
    $order = fn (string $day) => $t->tripToOrderOn($day)?->toDateString();
    expect([$order('2026-12-28'), $order('2026-12-30'), $order('2027-01-01')])->toBe(['2026-12-29', '2026-12-31', '2027-01-02'])
        ->and($order('2026-12-29'))->toBeNull()->and($order('2026-12-27'))->toBeNull();
    DB::table('settings')->insert(['key' => Holidays::SETTING, 'value' => json_encode(['2027-01-01'])]);
    Holidays::forget();
    // viernes 1 feriado: lo del sábado 2 se pide el jueves 31
    expect($order('2027-01-01'))->toBeNull()->and($order('2026-12-31'))->toBe('2027-01-02');
    DB::table('settings')->where('key', Holidays::SETTING)->update(['value' => json_encode(['2026-12-29'])]);
    Holidays::forget();
    expect($t->nextAfter('2026-12-28')->toDateString())->toBe('2026-12-31');
    DB::table('replenishment_routes')->where('id', 1)->update(['usual_days' => '[1]']); // viaje el lunes: se pide el sábado
    expect($order('2026-12-26'))->toBe('2026-12-28')->and($order('2026-12-27'))->toBeNull()
        ->and($t->orderDay(CarbonImmutable::parse('2026-12-28'))->toDateString())->toBe('2026-12-26');
    DB::table('replenishment_routes')->update(['usual_days' => null]);
    expect($t->nextAfter('2026-12-28'))->toBeNull()->and($order('2026-12-28'))->toBeNull();
    Holidays::forget();
});

it('el día del pedido, lo que tarda 1 día o menos llega hoy; otro día, como siempre', function () {
    [, $p] = odPlan();
    expect(substr((string) DB::table('inventory_purchases')->where('id', $p)->value('expected_at'), 0, 10))->toBe('2026-12-28')
        ->and(substr((string) DB::table('purchase_batches')->value('trip_date'), 0, 10))->toBe('2026-12-29');
    Carbon::setTestNow('2026-12-29 08:00:00'); // martes, día de viaje: no toca pedir
    odPlan();
    $b = DB::table('purchase_batches')->orderByDesc('id')->first();
    expect([substr((string) $b->expected_at, 0, 10), substr((string) $b->trip_date, 0, 10)])->toBe(['2026-12-30', '2026-12-31']);
});

it('el plan de las 7 sale solo el día del pedido, avisa, y nunca reemplaza el que el dueño está corrigiendo', function () {
    $data = Mockery::mock(PlanData::class);
    $data->shouldReceive('build')->andReturn((new PlanFixture())->warehouse(1, 1)->product(50)->stock(1, 50, 10)->sells(1, 50, 2)->in);
    app()->instance(PlanData::class, $data);
    $run = fn () => $this->artisan('replenishment:auto-plan')->assertSuccessful()->run();
    $n = fn () => DB::table('inventory_forecasts')->count();
    Carbon::setTestNow('2026-12-29 07:00:00');
    $run();
    expect($n())->toBe(0);
    Carbon::setTestNow('2026-12-28 07:00:00');
    $run();
    expect($n())->toBe(1)->and(DB::table('notifications')->value('data'))->toContain('martes 29')->and(DB::table('inventory_forecasts')->value('approved_at'))->toBeNull();
    $run();
    expect($n())->toBe(1);
    app(\App\Services\Replenishment\ReplenishmentConfig::class)->updateSettings(['order_day_plan' => 0]);
    Carbon::setTestNow('2026-12-30 07:00:00');
    $run();
    expect($n())->toBe(1);
});

// ---- El mensaje ----

it('primero pregunta y, cuando contestó todo, confirma; sin costos ni almacenes en la pregunta', function () {
    [, $a, $b] = odPlan();
    $row = odBoard()['batches'][0];
    expect($row['text'])->toBe("Hola Importadora Lara, buenos días. Necesito para hoy:\n• Solo Brillo: 16\n• Comprimax: S 10, M 6 (16)\n\n¿Tienes todo? ¿A qué hora lo puedes llevar hoy? Si te falta algo, dime cuántas tienes, por favor.")
        ->and($row['answered'])->toBeFalse()->and($row['items'][1]['by_size'])->toHaveCount(2);
    odAnswer($a, ['answer' => 'all', 'hour' => '15:30'])->assertOk();
    expect(odBoard()['batches'][0]['answered'])->toBeFalse();
    odAnswer($b, ['answer' => 'less', 'sizes' => [601 => 4, 602 => 6]])->assertOk();
    $row = odBoard()['batches'][0];
    expect($row['answered'])->toBeTrue()->and($row['items'][0]['hour'])->toBe('15:30')->and($row['total_units'])->toBe(26)
        ->and($row['text'])->toBe("Hola Importadora Lara, te confirmo este pedido:\n• Solo Brillo: 16\n• Comprimax: S 4, M 6 (10)\nTotal: 26 piezas · \$130,00\nPedido #{$row['id']}. ¡Gracias!");
    $this->postJson("/api/finance/replenishment/batches/{$row['id']}/confirmed")->assertOk();
    expect(odBoard()['batches'][0]['confirmed_at'])->toBe('2026-12-28 08:00');
});

// ---- Las respuestas ----

it('«Tiene menos» baja la compra, su dinero y sus traslados, sin perder piezas, y lo que falta queda para buscar', function () {
    [, $p] = odPlan();
    expect(odMoves())->toBe(['2|50|0' => 12, '2|60|601' => 5, '3|50|0' => 4, '3|60|601' => 5]);
    odAnswer($p, ['answer' => 'less', 'quantity' => 10])->assertOk();
    $buy = InventoryPurchase::find($p);
    expect([$buy->quantity, $buy->total_usd, $buy->expected_quantity, $buy->status, $buy->supplier_answer])->toBe([10, 50.0, 10, 'pending', 'less'])
        ->and((float) $buy->unit_cost_usd)->toBe(5.0)
        ->and(odMoves())->toBe(['2|50|0' => 8, '2|60|601' => 5, '3|50|0' => 2, '3|60|601' => 5]) // 16 × 10/16 = 10: 7,5 y 2,5
        ->and(DB::table('accounts_payable')->count())->toBe(0);
    $s = odBoard()['shortages'][0];
    expect([$s['quantity'], $s['product'], $s['supplier'], $s['reason'], $s['max_unit_usd']])->toBe([6, 'Solo Brillo', 'Importadora Lara', 'less', 5.5]);
});

it('por tallas: no pide más de lo que hace falta, ni una talla que no se pidió, ni acepta «menos» con todo o con nada', function () {
    [, $sb, $c] = odPlan();
    odAnswer($c, ['answer' => 'less', 'quantity' => 5])->assertStatus(422)->assertJsonValidationErrors(['answer' => 'Escribe cuántas de cada talla.']);
    odAnswer($c, ['answer' => 'less', 'sizes' => [601 => 11, 602 => 0]])->assertStatus(422)->assertJsonValidationErrors(['answer' => 'Solo hacen falta 10.']);
    odAnswer($c, ['answer' => 'less', 'sizes' => [999 => 1]])->assertStatus(422);
    odAnswer($c, ['answer' => 'less', 'sizes' => [601 => 10, 602 => 6]])->assertStatus(422)->assertJsonValidationErrors(['answer' => 'Eso es todo lo que pediste: toca «Tiene todo».']);
    odAnswer($sb, ['answer' => 'less', 'quantity' => 0])->assertStatus(422);
    odAnswer($sb, ['answer' => 'quizás'])->assertStatus(422);
    expect(DB::table('purchase_shortages')->count())->toBe(0)->and((int) DB::table('inventory_purchases')->sum('quantity'))->toBe(32);
    odAnswer($c, ['answer' => 'less', 'sizes' => [602 => 6]])->assertOk(); // no tiene la S
    expect(json_decode(DB::table('inventory_purchases')->where('id', $c)->value('expected_variants'), true))->toBe(['602' => 6])
        ->and(odMoves())->toBe(['2|50|0' => 12, '3|50|0' => 4])
        ->and(odBoard()['shortages'][0]['sizes_text'])->toBe('S 10');
});

it('«No tiene»: otro proveedor cubre una parte y otro el resto; los traslados vuelven a nacer y nunca sobran piezas', function () {
    [$plan, $p] = odPlan();
    odAnswer($p, ['answer' => 'none'])->assertOk();
    expect(DB::table('inventory_purchases')->where('id', $p)->value('status'))->toBe('cancelled')->and(odMoves())->toBe(['2|60|601' => 5, '3|60|601' => 5]);
    $s = odBoard()['shortages'][0];
    // el más barato primero; el que dijo que no, no sale si nunca le compramos; el inactivo, nunca
    expect(array_column($s['others'], 'supplier'))->toBe(['Distribuidora Sol', 'Casa Rosa'])
        ->and(array_column($s['others'], 'over_max'))->toBe([false, true])
        ->and($s['others'][0]['whatsapp_url'])->toStartWith('https://wa.me/584247654321?text=Hola%20Distribuidora%20Sol')
        ->and($s['others'][1]['whatsapp_url'])->toBeNull();
    $cover = fn (array $d) => $this->postJson("/api/finance/replenishment/shortages/{$s['id']}/cover", $d);
    $cover(['supplier_id' => 2, 'unit_cost_usd' => 5.2, 'quantity' => 17])->assertStatus(422)->assertJsonValidationErrors(['answer' => 'Solo hacen falta 16.']);
    $cover(['supplier_id' => 2, 'unit_cost_usd' => 5.2, 'quantity' => 6, 'hour' => '14:00'])->assertOk();
    expect(odMoves())->toBe(['2|50|0' => 5, '2|60|601' => 5, '3|50|0' => 1, '3|60|601' => 5])->and(odBoard()['shortages'][0]['quantity'])->toBe(10);
    // más caro que lo aprobado + 10 %: pregunta antes
    $cover(['supplier_id' => 3, 'unit_cost_usd' => 9, 'quantity' => 10])->assertStatus(422)->assertJsonValidationErrors(['over_max' => 'Cuesta $9,00 por pieza y lo aprobado era hasta $5,50.']);
    $cover(['supplier_id' => 3, 'unit_cost_usd' => 9, 'quantity' => 10, 'over_max' => true])->assertOk();
    expect(odMoves())->toBe(['2|50|0' => 12, '2|60|601' => 5, '3|50|0' => 4, '3|60|601' => 5])
        ->and(odBoard()['shortages'])->toBe([])
        ->and((int) DB::table('inventory_purchases')->where('product_id', 50)->where('status', 'pending')->sum('quantity'))->toBe(16);
    // dos veces el mismo toque: no compra dos veces
    $cover(['supplier_id' => 3, 'unit_cost_usd' => 9, 'quantity' => 10, 'over_max' => true])->assertStatus(422)->assertJsonValidationErrors(['answer' => 'Esto ya se resolvió.']);
    $new = DB::table('purchase_batches')->where('supplier_id', 2)->first();
    expect([(int) $new->forecast_id, (int) $new->total_units, (float) $new->total_usd, $new->sent_at !== null])->toBe([$plan, 6, 31.2, true])
        ->and(InventoryPurchase::where('supplier_id', 2)->value('supplier_hour'))->toBe('14:00');
});

it('dos productos con el mismo proveedor nuevo van en un solo pedido', function () {
    [, $sb, $c] = odPlan();
    odAnswer($sb, ['answer' => 'none'])->assertOk();
    odAnswer($c, ['answer' => 'silent'])->assertOk();
    foreach (odBoard()['shortages'] as $s) {
        $this->postJson("/api/finance/replenishment/shortages/{$s['id']}/cover", ['supplier_id' => 2, 'unit_cost_usd' => 5] + ($s['product_id'] === 60 ? ['sizes' => [601 => 10, 602 => 6]] : ['quantity' => 16]))->assertOk();
    }
    expect(DB::table('purchase_batches')->where('supplier_id', 2)->count())->toBe(1)->and((int) DB::table('purchase_batches')->where('supplier_id', 2)->value('total_units'))->toBe(32)
        ->and(odMoves())->toBe(['2|50|0' => 12, '2|60|601' => 5, '3|50|0' => 4, '3|60|601' => 5]);
});

it('el que no contestaba y después dice que sí: se le compra solo lo que todavía falta', function () {
    [, $p] = odPlan();
    odAnswer($p, ['answer' => 'silent'])->assertOk();
    $id = odBoard()['shortages'][0]['id'];
    $cover = fn (int $supplier, int $n) => $this->postJson("/api/finance/replenishment/shortages/{$id}/cover", ['supplier_id' => $supplier, 'unit_cost_usd' => 5, 'quantity' => $n]);
    $cover(2, 12)->assertOk();
    $cover(1, 16)->assertStatus(422)->assertJsonValidationErrors(['answer' => 'Solo hacen falta 4.']);
    $cover(1, 4)->assertOk();
    expect((int) DB::table('inventory_purchases')->where('product_id', 50)->where('status', 'pending')->sum('quantity'))->toBe(16);
});

it('se deja para otro viaje; un plan más nuevo aprobado también cierra lo que faltaba', function () {
    [, $sb, $c] = odPlan();
    odAnswer($sb, ['answer' => 'none'])->assertOk();
    odAnswer($c, ['answer' => 'none'])->assertOk();
    [$a, $b] = array_column(odBoard()['shortages'], 'id');
    $this->postJson("/api/finance/replenishment/shortages/{$a}/drop")->assertOk();
    expect(array_column(odBoard()['shortages'], 'id'))->toBe([$b]);
    Carbon::setTestNow('2026-12-28 09:00:00');
    odPlan();
    expect(odBoard()['shortages'])->toBe([]);
    $this->postJson("/api/finance/replenishment/shortages/{$b}/cover", ['supplier_id' => 2, 'unit_cost_usd' => 5, 'sizes' => [601 => 1]])->assertStatus(422);
});

it('una compra que ya llegó, que cuenta la agencia o que no nació de un pedido no cambia su respuesta', function () {
    [, $p, $c] = odPlan();
    DB::table('inventory_purchases')->where('id', $p)->update(['count_status' => 'awaiting']);
    odAnswer($p, ['answer' => 'none'])->assertStatus(422);
    DB::table('inventory_purchases')->where('id', $c)->update(['status' => 'received']);
    odAnswer($c, ['answer' => 'none'])->assertStatus(422);
    DB::table('inventory_purchases')->where('id', $c)->update(['status' => 'pending', 'purchase_batch_id' => null]);
    odAnswer($c, ['answer' => 'none'])->assertStatus(422);
    expect(DB::table('purchase_shortages')->count())->toBe(0);
});

// ---- Los avisos ----

it('avisa solo lo que va mal a cada hora, y solo el día del pedido', function () {
    $lines = fn () => array_map(fn ($l) => "{$l['label']}: {$l['value']}", app(SupplierAnswers::class)->problems()['lines'] ?? []);
    [, $sb, $c] = odPlan();
    expect($lines())->toBe(['Importadora Lara: Falta escribirle']);
    $this->postJson('/api/finance/replenishment/batches/' . DB::table('purchase_batches')->value('id') . '/sent')->assertOk();
    expect($lines())->toBe([]);
    Carbon::setTestNow('2026-12-28 10:00:00');
    expect($lines())->toBe(['Importadora Lara: No ha contestado']);
    odAnswer($sb, ['answer' => 'none'])->assertOk();
    odAnswer($c, ['answer' => 'all', 'expected_at' => '2026-12-29'])->assertOk();
    expect($lines())->toBe(['Solo Brillo: Faltan 16 piezas: búscalas con otro', 'Comprimax: No llega a tiempo para el viaje']);
    $this->artisan('replenishment:order-day')->assertSuccessful()->run();
    expect(DB::table('notifications')->count())->toBe(1)->and(DB::table('notifications')->value('data'))->toContain('martes 29');
    $this->postJson('/api/finance/replenishment/shortages/' . DB::table('purchase_shortages')->value('id') . '/drop')->assertOk();
    odAnswer($c, ['answer' => 'all', 'expected_at' => '2026-12-28'])->assertOk();
    expect($lines())->toBe([]);
    Carbon::setTestNow('2026-12-28 17:00:00');
    expect($lines())->toBe(['Comprimax: Todavía no ha llegado']);
    DB::table('inventory_purchases')->where('id', $c)->update(['count_status' => 'awaiting']);
    expect($lines())->toBe(['Comprimax: Llegó, falta que la agencia la cuente']);
    DB::table('inventory_purchases')->where('id', $c)->update(['status' => 'received']);
    expect($lines())->toBe([]);
    Carbon::setTestNow('2026-12-29 12:00:00');
    expect(app(SupplierAnswers::class)->problems())->toBeNull();
});

it('en «Tu día» sale solo si hay algo que resolver, y en su propia línea: no escondido en «Decisiones de hoy»', function () {
    odPlan();
    expect(\App\Services\Calendar\Rules\DayGroups::parentOf('trip_order', []))->toBeNull()
        ->and(\App\Services\Calendar\Rules\DayPlan::RULE_DEFAULTS['trip_order']['priority'])->toBe('alta');
    $o = ReminderRules::occurrence('trip_order', '2026-12-28', '2026-12-28', ['trip_order' => app(SupplierAnswers::class)->problems()]);
    expect($o['title'])->toBe('Pedir la mercancía del viaje del martes 29/12')->and($o['lines'])->toHaveCount(1)
        ->and(ReminderRules::occurrence('trip_order', '2026-12-28', '2026-12-28', ['trip_order' => null])['hidden'] ?? false)->toBeTrue();
});

// ---- El dinero y quién lo ve ----

it('la deuda nace al recibir, con el proveedor que de verdad entregó y lo que entregó', function () {
    [, $p] = odPlan();
    odAnswer($p, ['answer' => 'less', 'quantity' => 10])->assertOk();
    $this->postJson('/api/finance/replenishment/shortages/' . DB::table('purchase_shortages')->value('id') . '/cover', ['supplier_id' => 2, 'unit_cost_usd' => 5.2, 'quantity' => 6])->assertOk();
    expect(DB::table('accounts_payable')->count())->toBe(0);
    foreach (InventoryPurchase::where('product_id', 50)->orderBy('id')->get() as $buy) {
        app(InventoryPurchases::class)->receive($buy, ['quantity' => $buy->quantity, 'total_amount' => $buy->total_amount, 'currency' => 'USD', 'payment_type' => 'credit', 'due_date' => '2027-01-10', 'warehouse_id' => 1]);
    }
    expect(DB::table('accounts_payable')->orderBy('id')->get(['supplier_id', 'amount_usd'])->map(fn ($r) => [(int) $r->supplier_id, (float) $r->amount_usd])->all())->toBe([[1, 50.0], [2, 31.2]])
        ->and((int) DB::table('inventories')->where('warehouse_id', 1)->where('product_id', 50)->value('quantity'))->toBe(46);
});

it('solo el Admin: la agencia no llega a nada de esto', function () {
    [, $p] = odPlan();
    Sanctum::actingAs(User::find(4));
    odAnswer($p, ['answer' => 'none'])->assertForbidden();
    $this->getJson('/api/finance/replenishment/batches')->assertForbidden();
    $this->postJson('/api/finance/replenishment/shortages/1/cover', [])->assertForbidden();
    $this->postJson('/api/finance/replenishment/shortages/1/drop')->assertForbidden();
});
