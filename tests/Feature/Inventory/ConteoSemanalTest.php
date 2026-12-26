<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\CustodyCase;
use App\Models\Order;
use App\Models\Setting;
use App\Models\StockCount;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\InventoryTransfers;
use App\Services\Inventory\LedgerCheck;
use App\Services\Inventory\OrderStock;
use App\Services\Inventory\PuntoCero;
use App\Services\Inventory\Receipts;
use App\Services\Inventory\StockCounts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

// .205 (dueño, 05/12/2026: "que cuenten todos los sábados al finalizar la jornada"; "tomar el inventario actual como casi
// cierto, hasta que yo lo valide 100% y coloque que es cierto el stock de cada producto, ya sea porque la agencia me lo pasa o
// porque quedaron en cero y yo meto nuevo stock"): el conteo firmado y el stock cierto.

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
    Setting::set(PuntoCero::SETTING, now()->subDays(3)->format('Y-m-d H:i:s'));
    $this->withoutMiddleware(EnforceAgencyChatGate::class);
    Sanctum::actingAs(User::find(1));
});

afterEach(fn () => Carbon::setTestNow());

/** El conteo de la semana de PYP, ya abierto. */
function csAbrir(): StockCount
{
    app(StockCounts::class)->tick();

    return StockCount::where('warehouse_id', 2)->firstOrFail();
}

/** Lo que cuenta la agencia: [producto, talla, piezas]. */
function csConteo(array $filas): array
{
    return array_map(fn ($f) => ['product_id' => $f[0], 'variant_id' => $f[1], 'quantity' => $f[2]], $filas);
}

/** [total, en revisión] de PYP: el producto o una talla. */
function csStock(int $p, ?int $v = null, int $w = 2): array
{
    $row = $v ? DB::table('inventory_variants')->where('warehouse_id', $w)->where('variant_id', $v)->first()
        : DB::table('inventories')->where('warehouse_id', $w)->where('product_id', $p)->first();

    return [(int) ($row->quantity ?? 0), (int) ($row->defective_stock ?? 0)];
}

function csCierto(int $p, int $w = 2): ?string
{
    return DB::table('inventories')->where('warehouse_id', $w)->where('product_id', $p)->value('verified_source');
}

function csLibroCuadra(): bool
{
    return !array_filter(app(LedgerCheck::class)->findings(), fn ($f) => str_starts_with($f['key'], 'ledger|'));
}

/** Un pedido de PYP de Solo Brillo que pasa por estos estados (aparta su pieza). */
function csPedido(int $id, array $estados): void
{
    $st = DB::table('statuses')->pluck('id', 'description');
    DB::table('orders')->insert(['id' => $id, 'name' => "#{$id}", 'status_id' => $st['Nuevo'], 'agency_id' => 4]);
    DB::table('order_products')->insert(['order_id' => $id, 'product_id' => 50, 'quantity' => 1]);
    foreach ($estados as $estado) {
        DB::table('orders')->where('id', $id)->update(['status_id' => $st[$estado]]);
        DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $id, 'to_status_id' => $st[$estado], 'created_at' => now(), 'updated_at' => now()]);
        app(OrderStock::class)->sync(Order::find($id));
    }
}

/** Todo lo que hay en PYP según el sistema (lo que cuadra). */
function csTodoBien(): array
{
    return csConteo([[50, null, 20], [60, 601, 5], [60, 602, 5]]);
}

describe('cuándo se abre', function () {
    it('el sábado al cierre de cada agencia, una sola vez; vence al abrir su siguiente día de trabajo', function () {
        Carbon::setTestNow('2026-12-12 18:30:00');
        expect(app(StockCounts::class)->tick()['opened'])->toBe(1);                     // Dalgo (sin horario: a las 6 p. m.); PYP todavía no
        Carbon::setTestNow('2026-12-12 19:30:00');
        expect(app(StockCounts::class)->tick()['opened'])->toBe(1)                      // PYP, a las 7 p. m.
            ->and(app(StockCounts::class)->tick()['opened'])->toBe(0);
        $c = StockCount::where('warehouse_id', 2)->firstOrFail();
        expect($c->due_at->format('Y-m-d H:i'))->toBe('2026-12-14 09:00')               // el domingo no trabaja: el lunes al abrir
            ->and(StockCount::where('warehouse_id', 3)->firstOrFail()->due_at->format('Y-m-d H:i'))->toBe('2026-12-13 08:00')
            ->and(DB::table('notifications')->where('notifiable_id', 4)->count())->toBe(1);
    });

    it('antes del punto cero no se abre nada; el sábado del punto cero tampoco (ya contaron por fuera)', function () {
        Setting::set(PuntoCero::SETTING, null);
        expect(app(StockCounts::class)->tick()['opened'])->toBe(0);
        Setting::set(PuntoCero::SETTING, '2026-12-12 21:00:00');
        Carbon::setTestNow('2026-12-12 22:00:00');
        expect(app(StockCounts::class)->tick()['opened'])->toBe(0);
        Carbon::setTestNow('2026-12-19 19:30:00');
        expect(app(StockCounts::class)->tick()['opened'])->toBe(2);
    });

    it('la agencia ve todos sus productos con todas sus tallas, sin lo que debería haber; lo de la calle no se cuenta', function () {
        csPedido(11, ['Asignar a agencia', 'Asignado a repartidor']);
        csAbrir();
        $card = app(StockCounts::class)->forAgency(4)[0];
        expect($card['label'])->toBe('Conteo de la semana')
            ->and(array_column($card['products'], 'product'))->toBe(['Comprimax', 'Solo Brillo'])     // Releev está en 0
            ->and($card['products'][0]['sizes'])->toBe([['variant_id' => 601, 'size' => 'S'], ['variant_id' => 602, 'size' => 'M']])
            ->and($card['street'])->toBe(['#11'])
            ->and(json_encode($card))->not->toContain('expected');
    });
});

describe('firmar', function () {
    it('si todo cuadra, se acepta solo y sus productos quedan ciertos', function () {
        $c = app(StockCounts::class)->submit(csAbrir(), csTodoBien(), 4, '1.1.1.1');
        expect($c->status)->toBe('accepted')
            ->and((float) $c->accuracy)->toBe(100.0)
            ->and([csCierto(50), csCierto(60)])->toBe(['count', 'count']);
    });

    it('cuenta lo apartado que sigue en la bodega y descuenta lo que no ha vuelto', function () {
        csPedido(11, ['Asignar a agencia']);                                            // en la bodega: está en el estante
        csPedido(12, ['Asignar a agencia', 'Asignado a repartidor', 'Cancelado']);     // salió y no ha vuelto: por devolver
        expect(CustodyCase::where('order_id', 12)->exists())->toBeTrue();
        $c = app(StockCounts::class)->submit(csAbrir(), csConteo([[50, null, 19], [60, 601, 5], [60, 602, 5]]), 4, null);
        expect($c->status)->toBe('accepted');
    });

    it('lo que no cuadra se cuenta otra vez (solo esas líneas) y queda el segundo número', function () {
        $c = app(StockCounts::class)->submit(csAbrir(), csConteo([[50, null, 18], [60, 601, 5], [60, 602, 4]]), 4, null);
        expect($c->status)->toBe('recount');
        $card = app(StockCounts::class)->forAgency(4)[0];
        expect(collect($card['products'])->flatMap(fn ($p) => array_column($p['sizes'], 'size'))->all())->toBe(['M', null]);
        expect(fn () => app(StockCounts::class)->submit($c, csConteo([[50, null, 19]]), 4, null))->toThrow(ValidationException::class);

        $c = app(StockCounts::class)->submit($c, csConteo([[50, null, 19], [60, 602, 5]]), 4, null);
        expect($c->status)->toBe('review');
        $line = $c->lines()->where('product_id', 50)->first();
        expect([$line->expected, $line->counted, $line->recount, $line->final, $line->diff])->toBe([20, 18, 19, 19, -1])
            ->and($c->lines()->where('variant_id', 602)->first()->diff)->toBe(0);
    });

    it('si algo entra mientras cuentan, se compara con lo que hay al firmar (no es un faltante)', function () {
        $c = app(StockCounts::class)->submit(csAbrir(), csConteo([[50, null, 23], [60, 601, 5], [60, 602, 5]]), 4, null);
        expect($c->status)->toBe('recount');                                            // contaron 3 que llegaron y no se han firmado
        $t = app(InventoryTransfers::class)->create(1, 2, [['product_id' => 50, 'quantity' => 3]]);
        app(Receipts::class)->countTransfer($t, csConteo([[50, null, 3]]), 4, null);
        expect(app(StockCounts::class)->submit($c, csConteo([[50, null, 23]]), 4, null)->status)->toBe('accepted');
    });
});

describe('aceptar', function () {
    it('provisional: la diferencia solo corrige el stock (sin faltante) y desde ahí es cierto', function () {
        $c = app(StockCounts::class)->submit(csAbrir(), csConteo([[50, null, 17], [60, 601, 6], [60, 602, 5]]), 4, null);
        $c = app(StockCounts::class)->submit($c, csConteo([[50, null, 17], [60, 601, 6]]), 4, null);
        $c = app(StockCounts::class)->accept($c, 1);
        expect($c->status)->toBe('accepted')
            ->and(csStock(50))->toBe([17, 0])
            ->and(csStock(60, 601))->toBe([6, 0])
            ->and(csStock(60))->toBe([11, 0])
            ->and(CustodyCase::count())->toBe(0)
            ->and($c->lines()->where('product_id', 50)->first()->outcome)->toBe('corrected')
            ->and(csCierto(50))->toBe('count')
            ->and(csLibroCuadra())->toBeTrue();
    });

    it('ya cierto: lo que falta es un faltante (en revisión, lo decide el dueño); lo que sobra se suma', function () {
        app(StockCounts::class)->verify(2, [50, 60], 'owner', 1);
        $c = app(StockCounts::class)->submit(csAbrir(), csConteo([[50, null, 18], [60, 601, 6], [60, 602, 5]]), 4, null);
        $c = app(StockCounts::class)->submit($c, csConteo([[50, null, 18], [60, 601, 6]]), 4, null);
        app(StockCounts::class)->accept($c, 1);

        $caso = CustodyCase::where('kind', 'count_short')->firstOrFail();
        expect([$caso->quantity, $caso->status, $caso->count_id])->toBe([2, 'missing', $c->id])
            ->and(csStock(50))->toBe([20, 2])                                            // siguen en el sistema, en revisión: no se venden
            ->and(csStock(60, 601))->toBe([6, 0])
            ->and(array_column(app(CustodyCases::class)->present($caso)['decisions'], 'key'))->toBe(['found', 'lost', 'charge', 'wait'])
            ->and(app(CustodyCases::class)->present($caso)['order'])->toBe("Conteo #{$c->id}")
            ->and(csLibroCuadra())->toBeTrue();

        expect(app(CustodyCases::class)->decide($caso, 'lost', 1)['ok'])->toBeTrue()
            ->and(csStock(50))->toBe([18, 0]);
    });

    it('«Que cuente otra vez»: el mismo conteo vuelve a la agencia con los campos vacíos', function () {
        $c = app(StockCounts::class)->submit(csAbrir(), csConteo([[50, null, 18], [60, 601, 5], [60, 602, 5]]), 4, null);
        $c = app(StockCounts::class)->submit($c, csConteo([[50, null, 18]]), 4, null);
        $c = app(StockCounts::class)->reopen($c);
        expect($c->status)->toBe('open')
            ->and($c->lines()->whereNotNull('counted')->count())->toBe(0)
            ->and(app(StockCounts::class)->forAgency(4))->toHaveCount(1);
    });
});

describe('lo que hace el dueño', function () {
    it('«Anotar el conteo por la agencia»: con su nota, y si no cuadra lo revisa', function () {
        $c = app(StockCounts::class)->ownerEntry(2, csConteo([[50, null, 19]]), 'Me lo pasó PYP por WhatsApp', 1);
        expect([$c->kind, $c->status, $c->note])->toBe(['owner', 'review', 'Me lo pasó PYP por WhatsApp'])
            ->and($c->lines()->count())->toBe(1);
        app(StockCounts::class)->accept($c, 1);
        expect(csStock(50))->toBe([19, 0])->and(csCierto(50))->toBe('count')->and(csCierto(60))->toBeNull();
    });

    it('«Pedir un conteo»: solo esos productos, y a la agencia le llega el aviso', function () {
        $c = app(StockCounts::class)->requestSpot(2, [60]);
        expect($c->kind)->toBe('spot')
            ->and(array_column(app(StockCounts::class)->forAgency(4)[0]['products'], 'product'))->toBe(['Comprimax'])
            ->and(DB::table('notifications')->where('notifiable_id', 4)->count())->toBe(1);
    });

    it('lo que quedó en 0 (nada apartado ni por volver) ya es cierto; si algo está apartado, todavía no', function () {
        DB::table('inventories')->insert(['warehouse_id' => 2, 'product_id' => 80, 'quantity' => 0]);
        DB::table('products')->insert(['id' => 80, 'title' => 'Cervimax']);
        DB::table('orders')->insert(['id' => 30, 'name' => '#30', 'status_id' => 2, 'agency_id' => 4]);
        DB::table('inventory_movements')->insert(['product_id' => 80, 'from_warehouse_id' => 2, 'quantity' => 1, 'movement_type' => 'out',
            'reference_type' => 'Order', 'reference_id' => 30, 'created_at' => now()]);
        app(StockCounts::class)->verifyEmpty();
        expect(csCierto(70))->toBe('zero')->and(csCierto(80))->toBeNull()->and(csCierto(50))->toBeNull();
    });

    it('un traslado que llega a un producto en 0 lo deja cierto desde ahí; a uno con stock, no', function () {
        DB::table('inventories')->insert(['warehouse_id' => 1, 'product_id' => 70, 'quantity' => 5]);
        DB::table('inventory_movements')->insert(['product_id' => 70, 'to_warehouse_id' => 1, 'quantity' => 5, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDay()]);
        $t = app(InventoryTransfers::class)->create(1, 2, [['product_id' => 70, 'quantity' => 2], ['product_id' => 50, 'quantity' => 2]]);
        app(Receipts::class)->countTransfer($t, csConteo([[70, null, 2], [50, null, 2]]), 4, null);
        expect(csCierto(70))->toBe('zero')
            ->and(csStock(70))->toBe([2, 0])
            ->and(csCierto(50))->toBeNull();                                            // tenía 20: sigue provisional
    });

    it('el ajuste a mano en una agencia ya no se puede: se corrige con un conteo', function () {
        $this->postJson('/api/inventory-movements/adjust', ['product_id' => 50, 'warehouse_id' => 2, 'new_quantity' => 15])
            ->assertStatus(422)->assertJsonFragment(['success' => false]);
    });
});

it('por HTTP: solo la agencia dueña firma, y tiene que marcar que contó ella', function () {
    $c = csAbrir();
    Sanctum::actingAs(User::find(5));
    $this->postJson("/api/stock-counts/{$c->id}/submit", ['counts' => csTodoBien(), 'signed' => true])->assertStatus(403);
    Sanctum::actingAs(User::find(4));
    $this->postJson("/api/stock-counts/{$c->id}/submit", ['counts' => csTodoBien()])->assertStatus(422);
    expect($this->getJson('/api/stock-counts/agency')->assertOk()->json('data.0.id'))->toBe($c->id);
    $this->postJson("/api/stock-counts/{$c->id}/submit", ['counts' => csTodoBien(), 'signed' => true])->assertOk()
        ->assertJsonFragment(['message' => 'Firmado: todo cuadró.']);
});

it('«Tu día»: los conteos por revisar, los vencidos y los faltantes por decidir', function () {
    app(StockCounts::class)->verify(2, [50], 'owner', 1);
    $c = app(StockCounts::class)->submit(csAbrir(), csConteo([[50, null, 19], [60, 601, 5], [60, 602, 5]]), 4, null);
    app(StockCounts::class)->submit($c, csConteo([[50, null, 19]]), 4, null);
    Carbon::setTestNow('2026-12-14 10:00:00');                                          // el de Dalgo venció
    app(StockCounts::class)->tick();

    $o = ReminderRules::occurrence('stock_counts', now()->toDateString(), now()->toDateString(), ['stock_counts' => app(StockCounts::class)->facts()]);
    expect($o['title'])->toBe('Conteos: 1 por revisar · 1 vencido')
        ->and(array_column($o['lines'], 'label'))->toBe(['PYP', 'Dalgo']);
});

it('la corrección de la pregunta final no cuenta como «cuadra en sus conteos» ni como último conteo (dueño, 26/12/2026)', function () {
    Schema::create('agency_weekly_closures', fn ($t) => [$t->id(), $t->unsignedBigInteger('agency_id'), $t->timestamps()]);
    foreach (['2026_12_05_235500_create_agency_charges', '2026_12_15_070820_create_shelf_checks_table', '2026_12_05_235900_create_custody_learning'] as $m) {
        (require database_path("migrations/{$m}.php"))->up();
    }
    $of = fn (string $kind, ?float $accuracy, int $ago) => StockCount::create(['warehouse_id' => 2, 'agency_id' => 4, 'kind' => $kind, 'status' => 'accepted', 'opens_at' => now(), 'due_at' => now(),
        'submitted_at' => now()->subHours($ago), 'accepted_at' => now()->subHours($ago), 'accuracy' => $accuracy]);
    $of('reset', 80, 3);
    $fix = $of('fix', null, 1);
    $overview = app(StockCounts::class)->overview();
    $row = collect($overview['agencies'])->firstWhere('agency_id', 4);
    expect($row['last']['accuracy'])->toEqual(80)->and($row['board']['accuracy'])->toBe(80)
        ->and(collect($overview['history'])->firstWhere('id', $fix->id)['kind_label'])->toBe('Corrección de la agencia al terminar su inventario');
});
