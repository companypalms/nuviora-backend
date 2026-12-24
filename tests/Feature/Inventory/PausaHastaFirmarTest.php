<?php

use App\Models\Order;
use App\Models\Setting;
use App\Models\StockCount;
use App\Models\User;
use App\Services\Agencies\WorkingHours;
use App\Services\Assignment\AssignOrderService;
use App\Services\Inventory\InventoryPause;
use App\Services\Inventory\InventoryReset;
use App\Services\WebhookService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

// La ciudad espera a que su agencia firme el inventario completo (dueño, 23/12/2026; Inventory\InventoryPause; inventario › regla 119).
// Caracas (1) la lleva PYP (4) y Aragua (2) la lleva Dalgo (5), que ya firmó.

beforeEach(function () {
    Carbon::setTestNow('2026-12-26 10:00:00'); // sábado: dos días después del conteo
    Event::fake();
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('users', fn ($t) => [$t->id(), $t->string('names'), $t->string('email')->nullable(), $t->string('password')->default('x'), $t->unsignedBigInteger('role_id')->nullable(),
        $t->boolean('agency_is_working')->nullable(), $t->timestamp('deactivated_at')->nullable(), $t->time('agency_works_from')->nullable(), $t->time('agency_works_until')->nullable(),
        $t->json('agency_schedule')->nullable(), $t->timestamps()]);
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('cities', fn ($t) => [$t->id(), $t->string('name'), $t->boolean('is_working')->nullable(), $t->timestamps()]);
    Schema::create('city_agency', fn ($t) => [$t->id(), $t->unsignedBigInteger('city_id'), $t->unsignedBigInteger('agency_id'), $t->decimal('weight', 5, 2)->default(100), $t->boolean('is_active')->default(true), $t->timestamps()]);
    Schema::create('clients', fn ($t) => [$t->id(), $t->string('province')->nullable(), $t->string('city')->nullable(), $t->timestamps()]);
    Schema::create('warehouse_types', fn ($t) => [$t->id(), $t->string('code'), $t->timestamps()]);
    Schema::create('warehouses', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_type_id')->default(1), $t->unsignedBigInteger('user_id')->nullable(), $t->string('code'), $t->string('name'), $t->boolean('is_active')->default(true), $t->timestamps()]);
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title')->nullable(), $t->string('name')->nullable(), $t->string('showable_name')->nullable(), $t->timestamps()]);
    Schema::create('product_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('title'), $t->string('key'), $t->boolean('is_active')->default(true), $t->timestamps()]);
    Schema::create('inventories', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('product_id'), $t->integer('quantity')->default(0), $t->integer('defective_stock')->default(0), $t->timestamps()]);
    Schema::create('inventory_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id'), $t->integer('quantity')->default(0), $t->integer('defective_stock')->default(0), $t->timestamps()]);
    Schema::create('inventory_movements', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id')->nullable(), $t->unsignedBigInteger('from_warehouse_id')->nullable(),
        $t->unsignedBigInteger('to_warehouse_id')->nullable(), $t->integer('quantity')->default(0), $t->string('movement_type')->nullable(), $t->string('status')->default('completed'), $t->string('reference_type')->nullable(),
        $t->unsignedBigInteger('reference_id')->nullable(), $t->string('reason')->nullable(), $t->text('notes')->nullable(), $t->timestamps()]);
    foreach (['order_change_extras', 'order_payments', 'whatsapp_messages', 'shops', 'business_days'] as $table) { // lo que viaja con el pedido a n8n
        Schema::create($table, fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->unsignedBigInteger('client_id')->nullable(), $t->unsignedBigInteger('shop_id')->nullable(), $t->date('date')->nullable(),
            $t->boolean('is_from_client')->default(false), $t->dateTime('open_at')->nullable(), $t->dateTime('close_at')->nullable(), $t->timestamp('read_at')->nullable(), $t->string('status')->nullable(), $t->timestamps()]);
    }
    Schema::create('orders', fn ($t) => [$t->id(), $t->string('name')->nullable(), $t->unsignedBigInteger('status_id')->nullable(), $t->unsignedBigInteger('agent_id')->nullable(), $t->unsignedBigInteger('agency_id')->nullable(),
        $t->unsignedBigInteger('city_id')->nullable(), $t->unsignedBigInteger('client_id')->nullable(), $t->unsignedBigInteger('shop_id')->nullable(), $t->timestamp('scheduled_for')->nullable(), $t->integer('reset_count')->default(0), $t->timestamps()]);
    Schema::create('webhooks', fn ($t) => [$t->id(), $t->string('url'), $t->string('event_type'), $t->unsignedBigInteger('status_id')->nullable(), $t->boolean('is_active')->default(true), $t->timestamps()]);
    Schema::create('order_activity_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id')->nullable(), $t->string('actor_role')->nullable(), $t->string('action'),
        $t->text('description')->nullable(), $t->text('properties')->nullable(), $t->timestamps()]);
    Schema::create('notifications', fn ($t) => [$t->uuid('id')->primary(), $t->string('type'), $t->morphs('notifiable'), $t->text('data'), $t->timestamp('read_at')->nullable(), $t->timestamps()]);
    Schema::create('custody_cases', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_id')->nullable(), $t->unsignedBigInteger('product_id')->nullable(), $t->unsignedBigInteger('variant_id')->nullable(), $t->string('kind')->nullable(), $t->string('status')->nullable(), $t->integer('quantity')->default(0), $t->timestamps()]);
    (require database_path('migrations/2026_12_05_235000_create_stock_counts.php'))->up();
    foreach (['Nuevo', 'Asignado a vendedor', 'Llamado 1', 'Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Entregado', 'Cancelado', 'Sin Stock', 'Programado para otro dia', 'Reprogramado para hoy'] as $i => $name) {
        DB::table('statuses')->insert(['id' => $i + 1, 'description' => $name]);
    }
    DB::table('roles')->insert([['id' => 3, 'description' => 'Vendedor'], ['id' => 4, 'description' => 'Agencia']]);
    DB::table('users')->insert([['id' => 4, 'names' => 'PYP', 'role_id' => 4], ['id' => 5, 'names' => 'Dalgo', 'role_id' => 4], ['id' => 7, 'names' => 'Gigi', 'role_id' => 3]]);
    DB::table('cities')->insert([['id' => 1, 'name' => 'Caracas'], ['id' => 2, 'name' => 'Aragua'], ['id' => 3, 'name' => 'Lara']]);
    DB::table('city_agency')->insert([['city_id' => 1, 'agency_id' => 4], ['city_id' => 2, 'agency_id' => 5]]);
    DB::table('warehouses')->insert([['id' => 2, 'user_id' => 4, 'code' => 'P', 'name' => 'PYP'], ['id' => 3, 'user_id' => 5, 'code' => 'D', 'name' => 'Dalgo'], ['id' => 9, 'user_id' => null, 'code' => \App\Models\Warehouse::TRANSIT_CODE, 'name' => 'En tránsito']]);
    (new ReflectionProperty(\App\Models\Warehouse::class, 'transitId'))->setValue(null, null);
    DB::table('products')->insert([['id' => 50, 'title' => 'Solo Brillo'], ['id' => 60, 'title' => 'Comprimax']]);
    DB::table('inventories')->insert([['warehouse_id' => 2, 'product_id' => 50, 'quantity' => 20], ['warehouse_id' => 3, 'product_id' => 50, 'quantity' => 5]]);
    DB::table('webhooks')->insert(['url' => 'https://n8n.prueba/x', 'event_type' => 'order.status_changed']);
    Http::fake();
    pfCount(4, 2, 'open');
    pfCount(5, 3, 'accepted');
});

afterEach(fn () => Carbon::setTestNow());

function pfCount(int $agency, int $warehouse, string $status): StockCount
{
    $c = StockCount::create(['warehouse_id' => $warehouse, 'agency_id' => $agency, 'kind' => 'reset', 'status' => $status, 'opens_at' => '2026-12-24 07:00:00', 'due_at' => '2026-12-24 20:00:00',
        'accepted_at' => $status === 'accepted' ? '2026-12-24 12:00:00' : null]);
    $c->lines()->create(['product_id' => 50]);

    return $c;
}

function pfOrder(array $attrs = []): Order
{
    return Order::withoutEvents(fn () => Order::find(DB::table('orders')->insertGetId($attrs + ['name' => '#1', 'status_id' => 1, 'city_id' => 1, 'shop_id' => 1, 'created_at' => now()])));
}

function pfSign(): void
{
    StockCount::where('agency_id', 4)->update(['status' => 'accepted', 'accepted_at' => now()]);
}

it('espera solo la ciudad cuya agencia no ha firmado, aunque pasen los días; al firmar vuelve sola', function () {
    $pause = app(InventoryPause::class);
    $hours = app(WorkingHours::class);
    expect($pause->agencies())->toBe([4])
        ->and($hours->orderStop(pfOrder()))->toContain('no ha firmado su inventario')
        ->and($hours->orderStop(pfOrder(['city_id' => 2])))->toBeNull()
        ->and($hours->orderStop(pfOrder(['city_id' => 3])))->toBeNull()                    // una ciudad sin agencia
        ->and($hours->orderStop(pfOrder(['city_id' => 3, 'agency_id' => 4])))->not->toBeNull() // la encomienda que despacha PYP
        ->and($hours->agencyWorks(User::find(4)))->toBeFalse()->and($hours->agencyWorks(User::find(5)))->toBeTrue();
    pfSign();
    expect($hours->orderStop(pfOrder()))->toBeNull()->and($hours->agencyWorks(User::find(4)))->toBeTrue();
});

it('espera desde el cierre de la noche, antes de que exista el conteo, y no si el cierre no corrió', function () {
    StockCount::query()->delete();
    Setting::set(InventoryReset::SETTING, ['close_at' => '2026-12-29 23:30:00', 'count_at' => '2026-12-30 07:00:00', 'due_at' => '2026-12-30 20:00:00']);
    $at = function (string $t) {
        Carbon::setTestNow($t);

        return app(InventoryPause::class)->agencies();
    };
    expect($at('2026-12-29 23:00:00'))->toBe([])->and($at('2026-12-29 23:35:00'))->toBe([]);
    Setting::set(InventoryReset::STATE, ['key' => '2026-12-29 23:30', 'closed_at' => '2026-12-29 23:30:00']);
    expect($at('2026-12-29 23:35:00'))->toBe([4, 5])->and($at('2026-12-30 21:00:00'))->toBe([]);
});

it('n8n no se entera del pedido nuevo hasta que la agencia firma, y se entera una sola vez', function () {
    $order = pfOrder();
    app(WebhookService::class)->triggerOrderStatus($order);
    app(WebhookService::class)->triggerOrderStatus($order);
    app(WebhookService::class)->triggerOrderStatus(pfOrder(['city_id' => 2])); // Aragua sigue normal
    Http::assertSentCount(1);
    expect(app(InventoryPause::class)->heldIds())->toBe([$order->id])->and(app(InventoryPause::class)->release())->toBe(0);
    pfSign();
    expect(app(InventoryPause::class)->release())->toBe(1)->and(app(InventoryPause::class)->release())->toBe(0);
    Http::assertSentCount(2);
});

it('si el pedido cambió mientras esperaba, al firmar no se avisa el estado viejo', function () {
    $order = pfOrder();
    app(WebhookService::class)->triggerOrderStatus($order);
    DB::table('orders')->where('id', $order->id)->update(['status_id' => 8]);
    pfSign();
    expect(app(InventoryPause::class)->release())->toBe(0)->and(app(InventoryPause::class)->heldIds())->toBe([]);
    Http::assertNothingSent();
});

it('nada sale a la agencia ni a la calle; lo que ya estaba en la calle se puede cerrar', function () {
    $pause = app(InventoryPause::class);
    $called = pfOrder(['status_id' => 3, 'agent_id' => 7]);
    foreach (['Asignar a agencia', 'Asignado a repartidor', 'En ruta'] as $to) {
        expect($pause->blocks($called, $to))->toContain('no ha firmado');
    }
    expect($pause->blocks($called, 'Llamado 1'))->toBeNull()->and($pause->blocks($called, 'Cancelado'))->toBeNull()
        ->and($pause->blocks(pfOrder(['status_id' => 5]), 'En ruta'))->toBeNull()
        ->and($pause->blocks(pfOrder(['status_id' => 6]), 'Entregado'))->toBeNull()
        ->and($pause->blocks(pfOrder(['status_id' => 3, 'city_id' => 2]), 'Asignar a agencia'))->toBeNull();
});

it('ningún camino le pone vendedora a un «Nuevo» de esa ciudad; se anota y se reparte al firmar', function () {
    $order = pfOrder();
    $order->agent_id = 7;
    app(\App\Observers\OrderStateObserver::class)->updating($order);
    expect($order->agent_id)->toBeNull()->and((int) $order->status_id)->toBe(1)
        ->and(app(WorkingHours::class)->waitingIds())->toBe([$order->id]);
    $free = pfOrder(['city_id' => 2]);
    $free->agent_id = 7;
    app(\App\Observers\OrderStateObserver::class)->updating($free);
    expect($free->agent_id)->toBe(7)->and((int) $free->status_id)->toBe(2);

    $assigner = $this->mock(AssignOrderService::class);
    $assigner->shouldReceive('isBusinessOpen')->andReturn(true);
    $assigner->shouldReceive('assignWaiting')->once()->andReturn(true);
    expect(app(WorkingHours::class)->release())->toBe(0);
    pfSign();
    expect(app(WorkingHours::class)->release())->toBe(1);
});

it('el programado al que ya le tocaba pasa a «Reprogramado para hoy» al firmar', function () {
    $order = pfOrder(['status_id' => 10, 'scheduled_for' => '2026-12-26 09:00:00']);
    app(WorkingHours::class)->holdIfStopped($order);
    $assigner = $this->mock(AssignOrderService::class);
    $assigner->shouldReceive('isBusinessOpen')->andReturn(true);
    $assigner->shouldReceive('assignWaiting')->once()->withArgs(fn (Order $o) => (int) $o->status_id === 11)->andReturn(true);
    pfSign();
    Order::withoutEvents(fn () => app(WorkingHours::class)->release());
    expect((int) DB::table('orders')->where('id', $order->id)->value('status_id'))->toBe(11);
});

it('se le recuerda cada hora hasta que firme, también días después', function () {
    Setting::set(InventoryReset::SETTING, ['close_at' => '2026-12-23 23:30:00', 'count_at' => '2026-12-24 07:00:00', 'due_at' => '2026-12-24 20:00:00']);
    Setting::set(InventoryReset::STATE, ['key' => '2026-12-23 23:30', 'closed_at' => 'x', 'opened_at' => 'x', 'review_at' => 'x', 'cases_at' => 'x']);
    Carbon::setTestNow('2026-12-29 10:00:00');
    expect(app(InventoryReset::class)->tick()['reminded'])->toBe(1);
    pfSign();
    Carbon::setTestNow('2026-12-29 12:00:00');
    expect(app(InventoryReset::class)->tick()['reminded'])->toBe(0);
});

it('mientras espera, n8n ve cerrado el día de hoy: los recordatorios que ya venían corriendo tampoco salen', function () {
    $pyp = User::find(4);
    $pause = app(InventoryPause::class);
    expect($pause->schedule(pfOrder(), $pyp))->toBe([1 => [null, null], 2 => [null, null], 3 => [null, null], 4 => [null, null], 5 => [null, null], 6 => null, 7 => [null, null]])
        ->and($pause->schedule(pfOrder(['city_id' => 2]), User::find(5)))->toBeNull();
    pfSign();
    expect($pause->schedule(pfOrder(), $pyp))->toBeNull();
});

describe('.307: en un feriado, al que pidió se le dice cuándo le escribimos aunque su agencia no haya firmado', function () {
    beforeEach(function () {
        Carbon::setTestNow('2026-12-24 10:00:00');
        Setting::set(\App\Services\Business\Holidays::SETTING, ['2026-12-24', '2026-12-25']);
        \App\Services\Business\Holidays::forget();
        Schema::table('orders', fn ($t) => [$t->boolean('courier_shipment')->default(false), $t->timestamp('prepaid_at')->nullable(), $t->boolean('is_return')->default(false), $t->boolean('is_exchange')->default(false)]);
        Schema::table('clients', fn ($t) => [$t->string('first_name')->nullable(), $t->string('last_name')->nullable(), $t->string('phone')->nullable()]);
        Schema::table('whatsapp_messages', fn ($t) => [$t->text('body')->nullable(), $t->string('message_type')->nullable(), $t->string('template_name')->nullable(), $t->string('message_id')->nullable(),
            $t->integer('error_code')->nullable(), $t->text('error_reason')->nullable(), $t->timestamp('sent_at')->nullable()]);
        Schema::create('order_products', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('product_id')->nullable(), $t->string('showable_name')->nullable(), $t->string('name')->nullable(), $t->string('title')->nullable(), $t->integer('quantity')->default(1), $t->timestamps()]);
        DB::table('clients')->insert(['id' => 1, 'first_name' => 'Ana María', 'last_name' => 'Pérez', 'phone' => '+584120000001']);
        $this->sent = [];
        $this->falla = false;
        $this->mock(App\Services\WhatsAppService::class)->shouldReceive('sendTemplate')->andReturnUsing(function ($to, $name, $lang, $components) {
            $this->sent[] = [$name, array_column($components[0]['parameters'], 'text')];

            return $this->falla ? ['error' => ['code' => 1, 'message' => 'no']] : ['messages' => [['id' => 'wamid.' . count($this->sent)]]];
        });
        $this->held = function (array $attrs = []) { // un pedido nuevo de Caracas: su aviso a n8n queda esperando la firma
            $o = pfOrder($attrs + ['client_id' => 1]);
            DB::table('order_products')->insert(['order_id' => $o->id, 'showable_name' => 'Solo Brillo']);
            app(WebhookService::class)->triggerOrderStatus($o);

            return $o;
        };
        $this->tick = fn () => $this->artisan('agencies:release-waiting')->assertSuccessful();
    });

    it('le llega una vez, con la fecha del día de trabajo; n8n sigue esperando la firma', function () {
        $o = ($this->held)();
        ($this->tick)();
        ($this->tick)();
        expect($this->sent)->toBe([['pedido_recibido_fuera_de_horario', ['Ana', 'Solo Brillo', 'de lunes a sábado, de 8:00 a. m. a 7:00 p. m', 'el sábado 26/12 a partir de las 8:00 a. m.']]])
            ->and(app(InventoryPause::class)->heldIds())->toBe([$o->id])
            ->and(DB::table('whatsapp_messages')->first(['order_id', 'status', 'message_type']))->toEqual((object) ['order_id' => $o->id, 'status' => 'sent', 'message_type' => 'outgoing_automated_message'])
            ->and((int) DB::table('orders')->where('id', $o->id)->value('status_id'))->toBe(1);
        Http::assertNothingSent();
        pfSign(); // firma: n8n recibe el pedido y sigue él
        ($this->tick)();
        Http::assertSentCount(1);
        expect($this->sent)->toHaveCount(1);
    });

    it('con el horario de su agencia, y el 25 dice «mañana»', function () {
        $week = array_fill_keys(range(1, 5), ['09:00', '19:00']) + [6 => ['09:00', '17:00'], 7 => null];
        DB::table('users')->where('id', 4)->update(['agency_schedule' => json_encode($week)]);
        Carbon::setTestNow('2026-12-25 12:00:00');
        \App\Services\Business\Holidays::forget();
        ($this->held)();
        ($this->tick)();
        expect($this->sent[0][1][2])->toBe('de lunes a viernes, de 9:00 a. m. a 7:00 p. m. y los sábados, de 9:00 a. m. a 5:00 p. m')
            ->and($this->sent[0][1][3])->toBe('mañana a partir de las 9:00 a. m.');
    });

    it('no le llega a quien no le toca', function (array $attrs) {
        ($this->held)($attrs);
        ($this->tick)();
        expect($this->sent)->toBe([]);
    })->with([
        'ya pagó' => [['prepaid_at' => '2026-12-24 09:00:00']],
        'encomienda' => [['courier_shipment' => true]],
        'un cambio' => [['is_exchange' => true]],
        'sin stock' => [['status_id' => 9]],
        'viejo que volvió a «Nuevo»' => [['created_at' => '2026-12-20 09:00:00']],
        'sin cliente' => [['client_id' => null]],
    ]);

    it('ni al que ya tuvo su confirmación, ni un día normal, ni de madrugada al que quedó esperando', function () {
        $o = ($this->held)();
        Carbon::setTestNow('2026-12-26 09:00:00');
        \App\Services\Business\Holidays::forget();
        ($this->tick)();
        Carbon::setTestNow('2026-12-25 03:00:00');
        \App\Services\Business\Holidays::forget();
        ($this->tick)();
        expect($this->sent)->toBe([]);
        DB::table('whatsapp_messages')->insert(['order_id' => $o->id, 'template_name' => 'confirmacion_pedido_nuevo_competencia', 'is_from_client' => false]);
        Carbon::setTestNow('2026-12-25 09:00:00');
        ($this->tick)();
        expect($this->sent)->toBe([]);
        ($this->held)(['created_at' => '2026-12-25 09:00:00']);
        ($this->tick)();
        expect($this->sent)->toHaveCount(1);
    });

    it('ni al que ya nos escribió, ni al que ya le escribió una vendedora, desde que pidió', function (array $message, int $sent) {
        ($this->held)();
        DB::table('whatsapp_messages')->insert($message + ['client_id' => 1, 'created_at' => now()]);
        ($this->tick)();
        expect($this->sent)->toHaveCount($sent);
    })->with([
        'nos escribió' => [['is_from_client' => true], 0],
        'le escribió una vendedora' => [['is_from_client' => false, 'message_type' => 'outgoing_agent_message'], 0],
        'conversó por otro pedido, antes' => [['is_from_client' => true, 'created_at' => '2026-12-20 10:00:00'], 1],
        'es otro cliente' => [['is_from_client' => true, 'client_id' => 2], 1],
    ]);

    it('si Meta lo rechaza no se reintenta, y el siguiente pedido sí sale', function () {
        $this->falla = true;
        ($this->held)();
        ($this->tick)();
        ($this->tick)();
        expect($this->sent)->toHaveCount(1)->and(DB::table('whatsapp_messages')->value('status'))->toBe('failed');
        $this->falla = false;
        ($this->held)();
        ($this->tick)();
        expect($this->sent)->toHaveCount(2);
    });
});
