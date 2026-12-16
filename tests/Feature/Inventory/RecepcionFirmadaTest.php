<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\CustodyCase;
use App\Models\InventoryPurchase;
use App\Models\InventoryTransfer;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\Finance\InventoryPurchases;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\InventoryTransfers;
use App\Services\Inventory\LedgerCheck;
use App\Services\Inventory\PuntoCero;
use App\Services\Inventory\Receipts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

// .204 (dueño, 05/12/2026, «apruebo»): lo que llega a una agencia se cuenta y se firma. Un traslado o una compra hacia una
// agencia entra cuando la agencia lo cuenta en «Por recibir»; lo que no cuadra lo decide el dueño.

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
    Setting::set(PuntoCero::SETTING, now()->subDay()->format('Y-m-d H:i:s'));
    $this->withoutMiddleware(EnforceAgencyChatGate::class);
    Sanctum::actingAs(User::find(1));
});

afterEach(fn () => Carbon::setTestNow());

/** Un traslado del principal a PYP: 5 S y 5 M de Comprimax y 3 Solo Brillo, ya en camino. */
function rfTraslado(int $to = 2): InventoryTransfer
{
    return app(InventoryTransfers::class)->create(1, $to, [
        ['product_id' => 60, 'variant_id' => 601, 'quantity' => 5],
        ['product_id' => 60, 'variant_id' => 602, 'quantity' => 5],
        ['product_id' => 50, 'quantity' => 3],
    ]);
}

/** Lo que cuenta la agencia: [producto, talla, piezas]. */
function rfConteo(array $filas): array
{
    return array_map(fn ($f) => ['product_id' => $f[0], 'variant_id' => $f[1], 'quantity' => $f[2]], $filas);
}

/** [total, en revisión] de un almacén y producto; con talla, los de esa talla. */
function rfStock(int $w, int $p, ?int $v = null): array
{
    $row = $v ? DB::table('inventory_variants')->where('warehouse_id', $w)->where('variant_id', $v)->first()
        : DB::table('inventories')->where('warehouse_id', $w)->where('product_id', $p)->first();

    return [(int) ($row->quantity ?? 0), (int) ($row->defective_stock ?? 0)];
}

/** Que el libro cuadre: cada almacén y producto contra sus movimientos. */
function rfLibroCuadra(): bool
{
    return !array_filter(app(LedgerCheck::class)->findings(), fn ($f) => str_starts_with($f['key'], 'ledger|'));
}

/** Una compra de 10 Comprimax (6 S y 4 M) a $70, a crédito, para PYP. */
function rfCompra(array $extra = []): InventoryPurchase
{
    return app(InventoryPurchases::class)->create($extra + ['product_id' => 60, 'warehouse_id' => 2, 'quantity' => 10, 'variants' => [601 => 6, 602 => 4],
        'supplier_id' => 1, 'total_amount' => 70, 'currency' => 'USD', 'payment_type' => 'credit', 'due_date' => '2026-12-30']);
}

describe('traslados hacia una agencia', function () {
    it('antes del punto cero se reciben como siempre', function () {
        Setting::set(PuntoCero::SETTING, null);
        $t = rfTraslado();
        expect($t->count_required)->toBeFalse();

        app(InventoryTransfers::class)->receive($t);
        expect(rfStock(2, 60, 601))->toBe([5, 0]);
    });

    it('no entra hasta que la agencia cuenta: el dueño solo lo recibe por ella con un motivo', function () {
        $t = rfTraslado();
        expect($t->count_required)->toBeTrue()
            ->and($t->toPayload()['awaiting_count'])->toBeTrue()
            ->and(DB::table('notifications')->where('notifiable_id', 4)->count())->toBe(1);

        expect(fn () => app(InventoryTransfers::class)->receive($t))->toThrow(ValidationException::class);
        expect(rfStock(2, 60, 601))->toBe([0, 0]);

        $t = app(InventoryTransfers::class)->receive($t, 'La agencia no tiene internet hoy');
        expect($t->status)->toBe('received')
            ->and($t->received_on_behalf_reason)->toBe('La agencia no tiene internet hoy')
            ->and(rfStock(2, 60, 601))->toBe([5, 0]);
    });

    it('la agencia ve qué contar (todas las tallas, sin cantidades) y, si cuadra, entra todo', function () {
        $t = rfTraslado();
        $lista = app(Receipts::class)->forAgency(4);
        expect($lista)->toHaveCount(1)
            ->and($lista[0]['label'])->toBe("Traslado #{$t->id}")
            ->and($lista[0]['products'][0]['sizes'])->toBe([['variant_id' => 601, 'size' => 'S'], ['variant_id' => 602, 'size' => 'M']])
            ->and($lista[0]['products'][1]['sizes'])->toBe([['variant_id' => null, 'size' => null]])
            ->and(json_encode($lista))->not->toContain('"quantity"')
            ->and(app(Receipts::class)->forAgency(5))->toBe([]);

        $r = app(Receipts::class)->countTransfer($t, rfConteo([[60, 601, 5], [60, 602, 5], [50, null, 3]]), 4, '1.2.3.4');
        expect($r['message'])->toContain('13 pieza(s) ya están a la venta')
            ->and(rfStock(2, 60, 601))->toBe([5, 0])
            ->and(rfStock(2, 50))->toBe([3, 0])
            ->and(CustodyCase::count())->toBe(0)
            ->and($t->fresh()->counted_by)->toBe(4)
            ->and($t->fresh()->count_ip)->toBe('1.2.3.4')
            ->and(rfLibroCuadra())->toBeTrue();
    });

    it('por HTTP: solo la agencia dueña de la bodega lo cuenta, y tiene que firmar', function () {
        $t = rfTraslado();
        Sanctum::actingAs(User::find(5));
        $this->postJson('/api/custody/receipts/count', ['type' => 'transfer', 'id' => $t->id, 'counts' => [], 'signed' => true, 'pledge' => true])->assertStatus(403);
        Sanctum::actingAs(User::find(4));
        $this->postJson('/api/custody/receipts/count', ['type' => 'transfer', 'id' => $t->id, 'counts' => []])->assertStatus(422);
        expect($this->getJson('/api/custody/receipts')->assertOk()->json('data.0.id'))->toBe($t->id);
        // S10: además de «Conté yo estas piezas», el compromiso (Receipts::PLEDGE)
        $this->postJson('/api/custody/receipts/count', ['type' => 'transfer', 'id' => $t->id, 'signed' => true, 'pledge' => true,
            'counts' => rfConteo([[60, 601, 5], [60, 602, 5], [50, null, 3]])])->assertOk();
        expect($t->fresh()->status)->toBe('received');
    });

    describe('si falta algo', function () {
        beforeEach(function () {
            $this->t = rfTraslado();
            app(Receipts::class)->countTransfer($this->t, rfConteo([[60, 601, 4], [60, 602, 5], [50, null, 3]]), 4, null);
            $this->caso = CustodyCase::where('kind', 'transfer_short')->firstOrFail();
        });

        it('entra todo lo que salió, la que falta queda en revisión (no se vende) y le toca al dueño', function () {
            expect(rfStock(2, 60, 601))->toBe([5, 1])
                ->and([$this->caso->quantity, $this->caso->status, $this->caso->transfer_id])->toBe([1, 'missing', $this->t->id])
                ->and($this->caso->why)->toContain('la agencia contó 4 de 5')
                ->and(app(CustodyCases::class)->present($this->caso)['decisions'])->toBe([
                    ['key' => 'found', 'label' => 'Apareció'], ['key' => 'origin', 'label' => 'Se quedó en el origen'], ['key' => 'lost', 'label' => 'Pérdida'],
                    ['key' => 'charge', 'label' => 'Descontar a la agencia'], ['key' => 'wait', 'label' => 'Esperar']])
                ->and(app(CustodyCases::class)->present($this->caso)['order'])->toBe("Traslado #{$this->t->id}")
                ->and(rfLibroCuadra())->toBeTrue();
        });

        it('«Apareció»: vuelve a la venta en la agencia', function () {
            expect(app(CustodyCases::class)->decide($this->caso, 'found', 1)['ok'])->toBeTrue()
                ->and(rfStock(2, 60, 601))->toBe([5, 0])
                ->and($this->caso->fresh()->status)->toBe('found');
        });

        it('«Se quedó en el origen»: vuelve al almacén de donde salió', function () {
            expect(app(CustodyCases::class)->decide($this->caso, 'origin', 1)['ok'])->toBeTrue()
                ->and(rfStock(2, 60, 601))->toBe([4, 0])
                ->and(rfStock(1, 60, 601))->toBe([6, 0])
                ->and($this->caso->fresh()->status)->toBe('origin')
                ->and(rfLibroCuadra())->toBeTrue();
        });

        it('«Pérdida»: sale del stock de la agencia', function () {
            expect(app(CustodyCases::class)->decide($this->caso, 'lost', 1)['ok'])->toBeTrue()
                ->and(rfStock(2, 60, 601))->toBe([4, 0])
                ->and($this->caso->fresh()->status)->toBe('lost');
        });

        it('una decisión de otro tipo no vale («Sumar» es para lo que sobra)', function () {
            expect(app(CustodyCases::class)->decide($this->caso, 'add', 1)['ok'])->toBeFalse();
        });
    });

    it('tallas cambiadas: faltó 1 M y sobró 1 S; «Corregir tallas» arregla el origen y la agencia', function () {
        $t = rfTraslado();
        app(Receipts::class)->countTransfer($t, rfConteo([[60, 601, 6], [60, 602, 4], [50, null, 3]]), 4, null);
        $falta = CustodyCase::where('kind', 'transfer_short')->firstOrFail();
        $sobra = CustodyCase::where('kind', 'transfer_over')->firstOrFail();
        expect(app(CustodyCases::class)->present($falta)['swap_with'])->toBe(['id' => $sobra->id, 'size' => 'S', 'quantity' => 1])
            ->and(rfStock(2, 60, 601))->toBe([5, 0]);                             // lo que sobró no se suma solo

        expect(app(Receipts::class)->swap($falta, $sobra, 1)['ok'])->toBeTrue()
            ->and(rfStock(2, 60, 601))->toBe([6, 0])
            ->and(rfStock(2, 60, 602))->toBe([4, 0])
            ->and(rfStock(1, 60, 601))->toBe([4, 0])
            ->and(rfStock(1, 60, 602))->toBe([6, 0])
            ->and([$falta->fresh()->status, $sobra->fresh()->status])->toBe(['origin', 'added'])
            ->and(rfLibroCuadra())->toBeTrue();
    });

    it('lo que sobra: «Sumar» se lo resta al origen; «No sumar» lo deja fuera', function () {
        $t = rfTraslado();
        app(Receipts::class)->countTransfer($t, rfConteo([[60, 601, 5], [60, 602, 5], [50, null, 5]]), 4, null);
        $sobra = CustodyCase::where('kind', 'transfer_over')->firstOrFail();
        expect($sobra->quantity)->toBe(2)->and(rfStock(2, 50))->toBe([3, 0]);

        expect(app(CustodyCases::class)->decide($sobra, 'add', 1)['ok'])->toBeTrue()
            ->and(rfStock(2, 50))->toBe([5, 0])
            ->and(rfStock(1, 50))->toBe([25, 0])
            ->and(rfLibroCuadra())->toBeTrue();

        $t2 = rfTraslado();
        app(Receipts::class)->countTransfer($t2, rfConteo([[60, 601, 5], [60, 602, 5], [50, null, 4]]), 4, null);
        $otra = CustodyCase::where('kind', 'transfer_over')->where('transfer_id', $t2->id)->firstOrFail();
        expect(app(CustodyCases::class)->decide($otra, 'ignore', 1)['ok'])->toBeTrue()
            ->and(rfStock(2, 50))->toBe([8, 0])
            ->and($otra->fresh()->status)->toBe('ignored');
    });

    it('al almacén principal se recibe como siempre', function () {
        DB::table('inventories')->insert(['warehouse_id' => 2, 'product_id' => 50, 'quantity' => 5]);
        DB::table('inventory_movements')->insert(['product_id' => 50, 'to_warehouse_id' => 2, 'quantity' => 5, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(5)]);
        $t = app(InventoryTransfers::class)->create(2, 1, [['product_id' => 50, 'quantity' => 2]]);
        expect($t->count_required)->toBeFalse();
        app(InventoryTransfers::class)->receive($t);
        expect(rfStock(1, 50))->toBe([32, 0]);
    });
});

describe('compras hacia una agencia', function () {
    it('queda por recibir con su factura; si la agencia cuenta lo mismo, entra sola con su costo y su deuda', function () {
        $p = rfCompra();
        expect([$p->status, $p->count_status])->toBe(['pending', 'awaiting'])
            ->and(rfStock(2, 60))->toBe([0, 0])
            ->and(InventoryPurchases::receivedMessage($p))->toContain('entra cuando la agencia la cuente')
            ->and(app(Receipts::class)->forAgency(4)[0]['products'][0]['sizes'])->toBe([['variant_id' => 601, 'size' => 'S'], ['variant_id' => 602, 'size' => 'M']]);

        $r = app(Receipts::class)->countPurchase($p, rfConteo([[60, 601, 6], [60, 602, 4]]), 4, null);
        expect($r['message'])->toContain('10 pieza(s) ya están a la venta')
            ->and($p->fresh()->status)->toBe('received')
            ->and(rfStock(2, 60, 601))->toBe([6, 0])
            ->and((float) DB::table('accounts_payable')->where('source_id', $p->id)->value('amount'))->toBe(70.0)
            ->and(rfLibroCuadra())->toBeTrue();
    });

    it('con un motivo, el dueño la recibe por la agencia en el momento', function () {
        $p = rfCompra(['on_behalf_reason' => 'Llegó con el dueño']);
        expect($p->status)->toBe('received')->and($p->received_on_behalf_reason)->toBe('Llegó con el dueño')
            ->and(rfStock(2, 60))->toBe([10, 0]);
    });

    it('una compra por recibir que el dueño marca «Recibir» espera a la agencia', function () {
        $p = app(InventoryPurchases::class)->createPending(['product_id' => 50, 'warehouse_id' => 2, 'quantity' => 8, 'supplier_id' => 1,
            'total_amount' => 40, 'currency' => 'USD', 'expected_at' => '2026-12-08']);
        $p = app(InventoryPurchases::class)->receive($p, ['quantity' => 8, 'total_amount' => 40, 'currency' => 'USD', 'payment_type' => 'credit', 'due_date' => '2026-12-30']);
        expect([$p->status, $p->count_status])->toBe(['pending', 'awaiting'])->and(rfStock(2, 50))->toBe([0, 0]);

        app(Receipts::class)->countPurchase($p, rfConteo([[50, null, 8]]), 4, null);
        expect(rfStock(2, 50))->toBe([8, 0]);
    });

    it('la ficha del proveedor la mide con el día en que se tocó «Recibir» y con lo que la agencia contó y firmó', function () {
        // inventario-19, pregunta 1 del dueño (la recomendada): debía llegar el 06/12; se tocó «Recibir» el 07/12 y la agencia
        // contó el 10/12 solo 6 de 8; el dueño eligió «Entra lo de la factura»
        Carbon::setTestNow('2026-12-05 10:00:00');
        $p = app(InventoryPurchases::class)->createPending(['product_id' => 50, 'warehouse_id' => 2, 'quantity' => 8, 'supplier_id' => 1,
            'total_amount' => 40, 'currency' => 'USD', 'expected_at' => '2026-12-06']);
        Carbon::setTestNow('2026-12-07 15:00:00');
        $p = app(InventoryPurchases::class)->receive($p, ['quantity' => 8, 'total_amount' => 40, 'currency' => 'USD', 'payment_type' => 'credit', 'due_date' => '2026-12-30']);
        expect($p->arrived_at?->toDateString())->toBe('2026-12-07');
        Carbon::setTestNow('2026-12-10 09:00:00');
        app(Receipts::class)->countPurchase($p, rfConteo([[50, null, 6]]), 4, null);
        app(CustodyCases::class)->decide(CustodyCase::where('kind', 'purchase_diff')->firstOrFail(), 'invoice', 1);

        $got = $p->fresh();
        $score = app(\App\Services\Finance\SupplierScore::class)->forSuppliers([1])[1];
        expect([$got->status, $got->arrived_at?->toDateString(), $got->received_at?->toDateString(), (float) $got->expected_total_usd])
            ->toBe(['received', '2026-12-07', '2026-12-10', 40.0])
            ->and([$score['measured'], $score['complete_pct'], $score['late'], $score['late_avg_days'], $score['price_pct']])->toBe([1, 75.0, 1, 1.0, 0.0])
            ->and($score['line'])->toBe('Llega completo 75 % · atraso 1 día · precio igual');
    });

    it('una compra registrada al llegar a una agencia no tiene con qué compararse: no se mide', function () {
        $p = rfCompra();
        app(Receipts::class)->countPurchase($p, rfConteo([[60, 601, 6], [60, 602, 4]]), 4, null);
        $score = app(\App\Services\Finance\SupplierScore::class)->forSuppliers([1])[1];

        expect($p->fresh()->arrived_at)->toBeNull()->and($score['measured'])->toBe(0)->and($score['unmeasured'])->toBe(1)->and($score['overdue'])->toBe([]);
    });

    it('volver a tocar «Recibir» en una que no cuadró no le cambia el día en que llegó, ni le da uno a la registrada al llegar', function () {
        // Revisión (16/12/2026): la pantalla esconde el botón en una que no cuadró, pero la API y el asistente la pueden recibir otra vez
        Carbon::setTestNow('2026-12-05 10:00:00');
        $p = app(InventoryPurchases::class)->createPending(['product_id' => 50, 'warehouse_id' => 2, 'quantity' => 8, 'supplier_id' => 1,
            'total_amount' => 40, 'currency' => 'USD', 'expected_at' => '2026-12-06']);
        $factura = ['quantity' => 8, 'total_amount' => 40, 'currency' => 'USD', 'payment_type' => 'credit', 'due_date' => '2026-12-30'];
        Carbon::setTestNow('2026-12-07 15:00:00');
        $p = app(InventoryPurchases::class)->receive($p, $factura);
        app(Receipts::class)->countPurchase($p, rfConteo([[50, null, 6]]), 4, null);
        expect($p->fresh()->count_status)->toBe('differs');
        Carbon::setTestNow('2026-12-12 09:00:00');
        app(InventoryPurchases::class)->receive($p->fresh(), $factura);
        expect($p->fresh()->arrived_at?->toDateString())->toBe('2026-12-07');

        $nacida = rfCompra();
        app(Receipts::class)->countPurchase($nacida, rfConteo([[60, 601, 5], [60, 602, 4]]), 4, null);
        expect($nacida->fresh()->count_status)->toBe('differs');
        Carbon::setTestNow('2026-12-14 09:00:00');
        app(InventoryPurchases::class)->receive($nacida->fresh(), ['quantity' => 10, 'variants' => [601 => 6, 602 => 4], 'total_amount' => 70, 'currency' => 'USD',
            'payment_type' => 'credit', 'due_date' => '2026-12-30']);
        expect($nacida->fresh()->arrived_at)->toBeNull()
            ->and(app(\App\Services\Finance\SupplierScore::class)->forSuppliers([1])[1]['measured'])->toBe(0);
    });

    describe('si no cuadra con la factura', function () {
        beforeEach(function () {
            $this->p = rfCompra();
            app(Receipts::class)->countPurchase($this->p, rfConteo([[60, 601, 5], [60, 602, 4]]), 4, null);
            $this->caso = CustodyCase::where('kind', 'purchase_diff')->firstOrFail();
        });

        it('no entra nada hasta que el dueño decide', function () {
            expect($this->p->fresh()->count_status)->toBe('differs')
                ->and(rfStock(2, 60))->toBe([0, 0])
                ->and($this->caso->why)->toBe("Compra #{$this->p->id}: la factura dice 10 y la agencia contó 9 (S: 5 de 6)");
        });

        it('«Entra lo que contó la agencia»: al mismo precio por pieza, la deuda por lo que llegó', function () {
            expect(app(CustodyCases::class)->decide($this->caso, 'counted', 1)['ok'])->toBeTrue()
                ->and(rfStock(2, 60, 601))->toBe([5, 0])
                ->and(rfStock(2, 60))->toBe([9, 0])
                ->and((float) DB::table('accounts_payable')->where('source_id', $this->p->id)->value('amount'))->toBe(63.0)
                ->and($this->caso->fresh()->status)->toBe('settled');
        });

        it('«Entra lo de la factura»: lo que falta queda como faltante de la agencia, en revisión', function () {
            expect(app(CustodyCases::class)->decide($this->caso, 'invoice', 1)['ok'])->toBeTrue()
                ->and(rfStock(2, 60, 601))->toBe([6, 1])
                ->and((float) DB::table('accounts_payable')->where('source_id', $this->p->id)->value('amount'))->toBe(70.0);
            $falta = CustodyCase::where('kind', 'purchase_short')->firstOrFail();
            expect([$falta->quantity, $falta->status, $falta->variant_id])->toBe([1, 'missing', 601])
                ->and(rfLibroCuadra())->toBeTrue();
        });
    });
});

it('«Tu día»: lo que no cuadró y lo que lleva más de 24 horas sin contar', function () {
    $t = rfTraslado();
    app(Receipts::class)->countTransfer($t, rfConteo([[60, 601, 4], [60, 602, 5], [50, null, 3]]), 4, null);
    $otro = rfTraslado(3);
    Carbon::setTestNow(now()->addHours(25));

    $facts = app(Receipts::class)->facts();
    $o = ReminderRules::occurrence('receipt_check', now()->toDateString(), now()->toDateString(), ['receipt_check' => $facts]);
    expect($o['hidden'] ?? false)->toBeFalse()
        ->and($o['title'])->toBe('Recepciones: 1 diferencia por decidir · 1 recepción sin contar')
        ->and(array_column($o['lines'], 'label'))->toBe(["Traslado #{$t->id} · Comprimax (S)", "Traslado #{$otro->id}"])
        // lo de las recepciones no sale como "pieza que no volvió"
        ->and(app(CustodyCases::class)->ownerFacts())->toBe([]);
});
