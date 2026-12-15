<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\AgencyCharge;
use App\Models\CustodyCase;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Notifications\CustodyReminderNotification;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\OrderStock;
use App\Services\Inventory\PuntoCero;
use App\Services\Inventory\StockCounts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// P1S2, P1 (pregunta 35 de trabajo/PENDIENTES.md; dueño, 15/12/2026: aprobó hacer todo lo que falta del estudio de seguridad con
// las opciones recomendadas): la pieza en «Falta» (el pedido salió con otro motorizado y el primero todavía tiene la suya, el
// pedido la soltó sin volver a salir, o la agencia respondió «No ha vuelto») ya no se sigue contando en el estante. Se aparta:
// pasa a revisión en la agencia (no se vende), y el dueño decide «Apareció», «Pérdida», «Descontar a la agencia» (al precio de
// venta, en su cierre, como la regla 79) o «Esperar». El conteo del sábado no la cuenta dos veces. En la base en memoria.

beforeEach(function () {
    Carbon::setTestNow('2026-12-07 15:00:00'); // lunes; PYP trabaja de lunes a sábado de 09:00 a 19:00
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('users', fn ($t) => [$t->id(), $t->string('names'), $t->string('email')->nullable(), $t->string('password')->default('x'),
        $t->unsignedBigInteger('role_id')->nullable(), $t->timestamp('deactivated_at')->nullable(),
        $t->time('agency_works_from')->nullable(), $t->time('agency_works_until')->nullable(), $t->json('agency_schedule')->nullable(),
        $t->boolean('is_lite_view')->default(false), $t->timestamps()]);
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title')->nullable(), $t->string('name')->nullable(), $t->string('showable_name')->nullable(),
        $t->decimal('price', 10, 2)->default(0), $t->timestamps()]);
    Schema::create('product_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('title'), $t->string('key'), $t->timestamps()]);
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
    Schema::create('clients', fn ($t) => [$t->id(), $t->string('first_name')->nullable(), $t->timestamps()]);
    Schema::create('orders', fn ($t) => [$t->id(), $t->string('name')->nullable(), $t->unsignedBigInteger('status_id'), $t->unsignedBigInteger('client_id')->nullable(),
        $t->unsignedBigInteger('agent_id')->nullable(), $t->unsignedBigInteger('agency_id')->nullable(), $t->unsignedBigInteger('deliverer_id')->nullable(),
        $t->unsignedBigInteger('warehouse_id')->nullable(), $t->timestamp('prepaid_at')->nullable(), $t->boolean('is_return')->default(false),
        $t->boolean('is_exchange')->default(false), $t->timestamp('cancelled_at')->nullable(), $t->dateTime('scheduled_for')->nullable(), $t->timestamps()]);
    Schema::create('order_products', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id')->nullable(),
        $t->string('size')->nullable(), $t->integer('quantity')->default(1), $t->decimal('price', 10, 2)->default(0), $t->timestamps()]);
    Schema::create('order_tracking_comprehensive_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('from_status_id')->nullable(),
        $t->unsignedBigInteger('to_status_id'), $t->unsignedBigInteger('seller_id')->nullable(), $t->unsignedBigInteger('user_id')->nullable(),
        $t->boolean('was_unassigned')->default(false), $t->boolean('was_reassigned')->default(false), $t->unsignedBigInteger('previous_seller_id')->nullable(),
        $t->text('description')->nullable(), $t->timestamps()]);
    Schema::create('order_activity_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id')->nullable(),
        $t->string('actor_role')->nullable(), $t->string('action'), $t->text('description')->nullable(), $t->text('properties')->nullable(), $t->timestamps()]);
    Schema::create('logistics_orders', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('rider_id')->nullable(),
        $t->unsignedBigInteger('pickup_rider_id')->nullable(), $t->timestamp('departed_at')->nullable(), $t->string('status')->nullable(), $t->timestamps()]);
    Schema::create('notifications', fn ($t) => [$t->uuid('id')->primary(), $t->string('type'), $t->morphs('notifiable'), $t->text('data'), $t->timestamp('read_at')->nullable(), $t->timestamps()]);
    (require database_path('migrations/2026_12_05_210000_create_custody_cases_table.php'))->up();
    Schema::create('agency_weekly_closures', fn ($t) => [$t->id(), $t->unsignedBigInteger('agency_id'), $t->date('period_start'), $t->date('period_end'),
        $t->string('status', 24)->default('pendiente_archivo'), $t->decimal('final_approved_total', 12, 2)->nullable(), $t->timestamps()]);
    (require database_path('migrations/2026_12_05_235500_create_agency_charges.php'))->up();
    // .224: el motorizado de cada salida (pedido) y de cada pieza (caso)
    (require database_path('migrations/2026_12_14_154704_add_rider_name_to_orders_trips_and_custody.php'))->up();
    // Revisión de la .224: lo que el motorizado todavía debe de un pedido que volvió a salir con su pieza (reclaim)
    (require database_path('migrations/2026_12_14_171035_add_owed_to_custody_cases.php'))->up();
    (require database_path('migrations/2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases.php'))->up(); // P1S2: la «Falta» apartada y lo dañado con foto
    (require database_path('migrations/2026_12_05_235000_create_stock_counts.php'))->up(); // .205: el conteo (que no la cuente dos veces)

    foreach (['Nuevo', 'Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Entregado', 'Cancelado', 'Rechazado', 'Programado para otro dia',
        'Reprogramado para hoy', 'Novedad Solucionada', 'Novedades'] as $i => $name) {
        DB::table('statuses')->insert(['id' => $i + 1, 'description' => $name]);
    }
    DB::table('roles')->insert([['id' => 1, 'description' => 'Admin'], ['id' => 4, 'description' => 'Agencia']]);
    $week = json_encode(array_fill_keys(range(1, 6), ['09:00', '19:00']) + [7 => null]);
    DB::table('users')->insert([
        ['id' => 1, 'names' => 'Dueño', 'email' => 'a@x', 'role_id' => 1, 'agency_schedule' => null],
        ['id' => 4, 'names' => 'PYP', 'email' => 'p@x', 'role_id' => 4, 'agency_schedule' => $week],
        ['id' => 5, 'names' => 'Dalgo', 'email' => 'd@x', 'role_id' => 4, 'agency_schedule' => $week],
    ]);
    DB::table('warehouse_types')->insert([['id' => 1, 'code' => 'MAIN'], ['id' => 2, 'code' => 'AGENCY'], ['id' => 3, 'code' => 'TRANSIT']]);
    DB::table('warehouses')->insert([
        ['id' => 1, 'warehouse_type_id' => 1, 'code' => 'MAIN-001', 'name' => 'Almacén Principal', 'is_main' => true, 'user_id' => null, 'city_id' => null],
        ['id' => 2, 'warehouse_type_id' => 2, 'code' => 'AG-PYP', 'name' => 'Bodega Agencia: PYP', 'is_main' => false, 'user_id' => 4, 'city_id' => 1],
        ['id' => 3, 'warehouse_type_id' => 2, 'code' => 'AG-DALGO', 'name' => 'Bodega Agencia: Dalgo', 'is_main' => false, 'user_id' => 5, 'city_id' => 2],
        ['id' => 9, 'warehouse_type_id' => 3, 'code' => Warehouse::TRANSIT_CODE, 'name' => 'En tránsito', 'is_main' => false, 'user_id' => null, 'city_id' => null],
    ]);
    (new ReflectionProperty(Warehouse::class, 'transitId'))->setValue(null, null);
    DB::table('products')->insert([['id' => 50, 'title' => 'Solo Brillo', 'price' => 20], ['id' => 60, 'title' => 'Comprimax', 'price' => 30]]);
    DB::table('product_variants')->insert([['id' => 601, 'product_id' => 60, 'title' => 'S', 'key' => 's'], ['id' => 602, 'product_id' => 60, 'title' => 'M', 'key' => 'm']]);
    DB::table('clients')->insert(['id' => 9, 'first_name' => 'Ana']);
    DB::table('inventories')->insert([['warehouse_id' => 2, 'product_id' => 50, 'quantity' => 20], ['warehouse_id' => 2, 'product_id' => 60, 'quantity' => 10],
        ['warehouse_id' => 3, 'product_id' => 50, 'quantity' => 20]]);
    DB::table('inventory_variants')->insert([['warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 601, 'quantity' => 5], ['warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 602, 'quantity' => 5]]);
    DB::table('inventory_movements')->insert([
        ['product_id' => 50, 'to_warehouse_id' => 2, 'quantity' => 20, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
        ['product_id' => 60, 'to_warehouse_id' => 2, 'quantity' => 10, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
        ['product_id' => 50, 'to_warehouse_id' => 3, 'quantity' => 20, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
    ]);
    // «Por devolver» encendido con su interruptor (.218), sin el punto cero
    Setting::set(PuntoCero::SETTING, '');
    Setting::set(CustodyCases::SETTING_SWITCH, now()->subDay()->format('Y-m-d H:i:s'));
    $this->withoutMiddleware(EnforceAgencyChatGate::class);
});

afterEach(fn () => Carbon::setTestNow());

/** Un pedido de PYP que pasa por estos estados (el registro y el stock, como en el sistema); $rider, el motorizado anotado. */
function faPedido(int $id, array $estados, ?string $rider = null, array $lineas = [[50, null]]): Order
{
    $st = DB::table('statuses')->pluck('id', 'description');
    DB::table('orders')->insert(['id' => $id, 'name' => "#{$id}", 'status_id' => $st['Nuevo'], 'agency_id' => 4, 'client_id' => 9,
        'rider_name' => $rider, 'rider_at' => $rider ? now() : null, 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
    foreach ($lineas as [$product, $variant]) {
        DB::table('order_products')->insert(['order_id' => $id, 'product_id' => $product, 'variant_id' => $variant, 'quantity' => 1]);
    }
    foreach ($estados as $estado) {
        faPasa($id, $estado);
    }

    return Order::find($id);
}

function faPasa(int $id, string $estado): void
{
    $st = DB::table('statuses')->pluck('id', 'description');
    DB::table('orders')->where('id', $id)->update(['status_id' => $st[$estado], 'updated_at' => now()]);
    DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $id, 'to_status_id' => $st[$estado], 'user_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
    app(OrderStock::class)->sync(Order::find($id));
}

/** Sale a la calle con ese motorizado anotado en esta salida. */
function faSale(int $id, string $estado, ?string $rider): void
{
    DB::table('orders')->where('id', $id)->update(['rider_name' => $rider, 'rider_at' => $rider !== null ? now() : null]);
    faPasa($id, $estado);
}

function faCaso(int $order, int $product = 50): CustodyCase
{
    return CustodyCase::where('order_id', $order)->where('product_id', $product)->orderBy('id')->firstOrFail();
}

/** [total, en revisión] del producto en la bodega de PYP. */
function faStock(int $product = 50): array
{
    $inv = DB::table('inventories')->where('warehouse_id', 2)->where('product_id', $product)->first();

    return [(int) $inv->quantity, (int) $inv->defective_stock];
}

/** El caso de la .224: Pedro no devolvió la pieza, el pedido se volvió a mandar y salió con María: «Falta». */
function faFalta(int $id = 1): CustodyCase
{
    faPedido($id, ['Asignar a agencia', 'En ruta', 'Rechazado'], 'Pedro');
    Carbon::setTestNow('2026-12-07 16:00:00');
    faPasa($id, 'Asignar a agencia');
    Carbon::setTestNow('2026-12-07 16:10:00');
    faSale($id, 'Asignado a repartidor', 'María'); // María lleva otra pieza del estante; Pedro todavía tiene la suya

    return faCaso($id);
}

/** «Piezas en la calle» del dueño. */
function faDueno($test): array
{
    Sanctum::actingAs(User::find(1));

    return $test->getJson('/api/custody/overview')->assertOk()->json('data');
}

describe('P1: la pieza en «Falta» se aparta', function () {
    it('sale con otro motorizado: 1 pieza pasa a revisión (no se vende); la agencia la sigue viendo en su barra, sin saber que se apartó', function () {
        expect(faFalta()->owed_state)->toBe('missing');
        $case = faCaso(1);
        expect(faStock())->toBe([19, 1]) // antes de la P1: [19, 0] (el sistema contaba una pieza que no está)
            ->and((int) $case->owed_held)->toBe(1)->and($case->owed_held_at)->not->toBeNull()
            ->and(collect($case->events)->last()['text'])->toContain('se aparta del estante');

        // La agencia: igual que antes (en rojo, «Falta», con «Sí, ya la trajo»); nada sobre lo apartado
        Sanctum::actingAs(User::find(4));
        $bar = $this->getJson('/api/custody/rider-bar')->assertOk()->json('data.owed');
        $item = collect($bar['riders'])->flatMap(fn ($g) => $g['items'])->firstWhere('order_id', 1);
        expect($item)->toMatchArray(['status' => 'owed_missing', 'signal_label' => 'Falta'])
            ->and(json_encode($bar, JSON_UNESCAPED_UNICODE))->not->toContain('apart');

        // «Revisar» no la toca (está apartada por la «Falta»)
        Sanctum::actingAs(User::find(1));
        $this->postJson('/api/inventory/defective/resolve', ['warehouse_id' => 2, 'product_id' => 50, 'quantity' => 1, 'action' => 'restock'])->assertStatus(422);
        expect(faStock())->toBe([19, 1]);
    });

    it('el dueño la ve en «Te toca decidir» con «Apareció», «Pérdida», «Descontar a la agencia» y «Esperar»', function () {
        $case = faFalta();
        $data = faDueno($this);
        $row = collect($data['to_decide'])->firstWhere('id', $case->id);
        expect($row)->toMatchArray(['status' => 'owed_missing', 'rider' => 'Pedro', 'remaining' => 1, 'sale_value' => 20])
            ->and(array_column($row['decisions'], 'key'))->toBe(['found', 'lost', 'charge', 'wait'])
            ->and(array_column($row['decisions'], 'label'))->toBe(['Apareció', 'Pérdida', 'Descontar a la agencia', 'Esperar'])
            ->and($row['owed']['held'])->toBe(1)
            ->and($data['scoreboard']['to_decide'])->toBe(1);
    });

    it('«Apareció»: la pieza vuelve a la venta y sale de la barra, de «Te toca decidir» y de «Tu día»', function () {
        $case = faFalta();
        Sanctum::actingAs(User::find(1));
        $this->postJson("/api/custody/cases/{$case->id}/decide", ['decision' => 'found', 'owed' => true])->assertOk()->assertJson(['message' => 'Apareció: listo.']);
        $case->refresh();
        expect(faStock())->toBe([19, 0])
            ->and($case->owed_state)->toBe('closed')->and($case->owed_closed_how)->toBe('found')->and((int) $case->owed_closed_by)->toBe(1)
            ->and((int) $case->owed_held)->toBe(0)
            ->and(app(CustodyCases::class)->ownerFacts())->toBe([])
            ->and(faDueno($this)['to_decide'])->toBe([]);
        $row = collect(faDueno($this)['history'])->firstWhere('id', $case->id);
        expect($row['owed']['text'])->toContain('El dueño decidió «Apareció»')->and($row['owed']['text'])->toContain('estaba en «Falta»');
    });

    it('«Pérdida»: sale del stock como merma (lo apartado se da de baja)', function () {
        $case = faFalta();
        Sanctum::actingAs(User::find(1));
        $this->postJson("/api/custody/cases/{$case->id}/decide", ['decision' => 'lost', 'owed' => true, 'note' => 'no apareció'])->assertOk();
        expect(faStock())->toBe([18, 0])->and(faCaso(1)->owed_closed_how)->toBe('lost')
            ->and(DB::table('inventory_movements')->where('reference_type', \App\Http\Controllers\DefectiveStockController::REFERENCE)
                ->where('movement_type', 'out')->value('notes'))->toContain('no volvió');
    });

    it('«Descontar a la agencia»: sale del stock y queda por descontar de su cierre, al precio de venta (o el monto que pone el dueño)', function () {
        $case = faFalta();
        faFalta(2);
        Sanctum::actingAs(User::find(1));
        $this->postJson("/api/custody/cases/{$case->id}/decide", ['decision' => 'charge', 'owed' => true])->assertOk();
        $this->postJson('/api/custody/cases/' . faCaso(2)->id . '/decide', ['decision' => 'charge', 'owed' => true, 'amount' => 12.5])->assertOk();

        expect(faStock())->toBe([16, 0]) // dos «Falta» apartadas (20 - 2 que salieron - 2 que se dan de baja)
            ->and(faCaso(1)->owed_closed_how)->toBe('charged')
            ->and(AgencyCharge::orderBy('id')->get()->map(fn ($c) => [(int) $c->custody_case_id, (int) $c->agency_id, (int) $c->quantity, (float) $c->amount_usd, $c->status])->all())
            ->toBe([[$case->id, 4, 1, 20.0, 'pending'], [faCaso(2)->id, 4, 1, 12.5, 'pending']])
            ->and(collect(faCaso(1)->events)->pluck('text')->implode(' '))->toContain('Por descontar a la agencia: $20,00')
            ->and(app(CustodyCases::class)->unreturnedByAgency()['PYP'])->toMatchArray(['open' => 0, 'charged' => 2]);
    });

    it('«Esperar»: sigue apartada y en la barra de la agencia; en 2 días te vuelve a salir', function () {
        $case = faFalta();
        Sanctum::actingAs(User::find(1));
        $this->postJson("/api/custody/cases/{$case->id}/decide", ['decision' => 'wait', 'owed' => true])->assertOk();
        expect(faCaso(1)->owed_state)->toBe('missing')->and(faCaso(1)->owed_wait_until->toDateString())->toBe('2026-12-09')
            ->and(faStock())->toBe([19, 1]);
        $data = faDueno($this);
        expect($data['to_decide'])->toBe([])->and(collect($data['open'])->firstWhere('id', $case->id)['status'])->toBe('owed_missing')
            ->and(app(CustodyCases::class)->ownerFacts())->toBe([])
            ->and(app(CustodyCases::class)->unreturnedByAgency()['PYP']['open'])->toBe(1); // en el día de pago, sí

        Carbon::setTestNow('2026-12-09 16:11:00');
        expect(collect(faDueno($this)['to_decide'])->pluck('id')->all())->toBe([$case->id]);
    });

    it('la agencia toca «Sí, ya la trajo»: vuelve a la venta; si lo deshace dentro del minuto, se aparta otra vez', function () {
        $case = faFalta();
        Sanctum::actingAs(User::find(4));
        $this->postJson('/api/custody/owed', ['case_ids' => [$case->id]])->assertOk();
        expect(faStock())->toBe([19, 0])->and(faCaso(1)->owed_closed_how)->toBe('brought');

        $this->postJson('/api/custody/undo', ['case_ids' => [$case->id]])->assertOk();
        expect(faCaso(1)->owed_state)->toBe('missing')->and(faStock())->toBe([19, 1])->and((int) faCaso(1)->owed_held)->toBe(1);
    });

    it('si la agencia corrige el nombre en la misma salida (era Pedro), no faltaba nada: lo apartado vuelve a la venta', function () {
        faFalta();
        expect(faStock())->toBe([19, 1]);
        Carbon::setTestNow('2026-12-07 16:15:00');
        faSale(1, 'En ruta', 'Pedro');
        expect(faCaso(1)->owed_closed_how)->toBe('same_rider')->and(faStock())->toBe([19, 0])->and((int) faCaso(1)->owed_held)->toBe(0);
    });

    it('el pedido la suelta sin volver a salir (se cancela otra vez): también se aparta', function () {
        faPedido(1, ['Asignar a agencia', 'En ruta', 'Cancelado'], 'Pedro');
        Carbon::setTestNow('2026-12-07 16:00:00');
        faPasa(1, 'Asignar a agencia');
        faPasa(1, 'Cancelado');
        expect(faCaso(1)->owed_state)->toBe('missing')->and(faStock())->toBe([20, 1]); // antes de la P1: [20, 0]
    });

    it('«No ha vuelto» (S1): el pedido sale con otra pieza y la de Pedro se aparta', function () {
        faPedido(1, ['Asignar a agencia'], 'Pedro');
        faSale(1, 'En ruta', 'Pedro');
        faPasa(1, 'Novedades');
        expect(faCaso(1)->kind)->toBe(CustodyCases::HOLD)->and(faStock())->toBe([19, 0]);

        Carbon::setTestNow('2026-12-08 10:00:00');
        $custody = app(CustodyCases::class);
        $ask = $custody->holdQuestion(Order::find(1), 'Novedades', 'Asignado a repartidor', 'María');
        $custody->answerHold($ask['cases'], 'not_back', 4, 'María');
        expect(faCaso(1)->owed_state)->toBe('missing')->and(faStock())->toBe([19, 1])->and((int) faCaso(1)->owed_held)->toBe(1);
    });

    it('si en el estante no queda ninguna, no se aparta nada (lo dice el historial); «Descontar» cobra igual', function () {
        DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 50)->update(['quantity' => 1]);
        $case = faFalta();
        expect(faStock())->toBe([0, 0])->and((int) $case->owed_held)->toBe(0)
            ->and(collect($case->events)->last()['text'])->toContain('No se apartó nada: en el estante no había ninguna');
        Sanctum::actingAs(User::find(1));
        $this->postJson("/api/custody/cases/{$case->id}/decide", ['decision' => 'charge', 'owed' => true])->assertOk();
        expect(faStock())->toBe([0, 0])->and(AgencyCharge::count())->toBe(1)->and(faCaso(1)->owed_closed_how)->toBe('charged');
    });

    it('lo que ya estaba en «Falta» al publicar se aparta solo en la tarea de cada 15 minutos (una vez)', function () {
        $case = faFalta();
        // como si fuera de antes de la P1: sin apartar
        DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 50)->update(['defective_stock' => 0]);
        DB::table('custody_cases')->where('id', $case->id)->update(['owed_held' => 0, 'owed_held_at' => null]);
        expect(faStock())->toBe([19, 0]);

        app(CustodyCases::class)->tick();
        expect(faStock())->toBe([19, 1])->and((int) faCaso(1)->owed_held)->toBe(1);
        app(CustodyCases::class)->tick();
        expect(faStock())->toBe([19, 1]);
    });

    it('solo el dueño decide, y solo sobre una pieza en «Falta»', function () {
        $case = faFalta();
        Sanctum::actingAs(User::find(4));
        $this->postJson("/api/custody/cases/{$case->id}/decide", ['decision' => 'lost', 'owed' => true])->assertForbidden();

        Sanctum::actingAs(User::find(1));
        $this->postJson("/api/custody/cases/{$case->id}/decide", ['decision' => 'origin', 'owed' => true])->assertStatus(422);
        $this->postJson("/api/custody/cases/{$case->id}/decide", ['decision' => 'found', 'owed' => true])->assertOk();
        $this->postJson("/api/custody/cases/{$case->id}/decide", ['decision' => 'lost', 'owed' => true])->assertStatus(422)
            ->assertJson(['message' => 'Esa pieza ya no está en «Falta».']);
        expect(faStock())->toBe([19, 0]);
    });
});

describe('P1: el conteo del sábado no la cuenta dos veces', function () {
    it('lo que debería haber en el estante ya no incluye la pieza apartada: la agencia cuenta lo que hay y cuadra', function () {
        faFalta();
        $counts = app(StockCounts::class);
        expect($counts->expected(2)['50|0'])->toBe(18); // 19 en el almacén, 1 apartada por la «Falta»

        $count = $counts->requestSpot(2, [50]);
        $count = $counts->submit($count, [['product_id' => 50, 'variant_id' => null, 'quantity' => 18]], 4, null);
        expect($count->status)->toBe('accepted')
            ->and(CustodyCase::where('kind', 'count_short')->count())->toBe(0); // no queda otro faltante por la misma pieza

        // Si Pedro la trae y el dueño decide «Apareció», vuelve a contarse
        Sanctum::actingAs(User::find(1));
        $this->postJson('/api/custody/cases/' . faCaso(1)->id . '/decide', ['decision' => 'found', 'owed' => true])->assertOk();
        expect($counts->expected(2)['50|0'])->toBe(19);
    });
});

describe('P1: «Tu día»', function () {
    it('dice las cuatro decisiones y por qué falta', function () {
        faFalta();
        $hoy = now()->toDateString();
        $o = ReminderRules::occurrence('custody_missing', $hoy, $hoy, ['custody_missing' => app(CustodyCases::class)->ownerFacts()]);
        expect($o['title'])->toStartWith('1 pieza no ha vuelto a su agencia')
            ->and($o['details'])->toContain('«Apareció», «Pérdida», «Descontar a la agencia» o «Esperar»')
            ->and($o['lines'][0]['note'])->toContain('Volvió a salir con María');
    });
});

// ── Revisión de la P1S2 (las tres revisiones del 15/12/2026) ────────────────────────────────────────────────────────────

describe('revisión de la P1S2: la «Falta»', function () {
    it('«Sí, ya la trajo» de la agencia: lo apartado vuelve a la venta, el historial lo dice y al dueño le llega la campanita (trampa 4, fidelidad 3)', function () {
        Notification::fake();
        faFalta();
        Sanctum::actingAs(User::find(4));
        $this->postJson('/api/custody/owed', ['case_ids' => [faCaso(1)->id]])->assertOk();
        $case = faCaso(1);
        expect(faStock())->toBe([19, 0])->and($case->owed_closed_how)->toBe('brought')
            ->and(collect($case->events)->firstWhere('kind', 'owed_brought')['text'])->toContain('Lo apartado vuelve a la venta')->not->toContain('El stock no cambia');
        Notification::assertSentTo(User::find(1), CustodyReminderNotification::class, fn ($x) => $x->toArray(User::find(1))['title'] === 'La agencia dice que ya trajo una pieza que faltaba'
            && str_contains($x->toArray(User::find(1))['message'], 'conteo sorpresa'));
        Notification::assertNotSentTo(User::find(4), CustodyReminderNotification::class);
    });

    it('si lo apartado no puede volver a la venta, ni «Apareció» ni «Sí, ya la trajo» dicen «listo»: la «Falta» sigue (trampa 10, fidelidad 6, regresiones 5)', function () {
        faFalta();
        DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 50)->update(['defective_stock' => 0]); // alguien la sacó de revisión
        Sanctum::actingAs(User::find(1));
        $this->postJson('/api/custody/cases/' . faCaso(1)->id . '/decide', ['decision' => 'found', 'owed' => true])->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_starts_with($m, 'No se pudo devolver la pieza a la venta'));
        Sanctum::actingAs(User::find(4));
        $this->postJson('/api/custody/owed', ['case_ids' => [faCaso(1)->id]])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Avísale al dueño'));
        $case = faCaso(1);
        expect($case->owed_state)->toBe('missing')->and((int) $case->owed_held)->toBe(1);
    });

    it('con el estante vacío se aparta cuando entra stock (en la tarea de cada 15 minutos), sin llenar el historial mientras no hay (regresiones 4)', function () {
        DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 50)->update(['quantity' => 1]);
        $case = faFalta();
        expect(faStock())->toBe([0, 0])->and((int) $case->owed_held)->toBe(0);
        $events = count(faCaso(1)->events);
        app(CustodyCases::class)->tick();
        expect(count(faCaso(1)->events))->toBe($events); // sigue sin haber: nada nuevo en el historial

        DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 50)->update(['quantity' => 5]); // entra una compra
        app(CustodyCases::class)->tick();
        $case = faCaso(1);
        expect(faStock())->toBe([5, 1])->and((int) $case->owed_held)->toBe(1)
            ->and(collect($case->events)->last()['text'])->toContain('Entró stock: se apartó 1');
        app(CustodyCases::class)->tick();
        expect(faStock())->toBe([5, 1]); // una sola vez
    });

    it('«Descontar» con el estante vacío: la pieza sale del stock sola cuando entra (no queda una pieza fantasma que el conteo cobraría otra vez)', function () {
        DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 50)->update(['quantity' => 1]);
        $case = faFalta();
        Sanctum::actingAs(User::find(1));
        $this->postJson("/api/custody/cases/{$case->id}/decide", ['decision' => 'charge', 'owed' => true])->assertOk();
        expect(faStock())->toBe([0, 0])->and((int) faCaso(1)->owed_out_due)->toBe(1)->and(AgencyCharge::count())->toBe(1);

        app(CustodyCases::class)->tick();
        expect(faStock())->toBe([0, 0]);
        DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 50)->update(['quantity' => 5]);
        app(CustodyCases::class)->tick();
        expect(faStock())->toBe([4, 0])->and((int) faCaso(1)->owed_out_due)->toBe(0)
            ->and(DB::table('inventory_movements')->where('movement_type', 'out')->where('notes', 'like', '%no volvió%')->count())->toBe(1);
        app(CustodyCases::class)->tick();
        expect(faStock())->toBe([4, 0])->and(AgencyCharge::count())->toBe(1);
    });

    it('si antes de decidir entró stock, «Pérdida» aparta y da de baja lo que faltaba (regresiones 4)', function () {
        DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 50)->update(['quantity' => 1]);
        $case = faFalta();
        DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 50)->update(['quantity' => 3]);
        Sanctum::actingAs(User::find(1));
        $this->postJson("/api/custody/cases/{$case->id}/decide", ['decision' => 'lost', 'owed' => true])->assertOk();
        expect(faStock())->toBe([2, 0])->and((int) faCaso(1)->owed_out_due)->toBe(0)->and(faCaso(1)->owed_closed_how)->toBe('lost');
    });

    it('al publicar, una «Falta» que un conteo ya contó después no se aparta: el conteo ya la dio por faltante (trampa 8)', function () {
        $case = faFalta();
        // como si fuera de antes de la P1: sin apartar
        DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 50)->update(['defective_stock' => 0]);
        DB::table('custody_cases')->where('id', $case->id)->update(['owed_held' => 0, 'owed_held_at' => null]);
        // el conteo del sábado se firmó después de que empezó a faltar
        $count = DB::table('stock_counts')->insertGetId(['warehouse_id' => 2, 'agency_id' => 4, 'kind' => 'weekly', 'status' => 'accepted',
            'submitted_at' => now()->addHour(), 'accepted_at' => now()->addHours(2), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('stock_count_lines')->insert(['count_id' => $count, 'product_id' => 50, 'variant_id' => null, 'expected' => 19, 'counted' => 18, 'final' => 18,
            'diff' => -1, 'outcome' => 'short', 'created_at' => now(), 'updated_at' => now()]);
        Carbon::setTestNow('2026-12-07 19:00:00');

        app(CustodyCases::class)->tick();
        $case = faCaso(1);
        expect(faStock())->toBe([19, 0])->and((int) $case->owed_held)->toBe(0)
            ->and(collect($case->events)->last()['kind'])->toBe('owed_short_counted')
            ->and(collect($case->events)->last()['text'])->toContain("el conteo #{$count}");
        app(CustodyCases::class)->tick();
        expect(collect(faCaso(1)->events)->where('kind', 'owed_short_counted')->count())->toBe(1);

        // «Descontar» cobra, pero no deja nada por sacar del stock (el conteo ya lo sacó)
        Sanctum::actingAs(User::find(1));
        $this->postJson("/api/custody/cases/{$case->id}/decide", ['decision' => 'charge', 'owed' => true])->assertOk();
        expect(faStock())->toBe([19, 0])->and((int) faCaso(1)->owed_out_due)->toBe(0);
    });

    it('«Tu día» no dice «ya está apartada» si no se pudo apartar (fidelidad 7, regresiones 7)', function () {
        DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 50)->update(['quantity' => 1]);
        faFalta();
        $hoy = now()->toDateString();
        $o = ReminderRules::occurrence('custody_missing', $hoy, $hoy, ['custody_missing' => app(CustodyCases::class)->ownerFacts()]);
        expect($o['details'])->not->toContain('ya está apartada')->and($o['details'])->toContain('se apartan del estante en cuanto hay piezas');
    });

    it('la agencia no ve en el justificante lo apartado ni lo que había en el estante (fidelidad 5, trampa 6b)', function () {
        DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 50)->update(['quantity' => 1]);
        $case = faFalta();
        Sanctum::actingAs(User::find(1));
        $this->postJson("/api/custody/cases/{$case->id}/decide", ['decision' => 'charge', 'owed' => true])->assertOk();
        $dueno = json_encode($this->getJson("/api/custody/cases/{$case->id}/statement")->assertOk()->json('data.history'), JSON_UNESCAPED_UNICODE);
        expect($dueno)->toContain('No se apartó nada');

        Sanctum::actingAs(User::find(4));
        $agencia = json_encode($this->getJson("/api/custody/cases/{$case->id}/statement")->assertOk()->json('data.history'), JSON_UNESCAPED_UNICODE);
        expect($agencia)->not->toContain('apart')->not->toContain('estante')->and($agencia)->toContain('se le descuenta a la agencia');
    });
});
