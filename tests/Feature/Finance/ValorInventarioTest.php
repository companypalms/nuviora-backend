<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// Un solo valor del inventario (dueño, 14/12/2026: diseno-11, «dos valor del inventario que no se calculan igual»): Inventario ›
// «Valoración» muestra el mismo número que Finanzas › «Inventario»: lo que queda de cada lote, a su costo más su transporte (y
// los costos de traer su compra). Ya no lee las viejas «Órdenes de compra» (sin esas tablas, nada se rompe). Lo que está en
// revisión va aparte. En «Rentabilidad por producto», un producto sin stock toma el costo de su última compra.

beforeEach(function () {
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('users', fn ($t) => [$t->id(), $t->string('names'), $t->string('email')->nullable(), $t->string('password')->default('x'),
        $t->unsignedBigInteger('role_id')->nullable(), $t->timestamp('deactivated_at')->nullable(), $t->timestamps()]);
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title')->nullable(), $t->string('name')->nullable(), $t->string('showable_name')->nullable(),
        $t->string('sku')->nullable(), $t->decimal('price', 10, 2)->default(0), $t->decimal('cost_usd', 10, 2)->nullable(), $t->timestamps()]);
    Schema::create('product_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('title'), $t->timestamps()]);
    Schema::create('warehouses', fn ($t) => [$t->id(), $t->string('name'), $t->unsignedBigInteger('city_id')->nullable(), $t->timestamps()]);
    Schema::create('inventories', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('product_id'), $t->integer('quantity')->default(0),
        $t->integer('defective_stock')->default(0), $t->timestamps()]);
    Schema::create('inventory_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id'),
        $t->integer('quantity')->default(0), $t->integer('defective_stock')->default(0), $t->timestamps()]);
    Schema::create('inventory_movements', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('movement_type'), $t->string('reference_type')->nullable(),
        $t->unsignedBigInteger('user_id')->nullable(), $t->text('notes')->nullable(), $t->integer('quantity')->default(0), $t->timestamps()]);
    Schema::create('suppliers', fn ($t) => [$t->id(), $t->string('name'), $t->timestamps()]);
    Schema::create('inventory_purchases', fn ($t) => [$t->id(), $t->unsignedBigInteger('supplier_id')->nullable(), $t->timestamps()]);
    Schema::create('inventory_lots', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id')->nullable(), $t->string('kind', 20),
        $t->unsignedBigInteger('purchase_id')->nullable(), $t->unsignedBigInteger('source_movement_id')->nullable(), $t->integer('initial_quantity')->default(0),
        $t->decimal('unit_cost_usd', 12, 4)->nullable(), $t->string('cost_source', 20)->nullable(), $t->dateTime('received_at'), $t->string('notes', 500)->nullable(), $t->timestamps()]);
    Schema::create('inventory_lot_layers', fn ($t) => [$t->id(), $t->unsignedBigInteger('lot_id'), $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('product_id'),
        $t->unsignedBigInteger('variant_id')->nullable(), $t->string('state', 10)->default('available'), $t->integer('quantity')->default(0), $t->integer('opening_quantity')->default(0),
        $t->decimal('landed_cost_per_unit', 12, 4)->default(0), $t->unsignedBigInteger('parent_layer_id')->nullable(), $t->unsignedBigInteger('created_by_movement_id')->nullable(), $t->timestamps()]);
    Schema::create('inventory_lot_allocations', fn ($t) => [$t->id(), $t->unsignedBigInteger('inventory_movement_id')->nullable(), $t->unsignedBigInteger('layer_id')->nullable(),
        $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id')->nullable(), $t->integer('quantity'),
        $t->boolean('is_opening')->default(false), $t->string('reference_type')->nullable(), $t->unsignedBigInteger('reference_id')->nullable(), $t->timestamps()]);
    Schema::create('inventory_transfer_trips', fn ($t) => [$t->id(), $t->date('trip_date'), $t->integer('units')->default(0), $t->decimal('total_usd', 14, 2)->default(0),
        $t->timestamp('voided_at')->nullable(), $t->timestamps()]);

    DB::table('roles')->insert([['id' => 1, 'description' => 'Admin'], ['id' => 2, 'description' => 'Gerente'], ['id' => 3, 'description' => 'Vendedor']]);
    DB::table('users')->insert([['id' => 1, 'names' => 'Dueño', 'role_id' => 1], ['id' => 2, 'names' => 'Gerente', 'role_id' => 2], ['id' => 3, 'names' => 'Ana', 'role_id' => 3]]);
    DB::table('warehouses')->insert([['id' => 1, 'name' => 'Almacén Principal'], ['id' => 2, 'name' => 'Almacén Valencia']]);
    DB::table('products')->insert([
        ['id' => 60, 'title' => 'Comprimax', 'sku' => 'CMX', 'price' => 25],
        ['id' => 61, 'title' => 'Solo Brillo', 'sku' => 'SB', 'price' => 4],
        ['id' => 62, 'title' => 'Faja', 'sku' => 'FJ', 'price' => 12],
    ]);
    DB::table('inventory_lots')->insert([
        ['id' => 1, 'product_id' => 60, 'kind' => 'purchase', 'unit_cost_usd' => 5, 'cost_source' => 'purchase', 'received_at' => '2026-12-01 10:00:00', 'initial_quantity' => 12],
        ['id' => 2, 'product_id' => 61, 'kind' => 'purchase', 'unit_cost_usd' => 2, 'cost_source' => 'purchase', 'received_at' => '2026-12-02 10:00:00', 'initial_quantity' => 5],
        // la Faja: se vendió toda; su última compra fue a $3
        ['id' => 3, 'product_id' => 62, 'kind' => 'purchase', 'unit_cost_usd' => 3, 'cost_source' => 'purchase', 'received_at' => '2026-12-03 10:00:00', 'initial_quantity' => 4],
    ]);
    DB::table('inventory_lot_layers')->insert([
        ['lot_id' => 1, 'warehouse_id' => 1, 'product_id' => 60, 'state' => 'available', 'quantity' => 10, 'landed_cost_per_unit' => 0.5],
        ['lot_id' => 1, 'warehouse_id' => 1, 'product_id' => 60, 'state' => 'review', 'quantity' => 2, 'landed_cost_per_unit' => 0],
        ['lot_id' => 2, 'warehouse_id' => 2, 'product_id' => 61, 'state' => 'available', 'quantity' => 5, 'landed_cost_per_unit' => 0],
        ['lot_id' => 3, 'warehouse_id' => 1, 'product_id' => 62, 'state' => 'available', 'quantity' => 0, 'landed_cost_per_unit' => 0],
    ]);
    // el stock de las agencias (la tabla de siempre) dice otra cosa: «Valoración» ya no lo usa para el valor
    DB::table('inventories')->insert([['warehouse_id' => 1, 'product_id' => 60, 'quantity' => 12, 'defective_stock' => 2], ['warehouse_id' => 2, 'product_id' => 61, 'quantity' => 5, 'defective_stock' => 0]]);
    $this->withoutMiddleware(EnforceAgencyChatGate::class);
    Sanctum::actingAs(User::find(1));
});

it('Finanzas › «Inventario» sigue igual: el valor por lotes, con su transporte, y lo que está en revisión aparte', function () {
    $r = $this->getJson('/api/finance/inventory')->assertOk();

    expect($r->json('totals'))->toEqual(['units' => 15, 'value' => 65, 'logistics' => 5, 'without_cost_units' => 0, 'review_units' => 2, 'review_value' => 10])
        ->and($r->json('products'))->toEqual([
            ['product_id' => 60, 'product' => 'Comprimax', 'units' => 10, 'value' => 55, 'logistics' => 5, 'avg_unit_cost' => 5.5, 'without_cost_units' => 0,
                'review_units' => 2, 'review_value' => 10],
            ['product_id' => 61, 'product' => 'Solo Brillo', 'units' => 5, 'value' => 10, 'logistics' => 0, 'avg_unit_cost' => 2, 'without_cost_units' => 0,
                'review_units' => 0, 'review_value' => 0],
        ])
        ->and($r->json('warehouses'))->toEqual([['warehouse_id' => 1, 'warehouse' => 'Almacén Principal', 'units' => 10, 'value' => 55],
            ['warehouse_id' => 2, 'warehouse' => 'Almacén Valencia', 'units' => 5, 'value' => 10]]);
});

it('«Valoración» dice el mismo valor que Finanzas, por almacén y por producto, con el costo de los lotes', function () {
    $r = $this->getJson('/api/reports/inventory-valuation')->assertOk();

    expect($r->json('summary'))->toMatchArray(['total_value_usd' => 65, 'review_value_usd' => 10, 'without_cost_units' => 0, 'total_units' => 15,
        'total_products' => 2, 'total_warehouses' => 2])
        ->and($r->json('summary'))->not->toHaveKeys(['products_with_po_cost', 'products_with_manual_cost'])
        ->and($r->json('summary.total_value_usd'))->toEqual($this->getJson('/api/finance/inventory')->json('totals.value'))
        ->and(collect($r->json('rows'))->map(fn ($x) => [$x['product_name'], $x['warehouse_name'], $x['quantity'], $x['effective_cost_usd'], $x['total_value_usd'], $x['cost_source']])->all())
        ->toEqual([['Comprimax', 'Almacén Principal', 10, 5.5, 55, 'lots'], ['Solo Brillo', 'Almacén Valencia', 5, 2, 10, 'lots']])
        // el margen, como antes: precio de venta menos el costo
        ->and(collect($r->json('rows'))->firstWhere('product_id', 60))->toMatchArray(['sale_price_usd' => 25, 'margin_usd' => 19.5, 'margin_pct' => 78, 'sku' => 'CMX'])
        ->and($r->json('by_warehouse'))->toEqual([
            ['warehouse_name' => 'Almacén Principal', 'total_products' => 1, 'total_units' => 10, 'total_value_usd' => 55],
            ['warehouse_name' => 'Almacén Valencia', 'total_products' => 1, 'total_units' => 5, 'total_value_usd' => 10],
        ]);
});

it('«Rentabilidad por producto»: con stock, el costo de sus lotes; sin stock, el de su última compra', function () {
    $rows = collect($this->getJson('/api/reports/profitability')->assertOk()->json('data'))->keyBy('product_id');

    expect($rows[60])->toMatchArray(['total_stock' => 10, 'effective_cost_usd' => 5.5, 'cost_source' => 'lots', 'total_value_usd' => 55, 'margin_usd' => 19.5, 'margin_pct' => 78])
        ->and($rows[61])->toMatchArray(['total_stock' => 5, 'effective_cost_usd' => 2, 'cost_source' => 'lots', 'total_value_usd' => 10, 'margin_pct' => 50])
        ->and($rows[62])->toMatchArray(['total_stock' => 0, 'effective_cost_usd' => 3, 'cost_source' => 'last_purchase', 'total_value_usd' => 0, 'margin_usd' => 9])
        // el valor total de la tabla es el de Finanzas
        ->and($rows->sum('total_value_usd'))->toEqual(65);

    // un producto sin stock y sin compras: sin costo (no se inventa)
    DB::table('products')->insert(['id' => 63, 'title' => 'Nuevo', 'price' => 9]);
    $new = collect($this->getJson('/api/reports/profitability')->json('data'))->firstWhere('product_id', 63);
    expect($new)->toMatchArray(['effective_cost_usd' => 0, 'cost_source' => null, 'margin_pct' => null, 'margin_usd' => null]);
});

it('el costo y el margen promedian solo lo que tiene costo; lo que no tiene costo se avisa y el valor no cambia', function () {
    // Revisión (16/12/2026): 10 Tablas a $5 y 10 del corte sin costo no son «$2,50 cada una» (eso infla el margen)
    DB::table('products')->insert([['id' => 64, 'title' => 'Tabla', 'sku' => 'TB', 'price' => 20], ['id' => 65, 'title' => 'Viejo', 'sku' => 'VJ', 'price' => 10],
        ['id' => 66, 'title' => 'Corte', 'sku' => 'CT', 'price' => 10]]);
    DB::table('inventory_lots')->insert([
        ['id' => 4, 'product_id' => 64, 'kind' => 'purchase', 'unit_cost_usd' => 5, 'cost_source' => 'purchase', 'received_at' => '2026-12-04 10:00:00', 'initial_quantity' => 10],
        ['id' => 5, 'product_id' => 64, 'kind' => 'initial', 'unit_cost_usd' => null, 'cost_source' => null, 'received_at' => '2026-11-01 10:00:00', 'initial_quantity' => 10],
        // Viejo: solo lo del corte, sin costo y sin ninguna compra
        ['id' => 6, 'product_id' => 65, 'kind' => 'initial', 'unit_cost_usd' => null, 'cost_source' => null, 'received_at' => '2026-11-01 10:00:00', 'initial_quantity' => 4],
        // Corte: en Valencia solo lo del corte, sin costo; su compra a $4 ya se vendió
        ['id' => 7, 'product_id' => 66, 'kind' => 'initial', 'unit_cost_usd' => null, 'cost_source' => null, 'received_at' => '2026-11-01 10:00:00', 'initial_quantity' => 3],
        ['id' => 8, 'product_id' => 66, 'kind' => 'purchase', 'unit_cost_usd' => 4, 'cost_source' => 'purchase', 'received_at' => '2026-12-05 10:00:00', 'initial_quantity' => 6],
    ]);
    DB::table('inventory_lot_layers')->insert([
        ['lot_id' => 4, 'warehouse_id' => 1, 'product_id' => 64, 'state' => 'available', 'quantity' => 10, 'landed_cost_per_unit' => 0],
        ['lot_id' => 5, 'warehouse_id' => 1, 'product_id' => 64, 'state' => 'available', 'quantity' => 10, 'landed_cost_per_unit' => 0],
        ['lot_id' => 6, 'warehouse_id' => 1, 'product_id' => 65, 'state' => 'available', 'quantity' => 4, 'landed_cost_per_unit' => 0],
        ['lot_id' => 7, 'warehouse_id' => 2, 'product_id' => 66, 'state' => 'available', 'quantity' => 3, 'landed_cost_per_unit' => 0],
        ['lot_id' => 8, 'warehouse_id' => 1, 'product_id' => 66, 'state' => 'available', 'quantity' => 0, 'landed_cost_per_unit' => 0],
    ]);

    $r = $this->getJson('/api/reports/inventory-valuation')->assertOk();
    $row = fn (int $id) => collect($r->json('rows'))->firstWhere('product_id', $id);
    $pick = ['effective_cost_usd', 'cost_source', 'without_cost_units', 'total_value_usd', 'margin_usd', 'margin_pct'];
    expect(collect($row(64))->only($pick)->all())->toEqual(['effective_cost_usd' => 5, 'cost_source' => 'lots', 'without_cost_units' => 10, 'total_value_usd' => 50,
        'margin_usd' => 15, 'margin_pct' => 75])
        // sin nada con costo en ese almacén: la última compra; sin ninguna compra, sin costo ni margen (no se inventa)
        ->and(collect($row(66))->only($pick)->all())->toEqual(['effective_cost_usd' => 4, 'cost_source' => 'last_purchase', 'without_cost_units' => 3, 'total_value_usd' => 0,
            'margin_usd' => 6, 'margin_pct' => 60])
        ->and(collect($row(65))->only($pick)->all())->toEqual(['effective_cost_usd' => 0, 'cost_source' => null, 'without_cost_units' => 4, 'total_value_usd' => 0,
            'margin_usd' => null, 'margin_pct' => null])
        ->and($row(60)['without_cost_units'])->toBe(0)
        // el valor sigue siendo el de Finanzas
        ->and($r->json('summary.total_value_usd'))->toEqual(115)->and($r->json('summary.total_value_usd'))->toEqual($this->getJson('/api/finance/inventory')->json('totals.value'))
        ->and($r->json('summary.without_cost_units'))->toBe(17);

    $rows = collect($this->getJson('/api/reports/profitability')->assertOk()->json('data'))->keyBy('product_id');
    $pick = ['total_stock', 'effective_cost_usd', 'cost_source', 'without_cost_units', 'total_value_usd', 'margin_usd', 'margin_pct'];
    expect(collect($rows[64])->only($pick)->all())->toEqual(['total_stock' => 20, 'effective_cost_usd' => 5, 'cost_source' => 'lots', 'without_cost_units' => 10,
        'total_value_usd' => 50, 'margin_usd' => 15, 'margin_pct' => 75])
        ->and(collect($rows[66])->only($pick)->all())->toEqual(['total_stock' => 3, 'effective_cost_usd' => 4, 'cost_source' => 'last_purchase', 'without_cost_units' => 3,
            'total_value_usd' => 0, 'margin_usd' => 6, 'margin_pct' => 60])
        ->and(collect($rows[65])->only($pick)->all())->toEqual(['total_stock' => 4, 'effective_cost_usd' => 0, 'cost_source' => null, 'without_cost_units' => 4,
            'total_value_usd' => 0, 'margin_usd' => null, 'margin_pct' => null])
        ->and($rows[62]['without_cost_units'])->toBe(0);
});

it('solo el Admin, el Gerente y el Master (como antes)', function () {
    Sanctum::actingAs(User::find(3));
    $this->getJson('/api/reports/inventory-valuation')->assertForbidden();
    $this->getJson('/api/reports/profitability')->assertForbidden();
    Sanctum::actingAs(User::find(2));
    $this->getJson('/api/reports/inventory-valuation')->assertOk();
});
