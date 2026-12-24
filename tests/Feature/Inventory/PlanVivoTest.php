<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryTransfers;
use App\Services\Replenishment\PlanApproval;
use App\Services\Replenishment\PlanData;
use App\Services\Replenishment\PlanService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Support\PlanFixture;

// .209 (dueño, 05/12/2026, «apruebo»): solo vale el último plan, y un día; al aprobar se revisa que el origen tenga las
// piezas; si se baja una compra, los traslados que la reparten bajan en la misma proporción.

beforeEach(function () {
    Carbon::setTestNow('2026-12-07 15:00:00');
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
    DB::table('suppliers')->insert(['id' => 1, 'name' => 'Importadora Lara']);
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

/** Un plan guardado (generado hace $hours horas) con sus recomendaciones. */
function pvPlan(array $purchases = [], array $transfers = [], int $hours = 1, string $status = 'generated'): int
{
    $id = DB::table('inventory_forecasts')->insertGetId(['settings' => '{}', 'result' => json_encode(['purchases' => [], 'transfers' => []]), 'status' => $status,
        'created_at' => now()->subHours($hours), 'updated_at' => now()]);
    foreach ($purchases as $p) {
        DB::table('forecast_purchase_recommendations')->insert($p + ['forecast_id' => $id, 'variant_id' => null, 'ideal_qty' => $p['recommended_qty'], 'unit_cost_usd' => 5,
            'supplier_id' => 1, 'receiving_warehouse_id' => 1, 'detail' => '{}']);
    }
    foreach ($transfers as $t) {
        DB::table('forecast_transfer_recommendations')->insert($t + ['forecast_id' => $id, 'variant_id' => null, 'depends_on_purchase' => false]);
    }

    return $id;
}

function pvRecs(int $plan, string $table): array
{
    return DB::table($table)->where('forecast_id', $plan)->orderBy('id')->pluck('id')->all();
}

it('al generar un plan, el anterior queda reemplazado y ya no se aprueba', function () {
    $old = pvPlan();
    $fixture = (new PlanFixture())->warehouse(1, 1)->product(50)->stock(1, 50, 10)->sells(1, 50, 2);
    $data = Mockery::mock(PlanData::class);
    $data->shouldReceive('build')->andReturn($fixture->in);
    app()->instance(PlanData::class, $data);
    $new = app(PlanService::class)->generate();

    expect(DB::table('inventory_forecasts')->where('id', $old)->value('status'))->toBe('superseded')
        ->and($new['state'])->toBe('live')
        ->and(app(PlanService::class)->show($old)['state_text'])->toBe('Reemplazado: hay uno más nuevo');
    expect(fn () => app(PlanApproval::class)->approve($old, [], []))->toThrow(ValidationException::class, 'Este plan ya no vale (reemplazado: hay uno más nuevo): genera uno nuevo.');
});

it('un plan con más de 24 horas está vencido y no se aprueba', function () {
    $plan = pvPlan(hours: 25);
    expect(app(PlanApproval::class)->check($plan)['state'])->toBe('expired');
    expect(fn () => app(PlanApproval::class)->approve($plan, [], []))->toThrow(ValidationException::class, 'Este plan ya no vale (vencido: tiene más de 24 horas): genera uno nuevo.');
});

it('al aprobar revisa que el origen tenga las piezas (sin lo que ya va en otros traslados)', function () {
    app(InventoryTransfers::class)->create(1, 3, [['product_id' => 50, 'quantity' => 10]], null, 'pending'); // ya comprometidas: 10 de 30
    $plan = pvPlan([], [['from_warehouse_id' => 1, 'to_warehouse_id' => 2, 'product_id' => 50, 'quantity' => 25]]);
    [$rec] = pvRecs($plan, 'forecast_transfer_recommendations');
    expect(app(PlanApproval::class)->check($plan)['free'])->toBe([$rec => 20]);

    expect(fn () => app(PlanApproval::class)->approve($plan, [], [['id' => $rec, 'qty' => 25]]))
        ->toThrow(ValidationException::class, 'Almacén Principal solo tiene 20 de Solo Brillo para mandar (pediste 25).');
    $out = app(PlanApproval::class)->approve($plan, [], [['id' => $rec, 'qty' => 20]]);
    expect($out['transfers'][0]['approved'])->toBe(20);
});

it('si se baja una compra, los traslados que la reparten bajan en la misma proporción', function () {
    $plan = pvPlan([['product_id' => 50, 'recommended_qty' => 32]],
        [['from_warehouse_id' => 1, 'to_warehouse_id' => 2, 'product_id' => 50, 'quantity' => 24, 'depends_on_purchase' => true]]);
    [$p] = pvRecs($plan, 'forecast_purchase_recommendations');
    [$t] = pvRecs($plan, 'forecast_transfer_recommendations');
    $out = app(PlanApproval::class)->approve($plan, [['id' => $p, 'qty' => 16]], [['id' => $t, 'qty' => 24]]);

    expect($out['adjusted'])->toBe([['transfer_rec' => $t, 'from' => 24, 'to' => 12]])
        ->and((int) DB::table('forecast_transfer_recommendations')->where('id', $t)->value('approved_qty'))->toBe(12)
        ->and((int) DB::table('inventory_transfer_lines')->sum('quantity'))->toBe(12);
});

it('por HTTP: «check» dice si el plan vale y cuánto tiene cada origen', function () {
    $plan = pvPlan([], [['from_warehouse_id' => 1, 'to_warehouse_id' => 2, 'product_id' => 50, 'quantity' => 5]]);
    $this->getJson("/api/finance/replenishment/plans/{$plan}/check")->assertOk()->assertJsonPath('state', 'live')->assertJsonPath('state_text', 'Vigente');
});

// .212 (dueño, 05/12/2026, «apruebo»): un pedido por proveedor, con una compra por producto y todas sus tallas.

it('al aprobar nace un pedido por proveedor: una compra por producto con sus tallas, y el texto para WhatsApp', function () {
    $plan = pvPlan([['product_id' => 60, 'variant_id' => 601, 'recommended_qty' => 10], ['product_id' => 60, 'variant_id' => 602, 'recommended_qty' => 6],
        ['product_id' => 50, 'recommended_qty' => 12]]);
    [$s, $m, $sb] = pvRecs($plan, 'forecast_purchase_recommendations');
    $out = app(PlanApproval::class)->approve($plan, [['id' => $s, 'qty' => 10], ['id' => $m, 'qty' => 6], ['id' => $sb, 'qty' => 12]], []);

    expect($out['batches'])->toHaveCount(1)
        ->and(DB::table('inventory_purchases')->count())->toBe(2)
        ->and(DB::table('inventory_purchases')->where('purchase_batch_id', $out['batches'][0])->count())->toBe(2)
        ->and(json_decode(DB::table('inventory_purchases')->where('product_id', 60)->value('expected_variants'), true))->toBe(['601' => 10, '602' => 6])
        ->and(DB::table('forecast_purchase_recommendations')->whereIn('id', [$s, $m])->distinct()->pluck('inventory_purchase_id'))->toHaveCount(1);
    $batch = DB::table('purchase_batches')->first();
    expect([(int) $batch->total_units, (float) $batch->total_usd])->toBe([28, 140.0])
        // inventario-19: lo que debería costar, en dólares, para la ficha del proveedor
        ->and(DB::table('inventory_purchases')->orderBy('product_id')->pluck('expected_total_usd')->map(fn ($v) => (float) $v)->all())
        ->toBe(array_map('floatval', DB::table('inventory_purchases')->orderBy('product_id')->pluck('total_usd')->all()));

    $list = $this->getJson('/api/finance/replenishment/batches')->assertOk()->json('batches');
    expect($list[0]['text'])->toBe("Hola Importadora Lara, te confirmo este pedido:
• Comprimax: S 10, M 6 (16)
• Solo Brillo: 12
Total: 28 piezas · \$140,00
Pedido #{$batch->id}. ¡Gracias!")
        ->and($list[0]['whatsapp_url'])->toBeNull()
        ->and($list[0]['state_text'])->toBe('Por recibir');
    DB::table('suppliers')->where('id', 1)->update(['phone' => '0414-123.45.67']);
    expect($this->getJson('/api/finance/replenishment/batches')->json('batches.0.whatsapp_url'))->toStartWith('https://wa.me/584141234567?text=Hola%20Importadora');
    $this->postJson("/api/finance/replenishment/batches/{$batch->id}/sent")->assertOk();
    expect(DB::table('purchase_batches')->value('sent_at'))->not->toBeNull();
});

it('el bulto con tallas fijas: las tallas tienen que ser del producto y el bulto es lo que suman', function () {
    $config = app(\App\Services\Replenishment\ReplenishmentConfig::class);
    $row = $config->saveSupplierProduct(['supplier_id' => 1, 'product_id' => 60, 'lead_time_days' => 3, 'pack_mix' => [601 => 4, 602 => 8], 'min_order_usd' => 300]);
    expect($row->pack_size)->toBe(12)
        ->and($row->pack_mix)->toBe([601 => 4, 602 => 8])
        ->and((float) DB::table('suppliers')->where('id', 1)->value('min_order_usd'))->toBe(300.0);
    expect(fn () => $config->saveSupplierProduct(['supplier_id' => 1, 'product_id' => 60, 'lead_time_days' => 3, 'pack_size' => 10, 'pack_mix' => [601 => 4, 602 => 8]], $row))
        ->toThrow(ValidationException::class, 'Las tallas suman 12, pero el bulto dice 10.');
    expect(fn () => $config->saveSupplierProduct(['supplier_id' => 1, 'product_id' => 50, 'lead_time_days' => 3, 'pack_mix' => [601 => 4]]))
        ->toThrow(ValidationException::class, 'Esas tallas no son de este producto.');
});

// .213 (dueño, 05/12/2026, «apruebo»): tú corriges y el plan se adapta.

/**
 * Un plan generado de verdad (con sus datos guardados): 10 disponibles, 2 por día, el proveedor tarda 3 días: se compran 12.
 * .235: $tweak cambia los datos antes de generarlo (PlanData está simulado: los proveedores van en los datos).
 */
function pvGenerado(?callable $tweak = null): array
{
    $fixture = (new PlanFixture())->warehouse(1, 1)->product(50)->stock(1, 50, 10)->sells(1, 50, 2);
    if ($tweak) {
        $tweak($fixture);
    }
    $data = Mockery::mock(PlanData::class);
    $data->shouldReceive('build')->andReturn($fixture->in);
    app()->instance(PlanData::class, $data);

    return app(PlanService::class)->generate();
}

it('recalcular con tus cambios no guarda nada y da lo mismo con los mismos cambios', function () {
    $plan = pvGenerado();
    expect($plan['purchases'][0]['recommended'])->toBe(12)->and($plan['editable'])->toBeTrue()
        ->and($plan['supplier_recalc'])->toBeFalse();   // .235: datos sin las opciones de proveedor (como un plan de antes)
    $n = DB::table('inventory_forecasts')->count();
    $same = $this->postJson("/api/finance/replenishment/plans/{$plan['id']}/simulate", ['constraints' => []])->assertOk()->json('plan.purchases.0.recommended');
    $mine = $this->postJson("/api/finance/replenishment/plans/{$plan['id']}/simulate", ['constraints' => ['purchases' => ['50|0' => 6]]])->assertOk()->json('plan');
    expect($same)->toBe(12)
        ->and($mine['purchases'][0]['recommended'])->toBe(6)
        ->and($mine['purchases'][0]['fixed'])->toBeTrue()
        ->and(DB::table('inventory_forecasts')->count())->toBe($n);
    // un plan de antes no guardó sus datos: no se puede cambiar
    $old = pvPlan();
    $this->postJson("/api/finance/replenishment/plans/{$old}/simulate", ['constraints' => []])->assertStatus(422)
        ->assertJsonPath('errors.plan.0', 'Este plan es de antes de poder cambiarlo: genera uno nuevo.');
});

it('al aprobar tu versión nace el plan hijo con tus cambios y se aprueba ese; sin cambios, se aprueba el mismo', function () {
    $plan = pvGenerado();
    $r = $this->postJson("/api/finance/replenishment/plans/{$plan['id']}/approve-version", ['constraints' => ['purchases' => ['50|0' => 6], 'cost' => [50 => 4]]])->assertOk();
    $child = $r->json('summary.forecast_id');
    expect($child)->not->toBe($plan['id'])
        ->and(DB::table('inventory_forecasts')->where('id', $child)->value('parent_id'))->toBe($plan['id'])
        ->and(json_decode(DB::table('inventory_forecasts')->where('id', $child)->value('constraints'), true))->toBe(['purchases' => ['50|0' => 6], 'cost' => [50 => 4]])
        ->and(DB::table('inventory_forecasts')->where('id', $plan['id'])->value('status'))->toBe('superseded')
        ->and($r->json('plan.approved_at'))->not->toBeNull()
        ->and((int) DB::table('inventory_purchases')->value('quantity'))->toBe(6)
        ->and((float) DB::table('inventory_purchases')->value('total_usd'))->toBe(24.0);

    $again = pvGenerado();
    $r2 = $this->postJson("/api/finance/replenishment/plans/{$again['id']}/approve-version", ['constraints' => []])->assertOk();
    expect($r2->json('summary.forecast_id'))->toBe($again['id']);
});

it('si algo no deja aprobar tu versión, no queda nada: ni el hijo ni el reemplazo', function () {
    $plan = pvGenerado();
    $n = DB::table('inventory_forecasts')->count();
    $this->postJson("/api/finance/replenishment/plans/{$plan['id']}/approve-version", ['constraints' => ['purchases' => ['50|0' => 6], 'supplier' => [50 => 999]]])
        ->assertStatus(422);
    expect(DB::table('inventory_forecasts')->count())->toBe($n)
        ->and(DB::table('inventory_forecasts')->where('id', $plan['id'])->value('status'))->toBe('generated');
});

// .214 (dueño, 05/12/2026, «apruebo»): certeza que se puede medir, revisión con IA y un solo número de días de stock.

it('cada noche se mide cuánto acierta el pronóstico: dijo 14 en 7 días y se vendieron 10, acierta el 60 %', function () {
    $fixture = (new PlanFixture())->warehouse(1, 1)->product(50)->stock(1, 50, 10)->sells(1, 50, 2);
    $data = Mockery::mock(PlanData::class);
    $data->shouldReceive('build')->andReturn($fixture->in);
    $data->shouldReceive('deliveredBetween')->andReturn(['1|50|0' => 10.0]);
    app()->instance(PlanData::class, $data);
    $measure = app(\App\Services\Replenishment\PlanMeasure::class);

    expect($measure->measure('2026-12-10'))->toBe(2); // una fila por horizonte (7 y 14 días)
    $row = DB::table('forecast_accuracy')->where('horizon', 7)->first();
    expect([(float) $row->forecast_units, (float) $row->actual_units])->toBe([14.0, 10.0])
        ->and($measure->accuracy('line', '2026-12-10'))->toBe(['1|50|0' => ['pct' => 60, 'days' => 1]])
        ->and($measure->byProduct('2026-12-10')[0])->toMatchArray(['product_id' => 50, 'pct' => 60, 'days' => 1]);
    // con casi nada vendido no hay nada que medir: dijo 0,1 y se vendió 0
    DB::table('forecast_accuracy')->insert(['measured_on' => '2026-12-10', 'horizon' => 7, 'warehouse_id' => 1, 'product_id' => 60, 'variant_id' => 0,
        'forecast_units' => 0.1, 'actual_units' => 0]);
    expect($measure->accuracy('sku', '2026-12-10')['60|0'])->toBe(['pct' => null, 'days' => 1]);
});

it('el plan trae el rango probable de ventas y si el stock es cierto o provisional', function () {
    $plan = pvGenerado();
    expect($plan['lines'][0]['range7'])->toBe([14, 14])            // vende 2 todos los días: no varía
        ->and($plan['purchases'][0]['range7'])->toBe([14, 14])
        ->and($plan['purchases'][0]['stock_note'])->toBe('Stock sin conteo en Almacén 1')
        ->and($plan['lines'][0]['stock_confirmed'])->toBeNull();
    DB::table('inventories')->where('warehouse_id', 1)->where('product_id', 50)->update(['verified_at' => '2026-12-06 18:00:00']);
    expect(pvGenerado()['purchases'][0]['stock_note'])->toBe('Stock contado');
});

it('un solo número de días de stock: el Dashboard, el asistente y el calendario dicen lo mismo que el plan', function () {
    pvGenerado(); // vende 2 por día en el almacén 1; el proveedor tarda 3 días y la cobertura es 7 + 1
    $dash = $this->getJson('/api/scm/dashboard')->assertOk()->json();
    expect($dash['data'][0])->toMatchArray(['warehouse_id' => 1, 'product_id' => 50, 'available' => 30, 'days' => 15.0, 'light' => 'green'])
        ->and($dash['meta'])->toMatchArray(['red_count' => 0, 'orange_count' => 0, 'green_count' => 1]);
    DB::table('inventories')->where('warehouse_id', 1)->where('product_id', 50)->update(['quantity' => 4]); // 2 días: se acaba antes de que llegue una compra
    $low = app(\App\Services\Assistant\Tools\LowStockTool::class)->run([]);
    expect($low->data['productos'][0])->toMatchArray(['almacen' => 'Almacén Principal', 'alcanza_para_dias' => 2.0, 'disponible' => 4])
        ->and($low->data['cuantos'])->toBe(['rojo' => 1])
        ->and($this->getJson('/api/scm/dashboard')->json('meta.red_count'))->toBe(1)
        ->and(\App\Services\Replenishment\Coverage::counts(app(\App\Services\Replenishment\Coverage::class)->rows()))->toBe(['red' => 1, 'orange' => 0, 'green' => 0]);
});

it('la revisión antes de aprobar: los avisos con números siempre, y la IA (o su ejemplo sin clave)', function () {
    $f = (new PlanFixture())->warehouse(1, 1)->warehouse(2, 1)->warehouse(3, 1)->product(50)
        ->stock(1, 50, 0)->sells(1, 50, 2)->stock(2, 50, 0)->sells(2, 50, 0.05)->stock(3, 50, 12)->sells(3, 50, 0.5);
    $f->in['cpa']['50|1'] = ['meta_cpa' => 20.0, 'target' => 8.0, 'break_even' => 12.0];
    $f->in['constraints'] = ['purchases' => ['50|0' => 80], 'fixed_transfers' => ['3|2|50|0' => 10]];
    $plan = (new \App\Services\Replenishment\PlanEngine())->compute($f->in);
    $reviewer = app(\App\Services\Replenishment\PlanReviewer::class);
    $texts = array_column($reviewer->checks($plan), 'text');
    expect($texts[0])->toStartWith('Compras 80 de Producto 50 con el CPA encima del BE ($20,00 contra $12,00)')
        ->and(implode(' | ', $texts))->toContain('Mandas 10 de Producto 50 a Almacén 2, que en 30 días vendió 2')
        ->and(implode(' | ', $texts))->toContain('Pusiste 80 de Producto 50; el sistema recomendaba');

    config(['services.openai.key' => '']);
    $sin = $reviewer->review($plan);
    expect([$sin['source'], $sin['unknown_numbers']])->toBe(['example', []]);

    // .235 (ia-6; dueño, 14/12/2026: «el texto de la IA del plan pasa por el control de números»; 15/12/2026, pregunta 2
    // (A): solo $ y %): $400,00 (80 × $5,00) y $20,00 están en los datos; $999,00 y el 45 % no
    config(['services.openai.key' => 'clave-de-prueba']);
    $ai = ['resumen' => 'El plan compra por $400,00.', 'porque' => [],
        'avisos' => [['producto' => 'Producto 50', 'texto' => 'Con $20,00 de CPA (está en los datos), vendes $999,00 y acierta el 45 %.', 'nivel' => 'alto']]];
    \Illuminate\Support\Facades\Http::fake(['api.openai.com/*' => \Illuminate\Support\Facades\Http::sequence()
        ->push(['output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($ai)]]]]])
        ->push([], 500)]);
    $r = $reviewer->review($plan);
    expect($r['source'])->toBe('ai')->and($r['ai']['resumen'])->toBe('El plan compra por $400,00.')
        ->and($r['unknown_numbers'])->toBe(['$999,00', '45 %']);
    \Illuminate\Support\Facades\Http::assertSent(fn ($req) => str_contains($req->body(), 'avisos_con_numeros') && str_contains($req->body(), '$400,00')
        && !str_contains($req->body(), 'telefono'));

    // la IA falla (se guarda 12 horas por versión del plan: se limpia para preguntar otra vez): quedan los avisos con números
    \Illuminate\Support\Facades\Cache::flush();
    $e = $reviewer->review($plan);
    expect([$e['source'], $e['ai'], $e['unknown_numbers']])->toBe(['error', null, []]);
});

// .217 (dueño, 07/12/2026: "si el producto está en testeo y no le he comprado a nadie, no me debería frenar el plan")
it('sin proveedor el plan se aprueba igual: queda «Por conseguir» y sus traslados no se crean hasta que se compre', function () {
    // sin proveedor y sin «Llega a», el plan no le pone almacén a la compra (PlanEngine: receiving null)
    $plan = pvPlan([['product_id' => 50, 'recommended_qty' => 12], ['product_id' => 60, 'variant_id' => 601, 'recommended_qty' => 8, 'supplier_id' => null, 'receiving_warehouse_id' => null],
        ['product_id' => 60, 'variant_id' => 602, 'recommended_qty' => 4, 'supplier_id' => null, 'receiving_warehouse_id' => null]],
        [['from_warehouse_id' => 1, 'to_warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 601, 'quantity' => 5, 'depends_on_purchase' => true]]);
    // lo que tarda según el plan (aquí, lo que tardó la última compra): 3 días
    DB::table('forecast_purchase_recommendations')->where('forecast_id', $plan)->where('product_id', 50)->update(['detail' => json_encode(['lead_time_days' => 3])]);
    $out = $this->postJson("/api/finance/replenishment/plans/{$plan}/approve-version", ['constraints' => []])->assertOk();

    expect($out->json('message'))->toContain('1 producto sin proveedor quedó en «Pedidos» › «Por conseguir»')
        ->and(DB::table('inventory_purchases')->pluck('product_id')->all())->toBe([50])        // solo la que tiene proveedor
        ->and(DB::table('inventory_purchases')->value('expected_at'))->toBe(now()->addDays(3)->toDateString())
        ->and(DB::table('inventory_transfers')->count())->toBe(0);                           // el traslado de lo que no se compró espera
    $toGet = $this->getJson('/api/finance/replenishment/batches')->assertOk()->json('to_get');
    expect($toGet)->toHaveCount(1)
        ->and([$toGet[0]['product'], $toGet[0]['quantity'], $toGet[0]['sizes']])->toBe(['Comprimax', 12, 'S 8, M 4'])
        ->and($toGet[0]['warehouse'])->toBeNull();          // .235: sin «Llega a», no dice dónde llega (con «Llega a»: la prueba de abajo)

    // El dueño la consigue y la registra en Compras: sale de «Por conseguir»
    Carbon::setTestNow(now()->addHour());
    DB::table('inventory_purchases')->insert(['supplier_id' => 1, 'product_id' => 60, 'warehouse_id' => 1, 'quantity' => 12, 'total_amount' => 60, 'currency' => 'USD',
        'total_usd' => 60, 'unit_cost_usd' => 5, 'status' => 'pending', 'purchased_at' => now(), 'created_at' => now()]);
    expect($this->getJson('/api/finance/replenishment/batches')->json('to_get'))->toBe([]);
});

// .235 (inventario-11; dueño, 14/12/2026: «cambiar el proveedor rehace el plan con bulto, mínimo y plazo del nuevo;
// respeta «Llega a» sin proveedor»)
it('aprobar con otro proveedor usa su plazo: el pedido dice cuándo llega con lo que tarda él (.235)', function () {
    DB::table('suppliers')->insert(['id' => 2, 'name' => 'Cristóbal']);
    $plan = pvGenerado(fn (PlanFixture $f) => $f->supplierOption(50, 2, 'Cristóbal', 10, 1));
    // revisión del 15/12/2026: el plan dice si elegir otro proveedor rehace las cuentas (uno de antes no guardó las opciones)
    expect($plan['supplier_recalc'])->toBeTrue();
    // a Cristóbal nunca se le compró y no tiene costo en «Proveedores»: no toma los $5,00 del de antes, hay que escribirlo
    $this->postJson("/api/finance/replenishment/plans/{$plan['id']}/approve-version", ['constraints' => ['supplier' => [50 => 2]]])
        ->assertStatus(422)->assertJsonPath('message', 'Escribe el costo por unidad de Solo Brillo (§86).');
    expect(DB::table('inventory_purchases')->count())->toBe(0);
    $r = $this->postJson("/api/finance/replenishment/plans/{$plan['id']}/approve-version", ['constraints' => ['supplier' => [50 => 2], 'cost' => [50 => 6]]])->assertOk();
    $child = $r->json('summary.forecast_id');
    expect($r->json('plan.supplier_recalc'))->toBeTrue();
    $buy = DB::table('inventory_purchases')->first();
    expect([(int) $buy->supplier_id, (int) $buy->warehouse_id, (int) $buy->quantity, (float) $buy->unit_cost_usd])->toBe([2, 1, 26, 6.0])   // 2 × (10 + 7 + 1) − 10
        ->and(substr((string) $buy->expected_at, 0, 10))->toBe(now()->addDays(10)->toDateString());
    $rec = DB::table('forecast_purchase_recommendations')->where('forecast_id', $child)->first();
    expect((int) $rec->supplier_id)->toBe(2)
        ->and((float) json_decode((string) $rec->detail, true)['lead_time_days'])->toBe(10.0);
});

it('«Llega a» sin proveedor: el plan reparte desde ahí, pero al aprobar queda «Por conseguir», dice dónde llega y sus traslados esperan (.235)', function () {
    // sin proveedor; el 1 vende 1 por día y el 2 (la misma ciudad) 3
    $plan = pvGenerado(fn (PlanFixture $f) => $f->warehouse(2, 1)->product(50, [], null)->stock(1, 50, 0)->sells(1, 50, 1)->stock(2, 50, 0)->sells(2, 50, 3));
    $sim = $this->postJson("/api/finance/replenishment/plans/{$plan['id']}/simulate", ['constraints' => ['receiving' => [50 => 1]]])->assertOk()->json('plan');
    expect([$sim['purchases'][0]['receiving_warehouse_id'], $sim['purchases'][0]['recommended']])->toBe([1, 36])
        ->and(array_map(fn ($t) => [$t['from_warehouse_id'], $t['to_warehouse_id'], $t['quantity'], $t['depends_on_purchase']], $sim['transfers']))->toBe([[1, 2, 27, true]]);

    $this->postJson("/api/finance/replenishment/plans/{$plan['id']}/approve-version", ['constraints' => ['receiving' => [50 => 1]]])->assertOk();
    expect(DB::table('inventory_purchases')->count())->toBe(0)
        ->and(DB::table('inventory_transfers')->count())->toBe(0);                          // los arma el plan siguiente (.217)
    $toGet = $this->getJson('/api/finance/replenishment/batches')->json('to_get');
    expect([$toGet[0]['product'], $toGet[0]['quantity'], $toGet[0]['warehouse']])->toBe(['Solo Brillo', 36, 'Almacén Principal']);
});

// Ajuste del dueño 1 (15/12/2026, por el chat, sobre «Llega a» sin proveedor: «a o b, porque depende si el viaje a Valencia se
// va a hacer ese mismo día o al día siguiente»; se programa la (B)): los traslados de una compra «Por conseguir» se crean solos
// cuando el dueño registra la compra, «Pendiente» y atados a ella, desde el almacén donde llega; salen cuando él toca «Salió».

/** Registra en Compras una compra por recibir de Comprimax. */
function pcCompra($test, array $tallas, int $almacen = 1): \Illuminate\Testing\TestResponse
{
    return $test->postJson('/api/finance/purchases', ['supplier_id' => 1, 'product_id' => 60, 'warehouse_id' => $almacen, 'quantity' => array_sum($tallas),
        'variants' => $tallas, 'total_amount' => 5 * array_sum($tallas), 'currency' => 'USD', 'expected_at' => now()->addDays(2)->toDateString()])->assertCreated();
}

/** Los traslados que hay: [de, a, compra, estado, [talla => piezas]]. */
function pcTraslados(): array
{
    return DB::table('inventory_transfers')->orderBy('id')->get()->map(fn ($t) => [(int) $t->from_warehouse_id, (int) $t->to_warehouse_id,
        $t->purchase_id ? (int) $t->purchase_id : null, $t->status,
        DB::table('inventory_transfer_lines')->where('transfer_id', $t->id)->orderBy('variant_id')->pluck('quantity', 'variant_id')->map(fn ($q) => (int) $q)->all()])->all();
}

describe('los traslados de «Por conseguir» se crean al registrar la compra', function () {
    beforeEach(function () {
        (require database_path('migrations/2026_12_15_190000_to_get_transfers_on_at_publish.php'))->up(); // la columna y el interruptor encendido
        // Comprimax sin proveedor, «Llega a» el principal: 20 S y 10 M. De ahí, 12 S y 6 M a PYP y 4 S a Dalgo
        $this->plan = pvPlan([
            ['product_id' => 60, 'variant_id' => 601, 'recommended_qty' => 20, 'supplier_id' => null, 'receiving_warehouse_id' => 1],
            ['product_id' => 60, 'variant_id' => 602, 'recommended_qty' => 10, 'supplier_id' => null, 'receiving_warehouse_id' => 1],
        ], [
            ['from_warehouse_id' => 1, 'to_warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 601, 'quantity' => 12, 'depends_on_purchase' => true],
            ['from_warehouse_id' => 1, 'to_warehouse_id' => 3, 'product_id' => 60, 'variant_id' => 601, 'quantity' => 4, 'depends_on_purchase' => true],
            ['from_warehouse_id' => 1, 'to_warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 602, 'quantity' => 6, 'depends_on_purchase' => true],
        ]);
        $this->aprobado = $this->postJson("/api/finance/replenishment/plans/{$this->plan}/approve-version", ['constraints' => []])->assertOk();
    });

    it('al aprobar no se crea nada todavía: quedan «por armar» y «Por conseguir» lo dice', function () {
        // revisión: 2 traslados (PYP y Dalgo; las tallas van juntas), el mismo número que dice al registrar la compra
        expect($this->aprobado->json('message'))->toContain('1 producto sin proveedor quedó en «Pedidos» › «Por conseguir». Sus 2 traslados se crean solos cuando registres la compra.')
            ->and(DB::table('inventory_transfers')->count())->toBe(0)
            ->and(DB::table('forecast_transfer_recommendations')->where('forecast_id', $this->plan)->orderBy('id')->pluck('to_build_qty')->map(fn ($q) => (int) $q)->all())->toBe([12, 4, 6])
            ->and((int) DB::table('forecast_transfer_recommendations')->where('forecast_id', $this->plan)->sum('approved_qty'))->toBe(0);
        $toGet = $this->getJson('/api/finance/replenishment/batches')->json('to_get');
        expect([$toGet[0]['product'], $toGet[0]['quantity'], $toGet[0]['warehouse']])->toBe(['Comprimax', 30, 'Almacén Principal'])
            ->and($toGet[0]['transfers'])->toBe([['to' => 'Bodega Agencia: PYP', 'quantity' => 18], ['to' => 'Bodega Agencia: Dalgo', 'quantity' => 4]])
            ->and($this->getJson("/api/finance/replenishment/plans/{$this->plan}")->json('plan.to_get_transfers'))->toBeTrue();
    });

    it('compra completa: los traslados nacen «Pendiente», atados a la compra, desde el principal', function () {
        $r = pcCompra($this, [601 => 20, 602 => 10]);
        $compra = $r->json('purchase.id');
        expect(pcTraslados())->toBe([[1, 2, $compra, 'pending', [601 => 12, 602 => 6]], [1, 3, $compra, 'pending', [601 => 4]]])
            ->and($r->json('message'))->toContain("Se crearon solos 2 traslados «Pendiente» del plan #{$this->plan} desde Almacén Principal: 18 a Bodega Agencia: PYP, 4 a Bodega Agencia: Dalgo. Salen cuando llegue la compra y toques «Salió» en Inventario › «En camino».")
            ->and(DB::table('forecast_transfer_recommendations')->where('forecast_id', $this->plan)->orderBy('id')->pluck('approved_qty')->map(fn ($q) => (int) $q)->all())->toBe([12, 4, 6])
            ->and(DB::table('inventory_audit_logs')->where('action', 'plan_transfers_built')->count())->toBe(1)
            ->and($this->getJson('/api/finance/replenishment/batches')->json('to_get'))->toBe([]);   // ya no está «Por conseguir»
        // mientras la compra no llega, «Salió» espera (§58)
        $t = \App\Models\InventoryTransfer::orderBy('id')->firstOrFail();
        expect(fn () => app(InventoryTransfers::class)->dispatch($t))->toThrow(ValidationException::class);
    });

    it('compra menor: cada traslado baja en la misma proporción de su talla (hacia abajo)', function () {
        $r = pcCompra($this, [601 => 15, 602 => 5]);
        $compra = $r->json('purchase.id');
        // S: 15 de 20 → 12 × 15/20 = 9 y 4 × 15/20 = 3; M: 5 de 10 → 6 × 5/10 = 3
        expect(pcTraslados())->toBe([[1, 2, $compra, 'pending', [601 => 9, 602 => 3]], [1, 3, $compra, 'pending', [601 => 3]]])
            ->and($r->json('message'))->toContain('12 a Bodega Agencia: PYP, 3 a Bodega Agencia: Dalgo')
            ->and($r->json('message'))->toContain('Compraste menos de lo aprobado: bajaron en la misma proporción.');
    });

    it('compra que ya llegó (registrada como recibida): los traslados pueden salir enseguida', function () {
        $p = app(\App\Services\Finance\InventoryPurchases::class);
        $compra = $p->create(['product_id' => 60, 'warehouse_id' => 1, 'quantity' => 30, 'variants' => [601 => 20, 602 => 10], 'supplier_id' => 1,
            'total_amount' => 150, 'currency' => 'USD', 'payment_type' => 'credit', 'due_date' => '2026-12-30']);
        expect(pcTraslados())->toBe([[1, 2, $compra->id, 'pending', [601 => 12, 602 => 6]], [1, 3, $compra->id, 'pending', [601 => 4]]])
            ->and($p->toGetNote())->toContain('Salen cuando toques «Salió» en Inventario › «En camino».');
        $t = app(InventoryTransfers::class)->dispatch(\App\Models\InventoryTransfer::orderBy('id')->firstOrFail());
        expect($t->status)->toBe('in_transit');
    });

    it('si la compra llega a otro almacén, no se crea nada y se avisa', function () {
        $r = pcCompra($this, [601 => 20, 602 => 10], 3);
        expect(DB::table('inventory_transfers')->count())->toBe(0)
            ->and($r->json('message'))->toContain("Ojo: el plan #{$this->plan} esperaba Comprimax en Almacén Principal y esta compra llega a Bodega Agencia: Dalgo: sus traslados (22 piezas) no se crearon.")
            ->and(DB::table('inventory_audit_logs')->where('action', 'plan_transfers_skipped')->count())->toBe(1);
        // se equivocó: la cancela y la registra en el almacén del plan → ahí sí
        app(\App\Services\Finance\InventoryPurchases::class)->cancel(\App\Models\InventoryPurchase::findOrFail($r->json('purchase.id')), 'Era al principal');
        $compra = pcCompra($this, [601 => 20, 602 => 10])->json('purchase.id');
        expect(array_column(pcTraslados(), 2))->toBe([$compra, $compra]);
    });

    it('si ya se aprobó un plan más nuevo, no se crean (ese plan ya los calcula)', function () {
        Carbon::setTestNow(now()->addHour());
        $nuevo = pvPlan([['product_id' => 50, 'recommended_qty' => 12]]);
        $this->postJson("/api/finance/replenishment/plans/{$nuevo}/approve-version", ['constraints' => []])->assertOk();
        $r = pcCompra($this, [601 => 20, 602 => 10]);
        expect(DB::table('inventory_transfers')->count())->toBe(0)
            ->and($r->json('message'))->not->toContain('traslado');
    });

    it('registrar dos veces: se crean una sola vez (aunque se cancele la primera compra)', function () {
        $primera = pcCompra($this, [601 => 20, 602 => 10])->json('purchase.id');
        $r = pcCompra($this, [601 => 20, 602 => 10]);
        expect(DB::table('inventory_transfers')->count())->toBe(2)
            ->and($r->json('message'))->toContain("Los traslados del plan #{$this->plan} para Comprimax ya se habían creado con la compra #{$primera}: no se crean otra vez.");
        app(\App\Services\Finance\InventoryPurchases::class)->cancel(\App\Models\InventoryPurchase::findOrFail($primera), 'Repetida');
        pcCompra($this, [601 => 20, 602 => 10]);
        expect(DB::table('inventory_transfers')->count())->toBe(2)
            ->and(DB::table('inventory_audit_logs')->where('action', 'plan_transfers_built')->count())->toBe(1);
    });

    it('apagado (Reabastecimiento › Configuración), es como antes: al aprobar bajan a 0 y no se crean al comprar', function () {
        app(\App\Services\Replenishment\ReplenishmentConfig::class)->updateSettings(['to_get_transfers' => 0]);
        Carbon::setTestNow(now()->addHour());
        $otro = pvPlan([['product_id' => 60, 'variant_id' => 601, 'recommended_qty' => 20, 'supplier_id' => null, 'receiving_warehouse_id' => 1]],
            [['from_warehouse_id' => 1, 'to_warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 601, 'quantity' => 12, 'depends_on_purchase' => true]]);
        $out = $this->postJson("/api/finance/replenishment/plans/{$otro}/approve-version", ['constraints' => []])->assertOk();
        expect($out->json('message'))->not->toContain('se crea')
            ->and(DB::table('forecast_transfer_recommendations')->where('forecast_id', $otro)->value('to_build_qty'))->toBeNull();
        pcCompra($this, [601 => 20]);
        expect(DB::table('inventory_transfers')->count())->toBe(0);
    });

    it('la migración es idempotente y deja su anotación en la auditoría', function () {
        $log = fn () => DB::table('inventory_audit_logs')->where('action', 'replenishment_settings_updated')->count();
        expect($log())->toBe(1)
            ->and(app(\App\Services\Replenishment\ReplenishmentConfig::class)->settings()['to_get_transfers'])->toBe(1);
        (require database_path('migrations/2026_12_15_190000_to_get_transfers_on_at_publish.php'))->up();
        expect($log())->toBe(1);
        (require database_path('migrations/2026_12_15_190000_to_get_transfers_on_at_publish.php'))->down();
        expect(app(\App\Services\Replenishment\ReplenishmentConfig::class)->settings()['to_get_transfers'])->toBe(0);
    });

    // Revisión del ajuste 1 (15/12/2026)

    it('revisión: la compra que ya llegó a otro almacén no propone cancelarla (no se puede): plan nuevo, sin registrarla otra vez', function () {
        $p = app(\App\Services\Finance\InventoryPurchases::class);
        $compra = $p->create(['product_id' => 60, 'warehouse_id' => 3, 'quantity' => 30, 'variants' => [601 => 20, 602 => 10], 'supplier_id' => 1,
            'total_amount' => 150, 'currency' => 'USD', 'payment_type' => 'credit', 'due_date' => '2026-12-30']);
        expect($compra->status)->toBe('received')
            ->and($p->toGetNote())->toContain('sus traslados (22 piezas) no se crearon. Esta compra ya entró al stock de Bodega Agencia: Dalgo: no la registres otra vez. Genera un plan nuevo para repartirla desde ahí.')
            ->and($p->toGetNote())->not->toContain('cancela')
            ->and(DB::table('inventory_transfers')->count())->toBe(0);
        // de verdad no se puede cancelar (por eso ya no se propone)
        expect(fn () => $p->cancel($compra, 'Era al principal'))->toThrow(ValidationException::class);
    });

    it('revisión: si al recibir llega menos, los traslados bajan en la misma proporción (como si se hubiera registrado así) y no se llevan stock de antes', function () {
        $compra = pcCompra($this, [601 => 20, 602 => 10])->json('purchase.id');
        $r = $this->postJson("/api/finance/purchases/{$compra}/receive", ['quantity' => 20, 'variants' => [601 => 15, 602 => 5], 'total_amount' => 100,
            'currency' => 'USD', 'payment_type' => 'credit', 'due_date' => '2026-12-30'])->assertOk();
        // lo mismo que registrar 15 S y 5 M de una vez: 9 S y 3 M a PYP, 3 S a Dalgo
        expect(pcTraslados())->toBe([[1, 2, $compra, 'pending', [601 => 9, 602 => 3]], [1, 3, $compra, 'pending', [601 => 3]]])
            ->and($r->json('message'))->toContain("Llegó menos de lo registrado: sus traslados del plan #{$this->plan} bajaron en la misma proporción: 12 a Bodega Agencia: PYP, 3 a Bodega Agencia: Dalgo.")
            ->and(DB::table('forecast_transfer_recommendations')->where('forecast_id', $this->plan)->orderBy('id')->pluck('approved_qty')->map(fn ($q) => (int) $q)->all())->toBe([9, 3, 3])
            ->and(DB::table('inventory_audit_logs')->where('action', 'plan_transfers_lowered')->count())->toBe(1)
            ->and(DB::table('inventory_audit_logs')->where('action', 'transfer_lowered')->count())->toBe(2);
        foreach (\App\Models\InventoryTransfer::orderBy('id')->get() as $t) {
            app(InventoryTransfers::class)->dispatch($t);
        }
        // el principal tenía 10 S y 10 M; llegaron 15 S y 5 M y salieron 12 S y 3 M: lo de antes no se tocó
        expect(DB::table('inventory_variants')->where('warehouse_id', 1)->orderBy('variant_id')->pluck('quantity', 'variant_id')->map(fn ($q) => (int) $q)->all())
            ->toBe([601 => 13, 602 => 12]);
    });

    it('revisión: al recibir, el traslado que queda sin piezas se cancela; si llega todo, no cambia nada', function () {
        $compra = pcCompra($this, [601 => 20, 602 => 10])->json('purchase.id');
        $p = app(\App\Services\Finance\InventoryPurchases::class);
        $p->receive(\App\Models\InventoryPurchase::findOrFail($compra), ['quantity' => 12, 'variants' => [601 => 2, 602 => 10], 'total_amount' => 60,
            'currency' => 'USD', 'payment_type' => 'credit', 'due_date' => '2026-12-30']);
        // S: 2 de 20 → 12 × 2/20 = 1 a PYP y 4 × 2/20 = 0 a Dalgo (se cancela); M llegó entero
        expect(pcTraslados())->toBe([[1, 2, $compra, 'pending', [601 => 1, 602 => 6]], [1, 3, $compra, 'cancelled', [601 => 4]]])
            ->and($p->toGetNote())->toContain(': 7 a Bodega Agencia: PYP. Se canceló el de Bodega Agencia: Dalgo: no llegó nada para él.');
    });

    it('revisión: si al recibir llega todo, los traslados no cambian', function () {
        $compra = pcCompra($this, [601 => 20, 602 => 10])->json('purchase.id');
        $r = $this->postJson("/api/finance/purchases/{$compra}/receive", ['quantity' => 30, 'variants' => [601 => 20, 602 => 10], 'total_amount' => 150,
            'currency' => 'USD', 'payment_type' => 'credit', 'due_date' => '2026-12-30'])->assertOk();
        expect(pcTraslados())->toBe([[1, 2, $compra, 'pending', [601 => 12, 602 => 6]], [1, 3, $compra, 'pending', [601 => 4]]])
            ->and($r->json('message'))->not->toContain('traslado');
    });

    it('revisión: si se recibe en otro almacén, sus traslados se cancelan y ninguno sale con el stock de antes', function () {
        $compra = pcCompra($this, [601 => 20, 602 => 10])->json('purchase.id');
        $p = app(\App\Services\Finance\InventoryPurchases::class);
        $p->receive(\App\Models\InventoryPurchase::findOrFail($compra), ['quantity' => 30, 'variants' => [601 => 20, 602 => 10], 'total_amount' => 150,
            'currency' => 'USD', 'payment_type' => 'credit', 'due_date' => '2026-12-30', 'warehouse_id' => 2, 'on_behalf_reason' => 'Llegó directo a PYP']);
        expect(array_column(pcTraslados(), 3))->toBe(['cancelled', 'cancelled'])
            ->and($p->toGetNote())->toContain("Ojo: esta compra llegó a Bodega Agencia: PYP y sus traslados del plan #{$this->plan} para Comprimax salían de Almacén Principal: se cancelaron los 2. Genera un plan nuevo para repartirla desde ahí.")
            ->and(DB::table('inventory_audit_logs')->where('action', 'plan_transfers_cancelled')->count())->toBe(1)
            ->and(DB::table('inventory_variants')->where('warehouse_id', 1)->orderBy('variant_id')->pluck('quantity')->map(fn ($q) => (int) $q)->all())->toBe([10, 10]);
    });

    it('revisión: un traslado atado a una compra que llegó a otro almacén no sale (cualquier traslado, también los del plan con proveedor)', function () {
        $p = app(\App\Services\Finance\InventoryPurchases::class);
        $compra = $p->createPending(['supplier_id' => 1, 'product_id' => 50, 'warehouse_id' => 1, 'quantity' => 10, 'total_amount' => 50, 'currency' => 'USD',
            'expected_at' => '2026-12-09', \App\Services\Finance\InventoryPurchases::FROM_PLAN => true]);
        $t = app(InventoryTransfers::class)->create(1, 3, [['product_id' => 50, 'quantity' => 5]], 'Plan', \App\Models\InventoryTransfer::PENDING, $compra->id);
        $p->receive($compra, ['quantity' => 10, 'total_amount' => 50, 'currency' => 'USD', 'payment_type' => 'credit', 'due_date' => '2026-12-30',
            'warehouse_id' => 2, 'on_behalf_reason' => 'Llegó directo a PYP']);
        expect(fn () => app(InventoryTransfers::class)->dispatch($t))
            ->toThrow(ValidationException::class, 'La compra #' . $compra->id . ' llegó a Bodega Agencia: PYP, no a Almacén Principal: este traslado salía con ella.');
        expect((int) DB::table('inventories')->where('warehouse_id', 1)->where('product_id', 50)->value('quantity'))->toBe(30);
    });

    it('revisión: sin decir las tallas no se crea ni se marca nada (y no dice «ya se habían creado»); registrada otra vez con tallas, sí', function () {
        $r = $this->postJson('/api/finance/purchases', ['supplier_id' => 1, 'product_id' => 60, 'warehouse_id' => 1, 'quantity' => 30,
            'total_amount' => 150, 'currency' => 'USD', 'expected_at' => now()->addDays(2)->toDateString()])->assertCreated();
        expect(DB::table('inventory_transfers')->count())->toBe(0)
            ->and($r->json('message'))->toContain('30 piezas no dicen su talla: los traslados de S, M no se crearon. Para que se creen, cancela la compra y regístrala otra vez con sus tallas.')
            ->and(DB::table('forecast_transfer_recommendations')->where('forecast_id', $this->plan)->whereNotNull('built_at')->count())->toBe(0);
        app(\App\Services\Finance\InventoryPurchases::class)->cancel(\App\Models\InventoryPurchase::findOrFail($r->json('purchase.id')), 'Sin tallas');
        $otra = pcCompra($this, [601 => 20, 602 => 10]);
        expect($otra->json('message'))->toContain('Se crearon solos 2 traslados')->not->toContain('ya se habían creado')
            ->and(array_column(pcTraslados(), 2))->toBe([$otra->json('purchase.id'), $otra->json('purchase.id')]);
    });

    it('revisión: con solo algunas tallas, se crean las que vienen y el aviso dice cuáles no', function () {
        $r = $this->postJson('/api/finance/purchases', ['supplier_id' => 1, 'product_id' => 60, 'warehouse_id' => 1, 'quantity' => 30, 'variants' => [601 => 20],
            'total_amount' => 150, 'currency' => 'USD', 'expected_at' => now()->addDays(2)->toDateString()])->assertCreated();
        $compra = $r->json('purchase.id');
        expect(pcTraslados())->toBe([[1, 2, $compra, 'pending', [601 => 12]], [1, 3, $compra, 'pending', [601 => 4]]])
            ->and($r->json('message'))->toContain('10 piezas no dicen su talla: los traslados de M no se crearon.')
            ->and(DB::table('forecast_transfer_recommendations')->where('forecast_id', $this->plan)->orderBy('id')->get()->map(fn ($x) => $x->built_at !== null)->all())->toBe([true, true, false]);
    });

    it('.249: mientras su compra está por llegar no salen como «traslados olvidados»; 3 días después de recibirla, sí, con «Salió»', function () {
        $compra = pcCompra($this, [601 => 20, 602 => 10])->json('purchase.id');
        Carbon::setTestNow(now()->addDays(6)); // llegaba en 2 días: 4 de atraso, todavía se espera (el tope es 7)
        expect(app(InventoryTransfers::class)->forgotten())->toBe([]);

        $this->postJson("/api/finance/purchases/{$compra}/receive", ['quantity' => 30, 'variants' => [601 => 20, 602 => 10], 'total_amount' => 150,
            'currency' => 'USD', 'payment_type' => 'credit', 'due_date' => '2026-12-30'])->assertOk();
        Carbon::setTestNow(now()->addDays(3)->subHour());
        expect(app(InventoryTransfers::class)->forgotten())->toBe([]); // recibida hace menos de 3 días

        Carbon::setTestNow(now()->addHours(2));
        $rows = collect(app(InventoryTransfers::class)->forgotten());
        expect($rows->map(fn ($r) => [$r['to'], $r['units'], $r['purchase_id'], $r['action'], $r['can_act'], $r['days']])->all())->toBe([
            ['Bodega Agencia: PYP', 18, $compra, 'dispatch', true, 3],   // van a agencias: «Salió» (ellas los cuentan al llegar)
            ['Bodega Agencia: Dalgo', 4, $compra, 'dispatch', true, 3],
        ]);
    });

    it('.249: si se cancela su compra, sus traslados salen como olvidados y solo se pueden cancelar', function () {
        $compra = pcCompra($this, [601 => 20, 602 => 10])->json('purchase.id');
        app(\App\Services\Finance\InventoryPurchases::class)->cancel(\App\Models\InventoryPurchase::findOrFail($compra), 'No la vendieron');
        Carbon::setTestNow(now()->addDays(3)->addHour()); // 3 días desde que se crearon
        $rows = collect(app(InventoryTransfers::class)->forgotten());
        expect($rows->pluck('can_act')->all())->toBe([false, false])
            ->and($rows->pluck('can_cancel')->all())->toBe([true, true])
            ->and($rows->first()['act_why'])->toBe("La compra #{$compra} se canceló: este traslado ya no puede salir. Cancélalo.");
    });
});

it('«Llega a» sin proveedor con el interruptor encendido: el aviso del plan dice que sus traslados se crean solos (ajuste del dueño 1)', function () {
    (require database_path('migrations/2026_12_15_190000_to_get_transfers_on_at_publish.php'))->up();
    $plan = pvGenerado(fn (PlanFixture $f) => $f->warehouse(2, 1)->product(50, [], null)->stock(1, 50, 0)->sells(1, 50, 1)->stock(2, 50, 0)->sells(2, 50, 3));
    $sim = $this->postJson("/api/finance/replenishment/plans/{$plan['id']}/simulate", ['constraints' => ['receiving' => [50 => 1]]])->assertOk()->json('plan');
    expect(array_column($sim['alerts'], 'text'))->toContain('Falta su proveedor (Reabastecimiento › Proveedores): la compra llega a Almacén 1 y sus traslados se crean solos cuando registres la compra.')
        ->and($sim['to_get_transfers'])->toBeTrue();
    // y al aprobar, el traslado al 2 (27) queda «por armar»
    $this->postJson("/api/finance/replenishment/plans/{$plan['id']}/approve-version", ['constraints' => ['receiving' => [50 => 1]]])->assertOk();
    expect(DB::table('forecast_transfer_recommendations')->where('to_build_qty', '>', 0)->pluck('to_build_qty')->map(fn ($q) => (int) $q)->all())->toBe([27]);
});
