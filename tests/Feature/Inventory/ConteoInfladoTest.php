<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\Setting;
use App\Models\StockCount;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\PuntoCero;
use App\Services\Inventory\StockCounts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// Plan «.238» (inventario-8; secciones/inventario › reglas 76 y 77): sin el punto cero, «Conteos de las agencias» dice que el
// conteo del sábado está apagado (no promete un «Próximo conteo» que no va a pasar), y antes de aceptar un conteo avisa si el
// «debería haber» puede estar inflado por piezas que siguen apartadas por pedidos ya cerrados. Solo avisa: ningún número
// cambia. En una base en memoria (no toca la base local).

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
    // Sin punto cero (dueño, 09/12/2026: «No vamos a tener limpieza ni punto cero»)
    Setting::set(PuntoCero::SETTING, '');
    $this->withoutMiddleware(EnforceAgencyChatGate::class);
    Sanctum::actingAs(User::find(1));

    // El pedido #700 de PYP se canceló con 2 Solo Brillo que siguen apartados (su salida nunca volvió): en el estante hay 18,
    // y el «debería haber» dice 20
    DB::table('orders')->insert(['id' => 700, 'name' => '#700', 'status_id' => DB::table('statuses')->where('description', 'Cancelado')->value('id'),
        'agency_id' => 4, 'created_at' => now()->subDays(20), 'updated_at' => now()->subDays(19)]);
    DB::table('inventory_movements')->insert(['product_id' => 50, 'from_warehouse_id' => 2, 'quantity' => 2, 'movement_type' => 'out', 'status' => 'completed',
        'reference_type' => 'Order', 'reference_id' => 700, 'created_at' => now()->subDays(20)]);
    DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 50)->update(['quantity' => 18]);
});

afterEach(fn () => Carbon::setTestNow());

it('sin el punto cero, el conteo del sábado está apagado y no promete un «Próximo conteo»', function () {
    $o = app(StockCounts::class)->overview();

    expect($o['weekly_on'])->toBeFalse()
        ->and(collect($o['agencies'])->pluck('next')->all())->toBe([null, null]);

    // Con el punto cero, como siempre
    Setting::set(PuntoCero::SETTING, now()->subDays(3)->format('Y-m-d H:i:s'));
    $o = app(StockCounts::class)->overview();
    expect($o['weekly_on'])->toBeTrue()
        ->and(collect($o['agencies'])->pluck('next')->filter()->count())->toBe(2);
});

it('antes de aceptar, avisa que el número puede estar inflado por pedidos ya cerrados; aceptar sigue igual', function () {
    $c = app(StockCounts::class)->requestSpot(2, [50, 60]);
    $todo = fn (int $sb) => [['product_id' => 50, 'variant_id' => null, 'quantity' => $sb],
        ['product_id' => 60, 'variant_id' => 601, 'quantity' => 5], ['product_id' => 60, 'variant_id' => 602, 'quantity' => 5]];
    $c = app(StockCounts::class)->submit($c, $todo(18), 4, null);
    $c = app(StockCounts::class)->submit($c, [['product_id' => 50, 'variant_id' => null, 'quantity' => 18]], 4, null);
    expect($c->status)->toBe('review');

    $review = $this->getJson('/api/stock-counts/overview')->assertOk()->json('data.review.0');
    expect($review['lines'])->toHaveCount(1)
        ->and($review['lines'][0])->toMatchArray(['product' => 'Solo Brillo', 'expected' => 20, 'final' => 18, 'diff' => -2,
            'inflated' => ['pieces' => 2, 'orders' => ['#700']]]);

    $this->postJson("/api/stock-counts/{$c->id}/accept")->assertOk();
    expect(StockCount::find($c->id)->status)->toBe('accepted')
        ->and((int) DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 50)->value('quantity'))->toBe(16); // solo avisa: como hoy
});

it('un producto sin pedidos cerrados que apartan no avisa', function () {
    expect(app(StockCounts::class)->closedHolds(2))->toBe(['50|0' => ['pieces' => 2, 'orders' => ['#700']]])
        ->and(app(StockCounts::class)->closedHolds(3))->toBe([]);

    // Si el pedido volvió a apartar y se entregó, ya no está «cerrado apartando»
    DB::table('orders')->where('id', 700)->update(['status_id' => DB::table('statuses')->where('description', 'Entregado')->value('id')]);
    expect(app(StockCounts::class)->closedHolds(2))->toBe([]);
});

it('el aviso va por talla: lo apartado de una talla no explica el faltante de otra', function () {
    // Revisión del plan «.238»: el pedido #701 (cancelado) sigue apartando 1 Comprimax S; en la M falta una de verdad
    $cancelado = DB::table('statuses')->where('description', 'Cancelado')->value('id');
    DB::table('orders')->insert(['id' => 701, 'name' => '#701', 'status_id' => $cancelado, 'agency_id' => 4,
        'created_at' => now()->subDays(10), 'updated_at' => now()->subDays(9)]);
    DB::table('inventory_movements')->insert(['product_id' => 60, 'variant_id' => 601, 'size' => 'S', 'from_warehouse_id' => 2, 'quantity' => 1,
        'movement_type' => 'out', 'status' => 'completed', 'reference_type' => 'Order', 'reference_id' => 701, 'created_at' => now()->subDays(10)]);
    DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 60)->update(['quantity' => 9]);
    DB::table('inventory_variants')->where('warehouse_id', 2)->where('variant_id', 601)->update(['quantity' => 4]);

    $c = app(StockCounts::class)->requestSpot(2, [60]);
    $todo = [['product_id' => 60, 'variant_id' => 601, 'quantity' => 4], ['product_id' => 60, 'variant_id' => 602, 'quantity' => 4]];
    $c = app(StockCounts::class)->submit($c, $todo, 4, null);
    $c = app(StockCounts::class)->submit($c, $todo, 4, null);
    expect($c->status)->toBe('review');

    $lines = collect($this->getJson('/api/stock-counts/overview')->assertOk()->json('data.review.0.lines'))->keyBy('size');
    expect($lines['S'])->toMatchArray(['expected' => 5, 'final' => 4, 'diff' => -1, 'inflated' => ['pieces' => 1, 'orders' => ['#701']]])
        ->and($lines['M'])->toMatchArray(['expected' => 5, 'final' => 4, 'diff' => -1, 'inflated' => null]);

    // Un movimiento viejo sin talla pero con su nombre («M») se lee en su talla, como al soltar la pieza
    DB::table('orders')->insert(['id' => 702, 'name' => '#702', 'status_id' => $cancelado, 'agency_id' => 4,
        'created_at' => now()->subDays(40), 'updated_at' => now()->subDays(39)]);
    DB::table('inventory_movements')->insert(['product_id' => 60, 'variant_id' => null, 'size' => 'M', 'from_warehouse_id' => 2, 'quantity' => 1,
        'movement_type' => 'out', 'status' => 'completed', 'reference_type' => 'Order', 'reference_id' => 702, 'created_at' => now()->subDays(40)]);
    expect(app(StockCounts::class)->closedHolds(2))->toBe([
        '50|0' => ['pieces' => 2, 'orders' => ['#700']],
        '60|601' => ['pieces' => 1, 'orders' => ['#701']],
        '60|602' => ['pieces' => 1, 'orders' => ['#702']],
    ]);
});
