<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\CustodyCase;
use App\Models\DriverTrip;
use App\Models\DriverTripStop;
use App\Models\InventoryTransfer;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\DriverTripFacts;
use App\Services\Inventory\DriverTrips;
use App\Services\Inventory\InventoryTransfers;
use App\Services\Inventory\LedgerCheck;
use App\Services\Metrics\Period;
use App\Services\Metrics\Team\DriverKpis;
use App\Services\Metrics\Team\TeamCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

// .295 (dueño, 23/12/2026, «Sí, apruebo la ficha»): el viaje del chofer entre ciudades, con sus tres firmas (inventario › regla 120).
// La ruta: Valencia (4, agencia 6) → Maracay (3, agencia 5) → Caracas (2, agencia 4) y vuelta.

beforeEach(function () {
    Carbon::setTestNow('2026-12-28 08:00:00');
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('users', fn ($t) => [$t->id(), $t->string('names'), $t->string('email')->nullable(), $t->string('password')->default('x'),
        $t->unsignedBigInteger('role_id')->nullable(), $t->timestamp('deactivated_at')->nullable(),
        $t->time('agency_works_from')->nullable(), $t->time('agency_works_until')->nullable(), $t->json('agency_schedule')->nullable(), $t->timestamps()]);
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title')->nullable(), $t->string('name')->nullable(), $t->string('showable_name')->nullable(), $t->string('image')->nullable(), $t->timestamps()]);
    Schema::create('product_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('title'), $t->string('key'),
        $t->boolean('is_active')->default(true), $t->timestamps()]);
    Schema::create('warehouse_types', fn ($t) => [$t->id(), $t->string('code'), $t->timestamps()]);
    Schema::create('warehouses', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_type_id')->default(1), $t->unsignedBigInteger('user_id')->nullable(),
        $t->unsignedBigInteger('city_id')->nullable(), $t->string('code')->unique(), $t->string('name'), $t->string('location')->nullable(), $t->string('maps_url')->nullable(), $t->string('latitude')->nullable(), $t->string('longitude')->nullable(), $t->boolean('is_active')->default(true), $t->boolean('is_main')->default(false), $t->timestamps()]);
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

    Schema::create('cities', fn ($t) => [$t->id(), $t->string('name'), $t->timestamps()]);
    Schema::create('replenishment_routes', fn ($t) => [$t->id(), $t->string('name'), $t->boolean('is_active')->default(true), $t->timestamps()]);
    Schema::create('replenishment_route_stops', fn ($t) => [$t->id(), $t->unsignedBigInteger('route_id'), $t->unsignedBigInteger('warehouse_id'), $t->integer('position'), $t->timestamps()]);
    (require database_path('migrations/2026_12_24_120000_create_driver_trips_tables.php'))->up();
    DB::table('statuses')->insert(['id' => 1, 'description' => 'Nuevo']);
    DB::table('roles')->insert([['id' => 11, 'description' => 'Admin'], ['id' => 14, 'description' => 'Agencia']]);
    $chofer = (int) DB::table('roles')->where('description', 'Chofer')->value('id');
    DB::table('users')->insert([['id' => 1, 'names' => 'Dueño', 'role_id' => 11], ['id' => 4, 'names' => 'Caracas', 'role_id' => 14], ['id' => 5, 'names' => 'Maracay', 'role_id' => 14],
        ['id' => 6, 'names' => 'Valencia', 'role_id' => 14], ['id' => 20, 'names' => 'José', 'role_id' => $chofer], ['id' => 21, 'names' => 'Otro', 'role_id' => $chofer]]);
    DB::table('cities')->insert([['id' => 1, 'name' => 'Caracas'], ['id' => 2, 'name' => 'Maracay'], ['id' => 3, 'name' => 'Valencia']]);
    $w = fn (int $id, string $name, ?int $user, ?int $city, string $code) => ['id' => $id, 'name' => $name, 'user_id' => $user, 'city_id' => $city, 'code' => $code];
    DB::table('warehouses')->insert([$w(1, 'Almacén Principal', null, 3, 'MAIN'), $w(2, 'Bodega Agencia: Caracas', 4, 1, 'C'), $w(3, 'Bodega Agencia: Maracay', 5, 2, 'M'),
        $w(4, 'Bodega Agencia: Valencia', 6, 3, 'V'), $w(9, 'En tránsito', null, null, Warehouse::TRANSIT_CODE)]);
    (new ReflectionProperty(Warehouse::class, 'transitId'))->setValue(null, null);
    DB::table('products')->insert([['id' => 50, 'title' => 'Cervimax'], ['id' => 60, 'title' => 'Comprimax']]);
    DB::table('product_variants')->insert([['id' => 601, 'product_id' => 60, 'title' => 'S', 'key' => 's'], ['id' => 602, 'product_id' => 60, 'title' => 'M', 'key' => 'm']]);
    foreach ([[4, 50, null, 40], [4, 60, 601, 10], [4, 60, 602, 10], [2, 50, null, 5]] as [$wh, $p, $v, $n]) {
        $q = DB::table('inventories')->where(['warehouse_id' => $wh, 'product_id' => $p]);
        $q->exists() ? $q->increment('quantity', $n) : DB::table('inventories')->insert(['warehouse_id' => $wh, 'product_id' => $p, 'quantity' => $n]);
        if ($v) {
            DB::table('inventory_variants')->insert(['warehouse_id' => $wh, 'product_id' => $p, 'variant_id' => $v, 'quantity' => $n]);
        }
        DB::table('inventory_movements')->insert(['product_id' => $p, 'variant_id' => $v, 'to_warehouse_id' => $wh, 'quantity' => $n, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)]);
    }
    DB::table('inventories')->update(['defective_stock' => 0]);
    DB::table('replenishment_routes')->insert(['id' => 1, 'name' => 'Centro']);
    foreach ([4, 3, 2] as $i => $wh) {
        DB::table('replenishment_route_stops')->insert(['route_id' => 1, 'warehouse_id' => $wh, 'position' => $i]);
    }
    App\Models\Setting::set(DriverTrips::SETTING_CALL, ['name' => 'Fran', 'phone' => '0414 0000000']);
    $this->withoutMiddleware(EnforceAgencyChatGate::class);
});

afterEach(fn () => Carbon::setTestNow());

function vcPending(int $from, int $to, array $lines): InventoryTransfer
{
    return app(InventoryTransfers::class)->create($from, $to, array_map(fn ($l) => ['product_id' => $l[0], 'variant_id' => $l[1], 'quantity' => $l[2]], $lines), null, InventoryTransfer::PENDING);
}

/** Valencia → Caracas: 5 Cervimax y 2 Comprimax S; Valencia → Maracay: 3 Cervimax. De vuelta, Caracas → Valencia: 2 Cervimax. */
function vcTrip(): DriverTrip
{
    $a = vcPending(4, 2, [[50, null, 5], [60, 601, 2]]);
    $b = vcPending(4, 3, [[50, null, 3]]);
    $c = vcPending(2, 4, [[50, null, 2]]);

    return app(DriverTrips::class)->create(20, '2026-12-28', 1, [$a->id, $b->id, $c->id], 1);
}

function vcAs(int $user): void
{
    app('auth')->forgetGuards();
    Sanctum::actingAs(User::find($user));
}

/** Un toque del chofer en su teléfono. */
function vcTap(string $action, array $d = []): TestResponse
{
    static $n = 0;
    vcAs(20);
    $trip = DriverTrip::whereIn('status', ['planned', 'active', 'done'])->where('driver_id', 20)->latest('id')->first();
    $visible = app(DriverTrips::class)->present($trip);
    $stop = collect($visible['stops'])->first(fn ($s) => !$s['done'] && collect($visible['lines'])->contains(fn ($l) => !$l['gone']
        && (($l['pickup'] === $s['id'] && !$l['left']) || ($l['drop'] === $s['id'] && $l['left'] && $l['taken'] > 0))));

    return test()->postJson('/api/driver/act', $d + ['trip_id' => $trip->id, 'action' => $action, 'stop_id' => $stop['id'] ?? null, 'key' => 'k' . ++$n . uniqid()]);
}

/** Recoge en Valencia: lo que le dieron de cada producto. */
function vcPickup(int $cervimax = 8, int $s = 2): void
{
    vcTap('arrive')->assertOk();
    vcTap('take', ['item' => '50|0', 'quantity' => $cervimax])->assertOk();
    vcTap('take', ['item' => '60|601', 'quantity' => $s])->assertOk();
    vcTap('leave')->assertOk();
}

function vcCount(int $agency, int $transfer, array $rows): TestResponse
{
    vcAs($agency);

    return test()->postJson('/api/custody/receipts/count', ['type' => 'transfer', 'id' => $transfer, 'signed' => true, 'pledge' => true,
        'counts' => array_map(fn ($r) => ['product_id' => $r[0], 'variant_id' => $r[1], 'quantity' => $r[2]], $rows)]);
}

function vcStock(int $w, int $p): array
{
    $r = DB::table('inventories')->where('warehouse_id', $w)->where('product_id', $p)->first();

    return [(int) ($r->quantity ?? 0), (int) ($r->defective_stock ?? 0)];
}

function vcLedger(): bool
{
    return !array_filter(app(LedgerCheck::class)->findings(), fn ($f) => str_starts_with($f['key'], 'ledger|'));
}

it('hace el viaje completo, ida y vuelta, y al final no falta nada', function () {
    $trip = vcTrip();
    expect($trip->stops->pluck('warehouse_id')->all())->toBe([4, 3, 2, 4]);
    vcPickup();
    // una sola pregunta de 8 Cervimax, aunque van a dos ciudades
    expect($trip->lines()->where('product_id', 50)->where('pickup_stop_id', $trip->stops[0]->id)->pluck('taken')->sort()->values()->all())->toBe([3, 5])
        ->and(vcStock(4, 50))->toBe([32, 0]);
    // Maracay
    vcTap('arrive')->assertOk();
    vcTap('next')->assertStatus(422);                                        // falta bajarlo
    vcTap('hand', ['item' => '50|0'])->assertOk();
    vcTap('next')->assertStatus(422)->assertJsonPath('message', 'La agencia todavía no ha firmado. Quédate ahí.');
    vcCount(5, 2, [[50, null, 3]])->assertOk();
    vcTap('next')->assertOk();
    // Caracas: baja y después recoge
    vcTap('arrive')->assertOk();
    vcTap('take', ['item' => '50|0', 'quantity' => 2])->assertStatus(422);   // primero entrega
    vcTap('hand', ['item' => '50|0'])->assertOk();
    vcTap('hand', ['item' => '60|601'])->assertOk();
    vcCount(4, 1, [[50, null, 5], [60, 601, 2]])->assertOk();
    vcTap('next')->assertOk();
    vcTap('take', ['item' => '50|0', 'quantity' => 2])->assertOk();
    vcTap('leave')->assertOk();
    // Valencia otra vez
    vcTap('arrive')->assertOk();
    vcTap('hand', ['item' => '50|0'])->assertOk();
    vcCount(6, 3, [[50, null, 2]])->assertOk();
    vcTap('next')->assertOk()->assertJsonPath('data.trip.status', 'done');

    expect(vcStock(4, 50))->toBe([34, 0])->and(vcStock(3, 50))->toBe([3, 0])->and(vcStock(2, 50))->toBe([8, 0])->and(vcStock(9, 50))->toBe([0, 0])
        ->and(CustodyCase::count())->toBe(0)->and(vcLedger())->toBeTrue();
});

it('si le dan menos, viaja lo que le dieron, el resto se queda y nadie debe nada', function () {
    vcTrip();
    vcPickup(6, 0);
    // primero se completa la parada más cercana (Maracay, 3) y a Caracas van 3
    expect(InventoryTransfer::find(2)->units())->toBe(3)->and(InventoryTransfer::find(1)->units())->toBe(3)
        ->and(vcStock(4, 50))->toBe([34, 0])->and(vcStock(4, 60))->toBe([20, 0])->and(CustodyCase::count())->toBe(0)
        ->and(DB::table('notifications')->where('notifiable_id', 1)->where('data', 'like', '%le dieron 6 de 10%')->count())->toBe(1);
});

it('si no le dan nada, el traslado queda libre y el viaje salta a lo que sigue', function () {
    $trip = vcTrip();
    vcPickup(0, 0);
    expect(InventoryTransfer::find(1)->only(['status', 'driver_trip_id']))->toBe(['status' => 'pending', 'driver_trip_id' => null])
        ->and($trip->stops[0]->fresh()->asked_at)->toBeNull();
    // Maracay no tiene nada: va directo a Caracas a recoger
    vcTap('arrive')->assertOk();
    expect($trip->stops[2]->fresh()->arrived_at)->not->toBeNull()->and($trip->stops[1]->fresh()->arrived_at)->toBeNull();
});

it('no deja llevar más de lo del plan ni más de lo que queda ahí', function () {
    vcTrip();
    DB::table('inventories')->where('warehouse_id', 4)->where('product_id', 50)->update(['quantity' => 6]); // la agencia vendió
    vcTap('arrive')->assertOk()->assertJsonPath('data.trip.stops.0.expect.50|0', 6);
    vcTap('take', ['item' => '50|0', 'quantity' => 8])->assertStatus(422);
    vcTap('take', ['item' => '50|0', 'quantity' => 6])->assertOk();
    vcTap('take', ['item' => '60|601', 'quantity' => 2])->assertOk();
    DB::table('inventories')->where('warehouse_id', 4)->where('product_id', 50)->update(['quantity' => 4]); // y otra vez, mientras contaba
    $r = vcTap('leave')->assertOk();
    expect($r->json('data.trip.notice'))->toContain('ahora solo puedes llevar 4')->and(InventoryTransfer::find(1)->status)->toBe('pending');
    vcTap('take', ['item' => '50|0', 'quantity' => 4])->assertOk()->assertJsonPath('data.trip.notice', null);
    vcTap('leave')->assertOk();
    expect(vcStock(4, 50))->toBe([0, 0]);
});

it('sin internet: lo tocado antes llega después y sale lo que hay, con aviso al dueño', function () {
    vcTrip();
    vcTap('arrive')->assertOk();
    Carbon::setTestNow('2026-12-28 08:05:00');
    vcTap('take', ['item' => '50|0', 'quantity' => 8])->assertOk();
    vcTap('take', ['item' => '60|601', 'quantity' => 2])->assertOk();
    Carbon::setTestNow('2026-12-28 09:00:00');
    DB::table('inventories')->where('warehouse_id', 4)->where('product_id', 50)->update(['quantity' => 7]);
    vcTap('take', ['item' => '50|0', 'quantity' => 8, 'ago' => 3300])->assertOk(); // lo contó cuando todavía había 8
    vcTap('leave', ['ago' => 3300])->assertOk();
    expect(vcStock(4, 50))->toBe([0, 0])->and(DriverTripStop::first()->done_at->format('H:i'))->toBe('08:05')
        ->and(DB::table('notifications')->where('notifiable_id', 1)->where('data', 'like', '%lleva piezas de m%')->count())->toBe(1);
    // en la parada siguiente no pudo ver la firma: sigue, y el dueño se entera
    vcTap('arrive')->assertOk();
    vcTap('hand', ['item' => '50|0'])->assertOk();
    vcTap('next', ['claimed' => true])->assertOk();
    expect(DB::table('notifications')->where('notifiable_id', 1)->where('data', 'like', '%sin la firma%')->count())->toBe(1);
});

it('el mismo toque mandado dos veces cuenta una', function () {
    vcTrip();
    vcTap('arrive')->assertOk();
    foreach ([1, 2] as $_) {
        vcTap('take', ['item' => '50|0', 'quantity' => 8, 'key' => 'igual'])->assertOk();
    }
    vcTap('take', ['item' => '60|601', 'quantity' => 2])->assertOk();
    vcTap('leave', ['key' => 'salir', 'stop_id' => 1])->assertOk();
    vcTap('leave', ['key' => 'salir', 'stop_id' => 1])->assertOk();
    vcTap('leave', ['key' => 'otro', 'stop_id' => 1])->assertOk(); // el segundo teléfono: ya estaba hecho
    expect(vcStock(4, 50))->toBe([32, 0])->and(DB::table('driver_trip_events')->count())->toBe(4);
});

it('si la agencia cuenta distinto, cuentan juntos y lo que falte queda a nombre del chofer', function () {
    vcTrip();
    vcPickup();
    vcTap('arrive')->assertOk();
    vcTap('hand', ['item' => '50|0'])->assertOk();
    $r = vcCount(5, 2, [[50, null, 2]])->assertStatus(422)->assertJsonPath('data.recount', true);
    expect($r->json('message'))->not->toMatch('/\d/')                          // no le dice cuántas vienen
        ->and(InventoryTransfer::find(2)->status)->toBe('in_transit');
    vcCount(5, 2, [[50, null, 2]])->assertStatus(422);                       // doble toque: no es el segundo conteo
    vcTap('recounted')->assertOk()->assertJsonPath('data.trip.stops.1.wait', 'recount')->assertJsonPath('data.trip.stops.1.counted.50|0', 2);
    vcTap('undo')->assertOk();
    Carbon::setTestNow(now()->addMinutes(3));
    vcCount(5, 2, [[50, null, 2]])->assertOk();
    $case = CustodyCase::sole();
    expect($case->only(['kind', 'agency_id', 'driver_id', 'quantity', 'warehouse_id', 'status']))->toBe(['kind' => 'transfer_short', 'agency_id' => null, 'driver_id' => 20, 'quantity' => 1, 'warehouse_id' => 3, 'status' => 'missing'])
        ->and(vcStock(3, 50))->toBe([3, 1])
        ->and(collect(app(CustodyCases::class)->present($case)['decisions'])->pluck('key')->all())->toBe(['found', 'driver', 'origin', 'lost', 'charge', 'wait'])
        ->and(app(CustodyCases::class)->unreturnedByAgency())->toBe([]);
    vcTap('next')->assertOk(); // el viaje sigue

    $res = DB::transaction(fn () => app(CustodyCases::class)->decide($case, 'driver', 1));
    expect($res['ok'])->toBeTrue()->and($case->fresh()->status)->toBe('driver')->and(vcStock(3, 50))->toBe([2, 0])->and(vcLedger())->toBeTrue();
});

it('el segundo conteo que da igual entra completo', function () {
    vcTrip();
    vcPickup();
    vcCount(5, 2, [[50, null, 2]])->assertStatus(422);
    vcCount(5, 2, [[50, null, 3]])->assertOk();
    expect(vcStock(3, 50))->toBe([3, 0])->and(CustodyCase::count())->toBe(0);
});

it('el dueño puede decidir que lo que faltaba fue de la agencia', function () {
    vcTrip();
    vcPickup();
    vcCount(5, 2, [[50, null, 2]]);
    Carbon::setTestNow(now()->addMinutes(3));
    vcCount(5, 2, [[50, null, 2]])->assertOk();
    $case = CustodyCase::sole();
    if (!Schema::hasTable('agency_charges')) {
        Schema::create('agency_weekly_closures', fn ($t) => [$t->id(), $t->unsignedBigInteger('agency_id'), $t->string('status')->default('pending'), $t->date('week_start')->nullable(), $t->date('week_end')->nullable(), $t->timestamps()]);
        (require database_path('migrations/2026_12_05_235500_create_agency_charges.php'))->up();
    }
    $res = app(CustodyCases::class)->decide($case, 'charge', 1, null, 20.0);
    expect($res['ok'])->toBeTrue()->and($case->fresh()->only(['status', 'agency_id', 'driver_id']))->toBe(['status' => 'charged', 'agency_id' => 5, 'driver_id' => 20])
        ->and(DB::table('agency_charges')->get(['agency_id', 'amount_usd'])->map(fn ($r) => [(int) $r->agency_id, (float) $r->amount_usd])->all())->toBe([[5, 20.0]])
        ->and(vcStock(3, 50))->toBe([2, 0]);
});

it('a la agencia que entrega se le pregunta, sin decirle a dónde va; si dice que dio más, lo decide el dueño', function () {
    vcTrip();
    vcPickup(6, 2);
    vcAs(6);
    $q = test()->getJson('/api/custody/pickups')->assertOk()->json('data.0');
    expect(collect($q['items'])->pluck('quantity', 'item')->all())->toBe(['50|0' => 6, '60|601' => 2])
        ->and(json_encode($q))->not->toContain('Caracas')->not->toContain('Maracay');
    vcAs(5);
    test()->postJson("/api/custody/pickups/{$q['id']}/answer", ['same' => true])->assertStatus(403);
    vcAs(6);
    test()->postJson("/api/custody/pickups/{$q['id']}/answer", ['same' => false, 'counts' => [['item' => '50|0', 'quantity' => 8]]])->assertOk();
    $case = CustodyCase::sole();
    expect($case->only(['kind', 'agency_id', 'driver_id', 'quantity', 'warehouse_id']))->toBe(['kind' => 'pickup_short', 'agency_id' => null, 'driver_id' => 20, 'quantity' => 2, 'warehouse_id' => 4])
        ->and(vcStock(4, 50))->toBe([34, 2])
        ->and(test()->getJson('/api/custody/pickups')->json('data'))->toBe([]);
    vcTap('undo')->assertStatus(422)->assertJsonPath('message', 'La agencia ya contestó. Toca «Llamar».');
    expect(app(CustodyCases::class)->decide($case, 'found', 1)['ok'])->toBeTrue()->and(vcStock(4, 50))->toBe([34, 0])->and(vcLedger())->toBeTrue();
});

it('si la agencia no contesta en un día, la pregunta se va y vale lo del chofer', function () {
    vcTrip();
    vcPickup();
    Carbon::setTestNow(now()->addHours(25));
    vcAs(6);
    expect(test()->getJson('/api/custody/pickups')->json('data'))->toBe([])
        ->and(app(DriverTrips::class)->presentForOwner(DriverTrip::first())['stops'][0]['answer'])->toBe('none');
});

it('«Me equivoqué» devuelve cada paso, también después de llevárselas', function () {
    $trip = vcTrip();
    vcPickup(6, 0);
    vcTap('undo')->assertOk();
    expect(vcStock(4, 50))->toBe([40, 0])->and(vcStock(9, 50))->toBe([0, 0])
        ->and(InventoryTransfer::find(1)->only(['status', 'driver_trip_id']))->toBe(['status' => 'pending', 'driver_trip_id' => $trip->id])
        ->and(InventoryTransfer::find(1)->units())->toBe(7)->and(InventoryTransfer::find(2)->units())->toBe(3)->and(vcLedger())->toBeTrue();
    vcTap('take', ['item' => '50|0', 'quantity' => 8])->assertOk();
    vcTap('take', ['item' => '60|601', 'quantity' => 2])->assertOk();
    vcTap('leave')->assertOk();
    expect(vcStock(4, 50))->toBe([32, 0])->and(vcStock(4, 60))->toBe([18, 0])->and(vcLedger())->toBeTrue();
    vcTap('arrive')->assertOk();
    vcTap('hand', ['item' => '50|0'])->assertOk();
    vcTap('undo')->assertOk()->assertJsonPath('data.trip.stops.1.arrived', true);
    vcTap('undo')->assertOk()->assertJsonPath('data.trip.stops.1.arrived', false);
    vcTap('hand', ['item' => '50|0'])->assertStatus(422);
    vcTap('arrive')->assertOk();
    vcTap('hand', ['item' => '50|0'])->assertOk();
    vcCount(5, 2, [[50, null, 3]])->assertOk();
    vcTap('undo')->assertStatus(422); // la agencia ya firmó
});

it('se cancela armado o a medias: lo que no salió queda libre y lo del carro se termina a mano', function () {
    $trip = vcTrip();
    vcAs(1);
    test()->postJson("/api/driver-trips/{$trip->id}/cancel", ['reason' => 'No hay chofer'])->assertOk();
    expect(InventoryTransfer::whereNotNull('driver_trip_id')->count())->toBe(0);
    vcAs(20);
    expect(test()->getJson('/api/driver/trip')->json('data.trip'))->toBeNull();

    $trip = app(DriverTrips::class)->create(20, '2026-12-28', 1, [1, 2, 3], 1);
    vcPickup();
    vcAs(1);
    expect(test()->postJson("/api/driver-trips/{$trip->id}/cancel", ['reason' => 'Se dañó el carro'])->assertOk()->json('message'))->toContain('10 piezas')
        ->and(InventoryTransfer::find(3)->driver_trip_id)->toBeNull();
    vcCount(5, 2, [[50, null, 2]])->assertOk(); // sin viaje no hay segundo conteo, y lo que falta sigue siendo de quien lo llevaba
    expect(CustodyCase::sole()->driver_id)->toBe(20);
});

it('el dueño hace un paso por el chofer, solo con un motivo, y queda anotado', function () {
    $trip = vcTrip();
    vcAs(1);
    $url = "/api/driver-trips/{$trip->id}/act";
    test()->postJson($url, ['action' => 'arrive', 'stop_id' => $trip->stops[0]->id])->assertStatus(422);
    $r = test()->postJson($url, ['action' => 'arrive', 'stop_id' => $trip->stops[0]->id, 'reason' => 'Se quedó sin batería'])->assertOk();
    expect($r->json('data.on_behalf.0.reason'))->toBe('Se quedó sin batería');
    // y los traslados del viaje no se mueven por fuera
    test()->postJson('/api/inventory-transfers/1/send')->assertStatus(422);
});

it('solo arma viajes con lo que puede ir', function () {
    $t = vcPending(4, 2, [[50, null, 5]]);
    $out = vcPending(1, 2, [[50, null, 1]]); // el almacén principal no está en la ruta
    vcAs(1);
    test()->putJson('/api/driver-trips/call', ['name' => 'Fran', 'phone' => 'no sé'])->assertStatus(422);
    App\Models\Setting::set(DriverTrips::SETTING_CALL, null);
    test()->postJson('/api/driver-trips', ['driver_id' => 20, 'trip_date' => '2026-12-28', 'route_id' => 1, 'transfers' => [$t->id]])->assertStatus(422);
    test()->putJson('/api/driver-trips/call', ['name' => 'Fran', 'phone' => '+58 414 0000000'])->assertOk();
    $new = fn (array $d = []) => test()->postJson('/api/driver-trips', $d + ['driver_id' => 20, 'trip_date' => '2026-12-28', 'route_id' => 1, 'transfers' => [$t->id]]);
    $new(['driver_id' => 4])->assertStatus(422);
    $new(['trip_date' => '2026-12-27'])->assertStatus(422);
    $new(['transfers' => [$out->id]])->assertStatus(422);
    $new()->assertCreated();
    $new()->assertStatus(422);
    $new(['driver_id' => 21])->assertStatus(422); // ya va en otro viaje
    $data = test()->getJson('/api/driver-trips')->assertOk()->json('data');
    expect(collect($data['candidates'])->pluck('id')->all())->toBe([$out->id])->and($data['candidates'][0]['routes'])->toBe([])->and($data['min_pieces'])->toBe(30);
});

it('el chofer no llega a nada más, ni ve precios, y nadie más llega a lo suyo', function () {
    vcTrip();
    vcAs(20);
    $body = test()->getJson('/api/driver/trip')->assertOk()->getContent();
    expect($body)->not->toMatch('/price|cost|usd|supplier|client/i');
    foreach (['orders', 'inventory-transfers', 'driver-trips', 'custody/pickups', 'custody/overview', 'products', 'warehouses', 'users', 'inventory/stock-status'] as $url) {
        test()->getJson("/api/{$url}")->assertStatus(403);
    }
    test()->postJson('/api/inventory-transfers/1/cancel', ['reason' => 'x x x'])->assertStatus(403);
    vcAs(21);
    test()->postJson('/api/driver/act', ['trip_id' => 1, 'action' => 'arrive', 'stop_id' => 1])->assertStatus(403);
    vcAs(4);
    test()->getJson('/api/driver/trip')->assertStatus(403);
    test()->getJson('/api/driver-trips')->assertStatus(403);
});

it('sin viaje, los traslados siguen exactamente como antes', function () {
    vcAs(1);
    $t = app(InventoryTransfers::class)->dispatch(vcPending(4, 2, [[50, null, 5]]));
    expect($t->count_required)->toBeFalse()->and(DriverTrips::driverOf($t))->toBeNull()->and(DriverTrips::askRecount($t, []))->toBeFalse();
    app(InventoryTransfers::class)->receive($t);
    expect(vcStock(2, 50))->toBe([10, 0]);
});

it('mide al chofer con sus viajes', function () {
    $t = vcPending(4, 3, [[50, null, 10]]);
    app(DriverTrips::class)->create(20, '2026-12-28', 1, [$t->id], 1);
    vcTap('arrive');
    vcTap('take', ['item' => '50|0', 'quantity' => 10]);
    vcTap('leave');
    vcTap('arrive');
    vcTap('hand', ['item' => '50|0']);
    vcCount(5, $t->id, [[50, null, 9]]);
    Carbon::setTestNow(now()->addMinutes(3));
    vcCount(5, $t->id, [[50, null, 9]])->assertOk();
    $trip = DriverTrip::first();
    vcAs(1);
    test()->postJson("/api/driver-trips/{$trip->id}/act", ['action' => 'next', 'stop_id' => $trip->stops[1]->id, 'reason' => 'Sin batería'])->assertOk()->assertJsonPath('data.status', 'done');
    $period = Period::fromPreset('custom', '2026-12-28', '2026-12-28', \Carbon\CarbonImmutable::parse('2026-12-28 23:00:00'));
    $kpis = new DriverKpis();
    $out = $kpis->compute((new DriverTripFacts())->read($period) + ['people' => [20 => ['name' => 'José', 'group' => null]]], $period);
    expect($out['people'][20]['values'])->toBe(['trips' => 1, 'complete' => 90.0, 'missing' => 1, 'signed' => 83.3, 'pieces' => 10])
        ->and(TeamCatalog::coverage(['Chofer'])['missing'])->toBe([]);
});
