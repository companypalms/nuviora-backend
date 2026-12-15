<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\InventoryTransfer;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\Inventory\InventoryTransfers;
use App\Services\Inventory\Receipts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// Plan «.238» (inventario-12; dueño, 14/12/2026; secciones/inventario › regla 99): los traslados olvidados avisan en «Tu día»
// (más de 2 días «En tránsito» o más de 3 «Pendiente», también los de una compra cancelada o muy atrasada) y se resuelven ahí
// mismo. Pregunta 2 (la recomendada): el pendiente que va a una agencia sale con «Salió» (ella lo cuenta al llegar); el que va
// a otro almacén, con «Recibido» de una vez. Sin el punto cero. En una base en memoria (no toca la base local).

beforeEach(function () {
    Carbon::setTestNow('2026-12-14 10:00:00'); // lunes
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
    (require database_path('migrations/2026_12_05_235000_create_stock_counts.php'))->up(); // .205

    foreach (['Nuevo', 'Sin Stock', 'Entregado'] as $i => $name) {
        DB::table('statuses')->insert(['id' => $i + 1, 'description' => $name]);
    }
    DB::table('roles')->insert([['id' => 1, 'description' => 'Admin'], ['id' => 4, 'description' => 'Agencia']]);
    DB::table('users')->insert([['id' => 1, 'names' => 'Dueño', 'email' => 'a@x', 'role_id' => 1], ['id' => 4, 'names' => 'PYP', 'email' => 'p@x', 'role_id' => 4]]);
    DB::table('warehouse_types')->insert([['id' => 1, 'code' => 'MAIN'], ['id' => 2, 'code' => 'AGENCY'], ['id' => 3, 'code' => 'TRANSIT']]);
    DB::table('warehouses')->insert([
        ['id' => 1, 'warehouse_type_id' => 1, 'code' => 'MAIN-001', 'name' => 'Almacén Principal', 'is_main' => true, 'user_id' => null, 'is_active' => true],
        ['id' => 2, 'warehouse_type_id' => 2, 'code' => 'AG-PYP', 'name' => 'Bodega Agencia: PYP', 'is_main' => false, 'user_id' => 4, 'is_active' => true],
        ['id' => 4, 'warehouse_type_id' => 1, 'code' => 'CENTRO', 'name' => 'Centro Valencia', 'is_main' => false, 'user_id' => null, 'is_active' => true],
        ['id' => 5, 'warehouse_type_id' => 1, 'code' => 'VIEJO', 'name' => 'Depósito viejo', 'is_main' => false, 'user_id' => null, 'is_active' => false],
        ['id' => 9, 'warehouse_type_id' => 3, 'code' => Warehouse::TRANSIT_CODE, 'name' => 'En tránsito', 'is_main' => false, 'user_id' => null, 'is_active' => false],
    ]);
    (new ReflectionProperty(Warehouse::class, 'transitId'))->setValue(null, null);
    DB::table('products')->insert([['id' => 50, 'title' => 'Solo Brillo'], ['id' => 60, 'title' => 'Comprimax']]);
    DB::table('product_variants')->insert([['id' => 602, 'product_id' => 60, 'title' => 'L', 'key' => 'l']]);
    DB::table('suppliers')->insert(['id' => 1, 'name' => 'Importadora Lara']);
    DB::table('inventories')->insert([['warehouse_id' => 1, 'product_id' => 50, 'quantity' => 30], ['warehouse_id' => 1, 'product_id' => 60, 'quantity' => 20],
        ['warehouse_id' => 5, 'product_id' => 50, 'quantity' => 10]]);
    DB::table('inventory_variants')->insert([['warehouse_id' => 1, 'product_id' => 60, 'variant_id' => 602, 'quantity' => 20]]);
    $this->withoutMiddleware(EnforceAgencyChatGate::class);
    Sanctum::actingAs(User::find(1));

    // Los traslados. Los que salieron se crean con el servicio (así la mercancía está de verdad en tránsito)
    $t = app(InventoryTransfers::class);
    $salio = function (int $to, int $horas, array $lineas) use ($t) {
        $tr = $t->create(1, $to, $lineas);
        DB::table('inventory_transfers')->where('id', $tr->id)->update(['dispatched_at' => now()->subHours($horas), 'created_at' => now()->subHours($horas)]);

        return $tr->id;
    };
    $pendiente = function (int $from, int $to, int $horas, array $lineas, ?int $compra = null) {
        $id = DB::table('inventory_transfers')->insertGetId(['from_warehouse_id' => $from, 'to_warehouse_id' => $to, 'status' => 'pending', 'purchase_id' => $compra,
            'created_at' => now()->subHours($horas), 'updated_at' => now()->subHours($horas)]);
        foreach ($lineas as $l) {
            DB::table('inventory_transfer_lines')->insert(['transfer_id' => $id] + $l + ['variant_id' => null]);
        }

        return $id;
    };
    $compra = fn (string $status, array $extra = []) => DB::table('inventory_purchases')->insertGetId($extra + ['supplier_id' => 1, 'product_id' => 50, 'warehouse_id' => 1,
        'quantity' => 10, 'total_amount' => 10, 'currency' => 'USD', 'total_usd' => 10, 'unit_cost_usd' => 1, 'status' => $status, 'created_at' => now()->subDays(12)]);
    $sb = fn (int $n) => [['product_id' => 50, 'quantity' => $n]];

    $this->ids = [
        1 => $salio(4, 49, [['product_id' => 60, 'variant_id' => 602, 'quantity' => 5]]), // en tránsito 49 h: sale
        2 => $salio(4, 47, $sb(2)),                                                     // 47 h: todavía no
        3 => $pendiente(1, 4, 73, $sb(4)),                                              // pendiente 73 h sin compra: sale
        4 => $pendiente(1, 4, 71, $sb(1)),                                              // 71 h: todavía no
        5 => $pendiente(1, 4, 240, $sb(1), $compra('pending', ['expected_at' => '2026-12-15'])), // espera su compra: no
        6 => $pendiente(1, 4, 200, $sb(100), $compra('received', ['received_at' => now()->subHours(80)])), // su compra llegó hace 80 h: sale
        7 => $salio(2, 72, $sb(1)),                                                     // hacia la agencia que cuenta: va en «Recepciones»
        10 => $pendiente(1, 4, 120, $sb(2), $compra('cancelled', ['cancelled_at' => now()->subDays(4)])), // su compra se canceló: solo «Cancelar»
        11 => $pendiente(5, 4, 96, $sb(1)),                                             // desde un almacén apagado: «Recibido» apagado
        12 => $pendiente(1, 2, 100, $sb(3)),                                            // pendiente hacia una agencia: «Salió»
        13 => $pendiente(1, 4, 110, $sb(1), $compra('pending', ['expected_at' => '2026-12-05'])), // su compra lleva más de 7 días de atraso
    ];
    DB::table('inventory_transfers')->where('id', $this->ids[7])->update(['count_required' => true]);
    $hecho = $pendiente(1, 4, 300, $sb(1));
    DB::table('inventory_transfers')->where('id', $hecho)->update(['status' => 'received']);
    $cancelado = $pendiente(1, 4, 300, $sb(1));
    DB::table('inventory_transfers')->where('id', $cancelado)->update(['status' => 'cancelled']);
});

afterEach(fn () => Carbon::setTestNow());

it('junta los olvidados, del más viejo al más nuevo, con lo que se puede hacer con cada uno', function () {
    $ids = $this->ids;
    $rows = collect(app(InventoryTransfers::class)->forgotten())->keyBy('id');

    expect($rows->keys()->all())->toBe([$ids[10], $ids[13], $ids[12], $ids[11], $ids[6], $ids[3], $ids[1]])
        ->and($rows->pluck('days')->all())->toBe([5, 4, 4, 4, 3, 3, 2]);

    expect($rows[$ids[1]])->toMatchArray(['status_label' => 'En tránsito', 'from' => 'Almacén Principal', 'to' => 'Centro Valencia', 'units' => 5,
        'lines' => 'Comprimax (L) ×5', 'action' => 'receive', 'can_act' => true, 'can_cancel' => true, 'since' => '12/12'])
        ->and($rows[$ids[3]])->toMatchArray(['status_label' => 'Pendiente', 'action' => 'receive', 'can_act' => true])
        ->and($rows[$ids[6]])->toMatchArray(['since' => '11/12', 'action' => 'receive', 'can_act' => true])
        ->and($rows[$ids[10]])->toMatchArray(['can_act' => false, 'can_cancel' => true,
            'act_why' => 'La compra #' . DB::table('inventory_transfers')->where('id', $ids[10])->value('purchase_id') . ' se canceló: este traslado ya no puede salir. Cancélalo.'])
        ->and($rows[$ids[11]])->toMatchArray(['can_act' => false, 'act_why' => 'Depósito viejo está apagado: enciéndelo o cancela el traslado.'])
        ->and($rows[$ids[12]])->toMatchArray(['action' => 'dispatch', 'can_act' => true, 'counts_on_arrival' => false, 'to' => 'Bodega Agencia: PYP'])
        ->and($rows[$ids[13]]['act_why'])->toContain('lleva más de 7 días de atraso');

    // Con la recepción firmada de PYP encendida, «Salió» avisa que ella lo cuenta al llegar
    Setting::set(Receipts::SETTING_SWITCH, [4 => now()->format('Y-m-d H:i:s')]);
    expect(collect(app(InventoryTransfers::class)->forgotten())->firstWhere('id', $ids[12])['counts_on_arrival'])->toBeTrue();
});

it('sale en «Tu día» como «N traslados olvidados», con «Resolver aquí»; sin ninguno, no sale', function () {
    $today = now()->toDateString();
    $o = ReminderRules::occurrence('inventory_transfers', $today, $today, ['inventory_transfers' => app(InventoryTransfers::class)->forgotten()]);

    expect($o['title'])->toBe('7 traslados olvidados')
        ->and($o['lines'])->toHaveCount(7)
        ->and($o['lines'][6])->toBe(['label' => "#{$this->ids[1]} · Almacén Principal → Centro Valencia", 'value' => 'En tránsito 2 días', 'note' => 'Comprimax (L) ×5'])
        ->and($o['actions'])->toBe([['label' => 'Resolver aquí', 'transfers' => true], ['label' => 'Ir a En camino', 'link' => '/inventory/in-transit']])
        ->and(ReminderRules::occurrence('inventory_transfers', $today, $today, ['inventory_transfers' => []])['hidden'] ?? false)->toBeTrue()
        ->and(ReminderRules::occurrence('inventory_transfers', '2026-12-15', $today, ['inventory_transfers' => app(InventoryTransfers::class)->forgotten()])['hidden'] ?? false)->toBeTrue();
});

it('se resuelven ahí mismo: «Recibido», «Recibido» de una vez, «Salió» y «Cancelar»', function () {
    $ids = $this->ids;
    $stock = fn (int $w, int $p) => (int) DB::table('inventories')->where('warehouse_id', $w)->where('product_id', $p)->value('quantity');

    // En tránsito: entra al destino
    $this->postJson("/api/inventory-transfers/{$ids[1]}/receive")->assertOk();
    expect($stock(4, 60))->toBe(5);

    // Pendiente hacia otro almacén: sin dispatch_too no se recibe; con él, sale y llega de una vez
    $this->postJson("/api/inventory-transfers/{$ids[3]}/receive")->assertStatus(422)->assertJsonPath('message', 'Solo se recibe un traslado que está en tránsito.');
    $antes = $stock(1, 50);
    $this->postJson("/api/inventory-transfers/{$ids[3]}/receive", ['dispatch_too' => true])->assertOk()
        ->assertJsonPath('message', 'Listo: el traslado salió y llegó; las unidades ya están en el destino.');
    $t3 = InventoryTransfer::find($ids[3]);
    expect($t3->status)->toBe('received')->and($t3->dispatched_at)->not->toBeNull()->and($t3->received_at)->not->toBeNull()
        ->and($stock(1, 50))->toBe($antes - 4)->and($stock(4, 50))->toBe(4);

    // Sin lo vendible en el origen no se mueve nada, y el mensaje sale tal cual
    $movimientos = DB::table('inventory_movements')->count();
    $this->postJson("/api/inventory-transfers/{$ids[6]}/receive", ['dispatch_too' => true])->assertStatus(400)
        ->assertJsonPath('message', 'Stock insuficiente en el almacén de origen');
    expect(InventoryTransfer::find($ids[6])->status)->toBe('pending')->and(DB::table('inventory_movements')->count())->toBe($movimientos);

    // Hacia una agencia: «Salió» (ya va en camino; si la agencia cuenta, lo cuenta al llegar)
    $this->postJson("/api/inventory-transfers/{$ids[12]}/send")->assertOk();
    expect(InventoryTransfer::find($ids[12])->status)->toBe('in_transit');

    // Cancelar los que no se van a hacer (no se mueve nada: no habían salido)
    $movimientos = DB::table('inventory_movements')->count();
    foreach ([6, 10, 11, 13] as $n) {
        $this->postJson("/api/inventory-transfers/{$ids[$n]}/cancel", ['reason' => 'No se va a hacer'])->assertOk();
        expect(InventoryTransfer::find($ids[$n])->status)->toBe('cancelled');
    }
    expect(DB::table('inventory_movements')->count())->toBe($movimientos)
        ->and(app(InventoryTransfers::class)->forgotten())->toBe([]);
});

it('solo el Admin los ve', function () {
    Sanctum::actingAs(User::find(4));
    $this->getJson('/api/inventory-transfers/forgotten')->assertForbidden();

    Sanctum::actingAs(User::find(1));
    $this->getJson('/api/inventory-transfers/forgotten')->assertOk()->assertJsonCount(7, 'data');
});
