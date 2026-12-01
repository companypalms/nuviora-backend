<?php

use App\Models\Order;
use App\Services\Agencies\AgencyRouter;
use App\Services\Agencies\WorkingHours;
use App\Services\Assignment\AssignOrderService;
use App\Services\InventoryService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

// .196 (dueño, 01/12/2026): un pedido en "Nuevo" sin vendedora, con la tienda abierta, no espera hasta las 09:00. Pasó con
// 17 pedidos de Cervimax de Caracas: salieron de "Sin Stock" a "Nuevo" sin vendedora y nadie los repartió.

beforeEach(function () {
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description')]);
    Schema::create('orders', fn ($t) => [$t->id(), $t->string('name')->nullable(), $t->unsignedBigInteger('agent_id')->nullable(),
        $t->unsignedBigInteger('status_id'), $t->unsignedBigInteger('previous_status_id')->nullable(), $t->unsignedBigInteger('shop_id')->nullable(),
        $t->unsignedBigInteger('client_id')->nullable(), $t->unsignedBigInteger('agency_id')->nullable(), $t->unsignedBigInteger('deliverer_id')->nullable(),
        $t->timestamps()]);
    Schema::create('order_activity_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id')->nullable(),
        $t->string('actor_role')->nullable(), $t->string('action'), $t->text('description')->nullable(), $t->text('properties')->nullable(), $t->timestamps()]);
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key'), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('business_days', fn ($t) => [$t->id(), $t->unsignedBigInteger('shop_id'), $t->date('date'), $t->dateTime('open_at')->nullable(), $t->dateTime('close_at')->nullable(), $t->timestamps()]);
    Schema::create('clients', fn ($t) => [$t->id(), $t->timestamps()]);
    Schema::create('shops', fn ($t) => [$t->id(), $t->string('name')->nullable(), $t->timestamps()]);
    Schema::create('order_products', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('product_id')->nullable(), $t->timestamps()]);
    Schema::create('users', fn ($t) => [$t->id(), $t->timestamps()]);
    DB::table('statuses')->insert([['id' => 1, 'description' => 'Nuevo'], ['id' => 2, 'description' => 'Sin Stock'], ['id' => 3, 'description' => 'Asignado a vendedor']]);
    Event::fake();
    $this->assigner = $this->mock(AssignOrderService::class);
    $this->mock(AgencyRouter::class)->shouldReceive('cityFor')->andReturn(null);
});

/** Un pedido en "Sin Stock" que ya tiene stock; antes de "Sin Stock" estaba en $before. */
function enSinStock(int $before): Order
{
    $id = DB::table('orders')->insertGetId(['name' => '11395', 'agent_id' => 7, 'status_id' => 2, 'previous_status_id' => $before, 'shop_id' => 1]);
    $order = Mockery::mock(Order::find($id))->makePartial();
    $order->shouldReceive('hasStock')->andReturn(true);

    return $order;
}

function recuperar(Order $order): bool
{
    return Order::withoutEvents(fn () => app(InventoryService::class)->recoverFromSinStock($order));
}

it('al volver de "Sin Stock" a "Nuevo" se reparte en ese momento', function () {
    $this->assigner->shouldReceive('isBusinessOpen')->andReturn(true);
    $this->mock(WorkingHours::class)->shouldReceive('holdIfStopped')->andReturn(false);
    $this->assigner->shouldReceive('assignOne')->once()->withArgs(fn (Order $o) => $o->status_id === 1 && $o->agent_id === null);

    expect(recuperar(enSinStock(1)))->toBeTrue();
});

it('si vuelve a un estado con vendedora, no se reparte otra vez', function () {
    $this->assigner->shouldReceive('isBusinessOpen')->andReturn(true);
    $this->mock(WorkingHours::class)->shouldReceive('holdIfStopped')->andReturn(false);
    $this->assigner->shouldNotReceive('assignOne');

    recuperar(enSinStock(3));
    expect(DB::table('orders')->value('agent_id'))->toBe(7);
});

it('si el reparto falla, el pedido igual sale de "Sin Stock"', function () {
    $this->assigner->shouldReceive('isBusinessOpen')->andReturn(true);
    $this->mock(WorkingHours::class)->shouldReceive('holdIfStopped')->andReturn(false);
    $this->assigner->shouldReceive('assignOne')->andThrow(new RuntimeException('choque'));

    expect(recuperar(enSinStock(1)))->toBeTrue();
    expect(DB::table('orders')->value('status_id'))->toBe(1);
});

it('cada minuto se reparte lo que está en "Nuevo" sin vendedora en una tienda abierta, sin necesitar máximos', function () {
    DB::table('business_days')->insert(['shop_id' => 1, 'date' => now()->toDateString(), 'open_at' => now()->subHours(5)]);
    $old = now()->subMinutes(5);
    $repartir = DB::table('orders')->insertGetId(['status_id' => 1, 'shop_id' => 1, 'created_at' => $old]);
    DB::table('orders')->insert([
        ['status_id' => 1, 'shop_id' => 1, 'agent_id' => 4, 'created_at' => $old],    // ya tiene vendedora
        ['status_id' => 1, 'shop_id' => 2, 'agent_id' => null, 'created_at' => $old], // su tienda está cerrada
        ['status_id' => 1, 'shop_id' => 1, 'agent_id' => null, 'created_at' => now()], // recién entra: lo reparte su alta
        ['status_id' => 2, 'shop_id' => 1, 'agent_id' => null, 'created_at' => $old], // "Sin Stock"
    ]);
    $esperaCiudad = DB::table('orders')->insertGetId(['status_id' => 1, 'shop_id' => 1, 'created_at' => $old]);
    DB::table('settings')->insert(['key' => WorkingHours::SETTING_WAITING, 'value' => json_encode([$esperaCiudad])]);
    $this->assigner->shouldReceive('assignOne')->once()->withArgs(fn (Order $o) => $o->id === $repartir)->andReturnNull();

    $this->artisan('orders:assign-waiting')->assertSuccessful();
});

it('la que esperaba que su ciudad trabajara y no consiguió vendedora sigue anotada', function () {
    $id = DB::table('orders')->insertGetId(['status_id' => 1, 'shop_id' => 1]);
    DB::table('settings')->insert(['key' => WorkingHours::SETTING_WAITING, 'value' => json_encode([$id])]);
    $this->assigner->shouldReceive('isBusinessOpen')->andReturn(true);
    $this->assigner->shouldReceive('assignWaiting')->once()->andReturn(false);

    $hours = app(WorkingHours::class);
    expect($hours->release())->toBe(0)->and($hours->waitingIds())->toBe([$id]);

    $this->assigner->shouldReceive('assignWaiting')->once()->andReturn(true);
    expect($hours->release())->toBe(1)->and($hours->waitingIds())->toBe([]);
});
