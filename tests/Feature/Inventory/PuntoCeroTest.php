<?php

use App\Http\Controllers\DefectiveStockController;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Warehouse;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\Inventory\HoldRelease;
use App\Services\Inventory\LedgerCheck;
use App\Services\Inventory\OrderStock;
use App\Services\Inventory\PuntoCero;
use App\Services\Metrics\Rules\LossRules;
use App\Services\Metrics\Team\SellerKpis;
use App\Services\Orders\Cancellations;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

// .201 (dueño, 05/12/2026: "quiero que hoy comencemos desde cero… que no se le añadan más productos automáticamente a las
// agencias"; "un pedido… máximo… entre 48 y 72 horas"; eligió 48; "las piezas deberían ser liberadas lo más rápido posible
// para así poderse utilizar para otros clientes"): la limpieza del punto cero no le suma piezas a ninguna agencia,
// "Programado para otro día" no guarda la pieza y en la bodega ninguna queda apartada más de 48 horas.

beforeEach(function () {
    Carbon::setTestNow('2026-12-06 20:00:00');
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('users', fn ($t) => [$t->id(), $t->string('names'), $t->string('email')->nullable(), $t->unsignedBigInteger('role_id')->nullable(),
        $t->time('agency_works_from')->nullable(), $t->time('agency_works_until')->nullable(), $t->json('agency_schedule')->nullable(), $t->timestamps()]);
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title')->nullable(), $t->string('name')->nullable(), $t->string('showable_name')->nullable(), $t->timestamps()]);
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
    Schema::create('orders', fn ($t) => [$t->id(), $t->string('name')->nullable(), $t->unsignedBigInteger('status_id'), $t->unsignedBigInteger('agent_id')->nullable(),
        $t->unsignedBigInteger('agency_id')->nullable(), $t->unsignedBigInteger('warehouse_id')->nullable(), $t->timestamp('prepaid_at')->nullable(),
        $t->boolean('is_return')->default(false), $t->boolean('is_exchange')->default(false), $t->timestamp('cancelled_at')->nullable(), $t->timestamps()]);
    Schema::create('order_products', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id')->nullable(),
        $t->string('size')->nullable(), $t->integer('quantity')->default(1), $t->timestamps()]);
    Schema::create('order_tracking_comprehensive_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('from_status_id')->nullable(),
        $t->unsignedBigInteger('to_status_id'), $t->unsignedBigInteger('seller_id')->nullable(), $t->unsignedBigInteger('user_id')->nullable(),
        $t->boolean('was_unassigned')->default(false), $t->boolean('was_reassigned')->default(false), $t->unsignedBigInteger('previous_seller_id')->nullable(),
        $t->text('description')->nullable(), $t->timestamps()]);
    Schema::create('order_activity_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id')->nullable(),
        $t->string('actor_role')->nullable(), $t->string('action'), $t->text('description')->nullable(), $t->text('properties')->nullable(), $t->timestamps()]);
    Schema::create('order_updates', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id'), $t->text('message'), $t->timestamps()]);
    Schema::create('order_payments', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->decimal('amount', 10, 2), $t->timestamps()]);
    Schema::create('order_cancellations', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id')->nullable(), $t->text('reason'),
        $t->string('category')->nullable(), $t->string('source')->nullable(), $t->string('status')->default('pending'), $t->timestamp('reviewed_at')->nullable(),
        $t->unsignedBigInteger('previous_status_id')->nullable(), $t->timestamps()]);
    Schema::create('order_financials', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->unique(), $t->timestamp('stale_at')->nullable()]);
    Schema::create('order_postponements', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id'), $t->dateTime('scheduled_for'), $t->timestamps()]);
    Schema::create('whatsapp_messages', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->text('body'), $t->boolean('is_from_client'), $t->timestamps()]);
    (require database_path('migrations/2026_12_05_210000_create_custody_cases_table.php'))->up(); // .202
    (require database_path('migrations/2026_12_14_171035_add_owed_to_custody_cases.php'))->up(); // revisión de la .224: lo que el motorizado todavía debe
    (require database_path('migrations/2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases.php'))->up(); // P1S2: la «Falta» apartada y lo dañado con foto
    Schema::create('logistics_orders', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('rider_id')->nullable(),
        $t->unsignedBigInteger('pickup_rider_id')->nullable(), $t->timestamp('departed_at')->nullable(), $t->string('status')->nullable(), $t->timestamps()]);

    foreach (['Nuevo', 'Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Entregado', 'Cancelado', 'Rechazado', 'Programado para otro dia',
        'Reprogramado para hoy', 'Novedad Solucionada', 'Novedades'] as $i => $name) {
        DB::table('statuses')->insert(['id' => $i + 1, 'description' => $name]);
    }
    DB::table('roles')->insert([['id' => 1, 'description' => 'Admin'], ['id' => 4, 'description' => 'Agencia']]);
    DB::table('users')->insert([['id' => 1, 'names' => 'Dueño', 'role_id' => 1], ['id' => 4, 'names' => 'PYP', 'role_id' => 4], ['id' => 7, 'names' => 'Gigi', 'role_id' => null]]);
    DB::table('warehouse_types')->insert([['id' => 1, 'code' => 'MAIN'], ['id' => 2, 'code' => 'AGENCY'], ['id' => 3, 'code' => 'TRANSIT']]);
    DB::table('warehouses')->insert([
        ['id' => 1, 'warehouse_type_id' => 1, 'code' => 'MAIN-001', 'name' => 'Almacén Principal', 'is_main' => true, 'user_id' => null, 'city_id' => null, 'is_active' => true],
        ['id' => 2, 'warehouse_type_id' => 2, 'code' => 'AG-PYP', 'name' => 'Bodega Agencia: PYP', 'is_main' => false, 'user_id' => 4, 'city_id' => 1, 'is_active' => true],
        ['id' => 9, 'warehouse_type_id' => 3, 'code' => Warehouse::TRANSIT_CODE, 'name' => 'En tránsito', 'is_main' => false, 'user_id' => null, 'city_id' => null, 'is_active' => false],
    ]);
    (new ReflectionProperty(Warehouse::class, 'transitId'))->setValue(null, null);
    DB::table('products')->insert([['id' => 50, 'title' => 'Solo Brillo'], ['id' => 60, 'title' => 'Comprimax']]);
    DB::table('product_variants')->insert([['id' => 601, 'product_id' => 60, 'title' => 'S', 'key' => 's'], ['id' => 602, 'product_id' => 60, 'title' => 'M', 'key' => 'm']]);
    // El stock de PYP, con su entrada (así el libro cuadra): 20 Solo Brillo y 10 Comprimax (5 S y 5 M)
    DB::table('inventories')->insert([['warehouse_id' => 2, 'product_id' => 50, 'quantity' => 20], ['warehouse_id' => 2, 'product_id' => 60, 'quantity' => 10]]);
    DB::table('inventory_variants')->insert([['warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 601, 'quantity' => 5], ['warehouse_id' => 2, 'product_id' => 60, 'variant_id' => 602, 'quantity' => 5]]);
    DB::table('inventory_movements')->insert([
        ['product_id' => 50, 'to_warehouse_id' => 2, 'quantity' => 20, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
        ['product_id' => 60, 'to_warehouse_id' => 2, 'quantity' => 10, 'movement_type' => 'in', 'reference_type' => 'Manual', 'created_at' => now()->subDays(60)],
    ]);
    Http::fake();
});

afterEach(fn () => Carbon::setTestNow());

/** Un pedido de PYP que pasa por estos estados (cada uno con el stock al día); el último sin sync si $sinSync. */
function pedidoPyp(int $id, array $estados, array $extra = [], int $product = 50, ?int $variant = null, bool $sinSync = false): Order
{
    $st = DB::table('statuses')->pluck('id', 'description');
    DB::table('orders')->insert(['id' => $id, 'name' => "#{$id}", 'status_id' => $st['Nuevo'], 'agency_id' => 4, 'agent_id' => 7,
        'created_at' => now()->subDays(30), 'updated_at' => now()->subDays(30)] + $extra);
    DB::table('order_products')->insert(['order_id' => $id, 'product_id' => $product, 'variant_id' => $variant, 'quantity' => 1]);
    foreach ($estados as $i => $estado) {
        DB::table('orders')->where('id', $id)->update(['status_id' => $st[$estado]]);
        if (!($sinSync && $i === count($estados) - 1)) {
            app(OrderStock::class)->sync(Order::find($id));
        }
    }

    return Order::find($id);
}

/** Que la salida de un pedido pasó hace $horas horas. */
function salioHace(int $order, int $horas): void
{
    DB::table('inventory_movements')->where('reference_type', 'Order')->where('reference_id', $order)->update(['created_at' => now()->subHours($horas)]);
}

function apartado(int $order): int
{
    return (int) app(OrderStock::class)->held(Order::find($order))->sum('quantity');
}

function stockPyp(int $product = 50): int
{
    return (int) DB::table('inventories')->where('warehouse_id', 2)->where('product_id', $product)->value('quantity');
}

function estado(int $order): string
{
    return (string) DB::table('statuses')->where('id', Order::find($order)->status_id)->value('description');
}

describe('Programado para otro día no guarda la pieza', function () {
    it('antes del punto cero la guarda (como hoy); después, la suelta al entrar y el día que sale toma otra', function () {
        pedidoPyp(1, ['Asignar a agencia', 'Programado para otro dia']);
        expect(apartado(1))->toBe(1)->and(stockPyp())->toBe(19);

        Setting::set(PuntoCero::SETTING, now()->format('Y-m-d H:i:s'));
        pedidoPyp(2, ['Asignar a agencia', 'Programado para otro dia']);
        expect(apartado(2))->toBe(0)->and(stockPyp())->toBe(19); // salió y volvió

        // Su día: pasa a la agencia y toma una pieza nueva
        DB::table('orders')->where('id', 2)->update(['status_id' => 2]);
        app(OrderStock::class)->sync(Order::find(2));
        expect(apartado(2))->toBe(1)->and(stockPyp())->toBe(18);
    });
});

describe('las 48 horas', function () {
    it('cada hora suelta lo que pasó de 48 horas en la bodega y lo programado; lo de la calle no', function () {
        pedidoPyp(1, ['Asignar a agencia']);
        salioHace(1, 49);                                             // se suelta
        pedidoPyp(2, ['Asignar a agencia']);
        salioHace(2, 10);                                             // todavía no
        pedidoPyp(3, ['Asignar a agencia', 'Novedad Solucionada']);
        salioHace(3, 50);                                             // se suelta
        pedidoPyp(4, ['Asignar a agencia', 'En ruta']);
        salioHace(4, 72);                                             // con el motorizado: no se suelta sola
        pedidoPyp(5, ['Asignar a agencia', 'Programado para otro dia'], [], 50, null, true); // entró en bloque, sin sync
        expect(stockPyp())->toBe(15);

        // Antes del punto cero no hace nada
        expect(app(HoldRelease::class)->run())->toBe(0)->and(stockPyp())->toBe(15);

        Setting::set(PuntoCero::SETTING, now()->format('Y-m-d H:i:s'));
        expect(app(HoldRelease::class)->run())->toBe(3)
            ->and([apartado(1), apartado(2), apartado(3), apartado(4), apartado(5)])->toBe([0, 1, 0, 1, 0])
            ->and(stockPyp())->toBe(18)
            ->and([estado(1), estado(3), estado(5)])->toBe(['Asignar a agencia', 'Novedad Solucionada', 'Programado para otro dia']); // siguen en su estado
        expect(DB::table('order_activity_logs')->where('order_id', 1)->latest('id')->value('description'))->toContain('49 horas');

        // La segunda vez no hay nada; y el que se soltó, al salir con el motorizado, toma otra pieza
        expect(app(HoldRelease::class)->run())->toBe(0);
        DB::table('orders')->where('id', 1)->update(['status_id' => 4]);
        app(OrderStock::class)->sync(Order::find(1));
        expect(apartado(1))->toBe(1)->and(stockPyp())->toBe(17);
    });

    it('lo que sigue en la calle después del cierre de la agencia sale en Tu día', function () {
        DB::table('users')->where('id', 4)->update(['agency_schedule' => json_encode(array_fill_keys(range(1, 7), ['09:00', '19:00']))]);
        pedidoPyp(1, ['Asignar a agencia', 'En ruta']);              // salió ayer
        DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => 1, 'to_status_id' => 4, 'created_at' => now()->subDay()]);
        pedidoPyp(2, ['Asignar a agencia', 'En ruta']);              // salió hoy y la agencia ya cerró (son las 20:00)
        DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => 2, 'to_status_id' => 4, 'created_at' => now()->subHours(3)]);
        pedidoPyp(3, ['Asignar a agencia']);                         // no está en la calle

        $street = app(HoldRelease::class)->streetOverdue();
        expect(array_column($street, 'id'))->toBe([1, 2])
            ->and($street[0])->toMatchArray(['agency' => 'PYP', 'status' => 'En ruta', 'product' => 'Solo Brillo']);

        // A las 15:00 todavía no cerró: solo el de ayer
        Carbon::setTestNow('2026-12-06 15:00:00');
        DB::table('order_tracking_comprehensive_logs')->where('order_id', 2)->update(['created_at' => now()->subHours(1)]);
        expect(array_column(app(HoldRelease::class)->streetOverdue(), 'id'))->toBe([1]);

        $hoy = now()->toDateString();
        $o = ReminderRules::occurrence('inventory_street', $hoy, $hoy, ['inventory_street' => app(HoldRelease::class)->streetOverdue()]);
        expect($o['title'])->toBe('1 pedido sigue en la calle después del cierre')
            ->and($o['lines'][0]['label'])->toBe('#1')->and($o['lines'][0]['value'])->toBe('PYP');
        expect(ReminderRules::occurrence('inventory_street', $hoy, $hoy, ['inventory_street' => []])['hidden'] ?? false)->toBeTrue();
    });

    // .215 (dueño, 06/12/2026: la agencia cerró el sábado y el domingo no trabaja)
    it('el día libre de la agencia no sale en Tu día y vuelve su siguiente día de trabajo', function () {
        $semana = array_fill_keys(range(1, 7), ['09:00', '19:00']);
        $semana[7] = null;                                            // los domingos no trabaja
        DB::table('users')->where('id', 4)->update(['agency_schedule' => json_encode($semana)]);
        pedidoPyp(1, ['Asignar a agencia', 'En ruta']);              // salió el sábado
        DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => 1, 'to_status_id' => 4, 'created_at' => now()->subDay()]);

        // Domingo: sigue en la calle, pero «Tu día» no lo avisa
        $street = app(HoldRelease::class)->streetOverdue();
        expect(array_column($street, 'id'))->toBe([1])->and($street[0]['rest_today'])->toBeTrue()
            ->and(app(HoldRelease::class)->streetToRemind())->toBe([]);

        // Lunes temprano, antes de que abra la agencia: ya avisa
        Carbon::setTestNow('2026-12-07 07:00:00');
        expect(array_column(app(HoldRelease::class)->streetToRemind(), 'id'))->toBe([1]);

        // Una agencia sin horario por día («de 09:00 a 19:00» todos los días) avisa también el domingo
        Carbon::setTestNow('2026-12-06 20:00:00');
        DB::table('users')->where('id', 4)->update(['agency_schedule' => null, 'agency_works_from' => '09:00', 'agency_works_until' => '19:00']);
        $street = app(HoldRelease::class)->streetToRemind();
        expect(array_column($street, 'id'))->toBe([1])->and($street[0]['rest_today'])->toBeFalse();
    });
});

describe('la limpieza del punto cero', function () {
    beforeEach(function () {
        // Pedidos cerrados que siguen apartando (el error viejo): uno aparta, otro devolvió de más, otro en una talla
        pedidoPyp(10, ['Asignar a agencia', 'Cancelado'], [], 50, null, true);
        pedidoPyp(11, ['Asignar a agencia', 'Cancelado']);
        DB::table('inventory_movements')->insert(['product_id' => 50, 'to_warehouse_id' => 2, 'quantity' => 1, 'movement_type' => 'in',
            'reference_type' => 'Order', 'reference_id' => 11, 'created_at' => now()->subDays(100)]);
        DB::table('inventories')->where('warehouse_id', 2)->where('product_id', 50)->increment('quantity');
        pedidoPyp(12, ['Asignar a agencia', 'Rechazado'], [], 60, 602, true);
        // Lo que dijo la agencia: no tiene separada la pieza del 13 (un pedido vivo: la agencia lo atendió hace 2 días)
        pedidoPyp(13, ['Asignar a agencia']);
        DB::table('order_activity_logs')->insert(['order_id' => 13, 'user_id' => 4, 'action' => 'note', 'created_at' => now()->subDays(2)]);
        // Olvidados (nadie los tocó en 10 días) y los que no se tocan
        pedidoPyp(14, ['Asignar a agencia', 'Novedad Solucionada']);                                  // se cancela
        pedidoPyp(15, ['Asignar a agencia', 'Programado para otro dia'], ['prepaid_at' => now()->subDays(20)]); // ya pagó
        pedidoPyp(16, ['Asignar a agencia', 'Programado para otro dia']);                              // fecha futura puesta por alguien
        DB::table('order_postponements')->insert(['order_id' => 16, 'user_id' => 7, 'scheduled_for' => now()->addDays(3), 'created_at' => now()->subDays(10)]);
        pedidoPyp(17, ['Asignar a agencia', 'Programado para otro dia']);                              // el cliente escribió hace 3 días
        DB::table('whatsapp_messages')->insert(['order_id' => 17, 'body' => 'mañana sí', 'is_from_client' => true, 'created_at' => now()->subDays(3)]);
        pedidoPyp(18, ['Asignar a agencia', 'Novedad Solucionada']);                                  // la vendedora lo llamó hace 2 días
        DB::table('order_activity_logs')->insert(['order_id' => 18, 'user_id' => 7, 'action' => 'note', 'created_at' => now()->subDays(2)]);
        pedidoPyp(19, ['Asignar a agencia', 'En ruta']);                                              // en la calle: no se toca
        foreach ([13, 14, 15, 16, 17, 18, 19] as $id) {
            salioHace($id, 24 * 10);
        }
        DB::table('order_activity_logs')->where('user_id', null)->update(['created_at' => now()->subDays(10)]);
        $this->stockAntes = [stockPyp(50), stockPyp(60), (int) DB::table('inventory_variants')->where('variant_id', 602)->value('quantity')];
    });

    it('solo mira: no cambia nada', function () {
        $movimientos = DB::table('inventory_movements')->count();
        $plan = app(PuntoCero::class)->plan(['#13', '999']);

        expect($plan['sin_sumar']->map(fn ($h) => $h['order']->id)->all())->toBe([13])
            ->and($plan['missing'])->toBe(['999'])
            ->and($plan['ghosts']->map(fn ($h) => $h['order']->id)->sort()->values()->all())->toBe([10, 11, 12])
            ->and($plan['forgotten']->map(fn ($h) => $h['order']->id)->all())->toBe([14])
            ->and($plan['kept']->pluck('why', 'order.id')->all())->toMatchArray([15 => 'ya pagó', 16 => 'tiene fecha de entrega el 09/12'])
            ->and(collect($plan['release'])->map(fn ($d) => $d['order']->id)->sort()->values()->all())->toBe([15, 16, 17, 18]);
        expect(DB::table('inventory_movements')->count())->toBe($movimientos)
            ->and(PuntoCero::done())->toBeFalse()
            ->and(DB::table('orders')->where('status_id', 6)->pluck('id')->sort()->values()->all())->toBe([10, 11]);

        $this->artisan('inventory:punto-cero --sin-sumar=#13')
            ->expectsOutputToContain('SOLO MIRA')
            ->expectsOutputToContain('No se cambió nada')
            ->assertSuccessful();
        expect(DB::table('inventory_movements')->count())->toBe($movimientos);
    });

    // Fallas viejas 17/12, 1: la nota con la duda del chat copia lo que escribió el cliente, que puede decir «automático»
    it('la duda de un cliente que dice «automático» cuenta como que alguien lo tocó; un aviso del sistema, no', function () {
        $note = fn (string $m) => DB::table('order_updates')->insert(['order_id' => 14, 'user_id' => 1, 'message' => $m, 'created_at' => now()->subDays(2)]);
        $forgotten = fn () => app(PuntoCero::class)->plan(['#13'])['forgotten']->map(fn ($h) => $h['order']->id)->all();

        $note('🚫 AUTOMÁTICO: se canceló por falta de stock.');
        expect($forgotten())->toBe([14]);
        $note('💬 El cliente preguntó en el chat de la página de Solo Brillo: «¿El apagado es AUTOMÁTICO?».');
        expect($forgotten())->toBe([]);
    });

    it('lo hace sin sumarle nada a la agencia, cancela el olvidado y enciende las reglas', function () {
        [$brillo, $comprimax, $talla] = $this->stockAntes;
        $result = app(PuntoCero::class)->run(['13']);

        // 1 y 2: cerrados sin tocar el stock (ni el total ni la talla)
        expect([apartado(10), apartado(11), apartado(12), apartado(13)])->toBe([0, 0, 0, 0])
            ->and($result['closed'])->toBe(4)
            ->and(estado(13))->toBe('Asignar a agencia');
        // 3: el olvidado se cancela y su pieza vuelve (la agencia la tenía separada y no la contó)
        expect(estado(14))->toBe('Cancelado')->and(apartado(14))->toBe(0)->and($result['cancelled'])->toBe(1);
        $c = DB::table('order_cancellations')->where('order_id', 14)->first();
        expect($c->category)->toBe(Cancellations::FORGOTTEN_CATEGORY)->and($c->source)->toBe('system')->and($c->reason)->toContain('30 días');
        expect(DB::table('order_updates')->where('order_id', 14)->value('message'))->toContain('AUTOMÁTICO');
        Http::assertNothingSent(); // al cliente no se le escribe
        // 4: los programados que no se cancelan sueltan su pieza; la Novedad Solucionada que tocó la vendedora también (10 días apartada)
        expect([apartado(15), apartado(16), apartado(17), apartado(18), apartado(19)])->toBe([0, 0, 0, 0, 1])
            ->and([estado(15), estado(16), estado(17), estado(18)])->toBe(['Programado para otro dia', 'Programado para otro dia', 'Programado para otro dia', 'Novedad Solucionada'])
            ->and($result['released'])->toBe(4);
        // El stock: lo cerrado sin sumar no cambia nada; vuelven el olvidado (1) y los 4 que se soltaron
        expect(stockPyp(50))->toBe($brillo + 1 + 4)
            ->and(stockPyp(60))->toBe($comprimax)
            ->and((int) DB::table('inventory_variants')->where('variant_id', 602)->value('quantity'))->toBe($talla);
        // El libro cuadra, el ajuste lleva la talla y no queda ningún apartado de más
        $check = app(LedgerCheck::class)->findings();
        expect(collect($check)->pluck('key')->all())->toBe([]);
        $ajuste = DB::table('inventory_movements')->where('reference_type', PuntoCero::REFERENCE)->where('reference_id', 12)->first();
        expect(json_decode($ajuste->details, true))->toBe(['old' => $comprimax + 1, 'new' => $comprimax, 'variants' => [602 => [$talla + 1, $talla]]])
            ->and($ajuste->notes)->toContain("(Old: " . ($comprimax + 1) . ", New: {$comprimax})");
        // Respaldo y reglas encendidas
        expect(PuntoCero::done())->toBeTrue()->and(file_exists($result['backup']))->toBeTrue();
        $backup = json_decode(file_get_contents($result['backup']), true);
        expect(collect($backup['orders'])->pluck('id')->sort()->values()->all())->toBe([10, 11, 12, 13, 14, 15, 16, 17, 18]);
        @unlink($result['backup']);

        // Otra vez: no queda nada
        $again = app(PuntoCero::class)->run([]);
        expect([$again['closed'], $again['cancelled'], $again['released']])->toBe([0, 0, 0]);
        @unlink($again['backup']);
    });

    it('el comando con --hacer lo hace, dice dónde quedó el respaldo y no nace merma', function () {
        $this->artisan('inventory:punto-cero --hacer --sin-sumar=13')
            ->expectsOutputToContain('LO HACE')
            ->expectsOutputToContain('LISTO: 4 pedidos cerrados sin sumar, 1 olvidados cancelados y 4 piezas soltadas')
            ->assertSuccessful();
        expect(PuntoCero::done())->toBeTrue()
            ->and(DB::table('inventory_movements')->whereIn('reference_type', [DefectiveStockController::REFERENCE, InventoryMovement::WRITE_OFF_REFERENCE])->count())->toBe(0);
        foreach (glob(storage_path('app/respaldos/punto-cero-*.json')) as $f) {
            if (filemtime($f) >= time() - 120) {
                @unlink($f);
            }
        }
    });

    it('la revisión de la noche avisa de los pedidos cerrados que apartan y de los que devolvieron de más; después de limpiar, nada', function () {
        // .218: sin el punto cero, los apartados viejos (de antes del 10/12/2026) ya no se avisan; estos son nuevos
        Carbon::setTestNow('2026-12-11 20:00:00');
        DB::table('inventory_movements')->where('reference_type', 'Order')->where('created_at', '<', '2026-12-10')->update(['created_at' => now()]);
        $keys = collect(app(LedgerCheck::class)->findings())->keyBy('key');
        expect($keys->keys()->all())->toBe(['hold_closed|2', 'hold_negative|2'])
            ->and($keys['hold_closed|2']['size'])->toBe(2)
            ->and($keys['hold_closed|2']['text'])->toContain('#10')->toContain('#12')
            ->and($keys['hold_negative|2']['text'])->toContain('#11');

        $result = app(PuntoCero::class)->run([]);
        @unlink($result['backup']);
        expect(app(LedgerCheck::class)->findings())->toBe([]);
    });
});

it('el olvidado no le cuenta a la vendedora y en Pérdidas tiene su nombre', function () {
    $add = new ReflectionMethod(SellerKpis::class, 'add');
    $raw = ['attended' => 0, 'delivered' => 0, 'open' => 0, 'revenue' => 0.0, 'with_upsell' => 0, 'commission' => 0.0, 'leader_commission' => 0.0,
        'returns' => 0, 'confirmed' => 0, 'rejected_confirmed' => 0, 'cancelled' => 0, 'rescheduled' => 0, 'rescheduled_delivered' => 0,
        'response' => [], 'reached' => [], 'reasons' => [], 'members' => []];
    $args = [&$raw, ['agent' => 7, 'status' => 'Cancelado', 'reason_key' => Cancellations::FORGOTTEN_CATEGORY, 'response' => [], 'confirmers' => [],
        'reschedulers' => [], 'reached' => [], 'revenue' => 0.0, 'has_upsell' => false, 'returns' => 0, 'commission' => 0.0, 'leader_commission' => 0.0], [7], true];
    $add->invokeArgs(null, $args);

    expect($raw['cancelled'])->toBe(0)
        ->and(LossRules::reasonLabel(Cancellations::FORGOTTEN_CATEGORY))->toBe('Nadie lo tocó en 7 días y guardaba una pieza (lo canceló el sistema)');
});
