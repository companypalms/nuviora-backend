<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\AgencyCharge;
use App\Models\AgencyWeeklyClosure;
use App\Models\CustodyCase;
use App\Models\Order;
use App\Models\Setting;
use App\Models\StockCount;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Delivery\Closures\ClosureReview;
use App\Services\Finance\AgencyCash;
use App\Services\Inventory\AgencyCharges;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\CustodyStatement;
use App\Services\Inventory\InventoryTransfers;
use App\Services\Inventory\OrderStock;
use App\Services\Inventory\PuntoCero;
use App\Services\Inventory\Receipts;
use App\Services\Inventory\StockCounts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

// .206 (dueño, 05/12/2026: "precio de venta. apruebo"): el justificante de cada faltante (el saldo firmado y cada cambio con su
// prueba) y el descuento a la agencia en su cierre semanal, al precio de venta.

beforeEach(function () {
    Carbon::setTestNow('2026-12-12 19:30:00'); // sábado
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('users', fn ($t) => [$t->id(), $t->string('names'), $t->string('email')->nullable(), $t->string('password')->default('x'),
        $t->unsignedBigInteger('role_id')->nullable(), $t->timestamp('deactivated_at')->nullable(),
        $t->time('agency_works_from')->nullable(), $t->time('agency_works_until')->nullable(), $t->json('agency_schedule')->nullable(), $t->timestamps()]);
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title')->nullable(), $t->string('name')->nullable(), $t->string('showable_name')->nullable(), $t->decimal('price', 10, 2)->default(0), $t->timestamps()]);
    Schema::create('product_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('title'), $t->string('key'),
        $t->boolean('is_active')->default(true), $t->decimal('price', 10, 2)->default(0), $t->timestamps()]);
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
    (require database_path('migrations/2026_12_05_235000_create_stock_counts.php'))->up();         // .205
    Schema::create('agency_weekly_closures', fn ($t) => [$t->id(), $t->unsignedBigInteger('agency_id'), $t->date('period_start'), $t->date('period_end'),
        $t->string('status', 24)->default('pendiente_archivo'), $t->unsignedInteger('trips_count')->default(0), $t->decimal('expected_total', 12, 2)->nullable(),
        $t->decimal('reported_total', 12, 2)->nullable(), $t->decimal('final_approved_total', 12, 2)->nullable(), $t->decimal('manual_total', 12, 2)->nullable(),
        $t->string('manual_reason')->nullable(), $t->json('summary')->nullable(), $t->string('processing_error', 500)->nullable(), $t->timestamp('uploaded_at')->nullable(),
        $t->timestamp('processed_at')->nullable(), $t->timestamp('approved_at')->nullable(), $t->unsignedBigInteger('approved_by')->nullable(), $t->timestamp('paid_at')->nullable(),
        $t->unsignedBigInteger('paid_by')->nullable(), $t->decimal('payment_amount', 12, 2)->nullable(), $t->date('payment_date')->nullable(),
        $t->string('payment_method', 60)->nullable(), $t->string('payment_reference', 120)->nullable(), $t->string('payment_receipt_path')->nullable(), $t->timestamps()]);
    Schema::table('accounts_payable', fn ($t) => [$t->timestamp('voided_at')->nullable(), $t->string('void_reason')->nullable()]);
    Schema::create('delivery_audit_logs', fn ($t) => [$t->id(), $t->string('action'), $t->string('subject_type'), $t->unsignedBigInteger('subject_id')->nullable(),
        $t->json('before')->nullable(), $t->json('after')->nullable(), $t->unsignedBigInteger('user_id')->nullable(), $t->timestamps()]);
    (require database_path('migrations/2026_12_05_235500_create_agency_charges.php'))->up();
    (require database_path('migrations/2026_12_05_235900_create_custody_learning.php'))->up(); // .208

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
    DB::table('products')->insert([['id' => 50, 'title' => 'Solo Brillo', 'price' => 25], ['id' => 60, 'title' => 'Comprimax', 'price' => 40], ['id' => 70, 'title' => 'Releev', 'price' => 30]]);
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
    Setting::set(PuntoCero::SETTING, now()->subDays(3)->format('Y-m-d H:i:s'));
    $this->withoutMiddleware(EnforceAgencyChatGate::class);
    Sanctum::actingAs(User::find(1));
});

afterEach(fn () => Carbon::setTestNow());

/** Un pedido de PYP de Solo Brillo que pasa por estos estados, como en el sistema (el registro y el stock). */
function jsPedido(int $id, array $estados): void
{
    $st = DB::table('statuses')->pluck('id', 'description');
    DB::table('orders')->insert(['id' => $id, 'name' => "#{$id}", 'status_id' => $st['Nuevo'], 'agency_id' => 4]);
    DB::table('order_products')->insert(['order_id' => $id, 'product_id' => 50, 'quantity' => 1]);
    $from = $st['Nuevo'];
    foreach ($estados as $estado) {
        Carbon::setTestNow(now()->addMinutes(5));
        DB::table('orders')->where('id', $id)->update(['status_id' => $st[$estado]]);
        DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $id, 'from_status_id' => $from, 'to_status_id' => $st[$estado], 'user_id' => 1,
            'created_at' => now(), 'updated_at' => now()]);
        app(OrderStock::class)->sync(Order::find($id));
        $from = $st[$estado];
    }
}

function jsConteo(array $filas): array
{
    return array_map(fn ($f) => ['product_id' => $f[0], 'variant_id' => $f[1], 'quantity' => $f[2]], $filas);
}

/** Firma un conteo de PYP (con su reconteo si hace falta) y lo acepta. */
function jsContar(int $soloBrillo): StockCount
{
    $c = app(StockCounts::class)->requestSpot(2, [50]);
    Carbon::setTestNow(now()->addMinutes(5));
    $c = app(StockCounts::class)->submit($c, jsConteo([[50, null, $soloBrillo]]), 4, null);
    if ($c->status === 'recount') {
        $c = app(StockCounts::class)->submit($c, jsConteo([[50, null, $soloBrillo]]), 4, null);
    }

    return $c->status === 'review' ? app(StockCounts::class)->accept($c, 1) : $c;
}

/** Un cierre de PYP listo para pago por $total. */
function jsCierre(float $total): AgencyWeeklyClosure
{
    $c = AgencyWeeklyClosure::create(['agency_id' => 4, 'period_start' => '2026-11-30', 'period_end' => '2026-12-06', 'status' => AgencyWeeklyClosure::READY,
        'final_approved_total' => $total, 'approved_at' => now()]);
    app(AgencyCash::class)->syncClosure($c);

    return $c->fresh();
}

function jsDeuda(AgencyWeeklyClosure $c): float
{
    return (float) DB::table('accounts_payable')->where('source_type', 'agency_closure')->where('source_id', $c->id)->value('amount');
}

describe('el justificante de un faltante de conteo', function () {
    beforeEach(function () {
        jsContar(20);                                                   // el saldo firmado: 20 Solo Brillo, ya cierto
        jsPedido(11, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Entregado']);  // salió y se entregó: -1
        jsPedido(12, ['Asignar a agencia', 'Asignado a repartidor', 'Cancelado']);             // salió (-1) y volvió (+1)
        $vuelve = CustodyCase::where('order_id', 12)->firstOrFail();
        Carbon::setTestNow(now()->addMinutes(5));
        app(CustodyCases::class)->arrive($vuelve, 1, false, 4);
        jsPedido(13, ['Asignar a agencia']);                                                   // apartado en la bodega: sigue en el estante
        $t = app(InventoryTransfers::class)->create(1, 2, [['product_id' => 50, 'quantity' => 3]]);
        Carbon::setTestNow(now()->addMinutes(5));
        app(Receipts::class)->countTransfer($t, jsConteo([[50, null, 3]]), 4, null);            // +3, contado y firmado
        $this->conteo = jsContar(21);                                                          // debería haber 22: falta 1
        $this->caso = CustodyCase::where('kind', 'count_short')->firstOrFail();
    });

    it('el saldo firmado más cada cambio con su prueba es lo que debería haber; la diferencia es lo que falta', function () {
        $s = app(CustodyStatement::class)->forCase($this->caso);
        expect($s['kind'])->toBe('count')
            ->and($s['balance']['qty'])->toBe(20)
            ->and($s['expected'])->toBe(22)
            ->and($s['counted'])->toBe(21)
            ->and($s['balance']['qty'] + array_sum(array_column($s['lines'], 'qty')))->toBe(22)
            ->and(array_column($s['lines'], 'qty'))->toBe([-1, -1, 1, 3])
            ->and($s['lines'][0]['text'])->toContain('Salió con el motorizado: pedido #11 (hoy: Entregado)')
            ->and($s['lines'][2]['text'])->toContain('Volvió: pedido #12, confirmado por PYP')
            ->and($s['lines'][3]['text'])->toContain('traslado')
            ->and(collect($s['lines'])->pluck('text')->implode(' '))->not->toContain('sin un movimiento')
            ->and([$s['missing'], $s['price'], $s['value']])->toBe([1, 25.0, 25.0]);
    });

    it('sale en PDF', function () {
        $this->get("/api/custody/cases/{$this->caso->id}/statement?pdf=1")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    });

    it('la agencia ve el suyo; otra agencia no', function () {
        Sanctum::actingAs(User::find(5));
        $this->getJson("/api/custody/cases/{$this->caso->id}/statement")->assertStatus(403);
        Sanctum::actingAs(User::find(4));
        expect($this->getJson("/api/custody/cases/{$this->caso->id}/statement")->assertOk()->json('data.expected'))->toBe(22);
    });
});

// P1S2 (P1, «el conteo del sábado no la cuenta dos veces»): la pieza en «Falta» se aparta y el justificante lo explica
describe('P1S2: la «Falta» apartada en el conteo y en el justificante', function () {
    it('el conteo no la pide dos veces y el justificante dice que se apartó', function () {
        jsContar(20);                                                         // el saldo firmado: 20 Solo Brillo, ya cierto
        jsPedido(21, ['Asignar a agencia', 'Asignado a repartidor', 'Cancelado']); // salió y volvió «Por devolver»
        jsPedido21Otra(['Asignar a agencia', 'Cancelado']);                   // se volvió a mandar y la soltó sin salir: falta
        $falta = CustodyCase::where('order_id', 21)->firstOrFail();
        expect($falta->owed_state)->toBe('missing')->and((int) $falta->owed_held)->toBe(1)
            ->and(app(StockCounts::class)->expected(2)['50|0'])->toBe(19);   // 20 en el almacén, 1 apartada (la tiene el motorizado)

        jsContar(18);                                                         // falta otra más: el faltante del conteo es solo esa
        $short = CustodyCase::where('kind', 'count_short')->sole();
        $s = app(CustodyStatement::class)->forCase($short);
        $texts = collect($s['lines'])->pluck('text')->implode(' ');
        expect((int) $short->quantity)->toBe(1)->and($s['balance']['qty'])->toBe(20)->and($s['expected'])->toBe(19)
            ->and($s['balance']['qty'] + array_sum(array_column($s['lines'], 'qty')))->toBe(19)
            ->and($texts)->toContain('Falta: pedido #21')->and($texts)->not->toContain('sin un movimiento');
    });

    it('de una pieza «Por confirmar» con algo apartado solo cuenta lo apartado: su «Llegó» no suma (revisión de la P1S2, trampa 7)', function () {
        jsContar(20);                                                         // el saldo firmado: 20 Solo Brillo, ya cierto
        DB::table('orders')->insert(['id' => 31, 'name' => '#31', 'status_id' => 1, 'agency_id' => 4]);
        Carbon::setTestNow(now()->addMinutes(5));
        // La «Por confirmar» del #31 (sigue apartada para su pedido): «Llegó» de una, y luego «No ha vuelto» con la otra (nada apartado)
        CustodyCase::create(['kind' => CustodyCases::HOLD, 'order_id' => 31, 'warehouse_id' => 2, 'agency_id' => 4, 'product_id' => 50, 'quantity' => 2,
            'quantity_back' => 1, 'status' => 'pending', 'why' => 'Volvió de la calle como «Novedades»', 'left_at' => now()->subHour(), 'due_at' => now()->addHours(5),
            'owed_qty' => 1, 'owed_state' => 'missing', 'owed_note' => CustodyCases::NOT_BACK_NOTE, 'owed_missing_at' => now(), 'owed_held' => 0, 'owed_held_at' => now(),
            'events' => [['at' => now()->subMinutes(2)->format('Y-m-d H:i:s'), 'kind' => 'arrived', 'text' => 'La agencia confirmó: llegaron 1 pieza(s).', 'qty' => 1, 'by' => 4],
                ['at' => now()->format('Y-m-d H:i:s'), 'kind' => 'owed_short', 'text' => 'No se apartó nada.', 'qty' => 0]]]);
        jsContar(19);                                                         // falta una (otra cosa): el justificante la explica sin el «Llegó»
        $short = CustodyCase::where('kind', 'count_short')->sole();
        $s = app(CustodyStatement::class)->forCase($short);
        $texts = collect($s['lines'])->pluck('text')->implode(' ');
        expect($texts)->not->toContain('Volvió: pedido #31')->and($s['balance']['qty'] + array_sum(array_column($s['lines'], 'qty')))->toBe($s['expected']);
    });
});

/** El pedido #21 sigue pasando por estos estados (desde el último en que quedó). */
function jsPedido21Otra(array $estados): void
{
    $st = DB::table('statuses')->pluck('id', 'description');
    $from = (int) DB::table('orders')->where('id', 21)->value('status_id');
    foreach ($estados as $estado) {
        Carbon::setTestNow(now()->addMinutes(5));
        DB::table('orders')->where('id', 21)->update(['status_id' => $st[$estado]]);
        DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => 21, 'from_status_id' => $from, 'to_status_id' => $st[$estado], 'user_id' => 1,
            'created_at' => now(), 'updated_at' => now()]);
        app(OrderStock::class)->sync(Order::find(21));
        $from = $st[$estado];
    }
}

describe('el descuento en el cierre', function () {
    beforeEach(function () {
        app(StockCounts::class)->verify(2, [50], 'owner', 1);
        $c = jsContar(18);                                              // faltan 2 Solo Brillo ($25 cada uno, precio de venta)
        $this->caso = CustodyCase::where('kind', 'count_short')->firstOrFail();
    });

    it('«Descontar a la agencia» queda al precio de venta y baja la deuda del cierre listo; al pagar, queda descontado', function () {
        $cierre = jsCierre(100);
        expect(jsDeuda($cierre))->toBe(100.0);
        app(CustodyCases::class)->decide($this->caso, 'charge', 1);
        $charge = AgencyCharge::firstOrFail();
        expect([$charge->amount_usd, $charge->status, $charge->closure_id])->toBe([50.0, 'pending', $cierre->id])
            ->and(jsDeuda($cierre))->toBe(50.0);

        app(ClosureReview::class)->pay($cierre->fresh(), ['date' => '2026-12-07'], 1);
        $cierre->refresh();
        expect([$cierre->status, $cierre->payment_amount, $cierre->charges_total])->toBe([AgencyWeeklyClosure::PAID, 50.0, 50.0])
            ->and($charge->fresh()->status)->toBe('applied');
        expect(fn () => app(AgencyCharges::class)->cancel($charge->fresh(), 1))->toThrow(ValidationException::class);
    });

    it('el monto lo puede cambiar el dueño; y se deshace mientras el cierre no esté pagado', function () {
        $cierre = jsCierre(100);
        app(CustodyCases::class)->decide($this->caso, 'charge', 1, null, 30);
        $charge = AgencyCharge::firstOrFail();
        expect($charge->amount_usd)->toBe(30.0)->and(jsDeuda($cierre))->toBe(70.0);

        app(AgencyCharges::class)->cancel($charge, 1, 'La encontraron');
        expect($charge->fresh()->status)->toBe('cancelled')->and(jsDeuda($cierre))->toBe(100.0);
    });

    it('si el cierre no alcanza, pasa a la semana siguiente', function () {
        $cierre = jsCierre(40);
        app(CustodyCases::class)->decide($this->caso, 'charge', 1);
        $charge = AgencyCharge::firstOrFail();
        expect($charge->closure_id)->toBeNull()->and(jsDeuda($cierre))->toBe(40.0)
            ->and(AgencyCharges::pendingByAgency()[4])->toBe(['total' => 50.0, 'count' => 1]);
    });

    it('la agencia ve sus descuentos', function () {
        app(CustodyCases::class)->decide($this->caso, 'charge', 1);
        Sanctum::actingAs(User::find(4));
        expect($this->getJson('/api/custody/charges')->assertOk()->json('data.0.amount'))->toBe(50);
        Sanctum::actingAs(User::find(5));
        expect($this->getJson('/api/custody/charges')->json('data'))->toBe([]);
    });
});

it('el tablero de cada agencia en «Conteos de las agencias»', function () {
    jsContar(20);
    $board = collect(app(StockCounts::class)->overview()['agencies'])->firstWhere('agency_id', 4)['board'];
    expect($board['accuracy'])->toBe(100)->and($board['to_charge'])->toBe(0);
});

// Ajuste del dueño (15/12/2026): si el motorizado que tenía la pieza cambió de nombre después en «Mis motorizados», el
// justificante (en pantalla y en PDF) dice el nombre con que salió y, entre paréntesis, el de hoy: «Pedro (hoy: Pedro G.)».
describe('el justificante con el motorizado renombrado', function () {
    beforeEach(function () {
        (require database_path('migrations/2026_12_14_154704_add_rider_name_to_orders_trips_and_custody.php'))->up();
        (require database_path('migrations/2026_12_15_090445_s7_agency_riders_brake_and_agreement.php'))->up();
        jsPedido(12, ['Asignar a agencia', 'Asignado a repartidor', 'Cancelado']); // salió con el motorizado y volvió: «Por devolver»
        DB::table('agency_riders')->insert(['id' => 31, 'agency_id' => 4, 'name' => 'Pedro', 'phone' => '0414-1234567', 'phone_key' => '4141234567',
            'created_at' => now()->subDays(5), 'updated_at' => now()->subDays(5)]);
        $this->vuelta = CustodyCase::where('order_id', 12)->firstOrFail();
        $this->vuelta->forceFill(['rider_name' => 'Pedro', 'agency_rider_id' => 31])->save();
    });

    it('sin cambio de nombre dice el nombre con que salió', function () {
        $s = app(CustodyStatement::class)->forCase($this->vuelta->fresh());
        expect($s['kind'])->toBe('history')->and($s['rider'])->toBe('Pedro');
    });

    it('si después le corrigieron el nombre, dice el de entonces y el de hoy', function () {
        DB::table('agency_riders')->where('id', 31)->update(['name' => 'Pedro G.']);
        $s = app(CustodyStatement::class)->forCase($this->vuelta->fresh());
        expect($s['rider'])->toBe('Pedro (hoy: Pedro G.)');
        // lo mismo para la agencia y en el PDF
        expect(app(CustodyStatement::class)->forCase($this->vuelta->fresh(), true)['rider'])->toBe('Pedro (hoy: Pedro G.)');
        $html = view('custody.statement-pdf', ['s' => $s, 'today' => '15/12/2026'])->render();
        expect($html)->toContain('Lo tenía el motorizado: Pedro (hoy: Pedro G.)');
    });

    it('solo mayúsculas o espacios distintos no es otro nombre; y un nombre que ninguna fila tuvo, o una fila que ya no existe, el nombre con que salió', function () {
        DB::table('agency_riders')->where('id', 31)->update(['name' => 'pedro ']);
        expect(app(CustodyStatement::class)->forCase($this->vuelta->fresh())['rider'])->toBe('Pedro');
        // sin el cambio anotado en «Mis motorizados» (sin su «edit»), ninguna fila se llamó nunca «Pedro»: es un nombre suelto
        DB::table('agency_riders')->where('id', 31)->update(['name' => 'Pedro G.']);
        $this->vuelta->forceFill(['agency_rider_id' => null])->save();
        expect(app(CustodyStatement::class)->forCase($this->vuelta->fresh())['rider'])->toBe('Pedro');
        $this->vuelta->forceFill(['agency_rider_id' => 999])->save(); // una fila que ya no existe
        expect(app(CustodyStatement::class)->forCase($this->vuelta->fresh())['rider'])->toBe('Pedro');
    });

    it('revisión: la pieza guardada solo con el nombre (antes de la lista) también dice el de hoy, como «Piezas en la calle» (RiderOwners, .237)', function () {
        // salió hace 2 días como «Pedro», sin la fila; ayer la agencia le corrigió el nombre a «Pedro G.» y hoy agregó otro «Pedro»
        $this->vuelta->forceFill(['agency_rider_id' => null, 'left_at' => now()->subDays(2)])->save();
        DB::table('agency_riders')->where('id', 31)->update(['name' => 'Pedro G.']);
        DB::table('agency_rider_events')->insert(['agency_rider_id' => 31, 'agency_id' => 4, 'kind' => 'edit', 'reason' => 'Antes: Pedro.',
            'data' => json_encode(['name' => 'Pedro']), 'created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
        DB::table('agency_riders')->insert(['id' => 32, 'agency_id' => 4, 'name' => 'Pedro', 'phone' => '', 'phone_key' => '',
            'created_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)]);
        $s = app(CustodyStatement::class)->forCase($this->vuelta->fresh());
        expect($s['rider'])->toBe('Pedro (hoy: Pedro G.)')
            ->and(app(CustodyStatement::class)->forCase($this->vuelta->fresh(), true)['rider'])->toBe('Pedro (hoy: Pedro G.)')
            ->and(view('custody.statement-pdf', ['s' => $s, 'today' => '15/12/2026'])->render())->toContain('Lo tenía el motorizado: Pedro (hoy: Pedro G.)');
    });
});
