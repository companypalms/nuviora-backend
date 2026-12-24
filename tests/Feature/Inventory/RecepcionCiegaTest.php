<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\CustodyCase;
use App\Models\InventoryAuditLog;
use App\Models\InventoryTransfer;
use App\Models\Order;
use App\Models\Setting;
use App\Models\ShelfCheck;
use App\Models\StockCount;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Finance\InventoryPurchases;
use App\Services\Inventory\Blind;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\InventoryTransfers;
use App\Services\Inventory\OrderStock;
use App\Services\Inventory\PuntoCero;
use App\Services\Inventory\Receipts;
use App\Services\Inventory\RiderDebts;
use App\Services\Inventory\StockCounts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Lottery;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

// S10 «La agencia firma lo que recibe y cuenta a ciegas» (dueño, 15/12/2026: «Primero quiero que hagamos todo lo que acabas de
// decir porque me parece excelente todo lo que falta por hacer. Entonces vamos a hacerlo ya»; opción recomendada de la pregunta
// 17: por agencia, empezando por PYP, con la pregunta de un número). La recepción contada y firmada de la .204 tiene su propio
// interruptor POR AGENCIA, sin el punto cero, para lo nuevo que llega; mientras la recepción está pendiente, la agencia no ve
// cuántas piezas vienen; y algunos «Llegó» le preguntan cuántas hay en el estante. Nace apagada en todas las agencias.
// En la base en memoria.

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 10:00:00'); // martes; PYP trabaja de lunes a sábado de 09:00 a 19:00
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('users', fn ($t) => [$t->id(), $t->string('names'), $t->string('email')->nullable(), $t->string('password')->default('x'),
        $t->unsignedBigInteger('role_id')->nullable(), $t->timestamp('deactivated_at')->nullable(),
        $t->time('agency_works_from')->nullable(), $t->time('agency_works_until')->nullable(), $t->json('agency_schedule')->nullable(),
        $t->boolean('is_lite_view')->default(false), $t->timestamps()]);
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title')->nullable(), $t->string('name')->nullable(), $t->string('showable_name')->nullable(),
        $t->string('sku')->nullable(), $t->decimal('price', 10, 2)->default(0), $t->timestamps()]);
    Schema::create('product_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('title'), $t->string('key'),
        $t->boolean('is_active')->default(true), $t->timestamps()]);
    Schema::create('warehouse_types', fn ($t) => [$t->id(), $t->string('code'), $t->string('name')->nullable(), $t->timestamps()]);
    Schema::create('warehouses', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_type_id')->default(1), $t->unsignedBigInteger('user_id')->nullable(),
        $t->unsignedBigInteger('city_id')->nullable(), $t->string('code')->unique(), $t->string('name'), $t->boolean('is_active')->default(true), $t->boolean('is_main')->default(false),
        $t->string('location')->nullable(), $t->text('description')->nullable(), $t->timestamps()]);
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
    Schema::create('agency_weekly_closures', fn ($t) => [$t->id(), $t->unsignedBigInteger('agency_id'), $t->date('period_start'), $t->date('period_end'),
        $t->string('status', 24)->default('pendiente_archivo'), $t->decimal('final_approved_total', 12, 2)->nullable(), $t->timestamps()]);
    (require database_path('migrations/2026_12_05_210000_create_custody_cases_table.php'))->up(); // .202
    (require database_path('migrations/2026_12_05_230000_add_signed_receipts.php'))->up();        // .204
    // inventario-19: las columnas nuevas de la compra (los costos de traerla, lo esperado en USD y el día en que se tocó «Recibir»)
    (require database_path('migrations/2026_12_16_120100_add_landed_costs_and_supplier_measures.php'))->up();
    (require database_path('migrations/2026_12_05_235000_create_stock_counts.php'))->up();        // .205
    (require database_path('migrations/2026_12_05_235500_create_agency_charges.php'))->up();      // .206
    (require database_path('migrations/2026_12_05_235900_create_custody_learning.php'))->up();    // .208 («Conteos de las agencias» lee el riesgo)
    (require database_path('migrations/2026_12_14_154704_add_rider_name_to_orders_trips_and_custody.php'))->up(); // .224
    (require database_path('migrations/2026_12_14_171035_add_owed_to_custody_cases.php'))->up();  // revisión de la .224
    (require database_path('migrations/2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases.php'))->up(); // P1S2: la «Falta» apartada y lo dañado con foto
    (require database_path('migrations/2026_12_15_070820_create_shelf_checks_table.php'))->up();  // S10: la pregunta de un número

    foreach (['Nuevo', 'Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Entregado', 'Cancelado', 'Rechazado', 'Programado para otro dia',
        'Reprogramado para hoy', 'Novedad Solucionada', 'Novedades', 'Sin Stock'] as $i => $name) {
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
    // Solo Brillo y Comprimax se venden desde hace meses; Wake Easy y la tabla Push Up llegaron ayer (productos nuevos)
    DB::table('products')->insert([['id' => 50, 'title' => 'Solo Brillo', 'price' => 20], ['id' => 60, 'title' => 'Comprimax', 'price' => 30],
        ['id' => 70, 'title' => 'Wake Easy', 'price' => 25], ['id' => 80, 'title' => 'Tabla Push Up', 'price' => 35]]);
    DB::table('product_variants')->insert([['id' => 601, 'product_id' => 60, 'title' => 'S', 'key' => 's'], ['id' => 602, 'product_id' => 60, 'title' => 'M', 'key' => 'm']]);
    DB::table('clients')->insert(['id' => 9, 'first_name' => 'Ana']);
    DB::table('suppliers')->insert(['id' => 1, 'name' => 'Importadora Lara']);
    // El principal: 30 Solo Brillo, 20 Comprimax (10 S y 10 M) y 12 Wake Easy. PYP: 20 Solo Brillo, 10 Comprimax (5 S y 5 M),
    // 6 tablas Push Up y 4 Wake Easy. Dalgo: 20 Solo Brillo. Cada uno con su entrada (así el libro cuadra)
    DB::table('inventories')->insert([
        ['warehouse_id' => 1, 'product_id' => 50, 'quantity' => 30], ['warehouse_id' => 1, 'product_id' => 60, 'quantity' => 20], ['warehouse_id' => 1, 'product_id' => 70, 'quantity' => 12],
        ['warehouse_id' => 2, 'product_id' => 50, 'quantity' => 20], ['warehouse_id' => 2, 'product_id' => 60, 'quantity' => 10],
        ['warehouse_id' => 2, 'product_id' => 80, 'quantity' => 6], ['warehouse_id' => 2, 'product_id' => 70, 'quantity' => 4],
        ['warehouse_id' => 3, 'product_id' => 50, 'quantity' => 20],
    ]);
    DB::table('inventory_variants')->insert([
        ['warehouse_id' => 1, 'product_id' => 60, 'variant_id' => 601, 'quantity' => 10], ['warehouse_id' => 1, 'product_id' => 60, 'variant_id' => 602, 'quantity' => 10],
        ['warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 601, 'quantity' => 5], ['warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 602, 'quantity' => 5],
    ]);
    DB::table('inventory_movements')->insert([
        ['product_id' => 50, 'to_warehouse_id' => 1, 'quantity' => 30, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
        ['product_id' => 60, 'to_warehouse_id' => 1, 'quantity' => 20, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
        ['product_id' => 50, 'to_warehouse_id' => 2, 'quantity' => 20, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
        ['product_id' => 60, 'to_warehouse_id' => 2, 'quantity' => 10, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
        ['product_id' => 80, 'to_warehouse_id' => 2, 'quantity' => 6, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(90)],
        ['product_id' => 50, 'to_warehouse_id' => 3, 'quantity' => 20, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
        ['product_id' => 70, 'to_warehouse_id' => 1, 'quantity' => 12, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDay()],
        ['product_id' => 70, 'to_warehouse_id' => 2, 'quantity' => 4, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDay()],
    ]);
    // Sin punto cero (dueño, 09/12/2026: «No vamos a tener limpieza ni punto cero»), con «Por devolver» encendido (.225 publicada)
    Setting::set(PuntoCero::SETTING, '');
    Setting::set(CustodyCases::SETTING_SWITCH, now()->subDay()->format('Y-m-d H:i:s'));
    $this->withoutMiddleware(EnforceAgencyChatGate::class);
    Sanctum::actingAs(User::find(1));
});

afterEach(function () {
    Lottery::determineResultNormally();
    Carbon::setTestNow();
});

/** Un traslado del principal a una agencia, ya en camino: por defecto 5 S y 5 M de Comprimax y 3 Solo Brillo. */
function s10Traslado(int $to = 2, ?array $lineas = null, string $status = InventoryTransfer::IN_TRANSIT): InventoryTransfer
{
    $lineas ??= [[60, 601, 5], [60, 602, 5], [50, null, 3]];

    return app(InventoryTransfers::class)->create(1, $to, array_map(fn ($l) => ['product_id' => $l[0], 'variant_id' => $l[1], 'quantity' => $l[2]], $lineas),
        null, $status);
}

/** Lo que cuenta la agencia: [producto, talla, piezas]. */
function s10Conteo(array $filas): array
{
    return array_map(fn ($f) => ['product_id' => $f[0], 'variant_id' => $f[1], 'quantity' => $f[2]], $filas);
}

/** Una compra de 10 piezas de un producto sin tallas, a $70, a crédito. */
function s10Compra(int $warehouse = 2, int $product = 50): \App\Models\InventoryPurchase
{
    return app(InventoryPurchases::class)->create(['product_id' => $product, 'warehouse_id' => $warehouse, 'quantity' => 10,
        'supplier_id' => 1, 'total_amount' => 70, 'currency' => 'USD', 'payment_type' => 'credit', 'due_date' => '2026-12-30']);
}

/** Un pedido de PYP que sale con Pedro y vuelve rechazado: su pieza queda «Por devolver». */
function s10Rechazado(int $id, int $product): CustodyCase
{
    $st = DB::table('statuses')->pluck('id', 'description');
    DB::table('orders')->insert(['id' => $id, 'name' => "#{$id}", 'status_id' => $st['Nuevo'], 'agency_id' => 4, 'client_id' => 9,
        'rider_name' => 'Pedro', 'rider_at' => now(), 'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
    DB::table('order_products')->insert(['order_id' => $id, 'product_id' => $product, 'quantity' => 1]);
    foreach (['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Rechazado'] as $estado) {
        DB::table('orders')->where('id', $id)->update(['status_id' => $st[$estado], 'updated_at' => now()]);
        DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $id, 'to_status_id' => $st[$estado], 'user_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        app(OrderStock::class)->sync(Order::find($id));
    }

    return CustodyCase::where('order_id', $id)->firstOrFail();
}

/** «Llegó» de la agencia, como lo manda el panel. */
function s10Llego($test, CustodyCase $case)
{
    Sanctum::actingAs(User::find(4));

    return $test->postJson('/api/custody/arrive', ['lines' => [['case_id' => $case->id, 'qty' => 1, 'condition' => 'good']]])->assertOk();
}

/** Una fila de «Inventario» de la agencia (GET /api/inventory?overview=true), por producto. */
function s10Fila($test, int $product, int $agency = 4): ?array
{
    Sanctum::actingAs(User::find($agency));

    return collect($test->getJson('/api/inventory?overview=true')->assertOk()->json('data'))->firstWhere('product_id', $product);
}

describe('el interruptor de cada agencia', function () {
    it('nace apagado en todas: sin punto cero, lo que llega a una agencia entra al tocar «Recibido», como hoy', function () {
        expect(Receipts::switchOn(4))->toBeFalse()->and(Receipts::switchOn(5))->toBeFalse();
        $t = s10Traslado();
        expect($t->count_required)->toBeFalse();

        app(InventoryTransfers::class)->receive($t);
        expect((int) DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 50)->value('quantity'))->toBe(23);
    });

    it('encendido en PYP: lo nuevo que llega a PYP lo cuenta PYP; lo que va a Dalgo, como siempre', function () {
        app(Receipts::class)->setSwitch(4, true);

        expect(s10Traslado(2)->count_required)->toBeTrue()
            ->and(s10Traslado(3)->count_required)->toBeFalse();

        $pyp = s10Compra(2);
        $dalgo = s10Compra(3);
        expect([$pyp->status, $pyp->count_status])->toBe(['pending', 'awaiting'])
            ->and($dalgo->status)->toBe('received');
    });

    it('lo que ya venía en camino antes de encenderlo se recibe como siempre (solo cuenta lo nuevo)', function () {
        $t = s10Traslado();
        app(Receipts::class)->setSwitch(4, true);

        expect($t->fresh()->count_required)->toBeFalse();
        expect(app(InventoryTransfers::class)->receive($t)->status)->toBe('received');
    });

    it('al apagarlo, lo que ya esperaba el conteo sigue esperando a la agencia (o al dueño con un motivo); lo nuevo, como siempre', function () {
        app(Receipts::class)->setSwitch(4, true);
        $t = s10Traslado();
        app(Receipts::class)->setSwitch(4, false);

        expect($t->fresh()->count_required)->toBeTrue()
            ->and(app(Receipts::class)->forAgency(4))->toHaveCount(1)
            ->and(fn () => app(InventoryTransfers::class)->receive($t->fresh()))->toThrow(ValidationException::class)
            ->and(s10Traslado()->count_required)->toBeFalse();
    });

    it('por HTTP: solo el dueño lo enciende o lo apaga, agencia por agencia; queda en la auditoría y a la agencia le llega el aviso', function () {
        Sanctum::actingAs(User::find(4));
        $this->postJson('/api/custody/receipts/switch', ['agency_id' => 4, 'on' => true])->assertStatus(403);

        Sanctum::actingAs(User::find(1));
        $this->postJson('/api/custody/receipts/switch', ['agency_id' => 1, 'on' => true])->assertStatus(422);
        $res = $this->postJson('/api/custody/receipts/switch', ['agency_id' => 4, 'on' => true])->assertOk();
        expect($res->json('data.on'))->toBeTrue()
            ->and($res->json('data.agency_id'))->toBe(4)
            ->and($res->json('data.since'))->not->toBeNull()
            ->and(Receipts::switchOn(4))->toBeTrue()
            ->and(Receipts::switchOn(5))->toBeFalse()
            ->and(InventoryAuditLog::where('action', 'receipts_on')->where('entity_id', 4)->count())->toBe(1)
            ->and(DB::table('notifications')->where('notifiable_id', 4)->count())->toBe(1)
            ->and(DB::table('notifications')->where('notifiable_id', 4)->value('data'))->toContain('a ciegas')
            ->and(DB::table('notifications')->where('notifiable_id', 5)->count())->toBe(0);

        $this->postJson('/api/custody/receipts/switch', ['agency_id' => 4, 'on' => false])->assertOk();
        expect(Receipts::switchOn(4))->toBeFalse()
            ->and(InventoryAuditLog::where('action', 'receipts_off')->where('entity_id', 4)->count())->toBe(1);
    });

    it('«Conteos de las agencias» dice en cada agencia si está encendida, desde cuándo y cuánto espera su conteo', function () {
        app(Receipts::class)->setSwitch(4, true);
        s10Traslado();
        $rows = collect(app(StockCounts::class)->overview()['agencies'])->keyBy('agency_id');

        expect($rows[4]['receipts']['on'])->toBeTrue()
            ->and($rows[4]['receipts']['since'])->not->toBeNull()
            ->and($rows[4]['receipts']['waiting'])->toBe(1)
            ->and($rows[5]['receipts']['on'])->toBeFalse()
            ->and($rows[5]['receipts']['waiting'])->toBe(0);
    });
});

describe('la firma con el compromiso', function () {
    beforeEach(fn () => app(Receipts::class)->setSwitch(4, true));

    it('sin aceptar el compromiso no se firma; al firmar queda quién, cuándo, desde dónde y el compromiso que aceptó', function () {
        $t = s10Traslado();
        Sanctum::actingAs(User::find(4));
        expect($this->getJson('/api/custody/receipts')->assertOk()->json('data.0.pledge'))->toBe(Receipts::PLEDGE)
            ->and(Receipts::PLEDGE)->toBe('Recibí y conté estas piezas. Desde ahora respondo por ellas: lo que falte o no vuelva se descuenta al precio de venta.');

        $conteo = s10Conteo([[60, 601, 5], [60, 602, 5], [50, null, 3]]);
        $this->postJson('/api/custody/receipts/count', ['type' => 'transfer', 'id' => $t->id, 'signed' => true, 'counts' => $conteo])
            ->assertStatus(422)->assertJsonValidationErrors('pledge');
        expect($t->fresh()->status)->toBe('in_transit');

        $this->postJson('/api/custody/receipts/count', ['type' => 'transfer', 'id' => $t->id, 'signed' => true, 'pledge' => true, 'counts' => $conteo])->assertOk();
        $firma = InventoryAuditLog::where('action', 'receipt_signed')->where('entity_type', 'inventory_transfer')->where('entity_id', $t->id)->sole();
        expect($t->fresh()->status)->toBe('received')
            ->and($firma->user_id)->toBe(4)
            ->and($firma->reason)->toContain('«' . Receipts::PLEDGE . '»')
            ->and($firma->reason)->toContain('127.0.0.1');
    });

    it('lo que llega por primera vez a la agencia queda cierto al firmar; lo que ya tenía sigue provisional', function () {
        app(Receipts::class)->setSwitch(5, true);
        $t = s10Traslado(3, [[70, null, 4], [50, null, 3]]);
        app(Receipts::class)->countTransfer($t, s10Conteo([[70, null, 4], [50, null, 3]]), 5, null);

        $wake = DB::table('inventories')->where('warehouse_id', 3)->where('product_id', 70)->first();
        expect($wake->verified_at)->not->toBeNull()
            ->and($wake->verified_source)->toBe('receipt')
            ->and(DB::table('inventories')->where('warehouse_id', 3)->where('product_id', 50)->value('verified_at'))->toBeNull();
        $lista = collect(app(StockCounts::class)->products(3))->keyBy('product_id');
        expect($lista[70]['verified'])->toBeTrue()
            ->and($lista[70]['verified_how'])->toBe('llegó por primera vez y la agencia lo firmó');
    });

    it('una compra de un producto que la agencia nunca tuvo también queda cierta al firmarla, aunque no cuadre', function () {
        app(Receipts::class)->setSwitch(5, true);
        $p = s10Compra(3, 80); // Dalgo nunca tuvo la tabla Push Up
        app(Receipts::class)->countPurchase($p, s10Conteo([[80, null, 9]]), 5, null);

        expect($p->fresh()->count_status)->toBe('differs')
            ->and(DB::table('inventories')->where('warehouse_id', 3)->where('product_id', 80)->value('verified_source'))->toBe('receipt');
    });
});

describe('a ciegas', function () {
    beforeEach(function () {
        app(Receipts::class)->setSwitch(4, true);
        $this->t = s10Traslado(); // Comprimax y Solo Brillo hacia PYP, por contar
    });

    it('en «Inventario» la agencia no ve cuántas tiene de lo que le llega; lo demás, igual', function () {
        $comprimax = s10Fila($this, 60);
        expect($comprimax['blind'])->toBeTrue()
            ->and($comprimax['quantity'])->toBe(0)
            ->and($comprimax['defective_stock'])->toBe(0)
            ->and($comprimax['variants_stock'])->toBe([])
            ->and(s10Fila($this, 50)['blind'])->toBeTrue()
            ->and(s10Fila($this, 80))->toMatchArray(['blind' => false, 'quantity' => 6]);

        // La vista general (sin overview) tampoco: ni en su bodega ni en «En tránsito»
        $todo = collect($this->getJson('/api/inventory')->assertOk()->json('data'))->where('product_id', 60);
        expect($todo->pluck('stock_available')->unique()->values()->all())->toBe([0]);

        // Cuando la cuenta y la firma, vuelve a ver todo
        app(Receipts::class)->countTransfer($this->t, s10Conteo([[60, 601, 5], [60, 602, 5], [50, null, 3]]), 4, null);
        expect(s10Fila($this, 60))->toMatchArray(['blind' => false, 'quantity' => 20]);
    });

    it('un producto que la agencia nunca tuvo y le viene en camino también dice «Por contar» (no «0»)', function () {
        app(Receipts::class)->setSwitch(5, true);
        s10Traslado(3, [[70, null, 4]]);

        expect(s10Fila($this, 70, 5))->toMatchArray(['blind' => true, 'quantity' => 0]);
    });

    it('en «En camino» la agencia no ve cuántas piezas vienen; el dueño sí', function () {
        Sanctum::actingAs(User::find(4));
        $fila = collect($this->getJson('/api/inventory-transfers?status=open')->assertOk()->json('transfers'))->firstWhere('id', $this->t->id);
        expect($fila['blind'])->toBeTrue()
            ->and($fila['units'])->toBeNull()
            ->and(collect($fila['lines'])->pluck('quantity')->unique()->all())->toBe([null])
            ->and(collect($fila['lines'])->pluck('product')->all())->toContain('Comprimax');

        Sanctum::actingAs(User::find(1));
        $fila = collect($this->getJson('/api/inventory-transfers?status=open')->json('transfers'))->firstWhere('id', $this->t->id);
        expect($fila['units'])->toBe(13)->and($fila['blind'])->toBeFalse();
    });

    it('un traslado que todavía no sale hacia una agencia encendida tampoco dice cuánto lleva', function () {
        $pendiente = s10Traslado(2, [[80, null, 1]], InventoryTransfer::PENDING);
        Sanctum::actingAs(User::find(4));
        $fila = collect($this->getJson('/api/inventory-transfers?status=open')->json('transfers'))->firstWhere('id', $pendiente->id);
        expect($fila['units'])->toBeNull()->and($fila['blind'])->toBeTrue();
    });

    it('el que manda sí ve lo que manda: un traslado de PYP a Dalgo (encendida) se ve completo en PYP y a ciegas en Dalgo', function () {
        app(Receipts::class)->setSwitch(5, true);
        $t = app(InventoryTransfers::class)->create(2, 3, [['product_id' => 80, 'quantity' => 2]]);

        Sanctum::actingAs(User::find(4));
        expect(collect($this->getJson('/api/inventory-transfers?status=open')->json('transfers'))->firstWhere('id', $t->id)['units'])->toBe(2);
        Sanctum::actingAs(User::find(5));
        expect(collect($this->getJson('/api/inventory-transfers?status=open')->json('transfers'))->firstWhere('id', $t->id)['units'])->toBeNull();
    });

    it('en «Almacenes» tampoco: ni el producto ni el total de la bodega', function () {
        Sanctum::actingAs(User::find(4));
        $res = $this->getJson('/api/warehouses/2/inventory')->assertOk();
        $filas = collect($res->json('inventory'))->keyBy('product_id');
        expect($filas[60]['quantity'])->toBe(0)
            ->and($filas[60]['blind'])->toBeTrue()
            ->and($filas[80]['quantity'])->toBe(6)
            ->and($this->getJson('/api/warehouses/2/inventory?product_id=60')->json('current_stock'))->toBe(0)
            ->and($this->getJson('/api/warehouses')->assertOk()->json('data.0.total_items_stock'))->toBeNull();
    });

    it('en el «Historial» no salen los movimientos de lo que está por contar', function () {
        Sanctum::actingAs(User::find(4));
        $productos = collect($this->getJson('/api/inventory-movements?warehouse_id=2&per_page=100')->assertOk()->json('data.data'))->pluck('product_id')->unique()->values()->all();
        expect($productos)->not->toContain(60)->and($productos)->not->toContain(50)->and($productos)->toContain(80);
    });

    it('un conteo abierto también es a ciegas en una agencia encendida; en una apagada, como antes', function () {
        app(StockCounts::class)->requestSpot(2, [80]);
        app(StockCounts::class)->requestSpot(3, [50]);

        expect(s10Fila($this, 80)['blind'])->toBeTrue()
            ->and(s10Fila($this, 50, 5))->toMatchArray(['blind' => false, 'quantity' => 20]);
    });

    it('la barra de la agencia dice «Mercancía por contar», sin cantidades', function () {
        $barra = app(RiderDebts::class)->forAgency(4);
        expect($barra['receipts']['count'])->toBe(1)
            ->and($barra['receipts']['items'][0]['label'])->toBe("Traslado #{$this->t->id}")
            ->and(json_encode($barra['receipts']))->not->toContain('quantity')
            ->and(app(RiderDebts::class)->forAgency(5)['receipts']['count'])->toBe(0)
            ->and(app(RiderDebts::class)->empty()['receipts']['count'])->toBe(0);
    });
});

describe('la pregunta de un número', function () {
    beforeEach(fn () => app(Receipts::class)->setSwitch(4, true));

    it('en un producto nuevo, el «Llegó» siempre pregunta cuántas hay en el estante, sin decir el número del sistema', function () {
        Lottery::alwaysLose();
        $caso = s10Rechazado(1240, 70);
        $res = s10Llego($this, $caso);

        $check = ShelfCheck::sole();
        expect($check->reason)->toBe('new')
            ->and($check->status)->toBe('pending')
            ->and($check->case_id)->toBe($caso->id)
            ->and($res->json('data.shelf_check.question'))->toBe('¿Cuántas Wake Easy tienes ahora en el estante?')
            ->and(json_encode($res->json('data.shelf_check')))->not->toContain('expected')
            ->and(app(RiderDebts::class)->forAgency(4)['shelf_check']['id'])->toBe($check->id)
            // mientras no responde, Wake Easy también va a ciegas
            ->and(s10Fila($this, 70)['blind'])->toBeTrue();
    });

    it('en un producto de siempre pregunta 1 de cada 5, al azar', function () {
        Lottery::alwaysLose();
        s10Llego($this, s10Rechazado(1240, 50));
        expect(ShelfCheck::count())->toBe(0);

        Lottery::alwaysWin();
        s10Llego($this, s10Rechazado(1241, 50));
        expect(ShelfCheck::sole()->reason)->toBe('random');
    });

    it('una agencia sin el interruptor nunca recibe la pregunta', function () {
        app(Receipts::class)->setSwitch(4, false);
        Lottery::alwaysWin();
        $res = s10Llego($this, s10Rechazado(1240, 70));

        expect(ShelfCheck::count())->toBe(0)->and($res->json('data.shelf_check'))->toBeNull();
    });

    it('el dueño que confirma por la agencia no dispara la pregunta', function () {
        Lottery::alwaysWin();
        $caso = s10Rechazado(1240, 70);
        Sanctum::actingAs(User::find(1));
        $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => $caso->id, 'qty' => 1, 'condition' => 'good']], 'note' => 'La trajo al local del dueño'])->assertOk();

        expect(ShelfCheck::count())->toBe(0);
    });

    it('si cuadra, queda anotado y no se abre nada', function () {
        s10Llego($this, s10Rechazado(1240, 70));
        $check = ShelfCheck::sole();
        $res = $this->postJson("/api/custody/shelf-checks/{$check->id}/answer", ['quantity' => 4])->assertOk();

        expect($check->fresh()->status)->toBe('ok')
            ->and($check->fresh()->expected)->toBe(4)
            ->and($check->fresh()->answer)->toBe(4)
            ->and($res->json('message'))->toBe('Gracias: quedó anotado.')
            ->and(StockCount::count())->toBe(0)
            ->and(app(RiderDebts::class)->forAgency(4)['shelf_check'])->toBeNull()
            ->and(s10Fila($this, 70)['blind'])->toBeFalse();
    });

    it('si no cuadra, se abre un conteo corto de ese producto; la agencia no ve el número y el dueño sí', function () {
        s10Llego($this, s10Rechazado(1240, 70));
        $check = ShelfCheck::sole();
        $res = $this->postJson("/api/custody/shelf-checks/{$check->id}/answer", ['quantity' => 3])->assertOk();

        $conteo = StockCount::sole();
        expect($check->fresh()->status)->toBe('off')
            ->and($check->fresh()->count_id)->toBe($conteo->id)
            ->and($conteo->kind)->toBe('check')
            ->and($conteo->lines()->pluck('product_id')->unique()->all())->toBe([70])
            ->and($conteo->note)->toContain('dijo 3')
            ->and($conteo->note)->toContain('debería haber 4')
            ->and($res->json('message'))->toContain('conteo corto de Wake Easy');

        $agencia = $this->getJson('/api/stock-counts/agency')->assertOk();
        expect($agencia->json('data.0.label'))->toBe('Conteo corto')
            ->and(json_encode($agencia->json()))->not->toContain('debería')
            ->and(collect(app(StockCounts::class)->overview()['agencies'])->firstWhere('agency_id', 4)['receipts']['checks'])->toBe(['asked' => 1, 'matched' => 0, 'unsure' => 0]);
    });

    it('«No puedo contar ahora» también abre el conteo corto', function () {
        s10Llego($this, s10Rechazado(1240, 70));
        $check = ShelfCheck::sole();
        $this->postJson("/api/custody/shelf-checks/{$check->id}/answer", ['skip' => true])->assertOk();

        expect($check->fresh()->status)->toBe('skipped')
            ->and(StockCount::sole()->note)->toContain('no pudo contar');
    });

    it('si ya hay un conteo abierto, se le suma ese producto (no se cancela el otro)', function () {
        $antes = app(StockCounts::class)->requestSpot(2, [80]);
        s10Llego($this, s10Rechazado(1240, 70));
        $this->postJson('/api/custody/shelf-checks/' . ShelfCheck::sole()->id . '/answer', ['quantity' => 9])->assertOk();

        expect(StockCount::count())->toBe(1)
            ->and($antes->fresh()->status)->toBe('open')
            ->and($antes->lines()->pluck('product_id')->unique()->sort()->values()->all())->toBe([70, 80])
            ->and(ShelfCheck::sole()->count_id)->toBe($antes->id);
    });

    it('solo responde la agencia de la pregunta, una sola vez; y sale una pregunta a la vez', function () {
        s10Llego($this, s10Rechazado(1240, 70));
        s10Llego($this, s10Rechazado(1241, 70));
        expect(ShelfCheck::count())->toBe(1);
        $check = ShelfCheck::sole();

        Sanctum::actingAs(User::find(5));
        $this->postJson("/api/custody/shelf-checks/{$check->id}/answer", ['quantity' => 4])->assertStatus(403);
        Sanctum::actingAs(User::find(1));
        $this->postJson("/api/custody/shelf-checks/{$check->id}/answer", ['quantity' => 4])->assertStatus(403);
        Sanctum::actingAs(User::find(4));
        $this->postJson("/api/custody/shelf-checks/{$check->id}/answer", [])->assertStatus(422);
        $this->postJson("/api/custody/shelf-checks/{$check->id}/answer", ['quantity' => 5])->assertOk();
        $this->postJson("/api/custody/shelf-checks/{$check->id}/answer", ['quantity' => 5])->assertStatus(422);
    });
});

/** Un pedido de PYP que salió con Pedro y volvió a «Novedades»: su pieza sigue apartada y nadie sabe si ya está en el estante. */
function s10Novedad(int $id, int $product): Order
{
    $st = DB::table('statuses')->pluck('id', 'description');
    DB::table('orders')->insert(['id' => $id, 'name' => "#{$id}", 'status_id' => $st['Nuevo'], 'agency_id' => 4, 'client_id' => 9,
        'rider_name' => 'Pedro', 'rider_at' => now(), 'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
    DB::table('order_products')->insert(['order_id' => $id, 'product_id' => $product, 'quantity' => 1]);
    foreach (['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Novedades'] as $estado) {
        DB::table('orders')->where('id', $id)->update(['status_id' => $st[$estado], 'updated_at' => now()]);
        DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $id, 'to_status_id' => $st[$estado], 'user_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        app(OrderStock::class)->sync(Order::find($id));
    }

    return Order::find($id);
}

/** Lo que debería haber de un producto en el estante de PYP (todas sus tallas): lo que la agencia no ve. */
function s10Debe(int $product): int
{
    return (int) collect(app(StockCounts::class)->expected(2))->filter(fn ($n, $key) => str_starts_with($key, "{$product}|"))->sum();
}

// Revisión de la S10 (los tres revisores, 15/12/2026): lo que encontraron, arreglado
describe('revisión de la S10', function () {
    beforeEach(fn () => app(Receipts::class)->setSwitch(4, true));

    it('una pieza de un pedido en «Novedades» que salió con el motorizado puede seguir en la calle: no da un «no cuadra» falso', function () {
        s10Novedad(55600, 70); // Pedro todavía puede tener esa Wake Easy
        s10Llego($this, s10Rechazado(1240, 70));
        $check = ShelfCheck::sole();
        $debe = s10Debe(70);

        // Sin contar la del #55600 (la ayuda dice «las que andan en la calle, no»): queda anotada como «sin poder saberlo»
        $res = $this->postJson("/api/custody/shelf-checks/{$check->id}/answer", ['quantity' => $debe - 1])->assertOk();
        expect($check->fresh()->status)->toBe('unsure')
            ->and($check->fresh()->note)->toContain('#55600')
            ->and($check->fresh()->note)->toContain('Novedades')
            ->and(StockCount::count())->toBe(0)
            ->and($res->json('message'))->toBe('Gracias: quedó anotado.')
            ->and(collect(app(StockCounts::class)->overview()['agencies'])->firstWhere('agency_id', 4)['receipts']['checks'])
            ->toBe(['asked' => 1, 'matched' => 0, 'unsure' => 1]);
    });

    it('si falta más de lo que puede andar en la calle, se abre el conteo corto y el dueño lee cuáles eran dudosas', function () {
        s10Novedad(55600, 70);
        s10Llego($this, s10Rechazado(1240, 70));
        $check = ShelfCheck::sole();
        $this->postJson("/api/custody/shelf-checks/{$check->id}/answer", ['quantity' => s10Debe(70) - 2])->assertOk();

        expect($check->fresh()->status)->toBe('off')
            ->and(StockCount::sole()->note)->toContain('#55600');
    });

    it('«Deshacer» el «Llegó» quita la pregunta y el producto deja de ir a ciegas', function () {
        $caso = s10Rechazado(1240, 70);
        s10Llego($this, $caso);
        expect(ShelfCheck::sole()->status)->toBe('pending');

        $this->postJson('/api/custody/undo', ['case_ids' => [$caso->id]])->assertOk();
        expect(ShelfCheck::sole()->status)->toBe('cancelled')
            ->and(app(RiderDebts::class)->forAgency(4)['shelf_check'])->toBeNull()
            ->and(s10Fila($this, 70)['blind'])->toBeFalse();
    });

    it('si la agencia está contando otra vez otro conteo, el conteo corto sale aparte, después, y no se pierde', function () {
        $antes = app(StockCounts::class)->requestSpot(2, [80]);
        app(StockCounts::class)->submit($antes, s10Conteo([[80, null, 5]]), 4, null); // tenía 6: le toca contar otra vez
        expect($antes->fresh()->status)->toBe('recount');

        s10Llego($this, s10Rechazado(1240, 70));
        $res = $this->postJson('/api/custody/shelf-checks/' . ShelfCheck::sole()->id . '/answer', ['quantity' => 9])->assertOk();
        $corto = StockCount::where('kind', 'check')->sole();
        expect($antes->fresh()->status)->toBe('recount')
            ->and($corto->status)->toBe('open')
            ->and($corto->lines()->pluck('product_id')->unique()->values()->all())->toBe([70])
            ->and(ShelfCheck::sole()->count_id)->toBe($corto->id)
            ->and($res->json('message'))->toContain('cuando termines')
            ->and(s10Fila($this, 70)['blind'])->toBeTrue();

        // La agencia ve primero el que está contando otra vez; al firmarlo, le sale el corto
        expect($this->getJson('/api/stock-counts/agency')->json('data.0.id'))->toBe($antes->id);
        app(StockCounts::class)->submit($antes->fresh(), s10Conteo([[80, null, 5]]), 4, null);
        expect($this->getJson('/api/stock-counts/agency')->json('data.0.id'))->toBe($corto->id);
    });

    it('«Pedir un conteo» del dueño no borra el conteo corto: el nuevo lleva ese producto y su nota', function () {
        s10Llego($this, s10Rechazado(1240, 70));
        $this->postJson('/api/custody/shelf-checks/' . ShelfCheck::sole()->id . '/answer', ['quantity' => 99])->assertOk();
        $corto = StockCount::sole();

        $nuevo = app(StockCounts::class)->requestSpot(2, [50]);
        expect($corto->fresh()->status)->toBe('cancelled')
            ->and($nuevo->lines()->pluck('product_id')->unique()->sort()->values()->all())->toBe([50, 70])
            ->and($nuevo->note)->toContain('debería haber')
            ->and(ShelfCheck::sole()->count_id)->toBe($nuevo->id);
    });

    it('lo que el dueño anota por la agencia no cancela el conteo corto', function () {
        s10Llego($this, s10Rechazado(1240, 70));
        $this->postJson('/api/custody/shelf-checks/' . ShelfCheck::sole()->id . '/answer', ['skip' => true])->assertOk();
        $corto = StockCount::sole();

        app(StockCounts::class)->ownerEntry(2, s10Conteo([[50, null, 20]]), 'Me lo pasó por WhatsApp', 1);
        expect($corto->fresh()->status)->toBe('open');
    });

    it('el aviso del interruptor dice la verdad: «ya le llegó el aviso» solo si de verdad se mandó', function () {
        Sanctum::actingAs(User::find(1));
        $ya = $this->postJson('/api/custody/receipts/switch', ['agency_id' => 4, 'on' => true])->assertOk();
        expect($ya->json('message'))->not->toContain('Ya le llegó el aviso')
            ->and($ya->json('message'))->toContain('ya estaba encendida')
            ->and(DB::table('notifications')->where('notifiable_id', 4)->count())->toBe(1); // solo el del primer encendido

        Schema::drop('notifications'); // el aviso no se puede guardar
        $falla = $this->postJson('/api/custody/receipts/switch', ['agency_id' => 5, 'on' => true])->assertOk();
        expect(Receipts::switchOn(5))->toBeTrue()
            ->and($falla->json('message'))->not->toContain('Ya le llegó el aviso')
            ->and($falla->json('message'))->toContain('avísale tú');
    });

    it('al encenderla, el aviso al dueño dice qué cuenta la agencia: lo que salga desde ahora y las compras por recibir', function () {
        Sanctum::actingAs(User::find(1));
        $res = $this->postJson('/api/custody/receipts/switch', ['agency_id' => 5, 'on' => true])->assertOk();
        expect($res->json('message'))->toContain('Ya le llegó el aviso')
            ->and($res->json('message'))->toContain('compras por recibir');
    });

    it('la firma queda en la auditoría en el mismo paso que el conteo, con la dirección y el navegador', function () {
        $t = s10Traslado();
        app(Receipts::class)->countTransfer($t, s10Conteo([[60, 601, 5], [60, 602, 5], [50, null, 3]]), 4, '10.0.0.7', 'Chrome de PYP');

        $firma = InventoryAuditLog::where('action', 'receipt_signed')->sole();
        expect($firma->reason)->toContain('10.0.0.7')->and($firma->reason)->toContain('Chrome de PYP');
    });

    it('en la ficha del pedido la agencia no ve cuántas hay de lo que tiene por contar; lo demás y el dueño, igual', function () {
        s10Traslado(); // Comprimax y Solo Brillo por contar en PYP
        $ciegos = Blind::forViewer(User::find(4));
        $tapado = Blind::orderItem(['product_id' => 60, 'stock_available' => 9, 'has_stock' => true,
            'variants' => [['id' => 601, 'title' => 'S', 'is_active' => true, 'available' => 4]]], $ciegos);

        expect($tapado['stock_available'])->toBeNull()
            ->and($tapado['stock_blind'])->toBeTrue()
            ->and($tapado['has_stock'])->toBeTrue()
            ->and($tapado['variants'][0]['available'])->toBeNull()
            ->and($tapado['variants'][0]['blind'])->toBeTrue()
            ->and($tapado['variants'][0]['title'])->toBe('S')
            ->and(Blind::orderItem(['product_id' => 80, 'stock_available' => 6, 'variants' => []], $ciegos))
            ->toMatchArray(['stock_available' => 6, 'stock_blind' => false])
            ->and(Blind::forViewer(User::find(1)))->toBe([]);
    });

    it('no pregunta por un producto con una recepción sin firmar en esa agencia (la caja podría estar en el estante)', function () {
        Lottery::alwaysWin();
        s10Traslado(2, [[70, null, 4]]); // Wake Easy en camino a PYP, sin firmar
        $res = s10Llego($this, s10Rechazado(1240, 70));

        expect(ShelfCheck::count())->toBe(0)->and($res->json('data.shelf_check'))->toBeNull();
    });

    it('si mientras tanto le llegó una recepción de ese producto, una respuesta que no cuadra no abre el conteo', function () {
        s10Llego($this, s10Rechazado(1240, 70));
        $t = s10Traslado(2, [[70, null, 4]]);
        Sanctum::actingAs(User::find(4));
        $this->postJson('/api/custody/shelf-checks/' . ShelfCheck::sole()->id . '/answer', ['quantity' => 99])->assertOk();

        expect(ShelfCheck::sole()->status)->toBe('unsure')
            ->and(ShelfCheck::sole()->note)->toContain("Traslado #{$t->id}")
            ->and(StockCount::count())->toBe(0);
    });

    it('la ayuda de la pregunta dice que no se cuenta lo que llegó y no se ha firmado', function () {
        s10Llego($this, s10Rechazado(1240, 70));
        expect(app(RiderDebts::class)->forAgency(4)['shelf_check']['help'])->toContain('no has firmado');
    });

    it('una agencia no ve el inventario de las demás ni lo que va en tránsito (GET /inventory sin overview)', function () {
        s10Traslado(); // hacia PYP
        Sanctum::actingAs(User::find(5));
        $bodegas = collect($this->getJson('/api/inventory')->assertOk()->json('data'))->pluck('warehouse_name')->unique()
            ->reject(fn ($n) => $n === 'Sin Stock')->values()->all();

        expect($bodegas)->toBe(['Bodega Agencia: Dalgo']);
    });

    it('el conteo corto vence y se le recuerda a la agencia aunque no haya punto cero', function () {
        s10Llego($this, s10Rechazado(1240, 70));
        $this->postJson('/api/custody/shelf-checks/' . ShelfCheck::sole()->id . '/answer', ['skip' => true])->assertOk();
        app(StockCounts::class)->requestSpot(3, [50]); // Dalgo, apagada: como antes, sin recordatorios

        Carbon::setTestNow(now()->addHours(StockCounts::SPOT_HOURS + 1)); // miércoles 11:00, las dos trabajando
        $out = app(StockCounts::class)->tick();
        expect($out)->toMatchArray(['opened' => 0, 'overdue' => 1, 'reminded' => 1, 'verified' => 0])
            ->and(DB::table('notifications')->where('notifiable_id', 4)->where('data', 'like', '%Conteo vencido%')->count())->toBe(1)
            ->and(DB::table('notifications')->where('notifiable_id', 5)->where('data', 'like', '%Conteo vencido%')->count())->toBe(0);
    });

    it('en «En camino» la nota del traslado tampoco se ve mientras va a ciegas; el dueño sí la ve', function () {
        $t = app(InventoryTransfers::class)->create(1, 2, [['product_id' => 50, 'quantity' => 12]], 'Van 12 Solo Brillo', InventoryTransfer::IN_TRANSIT);

        Sanctum::actingAs(User::find(4));
        expect(collect($this->getJson('/api/inventory-transfers?status=open')->json('transfers'))->firstWhere('id', $t->id)['notes'])->toBeNull();
        Sanctum::actingAs(User::find(1));
        expect(collect($this->getJson('/api/inventory-transfers?status=open')->json('transfers'))->firstWhere('id', $t->id)['notes'])->toBe('Van 12 Solo Brillo');
    });

    it('el «1 de cada 5» se sortea por pieza: si confirma varias juntas, cada una tiene su oportunidad', function () {
        $a = s10Rechazado(1240, 50);
        $b = s10Rechazado(1241, 50);
        Lottery::forceResultWithSequence([false, true]);
        Sanctum::actingAs(User::find(4));
        $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => $a->id, 'qty' => 1, 'condition' => 'good'], ['case_id' => $b->id, 'qty' => 1, 'condition' => 'good']]])->assertOk();

        expect(ShelfCheck::sole()->case_id)->toBe($b->id);
    });

    it('si la pregunta falla, el «Llegó» y la barra siguen funcionando', function () {
        Schema::drop('shelf_checks');
        Schema::create('shelf_checks', fn ($t) => $t->id()); // una tabla rota: cualquier consulta falla
        $res = s10Llego($this, s10Rechazado(1240, 70));

        expect($res->json('message'))->toBe('Listo: lo que llegó vuelve a la venta.')
            ->and($res->json('data.shelf_check'))->toBeNull();
        Sanctum::actingAs(User::find(4));
        expect($this->getJson('/api/custody/rider-bar')->assertOk()->json('data.shelf_check'))->toBeNull();
    });

    it('al apagar la agencia, la pregunta sin responder se quita', function () {
        s10Llego($this, s10Rechazado(1240, 70));
        app(Receipts::class)->setSwitch(4, false);

        expect(ShelfCheck::sole()->status)->toBe('cancelled')
            ->and(app(RiderDebts::class)->forAgency(4)['shelf_check'])->toBeNull();
    });

    it('un panel viejo que no manda el compromiso recibe «recarga la página»', function () {
        $t = s10Traslado();
        Sanctum::actingAs(User::find(4));
        $res = $this->postJson('/api/custody/receipts/count', ['type' => 'transfer', 'id' => $t->id, 'signed' => true,
            'counts' => s10Conteo([[60, 601, 5], [60, 602, 5], [50, null, 3]])])->assertStatus(422);

        expect($res->json('errors.pledge.0'))->toContain('recarga la página');
    });

    it('al dueño que manda un traslado a una agencia encendida le dice que entra cuando ella lo cuente y lo firme', function () {
        Sanctum::actingAs(User::find(1));
        $pyp = $this->postJson('/api/inventory-transfers', ['from_warehouse_id' => 1, 'to_warehouse_id' => 2, 'lines' => [['product_id' => 50, 'quantity' => 2]]])->assertCreated();
        $dalgo = $this->postJson('/api/inventory-transfers', ['from_warehouse_id' => 1, 'to_warehouse_id' => 3, 'lines' => [['product_id' => 50, 'quantity' => 2]]])->assertCreated();

        expect($pyp->json('message'))->toContain('lo cuente y lo firme')
            ->and($pyp->json('message'))->not->toContain('Recibido')
            ->and($dalgo->json('message'))->toContain('Recibido');
    });
});

/** Un pedido de PYP con $piezas de un producto que salió con Pedro y volvió a «Novedades»: con la S1, su tarjeta «Por confirmar». */
function s10NovedadPorConfirmar(int $id, int $product, int $piezas = 1): CustodyCase
{
    $st = DB::table('statuses')->pluck('id', 'description');
    DB::table('orders')->insert(['id' => $id, 'name' => "#{$id}", 'status_id' => $st['Nuevo'], 'agency_id' => 4, 'client_id' => 9,
        'rider_name' => 'Pedro', 'rider_at' => now(), 'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
    DB::table('order_products')->insert(['order_id' => $id, 'product_id' => $product, 'quantity' => $piezas]);
    foreach (['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Novedades'] as $estado) {
        DB::table('orders')->where('id', $id)->update(['status_id' => $st[$estado], 'updated_at' => now()]);
        DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $id, 'to_status_id' => $st[$estado], 'user_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
        app(OrderStock::class)->sync(Order::find($id));
    }

    return CustodyCase::where('order_id', $id)->where('kind', CustodyCases::HOLD)->sole();
}

// .227 (la S10 unida a la S1, 15/12/2026): la pregunta de un número usa las piezas «Por confirmar» de la S1
describe('la pregunta de un número con «Por confirmar» (S1)', function () {
    beforeEach(fn () => app(Receipts::class)->setSwitch(4, true));

    it('la pieza «Por confirmar» que todavía no volvió puede andar en la calle: «sin poder saberlo», con la nota para el dueño', function () {
        $hold = s10NovedadPorConfirmar(55600, 70);
        expect($hold->status)->toBe('pending')->and($hold->remaining())->toBe(1);
        s10Llego($this, s10Rechazado(1240, 70));
        $check = ShelfCheck::sole();

        $res = $this->postJson("/api/custody/shelf-checks/{$check->id}/answer", ['quantity' => s10Debe(70) - 1])->assertOk();
        expect($check->fresh()->status)->toBe('unsure')
            ->and($check->fresh()->note)->toContain('#55600 en Novedades («Por confirmar»)')
            ->and($check->fresh()->note)->toContain('no se sabe si falta')
            ->and(StockCount::count())->toBe(0)
            ->and($res->json('message'))->toBe('Gracias: quedó anotado.');
    });

    it('si falta más que las piezas «Por confirmar», se abre el conteo corto y el dueño lee cuáles eran dudosas', function () {
        s10NovedadPorConfirmar(55600, 70);
        s10Llego($this, s10Rechazado(1240, 70));
        $check = ShelfCheck::sole();
        $this->postJson("/api/custody/shelf-checks/{$check->id}/answer", ['quantity' => s10Debe(70) - 2])->assertOk();

        expect($check->fresh()->status)->toBe('off')
            ->and(StockCount::sole()->note)->toContain('#55600 en Novedades («Por confirmar»)');
    });

    it('el «Llegó» de una pieza «Por confirmar» también saca la pregunta, y esa pieza ya no es dudosa', function () {
        Lottery::alwaysLose();
        $hold = s10NovedadPorConfirmar(55600, 70);
        $res = s10Llego($this, $hold);

        $check = ShelfCheck::sole();
        expect($res->json('message'))->toBe('Listo: la pieza está en la bodega, apartada para su pedido.')
            ->and($res->json('data.shelf_check.question'))->toBe('¿Cuántas Wake Easy tienes ahora en el estante?')
            ->and($check->reason)->toBe('new')
            ->and($check->case_id)->toBe($hold->id)
            ->and($hold->fresh()->status)->toBe('returned');

        // Ya llegó: si dice una menos de lo que debería haber, falta de verdad (conteo corto, sin dudosas)
        $this->postJson("/api/custody/shelf-checks/{$check->id}/answer", ['quantity' => s10Debe(70) - 1])->assertOk();
        expect($check->fresh()->status)->toBe('off')
            ->and($check->fresh()->note)->toBeNull()
            ->and(StockCount::sole()->note)->toContain('al confirmar que volvió la pieza «Por confirmar» de #55600')
            ->and(StockCount::sole()->note)->not->toContain('Dudosas');
    });

    it('de una tarjeta con dos piezas, la que ya llegó no es dudosa: solo la que falta por confirmar', function () {
        $hold = s10NovedadPorConfirmar(55600, 70, 2);
        Sanctum::actingAs(User::find(4));
        $res = $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => $hold->id, 'qty' => 1, 'condition' => 'good']]])->assertOk();
        expect($hold->fresh()->remaining())->toBe(1)
            ->and($hold->fresh()->status)->toBe('pending');
        $check = ShelfCheck::sole();
        expect($res->json('data.shelf_check.id'))->toBe($check->id);

        // Una menos: cabe con la que sigue «Por confirmar»
        $this->postJson("/api/custody/shelf-checks/{$check->id}/answer", ['quantity' => s10Debe(70) - 1])->assertOk();
        expect($check->fresh()->status)->toBe('unsure')
            ->and($check->fresh()->note)->toContain('#55600');
    });

    it('de una tarjeta con dos piezas y una ya llegada, dos menos ya no cabe: conteo corto', function () {
        $hold = s10NovedadPorConfirmar(55600, 70, 2);
        Sanctum::actingAs(User::find(4));
        $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => $hold->id, 'qty' => 1, 'condition' => 'good']]])->assertOk();
        $check = ShelfCheck::sole();

        $this->postJson("/api/custody/shelf-checks/{$check->id}/answer", ['quantity' => s10Debe(70) - 2])->assertOk();
        expect($check->fresh()->status)->toBe('off')
            ->and(StockCount::sole()->note)->toContain('#55600 en Novedades («Por confirmar»)');
    });
});

/** La migración de la .227 que enciende la recepción contada y firmada en todas las agencias activas. */
function s10Publicar(): object
{
    return require database_path('migrations/2026_12_15_082903_receipts_on_for_all_agencies.php');
}

// .227 (dueño, 15/12/2026: «dame la versión ya con los interruptores encendidos para yo no tener que hacer mucho»)
describe('al publicar la .227: encendida en todas las agencias activas', function () {
    beforeEach(function () {
        // Una agencia desactivada (no se enciende) y otra cuenta que no es agencia
        DB::table('users')->insert([['id' => 6, 'names' => 'Vieja', 'email' => 'v@x', 'role_id' => 4, 'deactivated_at' => now()->subMonth()]]);
    });

    it('enciende PYP y Dalgo desde el momento de la migración, con su constancia en la auditoría; no la desactivada ni el dueño', function () {
        s10Publicar()->up();

        $desde = now()->format('Y-m-d H:i:s');
        expect(Receipts::switches())->toBe([4 => $desde, 5 => $desde])
            ->and(Receipts::switchOn(4))->toBeTrue()
            ->and(Receipts::switchOn(5))->toBeTrue()
            ->and(Receipts::switchOn(6))->toBeFalse()
            ->and(Receipts::switchOn(1))->toBeFalse();
        $logs = InventoryAuditLog::where('action', 'receipts_on')->orderBy('entity_id')->get();
        expect($logs->pluck('entity_id')->all())->toBe([4, 5])
            ->and($logs[0]->entity_type)->toBe('user')
            ->and($logs[0]->user_id)->toBeNull()
            ->and($logs[0]->reason)->toContain('Encendida al publicar la v2026.10.30.227')
            ->and($logs[0]->after)->toBe(['agency_id' => 4, 'switch' => true, 'since' => $desde])
            // sin campanita: lo explica el aviso «Novedades» de la .227
            ->and(DB::table('notifications')->count())->toBe(0);

        // Lo nuevo que les llega lo cuentan ellas
        expect(s10Traslado(2)->count_required)->toBeTrue()
            ->and(s10Traslado(3)->count_required)->toBeTrue()
            ->and(s10Compra(3)->count_status)->toBe('awaiting');
    });

    it('si se corre otra vez no cambia nada; la que ya estaba encendida conserva su «desde»', function () {
        app(Receipts::class)->setSwitch(4, true);
        $antes = Receipts::switches()[4];
        Carbon::setTestNow('2026-12-15 10:30:00');

        s10Publicar()->up();
        s10Publicar()->up();
        expect(Receipts::switches())->toBe([4 => $antes, 5 => '2026-12-15 10:30:00'])
            ->and(InventoryAuditLog::where('action', 'receipts_on')->where('entity_id', 4)->count())->toBe(1)
            ->and(InventoryAuditLog::where('action', 'receipts_on')->where('entity_id', 5)->count())->toBe(1);
    });

    it('lo que ya venía en camino hacia ellas también lo cuentan y lo firman al recibirlo; lo que va al principal, no', function () {
        $pyp = s10Traslado(2);
        $alPrincipal = app(InventoryTransfers::class)->create(2, 1, [['product_id' => 50, 'variant_id' => null, 'quantity' => 2]], null, InventoryTransfer::IN_TRANSIT);
        $sinSalir = s10Traslado(3, null, InventoryTransfer::PENDING);
        expect($pyp->count_required)->toBeFalse()->and($alPrincipal->count_required)->toBeFalse();

        s10Publicar()->up();

        expect($pyp->fresh()->count_required)->toBeTrue()
            ->and($alPrincipal->fresh()->count_required)->toBeFalse()
            ->and(InventoryAuditLog::where('action', 'transfer_count_required')->pluck('entity_id')->all())->toBe([$pyp->id])
            ->and(fn () => app(InventoryTransfers::class)->receive($pyp->fresh()))->toThrow(ValidationException::class)
            // el que todavía no salía lo cuenta Dalgo al salir
            ->and(app(InventoryTransfers::class)->dispatch($sinSalir)->count_required)->toBeTrue();

        // PYP lo ve en «Por recibir» y lo cuenta y lo firma
        Sanctum::actingAs(User::find(4));
        expect(collect($this->getJson('/api/custody/receipts')->assertOk()->json('data'))->pluck('id')->all())->toContain($pyp->id);
        $this->postJson('/api/custody/receipts/count', ['type' => 'transfer', 'id' => $pyp->id, 'signed' => true, 'pledge' => true,
            'counts' => s10Conteo([[60, 601, 5], [60, 602, 5], [50, null, 3]])])->assertOk();
        expect($pyp->fresh()->status)->toBe('received')
            ->and($pyp->fresh()->counted_by)->toBe(4)
            ->and(InventoryAuditLog::where('action', 'receipt_signed')->where('entity_id', $pyp->id)->count())->toBe(1);
    });

    it('volver atrás apaga solo lo que encendió la migración y desmarca lo que marcó sin contar', function () {
        app(Receipts::class)->setSwitch(4, true);
        $antes = Receipts::switches()[4];
        $dalgo = s10Traslado(3);
        Carbon::setTestNow('2026-12-15 10:30:00');
        s10Publicar()->up();
        expect($dalgo->fresh()->count_required)->toBeTrue();

        s10Publicar()->down();
        expect(Receipts::switches())->toBe([4 => $antes])
            ->and($dalgo->fresh()->count_required)->toBeFalse();
    });
});
