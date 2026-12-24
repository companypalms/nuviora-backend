<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\BadPiece;
use App\Models\CustodyCase;
use App\Models\DriverTrip;
use App\Models\DriverTripStop;
use App\Models\InventoryTransfer;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\BadPieces;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\DefectiveReview;
use App\Services\Inventory\DriverTripFacts;
use App\Services\Inventory\DriverTrips;
use App\Services\Inventory\InventoryTransfers;
use App\Services\Inventory\LedgerCheck;
use App\Services\Inventory\OrderStock;
use App\Services\Metrics\Period;
use App\Services\Metrics\Team\DriverKpis;
use App\Services\Metrics\Team\TeamCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

// .298 (dueño, 23/12/2026, «Sí, apruebo la ficha»): el viaje del chofer entre ciudades, con sus tres firmas (inventario › regla 120).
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
    // Las piezas malas: la tabla y el sitio están, todavía sin dirección
    (require database_path('migrations/2026_12_26_130000_create_bad_pieces_table.php'))->up();
    Storage::fake('local');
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

/** La parada en la que está, como la calcula el teléfono (trip.ts). */
function vcStop(array $trip): ?array
{
    return collect($trip['stops'])->first(fn ($s) => !$s['done'] && (collect($trip['lines'])->contains(fn ($l) => !$l['gone']
        && (($l['pickup'] === $s['id'] && !$l['left']) || ($l['drop'] === $s['id'] && $l['left'] && $l['taken'] > 0)))
        || collect($trip['bad'])->contains(fn ($b) => $b['stop'] === $s['id'] && (($b['state'] === 'waiting' && !$b['handled']) || $b['open']))
        || ($s['bad_place'] && collect($trip['bad'])->contains('state', 'carried'))));
}

/** Un toque del chofer en su teléfono. */
function vcTap(string $action, array $d = []): TestResponse
{
    static $n = 0;
    vcAs(20);
    $trip = DriverTrip::whereIn('status', ['planned', 'active', 'done'])->where('driver_id', 20)->latest('id')->first();
    $visible = app(DriverTrips::class)->present($trip);
    $stop = vcStop($visible);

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
    expect($trip->stops->pluck('warehouse_id')->all())->toBe([4, 3, 2, 4, (int) BadPieces::place()->id]); // la última solo sale si lleva malas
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
    vcTap('undo')->assertStatus(422)->assertJsonPath('message', 'La agencia ya contestó. Llama al dueño.');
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
    test()->putJson('/api/driver-trips/call', ['name' => 'Fran', 'phone' => '+58 414 0000000'])->assertOk();
    App\Models\Setting::set(DriverTrips::SETTING_CALL, null); // .317: sin teléfono escrito también se arma (su número lo tiene el chofer)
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
    expect($out['people'][20]['values'])->toBe(['trips' => 1, 'complete' => 90.0, 'missing' => 1, 'signed' => 83.3, 'checked' => 0, 'pieces' => 10])
        ->and(TeamCatalog::coverage(['Chofer'])['missing'])->toBe([]);
});

// ── La mercancía mala (24/12/2026, inventario › regla 122; guias/trabajo/FICHA-MERCANCIA-MALA.md) ───────────────────────────────

const VC_PHOTO = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

function vcPlace(): void
{
    vcAs(1);
    test()->putJson('/api/bad-pieces/place', ['address' => 'Valencia, la casa azul de la esquina'])->assertOk();
}

/** Una pieza que volvió a esa bodega y la agencia dijo «Está mala» (con su foto). */
function vcBad(int $w, int $agency, int $p = 50, ?int $v = null, int $n = 1): CustodyCase
{
    $q = DB::table('inventories')->where(['warehouse_id' => $w, 'product_id' => $p]);
    $q->exists() ? $q->increment('quantity', $n) : DB::table('inventories')->insert(['warehouse_id' => $w, 'product_id' => $p, 'quantity' => $n]);
    if ($v) {
        $q = DB::table('inventory_variants')->where(['warehouse_id' => $w, 'product_id' => $p, 'variant_id' => $v]);
        $q->exists() ? $q->increment('quantity', $n) : DB::table('inventory_variants')->insert(['warehouse_id' => $w, 'product_id' => $p, 'variant_id' => $v, 'quantity' => $n]);
    }
    DB::table('inventory_movements')->insert(['product_id' => $p, 'variant_id' => $v, 'to_warehouse_id' => $w, 'quantity' => $n, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()]);
    app(OrderStock::class)->intoReview($w, $p, $v, $n, 'Devolución de prueba.');
    $order = (int) DB::table('orders')->insertGetId(['name' => '#' . mt_rand(1000, 99999), 'status_id' => 1, 'agency_id' => $agency, 'warehouse_id' => $w]);
    $case = CustodyCase::create(['kind' => 'return', 'order_id' => $order, 'agency_id' => $agency, 'warehouse_id' => $w, 'product_id' => $p, 'variant_id' => $v, 'quantity' => $n,
        'status' => 'pending', 'left_at' => now(), 'due_at' => now()->addDay(), 'photo_path' => 'custody/foto.png', 'photo_at' => now()]);
    Storage::disk('local')->put('custody/foto.png', base64_decode(explode(',', VC_PHOTO)[1]));
    vcAs($agency);
    test()->postJson('/api/custody/arrive', ['lines' => [['case_id' => $case->id, 'qty' => $n, 'condition' => 'bad']]])->assertOk();

    return $case->fresh();
}

function vcPiece(CustodyCase $case): BadPiece
{
    return BadPiece::where('custody_case_id', $case->id)->firstOrFail();
}

/** La agencia contesta lo que dijo el chofer de esa pieza. */
function vcAnswer(int $agency, int $piece, bool $ok, ?string $why = null): TestResponse
{
    vcAs($agency);

    return test()->postJson("/api/custody/bad-pieces/{$piece}/answer", array_filter(['ok' => $ok, 'why' => $why], fn ($x) => $x !== null));
}

/** Un viaje de Valencia a Caracas con una pieza, ya entregada: lo que sigue son las malas de Caracas. */
function vcAtCaracas(): DriverTrip
{
    $t = vcPending(4, 2, [[50, null, 1]]);
    $trip = app(DriverTrips::class)->create(20, now()->toDateString(), 1, [$t->id], 1);
    vcTap('arrive')->assertOk();
    vcTap('take', ['item' => '50|0', 'quantity' => 1])->assertOk();
    vcTap('leave')->assertOk();
    vcTap('arrive')->assertOk();
    vcTap('hand', ['item' => '50|0'])->assertOk();
    vcCount(4, $t->id, [[50, null, 1]])->assertOk();
    vcTap('next')->assertOk();
    vcTap('bad_ask')->assertOk();

    return $trip;
}

/** Lo que ve el dueño en «Te toca decidir». */
function vcDecide(CustodyCase $case, string $decision, ?string $note = null): TestResponse
{
    vcAs(1);

    return test()->postJson("/api/custody/cases/{$case->id}/decide", array_filter(['decision' => $decision, 'note' => $note]));
}

/** Entrega en Maracay lo de vcTrip() y sigue. */
function vcMaracay(): void
{
    vcTap('arrive')->assertOk();
    vcTap('hand', ['item' => '50|0'])->assertOk();
    vcCount(5, 2, [[50, null, 3]])->assertOk();
    vcTap('next')->assertOk();
}

describe('la mercancía mala', function () {
    it('sin chofer ni dirección, las malas las decide el dueño, como antes', function () {
        DB::table('users')->whereIn('id', [20, 21])->update(['deactivated_at' => now()]);
        $case = vcBad(2, 4);
        expect(BadPieces::on())->toBeFalse()->and(app(CustodyCases::class)->needsOwner()->pluck('id')->all())->toBe([$case->id]);
        vcAs(1);
        $this->postJson('/api/bad-pieces/bags', ['warehouse_id' => 2, 'note' => '1 muñequera'])->assertStatus(422)->assertJsonPath('message', 'Primero crea la cuenta del chofer.');
        $this->putJson('/api/bad-pieces/place', ['address' => ''])->assertStatus(422);
        vcAs(4);
        $this->putJson('/api/bad-pieces/place', ['address' => 'Mi casa, en Caracas'])->assertStatus(403);
        $this->getJson('/api/bad-pieces')->assertStatus(403);
    });

    it('sin la dirección del dueño, el chofer se las lleva y las guarda con él', function () {
        App\Models\Setting::set(DriverTrips::SETTING_CALL, null);            // y sin teléfono escrito
        $case = vcBad(2, 4);
        expect(app(CustodyCases::class)->needsOwner())->toHaveCount(0);       // no le sale al dueño: espera al chofer
        vcAs(1);
        $this->postJson('/api/bad-pieces/bags', ['warehouse_id' => 2, 'note' => '1 muñequera'])->assertOk();
        $bag = (int) BadPiece::where('product_id', 0)->value('id');
        $place = (int) BadPieces::place()->id;
        $trip = vcAtCaracas();
        expect($trip->stops()->orderBy('position')->pluck('warehouse_id')->last())->toBe($place)
            ->and(collect(app(DriverTrips::class)->present($trip->fresh())['stops'])->last())->toMatchArray(['bad_place' => true, 'address' => null, 'maps' => null]);
        $id = vcPiece($case)->id;
        vcTap('bad_say', ['piece' => $id, 'said' => 'bad'])->assertOk();
        vcTap('bad_done', ['piece' => $id])->assertOk();
        vcTap('bad_done', ['piece' => $bag])->assertOk();
        vcTap('arrive')->assertOk();
        vcTap('bad_drop', ['quantity' => 2])->assertStatus(422);              // con su foto
        vcTap('bad_drop', ['quantity' => 2, 'photo' => VC_PHOTO])->assertOk()->assertJsonPath('data.trip.status', 'done');
        expect(vcStock($place, 50))->toBe([1, 1])->and(BadPiece::find($id)->state)->toBe('delivered')->and(vcLedger())->toBeTrue();
        vcAs(1);
        $this->getJson('/api/bad-pieces')->assertOk()->assertJsonPath('data.on', true)->assertJsonPath('data.place.address', '')->assertJsonCount(2, 'data.arrived.0.pieces');
        $this->postJson('/api/bad-pieces/discard', ['pieces' => [$id, $bag]])->assertOk()->assertJsonPath('data.arrived', []);
        expect(vcStock($place, 50))->toBe([0, 0]);
    });

    it('el viaje completo: las pide, las revisa una por una y las deja donde dijo el dueño', function () {
        vcPlace();
        $mala = vcBad(2, 4);
        $buena = vcBad(2, 4, 60, 601);
        $falta = vcBad(2, 4, 50);
        $casa = vcBad(4, 6, 60, 602);
        expect(app(CustodyCases::class)->needsOwner())->toHaveCount(0); // esperan al chofer
        $place = (int) BadPieces::place()->id;
        $trip = vcTrip();
        expect($trip->stops->pluck('warehouse_id')->all())->toBe([4, 3, 2, 4, $place]);
        vcTap('arrive')->assertOk()->assertJsonCount(4, 'data.trip.bad');
        expect(BadPiece::whereNotNull('trip_id')->count())->toBe(0);         // las de Valencia, al volver
        vcTap('take', ['item' => '50|0', 'quantity' => 8])->assertOk();
        vcTap('take', ['item' => '60|601', 'quantity' => 2])->assertOk();
        vcTap('leave')->assertOk();
        vcMaracay();                                                         // ahí no hay malas
        // Caracas: entrega, revisa y después recoge
        vcTap('arrive')->assertOk();
        vcTap('bad_ask')->assertStatus(422)->assertJsonPath('message', 'Primero termina de entregar.');
        vcTap('hand', ['item' => '50|0'])->assertOk();
        vcTap('hand', ['item' => '60|601'])->assertOk();
        vcCount(4, 1, [[50, null, 5], [60, 601, 2]])->assertOk();
        vcTap('next')->assertOk();
        vcTap('take', ['item' => '50|0', 'quantity' => 2])->assertStatus(422)->assertJsonPath('message', 'Primero revisa las piezas malas.');
        vcTap('bad_ask')->assertOk();
        [$m, $b, $f] = [vcPiece($mala)->id, vcPiece($buena)->id, vcPiece($falta)->id];
        vcTap('bad_done', ['piece' => $m])->assertStatus(422);               // primero dice cómo está
        vcTap('bad_say', ['piece' => $m, 'said' => 'bad'])->assertOk();
        expect(vcStock(2, 50))->toBe([12, 2]);                               // sigue en la agencia hasta que la mete en la bolsa
        vcTap('bad_done', ['piece' => $m])->assertOk();
        expect(vcStock(2, 50))->toBe([11, 1])->and(vcStock($place, 50))->toBe([1, 1])->and($mala->fresh()->status)->toBe('returned');
        vcTap('bad_say', ['piece' => $b, 'said' => 'good'])->assertStatus(422)->assertJsonPath('message', 'Di por qué está buena.');
        vcTap('bad_say', ['piece' => $b, 'said' => 'good', 'why' => 'No tiene nada roto'])->assertOk();
        vcTap('bad_done', ['piece' => $b])->assertStatus(422)->assertJsonPath('message', 'Tómale una foto antes de devolverla.');
        vcTap('bad_done', ['piece' => $b, 'photo' => 'data:image/png;base64,bm8='])->assertStatus(422);
        vcTap('bad_done', ['piece' => $b, 'photo' => VC_PHOTO])->assertOk();
        vcTap('bad_say', ['piece' => $f, 'said' => 'missing'])->assertOk();
        // habla con la agencia: hasta que toca «Seguir» no recoge lo demás
        vcTap('take', ['item' => '50|0', 'quantity' => 2])->assertStatus(422);
        vcAs(4);
        expect(collect($this->getJson('/api/custody/bad-pieces')->assertOk()->json('data'))->pluck('said', 'id')->all())->toBe([$b => 'good', $f => 'missing']);
        // de acuerdo: vuelve sola a la venta, sin el dueño
        vcAnswer(4, $b, true)->assertOk()->assertJsonPath('message', 'Listo: vuelve a la venta. Ponla con las buenas.');
        expect(vcStock(2, 60))->toBe([3, 0])->and($buena->fresh()->status)->toBe('returned')->and(BadPiece::find($b)->outcome)->toBe('agreed');
        vcAnswer(4, $f, false)->assertStatus(422);                           // tiene que decir por qué
        vcAnswer(4, $f, false, 'Se la llevó otro motorizado')->assertOk();
        vcAnswer(4, $f, true)->assertStatus(422);                            // ya contestó
        vcTap('bad_leave')->assertOk();
        vcTap('take', ['item' => '50|0', 'quantity' => 2])->assertOk();
        vcTap('leave')->assertOk();
        // al dueño solo le llega la que nadie tiene, con lo que dijo cada uno
        expect(app(CustodyCases::class)->needsOwner()->pluck('id')->all())->toBe([$falta->id])
            ->and(app(CustodyCases::class)->present($falta->fresh())['driver_check'])->toMatchArray(['said' => 'missing', 'answer' => 'no', 'agency_why' => 'Se la llevó otro motorizado']);
        // Valencia: entrega y busca la mala de ahí
        vcTap('arrive')->assertOk();
        vcTap('hand', ['item' => '50|0'])->assertOk();
        vcCount(6, 3, [[50, null, 2]])->assertOk();
        vcTap('next')->assertOk()->assertJsonPath('data.trip.status', 'active');
        vcTap('bad_ask')->assertOk();
        vcTap('bad_say', ['piece' => vcPiece($casa)->id, 'said' => 'bad'])->assertOk();
        vcTap('bad_done', ['piece' => vcPiece($casa)->id])->assertOk();
        // y las deja
        vcTap('arrive')->assertOk();
        vcTap('bad_drop', ['quantity' => 2])->assertStatus(422)->assertJsonPath('message', 'Tómales una foto antes de irte.');
        vcTap('bad_drop', ['quantity' => 3, 'photo' => VC_PHOTO])->assertStatus(422);
        vcTap('bad_drop', ['quantity' => 2, 'photo' => VC_PHOTO])->assertOk()->assertJsonPath('data.trip.status', 'done');
        expect(vcLedger())->toBeTrue()->and(BadPiece::where('state', 'delivered')->count())->toBe(2);

        // El dueño: la perdida se le descuenta a la agencia o se da por perdida
        vcDecide($falta->fresh(), 'lost')->assertOk();
        expect(vcStock(2, 50))->toBe([8, 0]); // 5 + 5 - 2; la perdida salió del inventario
        // «Botar todas»
        vcAs(1);
        $ids = collect($this->getJson('/api/bad-pieces')->assertOk()->json('data.arrived.0.pieces'))->pluck('id')->all();
        expect($ids)->toHaveCount(2);
        $this->postJson('/api/bad-pieces/discard', ['pieces' => $ids])->assertOk()->assertJsonPath('data.arrived', []);
        $this->postJson('/api/bad-pieces/discard', ['pieces' => $ids])->assertStatus(422);
        expect(vcStock($place, 50))->toBe([0, 0])->and(vcStock($place, 60))->toBe([0, 0])->and(vcLedger())->toBeTrue();
        // y su indicador
        $kpis = new DriverKpis();
        $period = Period::fromPreset('custom', '2026-12-28', '2026-12-28', \Carbon\CarbonImmutable::parse('2026-12-28 23:00:00'));
        $out = $kpis->compute((new DriverTripFacts())->read($period) + ['people' => [20 => ['name' => 'José', 'group' => null]]], $period);
        expect($out['people'][20]['values']['checked'])->toBe(3)->and($out['people'][20]['details']['checked'])->toBe('2 malas · 1 buenas');
    });

    it('un viaje sin traslados de vuelta pasa por la agencia que tiene malas, y si no hay ninguna no va a dejarlas', function () {
        vcPlace();
        $place = (int) BadPieces::place()->id;
        vcBad(3, 5);
        $t = vcPending(4, 2, [[50, null, 5]]);
        $trip = app(DriverTrips::class)->create(20, '2026-12-28', 1, [$t->id], 1);
        expect($trip->stops->pluck('warehouse_id')->all())->toBe([4, 2, 3, $place]); // Maracay, al volver
        vcTap('arrive')->assertOk();
        vcTap('take', ['item' => '50|0', 'quantity' => 5])->assertOk();
        vcTap('leave')->assertOk();
        vcTap('arrive')->assertOk();
        vcTap('hand', ['item' => '50|0'])->assertOk();
        vcCount(4, $t->id, [[50, null, 5]])->assertOk();
        // el dueño la decide mientras va en camino: el viaje termina ahí
        $piece = BadPiece::firstOrFail();
        vcAs(1);
        $this->postJson("/api/bad-pieces/{$piece->id}/take-over")->assertOk();
        $this->postJson("/api/bad-pieces/{$piece->id}/take-over")->assertStatus(422);
        vcDecide(CustodyCase::find($piece->custody_case_id), 'lost')->assertOk();
        vcTap('next')->assertOk()->assertJsonPath('data.trip.status', 'done');
        expect(vcStock(3, 50))->toBe([0, 0])->and(vcLedger())->toBeTrue();
    });

    it('«Me equivoqué» devuelve cada toque, salvo lo que ya decidió el dueño', function () {
        vcPlace();
        $case = vcBad(2, 4);
        $t = vcPending(4, 2, [[50, null, 1]]);
        app(DriverTrips::class)->create(20, '2026-12-28', 1, [$t->id], 1);
        $place = (int) BadPieces::place()->id;
        vcTap('arrive')->assertOk();
        vcTap('take', ['item' => '50|0', 'quantity' => 1])->assertOk();
        vcTap('leave')->assertOk();
        vcTap('arrive')->assertOk();
        vcTap('hand', ['item' => '50|0'])->assertOk();
        vcCount(4, $t->id, [[50, null, 1]])->assertOk();
        vcTap('next')->assertOk();
        $id = vcPiece($case)->id;
        vcTap('bad_ask')->assertOk();
        vcTap('undo')->assertOk()->assertJsonPath('data.trip.stops.1.bad_asked', false);
        vcTap('bad_ask')->assertOk();
        vcTap('bad_say', ['piece' => $id, 'said' => 'bad'])->assertOk();
        vcTap('undo')->assertOk();
        expect(BadPiece::find($id)->driver_said)->toBeNull();
        vcTap('bad_say', ['piece' => $id, 'said' => 'bad'])->assertOk();
        vcTap('bad_done', ['piece' => $id])->assertOk()->assertJsonPath('data.trip.can_undo', true);
        expect(vcStock($place, 50))->toBe([1, 1]);
        vcTap('undo')->assertOk();
        expect(vcStock($place, 50))->toBe([0, 0])->and(vcStock(2, 50))->toBe([7, 1])->and($case->fresh()->status)->toBe('missing')->and($case->fresh()->remaining())->toBe(1);
        vcTap('undo')->assertOk();
        vcTap('bad_say', ['piece' => $id, 'said' => 'missing'])->assertOk()->assertJsonPath('data.trip.status', 'active')->assertJsonPath('data.trip.can_undo', true);
        expect(BadPiece::find($id)->state)->toBe('asking');
        vcTap('undo')->assertOk();                                            // apareció: la busca otra vez
        expect(app(CustodyCases::class)->needsOwner())->toHaveCount(0);
        vcTap('bad_say', ['piece' => $id, 'said' => 'good', 'why' => 'Funciona'])->assertOk();
        vcTap('bad_done', ['piece' => $id, 'photo' => VC_PHOTO])->assertOk();
        vcTap('undo')->assertOk();                                            // la agencia no ha contestado
        expect(BadPiece::find($id))->state->toBe('waiting')->driver_said->toBe('good')->asked_at->toBeNull();
        vcTap('bad_done', ['piece' => $id, 'photo' => VC_PHOTO])->assertOk();
        // no están de acuerdo: «Tienen razón», se arrepiente, «Sigue estando buena»
        vcAnswer(4, $id, false, 'Está abierta')->assertOk()->assertJsonPath('message', 'Listo: el chofer lo ve en su teléfono.');
        expect(app(CustodyCases::class)->needsOwner())->toHaveCount(0);
        vcTap('undo')->assertStatus(422);
        vcTap('bad_agree', ['piece' => $id])->assertOk()->assertJsonPath('data.trip.bad.0.said', 'bad');
        vcTap('undo')->assertOk()->assertJsonPath('data.trip.bad.0.answer', 'no')->assertJsonPath('data.trip.bad.0.state', 'asking');
        vcTap('bad_keep', ['piece' => $id])->assertOk()->assertJsonPath('data.trip.can_undo', false);
        expect(app(CustodyCases::class)->needsOwner()->pluck('id')->all())->toBe([$case->id])
            ->and(app(CustodyCases::class)->present($case->fresh())['driver_check'])->toMatchArray(['why' => 'Funciona', 'agency_why' => 'Está abierta', 'photo' => true]);
        vcTap('bad_leave')->assertOk()->assertJsonPath('data.trip.status', 'done');
        vcDecide($case->fresh(), 'send')->assertOk();                          // el dueño: está mala, que se la lleve en el próximo
        expect(BadPiece::find($id))->state->toBe('waiting')->driver_said->toBeNull()->trip_id->toBeNull()->and(vcLedger())->toBeTrue();
    });

    it('si la agencia ya había dicho que está buena y el chofer también, vuelve a la venta sin preguntar a nadie', function () {
        vcPlace();
        $case = vcBad(2, 4);
        vcPiece($case)->update(['agency_said' => 'good']);
        $id = vcPiece($case)->id;
        vcAtCaracas();
        vcTap('bad_say', ['piece' => $id, 'said' => 'good', 'why' => 'No tiene nada roto'])->assertOk();
        vcTap('bad_done', ['piece' => $id, 'photo' => VC_PHOTO])->assertOk()->assertJsonPath('data.trip.bad.0.answer', 'yes');
        expect(vcStock(2, 50))->toBe([7, 0])->and(app(CustodyCases::class)->needsOwner())->toHaveCount(0);
        vcTap('bad_leave')->assertOk()->assertJsonPath('data.trip.status', 'done');
    });

    it('la agencia contesta después de que el chofer se fue, o no contesta: al dueño solo le llega el desacuerdo', function () {
        vcPlace();
        $cases = [vcBad(2, 4), vcBad(2, 4), vcBad(2, 4), vcBad(2, 4)];
        [$si, $no, $callada, $esta] = array_map(fn ($c) => vcPiece($c)->id, $cases);
        vcAtCaracas();
        foreach ([$si, $no, $callada] as $id) {
            vcTap('bad_say', ['piece' => $id, 'said' => 'good', 'why' => 'Funciona'])->assertOk();
            vcTap('bad_done', ['piece' => $id, 'photo' => VC_PHOTO])->assertOk();
        }
        vcTap('bad_say', ['piece' => $esta, 'said' => 'missing'])->assertOk();
        // «Sí, aquí está» con el chofer delante: se la da y la revisa
        vcAnswer(4, $esta, true)->assertOk()->assertJsonPath('message', 'Listo: dásela al chofer.');
        vcTap('bad_leave')->assertStatus(422);
        app(BadPieces::class)->addBag(2, 'Guayas', 1);
        vcTap('bad_say', ['piece' => $esta, 'said' => 'missing'])->assertOk();  // y otra vez no se la dieron: ahora sí, el dueño
        expect(app(CustodyCases::class)->needsOwner()->pluck('id')->all())->toBe([$cases[3]->id]);
        vcTap('bad_leave')->assertOk()->assertJsonPath('data.trip.status', 'done');
        vcAs(5);
        $this->getJson('/api/custody/bad-pieces')->assertOk()->assertJsonPath('data', []);
        vcAnswer(5, $si, true)->assertStatus(403);
        $this->get("/api/custody/bad-pieces/{$si}/photo/driver")->assertStatus(403);
        vcAs(4);
        $this->get("/api/custody/bad-pieces/{$si}/photo/driver")->assertOk();
        vcAnswer(4, $si, true)->assertOk();
        vcAnswer(4, $no, false, 'Le falta el cable')->assertOk()->assertJsonPath('message', 'Gracias. Quedó anotado: lo van a revisar.');
        expect(app(CustodyCases::class)->needsOwner()->pluck('id')->sort()->values()->all())->toBe([$cases[1]->id, $cases[3]->id]);
        // la que no contestó la mira el próximo viaje, desde el principio
        Carbon::setTestNow(now()->addDay());
        vcAtCaracas();
        expect(BadPiece::find($callada))->state->toBe('waiting')->driver_said->toBeNull()->asked_at->toBeNull()
            ->and(app(BadPieces::class)->questionsFor(4))->toHaveCount(0)->and(vcLedger())->toBeTrue();
    });

    it('cosas viejas que no están en el inventario: las recoge en su bolsa y las deja con las malas, sin mover el stock', function () {
        vcAs(1);
        vcPlace();
        $this->postJson('/api/bad-pieces/bags', ['warehouse_id' => 2, 'note' => '1 muñequera y 12 Mavala'])->assertOk()->assertJsonPath('data.waiting.0.pieces.0.bag', true);
        $this->postJson('/api/bad-pieces/bags', ['warehouse_id' => 3, 'note' => 'Guayas'])->assertOk();
        $this->postJson('/api/bad-pieces/' . BadPiece::where('warehouse_id', 3)->value('id') . '/remove-bag')->assertOk();
        $id = BadPiece::where('warehouse_id', 2)->value('id');
        $this->postJson("/api/bad-pieces/{$id}/take-over")->assertStatus(422);
        $moves = DB::table('inventory_movements')->count();
        vcAtCaracas();
        $before = [vcStock(2, 50), DB::table('inventory_movements')->count()];
        vcTap('bad_say', ['piece' => $id, 'said' => 'missing'])->assertOk();
        expect(app(BadPieces::class)->questionsFor(4))->toHaveCount(0);
        vcTap('undo')->assertOk();
        vcTap('bad_done', ['piece' => $id])->assertOk();
        vcTap('undo')->assertOk();
        expect(BadPiece::find($id))->state->toBe('waiting')->driver_said->toBeNull();
        vcTap('bad_done', ['piece' => $id])->assertOk();
        vcTap('arrive')->assertOk();
        vcTap('bad_drop', ['quantity' => 1, 'photo' => VC_PHOTO])->assertOk()->assertJsonPath('data.trip.status', 'done');
        expect([vcStock(2, 50), DB::table('inventory_movements')->count()])->toBe($before);
        vcAs(1);
        $this->postJson('/api/bad-pieces/discard', ['pieces' => [$id]])->assertOk()->assertJsonPath('data.arrived', []);
        expect(DB::table('inventory_movements')->count())->toBe($before[1])->and(vcLedger())->toBeTrue();
    });

    it('si le falta una al dejarlas, el dueño dice cuál; la que estaba buena se manda a una agencia', function () {
        vcPlace();
        $place = (int) BadPieces::place()->id;
        $cases = [vcBad(2, 4), vcBad(2, 4, 60, 601)];
        $t = vcPending(4, 2, [[50, null, 1]]);
        app(DriverTrips::class)->create(20, '2026-12-28', 1, [$t->id], 1);
        vcTap('arrive')->assertOk();
        vcTap('take', ['item' => '50|0', 'quantity' => 1])->assertOk();
        vcTap('leave')->assertOk();
        vcTap('arrive')->assertOk();
        vcTap('hand', ['item' => '50|0'])->assertOk();
        vcCount(4, $t->id, [[50, null, 1]])->assertOk();
        vcTap('next')->assertOk();
        vcTap('bad_ask')->assertOk();
        foreach ($cases as $c) {
            vcTap('bad_say', ['piece' => vcPiece($c)->id, 'said' => 'bad'])->assertOk();
            vcTap('bad_done', ['piece' => vcPiece($c)->id])->assertOk();
        }
        vcTap('arrive')->assertOk();
        vcTap('bad_drop', ['quantity' => 1, 'photo' => VC_PHOTO])->assertOk();
        vcAs(1);
        $this->getJson('/api/bad-pieces')->assertJsonPath('data.arrived.0.said', 1)->assertJsonPath('data.arrived.0.brought', 2)->assertJsonPath('data.arrived.0.photo', true);
        $this->get('/api/bad-pieces/stops/' . DriverTripStop::where('warehouse_id', $place)->value('id') . '/photo')->assertOk();
        // «No llegó: es del chofer»
        [$a, $b] = [vcPiece($cases[0])->id, vcPiece($cases[1])->id];
        $this->postJson("/api/bad-pieces/{$a}/decide", ['decision' => 'driver'])->assertOk();
        expect(vcStock($place, 50))->toBe([0, 0])->and(CustodyCase::where('kind', BadPieces::KIND)->where('driver_id', 20)->value('status'))->toBe('driver');
        // «Está buena, a la venta»: va en camino y la firma la agencia; si se cancela, vuelve a «Piezas malas»
        $this->postJson("/api/bad-pieces/{$b}/decide", ['decision' => 'sell'])->assertStatus(422);
        $this->postJson("/api/bad-pieces/{$b}/decide", ['decision' => 'sell', 'to_warehouse_id' => 3])->assertOk();
        $tr = InventoryTransfer::latest('id')->first();
        expect($tr->status)->toBe('in_transit')->and(vcStock($place, 60))->toBe([0, 0]);
        app(InventoryTransfers::class)->cancel($tr, 'Me equivoqué');
        expect(vcStock($place, 60))->toBe([1, 1])->and(BadPiece::find($b)->state)->toBe('delivered');
        vcAs(1);
        $this->postJson("/api/bad-pieces/{$b}/decide", ['decision' => 'sell', 'to_warehouse_id' => 3])->assertOk();
        app(InventoryTransfers::class)->receive(InventoryTransfer::latest('id')->first()); // (en esta prueba las agencias no cuentan)
        expect(vcStock(3, 60))->toBe([1, 0])->and(vcLedger())->toBeTrue();
    });

    it('entra lo que ya estaba en revisión por otra razón, y no lo que sigue en la calle', function () {
        vcPlace();
        app(OrderStock::class)->intoReview(2, 50, null, 2, 'Pasar a revisión');
        $calle = CustodyCase::create(['kind' => 'return', 'order_id' => DB::table('orders')->insertGetId(['name' => '#77', 'status_id' => 1]), 'agency_id' => 4, 'warehouse_id' => 2,
            'product_id' => 50, 'quantity' => 1, 'status' => 'pending', 'left_at' => now(), 'due_at' => now()->addDay()]);
        app(BadPieces::class)->refresh(2);
        expect(BadPiece::count())->toBe(1);          // una: la otra está en la calle
        $calle->update(['status' => 'returned', 'quantity_back' => 1]);
        app(BadPieces::class)->refresh(2);
        expect(BadPiece::where('state', 'waiting')->count())->toBe(2);
        // el dueño la resuelve por fuera («Revisar»): ya no espera
        app(DefectiveReview::class)->resolve(2, 50, null, 1, 'restock');
        app(BadPieces::class)->refresh(2);
        expect(BadPiece::where('state', 'waiting')->count())->toBe(1)->and(BadPiece::where('outcome', 'resolved')->count())->toBe(1);
    });

    it('cancelar el viaje suelta las que esperan y las del carro las recibe el dueño', function () {
        vcPlace();
        $cases = [vcBad(2, 4), vcBad(2, 4)];
        $t = vcPending(4, 2, [[50, null, 1]]);
        $trip = app(DriverTrips::class)->create(20, '2026-12-28', 1, [$t->id], 1);
        vcTap('arrive')->assertOk();
        vcTap('take', ['item' => '50|0', 'quantity' => 1])->assertOk();
        vcTap('leave')->assertOk();
        vcTap('arrive')->assertOk();
        vcTap('hand', ['item' => '50|0'])->assertOk();
        vcCount(4, $t->id, [[50, null, 1]])->assertOk();
        vcTap('next')->assertOk();
        vcTap('bad_ask')->assertOk();
        vcTap('bad_say', ['piece' => vcPiece($cases[0])->id, 'said' => 'bad'])->assertOk();
        vcTap('bad_done', ['piece' => vcPiece($cases[0])->id])->assertOk();
        // la agencia no puede deshacer lo que ya vio el chofer
        vcAs(1);
        $this->postJson("/api/driver-trips/{$trip->id}/cancel", ['reason' => 'Se dañó el carro'])->assertOk();
        expect(vcPiece($cases[1]))->trip_id->toBeNull()->state->toBe('waiting');
        $this->getJson('/api/bad-pieces')->assertJsonPath('data.carried.0.cancelled', true);
        $this->postJson("/api/bad-pieces/trips/{$trip->id}/received")->assertOk()->assertJsonCount(1, 'data.arrived.0.pieces');
        $this->postJson("/api/bad-pieces/trips/{$trip->id}/received")->assertStatus(422);
    });

    it('sin internet: si recogió lo bueno sin revisar las malas, esas esperan al próximo viaje', function () {
        vcPlace();
        vcBad(2, 4);
        $t = vcPending(2, 4, [[50, null, 2]]);
        app(DriverTrips::class)->create(20, '2026-12-28', 1, [$t->id], 1);
        vcTap('arrive')->assertOk();
        Carbon::setTestNow(now()->addMinutes(30));
        vcTap('take', ['item' => '50|0', 'quantity' => 2, 'ago' => 1200])->assertStatus(200);
        expect(BadPiece::first())->state->toBe('waiting')->trip_id->toBeNull();
    });

    it('el chofer ve la foto de la agencia solo de las piezas de su viaje', function () {
        vcPlace();
        $case = vcBad(2, 4);
        $id = vcPiece($case)->id;
        vcAs(20);
        $this->get("/api/driver/bad-pieces/{$id}/photo")->assertStatus(403);
        vcTrip();
        vcAs(20);
        $this->get("/api/driver/bad-pieces/{$id}/photo")->assertOk();
        vcAs(21);
        $this->get("/api/driver/bad-pieces/{$id}/photo")->assertStatus(403);
        vcAs(4);
        $this->get("/api/driver/bad-pieces/{$id}/photo")->assertStatus(403);
        vcAs(20);
        expect(json_encode($this->getJson('/api/driver/trip')->json('data.trip.bad')))->not->toContain('price')->not->toContain('order')->not->toContain('client');
    });

    it('sin un chofer en una semana, vuelve a salirle al dueño', function () {
        vcPlace();
        $case = vcBad(2, 4);
        expect(app(CustodyCases::class)->needsOwner())->toHaveCount(0);
        Carbon::setTestNow(now()->addDays(8));
        expect(app(CustodyCases::class)->needsOwner()->pluck('id')->all())->toBe([$case->id]);
    });
});

/**
 * El simulador (ficha, punto 10): un mes de viajes al azar, con errores a propósito. Al lado del sistema se llevan las piezas «de verdad»
 * ($real: las que hay en cada bodega). Después de cada toque no puede sobrar ni faltar ninguna, y cuando el dueño decide lo que quedó
 * pendiente, el sistema tiene que decir lo mismo que hay de verdad en cada bodega.
 */
it('simulador: un mes de viajes con errores, y el sistema dice lo que hay de verdad', function (int $seed) {
    mt_srand($seed);
    $chance = fn (int $pct) => mt_rand(1, 100) <= $pct;
    $items = ['50|0' => [50, null], '60|601' => [60, 601], '60|602' => [60, 602]];
    foreach ([[2, 50, null, 25], [3, 50, null, 20], [2, 60, 601, 15], [4, 50, null, 60], [4, 60, 601, 40], [4, 60, 602, 40]] as [$w, $p, $v, $n]) {
        $q = DB::table('inventories')->where(['warehouse_id' => $w, 'product_id' => $p]);
        $q->exists() ? $q->increment('quantity', $n) : DB::table('inventories')->insert(['warehouse_id' => $w, 'product_id' => $p, 'quantity' => $n]);
        if ($v) {
            $q = DB::table('inventory_variants')->where(['warehouse_id' => $w, 'product_id' => $p, 'variant_id' => $v]);
            $q->exists() ? $q->increment('quantity', $n) : DB::table('inventory_variants')->insert(['warehouse_id' => $w, 'product_id' => $p, 'variant_id' => $v, 'quantity' => $n]);
        }
        DB::table('inventory_movements')->insert(['product_id' => $p, 'variant_id' => $v, 'to_warehouse_id' => $w, 'quantity' => $n, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(50)]);
    }
    $sys = fn (int $w, string $i, string $col = 'good') => $items[$i][1]
        ? (int) DB::table('inventory_variants')->where(['warehouse_id' => $w, 'variant_id' => $items[$i][1]])->sum(DB::raw($col === 'good' ? 'quantity - defective_stock' : 'quantity'))
        : (int) DB::table('inventories')->where(['warehouse_id' => $w, 'product_id' => $items[$i][0]])->sum(DB::raw($col === 'good' ? 'quantity - defective_stock' : 'quantity'));
    $real = [];
    foreach ([2, 3, 4] as $w) {
        foreach ($items as $i => $_) {
            $real[$w][$i] = $sys($w, $i);
        }
    }
    $start = collect($items)->map(fn ($x, $i) => collect([2, 3, 4])->sum(fn ($w) => $real[$w][$i]))->all();
    $gone = array_fill_keys(array_keys($items), 0);
    $seen = ['viajes' => 0, 'toques' => 0, 'perdidas' => 0, 'desacuerdos' => 0, 'cancelados' => 0, 'sin firma' => 0, 'deshechos' => 0, 'repetidos' => 0, 'sin internet' => 0, 'segundo conteo' => 0];
    $whole = function (string $when) use (&$start, &$gone, $items, $sys) {
        foreach ($items as $i => $_) {
            $places = [2, 3, 4, 9, (int) BadPieces::place()->id];
            $all = collect($places)->sum(fn ($w) => $sys($w, $i, 'all'));
            if ($all !== $start[$i] - $gone[$i] || collect($places)->contains(fn ($w) => $sys($w, $i, 'all') < 0)) {
                test()->fail("{$when}: de {$i} hay {$all} y tenía que haber " . ($start[$i] - $gone[$i]));
            }
        }
    };
    $agencies = [2 => 4, 3 => 5, 4 => 6];
    // Las piezas malas: de cada una, qué es de verdad (mala, está buena, o no está)
    vcPlace();
    $bin = (int) BadPieces::place()->id;
    $truth = [];
    $out = 0;
    $seen += ['malas' => 0, 'estaban buenas' => 0, 'no se la dieron' => 0, 'mala perdida' => 0, 'botadas' => 0, 'de acuerdo' => 0, 'bolsas' => 0];

    for ($day = 0; $day < 12; $day++) {
        Carbon::setTestNow(Carbon::parse('2026-12-28 08:00:00')->addDays($day * 2 + 1));
        // devoluciones que la agencia dijo que están malas
        foreach ([2, 3, 4] as $w) {
            for ($k = $chance(50) ? mt_rand(1, 2) : 0; $k > 0; $k--) {
                $i = array_rand($items);
                $piece = vcPiece(vcBad($w, $agencies[$w], ...$items[$i]));
                $start[$i]++;
                $truth[$piece->id] = $chance(15) ? 'missing' : ($chance(20) ? 'good' : 'bad');
                $seen['malas']++;
            }
        }
        // cosas viejas que no están en el inventario, en su bolsa
        if ($chance(35)) {
            app(BadPieces::class)->addBag([2, 3, 4][mt_rand(0, 2)], 'Cosas que ya no se venden', 1);
            $seen['bolsas']++;
        }
        // lo que manda el plan: entre dos y cuatro traslados de lo que haya
        $ids = [];
        for ($k = mt_rand(2, 4); $k > 0; $k--) {
            [$from, $to] = [[4, 2], [4, 3], [3, 2], [2, 4], [2, 3], [3, 4]][mt_rand(0, 5)];
            $lines = [];
            foreach ($items as $i => [$p, $v]) {
                $waiting = (int) DB::table('inventory_transfer_lines as l')->join('inventory_transfers as t', 't.id', '=', 'l.transfer_id')->where('t.status', 'pending')
                    ->where('t.from_warehouse_id', $from)->where('l.product_id', $p)->where(fn ($q) => $v ? $q->where('l.variant_id', $v) : $q->whereNull('l.variant_id'))->sum('l.quantity');
                $free = $sys($from, $i) - $waiting;
                if ($free > 0 && $chance(60)) {
                    $lines[] = [$p, $v, mt_rand(1, min(8, $free))];
                }
            }
            if ($lines) {
                $ids[] = vcPending($from, $to, $lines)->id;
            }
        }
        $fits = collect(json_decode(json_encode(app(DriverTrips::class)->candidates()), true))->filter(fn ($c) => !$c['why_not'] && in_array(1, $c['routes'], true))->pluck('id')->all();
        if (!$fits) {
            continue;
        }
        $trip = app(DriverTrips::class)->create(20, now()->toDateString(), 1, $fits, 1);
        $seen['viajes']++;
        $car = array_fill_keys(array_keys($items), 0);   // lo que hay de verdad en el carro
        $asked = [];                                       // lo que la agencia dio de verdad en cada parada
        for ($guard = 0; $guard < 200; $guard++) {
            Carbon::setTestNow(now()->addMinutes(mt_rand(2, 40)));
            $t = json_decode(json_encode(app(DriverTrips::class)->present($trip->fresh())), true); // como le llega al teléfono
            if (in_array($t['status'], ['done', 'cancelled'], true)) {
                break;
            }
            if ($chance(1)) { // se dañó el carro: el dueño cancela y cada agencia recibe a mano lo que iba en camino
                vcAs(1);
                test()->postJson("/api/driver-trips/{$trip->id}/cancel", ['reason' => 'Se dañó el carro'])->assertOk();
                $seen['cancelados']++;
                break;
            }
            $lines = collect($t['lines'])->where('gone', false);
            $stop = vcStop($t);
            $bad = collect($t['bad'])->filter(fn ($b) => $b['stop'] === $stop['id'] && $b['state'] === 'waiting' && !$b['handled'] && !$b['bag']);
            $bag = collect($t['bad'])->first(fn ($b) => $b['stop'] === $stop['id'] && $b['state'] === 'waiting' && !$b['handled'] && $b['bag']);
            $talk = collect($t['bad'])->filter(fn ($b) => $b['stop'] === $stop['id'] && $b['open']);
            $w = (int) DriverTripStop::find($stop['id'])->warehouse_id;
            $drops = $lines->filter(fn ($l) => $l['drop'] === $stop['id'] && $l['left'] && $l['taken'] > 0);
            $picks = $lines->filter(fn ($l) => $l['pickup'] === $stop['id'] && !$l['left']);
            $send = function (string $action, array $d = []) use ($trip, $stop, $chance, &$seen) {
                if ($chance(8)) {
                    $d['ago'] = mt_rand(301, 1200);
                    $seen['sin internet']++;
                }
                $body = $d + ['trip_id' => $trip->id, 'action' => $action, 'stop_id' => $stop['id'], 'key' => 's' . mt_rand() . uniqid()];
                vcAs(20);
                $r = test()->postJson('/api/driver/act', $body);
                $seen['toques']++;
                if ($r->status() === 200 && $chance(10)) { // el mismo toque, mandado dos veces
                    test()->postJson('/api/driver/act', $body)->assertOk();
                    $seen['repetidos']++;
                }

                return $r;
            };
            if (!$stop['arrived']) {
                $send('arrive')->assertOk();
            } elseif ($drops->isNotEmpty() && !$stop['acked']) {
                $left = $drops->firstWhere('handed', false);
                if ($left) {
                    $send('hand', ['item' => $left['item']])->assertOk();
                } elseif ($stop['wait'] === 'signed') {
                    $send('next')->assertOk();
                } elseif ($chance(6)) { // nadie firma: el dueño lo deja seguir, y la agencia cuenta después
                    vcAs(1);
                    test()->postJson("/api/driver-trips/{$trip->id}/act", ['action' => 'next', 'stop_id' => $stop['id'], 'claimed' => true, 'reason' => 'No hay quien firme'])->assertOk();
                    $seen['sin firma']++;
                } else {
                    $tr = InventoryTransfer::where('driver_trip_id', $trip->id)->where('to_warehouse_id', $w)->where('status', 'in_transit')->with('lines')->first();
                    $rows = $tr->lines->map(function ($l) use (&$car) {
                        $i = $l->product_id . '|' . (int) $l->variant_id;

                        return [(int) $l->product_id, $l->variant_id, min((int) $l->quantity, $car[$i]), $i, (int) $l->quantity];
                    })->all();
                    $wrong = $rows;
                    if ($tr->first_count_at === null && $chance(20) && $rows[0][2] > 0) {
                        $wrong[0][2]--; // la agencia se equivoca contando la primera vez
                    }
                    $r = vcCount($agencies[$w], $tr->id, $wrong);
                    if ($r->status() === 422) {
                        $r->assertJsonPath('data.recount', true);
                        $seen['segundo conteo']++;
                        if ($chance(50)) {
                            $send('recounted')->assertOk();
                        }
                        Carbon::setTestNow(now()->addMinutes(2));
                        $r = vcCount($agencies[$w], $tr->id, $rows);
                    }
                    $r->assertOk();
                    foreach ($rows as [, , $n, $i]) {
                        $car[$i] -= $n;
                        $real[$w][$i] += $n;
                    }
                }
            } elseif ($stop['bad_place']) { // las deja; a veces se le perdió una
                $carried = collect($t['bad'])->where('state', 'carried')->pluck('id');
                if ($chance(15)) {
                    $truth[$carried->first()] = 'lost';
                    $seen['mala perdida']++;
                }
                $n = $carried->filter(fn ($id) => $truth[$id] !== 'lost')->count();
                $send('bad_drop', ['quantity' => $n, 'photo' => VC_PHOTO])->assertOk();
                if ($chance(20)) {
                    vcTap('undo')->assertOk();
                    $send('bad_drop', ['quantity' => $n, 'photo' => VC_PHOTO])->assertOk();
                }
            } elseif ($bad->isNotEmpty() && !$stop['bad_asked']) {
                if ($picks->isNotEmpty()) {
                    vcTap('take', ['item' => $picks->first()['item'], 'quantity' => 1])->assertStatus(422);
                }
                $send('bad_ask')->assertOk();
            } elseif ($bad->isNotEmpty()) {
                $b = $bad->first();
                if ($b['said'] === null) {
                    if ($chance(10)) { // tocó el otro botón
                        $send('bad_say', ['piece' => $b['id'], 'said' => $chance(50) ? 'missing' : 'good', 'why' => 'Funciona'])->assertOk();
                        vcTap('undo')->assertOk();
                        $seen['deshechos']++;
                    }
                    $send('bad_say', ['piece' => $b['id'], 'said' => $truth[$b['id']], 'why' => 'Funciona'])->assertOk();
                } else {
                    $send('bad_done', ['piece' => $b['id']] + ($b['said'] === 'good' ? ['photo' => VC_PHOTO] : []))->assertOk();
                    if ($chance(15)) {
                        vcTap('undo')->assertOk();
                        $seen['deshechos']++;
                    }
                }
            } elseif ($talk->isNotEmpty()) { // habla con la agencia: casi siempre contesta, y casi siempre de acuerdo
                foreach ($talk->where('state', 'asking')->whereNull('answer') as $b) {
                    if ($chance(80)) {
                        $ok = $b['said'] === 'good' && $chance(75);
                        vcAnswer($agencies[$w], $b['id'], $ok, $ok ? null : 'No es así')->assertOk();
                        if ($ok) {
                            $real[$w][BadPiece::find($b['id'])->item()]++;
                            $seen['de acuerdo']++;
                        }
                    }
                }
                foreach (BadPiece::whereIn('id', $talk->pluck('id'))->where('state', 'asking')->where('agency_answer', 'no')->pluck('id') as $id) {
                    if ($chance(50)) { // «Tienen razón»: se la lleva
                        $truth[$id] = 'bad';
                        $send('bad_agree', ['piece' => $id])->assertOk();
                    } else {
                        $send('bad_keep', ['piece' => $id])->assertOk();
                    }
                }
                if (BadPiece::where('stop_id', $stop['id'])->where('product_id', '>', 0)->where('state', 'waiting')->whereNull('handled_at')->doesntExist()) {
                    $send('bad_leave')->assertOk();
                    if ($chance(10)) {
                        vcTap('undo')->assertOk();
                        $seen['deshechos']++;
                    }
                }
            } elseif ($bag) { // la bolsa, lo último antes de recoger lo bueno
                $truth[$bag['id']] = 'bag';
                $chance(15) ? $send('bad_say', ['piece' => $bag['id'], 'said' => 'missing'])->assertOk() : $send('bad_done', ['piece' => $bag['id']])->assertOk();
                if ($chance(15)) {
                    vcTap('undo')->assertOk();
                    $seen['deshechos']++;
                }
            } else {
                $next = $picks->first(fn ($l) => $l['taken'] === null && ($stop['expect'][$l['item']] ?? 0) > 0);
                if ($next) {
                    $i = $next['item'];
                    $max = (int) $stop['expect'][$i];
                    $given = $asked[$stop['id']][$i] ??= $chance(20) ? mt_rand(0, $max) : $max; // a veces le dan menos
                    if ($chance(5)) {
                        $send('take', ['item' => $i, 'quantity' => $max + 1])->assertStatus(422); // más de lo pedido: no deja
                    }
                    if ($chance(10)) { // se equivoca de número y toca «Me equivoqué»
                        $send('take', ['item' => $i, 'quantity' => max(0, $given - 1)])->assertOk();
                        vcTap('undo')->assertOk();
                        $seen['deshechos']++;
                    }
                    $send('take', ['item' => $i, 'quantity' => $given])->assertOk();
                } else {
                    $send('leave')->assertOk();
                    $after = collect(app(DriverTrips::class)->present($trip->fresh())['lines'])->filter(fn ($l) => $l['pickup'] === $stop['id']);
                    if ($chance(10) && $after->sum('taken') > 0) { // se arrepiente: las devuelve
                        vcTap('undo')->assertOk();
                        $whole("día {$day}, deshizo la recogida");
                        $seen['deshechos']++;

                        continue; // el teléfono le hace contar otra vez
                    }
                    $took = $lines->filter(fn ($l) => $l['pickup'] === $stop['id'])->groupBy('item')->map(fn ($g) => (int) $g->sum('taken'))->all();
                    foreach ($took as $i => $n) {
                        $real[$w][$i] -= $n;
                        $car[$i] += $n;
                    }
                    // «¿Es así?»: casi siempre sí; a veces la agencia dice que dio una más
                    vcAs($agencies[$w]);
                    $q = collect(test()->getJson('/api/custody/pickups')->json('data'))->firstWhere('id', $stop['id']);
                    if ($q && $chance(80)) {
                        $more = $chance(15) ? collect($q['items'])->first(fn ($x) => $real[$w][$x['item']] > 0 && $sys($w, $x['item']) > 0) : null;
                        $r = test()->postJson("/api/custody/pickups/{$q['id']}/answer", $more
                            ? ['same' => false, 'counts' => collect($q['items'])->map(fn ($x) => ['item' => $x['item'], 'quantity' => $x['quantity'] + ($x['item'] === $more['item'] ? 1 : 0)])->all()]
                            : ['same' => true]);
                        $r->assertOk();
                        $seen['desacuerdos'] += $more ? 1 : 0;
                    }
                    // en la carretera se pierde alguna
                    foreach ($items as $i => $_) {
                        if ($car[$i] > 0 && $chance(6)) {
                            $car[$i]--;
                            $seen['perdidas']++;
                        }
                    }
                }
            }
            $whole("día {$day}, paso {$guard}");
        }
        expect($guard)->toBeLessThan(200);
        // lo que quedó sin contar (canceló o no había quien firmara): cada agencia lo cuenta después, y vale a la primera o a la segunda
        foreach (InventoryTransfer::where('status', 'in_transit')->with('lines')->get() as $tr) {
            Carbon::setTestNow(now()->addMinutes(5));
            $rows = $tr->lines->map(fn ($l) => [(int) $l->product_id, $l->variant_id, min((int) $l->quantity, $car[$l->product_id . '|' . (int) $l->variant_id]), $l->product_id . '|' . (int) $l->variant_id])->all();
            if (vcCount($agencies[$tr->to_warehouse_id], $tr->id, $rows)->status() === 422) {
                Carbon::setTestNow(now()->addMinutes(2));
                vcCount($agencies[$tr->to_warehouse_id], $tr->id, $rows)->assertOk();
            }
            foreach ($rows as [, , $n, $i]) {
                $car[$i] -= $n;
                $real[$tr->to_warehouse_id][$i] += $n;
            }
        }
        expect(array_sum($car))->toBe(0);
        // las malas: el dueño decide las que no estaban o estaban buenas, y las que llegaron
        vcAs(1);
        test()->postJson("/api/bad-pieces/trips/{$trip->id}/received");
        foreach (BadPiece::where('state', 'owner')->get() as $b) {
            $case = CustodyCase::find($b->custody_case_id);
            $i = $b->item();
            expect($b->driver_said)->toBe($truth[$b->id]);
            vcDecide($case, $b->driver_said === 'good' ? 'found' : 'lost')->assertOk();
            if ($b->driver_said === 'good') {
                $real[$b->warehouse_id][$i]++;
                $seen['estaban buenas']++;
            } else {
                $gone[$i]++;
                $out++;
                $seen['no se la dieron']++;
            }
        }
        foreach (BadPiece::where('state', 'delivered')->get() as $b) {
            if ($b->isBag()) { // no mueve el inventario
                test()->postJson('/api/bad-pieces/discard', ['pieces' => [$b->id]])->assertOk();

                continue;
            }
            $lost = $truth[$b->id] === 'lost';
            ($lost ? test()->postJson("/api/bad-pieces/{$b->id}/decide", ['decision' => 'driver']) : test()->postJson('/api/bad-pieces/discard', ['pieces' => [$b->id]]))->assertOk();
            $gone[$b->item()]++;
            $out++;
            $seen['botadas'] += $lost ? 0 : 1;
        }
        // el dueño decide: lo que se perdió es del chofer; en un desacuerdo la pieza nunca salió: «Apareció»
        foreach (CustodyCase::whereNotIn('status', ['found', 'driver'])->whereNotIn('kind', ['return', BadPieces::KIND])->get() as $case) {
            $lost = $case->kind !== 'pickup_short';
            expect($case->driver_id)->toBe(20)->and(app(CustodyCases::class)->decide($case, $lost ? 'driver' : 'found', 1)['ok'])->toBeTrue();
            $gone[$case->product_id . '|' . (int) $case->variant_id] += $lost ? (int) $case->quantity : 0;
        }
        $whole("día {$day}, decidido");
        // en revisión queda, en cada bodega, justo lo que espera al chofer
        foreach ([2, 3, 4] as $w) {
            foreach ($items as $i => [$p, $v]) {
                expect($sys($w, $i, 'all') - $sys($w, $i))->toBe(BadPiece::whereIn('state', ['waiting', 'asking'])->where('warehouse_id', $w)->where('product_id', $p)
                    ->when($v, fn ($q) => $q->where('variant_id', $v))->count());
            }
        }
        expect($sys($bin, '50|0', 'all') + $sys($bin, '60|601', 'all') + $sys($bin, '60|602', 'all'))->toBe(0);
        foreach ([2, 3, 4] as $w) {
            foreach ($items as $i => $_) {
                if ($sys($w, $i) !== $real[$w][$i]) {
                    test()->fail("día {$day}: en la bodega {$w} el sistema dice {$sys($w, $i)} de {$i} y hay {$real[$w][$i]}");
                }
            }
        }
        expect($sys(9, '50|0', 'all') + $sys(9, '60|601', 'all') + $sys(9, '60|602', 'all'))->toBe(0)->and(vcLedger())->toBeTrue()
            ->and(InventoryTransfer::whereNotNull('driver_trip_id')->whereIn('status', ['pending', 'in_transit'])->count())->toBe(0);
        InventoryTransfer::where('status', 'pending')->update(['status' => 'cancelled']);
    }
    expect(array_sum($gone))->toBe($seen['perdidas'] + $out)->and($seen['botadas'])->toBeGreaterThan(0)->and($seen['viajes'])->toBeGreaterThan(5);
    if (getenv('SIM')) {
        fwrite(STDERR, "\n" . json_encode(['semilla' => $seed] + $seen, JSON_UNESCAPED_UNICODE) . "\n");
    }
})->with(getenv("SIM") ? (getenv("SIM") === "1" ? range(1, 6) : [(int) getenv("SIM")]) : [1, 2]); // SIM=1 corre los seis meses; SIM=7, solo el mes 7 (para correr varios a la vez)
