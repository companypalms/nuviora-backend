<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Finance\CashDashboard;
use App\Services\Finance\FinancialCpa;
use App\Services\Inventory\InventoryTransfers;
use App\Services\Meta\MetaAdsData;
use App\Services\Replenishment\PlanApproval;
use App\Services\Replenishment\PlanData;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// .210 (dueño, 05/12/2026, «apruebo»): los datos correctos del plan: la venta donde salió la pieza, los días sin stock, lo de
// «Sin Stock» por lo que de verdad se entrega, lo que ya viene, las compras atrasadas, la primera compra y el estado de Meta.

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
        $t->unsignedBigInteger('warehouse_id')->nullable(), $t->unsignedBigInteger('city_id')->nullable(), $t->timestamps()]);
    Schema::create('order_products', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id')->nullable(),
        $t->integer('quantity')->default(1), $t->timestamps()]);
    Schema::create('notifications', fn ($t) => [$t->uuid('id')->primary(), $t->string('type'), $t->morphs('notifiable'), $t->text('data'), $t->timestamp('read_at')->nullable(), $t->timestamps()]);
    (require database_path('migrations/2026_12_05_210000_create_custody_cases_table.php'))->up(); // .202
    (require database_path('migrations/2026_12_14_171035_add_owed_to_custody_cases.php'))->up(); // revisión de la .224: lo que el motorizado todavía debe
    (require database_path('migrations/2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases.php'))->up(); // P1S2: la «Falta» apartada y lo dañado con foto
    (require database_path('migrations/2026_12_05_230000_add_signed_receipts.php'))->up();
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
        $t->unsignedBigInteger('receiving_warehouse_id')->nullable(), $t->unsignedBigInteger('city_id')->nullable(), $t->decimal('expected_unit_cost_usd', 12, 4)->nullable(),
        $t->boolean('is_active')->default(true), $t->boolean('is_preferred')->default(false), $t->timestamps()]);
    Schema::create('order_financials', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('product_id')->nullable(), $t->string('outcome')->nullable(),
        $t->string('kind')->default('normal'), $t->date('delivered_date')->nullable(), $t->date('created_date')->nullable(), $t->timestamps()]);
    Schema::create('product_inventory_settings', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('commercial_status')->default('active'),
        $t->decimal('coverage_days', 5, 1)->nullable(), $t->decimal('safety_days', 5, 1)->nullable(), $t->integer('sin_stock_pct')->nullable(), $t->timestamps()]);
    Schema::create('product_ad_settings', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('mode'), $t->timestamps()]);
    Schema::create('product_profiles', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('phase')->nullable(), $t->timestamps()]);
    Schema::create('meta_campaigns', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id')->nullable(), $t->unsignedBigInteger('city_id')->nullable(), $t->string('effective_status')->nullable(), $t->timestamps()]);
    Schema::create('replenishment_routes', fn ($t) => [$t->id(), $t->string('name'), $t->decimal('lead_time_days', 4, 1)->default(1), $t->boolean('is_active')->default(true), $t->timestamps()]);
    Schema::create('inventory_transfer_trips', fn ($t) => [$t->id(), $t->date('trip_date')->nullable(), $t->decimal('unit_cost_usd', 12, 4)->nullable(), $t->timestamp('voided_at')->nullable(), $t->timestamps()]);
    Schema::create('inventory_lots', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('cost_source')->nullable(), $t->decimal('unit_cost_usd', 14, 4)->nullable(), $t->timestamp('received_at')->nullable(), $t->timestamps()]);
    (require database_path('migrations/2026_12_05_220000_create_stock_daily_snapshots_table.php'))->up(); // .203
    (require database_path('migrations/2026_12_06_010000_add_packs_and_purchase_batches.php'))->up(); // .212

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
    Carbon::setTestNow('2026-12-10 10:00:00');
    $meta = Mockery::mock(MetaAdsData::class);
    $meta->shouldReceive('dailySpend')->andReturn(collect());
    app()->instance(MetaAdsData::class, $meta);
    $cpa = Mockery::mock(FinancialCpa::class);
    $cpa->shouldReceive('latest')->andReturn([]);
    app()->instance(FinancialCpa::class, $cpa);
    $cash = Mockery::mock(CashDashboard::class);
    $cash->shouldReceive('build')->andReturn([]);
    app()->instance(CashDashboard::class, $cash);
});

afterEach(fn () => Carbon::setTestNow());

/** Un pedido de PYP entregado el $day, con su salida desde el almacén $from (o sin salida si $from es null). */
function pdEntregado(int $id, string $day, ?int $from, int $product = 50, int $qty = 1): void
{
    DB::table('orders')->insert(['id' => $id, 'name' => "#{$id}", 'status_id' => 3, 'agency_id' => 4, 'city_id' => 1, 'created_at' => "{$day} 08:00:00"]);
    DB::table('order_products')->insert(['order_id' => $id, 'product_id' => $product, 'quantity' => $qty]);
    DB::table('order_financials')->insert(['order_id' => $id, 'product_id' => $product, 'outcome' => 'delivered', 'delivered_date' => $day, 'created_date' => $day]);
    if ($from) {
        DB::table('inventory_movements')->insert(['product_id' => $product, 'from_warehouse_id' => $from, 'quantity' => $qty, 'movement_type' => 'out',
            'reference_type' => 'Order', 'reference_id' => $id, 'created_at' => "{$day} 09:00:00"]);
    }
}

it('la venta se cuenta en el almacén de donde salió la pieza; sin salida, en el de su agencia', function () {
    pdEntregado(1, '2026-12-08', 1);          // PYP, pero la pieza salió del principal
    pdEntregado(2, '2026-12-08', null);       // sin movimientos: en el de su agencia (PYP)
    $in = app(PlanData::class)->build(7);
    expect($in['delivered']['1|50|0'] ?? null)->toBe([2 => 1.0])
        ->and($in['delivered']['2|50|0'] ?? null)->toBe([2 => 1.0]);
});

it('los días sin stock salen de la foto diaria: empezó el día sin nada libre y no se entregó', function () {
    foreach (['2026-12-06', '2026-12-07'] as $d) {   // las noches del 6 y del 7 sin stock: el 7 y el 8 empezaron vacíos
        DB::table('stock_daily_snapshots')->insert(['snapshot_date' => $d, 'warehouse_id' => 2, 'product_id' => 50, 'variant_id' => 0, 'stock' => 0, 'available' => 0, 'source' => 'night']);
    }
    pdEntregado(3, '2026-12-08', 2);           // el 8 sí entregó (le llegó algo): ese día no cuenta como sin stock
    $in = app(PlanData::class)->build(7);
    expect($in['stockout_days']['2|50'] ?? null)->toBe([3 => true]);
});

// .235 (inventario-1; dueño, 14/12/2026: «el plan cuenta los días sin stock talla por talla»; 15/12/2026, pregunta 3 (A):
// las piezas sin talla se quedan así, y esas noches se mira el producto entero)
it('los días sin stock van talla por talla; con piezas sin talla o con el relleno, se mira el producto entero (.235)', function () {
    $foto = fn (string $d, int $p, int $v, int $free, string $source = 'night') => DB::table('stock_daily_snapshots')->insert(['snapshot_date' => $d,
        'warehouse_id' => 2, 'product_id' => $p, 'variant_id' => $v, 'stock' => $free, 'available' => $source === 'night' ? $free : null, 'source' => $source]);
    $foto('2026-12-05', 60, 0, 0, 'backfill');          // el relleno: solo el producto, en 0 (empezó así el 6: hace 4 días)
    foreach (['2026-12-06', '2026-12-07'] as $d) {      // sin piezas sin talla; la S con 4; la M sin fila (hace 3 y 2 días)
        $foto($d, 60, 0, 0);
        $foto($d, 60, 601, 4);
    }
    $foto('2026-12-08', 60, 0, 3);                       // 3 sin talla (pueden ser de cualquier talla) y la S en 0 (hace 1 día)
    $foto('2026-12-08', 60, 601, 0);
    $foto('2026-12-06', 50, 0, 0);                       // Solo Brillo no tiene tallas: va como siempre
    $in = app(PlanData::class)->build(7);
    $dias = fn (?array $d) => $d === null ? null : collect(array_keys($d))->sort()->values()->all();

    expect($dias($in['stockout_by_size']['2|60|602'] ?? null))->toBe([2, 3, 4])   // el 1 no: había piezas sin talla
        ->and($dias($in['stockout_by_size']['2|60|601'] ?? null))->toBe([4])       // la S tenía; el 1, por las piezas sin talla
        ->and($in['stockout_days']['2|60'] ?? null)->toBe([4 => true])             // el producto entero, como antes
        ->and($in['last_stock']['2|60'] ?? null)->toBe(1)                          // sin cambio: por producto
        ->and($in['stockout_days']['2|50'] ?? null)->toBe([3 => true])
        ->and(array_values(array_filter(array_keys($in['stockout_by_size']), fn ($k) => explode('|', $k)[1] === '50')))->toBe([]);
});

it('lo de «Sin Stock» vale lo que de verdad se entrega; el estado de Meta Ads y la primera compra', function () {
    foreach (range(1, 10) as $i) {               // 10 creados en la ventana madura, 6 entregados
        DB::table('order_financials')->insert(['order_id' => 100 + $i, 'product_id' => 50, 'outcome' => $i <= 6 ? 'delivered' : 'cancelled', 'kind' => 'normal',
            'created_date' => '2026-11-28']);
    }
    DB::table('product_ad_settings')->insert(['product_id' => 60, 'mode' => 'liquidation']);
    DB::table('inventory_purchases')->insert(['supplier_id' => 1, 'product_id' => 50, 'warehouse_id' => 1, 'quantity' => 5, 'total_amount' => 10, 'currency' => 'USD',
        'total_usd' => 10, 'unit_cost_usd' => 2, 'status' => 'received']);
    $in = app(PlanData::class)->build(7);
    expect($in['products'][50]['sin_stock_pct'])->toBe(60)
        ->and($in['products'][60]['status'])->toBe('liquidation')
        ->and($in['products'][50]['first_purchase'])->toBeFalse()
        ->and($in['products'][60]['first_purchase'])->toBeTrue();
});

it('lo que ya viene: un traslado aprobado que no sale; y una compra atrasada más de 7 días no se cuenta', function () {
    app(InventoryTransfers::class)->create(1, 2, [['product_id' => 50, 'quantity' => 4]], null, 'pending');
    DB::table('inventory_purchases')->insert([
        ['supplier_id' => 1, 'product_id' => 60, 'warehouse_id' => 1, 'quantity' => 10, 'total_amount' => 10, 'currency' => 'USD', 'total_usd' => 10, 'unit_cost_usd' => 1,
            'status' => 'pending', 'expected_at' => '2026-12-01'],
        ['supplier_id' => 1, 'product_id' => 60, 'warehouse_id' => 1, 'quantity' => 7, 'total_amount' => 7, 'currency' => 'USD', 'total_usd' => 7, 'unit_cost_usd' => 1,
            'status' => 'pending', 'expected_at' => '2026-12-12'],
    ]);
    $in = app(PlanData::class)->build(7);
    expect($in['stock']['1|50|0']['available'])->toBe(26)
        ->and($in['stock']['2|50|0']['in_transit'])->toBe(4)
        ->and(array_column($in['stock']['1|60|0']['incoming'], 'qty'))->toBe([7])
        ->and(array_column($in['overdue_purchases'], 'quantity'))->toBe([10]);
});

// .235 (inventario-10; dueño, 14/12/2026: «los traslados que esperan una compra se cuentan recién cuando la compra llega»)

/** Una compra por recibir (o en otro estado) de 20 Solo Brillo al almacén principal, y su traslado de 8 a PYP que la espera. */
function pdCompraConTraslado(string $status = 'pending', ?string $expected = '2026-12-13'): array
{
    $id = DB::table('inventory_purchases')->insertGetId(['supplier_id' => 1, 'product_id' => 50, 'warehouse_id' => 1, 'quantity' => 20, 'total_amount' => 100,
        'currency' => 'USD', 'total_usd' => 100, 'unit_cost_usd' => 5, 'status' => $status, 'expected_at' => $expected]);
    $transfer = app(InventoryTransfers::class)->create(1, 2, [['product_id' => 50, 'quantity' => 8]], null, 'pending', $id);

    return [$id, $transfer];
}

it('un traslado que espera una compra que no llegó cuenta el día que llega la compra (.235)', function () {
    [$id] = pdCompraConTraslado();
    $in = app(PlanData::class)->build(7);
    expect($in['stock']['1|50|0']['available'])->toBe(30)                       // no 22: esas 8 salen de la compra
        ->and($in['stock']['1|50|0']['incoming'])->toBe([['qty' => 20, 'expected_at' => '2026-12-13'], ['qty' => -8, 'expected_at' => '2026-12-13']])
        ->and($in['stock']['2|50|0']['in_transit'])->toBe(0)                    // PYP no está cubierto antes de tiempo
        ->and($in['stock']['2|50|0']['incoming'])->toBe([['qty' => 8, 'expected_at' => '2026-12-13', 'from_warehouse_id' => 1]]);

    // la compra sin fecha cuenta como que llega hoy, y su traslado también
    DB::table('inventory_purchases')->where('id', $id)->update(['expected_at' => null]);
    $in = app(PlanData::class)->build(7);
    expect($in['stock']['1|50|0']['available'])->toBe(30)
        ->and($in['stock']['1|50|0']['incoming'])->toBe([['qty' => 20, 'expected_at' => null], ['qty' => -8, 'expected_at' => null]])
        ->and($in['stock']['2|50|0']['incoming'])->toBe([['qty' => 8, 'expected_at' => null, 'from_warehouse_id' => 1]]);

    // recibida: es un traslado pendiente como cualquiera
    DB::table('inventory_purchases')->where('id', $id)->update(['status' => 'received', 'expected_at' => '2026-12-13']);
    $in = app(PlanData::class)->build(7);
    expect([$in['stock']['1|50|0']['available'], $in['stock']['2|50|0']['in_transit']])->toBe([22, 8])
        ->and($in['stock']['1|50|0']['incoming'])->toBe([]);

    // cancelada, o con más de 7 días de atraso: su traslado no cuenta ni en el origen ni en el destino
    foreach ([['cancelled', '2026-12-13'], ['pending', '2026-12-02']] as [$status, $at]) {
        DB::table('inventory_purchases')->where('id', $id)->update(['status' => $status, 'expected_at' => $at]);
        $in = app(PlanData::class)->build(7);
        expect($in['stock']['1|50|0']['available'])->toBe(30)
            ->and($in['stock']['1|50|0']['incoming'])->toBe([])
            ->and($in['stock']['2|50|0'] ?? null)->toBeNull();
    }
});

it('«En X hay N libres» no resta lo que espera una compra que no llegó (.235)', function () {
    [$id] = pdCompraConTraslado();
    $libre = fn () => app(PlanApproval::class)->freeMap([['depends_on_purchase' => false, 'from_warehouse_id' => 1, 'product_id' => 50, 'variant_id' => null]]);
    expect($libre())->toBe(['1|50|0' => 30]);
    DB::table('inventory_purchases')->where('id', $id)->update(['status' => 'received']);
    expect($libre())->toBe(['1|50|0' => 22]);
});

it('un traslado pendiente: normal, espera una compra, o su compra ya no cuenta (.235)', function () {
    [$id, $transfer] = pdCompraConTraslado();
    $estado = fn () => InventoryTransfers::waitOf($transfer->fresh(), '2026-12-10');
    expect($estado())->toBe(InventoryTransfers::WAITS_PURCHASE);
    DB::table('inventory_purchases')->where('id', $id)->update(['expected_at' => '2026-12-03']);   // 7 días de atraso: todavía espera
    expect($estado())->toBe(InventoryTransfers::WAITS_PURCHASE);
    DB::table('inventory_purchases')->where('id', $id)->update(['expected_at' => '2026-12-02']);   // más de 7: ya no cuenta
    expect($estado())->toBe(InventoryTransfers::PURCHASE_GONE);
    DB::table('inventory_purchases')->where('id', $id)->update(['status' => 'cancelled', 'expected_at' => '2026-12-13']);
    expect($estado())->toBe(InventoryTransfers::PURCHASE_GONE);
    DB::table('inventory_purchases')->where('id', $id)->update(['status' => 'received']);
    expect($estado())->toBe(InventoryTransfers::WAITS_NOTHING);
    $sinCompra = app(InventoryTransfers::class)->create(1, 3, [['product_id' => 50, 'quantity' => 1]], null, 'pending');
    expect(InventoryTransfers::waitOf($sinCompra, '2026-12-10'))->toBe(InventoryTransfers::WAITS_NOTHING)
        ->and(InventoryTransfers::purchaseWait(99, null, null, '2026-12-10'))->toBe(InventoryTransfers::WAITS_NOTHING);  // la compra ya no existe
});

// .211 (dueño, 05/12/2026, «apruebo»)
it('hace cuántos días tuvo stock por última vez, y los pedidos de hoy en «Sin Stock» también esperan', function () {
    DB::table('stock_daily_snapshots')->insert([
        ['snapshot_date' => '2026-12-03', 'warehouse_id' => 2, 'product_id' => 50, 'variant_id' => 0, 'stock' => 5, 'available' => 5, 'source' => 'night'],
        ['snapshot_date' => '2026-12-05', 'warehouse_id' => 2, 'product_id' => 50, 'variant_id' => 0, 'stock' => 0, 'available' => 0, 'source' => 'night'],
    ]);
    DB::table('orders')->insert(['id' => 70, 'name' => '#70', 'status_id' => 2, 'agency_id' => null, 'city_id' => 1, 'created_at' => '2026-12-10 09:00:00']);
    DB::table('order_products')->insert(['order_id' => 70, 'product_id' => 50, 'quantity' => 1]);
    $in = app(PlanData::class)->build(7);
    expect($in['last_stock']['2|50'] ?? null)->toBe(6)          // la noche del 3 tenía: el 4 empezó con stock = hace 6 días
        ->and($in['sin_stock']['1|50|0'] ?? null)->toBe([0 => 1.0]);
});

// .217 (dueño, 07/12/2026: "el proveedor del producto… es el último que le compré"; «el de la última compra manda»)
it('el proveedor es el de la última compra, con su almacén y lo que tardó; sin compras, el configurado', function () {
    DB::table('suppliers')->insert([['id' => 2, 'name' => 'Cristóbal'], ['id' => 3, 'name' => 'Configurado']]);
    DB::table('supplier_products')->insert(['supplier_id' => 3, 'product_id' => 50, 'lead_time_days' => 5, 'receiving_warehouse_id' => 1, 'is_active' => true, 'is_preferred' => true]);
    $compra = fn (int $sup, int $wh, string $bought, ?string $got, string $status = 'received') => DB::table('inventory_purchases')->insert(['supplier_id' => $sup,
        'product_id' => 50, 'warehouse_id' => $wh, 'quantity' => 10, 'total_amount' => 80, 'currency' => 'USD', 'total_usd' => 80, 'unit_cost_usd' => 8,
        'status' => $status, 'purchased_at' => $bought, 'received_at' => $got]);
    $proveedor = function () {
        $s = app(PlanData::class)->build(7)['products'][50]['supplier'];

        return [$s['id'], $s['name'], $s['receiving_warehouse_id'], $s['lead_time_days']];
    };

    expect($proveedor())->toBe([3, 'Configurado', 1, 5.0]);                   // nunca se compró: el configurado
    $compra(1, 1, '2026-11-01 10:00:00', '2026-11-03 09:00:00');                // Importadora Lara, antes
    $compra(2, 2, '2026-11-20 10:00:00', '2026-11-23 12:00:00');                // Cristóbal, la última: llegó a PYP en 3 días y 2 horas
    expect($proveedor())->toBe([2, 'Cristóbal', 2, 4.0]);
    $compra(1, 1, '2026-12-01 10:00:00', null, 'cancelled');                     // una cancelada no cuenta
    expect($proveedor()[0])->toBe(2);
    // Cristóbal configurado en «Proveedores»: manda lo que puso el dueño ahí
    DB::table('supplier_products')->insert(['supplier_id' => 2, 'product_id' => 50, 'lead_time_days' => 2, 'receiving_warehouse_id' => 1, 'is_active' => true]);
    expect($proveedor())->toBe([2, 'Cristóbal', 1, 2.0]);
});

// .235 (inventario-11; dueño, 14/12/2026: «cambiar el proveedor rehace el plan con bulto, mínimo y plazo del nuevo»)
it('el plan lleva las opciones de cada proveedor, para rehacer las cuentas si el dueño elige otro (.235)', function () {
    DB::table('suppliers')->insert([['id' => 2, 'name' => 'Cristóbal', 'min_order_units' => 40], ['id' => 3, 'name' => 'Configurado', 'min_order_units' => null]]);
    DB::table('suppliers')->insert(['id' => 4, 'name' => 'Inactivo', 'is_active' => false]);
    DB::table('supplier_products')->insert([
        ['supplier_id' => 3, 'product_id' => 50, 'lead_time_days' => 5, 'receiving_warehouse_id' => 1, 'pack_size' => 12, 'is_active' => true],
        ['supplier_id' => 4, 'product_id' => 50, 'lead_time_days' => 1, 'receiving_warehouse_id' => 1, 'pack_size' => null, 'is_active' => true],
    ]);
    $compra = fn (int $sup, int $wh, string $bought, ?string $got, string $status = 'received', float $cost = 8) => DB::table('inventory_purchases')->insert(['supplier_id' => $sup,
        'product_id' => 50, 'warehouse_id' => $wh, 'quantity' => 10, 'total_amount' => 10 * $cost, 'currency' => 'USD', 'total_usd' => 10 * $cost, 'unit_cost_usd' => $cost,
        'status' => $status, 'purchased_at' => $bought, 'received_at' => $got]);
    $compra(1, 1, '2026-11-01 10:00:00', '2026-11-03 09:00:00');
    $compra(2, 2, '2026-11-20 10:00:00', '2026-11-23 12:00:00', 'received', 6.5);   // Cristóbal: llegó a PYP en 3 días y 2 horas, a $6,50
    $compra(2, 1, '2026-12-01 10:00:00', null, 'cancelled', 9);             // una cancelada no cuenta para dónde llega ni para el costo
    $in = app(PlanData::class)->build(7);

    expect($in['supplier_options'][50][3]['lead_time_days'])->toBe(5.0)
        ->and($in['supplier_options'][50][3]['pack_size'])->toBe(12)
        ->and($in['supplier_options'][50][3]['receiving_warehouse_id'])->toBe(1)
        ->and(isset($in['supplier_options'][50][4]))->toBeFalse()             // de un proveedor inactivo, no
        ->and($in['supplier_catalog'][2])->toBe(['name' => 'Cristóbal', 'min_units' => 40, 'min_usd' => null])
        ->and(isset($in['supplier_catalog'][4]))->toBeFalse()
        ->and($in['took_days']['50|2'] ?? null)->toBe(4)
        ->and($in['last_warehouse']['50|2'] ?? null)->toBe(2)
        ->and($in['last_warehouse']['50|1'] ?? null)->toBe(1)
        // revisión del 15/12/2026: lo que costó la última compra de ese producto a cada proveedor
        ->and($in['last_cost'])->toBe(['50|1' => 8.0, '50|2' => 6.5]);
});

it('lo que la gente quiso y no pudo pedir: 30 días de lo contado en el formulario, y el plan lo muestra sin cambiar cantidades', function () {
    (require database_path('migrations/2026_12_16_120000_create_storefront_sold_out_table.php'))->up();
    (require database_path('migrations/2026_12_06_030000_create_forecast_accuracy_and_coverage.php'))->up();
    DB::table('cities')->insert([['id' => 1, 'name' => 'Distrito Capital'], ['id' => 2, 'name' => 'Carabobo']]);
    DB::table('storefront_sold_out')->insert([
        ['product_id' => 60, 'variant_id' => 601, 'city_id' => 2, 'date' => '2026-11-15', 'count' => 2], // hoy − 29: cuenta
        ['product_id' => 60, 'variant_id' => 601, 'city_id' => 2, 'date' => '2026-11-14', 'count' => 9], // hoy − 30: ya no
        ['product_id' => 60, 'variant_id' => 601, 'city_id' => 1, 'date' => '2026-12-14', 'count' => 1],
        ['product_id' => 50, 'variant_id' => 0, 'city_id' => 1, 'date' => '2026-12-13', 'count' => 3],
    ]);
    $counts = app(\App\Services\Replenishment\SoldOutDemand::class)->read('2026-12-14');
    expect(collect($counts)->sortBy(['product_id', 'city_id'])->values()->all())->toBe([
        ['product_id' => 50, 'variant_id' => 0, 'city_id' => 1, 'n' => 3],
        ['product_id' => 60, 'variant_id' => 601, 'city_id' => 1, 'n' => 1],
        ['product_id' => 60, 'variant_id' => 601, 'city_id' => 2, 'n' => 2],
    ]);

    Carbon::setTestNow('2026-12-14 10:00:00');
    // lo de antes: con «Nunca decir «Agotado»» apagado (dueño, 22/12/2026)
    \App\Models\Setting::set('storefront_form', ['never_sold_out' => false]);
    $plan = ['lines' => [], 'transfers' => [], 'purchases' => [['product_id' => 60, 'variant_id' => 601, 'product' => 'Comprimax', 'variant' => 'S',
        'ideal' => 12, 'recommended' => 10, 'explanation' => []]]];
    $out = app(\App\Services\Replenishment\PlanService::class)->decorate($plan);
    expect($out['purchases'][0]['wanted'])->toBe(3)
        ->and($out['purchases'][0]['wanted_text'])->toBe('3 personas la quisieron y no pudieron (en 30 días): Carabobo 2, Distrito Capital 1')
        ->and($out['purchases'][0]['recommended'])->toBe(10)
        ->and($out['wanted'])->toBe([['product_id' => 50, 'variant_id' => null, 'product' => 'Solo Brillo', 'variant' => null, 'total' => 3,
            'text' => '3 personas la quisieron y no pudieron (en 30 días): Distrito Capital 3']])
        ->and($out)->not->toHaveKey('wanted_title');

    // prendido (como viene): sí pudieron pedir; no había en su ciudad. Las cantidades, iguales
    \App\Models\Setting::set('storefront_form', []);
    $never = app(\App\Services\Replenishment\PlanService::class)->decorate($plan);
    expect($never['purchases'][0]['wanted_text'])->toBe('3 personas la quisieron y no había en su ciudad (en 30 días): Carabobo 2, Distrito Capital 1')
        ->and($never['wanted_title'])->toBe('Lo quisieron y no había en su ciudad')
        ->and([$never['purchases'][0]['recommended'], $never['purchases'][0]['ideal'], $never['purchases'][0]['wanted']])->toBe([10, 12, 3]);

    // sin la tabla (un servidor que todavía no corrió la migración), el plan sale igual
    Schema::drop('storefront_sold_out');
    expect(app(\App\Services\Replenishment\SoldOutDemand::class)->read('2026-12-14'))->toBe([])
        ->and(app(\App\Services\Replenishment\PlanService::class)->decorate($plan)['purchases'][0]['wanted'])->toBe(0);
});
