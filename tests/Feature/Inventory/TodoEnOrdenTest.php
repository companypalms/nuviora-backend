<?php

use App\Http\Middleware\EnforceAgencyChatGate;
use App\Models\CustodyCase;
use App\Models\Order;
use App\Models\Setting;
use App\Models\StockCount;
use App\Models\User;
use App\Services\Agencies\WorkingHours;
use App\Services\Business\Holidays;
use App\Services\Inventory\InventoryPause;
use App\Services\Inventory\ReadyToStart;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// Ninguna agencia recibe órdenes hasta dejar todo en orden (dueño, 25/12/2026; Inventory\ReadyToStart). PYP (4) firmó el 24 a las 12:00;
// el inventario se abrió el 24 a las 7:00.

beforeEach(function () {
    Carbon::setTestNow('2026-12-26 08:00:00');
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
    Schema::create('warehouses', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('code'), $t->string('name'), $t->boolean('is_active')->default(true), $t->timestamps()]);
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title')->nullable(), $t->string('name')->nullable(), $t->string('showable_name')->nullable(), $t->timestamps()]);
    Schema::create('product_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('title'), $t->string('key'), $t->boolean('is_active')->default(true), $t->timestamps()]);
    Schema::create('inventories', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('product_id'), $t->integer('quantity')->default(0), $t->integer('defective_stock')->default(0), $t->timestamps()]);
    Schema::create('orders', fn ($t) => [$t->id(), $t->string('name')->nullable(), $t->unsignedBigInteger('status_id')->nullable(), $t->unsignedBigInteger('agent_id')->nullable(), $t->unsignedBigInteger('agency_id')->nullable(),
        $t->unsignedBigInteger('city_id')->nullable(), $t->unsignedBigInteger('client_id')->nullable(), $t->string('rider_name')->nullable(), $t->timestamps()]);
    Schema::create('order_products', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('product_id'), $t->unsignedBigInteger('variant_id')->nullable(), $t->integer('quantity')->default(1), $t->timestamps()]);
    Schema::create('logistics_orders', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('rider_id')->nullable(), $t->unsignedBigInteger('pickup_rider_id')->nullable(), $t->timestamp('departed_at')->nullable(), $t->string('status')->nullable(), $t->timestamps()]);
    Schema::create('order_tracking_comprehensive_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('from_status_id')->nullable(), $t->unsignedBigInteger('to_status_id'), $t->timestamps()]);
    Schema::create('notifications', fn ($t) => [$t->uuid('id')->primary(), $t->string('type'), $t->morphs('notifiable'), $t->text('data'), $t->timestamp('read_at')->nullable(), $t->timestamps()]);
    Schema::create('inventory_audit_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('action'), $t->string('entity_type'), $t->unsignedBigInteger('entity_id')->nullable(), $t->json('before')->nullable(), $t->json('after')->nullable(), $t->string('reason', 500)->nullable(), $t->timestamp('created_at')->nullable()]);
    foreach (['2026_12_05_210000_create_custody_cases_table', '2026_12_14_171035_add_owed_to_custody_cases', '2026_12_15_090501_add_owed_held_and_damaged_to_custody_cases', '2026_12_05_235000_create_stock_counts'] as $m) {
        (require database_path("migrations/{$m}.php"))->up();
    }
    if (!Schema::hasColumn('custody_cases', 'rider_name')) {
        Schema::table('custody_cases', fn ($t) => $t->string('rider_name')->nullable());
    }
    foreach (['Nuevo', 'Asignar a agencia', 'Asignado a repartidor', 'En ruta', 'Entregado', 'Novedades', 'Novedad Solucionada'] as $i => $name) {
        DB::table('statuses')->insert(['id' => $i + 1, 'description' => $name]);
    }
    DB::table('roles')->insert([['id' => 1, 'description' => 'Admin'], ['id' => 4, 'description' => 'Agencia']]);
    DB::table('users')->insert([['id' => 1, 'names' => 'Dueño', 'role_id' => 1], ['id' => 4, 'names' => 'PYP', 'role_id' => 4], ['id' => 5, 'names' => 'Dalgo', 'role_id' => 4]]);
    DB::table('cities')->insert([['id' => 1, 'name' => 'Caracas'], ['id' => 2, 'name' => 'Aragua']]);
    DB::table('city_agency')->insert([['city_id' => 1, 'agency_id' => 4], ['city_id' => 2, 'agency_id' => 5]]);
    DB::table('warehouses')->insert([['id' => 2, 'user_id' => 4, 'code' => 'P', 'name' => 'PYP'], ['id' => 3, 'user_id' => 5, 'code' => 'D', 'name' => 'Dalgo']]);
    DB::table('products')->insert(['id' => 50, 'title' => 'Solo Brillo']);
    $this->withoutMiddleware(EnforceAgencyChatGate::class);
    teCount(4, 2);
});

afterEach(fn () => Carbon::setTestNow());

function teCount(int $agency, int $warehouse, string $status = 'accepted', string $opens = '2026-12-24 07:00:00'): StockCount
{
    return StockCount::create(['warehouse_id' => $warehouse, 'agency_id' => $agency, 'kind' => 'reset', 'status' => $status, 'opens_at' => $opens, 'due_at' => Carbon::parse($opens)->setTime(20, 0),
        'accepted_at' => $status === 'accepted' ? Carbon::parse($opens)->setTime(12, 0) : null]);
}

/** Un pedido de PYP en la calle, con su salida anotada. */
function teStreet(?string $left, int $status = 4): Order
{
    $id = DB::table('orders')->insertGetId(['name' => '#57622', 'status_id' => $status, 'agency_id' => 4, 'city_id' => 1, 'rider_name' => 'Pedro', 'created_at' => '2026-12-20', 'updated_at' => now()]);
    DB::table('order_products')->insert(['order_id' => $id, 'product_id' => 50, 'quantity' => 2]);
    if ($left) {
        DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $id, 'from_status_id' => 2, 'to_status_id' => 3, 'created_at' => $left]);
        DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $id, 'from_status_id' => 3, 'to_status_id' => 4, 'created_at' => '2026-12-25 10:00:00']); // «En ruta» después: no es una salida nueva
    }

    return Order::find($id);
}

function teCase(array $attrs = []): CustodyCase
{
    return CustodyCase::forceCreate($attrs + ['order_id' => 900, 'agency_id' => 4, 'warehouse_id' => 2, 'product_id' => 50, 'kind' => 'return', 'status' => 'extended', 'quantity' => 1, 'quantity_back' => 0,
        'why' => 'Cancelado', 'no_reason' => 'rider_has', 'left_at' => '2026-12-22 10:00:00', 'created_at' => '2026-12-22 18:00:00']);
}

/** Contestó «No, todo sigue igual». */
function teSame(int $agency = 4): ?int
{
    return app(ReadyToStart::class)->answer($agency, [], $agency, null);
}

function teTitles(int $user): array
{
    return DB::table('notifications')->where('notifiable_id', $user)->pluck('data')->map(fn ($d) => json_decode($d, true)['title'])->all();
}

it('firmada, sin nada en la calle y con la pregunta contestada, recibe órdenes: se anota una vez y se le avisa', function () {
    teSame();
    expect(app(InventoryPause::class)->agencies())->toBe([])->and(app(ReadyToStart::class)->steps(4))->toBeNull()
        ->and(app(ReadyToStart::class)->settle())->toBe(1)->and(app(ReadyToStart::class)->settle())->toBe(0)
        ->and(teTitles(4))->toBe(['Todo en orden'])->and(teTitles(1))->toBe(['PYP ya está en orden']);
});

it('un pedido que salió antes del inventario y sigue en la calle la frena; al cerrarlo, sigue', function (int $status) {
    teSame();
    $order = teStreet('2026-12-22 10:00:00', $status);
    $pause = app(InventoryPause::class);
    $new = Order::find(DB::table('orders')->insertGetId(['name' => '#1', 'status_id' => 1, 'city_id' => 1]));
    expect($pause->agencies())->toBe([4])->and($pause->orderStop($new))->toBe('la agencia de Caracas todavía tiene pedidos o piezas con los motorizados')
        ->and(app(WorkingHours::class)->agencyStop(User::find(4)))->toBe('todavía tiene pedidos o piezas con los motorizados')
        ->and($pause->blocks($new, 'Asignar a agencia'))->toContain('Cuando esté todo en orden')
        ->and($pause->blocks($order->fresh('status'), 'Entregado'))->toBeNull()->and($pause->blocks($order->fresh('status'), 'Novedades'))->toBeNull();
    $steps = app(ReadyToStart::class)->steps(4);
    expect($steps['signed'])->toBeTrue()->and($steps['orders'][0])->toMatchArray(['order' => '#57622', 'rider' => 'Pedro', 'products' => 'Solo Brillo ×2']);
    DB::table('orders')->where('id', $order->id)->update(['status_id' => 5]);
    expect($pause->agencies())->toBe([]);
})->with([3, 4]);

it('una pieza que no ha vuelto la frena aunque diga «el motorizado todavía la tiene»; al volver, sigue', function () {
    teSame();
    $case = teCase();
    expect(app(InventoryPause::class)->agencies())->toBe([4])->and(app(ReadyToStart::class)->steps(4)['pieces'])->toHaveCount(1);
    $case->forceFill(['status' => 'returned', 'quantity_back' => 1])->save();
    expect(app(InventoryPause::class)->agencies())->toBe([]);
});

it('también la pieza que el pedido volvió a usar sin que confirmara que llegó', function (string $state) {
    teSame();
    $case = teCase(['status' => 'reclaimed', 'owed_state' => $state, 'owed_qty' => 1]);
    $steps = app(ReadyToStart::class)->steps(4);
    expect(app(InventoryPause::class)->agencies())->toBe([4])->and($steps['pieces'][0])->toMatchArray(['case_id' => $case->id, 'owed' => true, 'owner' => false]);
    $case->forceFill(['owed_state' => 'closed'])->save();
    expect(app(InventoryPause::class)->agencies())->toBe([]);
})->with(['open', 'missing']);

it('la que volvió mala sí volvió; la que se perdió en la calle espera al dueño, y se le avisa una vez', function () {
    teSame();
    teCase(['status' => 'missing', 'damaged_at' => '2026-12-24 10:00:00']);
    expect(app(InventoryPause::class)->agencies())->toBe([]);
    teCase(['status' => 'missing', 'no_reason' => 'lost_street']);
    $steps = app(ReadyToStart::class)->steps(4);
    expect(app(InventoryPause::class)->agencies())->toBe([4])->and($steps['pieces'])->toBe([])->and($steps['owner'])->toHaveCount(1);
    app(ReadyToStart::class)->settle();
    app(ReadyToStart::class)->settle();
    expect(teTitles(1))->toBe(['A PYP solo le falta tu decisión'])->and(teTitles(4))->toBe([]);
});

it('lo que salió después del inventario no frena', function () {
    teSame();
    $order = teStreet(null);
    DB::table('order_tracking_comprehensive_logs')->insert(['order_id' => $order->id, 'from_status_id' => 2, 'to_status_id' => 3, 'created_at' => '2026-12-24 15:00:00']);
    teCase(['left_at' => '2026-12-24 15:00:00']);
    expect(app(InventoryPause::class)->agencies())->toBe([]);
});

it('una vez en orden no se vuelve a frenar hasta el próximo inventario completo', function () {
    teSame();
    app(ReadyToStart::class)->settle();
    teStreet('2026-12-22 10:00:00');
    teCase();
    expect(app(InventoryPause::class)->agencies())->toBe([]);
    Carbon::setTestNow('2026-12-30 08:00:00');
    $count = teCount(4, 2, 'open', '2026-12-30 07:00:00');
    expect(app(InventoryPause::class)->agencies())->toBe([4])->and(app(InventoryPause::class)->agencyStop(4))->toContain('no ha firmado');
    $count->update(['status' => 'accepted']);
    expect(app(InventoryPause::class)->agencyStop(4))->toContain('con los motorizados');
});

it('mientras espera, una «Novedad Solucionada» no vuelve a salir; se puede marcar entregada', function () {
    teCase();
    $order = teStreet('2026-12-22 10:00:00', 7)->load('status');
    expect(app(InventoryPause::class)->blocks($order, 'En ruta'))->not->toBeNull()->and(app(InventoryPause::class)->blocks($order, 'Entregado'))->toBeNull();
    $order = teStreet('2026-12-22 10:00:00', 3)->load('status');
    expect(app(InventoryPause::class)->blocks($order, 'En ruta'))->toBeNull(); // sin eso no se puede marcar «Entregado»
});

it('la agencia ve solo lo suyo y no puede dejarse pasar; el dueño la deja con un motivo', function () {
    teCase();
    Sanctum::actingAs(User::find(5));
    $this->getJson('/api/stock-counts/ready')->assertOk()->assertJsonPath('data', null);
    Sanctum::actingAs(User::find(4));
    $this->getJson('/api/stock-counts/ready')->assertOk()->assertJsonCount(1, 'data.pieces')->assertJsonMissing(['value']);
    $this->postJson('/api/stock-counts/ready/4/allow', ['why' => 'porque sí'])->assertForbidden();
    Sanctum::actingAs(User::find(1));
    $this->postJson('/api/stock-counts/ready/4/allow', [])->assertStatus(422);
    expect(app(ReadyToStart::class)->forOwner(4))->toMatchArray(['waits' => true, 'signed' => true]);
    $this->postJson('/api/stock-counts/ready/4/allow', ['why' => 'El motorizado llega mañana'])->assertOk();
    expect(app(InventoryPause::class)->agencies())->toBe([])->and(app(ReadyToStart::class)->forOwner(4))->toMatchArray(['waits' => false, 'how' => 'owner', 'why' => 'El motorizado llega mañana'])
        ->and(DB::table('inventory_audit_logs')->where('action', 'agency_allowed_to_start')->count())->toBe(1);
    $this->postJson('/api/stock-counts/ready/4/allow', ['why' => 'otra vez'])->assertStatus(422);
});

it('se le recuerda cada hora lo que le falta, menos en un feriado', function () {
    teStreet('2026-12-22 10:00:00');
    teCase();
    expect(app(ReadyToStart::class)->remind())->toBe(1)->and(app(ReadyToStart::class)->remind())->toBe(0);
    Carbon::setTestNow('2026-12-26 09:00:00');
    expect(app(ReadyToStart::class)->remind())->toBe(1)
        ->and(json_decode(DB::table('notifications')->value('data'), true)['message'])->toContain('cerrar 1 pedido y recibir 1 pieza de los motorizados');
    Carbon::setTestNow('2026-12-26 11:00:00');
    Setting::set(Holidays::SETTING, ['2026-12-26']);
    Holidays::forget();
    expect(app(ReadyToStart::class)->remind())->toBe(0);
    Setting::set(Holidays::SETTING, []);
    Holidays::forget();
});

it('si mirar los motorizados falla, la entrada de pedidos no se cae y queda la regla de la firma', function () {
    teCount(5, 3, 'open');
    Schema::drop('custody_cases');
    expect(app(InventoryPause::class)->agencies())->toBe([5]);
});

// ── La pregunta final (dueño, 26/12/2026: «¿ha cambiado el inventario o la cantidad de algún producto?») ──


it('terminó lo suyo y no ha contestado: sigue esperando, se le recuerda y no se anota en orden', function () {
    $ready = app(ReadyToStart::class);
    expect(app(InventoryPause::class)->agencyStop(4))->toContain('si cambió la cantidad')->and($ready->settle())->toBe(0)
        ->and($ready->steps(4))->toMatchArray(['signed' => true, 'checked' => false, 'orders' => [], 'pieces' => [], 'owner' => []])
        ->and($ready->settle())->toBe(0)->and(teTitles(4))->toBe(['Solo te falta una pregunta']) // una sola vez
        ->and(teTitles(1))->toBe([])->and($ready->remind())->toBe(1)
        ->and(json_decode(DB::table('notifications')->latest('id')->get()->firstWhere(fn ($n) => str_contains($n->data, 'Te falta poco'))->data, true)['message'])->toContain('si cambió la cantidad de algún producto');
    Sanctum::actingAs(User::find(4));
    $this->postJson('/api/stock-counts/ready/answer', ['changed' => false])->assertOk()->assertJsonPath('message', 'Listo: todo sigue igual.');
    expect(app(InventoryPause::class)->agencies())->toBe([])->and($ready->settle())->toBe(1)
        ->and($ready->forOwner(4))->toMatchArray(['waits' => false, 'how' => 'done', 'fixed' => 0])
        ->and(DB::table('inventory_audit_logs')->where('action', 'agency_confirmed_inventory')->count())->toBe(1);
    $this->postJson('/api/stock-counts/ready/answer', ['changed' => false])->assertStatus(422);
});

it('no se puede contestar antes de cerrar los pedidos, recibir las piezas y firmar; ni la contesta el dueño', function () {
    $order = teStreet('2026-12-22 10:00:00');
    Sanctum::actingAs(User::find(4));
    $this->postJson('/api/stock-counts/ready/answer', ['changed' => false])->assertStatus(422);
    $this->getJson('/api/stock-counts/ready/amounts')->assertOk()->assertJsonPath('data', null);
    $order->update(['status_id' => 5]);
    $case = teCase();
    expect(teSame())->toBeNull();
    $case->update(['status' => 'confirmed', 'quantity_back' => 1]);
    StockCount::query()->update(['status' => 'recount']);
    expect(teSame())->toBeNull();
    StockCount::query()->update(['status' => 'accepted']);
    Sanctum::actingAs(User::find(1));
    $this->postJson('/api/stock-counts/ready/answer', ['changed' => false])->assertStatus(422);
    expect(teSame())->toBe(0);
});

it('contesta aunque falte lo que decide el dueño, y la respuesta no se pierde al avisarle', function () {
    $case = teCase(['status' => 'missing']);
    expect(app(ReadyToStart::class)->settle())->toBe(0)->and(teTitles(1))->toBe(['A PYP solo le falta tu decisión']);
    expect(teSame())->toBe(0)->and(app(ReadyToStart::class)->settle())->toBe(0)->and(teTitles(1))->toHaveCount(1)
        ->and(app(ReadyToStart::class)->remind())->toBe(0);
    $case->update(['status' => 'lost']);
    expect(app(ReadyToStart::class)->settle())->toBe(1);
});

it('el próximo inventario completo vuelve a preguntar', function () {
    teSame();
    app(ReadyToStart::class)->settle();
    Carbon::setTestNow('2026-12-30 12:00:00');
    teCount(4, 2, 'accepted', '2026-12-30 07:00:00');
    expect(app(InventoryPause::class)->agencyStop(4))->toContain('si cambió la cantidad');
});
