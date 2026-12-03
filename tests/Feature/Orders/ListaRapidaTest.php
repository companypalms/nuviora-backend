<?php

use App\Models\Client;
use App\Models\Order;
use App\Services\Orders\OrderListData;
use App\Services\WebhookService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

// .197 (dueño, 03/12/2026: "el sistema está lento"): las listas de órdenes leen de una vez lo de toda la página, con el
// mismo resultado que orden por orden; n8n tiene un límite de espera; las horas del sistema no llenan el historial.

beforeEach(function () {
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description')]);
    Schema::create('orders', fn ($t) => [$t->id(), $t->unsignedBigInteger('status_id'), $t->unsignedBigInteger('client_id')->nullable(),
        $t->unsignedBigInteger('agency_id')->nullable(), $t->unsignedBigInteger('warehouse_id')->nullable(), $t->unsignedBigInteger('shop_id')->nullable(),
        $t->decimal('current_total_price', 10, 2)->default(0), $t->timestamps()]);
    Schema::create('order_products', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('product_id'),
        $t->unsignedBigInteger('variant_id')->nullable(), $t->integer('quantity'), $t->timestamps()]);
    Schema::create('warehouses', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('name')->default('Almacén'),
        $t->boolean('is_active')->default(true), $t->boolean('is_main')->default(false), $t->timestamps()]);
    Schema::create('inventories', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('product_id'),
        $t->integer('quantity')->default(0), $t->integer('reserved_stock')->default(0), $t->integer('defective_stock')->default(0), $t->integer('blocked_stock')->default(0), $t->timestamps()]);
    Schema::create('inventory_variants', fn ($t) => [$t->id(), $t->unsignedBigInteger('warehouse_id'), $t->unsignedBigInteger('product_id'),
        $t->unsignedBigInteger('variant_id'), $t->integer('quantity')->default(0), $t->integer('defective_stock')->default(0), $t->timestamps()]);
    Schema::create('inventory_movements', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->integer('quantity'), $t->string('movement_type'),
        $t->string('reference_type')->nullable(), $t->unsignedBigInteger('reference_id')->nullable(), $t->timestamps()]);
    Schema::create('whatsapp_messages', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->unsignedBigInteger('client_id')->nullable(),
        $t->text('body'), $t->boolean('is_from_client'), $t->string('status')->default('sent'), $t->timestamp('sent_at')->nullable(), $t->timestamps()]);
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key'), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('shops', fn ($t) => [$t->id(), $t->string('name')->nullable(), $t->boolean('auto_schedule_enabled')->default(false),
        $t->time('auto_open_at')->nullable(), $t->time('auto_close_at')->nullable(), $t->text('auto_open_days')->nullable(), $t->timestamps()]);
    Schema::create('users', fn ($t) => [$t->id(), $t->string('names')->nullable(), $t->timestamps()]);
    Schema::create('cities', fn ($t) => [$t->id(), $t->string('name'), $t->unsignedBigInteger('agency_id')->nullable(), $t->timestamps()]);
    Schema::create('order_change_extras', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->text('change_payment_details')->nullable(),
        $t->string('change_receipt')->nullable(), $t->timestamps()]);

    DB::table('statuses')->insert([['id' => 1, 'description' => 'Nuevo'], ['id' => 2, 'description' => 'Sin Stock']]);
    DB::table('users')->insert([['id' => 10, 'names' => 'Agencia A'], ['id' => 11, 'names' => 'Agencia B'], ['id' => 12, 'names' => 'Agencia C']]);
    DB::table('cities')->insert([['name' => 'Caracas', 'agency_id' => 10], ['name' => 'Valencia', 'agency_id' => 11]]);
    DB::table('settings')->insert([['key' => 'rate_binance_usd', 'value' => '40'], ['key' => 'rate_bcv_usd', 'value' => '36.5']]);
    DB::table('shops')->insert([['id' => 1, 'auto_schedule_enabled' => false], ['id' => 2, 'auto_schedule_enabled' => true]]);
    // 1 principal; la agencia A tiene dos (vale el primero); la B uno; 5 es un almacén directo; 6 está apagado
    DB::table('warehouses')->insert([['id' => 1, 'user_id' => null, 'is_main' => true, 'is_active' => true], ['id' => 2, 'user_id' => 10, 'is_main' => false, 'is_active' => true],
        ['id' => 3, 'user_id' => 10, 'is_main' => false, 'is_active' => true], ['id' => 4, 'user_id' => 11, 'is_main' => false, 'is_active' => true],
        ['id' => 5, 'user_id' => null, 'is_main' => false, 'is_active' => true], ['id' => 6, 'user_id' => null, 'is_main' => false, 'is_active' => false]]);
    foreach ([[1, 100, 5, 0], [1, 200, 10, 0], [2, 100, 1, 0], [2, 200, 3, 0], [3, 100, 50, 0], [4, 100, 0, 0], [5, 100, 3, 1], [6, 100, 99, 0]] as [$w, $p, $q, $r]) {
        DB::table('inventories')->insert(['warehouse_id' => $w, 'product_id' => $p, 'quantity' => $q, 'reserved_stock' => $r]);
    }
    foreach ([[2, 201, 0, 0], [2, 202, 4, 1], [1, 201, 2, 0], [1, 202, 2, 0]] as [$w, $v, $q, $d]) {
        DB::table('inventory_variants')->insert(['warehouse_id' => $w, 'product_id' => 200, 'variant_id' => $v, 'quantity' => $q, 'defective_stock' => $d]);
    }
    // [id, estado, agencia, almacén, tienda, líneas [producto, variante, cantidad]]
    $orders = [
        [1, 1, 10, null, 1, [[100, null, 1]]],             // alcanza en el almacén de A
        [2, 1, 10, null, 1, [[100, null, 2]]],             // no alcanza en A
        [3, 2, 11, null, null, [[100, null, 1]]],          // B no tiene: "Sin Stock" y dónde sí hay
        [4, 1, null, 5, null, [[100, null, 2]]],           // almacén directo, sin el reservado
        [5, 1, null, null, 2, [[200, 201, 1], [200, 202, 1]]], // el principal, por talla
        [6, 2, 10, null, 1, [[200, 201, 1]]],              // talla sin stock en A
        [7, 1, 12, null, 1, [[100, null, 6]]],             // agencia sin almacén: el principal; ya descontada
        [8, 1, 10, null, 1, []],                           // sin productos
        [9, 2, 10, null, null, [[100, null, 0]]],          // línea en cero
    ];
    foreach ($orders as [$id, $status, $agency, $warehouse, $shop, $lines]) {
        DB::table('orders')->insert(['id' => $id, 'status_id' => $status, 'agency_id' => $agency, 'warehouse_id' => $warehouse, 'shop_id' => $shop, 'current_total_price' => 25]);
        foreach ($lines as [$p, $v, $q]) {
            DB::table('order_products')->insert(['order_id' => $id, 'product_id' => $p, 'variant_id' => $v, 'quantity' => $q]);
        }
    }
    DB::table('inventory_movements')->insert([['product_id' => 100, 'quantity' => 6, 'movement_type' => 'out', 'reference_type' => 'Order', 'reference_id' => 7],
        ['product_id' => 100, 'quantity' => 1, 'movement_type' => 'out', 'reference_type' => 'Order', 'reference_id' => 2],
        ['product_id' => 100, 'quantity' => 1, 'movement_type' => 'in', 'reference_type' => 'Order', 'reference_id' => 2]]);
    foreach ([[1, 1, 'delivered'], [1, 1, 'sent'], [1, 1, 'read'], [1, 0, 'sent'], [3, 1, 'failed']] as [$o, $fromClient, $st]) {
        DB::table('whatsapp_messages')->insert(['order_id' => $o, 'body' => 'hola', 'is_from_client' => $fromClient, 'status' => $st]);
    }
});

/** Todo lo que las listas calculan de una orden. */
/** Todo lo que las listas calculan de una orden (sin "dónde sí hay", que solo es de "Sin Stock"). */
function loQueCalculaLaLista(Order $o): array
{
    return [
        'stock' => $o->getStockDetails(),
        'tiene' => $o->hasStock(),
        'descontada' => $o->isStockDeducted(),
        'sin_leer' => $o->whatsapp_unread_count,
        'bs' => $o->ves_price,
        'bcv' => $o->bcv_equivalence,
        'tienda_abierta' => $o->is_store_open,
    ];
}

it('la lista lee de una vez y da lo mismo que orden por orden', function () {
    $porSeparado = Order::orderBy('id')->get()->mapWithKeys(fn ($o) => [$o->id => loQueCalculaLaLista($o)]);
    $dondeSiHay = Order::orderBy('id')->get()->mapWithKeys(fn ($o) => [$o->id => $o->getStockAvailabilityElsewhere()]);

    $listadas = Order::with('shop', 'status')->orderBy('id')->get();
    (new OrderListData())->load($listadas);
    DB::flushQueryLog();
    DB::enableQueryLog();
    $deUnaVez = $listadas->mapWithKeys(fn ($o) => [$o->id => loQueCalculaLaLista($o)]);
    $consultas = count(DB::getQueryLog());

    expect($deUnaVez->all())->toEqual($porSeparado->all())
        ->and($consultas)->toBe(0); // ni una consulta por orden
    expect($listadas->mapWithKeys(fn ($o) => [$o->id => $o->getStockAvailabilityElsewhere()])->all())->toEqual($dondeSiHay->all());

    // Los casos dicen lo que deben decir
    expect($porSeparado[1]['stock']['has_warning'])->toBeFalse()
        ->and($porSeparado[2]['stock']['has_warning'])->toBeTrue()
        ->and($porSeparado[4]['stock']['has_warning'])->toBeFalse()
        ->and($porSeparado[6]['stock']['has_warning'])->toBeTrue()
        ->and($porSeparado[7]['tiene'])->toBeTrue()
        ->and($porSeparado[2]['descontada'])->toBeFalse()
        ->and($porSeparado[1]['sin_leer'])->toBe(2)
        ->and(collect($dondeSiHay[3])->pluck('warehouse_id')->all())->toBe([1, 2, 3, 5]);
});

it('si el reparto le cambia la agencia, vuelve a leer su stock', function () {
    $listadas = Order::with('shop', 'status')->whereIn('id', [1])->get();
    (new OrderListData())->load($listadas);
    $orden = $listadas->first();
    expect($orden->getStockDetails()['has_warning'])->toBeFalse();

    $orden->agency_id = 11; // la agencia B no tiene
    expect($orden->getStockDetails()['has_warning'])->toBeTrue();
});

it('la hora del último WhatsApp no escribe en el historial de las órdenes; un cambio de dirección sí', function () {
    Schema::create('clients', fn ($t) => [$t->id(), $t->string('first_name')->nullable(), $t->string('address1')->nullable(),
        $t->timestamp('last_whatsapp_received_at')->nullable(), $t->timestamp('last_interaction_at')->nullable(), $t->unsignedBigInteger('agent_id')->nullable(), $t->timestamps()]);
    Schema::create('order_activity_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id')->nullable(),
        $t->string('actor_role')->nullable(), $t->string('action'), $t->text('description')->nullable(), $t->text('properties')->nullable(), $t->timestamps()]);
    $client = Client::forceCreate(['first_name' => 'Ana', 'address1' => 'Calle 1']);
    DB::table('orders')->whereIn('id', [1, 2])->update(['client_id' => $client->id]);

    $client->update(['last_whatsapp_received_at' => now(), 'last_interaction_at' => now()]);
    expect(DB::table('order_activity_logs')->count())->toBe(0);

    $client->update(['address1' => 'Calle 2', 'last_interaction_at' => now()->addMinute()]);
    $logs = DB::table('order_activity_logs')->get();
    expect($logs)->toHaveCount(2)
        ->and($logs->pluck('action')->unique()->all())->toBe(['client_updated'])
        ->and($logs->first()->description)->toContain('Calle 2')->not->toContain('last_interaction_at');
});

it('n8n: si tarda más de 2 segundos en decir "recibido", queda anotado', function () {
    Schema::create('webhooks', fn ($t) => [$t->id(), $t->string('name')->nullable(), $t->string('url'), $t->string('event_type'),
        $t->unsignedBigInteger('status_id')->nullable(), $t->boolean('is_active')->default(true), $t->timestamps()]);
    DB::table('webhooks')->insert(['url' => 'https://n8n.prueba/webhook/x', 'event_type' => 'order.status_changed', 'is_active' => true]);
    Http::fake(function () {
        usleep(2_200_000);

        return Http::response('{"message":"Workflow was started"}');
    });
    Log::spy();

    app(WebhookService::class)->trigger('order.status_changed', ['id' => 1]);

    Http::assertSentCount(1);
    Log::shouldHaveReceived('warning')->withArgs(fn ($msg, $ctx) => $msg === 'Webhook lento' && $ctx['segundos'] >= 2.2)->once();
});
