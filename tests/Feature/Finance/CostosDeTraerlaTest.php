<?php

use App\Http\Controllers\DefectiveStockController;
use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\AccountPayable;
use App\Models\Expense;
use App\Models\FinancialAccount;
use App\Models\InventoryLotLayer;
use App\Models\InventoryPurchase;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Finance\ExpenseLedger;
use App\Services\Finance\InventoryPurchases;
use App\Services\Finance\LotLedger;
use App\Services\Finance\OrderEconomics;
use App\Services\Finance\Shrinkage;
use App\Services\Finance\TransferTrips;
use App\Services\Inventory\OrderStock;
use App\Services\Inventory\PuntoCero;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

// Los costos de traer una compra (dueño, 14/12/2026: inventario-19): el flete, la aduana o el agente de una compra se escriben
// en la compra («Costos de traerla»), se reparten entre sus unidades como la logística de un viaje de traslado, entran en el
// costo de lo vendido (y de la merma) y salen de la caja como un gasto que no suma en los gastos del período. No cambian el costo
// de la compra ni la deuda con el proveedor. Con la base en memoria y las tablas armadas a mano (las de la caja, con sus
// migraciones de verdad); la migración nueva corre aquí también.

beforeEach(function () {
    Carbon::setTestNow('2026-12-14 10:00:00');
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('users', fn ($t) => [$t->id(), $t->string('names'), $t->string('email')->nullable(), $t->string('password')->default('x'),
        $t->unsignedBigInteger('role_id')->nullable(), $t->timestamp('deactivated_at')->nullable(), $t->timestamps()]);
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('cities', fn ($t) => [$t->id(), $t->string('name'), $t->timestamps()]);
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title')->nullable(), $t->string('name')->nullable(), $t->string('showable_name')->nullable(), $t->timestamps()]);
    Schema::create('product_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('title'), $t->string('key')->nullable(),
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
        $t->unsignedBigInteger('user_id')->nullable(), $t->text('notes')->nullable(), $t->string('reason')->nullable(), $t->timestamps()]);
    Schema::create('inventory_audit_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('action'), $t->string('entity_type'),
        $t->unsignedBigInteger('entity_id')->nullable(), $t->json('before')->nullable(), $t->json('after')->nullable(), $t->string('reason', 500)->nullable(), $t->timestamp('created_at')->nullable()]);
    Schema::create('inventory_transfers', fn ($t) => [$t->id(), $t->unsignedBigInteger('from_warehouse_id'), $t->unsignedBigInteger('to_warehouse_id'),
        $t->string('status')->default('pending'), $t->unsignedBigInteger('purchase_id')->nullable(), $t->timestamps()]);
    Schema::create('suppliers', fn ($t) => [$t->id(), $t->string('name'), $t->string('contact_name')->nullable(), $t->string('phone')->nullable(),
        $t->text('notes')->nullable(), $t->boolean('is_active')->default(true), $t->timestamps()]);
    Schema::create('orders', fn ($t) => [$t->id(), $t->string('name')->nullable(), $t->unsignedBigInteger('status_id')->nullable(), $t->unsignedBigInteger('agency_id')->nullable(),
        $t->unsignedBigInteger('warehouse_id')->nullable(), $t->timestamps()]);
    Schema::create('order_products', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id')->nullable(),
        $t->integer('quantity')->default(1), $t->timestamps()]);
    Schema::create('order_financials', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->unique(), $t->timestamp('stale_at')->nullable(), $t->timestamps()]);
    Schema::create('statement_sources', fn ($t) => [$t->id(), $t->string('name'), $t->timestamps()]);
    Schema::create('company_accounts', fn ($t) => [$t->id(), $t->string('name'), $t->string('method')->nullable(), $t->string('currency', 5)->nullable(),
        $t->unsignedBigInteger('statement_source_id')->nullable(), $t->boolean('is_active')->default(true), $t->timestamps()]);
    Schema::create('notifications', fn ($t) => [$t->uuid('id')->primary(), $t->string('type'), $t->morphs('notifiable'), $t->text('data'), $t->timestamp('read_at')->nullable(), $t->timestamps()]);
    Schema::create('currencies', fn ($t) => [$t->id(), $t->string('description'), $t->decimal('value', 14, 4), $t->timestamps()]);
    // La compra como está hoy (con lo de recibir y el conteo de las agencias) y su deuda
    Schema::create('inventory_purchases', fn ($t) => [$t->id(), $t->unsignedBigInteger('supplier_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('warehouse_id'),
        $t->integer('quantity'), $t->decimal('total_amount', 14, 2), $t->string('currency', 5), $t->decimal('rate', 14, 4)->default(1), $t->decimal('total_usd', 14, 2),
        $t->decimal('unit_cost_usd', 14, 4), $t->string('payment_type', 10)->nullable(), $t->timestamp('purchased_at')->nullable(), $t->date('due_date')->nullable(),
        $t->string('terms', 500)->nullable(), $t->string('receipt_path')->nullable(), $t->text('notes')->nullable(), $t->unsignedBigInteger('created_by')->nullable(),
        $t->string('status', 20)->default('received'), $t->date('expected_at')->nullable(), $t->timestamp('received_at')->nullable(), $t->integer('expected_quantity')->nullable(),
        $t->decimal('expected_total_amount', 14, 2)->nullable(), $t->json('expected_variants')->nullable(), $t->timestamp('cancelled_at')->nullable(),
        $t->unsignedBigInteger('cancelled_by')->nullable(), $t->string('cancel_reason', 500)->nullable(), $t->unsignedBigInteger('purchase_batch_id')->nullable(),
        $t->boolean('count_required')->default(false), $t->string('count_status', 20)->nullable(), $t->json('receive_payload')->nullable(), $t->json('counted_variants')->nullable(),
        $t->unsignedInteger('counted_quantity')->nullable(), $t->timestamp('counted_at')->nullable(), $t->unsignedBigInteger('counted_by')->nullable(),
        $t->string('count_ip', 45)->nullable(), $t->string('received_on_behalf_reason', 500)->nullable(), $t->timestamps()]);
    Schema::create('accounts_payable', fn ($t) => [$t->id(), $t->string('payee_type', 20), $t->unsignedBigInteger('supplier_id')->nullable(), $t->unsignedBigInteger('agency_id')->nullable(),
        $t->string('payee_name')->nullable(), $t->string('source_type', 30)->nullable(), $t->unsignedBigInteger('source_id')->nullable(), $t->string('description'),
        $t->string('currency', 5), $t->decimal('amount', 14, 2), $t->decimal('rate', 14, 4)->default(1), $t->decimal('amount_usd', 14, 2), $t->decimal('paid_amount', 14, 2)->default(0),
        $t->decimal('paid_usd', 14, 2)->default(0), $t->date('issued_at'), $t->date('due_date')->nullable(), $t->string('terms', 500)->nullable(),
        $t->timestamp('voided_at')->nullable(), $t->string('void_reason', 500)->nullable(), $t->unsignedBigInteger('created_by')->nullable(), $t->timestamps()]);
    Schema::create('payable_payments', fn ($t) => [$t->id(), $t->unsignedBigInteger('account_payable_id'), $t->decimal('amount', 14, 2), $t->string('currency', 5),
        $t->decimal('rate', 14, 4)->default(1), $t->decimal('amount_usd', 14, 2), $t->decimal('applied_amount', 14, 2), $t->date('paid_at'),
        $t->unsignedBigInteger('financial_account_id')->nullable(), $t->unsignedBigInteger('cash_movement_id')->nullable(), $t->string('receipt_path')->nullable(),
        $t->string('notes', 500)->nullable(), $t->timestamp('voided_at')->nullable(), $t->unsignedBigInteger('voided_by')->nullable(), $t->string('void_reason', 500)->nullable(),
        $t->unsignedBigInteger('created_by')->nullable(), $t->timestamps()]);
    // Los gastos (con el historial de Finanzas), las cuentas de la caja y su libro, los lotes y los viajes: sus migraciones de verdad
    (require database_path('migrations/2026_10_13_100000_create_expenses_tables.php'))->up();
    (require database_path('migrations/2026_10_13_150000_create_inventory_lots_tables.php'))->up();
    Schema::table('inventory_lots', fn ($t) => $t->unsignedBigInteger('purchase_id')->nullable());
    (require database_path('migrations/2026_10_14_120000_create_inventory_transfer_trips.php'))->up();
    (require database_path('migrations/2026_10_14_170000_create_cash_ledger_tables.php'))->up();
    Schema::table('expenses', function ($t) {
        $t->unsignedBigInteger('cash_movement_id')->nullable();
        $t->unsignedBigInteger('financial_account_id')->nullable();
    });
    Schema::table('inventory_transfer_trips', fn ($t) => $t->unsignedBigInteger('financial_account_id')->nullable());
    // lo nuevo
    (require database_path('migrations/2026_12_16_120100_add_landed_costs_and_supplier_measures.php'))->up();

    foreach (['Nuevo', 'Sin Stock', 'Entregado'] as $i => $name) {
        DB::table('statuses')->insert(['id' => $i + 1, 'description' => $name]);
    }
    DB::table('roles')->insert(['id' => 1, 'description' => 'Admin']);
    DB::table('users')->insert(['id' => 1, 'names' => 'Dueño', 'email' => 'a@x', 'role_id' => 1]);
    DB::table('warehouse_types')->insert([['id' => 1, 'code' => 'MAIN'], ['id' => 3, 'code' => 'TRANSIT']]);
    DB::table('warehouses')->insert([
        ['id' => 1, 'warehouse_type_id' => 1, 'code' => 'MAIN-001', 'name' => 'Almacén Principal', 'is_main' => true, 'city_id' => 1],
        ['id' => 2, 'warehouse_type_id' => 1, 'code' => 'VAL-001', 'name' => 'Almacén Valencia', 'is_main' => false, 'city_id' => 2],
        ['id' => 9, 'warehouse_type_id' => 3, 'code' => Warehouse::TRANSIT_CODE, 'name' => 'En tránsito', 'is_main' => false, 'city_id' => null],
    ]);
    (new ReflectionProperty(Warehouse::class, 'transitId'))->setValue(null, null);
    DB::table('cities')->insert([['id' => 1, 'name' => 'Distrito Capital'], ['id' => 2, 'name' => 'Carabobo']]);
    DB::table('products')->insert(['id' => 60, 'title' => 'Comprimax']);
    DB::table('suppliers')->insert(['id' => 1, 'name' => 'Importadora Lara']);
    // Los viajes de estas pruebas, sin desgaste del vehículo (su migración lo deja en 5 %): así la cuenta es la del viaje
    Setting::set(TransferTrips::SETTING_WEAR_VALUE, 0);
    // El libro de lotes empieza aquí (sin nada del corte)
    Setting::set(LotLedger::CUTOFF_KEY, 0);
    Setting::set(LotLedger::LAST_KEY, 0);
    $this->usd = FinancialAccount::forceCreate(['name' => 'Zelle', 'kind' => 'bank', 'currency' => 'USD', 'opening_balance' => 0, 'opening_date' => '2026-10-14', 'is_active' => true])->id;
    $this->ves = FinancialAccount::forceCreate(['name' => 'Banesco', 'kind' => 'bank', 'currency' => 'VES', 'opening_balance' => 0, 'opening_date' => '2026-10-14', 'is_active' => true])->id;
    $this->withoutMiddleware(EnforceAgencyChatGate::class);
    Sanctum::actingAs(User::find(1));
});

afterEach(fn () => Carbon::setTestNow());

/** «Entrada» de 100 Comprimax a $500, a crédito, con lo que se le sume (los costos de traerla). */
function ctCompra(array $x = []): InventoryPurchase
{
    return app(InventoryPurchases::class)->create($x + ['supplier_id' => 1, 'product_id' => 60, 'warehouse_id' => 1, 'quantity' => 100,
        'total_amount' => 500, 'currency' => 'USD', 'payment_type' => 'credit', 'due_date' => '2026-12-30']);
}

/** Los costos de traerla, en dólares, desde la cuenta Zelle. */
function ctTraerla(float $amount, int $account): array
{
    return ['landed_amount' => $amount, 'landed_currency' => 'USD', 'landed_account_id' => $account, 'landed_note' => 'Flete Valencia–Caracas'];
}

/** La logística por unidad de las capas de esta compra (las que nacieron de ella), de la primera a la última. */
function ctCapas(): array
{
    return InventoryLotLayer::orderBy('id')->get()->map(fn ($l) => [(int) $l->warehouse_id, $l->state, (int) $l->quantity, round((float) $l->landed_cost_per_unit, 4)])->all();
}

it('una compra con costos de traerla: su costo y su deuda no cambian, el gasto sale de la caja y la logística de cada unidad sube', function () {
    $p = ctCompra(ctTraerla(50, $this->usd));

    expect([(float) $p->unit_cost_usd, (float) $p->landed_usd, (float) $p->landed_unit_usd, $p->landed_account_id])->toBe([5.0, 50.0, 0.5, $this->usd])
        ->and((float) AccountPayable::where('source_id', $p->id)->value('amount'))->toBe(500.0)
        ->and(InventoryPurchases::receivedMessage($p, 'registrada'))->toBe('Compra registrada: 100 unidades a $5,00 cada una, más $0,50 de traerla. La deuda queda en Finanzas › Proveedores.');
    $e = Expense::where('inventory_purchase_id', $p->id)->first();
    expect($e)->not->toBeNull()
        ->and([$e->amount_usd, $e->currency, $e->financial_account_id, $e->expense_date->toDateString(), $e->category->name])
        ->toBe([50.0, 'USD', $this->usd, '2026-12-14', 'Costos de traer compras'])
        ->and($e->concept)->toBe("Costos de traer la compra #{$p->id}: 100 × Comprimax")
        // sale de la caja: −$50 en Zelle, el día de la compra
        ->and(DB::table('financial_transactions')->where('source_type', 'expense')->where('source_id', $e->id)->whereNull('voided_at')->get(['financial_account_id', 'amount'])
            ->map(fn ($r) => [(int) $r->financial_account_id, (float) $r->amount])->all())->toBe([[$this->usd, -50.0]]);

    // el libro de lotes: el lote vale lo de la compra y su capa lleva los costos de traerla
    app(LotLedger::class)->process(0);
    expect((float) DB::table('inventory_lots')->value('unit_cost_usd'))->toBe(5.0)->and(ctCapas())->toBe([[1, 'available', 100, 0.5]]);

    // un pedido que entrega 2: su costo y su logística
    DB::table('orders')->insert(['id' => 7, 'name' => '#7', 'status_id' => 3]);
    DB::table('inventory_movements')->insert(['product_id' => 60, 'from_warehouse_id' => 1, 'quantity' => 2, 'movement_type' => 'out',
        'reference_type' => OrderStock::REFERENCE, 'reference_id' => 7, 'created_at' => now(), 'updated_at' => now()]);
    app(LotLedger::class)->process(0);
    $held = (new ReflectionMethod(OrderEconomics::class, 'heldUnits'))->invoke(app(OrderEconomics::class), [7])->get(7)->first();
    expect([(float) $held->units, (float) $held->unit_cost * $held->units, round((float) $held->landed * $held->units, 2)])->toBe([2.0, 10.0, 1.0]);
});

it('en bolívares, con su tasa: 2.000 Bs a 40 son $50', function () {
    $p = ctCompra(['landed_amount' => 2000, 'landed_currency' => 'VES', 'landed_rate' => 40, 'landed_account_id' => $this->ves]);

    expect([(float) $p->landed_amount, $p->landed_currency, (float) $p->landed_rate, (float) $p->landed_usd, (float) $p->landed_unit_usd])->toBe([2000.0, 'VES', 40.0, 50.0, 0.5])
        ->and(Expense::where('inventory_purchase_id', $p->id)->first(['amount', 'currency', 'amount_usd'])->only(['amount', 'currency', 'amount_usd']))
        ->toBe(['amount' => 2000.0, 'currency' => 'VES', 'amount_usd' => 50.0]);
});

it('con monto, la cuenta es obligatoria y en bolívares la tasa también; sin costos de traerla no nace ningún gasto', function () {
    $error = fn (array $x) => (function () use ($x) {
        try {
            ctCompra($x);
        } catch (ValidationException $e) {
            return $e->errors();
        }

        return [];
    })();
    expect($error(['landed_amount' => 50, 'landed_currency' => 'USD']))->toBe(['landed_account_id' => ['Elige de qué cuenta pagaste los costos de traerla.']])
        ->and($error(['landed_amount' => 2000, 'landed_currency' => 'VES', 'landed_account_id' => $this->ves]))->toBe(['landed_rate' => ['En bolívares, escribe la tasa de los costos de traerla.']])
        ->and($error(['landed_amount' => 50, 'landed_account_id' => $this->usd]))->toBe(['landed_currency' => ['Elige la moneda de los costos de traerla.']])
        // la cuenta tiene que ser de esa moneda
        ->and(array_keys($error(['landed_amount' => 50, 'landed_currency' => 'USD', 'landed_account_id' => $this->ves])))->toBe(['landed_account_id'])
        ->and(InventoryPurchase::count())->toBe(0);

    // por la pantalla («Entrada» con compra), lo mismo
    $this->postJson('/api/inventory-movements/in', ['product_id' => 60, 'to_warehouse_id' => 1, 'quantity' => 10, 'purchase' => ['supplier_id' => 1,
        'total_amount' => 50, 'currency' => 'USD', 'payment_type' => 'credit', 'due_date' => '2026-12-30', 'landed_amount' => 5, 'landed_currency' => 'USD']])
        ->assertStatus(422)->assertJsonPath('errors.landed_account_id.0', 'Elige de qué cuenta pagaste los costos de traerla.');
    $this->postJson('/api/inventory-movements/in', ['product_id' => 60, 'to_warehouse_id' => 1, 'quantity' => 10, 'purchase' => ['supplier_id' => 1,
        'total_amount' => 50, 'currency' => 'USD', 'payment_type' => 'credit', 'due_date' => '2026-12-30', 'landed_amount' => -5]])
        ->assertStatus(422);

    $plain = ctCompra();
    expect([(float) $plain->landed_usd, (float) $plain->landed_unit_usd, $plain->landed_account_id])->toBe([0.0, 0.0, null])
        ->and(Expense::count())->toBe(0);
});

it('en los gastos del período no suman: van aparte, en «Costos de traer compras»', function () {
    ctCompra(ctTraerla(50, $this->usd));
    $period = app(ExpenseLedger::class)->forRange(today(), today());

    expect($period['total'])->toBe(0.0)->and($period['purchase_costs'])->toBe(50.0)->and($period['items'])->toBe([]);
    $r = $this->getJson('/api/finance/expenses?from=2026-12-14&to=2026-12-14')->assertOk();
    expect($r->json('summary.total'))->toEqual(0)->and($r->json('summary.purchase_costs'))->toEqual(50)
        ->and($r->json('expenses.0.inventory_purchase_id'))->toBe(InventoryPurchase::value('id'));
});

it('un viaje de traslado suma lo suyo y, al rehacer la logística o anular el viaje, los costos de traerla se quedan', function () {
    ctCompra(ctTraerla(50, $this->usd));
    app(LotLedger::class)->process(0);
    $move = DB::table('inventory_movements')->insertGetId(['product_id' => 60, 'from_warehouse_id' => 1, 'to_warehouse_id' => 2, 'quantity' => 100,
        'movement_type' => 'transfer', 'reference_type' => 'Manual', 'created_at' => now(), 'updated_at' => now()]);
    $trip = app(TransferTrips::class)->create(['trip_date' => '2026-12-14', 'currency' => 'USD', 'labor' => 25, 'movement_ids' => [$move]]);
    app(LotLedger::class)->process(0);

    expect(ctCapas())->toBe([[1, 'available', 0, 0.5], [2, 'available', 100, 0.75]]);
    app(LotLedger::class)->recomputeLanded();
    expect(ctCapas())->toBe([[1, 'available', 0, 0.5], [2, 'available', 100, 0.75]]);
    app(TransferTrips::class)->void($trip, 'Era de otro mes');
    expect(ctCapas())->toBe([[1, 'available', 0, 0.5], [2, 'available', 100, 0.5]]);
});

it('«Corregir costo» cambia los costos de traerla: sus capas, su gasto y los pedidos; en 0, el gasto se anula y la caja lo devuelve', function () {
    $p = ctCompra(ctTraerla(50, $this->usd));
    app(LotLedger::class)->process(0);
    DB::table('orders')->insert(['id' => 7, 'name' => '#7', 'status_id' => 3]);
    DB::table('inventory_movements')->insert(['product_id' => 60, 'from_warehouse_id' => 1, 'quantity' => 2, 'movement_type' => 'out',
        'reference_type' => OrderStock::REFERENCE, 'reference_id' => 7, 'created_at' => now(), 'updated_at' => now()]);
    app(LotLedger::class)->process(0);
    DB::table('order_financials')->where('order_id', 7)->update(['stale_at' => null]); // ya recalculado

    $this->postJson("/api/finance/purchases/{$p->id}/correct", ['total_amount' => 500, 'currency' => 'USD', 'reason' => 'El flete fue de $80',
        'landed_amount' => 80, 'landed_currency' => 'USD', 'landed_account_id' => $this->usd])
        ->assertOk()->assertJsonPath('message', 'Compra corregida: $5,00 por unidad, más $0,80 de traerla. Las órdenes que vendieron esas unidades se recalculan en un minuto.');
    $e = Expense::where('inventory_purchase_id', $p->id)->first();
    expect((float) $p->fresh()->landed_unit_usd)->toBe(0.8)->and(ctCapas())->toBe([[1, 'available', 98, 0.8]])
        ->and([$e->amount_usd, $e->voided_at])->toBe([80.0, null])
        ->and(Expense::count())->toBe(1)
        ->and(DB::table('order_financials')->where('order_id', 7)->value('stale_at'))->not->toBeNull()
        ->and(DB::table('financial_transactions')->where('source_type', 'expense')->whereNull('voided_at')->pluck('amount')->map(fn ($v) => (float) $v)->all())->toBe([-80.0]);

    // sin la clave (un panel de antes): los costos de traerla se quedan como estaban
    $this->postJson("/api/finance/purchases/{$p->id}/correct", ['total_amount' => 520, 'currency' => 'USD', 'reason' => 'Faltaba el IVA'])->assertOk();
    expect((float) $p->fresh()->landed_usd)->toBe(80.0)->and((float) $p->fresh()->unit_cost_usd)->toBe(5.2);

    $this->postJson("/api/finance/purchases/{$p->id}/correct", ['total_amount' => 520, 'currency' => 'USD', 'reason' => 'No hubo flete', 'landed_amount' => 0])->assertOk();
    $e->refresh();
    expect((float) $p->fresh()->landed_usd)->toBe(0.0)->and(ctCapas())->toBe([[1, 'available', 98, 0.0]])
        ->and($e->voided_at)->not->toBeNull()->and($e->void_reason)->toBe('Se quitaron los costos de traerla: No hubo flete')
        ->and(DB::table('financial_transactions')->where('source_type', 'expense')->whereNull('voided_at')->count())->toBe(0)
        ->and(app(ExpenseLedger::class)->forRange(today(), today())['purchase_costs'])->toBe(0.0);
});

it('su gasto no se corrige ni se anula en «Gastos»: se corrige en la compra', function () {
    $p = ctCompra(ctTraerla(50, $this->usd));
    $id = Expense::where('inventory_purchase_id', $p->id)->value('id');

    $this->postJson("/api/finance/expenses/{$id}", ['concept' => 'Otra cosa', 'reason' => 'x'])->assertStatus(422)
        ->assertJsonPath('message', 'Es el costo de traer una compra: se corrige en la compra (Finanzas › Proveedores › «Corregir costo»).');
    $this->postJson("/api/finance/expenses/{$id}/void", ['reason' => 'x'])->assertStatus(422)
        ->assertJsonPath('message', 'Es el costo de traer una compra: se corrige en la compra (Finanzas › Proveedores › «Corregir costo»).');
    expect(Expense::find($id)->voided_at)->toBeNull();
});

it('una compra por recibir guarda lo esperado en dólares; al recibirla queda el día en que llegó y sus costos de traerla', function () {
    $purchases = app(InventoryPurchases::class);
    $usd = $purchases->createPending(['supplier_id' => 1, 'product_id' => 60, 'warehouse_id' => 1, 'quantity' => 100, 'total_amount' => 500, 'currency' => 'USD',
        'expected_at' => '2026-12-18']);
    $ves = $purchases->createPending(['supplier_id' => 1, 'product_id' => 60, 'warehouse_id' => 1, 'quantity' => 100, 'total_amount' => 4000, 'currency' => 'VES',
        'rate' => 40, 'expected_at' => '2026-12-18']);
    expect([(float) $usd->expected_total_usd, (float) $ves->expected_total_usd, $usd->arrived_at])->toBe([500.0, 100.0, null]);

    Carbon::setTestNow('2026-12-19 11:00:00');
    $this->postJson("/api/finance/purchases/{$usd->id}/receive", ['quantity' => 100, 'total_amount' => 520, 'currency' => 'USD', 'payment_type' => 'credit',
        'due_date' => '2026-12-30', 'landed_amount' => 30, 'landed_currency' => 'USD', 'landed_account_id' => $this->usd])->assertOk();
    $got = $usd->fresh();
    expect([$got->status, $got->arrived_at?->toDateString(), (float) $got->landed_unit_usd, (float) $got->expected_total_usd])->toBe(['received', '2026-12-19', 0.3, 500.0])
        ->and(Expense::where('inventory_purchase_id', $usd->id)->first()->expense_date->toDateString())->toBe('2026-12-19');

    // sin cuenta: no se recibe
    $this->postJson("/api/finance/purchases/{$ves->id}/receive", ['quantity' => 100, 'total_amount' => 4000, 'currency' => 'VES', 'rate' => 40, 'payment_type' => 'credit',
        'due_date' => '2026-12-30', 'landed_amount' => 10, 'landed_currency' => 'USD'])->assertStatus(422)->assertJsonValidationErrors('landed_account_id');
    expect($ves->fresh()->status)->toBe('pending')->and($ves->fresh()->arrived_at)->toBeNull();
});

it('rehacer el libro de lotes (finance:lots --replay) conserva los costos de traerla de la compra y lo del viaje', function () {
    ctCompra(ctTraerla(50, $this->usd));
    app(LotLedger::class)->process(0);
    $move = DB::table('inventory_movements')->insertGetId(['product_id' => 60, 'from_warehouse_id' => 1, 'to_warehouse_id' => 2, 'quantity' => 40,
        'movement_type' => 'transfer', 'reference_type' => 'Manual', 'created_at' => now(), 'updated_at' => now()]);
    app(TransferTrips::class)->create(['trip_date' => '2026-12-14', 'currency' => 'USD', 'labor' => 10, 'movement_ids' => [$move]]);
    app(LotLedger::class)->process(0);
    expect(ctCapas())->toBe([[1, 'available', 60, 0.5], [2, 'available', 40, 0.75]]);

    app(LotLedger::class)->replay();
    expect(ctCapas())->toBe([[1, 'available', 60, 0.5], [2, 'available', 40, 0.75]]);
});

it('la merma de una pieza de esa compra vale su costo más sus costos de traerla', function () {
    ctCompra(ctTraerla(50, $this->usd));
    DB::table('inventory_movements')->insert([
        ['product_id' => 60, 'from_warehouse_id' => null, 'to_warehouse_id' => 1, 'quantity' => 1, 'movement_type' => 'adjustment',
            'reference_type' => DefectiveStockController::INTAKE_REFERENCE, 'reference_id' => null, 'created_at' => now(), 'updated_at' => now()],
        ['product_id' => 60, 'from_warehouse_id' => 1, 'to_warehouse_id' => null, 'quantity' => 1, 'movement_type' => 'out',
            'reference_type' => DefectiveStockController::REFERENCE, 'reference_id' => null, 'created_at' => now(), 'updated_at' => now()],
    ]);
    app(LotLedger::class)->process(0);

    expect(app(Shrinkage::class)->forRange(today(), today())['total'])->toBe(5.5);
});

it('Finanzas › «Proveedores»: la línea de «Cómo cumple» en la lista y la ficha entera al abrir el proveedor', function () {
    $purchases = app(InventoryPurchases::class);
    Carbon::setTestNow('2026-12-01 10:00:00');
    $a = $purchases->createPending(['supplier_id' => 1, 'product_id' => 60, 'warehouse_id' => 1, 'quantity' => 100, 'total_amount' => 500, 'currency' => 'USD',
        'expected_at' => '2026-12-05']);
    $purchases->createPending(['supplier_id' => 1, 'product_id' => 60, 'warehouse_id' => 1, 'quantity' => 30, 'total_amount' => 150, 'currency' => 'USD',
        'expected_at' => '2026-12-08']);
    Carbon::setTestNow('2026-12-07 10:00:00'); // llegó 2 días tarde, 90 de 100, por $468 (esperaba $450 por 90)
    $purchases->receive($a, ['quantity' => 90, 'total_amount' => 468, 'currency' => 'USD', 'payment_type' => 'credit', 'due_date' => '2026-12-30']);
    Carbon::setTestNow('2026-12-14 10:00:00');
    ctCompra(); // registrada al llegar: no se mide

    $row = collect($this->getJson('/api/finance/suppliers')->assertOk()->json('suppliers'))->firstWhere('id', 1);
    expect($row['score'])->toBe(['line' => 'Llega completo 90 % · atraso 2 días · precio +4 %', 'measured' => 1]);
    $score = $this->getJson('/api/finance/suppliers/1')->assertOk()->json('score');
    expect($score)->toMatchArray(['measured' => 1, 'complete_pct' => 90, 'short' => 1, 'late' => 1, 'late_avg_days' => 2, 'price_usd' => 18, 'price_pct' => 4,
        'unmeasured' => 1, 'overdue' => [['product' => 'Comprimax', 'expected_at' => '2026-12-08', 'days' => 6]]]);

    // un proveedor sin compras para medir: sin línea
    DB::table('suppliers')->insert(['id' => 2, 'name' => 'Nuevo']);
    expect(collect($this->getJson('/api/finance/suppliers')->json('suppliers'))->firstWhere('id', 2)['score'])->toBe(['line' => null, 'measured' => 0]);
});

it('la migración rellena lo de antes: lo esperado en USD y el día en que llegó, solo de lo que se anotó «por recibir»', function () {
    $row = fn (array $x) => DB::table('inventory_purchases')->insertGetId($x + ['supplier_id' => 1, 'product_id' => 60, 'warehouse_id' => 1, 'quantity' => 10,
        'total_amount' => 50, 'currency' => 'USD', 'rate' => 1, 'total_usd' => 50, 'unit_cost_usd' => 5, 'purchased_at' => '2026-11-01 10:00:00',
        'expected_quantity' => 10, 'expected_total_amount' => 50, 'expected_at' => '2026-11-05']);
    $direct = $row(['status' => 'received', 'received_at' => '2026-11-06 09:00:00']);                                      // recibida a mano
    $ves = $row(['status' => 'received', 'received_at' => '2026-11-06 09:00:00', 'currency' => 'VES', 'expected_total_amount' => 2000]); // en Bs, sin historial
    $tapped = $row(['status' => 'received', 'received_at' => '2026-11-09 09:00:00', 'count_required' => true, 'count_status' => 'counted']); // la contó una agencia
    $born = $row(['status' => 'received', 'received_at' => '2026-11-03 09:00:00', 'count_required' => true, 'count_status' => 'counted']);   // registrada al llegar a una agencia
    $pending = $row(['status' => 'pending']);
    $sinEsperado = $row(['status' => 'received', 'received_at' => '2026-11-06 09:00:00', 'expected_at' => null, 'expected_quantity' => null, 'expected_total_amount' => null]);
    DB::table('financial_audit_logs')->insert([
        ['action' => 'inventory_purchase_ordered', 'subject_type' => 'inventory_purchase', 'subject_id' => $direct, 'after' => json_encode(['total_usd' => 48.5]), 'created_at' => now()],
        ['action' => 'inventory_purchase_ordered', 'subject_type' => 'inventory_purchase', 'subject_id' => $born, 'after' => json_encode(['total_usd' => 50]), 'created_at' => now()],
    ]);
    DB::table('inventory_audit_logs')->insert([
        ['action' => 'purchase_awaiting_count', 'entity_type' => 'inventory_purchase', 'entity_id' => $tapped, 'before' => json_encode(['status' => 'pending']), 'created_at' => '2026-11-06 08:00:00'],
        ['action' => 'purchase_awaiting_count', 'entity_type' => 'inventory_purchase', 'entity_id' => $born, 'before' => null, 'created_at' => '2026-11-01 10:00:00'],
    ]);
    (require database_path('migrations/2026_12_16_120100_add_landed_costs_and_supplier_measures.php'))->up(); // otra vez: no rompe nada

    $got = fn (int $id) => (array) DB::table('inventory_purchases')->where('id', $id)->first(['expected_total_usd', 'arrived_at']);
    expect($got($direct))->toEqual(['expected_total_usd' => 48.5, 'arrived_at' => '2026-11-06 09:00:00'])
        ->and($got($ves))->toEqual(['expected_total_usd' => null, 'arrived_at' => '2026-11-06 09:00:00'])
        ->and($got($tapped))->toEqual(['expected_total_usd' => 50, 'arrived_at' => '2026-11-06 08:00:00'])
        ->and($got($born))->toEqual(['expected_total_usd' => null, 'arrived_at' => null])
        ->and($got($pending))->toEqual(['expected_total_usd' => 50, 'arrived_at' => null])
        ->and($got($sinEsperado))->toEqual(['expected_total_usd' => null, 'arrived_at' => null])
        ->and((float) DB::table('inventory_purchases')->where('id', $direct)->value('landed_usd'))->toBe(0.0);
});

// Revisión (16/12/2026): una compra que va a una agencia que cuenta guarda los costos de traerla en su factura al tocar «Recibir»
// (receive_payload) y los usa cuando la agencia la cuenta. Si después el dueño la recibe por la agencia (o alguien toca
// «Recibir» otra vez sin ellos: la API o el asistente), no se pierden.
describe('los costos de traerla de una compra que cuenta una agencia', function () {
    beforeEach(function () {
        // PYP: una agencia que cuenta y firma lo que le llega (con el punto cero)
        DB::table('roles')->insert(['id' => 4, 'description' => 'Agencia']);
        DB::table('users')->insert(['id' => 4, 'names' => 'PYP', 'email' => 'p@x', 'role_id' => 4]);
        DB::table('warehouses')->insert(['id' => 3, 'warehouse_type_id' => 1, 'code' => 'AG-PYP', 'name' => 'Bodega Agencia: PYP', 'is_main' => false, 'user_id' => 4, 'city_id' => 1]);
        Setting::set(PuntoCero::SETTING, now()->subDay()->format('Y-m-d H:i:s'));
        $this->compra = app(InventoryPurchases::class)->createPending(['supplier_id' => 1, 'product_id' => 60, 'warehouse_id' => 3, 'quantity' => 100,
            'total_amount' => 500, 'currency' => 'USD', 'expected_at' => '2026-12-15']);
        $this->factura = ['quantity' => 100, 'total_amount' => 500, 'currency' => 'USD', 'payment_type' => 'credit', 'due_date' => '2026-12-30'];
        // el dueño toca «Recibir» con $50 de flete: queda esperando que PYP la cuente, con los costos de traerla en su factura
        $this->postJson("/api/finance/purchases/{$this->compra->id}/receive", $this->factura + ctTraerla(50, $this->usd))->assertOk();
    });

    it('esperan en la factura (nada sale de la caja todavía) y la pantalla los ve para prellenar «Recibir por la agencia»', function () {
        $p = $this->compra->fresh();
        expect([$p->status, $p->count_status, (float) $p->landed_usd, Expense::count()])->toBe(['pending', 'awaiting', 0.0, 0])
            ->and(collect($this->getJson('/api/finance/purchases?status=pending')->assertOk()->json('purchases'))->firstWhere('id', $p->id)['receive_landed'])
            ->toEqual(['amount' => 50, 'currency' => 'USD', 'rate' => null, 'account_id' => $this->usd, 'note' => 'Flete Valencia–Caracas']);
        // una que no espera a ninguna agencia no trae nada
        $otra = app(InventoryPurchases::class)->createPending(['supplier_id' => 1, 'product_id' => 60, 'warehouse_id' => 1, 'quantity' => 5,
            'total_amount' => 25, 'currency' => 'USD', 'expected_at' => '2026-12-15']);
        expect(collect($this->getJson('/api/finance/purchases?status=pending')->json('purchases'))->firstWhere('id', $otra->id)['receive_landed'])->toBeNull();
    });

    it('el dueño la recibe por la agencia sin mandar el campo (un panel de antes): entran con ella, su gasto sale de la caja', function () {
        $this->postJson("/api/finance/purchases/{$this->compra->id}/receive", $this->factura + ['on_behalf_reason' => 'PYP cerró hoy'])->assertOk();

        $p = $this->compra->fresh();
        expect([$p->status, (float) $p->landed_usd, (float) $p->landed_unit_usd, $p->landed_account_id, $p->landed_note])
            ->toBe(['received', 50.0, 0.5, $this->usd, 'Flete Valencia–Caracas'])
            ->and((float) AccountPayable::where('source_id', $p->id)->value('amount'))->toBe(500.0);
        $e = Expense::where('inventory_purchase_id', $p->id)->first();
        expect($e)->not->toBeNull()
            ->and(DB::table('financial_transactions')->where('source_type', 'expense')->where('source_id', $e->id)->whereNull('voided_at')->pluck('amount')
                ->map(fn ($v) => (float) $v)->all())->toBe([-50.0]);
    });

    it('tocar «Recibir» otra vez sin ellos (la API o el asistente) no los borra de la factura; cuando la agencia la cuenta, entran', function () {
        app(InventoryPurchases::class)->receive($this->compra->fresh(), $this->factura);
        expect($this->compra->fresh()->receive_payload)->toMatchArray(ctTraerla(50, $this->usd));

        $this->postJson("/api/finance/purchases/{$this->compra->id}/receive", $this->factura + ['on_behalf_reason' => 'PYP cerró hoy'])->assertOk();
        expect((float) $this->compra->fresh()->landed_usd)->toBe(50.0)->and(Expense::count())->toBe(1);
    });

    it('una registrada al llegar a la agencia con sus costos de traerla: el dueño la recibe por ella y entran igual', function () {
        $p = ctCompra(['warehouse_id' => 3] + ctTraerla(50, $this->usd));
        expect([$p->status, $p->count_status, (float) $p->landed_usd])->toBe(['pending', 'awaiting', 0.0]);

        $this->postJson("/api/finance/purchases/{$p->id}/receive", $this->factura + ['on_behalf_reason' => 'PYP cerró hoy'])->assertOk();
        expect([$p->fresh()->status, (float) $p->fresh()->landed_usd, $p->fresh()->arrived_at])->toBe(['received', 50.0, null])
            ->and(Expense::where('inventory_purchase_id', $p->id)->count())->toBe(1);
    });

    it('si el dueño los borra al recibirla (manda 0), no entran ni sale nada de la caja; con otros, mandan los nuevos', function () {
        $this->postJson("/api/finance/purchases/{$this->compra->id}/receive", $this->factura + ['on_behalf_reason' => 'PYP cerró hoy', 'landed_amount' => 0])->assertOk();
        expect([(float) $this->compra->fresh()->landed_usd, Expense::count()])->toBe([0.0, 0]);

        $otra = app(InventoryPurchases::class)->createPending(['supplier_id' => 1, 'product_id' => 60, 'warehouse_id' => 3, 'quantity' => 100,
            'total_amount' => 500, 'currency' => 'USD', 'expected_at' => '2026-12-15']);
        $this->postJson("/api/finance/purchases/{$otra->id}/receive", $this->factura + ctTraerla(50, $this->usd))->assertOk();
        $this->postJson("/api/finance/purchases/{$otra->id}/receive", $this->factura + ['on_behalf_reason' => 'PYP cerró hoy', 'landed_amount' => 80,
            'landed_currency' => 'USD', 'landed_account_id' => $this->usd])->assertOk();
        expect([(float) $otra->fresh()->landed_usd, $otra->fresh()->landed_note])->toBe([80.0, null]);
    });
});
