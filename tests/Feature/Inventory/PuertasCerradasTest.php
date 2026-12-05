<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\InventoryMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\Inventory\LedgerCheck;
use App\Services\InventoryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// .200 (dueño, 05/12/2026: "no quiero que nunca haya diferencias entre lo que tiene la agencia y lo que dice el sistema,
// porque ahí me pueden robar"): solo el Admin mueve stock a mano, los caminos viejos ya no se usan, lo que está en revisión
// no sale, el historial no se cambia, todo deja rastro y cada noche se revisa que el inventario cuadre.

beforeEach(function () {
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('users', function ($t) {
        $t->id();
        $t->string('names');
        $t->string('surnames')->default('');
        $t->string('email')->unique();
        $t->string('password')->default('x');
        $t->unsignedBigInteger('role_id')->nullable();
        $t->timestamp('deactivated_at')->nullable();
        $t->timestamps();
    });
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title')->nullable(), $t->string('name')->nullable(), $t->string('showable_name')->nullable(),
        $t->integer('stock')->default(0), $t->timestamps()]);
    Schema::create('product_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('title'), $t->string('key'),
        $t->boolean('is_active')->default(true), $t->timestamps()]);
    Schema::create('warehouse_types', fn ($t) => [$t->id(), $t->string('code'), $t->string('name')->nullable(), $t->timestamps()]);
    Schema::create('warehouses', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_type_id')->default(1), $t->unsignedBigInteger('user_id')->nullable(),
        $t->unsignedBigInteger('city_id')->nullable(), $t->string('code')->unique(), $t->string('name'), $t->text('description')->nullable(), $t->string('location')->nullable(),
        $t->boolean('is_active')->default(true), $t->boolean('is_main')->default(false), $t->timestamps()]);
    Schema::create('inventories', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('product_id'), $t->integer('quantity')->default(0),
        $t->integer('reserved_stock')->default(0), $t->integer('defective_stock')->default(0), $t->integer('blocked_stock')->default(0), $t->timestamps()]);
    Schema::create('inventory_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id'),
        $t->integer('quantity')->default(0), $t->integer('defective_stock')->default(0), $t->timestamps()]);
    Schema::create('inventory_movements', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id')->nullable(),
        $t->unsignedBigInteger('from_warehouse_id')->nullable(), $t->unsignedBigInteger('to_warehouse_id')->nullable(), $t->integer('quantity'), $t->string('size')->nullable(),
        $t->string('movement_type'), $t->string('status')->default('completed'), $t->string('reference_type')->nullable(), $t->unsignedBigInteger('reference_id')->nullable(),
        $t->unsignedBigInteger('user_id')->nullable(), $t->text('notes')->nullable(), $t->json('details')->nullable(), $t->string('reason')->nullable(),
        $t->unsignedBigInteger('trip_id')->nullable(), $t->timestamps()]);
    Schema::create('inventory_transfers', fn ($t) => [$t->id(), $t->unsignedBigInteger('from_warehouse_id'), $t->unsignedBigInteger('to_warehouse_id'),
        $t->string('status')->default('in_transit'), $t->timestamps()]);
    Schema::create('inventory_audit_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('action'), $t->string('entity_type'),
        $t->unsignedBigInteger('entity_id')->nullable(), $t->json('before')->nullable(), $t->json('after')->nullable(), $t->string('reason', 500)->nullable(), $t->timestamp('created_at')->nullable()]);

    DB::table('roles')->insert([['id' => 1, 'description' => 'Admin'], ['id' => 2, 'description' => 'Gerente'], ['id' => 3, 'description' => 'Master'], ['id' => 4, 'description' => 'Agencia']]);
    DB::table('users')->insert([
        ['id' => 1, 'names' => 'Dueño', 'email' => 'a@x', 'role_id' => 1], ['id' => 2, 'names' => 'Gerente', 'email' => 'g@x', 'role_id' => 2],
        ['id' => 3, 'names' => 'Master', 'email' => 'm@x', 'role_id' => 3], ['id' => 4, 'names' => 'PYP', 'email' => 'p@x', 'role_id' => 4],
    ]);
    DB::table('warehouse_types')->insert([['id' => 1, 'code' => 'MAIN'], ['id' => 2, 'code' => 'AGENCY'], ['id' => 3, 'code' => 'TRANSIT']]);
    DB::table('warehouses')->insert([
        ['id' => 1, 'warehouse_type_id' => 1, 'code' => 'MAIN-001', 'name' => 'Almacén Principal', 'is_main' => true, 'user_id' => null, 'city_id' => null, 'is_active' => true],
        ['id' => 2, 'warehouse_type_id' => 2, 'code' => 'AG-PYP', 'name' => 'Bodega Agencia: PYP', 'is_main' => false, 'user_id' => 4, 'city_id' => 1, 'is_active' => true],
        ['id' => 9, 'warehouse_type_id' => 3, 'code' => Warehouse::TRANSIT_CODE, 'name' => 'En tránsito', 'is_main' => false, 'user_id' => null, 'city_id' => null, 'is_active' => false],
    ]);
    (new ReflectionProperty(Warehouse::class, 'transitId'))->setValue(null, null);
    DB::table('products')->insert(['id' => 50, 'title' => 'Cervimax']);
    DB::table('inventory_transfers')->insert(['id' => 1, 'from_warehouse_id' => 1, 'to_warehouse_id' => 2]);
    DB::table('product_variants')->insert([['id' => 501, 'product_id' => 50, 'title' => 'S', 'key' => 's'], ['id' => 502, 'product_id' => 50, 'title' => 'M', 'key' => 'm']]);
    $this->withoutMiddleware(EnforceAgencyChatGate::class);
});

/** El stock del producto 50 en un almacén: total, en revisión y, si se dice, por talla [variant => [cantidad, en revisión]]. */
function stockDe(int $warehouse, int $total, int $review = 0, array $sizes = []): void
{
    DB::table('inventories')->insert(['warehouse_id' => $warehouse, 'product_id' => 50, 'quantity' => $total, 'defective_stock' => $review]);
    foreach ($sizes as $variant => [$qty, $rev]) {
        DB::table('inventory_variants')->insert(['warehouse_id' => $warehouse, 'product_id' => 50, 'variant_id' => $variant, 'quantity' => $qty, 'defective_stock' => $rev]);
    }
}

describe('solo el Admin mueve stock a mano', function () {
    it('la agencia, el Gerente y el Master reciben "no permitido" en cada camino; el Admin puede', function (int $user) {
        stockDe(2, 10);
        Sanctum::actingAs(User::find($user));
        $calls = [
            ['post', '/api/inventory-movements/in', ['product_id' => 50, 'to_warehouse_id' => 2, 'quantity' => 1]],
            ['post', '/api/inventory-movements/out', ['product_id' => 50, 'from_warehouse_id' => 2, 'quantity' => 1]],
            ['post', '/api/inventory-movements/adjust', ['product_id' => 50, 'warehouse_id' => 2, 'new_quantity' => 3, 'reason' => 'count_error']],
            ['post', '/api/inventory-movements/transfer', ['product_id' => 50, 'from_warehouse_id' => 2, 'to_warehouse_id' => 1, 'quantity' => 1]],
            ['post', '/api/inventory-transfers', ['from_warehouse_id' => 2, 'to_warehouse_id' => 1, 'lines' => [['product_id' => 50, 'quantity' => 1]]]],
            ['post', '/api/inventory-transfers/1/receive', []],
            ['put', '/api/warehouses/2', ['user_id' => 3, 'is_active' => false, 'is_main' => true]],
            ['post', '/api/warehouses', ['warehouse_type_id' => 1, 'code' => 'NUEVO', 'name' => 'Nuevo']],
            ['post', '/api/inventory/defective/intake', ['warehouse_id' => 2, 'product_id' => 50, 'quantity' => 1, 'reason' => 'rota']],
        ];
        foreach ($calls as [$method, $url, $body]) {
            expect($this->{$method . 'Json'}($url, $body)->status())->toBe(403, "{$method} {$url}");
        }
        expect(DB::table('inventories')->where('warehouse_id', 2)->value('quantity'))->toBe(10)
            ->and(DB::table('inventory_movements')->count())->toBe(0)
            ->and(DB::table('warehouses')->where('id', 2)->first())->user_id->toBe(4)->is_active->toBe(1)->is_main->toBe(0);
    })->with(['Agencia' => 4, 'Gerente' => 2, 'Master' => 3]);

    it('el Admin sí: entrada y salida, y quedan en la Auditoría con el almacén, el producto y la cantidad', function () {
        Sanctum::actingAs(User::find(1));
        $this->postJson('/api/inventory-movements/in', ['product_id' => 50, 'to_warehouse_id' => 2, 'quantity' => 5, 'notes' => 'llegó'])->assertCreated();
        $this->postJson('/api/inventory-movements/out', ['product_id' => 50, 'from_warehouse_id' => 2, 'quantity' => 2])->assertCreated();

        expect(DB::table('inventories')->where('warehouse_id', 2)->value('quantity'))->toBe(3);
        $audit = DB::table('inventory_audit_logs')->orderBy('id')->get();
        expect($audit->pluck('action')->all())->toBe(['stock_in', 'stock_out'])
            ->and(json_decode($audit[0]->after, true))->toMatchArray(['product_id' => 50, 'warehouse_id' => 2, 'quantity' => 5])
            ->and($audit[0]->reason)->toBe('llegó')
            ->and($audit[0]->user_id)->toBe(1);
    });

    it('una referencia mandada desde afuera se ignora: el movimiento queda sin referencia', function () {
        Sanctum::actingAs(User::find(1));
        $this->postJson('/api/inventory-movements/in', ['product_id' => 50, 'to_warehouse_id' => 2, 'quantity' => 2, 'reference_type' => 'Order', 'reference_id' => 77])->assertCreated();

        expect(DB::table('inventory_movements')->first())->reference_type->toBeNull()->reference_id->toBeNull();
    });
});

it('los caminos viejos contestan "Ya no se usa" y no mueven nada', function () {
    stockDe(1, 10);
    Sanctum::actingAs(User::find(1));
    $retired = [
        ['post', '/api/purchase-orders'], ['post', '/api/purchase-orders/1/receive'], ['post', '/api/purchase-orders/1/status'],
        ['put', '/api/purchase-orders/1'], ['post', '/api/purchase-orders/1/cancel'],
        ['post', '/api/stock/movements'], ['post', '/api/stock/adjust'], ['put', '/api/products/50/stock'], ['put', '/api/scm/inventory/1'],
        ['post', '/api/inventory-movements/1/confirm'], ['post', '/api/inventory-movements/1/reject'],
        ['post', '/api/deliverer/stock/assign'], ['post', '/api/deliverer/stock/return'], ['post', '/api/deliverer/stock/open'],
        ['post', '/api/deliverer/stock/add-items'], ['post', '/api/deliverer/stock/deliver'], ['post', '/api/deliverer/stock/close'],
        ['post', '/api/deliverers/5/stock/assign'], ['post', '/api/deliverers/5/stock/return'], ['put', '/api/inventory/50/adjust'],
    ];
    foreach ($retired as [$method, $url]) {
        $response = $this->{$method . 'Json'}($url, ['quantity' => 3, 'product_id' => 50]);
        expect($response->status())->toBe(410, "{$method} {$url}")
            ->and($response->json('message'))->toStartWith('Ya no se usa');
    }
    expect(DB::table('inventories')->where('warehouse_id', 1)->value('quantity'))->toBe(10)
        ->and(DB::table('inventory_movements')->count())->toBe(0);
});

describe('lo que está en revisión no sale', function () {
    it('una salida o un traslado solo sacan lo vendible (antes las piezas en revisión llegaban al destino como vendibles)', function () {
        stockDe(1, 5, 3);
        $inventory = app(InventoryService::class);

        expect(fn () => $inventory->removeStock(50, 1, 3))->toThrow(Exception::class, 'Hay 3 en revisión: no pueden salir. Para sacar hay 2.')
            ->and(fn () => $inventory->transitMove(50, 1, Warehouse::transitId(), 3, null, 1, null, []))->toThrow(Exception::class, 'Hay 3 en revisión');

        $inventory->removeStock(50, 1, 2);
        expect(DB::table('inventories')->where('warehouse_id', 1)->first())->quantity->toBe(3)->defective_stock->toBe(3);
    });

    it('por talla igual: de una talla solo sale lo que no está en revisión', function () {
        stockDe(1, 6, 2, [501 => [4, 2], 502 => [2, 0]]);

        expect(fn () => app(InventoryService::class)->removeStock(50, 1, 3, 1, null, null, null, [501 => 3]))
            ->toThrow(Exception::class, 'Stock insuficiente de S: hay 2 para sacar (2 en revisión).');
        app(InventoryService::class)->removeStock(50, 1, 2, 1, null, null, null, [501 => 2]);
        expect(DB::table('inventory_variants')->where('variant_id', 501)->value('quantity'))->toBe(2);
    });

    it('un ajuste no deja el total ni una talla por debajo de lo que está en revisión (el "−6" de Cervimax en Dalgo)', function () {
        stockDe(2, 6, 6, [501 => [6, 6]]);
        $inventory = app(InventoryService::class);

        expect(fn () => $inventory->adjustStock(50, 2, 0, 1, 'conteo'))->toThrow(Exception::class, 'Hay 6 en revisión: el total no puede quedar en menos')
            ->and(fn () => $inventory->adjustStock(50, 2, 8, 1, 'conteo', [501 => 4]))->toThrow(Exception::class, 'De S hay 6 en revisión');

        $inventory->adjustStock(50, 2, 8, 1, 'conteo', [501 => 6, 502 => 2]);
        expect(DB::table('inventories')->where('warehouse_id', 2)->value('quantity'))->toBe(8);
    });
});

it('el historial de movimientos no se cambia ni se borra (solo su viaje de traslado)', function () {
    $movement = InventoryMovement::create(['product_id' => 50, 'to_warehouse_id' => 1, 'quantity' => 4, 'movement_type' => 'in', 'notes' => 'compra']);

    expect(fn () => $movement->update(['quantity' => 40]))->toThrow(LogicException::class, 'no se cambia')
        ->and(fn () => $movement->update(['notes' => 'otra cosa']))->toThrow(LogicException::class)
        ->and(fn () => $movement->delete())->toThrow(LogicException::class, 'no se borra');

    $movement->refresh()->update(['trip_id' => 7]);
    expect(DB::table('inventory_movements')->first())->quantity->toBe(4)->notes->toBe('compra')->trip_id->toBe(7);
});

it('un solo almacén principal, y cada cambio de un almacén queda en la Auditoría con el antes y el después', function () {
    Sanctum::actingAs(User::find(1));
    $this->putJson('/api/warehouses/2', ['is_main' => true])->assertOk();

    expect(DB::table('warehouses')->where('is_main', true)->pluck('id')->all())->toBe([2]);
    $log = DB::table('inventory_audit_logs')->where('action', 'warehouse_updated')->first();
    expect(json_decode($log->before, true)['is_main'])->toBeFalsy()
        ->and(json_decode($log->after, true)['is_main'])->toBeTruthy();
});

describe('la revisión de la noche', function () {
    it('encuentra el libro que no cuadra, lo que está en revisión de más, las tallas de más, los negativos y la agencia sin ciudad', function () {
        // El principal: 10 en el sistema, pero sus movimientos suman 8
        stockDe(1, 10);
        DB::table('inventory_movements')->insert(['product_id' => 50, 'to_warehouse_id' => 1, 'quantity' => 8, 'movement_type' => 'in', 'created_at' => now()]);
        // PYP: total 0 con 6 en revisión; las tallas suman 3
        stockDe(2, 0, 6, [501 => [3, 0]]);
        DB::table('warehouses')->where('id', 2)->update(['city_id' => null]);

        $kinds = collect(app(LedgerCheck::class)->findings())->map(fn ($f) => strtok($f['key'], '|'))->countBy()->all();
        expect($kinds)->toEqualCanonicalizing(['ledger' => 1, 'review' => 1, 'sizes' => 1, 'city' => 1]);
    });

    it('avisa lo nuevo una sola vez; si sigue igual no se repite, y si empeora vuelve a salir en Tu día', function () {
        stockDe(1, 10);
        $check = app(LedgerCheck::class);

        expect($check->run())->toHaveCount(1)
            ->and($check->latest())->toHaveCount(1)
            ->and($check->run())->toBe([]);

        DB::table('inventories')->where('warehouse_id', 1)->update(['quantity' => 12]);
        $again = $check->run();
        expect($again)->toHaveCount(1)
            ->and($again[0]['text'])->toContain('El sistema dice 12');

        $hoy = now()->toDateString();
        $occurrence = ReminderRules::occurrence('inventory_ledger', $hoy, $hoy, ['inventory_ledger' => $check->latest()]);
        expect($occurrence['hidden'] ?? false)->toBeFalse()
            ->and($occurrence['title'])->toBe('El libro del inventario: 1 cosa nueva no cuadra')
            ->and($occurrence['lines'][0])->toMatchArray(['label' => 'Almacén Principal · Cervimax', 'value' => 'el libro']);
        expect(ReminderRules::occurrence('inventory_ledger', $hoy, $hoy, ['inventory_ledger' => []])['hidden'] ?? false)->toBeTrue();
    });

    it('con todo en orden no avisa nada', function () {
        DB::table('inventory_movements')->insert(['product_id' => 50, 'to_warehouse_id' => 1, 'quantity' => 4, 'movement_type' => 'in', 'created_at' => now()]);
        stockDe(1, 4, 1, [501 => [3, 1]]);

        expect(app(LedgerCheck::class)->run())->toBe([]);
        $this->artisan('inventory:audit --check')->expectsOutputToContain('Nada nuevo')->assertSuccessful();
    });
});
