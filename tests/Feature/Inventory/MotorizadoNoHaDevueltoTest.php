<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\CustodyCase;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\OrderStock;
use App\Services\Inventory\PuntoCero;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// .224 «Lo que el motorizado no ha devuelto» (dueño, 14/12/2026: «Deben ser algo que se vea en el Kanban de las agencias para
// que las agencias estén fastidiando y repitiéndole al motorizado que tiene que devolver el producto y que nunca pase por alto
// eso»; «no le deja de aparecer el aviso a la agencia hasta que el motorizado regrese el producto»): la barra fija de la
// agencia (GET /api/custody/rider-bar) junta por motorizado lo que debe cada uno, y debajo lo que sigue con el motorizado
// después del cierre. El caso «Por devolver» guarda quién tenía la pieza al abrirse. En la base en memoria.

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

/**
 * Un pedido de la agencia ($agencia) con sus líneas [[producto, talla]] que pasa por estos estados, como en el sistema (el
 * registro y el stock). Con $rider, ese es el motorizado anotado al salir.
 */
function mdPedido(int $id, array $estados, ?string $rider = null, array $lineas = [[50, null]], int $agencia = 4): Order
{
    $st = DB::table('statuses')->pluck('id', 'description');
    DB::table('orders')->insert(['id' => $id, 'name' => "#{$id}", 'status_id' => $st['Nuevo'], 'agency_id' => $agencia, 'client_id' => 9,
        'rider_name' => $rider, 'rider_at' => $rider ? now() : null, 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
    foreach ($lineas as [$product, $variant]) {
        DB::table('order_products')->insert(['order_id' => $id, 'product_id' => $product, 'variant_id' => $variant, 'quantity' => 1]);
    }
    foreach ($estados as $estado) {
        mdPasa($id, $estado);
    }

    return Order::find($id);
}

function mdPasa(int $id, string $estado): void
{
    $st = DB::table('statuses')->pluck('id', 'description');
    DB::table('orders')->where('id', $id)->update(['status_id' => $st[$estado], 'updated_at' => now()]);
    DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $id, 'to_status_id' => $st[$estado], 'user_id' => 1, 'created_at' => now(), 'updated_at' => now()]);
    app(OrderStock::class)->sync(Order::find($id));
}

function mdCaso(int $order, int $product = 50): CustodyCase
{
    return CustodyCase::where('order_id', $order)->where('product_id', $product)->firstOrFail();
}

/** La barra de la agencia, como la lee el panel. */
function mdBarra($test, int $agencia = 4): array
{
    Sanctum::actingAs(User::find($agencia));

    return $test->getJson('/api/custody/rider-bar')->assertOk()->json('data');
}

describe('la pieza guarda quién la tenía', function () {
    it('al abrirse el caso copia el motorizado del pedido; si después lo despacha otro, la pieza sigue siendo del primero', function () {
        mdPedido(1, ['Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Rechazado'], 'Pedro');
        DB::table('orders')->where('id', 1)->update(['rider_name' => 'Luis']);

        expect(mdCaso(1)->rider_name)->toBe('Pedro')
            ->and(collect(mdCaso(1)->events)->first()['text'])->toContain('Lo tiene: Pedro');

        // La columna «Por recibir» y la ventana del día siguiente lo muestran en cada pieza
        Sanctum::actingAs(User::find(4));
        expect($this->getJson('/api/custody/agency')->json('data.0.pieces.0.rider'))->toBe('Pedro');

        // Sin motorizado anotado, la pieza queda sin nombre
        mdPedido(2, ['Asignar a agencia', 'En ruta', 'Cancelado']);
        expect(mdCaso(2)->rider_name)->toBeNull();
    });

    it('si el pedido pasa a otra agencia, el pedido olvida el nombre pero la pieza que vuelve a la primera lo guarda', function () {
        $order = mdPedido(1, ['Asignar a agencia', 'En ruta'], 'Pedro');

        $order->agency_id = 5; // el pedido se cambia de agencia (como lo hace el sistema: el stock lo mueve OrderStock)
        $order->save();
        app(OrderStock::class)->sync($order);

        expect($order->fresh()->rider_name)->toBeNull()
            ->and(CustodyCase::where('order_id', 1)->sole())->toMatchArray(['agency_id' => 4, 'rider_name' => 'Pedro']);
    });

    it('la pieza que se retira en un cambio también', function () {
        mdPedido(1, ['Asignar a agencia', 'En ruta', 'Entregado'], 'María');
        DB::table('orders')->where('id', 1)->update(['is_exchange' => true]);
        app(OrderStock::class)->intakeDefective(Order::find(1));

        expect(CustodyCase::where('order_id', 1)->where('kind', 'exchange')->sole()->rider_name)->toBe('María');
    });
});

describe('la barra: lo que debe cada motorizado', function () {
    it('junta por motorizado (y lo que no tiene nombre), con qué pasó, el pedido y cuánto lleva sin devolverse', function () {
        mdPedido(1, ['Asignar a agencia', 'En ruta', 'Rechazado'], 'Pedro');
        mdPedido(2, ['Asignar a agencia', 'En ruta', 'Rechazado'], 'Pedro', [[60, 602]]);
        mdPedido(3, ['Asignar a agencia', 'En ruta', 'Cancelado'], 'María');
        mdPedido(4, ['Asignar a agencia', 'En ruta', 'Cancelado']);
        mdPedido(5, ['Asignar a agencia', 'Cancelado'], 'Pedro'); // nunca salió de la bodega: no debe nada

        Carbon::setTestNow('2026-12-07 18:20:00');
        $bar = mdBarra($this);
        $owed = $bar['owed'];
        expect($owed['pieces'])->toBe(4)->and($owed['overdue_pieces'])->toBe(0)
            ->and($owed['summary'])->toBe('Pedro no ha devuelto 2 piezas · María 1 · sin motorizado anotado 1')
            ->and(array_column($owed['riders'], 'rider'))->toBe(['Pedro', 'María', null])
            ->and(array_column($owed['riders'], 'label'))->toBe(['Pedro', 'María', 'Sin motorizado anotado'])
            ->and(array_column($owed['riders'], 'pieces'))->toBe([2, 1, 1]);

        $chaleco = collect($owed['riders'][0]['items'])->firstWhere('order_id', 2);
        expect($chaleco)->toMatchArray([
            'order' => '#2', 'product' => 'Comprimax', 'size' => 'M', 'quantity' => 1, 'why' => 'Rechazado en la puerta',
            'status' => 'pending', 'overdue' => false, 'signal' => 'amber', 'signal_label' => 'Vence hoy 7:00 p. m.',
            'elapsed' => 'hace 3 h 20 min', 'in_column' => true,
        ])->and($chaleco['since_at'])->toBe('2026-12-07T15:00:00-04:00')
            ->and($chaleco)->not->toHaveKeys(['value', 'sale_value', 'unit_cost']); // la agencia no ve montos

        // Pasó el cierre: roja, «Vencida»
        Carbon::setTestNow('2026-12-07 19:05:00');
        $owed = mdBarra($this)['owed'];
        expect($owed['overdue_pieces'])->toBe(4)->and($owed['riders'][0]['overdue'])->toBeTrue()
            ->and($owed['riders'][0]['items'][0])->toMatchArray(['overdue' => true, 'signal' => 'red', 'signal_label' => 'Vencida']);
    });

    it('solo se va cuando la agencia la confirma o el dueño decide; «Esperar» y el plazo extra no la quitan', function () {
        foreach (range(1, 8) as $id) {
            mdPedido($id, ['Asignar a agencia', 'En ruta', 'Rechazado'], 'Pedro');
        }
        $custody = app(CustodyCases::class);

        Sanctum::actingAs(User::find(4));
        $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => mdCaso(1)->id, 'qty' => 1, 'condition' => 'good']]])->assertOk();
        $custody->decide(mdCaso(2), 'found', 1);
        $custody->decide(mdCaso(3), 'lost', 1, 'no apareció');
        $custody->decide(mdCaso(4), 'charge', 1);
        $custody->decide(mdCaso(5), 'wait', 1);

        Carbon::setTestNow('2026-12-08 09:10:00'); // al día siguiente, la ventana
        $custody->answer(mdCaso(6), false, false, 'rider_has', null, 4);
        $custody->answer(mdCaso(7), false, false, 'lost_street', null, 4);
        $custody->answer(mdCaso(8), false, false, 'client_has', null, 4);

        $items = collect(mdBarra($this)['owed']['riders'][0]['items'])->keyBy('order_id');
        expect($items->keys()->sort()->values()->all())->toBe([5, 6, 7, 8])
            ->and($items[6])->toMatchArray(['status' => 'extended', 'signal' => 'amber', 'signal_label' => 'Plazo extra hasta hoy 7:00 p. m.',
                'note' => 'Respondiste: el motorizado todavía la tiene.', 'in_column' => true])
            ->and($items[7])->toMatchArray(['status' => 'missing', 'in_column' => false, 'note' => 'Dijiste que se perdió o se dañó en la calle: lo decide el dueño.'])
            ->and($items[5]['note'])->toBe('El dueño decidió esperar: sigue por devolver.');

        // Lo que la agencia confirma, sale de la barra
        $this->postJson('/api/custody/arrive', ['lines' => [['case_id' => mdCaso(6)->id, 'qty' => 1, 'condition' => 'good']]])->assertOk();
        expect(collect(mdBarra($this)['owed']['riders'][0]['items'])->pluck('order_id')->sort()->values()->all())->toBe([5, 7, 8]);
    });

    it('cada agencia ve solo lo suyo; el dueño la ve con ?agency_id=', function () {
        mdPedido(1, ['Asignar a agencia', 'En ruta', 'Rechazado'], 'Pedro');
        mdPedido(2, ['Asignar a agencia', 'En ruta', 'Rechazado'], 'Kike', [[50, null]], 5);

        expect(array_column(mdBarra($this, 5)['owed']['riders'], 'rider'))->toBe(['Kike'])
            ->and(array_column(mdBarra($this, 4)['owed']['riders'], 'rider'))->toBe(['Pedro']);

        Sanctum::actingAs(User::find(1));
        $this->getJson('/api/custody/rider-bar?agency_id=4')->assertOk()->assertJsonPath('data.owed.riders.0.rider', 'Pedro');
        $this->getJson('/api/custody/rider-bar')->assertOk()->assertJsonPath('data.owed.pieces', 0);
    });
});

describe('la barra: lo que sigue con el motorizado después del cierre', function () {
    it('cuenta «Asignado a repartidor», «En ruta» y las «Novedades» que salieron con el motorizado, aunque «Por devolver» esté apagado', function () {
        Setting::set(CustodyCases::SETTING_SWITCH, ''); // «Por devolver» apagado
        Carbon::setTestNow('2026-12-05 11:00:00');      // el sábado
        mdPedido(12, ['Asignar a agencia', 'Asignado a repartidor'], 'María');
        mdPedido(13, ['Asignar a agencia', 'En ruta', 'Novedades'], 'Pedro');
        mdPedido(14, ['Asignar a agencia', 'Novedades'], 'Pedro');          // nunca salió de la bodega (apagado: la S1 no la cuenta)
        mdPedido(15, ['Asignar a agencia', 'En ruta'], 'Kike', [[50, null]], 5); // de otra agencia
        Carbon::setTestNow('2026-12-07 09:10:00');      // el lunes
        mdPedido(11, ['Asignar a agencia', 'En ruta'], 'Pedro');

        Carbon::setTestNow('2026-12-07 15:00:00');      // todavía no cierra: solo lo de días anteriores
        $street = mdBarra($this)['street'];
        // Revisión de la S1 (m1 de los casos): con «Por devolver» apagado, la novedad sin salida (#14) no cuenta como salida
        expect($street['count'])->toBe(2)->and(array_column($street['orders'], 'order_id'))->toBe([12, 13])
            ->and($street['orders'][0])->toMatchArray(['order' => '#12', 'rider' => 'María', 'rider_label' => 'María', 'status' => 'Asignado a repartidor',
                'label' => 'Asignado a repartidor desde el 05/12 11:00 a. m.', 'products' => 'Solo Brillo'])
            ->and($street['orders'][1])->toMatchArray(['rider' => 'Pedro', 'status' => 'Novedades'])
            ->and(mdBarra($this)['owed']['pieces'])->toBe(0);

        Carbon::setTestNow('2026-12-07 19:05:00');      // ya cerró PYP: también lo de hoy
        $street = mdBarra($this)['street'];
        expect(array_column($street['orders'], 'order_id'))->toBe([12, 13, 11])
            ->and($street['orders'][2])->toMatchArray(['rider' => 'Pedro', 'status' => 'En ruta', 'label' => 'En ruta desde las 9:10 a. m.']);

        // Sin motorizado anotado, lo dice
        DB::table('orders')->where('id', 11)->update(['rider_name' => null]);
        expect(mdBarra($this)['street']['orders'][2])->toMatchArray(['rider' => null, 'rider_label' => 'Sin motorizado anotado']);

        // La otra agencia solo ve lo suyo
        expect(array_column(mdBarra($this, 5)['street']['orders'], 'order_id'))->toBe([15]);
    });
});

describe('revisión de la .224', function () {
    it('Admin o Gerente sin nombre, de «Novedades» o «Novedad Solucionada» a «En ruta»: sigue el mismo si la pieza salió con él', function () {
        $admin = User::find(1);
        $riders = app(\App\Services\Agencies\AgencyRiders::class);

        // Salió con Pedro, novedad, solucionada: vuelve a salir sin nombre → sigue Pedro (no se borra)
        $salio = mdPedido(1, ['Asignar a agencia', 'En ruta', 'Novedades', 'Novedad Solucionada'], 'Pedro');
        expect($riders->departure($salio, $admin, null, 'Novedad Solucionada', 'En ruta'))->toMatchArray(['ok' => true, 'set' => false])
            ->and($riders->departure($salio, $admin, '  ', 'Novedades', 'En ruta'))->toMatchArray(['ok' => true, 'set' => false]);

        // El nombre es de una salida vieja: volvió (la pieza regresó), se mandó otra vez y la novedad se reportó sin salir
        $viejo = mdPedido(2, ['Asignar a agencia', 'En ruta', 'Cancelado'], 'Pedro');
        Carbon::setTestNow('2026-12-07 17:00:00');
        foreach (['Asignar a agencia', 'Novedades', 'Novedad Solucionada'] as $estado) {
            mdPasa(2, $estado);
        }
        expect($riders->departure($viejo->fresh(), $admin, null, 'Novedad Solucionada', 'En ruta'))->toMatchArray(['ok' => true, 'set' => true, 'name' => null]);

        // La agencia siempre tiene que decirlo
        expect($riders->departure($salio, User::find(4), null, 'Novedad Solucionada', 'En ruta'))->toMatchArray(['ok' => false]);
    });

    it('la barra hace las mismas consultas con 2 que con 8 piezas y pedidos en la calle (se pide cada minuto por agencia)', function () {
        $consultas = function () {
            $n = 0;
            DB::listen(function () use (&$n) { $n++; });
            $bar = mdBarra($this);
            $total = $n;
            $n = -1_000_000; // lo que viene después no cuenta

            return [$total, $bar];
        };
        $armar = function (int $desde, int $cuantos) {
            Carbon::setTestNow('2026-12-05 11:00:00');
            foreach (range($desde, $desde + $cuantos - 1) as $id) {
                mdPedido($id, ['Asignar a agencia', 'En ruta', 'Rechazado'], 'Pedro', [[50, null], [60, 602]]);
                mdPedido($id + 100, ['Asignar a agencia', 'En ruta', 'Novedades'], 'María', [[60, 601], [50, null]]);
                mdPedido($id + 200, ['Asignar a agencia', 'Asignado a repartidor'], 'Kike', [[60, 602]]);
            }
            Carbon::setTestNow('2026-12-07 15:00:00');
        };

        // S1: las «Novedades» de María abren «Por confirmar»: están arriba, con lo que debe cada motorizado, y no se repiten abajo
        $armar(1, 2);
        [$pocas, $bar] = $consultas();
        expect($bar['owed']['pieces'])->toBe(8)->and($bar['owed']['to_confirm'])->toBe(4)->and($bar['street']['count'])->toBe(2)
            ->and($bar['street']['orders'][0]['products'])->toBe('Comprimax (talla M)');

        $armar(11, 6);
        [$muchas, $bar] = $consultas();
        expect($bar['owed']['pieces'])->toBe(32)->and($bar['owed']['to_confirm'])->toBe(16)->and($bar['street']['count'])->toBe(8)->and($muchas)->toBe($pocas);
    });

    it('la columna «Por recibir» y la ventana del día siguiente no le mandan montos a la agencia (el dueño sí los ve)', function () {
        mdPedido(1, ['Asignar a agencia', 'En ruta', 'Rechazado'], 'Pedro');
        $montos = ['value', 'sale_value', 'unit_cost'];

        Sanctum::actingAs(User::find(4));
        $pieza = $this->getJson('/api/custody/agency')->assertOk()->json('data.0.pieces.0');
        expect($pieza['rider'])->toBe('Pedro')->and($pieza)->not->toHaveKeys($montos);

        Carbon::setTestNow('2026-12-08 09:10:00'); // al día siguiente
        $manana = $this->getJson('/api/custody/morning')->assertOk()->json('data.pieces.0');
        expect($manana['rider'])->toBe('Pedro')->and($manana)->not->toHaveKeys($montos);

        Sanctum::actingAs(User::find(1));
        expect($this->getJson('/api/custody/agency?agency_id=4')->assertOk()->json('data.0.pieces.0'))->toHaveKeys($montos);
    });
});

describe('el dueño', function () {
    it('ve el motorizado de cada pieza en «Piezas en la calle», en su línea de tiempo y en el justificante', function () {
        mdPedido(1, ['Asignar a agencia', 'En ruta', 'Rechazado'], 'Pedro');
        mdPedido(2, ['Asignar a agencia', 'En ruta'], 'María');
        Sanctum::actingAs(User::find(1));

        $data = $this->getJson('/api/custody/overview')->assertOk()->json('data');
        expect($data['open'][0]['rider'])->toBe('Pedro')
            ->and(collect($data['street'])->firstWhere('order_id', 2)['rider'])->toBe('María');

        $id = mdCaso(1)->id;
        expect(collect($this->getJson("/api/custody/cases/{$id}")->json('data.history'))->pluck('text')->implode(' '))->toContain('Lo tiene: Pedro');
        $this->getJson("/api/custody/cases/{$id}/statement")->assertOk()->assertJsonPath('data.rider', 'Pedro');
    });
});

// ── Revisión de la .224: la pieza que el pedido vuelve a usar sin que la agencia la confirmara ─────────────────────────────
// Dueño (14/12/2026): «no le deja de aparecer el aviso a la agencia hasta que el motorizado regrese el producto»; «que nunca
// pase por alto eso». Antes, si el pedido con su pieza «Por devolver» se volvía a mandar, el sistema usaba esa misma pieza
// (reclaim) y la barra se apagaba aunque Pedro nunca la trajo. El stock sigue igual; la barra sigue preguntando.

/** El pedido sale con este motorizado (como lo anota Agencies\AgencyRiders en cada salida: el nombre y la hora). */
function mdSale(int $id, string $estado, ?string $rider): void
{
    DB::table('orders')->where('id', $id)->update(['rider_name' => $rider, 'rider_at' => $rider !== null ? now() : null]);
    mdPasa($id, $estado);
}

/** [total, en revisión] del producto en la bodega de la agencia. */
function mdStock(int $product = 50, int $warehouse = 2): array
{
    $inv = DB::table('inventories')->where('warehouse_id', $warehouse)->where('product_id', $product)->first();

    return [(int) $inv->quantity, (int) $inv->defective_stock];
}

/** La pieza de ese pedido en la barra de la agencia (o null). */
function mdEnBarra($test, int $order, int $agencia = 4): ?array
{
    return collect(mdBarra($test, $agencia)['owed']['riders'])->flatMap(fn ($g) => $g['items'])->firstWhere('order_id', $order);
}

describe('revisión de la .224: el pedido vuelve a salir con la pieza que la agencia no confirmó', function () {
    it('la barra sigue: «La pieza de #1 la tiene Pedro: ¿ya te la trajo?»; el stock no cambia; la agencia la confirma (y lo puede deshacer)', function () {
        mdPedido(1, ['Asignar a agencia', 'En ruta', 'Cancelado'], 'Pedro');
        expect(mdStock())->toBe([20, 1]); // volvió «Por devolver»: en revisión

        Carbon::setTestNow('2026-12-07 16:00:00');
        mdPasa(1, 'Asignar a agencia'); // la vendedora lo vuelve a mandar: el pedido usa la misma pieza (como antes)
        $case = mdCaso(1);
        expect(mdStock())->toBe([19, 0])
            ->and($case->status)->toBe('reclaimed')
            ->and($case->owed_state)->toBe('open')->and((int) $case->owed_qty)->toBe(1);

        $bar = mdBarra($this);
        expect($bar['owed']['pieces'])->toBe(1)->and($bar['owed']['summary'])->toBe('Pedro no ha devuelto 1 pieza')
            ->and(mdEnBarra($this, 1))->toMatchArray(['case_id' => $case->id, 'owed' => true, 'status' => 'owed', 'in_column' => false,
                'question' => 'La pieza de #1 la tiene Pedro: ¿ya te la trajo?', 'signal' => 'amber', 'quantity' => 1]);

        // El dueño la ve en «Piezas en la calle» › «Por devolver», con el motorizado
        Sanctum::actingAs(User::find(1));
        $data = $this->getJson('/api/custody/overview')->assertOk()->json('data');
        expect(collect($data['open'])->firstWhere('id', $case->id))->toMatchArray(['status' => 'owed', 'rider' => 'Pedro', 'remaining' => 1])
            ->and($data['scoreboard']['to_return'])->toBe(1)->and($data['to_decide'])->toBe([])
            ->and(collect($data['history'])->pluck('id')->all())->not->toContain($case->id);

        // La agencia: «Sí, ya la trajo» (queda quién y cuándo); el stock no cambia
        Carbon::setTestNow('2026-12-07 16:30:00');
        Sanctum::actingAs(User::find(4));
        $this->postJson('/api/custody/owed', ['case_ids' => [$case->id]])->assertOk();
        $case->refresh();
        expect($case->owed_state)->toBe('closed')->and($case->owed_closed_how)->toBe('brought')
            ->and((int) $case->owed_closed_by)->toBe(4)->and($case->owed_closed_at->format('H:i'))->toBe('16:30')
            ->and(collect($case->events)->last()['text'])->toContain('La agencia confirmó que Pedro ya trajo la pieza')
            ->and(mdBarra($this)['owed']['pieces'])->toBe(0)->and(mdStock())->toBe([19, 0]);

        // Dentro del minuto, se deshace: vuelve a la barra
        $this->postJson('/api/custody/undo', ['case_ids' => [$case->id]])->assertOk();
        expect(mdCaso(1)->owed_state)->toBe('open')->and(mdBarra($this)['owed']['pieces'])->toBe(1);

        // Pasado el minuto, ya no
        $this->postJson('/api/custody/owed', ['case_ids' => [$case->id]])->assertOk();
        Carbon::setTestNow('2026-12-07 16:32:00');
        $this->postJson('/api/custody/undo', ['case_ids' => [$case->id]])->assertStatus(422);
        expect(mdCaso(1)->owed_state)->toBe('closed');
    });

    it('se quita sola si vuelve a salir con el MISMO motorizado (es la misma pieza), también escrito distinto', function () {
        mdPedido(1, ['Asignar a agencia', 'En ruta', 'Rechazado'], 'Pedro');
        mdPasa(1, 'Asignar a agencia');
        expect(mdCaso(1)->owed_state)->toBe('open');

        mdSale(1, 'Asignado a repartidor', 'pedro');
        $case = mdCaso(1);
        expect($case->owed_state)->toBe('closed')->and($case->owed_closed_how)->toBe('same_rider')
            ->and(collect($case->events)->last()['text'])->toContain('Volvió a salir con Pedro: es la misma pieza')
            ->and(mdBarra($this)['owed']['pieces'])->toBe(0)->and(mdStock())->toBe([19, 0]);
    });

    it('se quita sola si se entrega con ese mismo motorizado; con un nombre de una salida vieja, no', function () {
        mdPedido(1, ['Asignar a agencia', 'En ruta', 'Rechazado'], 'Pedro');
        mdPedido(2, ['Asignar a agencia', 'En ruta', 'Rechazado'], 'Pedro');
        Carbon::setTestNow('2026-12-07 17:00:00');
        mdPasa(1, 'Asignar a agencia');
        mdPasa(2, 'Asignar a agencia');

        mdSale(1, 'Entregado', 'Pedro'); // anotado en esta salida
        mdPasa(2, 'Entregado');          // el nombre es el de la salida de las 3:00 p. m.: no dice quién lo llevó ahora

        expect(mdCaso(1)->owed_state)->toBe('closed')->and(mdCaso(1)->owed_closed_how)->toBe('same_rider')
            ->and(mdCaso(2)->owed_state)->toBe('missing')->and(mdCaso(2)->owed_note)->toBe('Se entregó sin el motorizado anotado en esta salida');
    });

    // P1S2 (P1, pregunta 35): desde ahora la pieza que falta se aparta (pasa a revisión, no se vende) y el dueño la decide con las cuatro
    // decisiones (sus pruebas, en FaltaApartadaTest)
    it('si sale con OTRO motorizado (María), Pedro sigue debiendo la suya: falta una pieza, se aparta y el dueño la decide', function () {
        mdPedido(1, ['Asignar a agencia', 'En ruta', 'Rechazado'], 'Pedro');
        mdPasa(1, 'Asignar a agencia');
        expect(mdStock())->toBe([19, 0]);

        Carbon::setTestNow('2026-12-07 16:00:00');
        mdSale(1, 'Asignado a repartidor', 'María'); // María lleva otra pieza del estante; Pedro todavía tiene la suya
        $case = mdCaso(1);
        expect($case->owed_state)->toBe('missing')->and($case->owed_note)->toBe('Volvió a salir con María')
            ->and($case->owed_missing_at->format('H:i'))->toBe('16:00')
            ->and(mdStock())->toBe([19, 1]); // P1S2: se aparta una del estante (antes, el sistema contaba una pieza más de las que hay)

        // La agencia lo sigue viendo a nombre de Pedro, en rojo
        $item = mdEnBarra($this, 1);
        expect(mdBarra($this)['owed']['riders'][0]['rider'])->toBe('Pedro')
            ->and($item)->toMatchArray(['owed' => true, 'status' => 'owed_missing', 'signal' => 'red', 'signal_label' => 'Falta', 'overdue' => true,
                'question' => 'La pieza de #1 la tiene Pedro: ¿ya te la trajo?'])
            ->and($item['note'])->toBe('Salió con María con otra pieza del estante: Pedro todavía tiene la suya. Lo sabe el dueño.');

        // Se entrega con María: sigue faltando (y apartada)
        mdSale(1, 'En ruta', 'María');
        mdPasa(1, 'Entregado');
        expect(mdCaso(1)->owed_state)->toBe('missing')->and(mdStock())->toBe([19, 1]);

        // El dueño: «Te toca decidir», con el motorizado; también en «Tu día» y en «Pagar a las agencias»
        Sanctum::actingAs(User::find(1));
        $data = $this->getJson('/api/custody/overview')->assertOk()->json('data');
        $row = collect($data['to_decide'])->firstWhere('id', $case->id);
        expect($row)->toMatchArray(['status' => 'owed_missing', 'rider' => 'Pedro', 'remaining' => 1])
            ->and(array_column($row['decisions'], 'key'))->toBe(['found', 'lost', 'charge', 'wait']) // P1S2: las cuatro decisiones
            ->and($row['owed']['text'])->toContain('Volvió a salir con María')
            ->and($data['scoreboard']['to_decide'])->toBe(1);
        $hoy = now()->toDateString();
        $o = \App\Services\Calendar\Rules\ReminderRules::occurrence('custody_missing', $hoy, $hoy, ['custody_missing' => app(CustodyCases::class)->ownerFacts()]);
        expect($o['title'])->toStartWith('1 pieza no ha vuelto a su agencia')->and($o['lines'][0]['note'])->toContain('Volvió a salir con María');
        expect(app(CustodyCases::class)->unreturnedByAgency()['PYP']['open'])->toBe(1);

        // Pedro la trae: el dueño (o la agencia) la cierra. P1S2: lo apartado vuelve a la venta
        $this->postJson('/api/custody/owed', ['case_ids' => [$case->id]])->assertOk();
        expect(mdCaso(1)->owed_state)->toBe('closed')->and(mdCaso(1)->owed_closed_how)->toBe('owner')->and(mdStock())->toBe([19, 0])
            ->and(app(CustodyCases::class)->ownerFacts())->toBe([]);
    });

    it('si el pedido suelta la pieza sin volver a salir (se cancela otra vez), también falta', function () {
        mdPedido(1, ['Asignar a agencia', 'En ruta', 'Cancelado'], 'Pedro');
        Carbon::setTestNow('2026-12-07 16:00:00');
        mdPasa(1, 'Asignar a agencia');
        mdPasa(1, 'Cancelado'); // nunca volvió a salir: la pieza vuelve a la venta en el sistema, pero la tiene Pedro

        expect(mdStock())->toBe([20, 1]) // P1S2: por eso se aparta una del estante
            ->and(mdCaso(1)->owed_state)->toBe('missing')->and(mdCaso(1)->owed_note)->toBe('El pedido la soltó sin volver a salir')
            ->and(mdEnBarra($this, 1))->toMatchArray(['status' => 'owed_missing']);
    });

    it('la que la agencia dio por perdida en la calle falta desde que el pedido la vuelve a usar, y no se quita sola', function () {
        mdPedido(1, ['Asignar a agencia', 'En ruta', 'Rechazado'], 'Pedro');
        Carbon::setTestNow('2026-12-08 09:10:00');
        app(CustodyCases::class)->answer(mdCaso(1), false, false, 'lost_street', null, 4);
        mdPasa(1, 'Asignar a agencia');
        expect(mdCaso(1)->owed_state)->toBe('missing')->and(mdCaso(1)->owed_note)->toBe('La agencia había dicho que se perdió en la calle');

        mdSale(1, 'Asignado a repartidor', 'Pedro');
        expect(mdCaso(1)->owed_state)->toBe('missing');
    });

    it('solo la agencia de la pieza la confirma; el dueño por la agencia escribe por qué', function () {
        mdPedido(1, ['Asignar a agencia', 'En ruta', 'Rechazado'], 'Pedro');
        mdPasa(1, 'Asignar a agencia');
        $id = mdCaso(1)->id;

        Sanctum::actingAs(User::find(5));
        $this->postJson('/api/custody/owed', ['case_ids' => [$id]])->assertForbidden();

        Sanctum::actingAs(User::find(1));
        $this->postJson('/api/custody/owed', ['case_ids' => [$id]])->assertStatus(422)
            ->assertJson(['message' => 'Escribe por qué lo confirmas tú por la agencia.']);
        $this->postJson('/api/custody/owed', ['case_ids' => [$id], 'note' => 'Me escribió la agencia'])->assertOk();
        expect(mdCaso(1)->owed_closed_how)->toBe('owner')
            ->and(collect(mdCaso(1)->events)->last()['text'])->toContain('Motivo: Me escribió la agencia');

        // Lo que ya se confirmó no se confirma dos veces
        $this->postJson('/api/custody/owed', ['case_ids' => [$id], 'note' => 'otra vez'])->assertStatus(422);
    });

    it('una agencia con «Vista Lite» recibe la barra, «Por recibir» y la ventana del día siguiente igual (el servidor no la trata distinto)', function () {
        DB::table('users')->where('id', 4)->update(['is_lite_view' => true]);
        mdPedido(1, ['Asignar a agencia', 'En ruta', 'Rechazado'], 'Pedro');

        expect(mdBarra($this)['owed']['summary'])->toBe('Pedro no ha devuelto 1 pieza');
        $this->getJson('/api/custody/agency')->assertOk()->assertJsonPath('data.0.pieces.0.rider', 'Pedro');
        Carbon::setTestNow('2026-12-08 09:10:00');
        $this->getJson('/api/custody/morning')->assertOk()->assertJsonPath('data.pieces.0.rider', 'Pedro');
    });
});

// ── Revisión de la .224, los huecos que encontraron los revisores ───────────────────────────────────────────────────────────
// Dueño (14/12/2026): «no le deja de aparecer el aviso a la agencia hasta que el motorizado regrese el producto»; «que nunca
// pase por alto eso». Lo que el motorizado todavía debe se decide con el último motorizado anotado en esa misma salida, solo
// se quita solo si el pedido lleva esa misma pieza, y lo que ya falta de antes nunca se quita solo.

describe('revisión de la .224: los huecos de «se quita sola»', function () {
    it('Pedro en «Asignado a repartidor» y María en «En ruta» (la misma salida): falta una pieza, aunque primero se quitó', function () {
        mdPedido(1, ['Asignar a agencia', 'En ruta', 'Rechazado'], 'Pedro');
        Carbon::setTestNow('2026-12-07 16:00:00');
        mdPasa(1, 'Asignar a agencia');
        Carbon::setTestNow('2026-12-07 16:10:00');
        mdSale(1, 'Asignado a repartidor', 'Pedro');
        expect(mdCaso(1)->owed_state)->toBe('closed')->and(mdBarra($this)['owed']['pieces'])->toBe(0);

        Carbon::setTestNow('2026-12-07 16:15:00');
        mdSale(1, 'En ruta', 'María'); // la agencia cambió el motorizado: María lleva otra pieza del estante
        $case = mdCaso(1);
        expect($case->owed_state)->toBe('missing')->and($case->owed_rider)->toBe('María')->and($case->owed_note)->toBe('Volvió a salir con María')
            ->and($case->owed_closed_at)->toBeNull()->and($case->owed_closed_how)->toBeNull()
            ->and(collect($case->events)->pluck('text')->implode(' '))->toContain('En la misma salida se cambió el motorizado de Pedro a María')
            ->and(mdEnBarra($this, 1))->toMatchArray(['status' => 'owed_missing', 'signal_label' => 'Falta'])
            ->and(mdStock())->toBe([19, 1]); // P1S2: la que falta se aparta

        mdPasa(1, 'Entregado');
        expect(mdCaso(1)->owed_state)->toBe('missing');
    });

    it('María en «Asignado a repartidor» y Pedro en «En ruta» (la agencia corrigió el nombre en la misma salida): es la misma pieza', function () {
        mdPedido(1, ['Asignar a agencia', 'En ruta', 'Rechazado'], 'Pedro');
        Carbon::setTestNow('2026-12-07 16:00:00');
        mdPasa(1, 'Asignar a agencia');
        Carbon::setTestNow('2026-12-07 16:10:00');
        mdSale(1, 'Asignado a repartidor', 'María');
        expect(mdCaso(1)->owed_state)->toBe('missing');

        Carbon::setTestNow('2026-12-07 16:15:00');
        mdSale(1, 'En ruta', 'Pedro');
        $case = mdCaso(1);
        expect($case->owed_state)->toBe('closed')->and($case->owed_closed_how)->toBe('same_rider')
            ->and(collect($case->events)->last()['text'])->toContain('Se corrigió el motorizado en la misma salida: salió con Pedro');

        // Lo que faltaba desde una salida anterior no se corrige así: salió con María, novedad, y vuelve a salir con Pedro
        mdPedido(2, ['Asignar a agencia', 'En ruta', 'Rechazado'], 'Pedro');
        Carbon::setTestNow('2026-12-07 16:20:00');
        mdPasa(2, 'Asignar a agencia');
        mdSale(2, 'Asignado a repartidor', 'María');
        mdPasa(2, 'Novedades');
        Carbon::setTestNow('2026-12-07 16:40:00');
        mdPasa(2, 'Novedad Solucionada');
        mdSale(2, 'En ruta', 'Pedro');
        expect(mdCaso(2)->owed_state)->toBe('missing');
    });

    it('Admin o Gerente sin nombre: el motorizado anotado al empezar esta salida vale aunque el pedido use la pieza después', function () {
        mdPedido(1, ['Asignar a agencia', 'En ruta', 'Cancelado'], 'Pedro');
        Carbon::setTestNow('2026-12-07 16:00:00');
        mdSale(1, 'Asignado a repartidor', 'Pedro'); // .291: desde «Cancelado» ya vuelve a apartar la pieza (la que Pedro tenía)
        expect(mdCaso(1)->owed_state)->toBe('closed')->and(mdCaso(1)->owed_closed_how)->toBe('same_rider');

        Carbon::setTestNow('2026-12-07 16:05:00');
        mdPasa(1, 'En ruta'); // sin escribir nombre: sigue Pedro (anotado a las 4:00) y la pieza no se cuenta otra vez
        expect(mdCaso(1)->owed_state)->toBe('closed')->and(mdCaso(1)->owed_closed_how)->toBe('same_rider');
    });

    it('si le cambian la talla antes de salir, la pieza que tiene Pedro falta y no se quita aunque salga con Pedro', function () {
        mdPedido(1, ['Asignar a agencia', 'En ruta', 'Cancelado'], 'Pedro', [[60, 601]]);
        Carbon::setTestNow('2026-12-07 16:00:00');
        mdPasa(1, 'Asignar a agencia');
        expect(mdCaso(1, 60)->owed_state)->toBe('open');

        Carbon::setTestNow('2026-12-07 16:10:00');
        DB::table('order_products')->where('order_id', 1)->update(['variant_id' => 602]); // de S a M
        app(OrderStock::class)->sync(Order::find(1));
        expect(mdCaso(1, 60)->owed_state)->toBe('missing');

        Carbon::setTestNow('2026-12-07 16:20:00');
        mdSale(1, 'Asignado a repartidor', 'Pedro');
        mdSale(1, 'En ruta', 'Pedro');
        mdPasa(1, 'Entregado');
        expect(mdCaso(1, 60)->owed_state)->toBe('missing')->and(CustodyCase::where('order_id', 1)->count())->toBe(1);
    });

    it('si el pedido pasa a otra agencia, la pieza falta en la primera aunque en la otra salga con un motorizado del mismo nombre', function () {
        mdPedido(1, ['Asignar a agencia', 'En ruta', 'Cancelado'], 'Pedro');
        Carbon::setTestNow('2026-12-07 16:00:00');
        mdPasa(1, 'Asignar a agencia');
        Carbon::setTestNow('2026-12-07 16:10:00');
        DB::table('orders')->where('id', 1)->update(['agency_id' => 5, 'rider_name' => null, 'rider_at' => null]); // pasa a Dalgo
        app(OrderStock::class)->sync(Order::find(1));
        expect(mdCaso(1)->owed_state)->toBe('missing');

        Carbon::setTestNow('2026-12-07 16:20:00');
        mdSale(1, 'Asignado a repartidor', 'Pedro'); // el Pedro de Dalgo
        mdSale(1, 'En ruta', 'Pedro');
        expect(mdCaso(1)->owed_state)->toBe('missing')->and(mdEnBarra($this, 1, 4))->toMatchArray(['status' => 'owed_missing']);
    });

    it('si le bajan la cantidad, lo que el pedido soltó falta (y no se quita al salir con Pedro)', function () {
        mdPedido(1, ['Asignar a agencia', 'En ruta', 'Cancelado'], 'Pedro', [[50, null], [50, null]]);
        expect((int) mdCaso(1)->quantity)->toBe(2);
        Carbon::setTestNow('2026-12-07 16:00:00');
        mdPasa(1, 'Asignar a agencia');
        expect((int) mdCaso(1)->owed_qty)->toBe(2)->and(mdCaso(1)->owed_state)->toBe('open');

        Carbon::setTestNow('2026-12-07 16:10:00');
        DB::table('order_products')->where('id', DB::table('order_products')->where('order_id', 1)->value('id'))->delete(); // de 2 a 1
        app(OrderStock::class)->sync(Order::find(1));
        $case = mdCaso(1);
        expect($case->owed_state)->toBe('missing')->and($case->owed_note)->toBe('El pedido soltó 1 de las 2 piezas sin volver a salir')
            ->and((int) $case->owed_qty)->toBe(2);

        Carbon::setTestNow('2026-12-07 16:20:00');
        mdSale(1, 'Asignado a repartidor', 'Pedro');
        mdSale(1, 'En ruta', 'Pedro');
        expect(mdCaso(1)->owed_state)->toBe('missing');
    });

    it('la pieza sin motorizado anotado (de antes de la .224) sigue preguntando, sin decir que falta, y no se cuenta dos veces', function () {
        mdPedido(1, ['Asignar a agencia', 'En ruta', 'Cancelado']); // sin motorizado anotado
        Carbon::setTestNow('2026-12-07 16:00:00');
        mdPasa(1, 'Asignar a agencia');
        Carbon::setTestNow('2026-12-07 16:10:00');
        mdSale(1, 'Asignado a repartidor', 'Pedro');
        $case = mdCaso(1);
        expect($case->owed_state)->toBe('open')->and($case->owed_note)->toBe('Salió con Pedro y no se sabe quién tenía la pieza')
            ->and(mdEnBarra($this, 1))->toMatchArray(['status' => 'owed', 'question' => 'La pieza de #1 la tiene el motorizado: ¿ya te la trajo?',
                'note' => 'Salió con Pedro y no se sabe quién tenía la pieza: si es el mismo motorizado, o ya te la trajo, toca «Sí, ya la trajo».']);
        $events = count($case->events);

        Sanctum::actingAs(User::find(1));
        $data = $this->getJson('/api/custody/overview')->assertOk()->json('data');
        expect(collect($data['open'])->firstWhere('id', $case->id)['owed']['text'])->toContain('Salió con Pedro y no se sabe quién tenía la pieza')
            ->and($data['to_decide'])->toBe([]);

        Carbon::setTestNow('2026-12-07 16:15:00');
        mdSale(1, 'En ruta', 'Pedro');
        expect(count(mdCaso(1)->events))->toBe($events); // no se repite

        // Se cancela otra vez: la pieza del pedido queda «Por devolver» a nombre de Pedro; la de antes sigue preguntando (no «Falta»)
        Carbon::setTestNow('2026-12-07 16:30:00');
        mdPasa(1, 'Cancelado');
        expect(CustodyCase::where('order_id', 1)->count())->toBe(2)->and(mdCaso(1)->owed_state)->toBe('open')
            ->and(mdBarra($this)['owed']['pieces'])->toBe(2);
    });

    it('si la agencia confirma una pieza que estaba en «Falta», el historial lo dice; «Tu día» no dice que la agencia no puede cerrarla', function () {
        mdPedido(1, ['Asignar a agencia', 'En ruta', 'Rechazado'], 'Pedro');
        Carbon::setTestNow('2026-12-07 16:00:00');
        mdPasa(1, 'Asignar a agencia');
        Carbon::setTestNow('2026-12-07 16:10:00');
        mdSale(1, 'Asignado a repartidor', 'María');
        mdSale(1, 'En ruta', 'María');

        $hoy = now()->toDateString();
        $o = \App\Services\Calendar\Rules\ReminderRules::occurrence('custody_missing', $hoy, $hoy, ['custody_missing' => app(CustodyCases::class)->ownerFacts()]);
        expect($o['details'])->not->toContain('La agencia no puede cerrarlas')->and($o['details'])->toContain('desde su barra'); // P1S2: y las cuatro decisiones

        Sanctum::actingAs(User::find(4));
        $this->postJson('/api/custody/owed', ['case_ids' => [mdCaso(1)->id]])->assertOk();

        Sanctum::actingAs(User::find(1));
        $row = collect($this->getJson('/api/custody/overview')->assertOk()->json('data.history'))->firstWhere('id', mdCaso(1)->id);
        expect($row['owed']['text'])->toContain('La agencia confirmó que Pedro la trajo')
            ->and($row['owed']['text'])->toContain('estaba en «Falta»: Volvió a salir con María');
    });
});
