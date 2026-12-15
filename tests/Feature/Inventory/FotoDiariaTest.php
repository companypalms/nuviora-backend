<?php

use App\Models\Warehouse;
use App\Services\Inventory\DailySnapshot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// .203 (dueño, 05/12/2026): la foto diaria del stock. Cada noche, por almacén, producto y talla; la primera vez rellena los
// 60 días anteriores desde los movimientos. La usa Reabastecimiento para saber qué días hubo mercancía.

beforeEach(function () {
    Carbon::setTestNow('2026-12-06 23:55:00');
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('warehouses', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_type_id')->default(1), $t->unsignedBigInteger('user_id')->nullable(),
        $t->unsignedBigInteger('city_id')->nullable(), $t->string('code')->unique(), $t->string('name'), $t->boolean('is_active')->default(true), $t->boolean('is_main')->default(false), $t->timestamps()]);
    Schema::create('inventories', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('product_id'), $t->integer('quantity')->default(0),
        $t->integer('defective_stock')->default(0), $t->timestamps()]);
    Schema::create('inventory_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id'),
        $t->integer('quantity')->default(0), $t->integer('defective_stock')->default(0), $t->timestamps()]);
    Schema::create('inventory_movements', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id')->nullable(),
        $t->unsignedBigInteger('from_warehouse_id')->nullable(), $t->unsignedBigInteger('to_warehouse_id')->nullable(), $t->integer('quantity'),
        $t->string('movement_type'), $t->string('status')->default('completed'), $t->string('reference_type')->nullable(), $t->unsignedBigInteger('reference_id')->nullable(),
        $t->text('notes')->nullable(), $t->timestamps()]);
    Schema::create('orders', fn ($t) => [$t->id(), $t->string('name')->nullable(), $t->unsignedBigInteger('status_id'), $t->timestamps()]);
    (require database_path('migrations/2026_12_05_210000_create_custody_cases_table.php'))->up(); // .202
    (require database_path('migrations/2026_12_14_171035_add_owed_to_custody_cases.php'))->up(); // revisión de la .224: lo que el motorizado todavía debe
    (require database_path('migrations/2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases.php'))->up(); // P1S2: la «Falta» apartada y lo dañado con foto
    (require database_path('migrations/2026_12_05_220000_create_stock_daily_snapshots_table.php'))->up();

    foreach (['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Entregado'] as $i => $name) {
        DB::table('statuses')->insert(['id' => $i + 1, 'description' => $name]);
    }
    DB::table('warehouses')->insert([
        ['id' => 1, 'code' => 'MAIN-001', 'name' => 'Almacén Principal', 'is_main' => true],
        ['id' => 2, 'code' => 'AG-PYP', 'name' => 'Bodega Agencia: PYP', 'is_main' => false],
        ['id' => 9, 'code' => Warehouse::TRANSIT_CODE, 'name' => 'En tránsito', 'is_main' => false],
    ]);
    (new ReflectionProperty(Warehouse::class, 'transitId'))->setValue(null, null);
});

afterEach(fn () => Carbon::setTestNow());

/** La fila de la foto de un día. */
function fdFila(string $date, int $w, int $p, int $v = 0): ?object
{
    return DB::table('stock_daily_snapshots')->where('snapshot_date', $date)->where('warehouse_id', $w)->where('product_id', $p)->where('variant_id', $v)->first();
}

/** Un pedido con su salida (apartado) del almacén. */
function fdPedido(int $id, int $status, int $product, ?int $variant = null): void
{
    DB::table('orders')->insert(['id' => $id, 'name' => "#{$id}", 'status_id' => $status]);
    DB::table('inventory_movements')->insert(['product_id' => $product, 'variant_id' => $variant, 'from_warehouse_id' => 2, 'quantity' => 1,
        'movement_type' => 'out', 'reference_type' => 'Order', 'reference_id' => $id, 'created_at' => now()->subHours(3)]);
}

describe('la foto de la noche', function () {
    beforeEach(function () {
        // PYP: 20 Solo Brillo; Comprimax 12 (S 5 con 1 en revisión, M 0, y 7 sin talla); un producto en 0
        DB::table('inventories')->insert([
            ['warehouse_id' => 2, 'product_id' => 50, 'quantity' => 20, 'defective_stock' => 0],
            ['warehouse_id' => 2, 'product_id' => 60, 'quantity' => 12, 'defective_stock' => 1],
            ['warehouse_id' => 2, 'product_id' => 70, 'quantity' => 0, 'defective_stock' => 0],
            ['warehouse_id' => 9, 'product_id' => 50, 'quantity' => 4, 'defective_stock' => 0],
        ]);
        DB::table('inventory_variants')->insert([
            ['warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 601, 'quantity' => 5, 'defective_stock' => 1],
            ['warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 602, 'quantity' => 0, 'defective_stock' => 0],
        ]);
        fdPedido(11, 3, 50);          // En ruta: en la calle
        fdPedido(12, 1, 60, 601);     // Asignar a agencia: en la bodega
        fdPedido(13, 4, 50);          // Entregado: ya no está apartado
        DB::table('custody_cases')->insert(['order_id' => 14, 'warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 601, 'quantity' => 1, 'status' => 'pending']);
        DB::table('custody_cases')->insert(['order_id' => 15, 'warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 601, 'quantity' => 1, 'status' => 'returned', 'quantity_back' => 1]);
    });

    it('guarda por talla lo libre, lo en revisión, lo por devolver, lo apartado en la bodega y lo que está en la calle', function () {
        app(DailySnapshot::class)->take();

        $s = fdFila('2026-12-06', 2, 60, 601);
        expect([$s->stock, $s->review, $s->available, $s->to_return, $s->held_shelf, $s->held_street, $s->source])->toBe([5, 1, 4, 1, 1, 0, 'night']);
        expect(fdFila('2026-12-06', 2, 60)->stock)->toBe(7)
            ->and(fdFila('2026-12-06', 2, 60, 602))->toBeNull();                 // la talla en 0 que no tuvo stock en 30 días no deja fila
        $sb = fdFila('2026-12-06', 2, 50);
        expect([$sb->stock, $sb->available, $sb->held_shelf, $sb->held_street])->toBe([20, 20, 0, 1]);
    });

    it('un producto en 0 deja su fila (el día sin stock queda escrito) y el almacén "En tránsito" no sale', function () {
        app(DailySnapshot::class)->take();

        expect(fdFila('2026-12-06', 2, 70)->stock)->toBe(0)
            ->and(DB::table('stock_daily_snapshots')->where('warehouse_id', 9)->count())->toBe(0);
    });

    // Plan «.227» (inventario-1; dueño, 14/12/2026: «la foto nocturna guarda también las tallas en 0 y el plan cuenta los días
    // sin stock talla por talla»)
    it('una talla en 0 deja su fila si tuvo stock en ese almacén en los 30 días anteriores (plan «.227»)', function () {
        DB::table('stock_daily_snapshots')->insert(['snapshot_date' => '2026-11-06', 'warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 602,
            'stock' => 3, 'available' => 3, 'source' => 'night']);   // hace 30 días: la M tenía 3
        app(DailySnapshot::class)->take();

        $m = fdFila('2026-12-06', 2, 60, 602);
        expect([$m->stock, $m->review, $m->available, $m->source])->toBe([0, 0, 0, 'night']);

        // hace 31 días ya no cuenta
        DB::table('stock_daily_snapshots')->where('snapshot_date', '2026-11-06')->update(['snapshot_date' => '2026-11-05']);
        app(DailySnapshot::class)->take();
        expect(fdFila('2026-12-06', 2, 60, 602))->toBeNull();
    });

    it('la talla que ya no está en el almacén también deja su fila; un 0 no alarga la ventana; sin el producto, no (plan «.227»)', function () {
        DB::table('stock_daily_snapshots')->insert([
            ['snapshot_date' => '2026-12-01', 'warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 603, 'stock' => 2, 'available' => 2, 'source' => 'night'],
            ['snapshot_date' => '2026-12-05', 'warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 604, 'stock' => 0, 'available' => 0, 'source' => 'night'],
            ['snapshot_date' => '2026-12-02', 'warehouse_id' => 2, 'product_id' => 80, 'variant_id' => 801, 'stock' => 4, 'available' => 4, 'source' => 'night'],
            ['snapshot_date' => '2026-12-02', 'warehouse_id' => 1, 'product_id' => 60, 'variant_id' => 601, 'stock' => 4, 'available' => 4, 'source' => 'night'],
        ]);
        app(DailySnapshot::class)->take();

        expect(fdFila('2026-12-06', 2, 60, 603)?->stock)->toBe(0)              // la 3XL tuvo 2 el 01/12: su día sin stock queda escrito
            ->and(fdFila('2026-12-06', 2, 60, 604))->toBeNull()                  // solo tuvo una fila en 0
            ->and(fdFila('2026-12-06', 2, 80, 801))->toBeNull()                  // PYP ya no tiene ese producto
            ->and(fdFila('2026-12-06', 1, 60, 601))->toBeNull()                  // el principal no tiene Comprimax
            ->and(fdFila('2026-12-06', 2, 60, 601)->stock)->toBe(5);             // lo de siempre no cambia
    });

    it('tomarla dos veces la misma noche no duplica: la segunda reemplaza a la primera', function () {
        app(DailySnapshot::class)->take();
        DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 50)->update(['quantity' => 18]);
        app(DailySnapshot::class)->take();

        expect(DB::table('stock_daily_snapshots')->where('snapshot_date', '2026-12-06')->where('product_id', 50)->count())->toBe(1)
            ->and(fdFila('2026-12-06', 2, 50)->stock)->toBe(18);
    });
});

describe('el relleno de los días anteriores', function () {
    beforeEach(function () {
        // Solo Brillo en PYP: 20 hasta el 03/12; el 04 salen 2 (18); el 05 se trasladan 3 al principal (15) y un ajuste lo
        // deja en 17; hoy salen 2 (15)
        DB::table('inventories')->insert([
            ['warehouse_id' => 2, 'product_id' => 50, 'quantity' => 15],
            ['warehouse_id' => 1, 'product_id' => 50, 'quantity' => 3],
        ]);
        DB::table('inventory_movements')->insert([
            ['product_id' => 50, 'to_warehouse_id' => 2, 'quantity' => 20, 'movement_type' => 'in', 'notes' => null, 'from_warehouse_id' => null, 'status' => 'completed', 'created_at' => '2026-11-01 09:00:00'],
            ['product_id' => 50, 'to_warehouse_id' => null, 'quantity' => 2, 'movement_type' => 'out', 'notes' => null, 'from_warehouse_id' => 2, 'status' => 'completed', 'created_at' => '2026-12-04 10:00:00'],
            ['product_id' => 50, 'to_warehouse_id' => 1, 'quantity' => 3, 'movement_type' => 'transfer', 'notes' => null, 'from_warehouse_id' => 2, 'status' => 'completed', 'created_at' => '2026-12-05 11:00:00'],
            ['product_id' => 50, 'to_warehouse_id' => 2, 'quantity' => 2, 'movement_type' => 'adjustment', 'notes' => 'Conteo (Old: 15, New: 17)', 'from_warehouse_id' => null, 'status' => 'completed', 'created_at' => '2026-12-05 18:00:00'],
            ['product_id' => 50, 'to_warehouse_id' => null, 'quantity' => 2, 'movement_type' => 'out', 'notes' => null, 'from_warehouse_id' => 2, 'status' => 'completed', 'created_at' => '2026-12-06 09:30:00'],
        ]);
    });

    it('rehace el total de cada día deshaciendo los movimientos desde el stock de hoy', function () {
        expect(app(DailySnapshot::class)->backfill(5))->toBe(5);

        $pyp = fn ($d) => fdFila($d, 2, 50)->stock;
        expect([$pyp('2026-12-01'), $pyp('2026-12-03'), $pyp('2026-12-04'), $pyp('2026-12-05')])->toBe([20, 20, 18, 17])
            ->and([fdFila('2026-12-04', 1, 50)->stock, fdFila('2026-12-05', 1, 50)->stock])->toBe([0, 3]);
        $row = fdFila('2026-12-05', 2, 50);
        expect([$row->source, $row->review, $row->available, $row->held_street])->toBe(['backfill', null, null, null])
            ->and(fdFila('2026-12-06', 2, 50))->toBeNull();                       // hoy es la foto de la noche, no el relleno
    });

    it('nunca pisa un día que ya tiene su foto de la noche', function () {
        DB::table('stock_daily_snapshots')->insert(['snapshot_date' => '2026-12-04', 'warehouse_id' => 2, 'product_id' => 50, 'variant_id' => 0,
            'stock' => 99, 'source' => 'night']);

        expect(app(DailySnapshot::class)->backfill(5))->toBe(4)
            ->and(fdFila('2026-12-04', 2, 50)->stock)->toBe(99)
            ->and(fdFila('2026-12-03', 2, 50)->stock)->toBe(20);
    });

    it('la primera noche (sin fotos) rellena los 60 días anteriores y toma la de hoy; las siguientes, solo la de hoy', function () {
        $this->artisan('inventory:foto-diaria')->assertSuccessful();
        expect(DB::table('stock_daily_snapshots')->distinct()->count('snapshot_date'))->toBe(61)
            ->and(fdFila('2026-10-07', 2, 50)->stock)->toBe(0)                    // antes de la primera entrada
            ->and(fdFila('2026-12-06', 2, 50)->source)->toBe('night');

        DB::table('stock_daily_snapshots')->where('snapshot_date', '2026-12-05')->delete();
        Carbon::setTestNow('2026-12-07 23:55:00');
        $this->artisan('inventory:foto-diaria')->assertSuccessful();
        expect(fdFila('2026-12-05', 2, 50))->toBeNull()
            ->and(fdFila('2026-12-07', 2, 50)->stock)->toBe(15);
    });
});

it('borra lo de más de 13 meses', function () {
    foreach (['2025-10-31', '2025-11-01', '2026-01-01'] as $d) {
        DB::table('stock_daily_snapshots')->insert(['snapshot_date' => $d, 'warehouse_id' => 2, 'product_id' => 50, 'variant_id' => 0, 'stock' => 1, 'source' => 'night']);
    }

    expect(app(DailySnapshot::class)->prune())->toBe(1)
        ->and(DB::table('stock_daily_snapshots')->pluck('snapshot_date')->map(fn ($d) => substr($d, 0, 10))->all())->toBe(['2025-11-01', '2026-01-01']);
});
