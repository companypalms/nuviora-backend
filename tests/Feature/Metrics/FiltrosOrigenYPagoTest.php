<?php

use App\Services\Metrics\Filters;
use App\Services\Metrics\Period;
use App\Services\Metrics\Readers\OrderFactsReader;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// panel-y-reportes-11 (dueño, 14/12/2026): «Origen» y «Pago» en el Panel. «Formulario propio» son los pedidos que entraron
// por el formulario de la tienda (tienen su fila en storefront_orders: WEB-…); «Shopify», todos los demás. «Pago adelantado»
// son los que tienen «Ya pagó» (orders.prepaid_at); «Pago al recibir», los demás. Lo que lee OrderFactsReader, en una base en
// memoria. Pedidos del lunes 07/12/2026: 1 y 2 del formulario (el 1 ya pagó), 3 y 4 de Shopify (el 3, una encomienda pagada).

beforeEach(function () {
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description')]);
    Schema::create('orders', function ($t) {
        $t->id();
        $t->string('order_number')->nullable();
        $t->unsignedBigInteger('shop_id')->nullable();
        $t->unsignedBigInteger('city_id')->nullable();
        $t->unsignedBigInteger('status_id')->nullable();
        $t->string('novedad_type')->nullable();
        $t->timestamp('prepaid_at')->nullable();
        $t->unsignedBigInteger('parent_order_id')->nullable();
        $t->boolean('is_exchange')->default(false);
        $t->string('exchange_reason')->nullable();
        $t->timestamps();
    });
    Schema::create('storefront_orders', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable()->unique(), $t->timestamps()]);
    Schema::create('order_financials', function ($t) {
        $t->id();
        $t->unsignedBigInteger('order_id');
        $t->unsignedBigInteger('product_id')->nullable();
        $t->unsignedBigInteger('city_id')->nullable();
        $t->date('created_date');
        $t->date('delivered_date')->nullable();
        $t->string('kind')->default('normal');
        $t->string('outcome')->nullable();
        $t->string('cogs_source')->nullable();
        foreach (['cogs_missing_lines', 'delivery_trips', 'delivery_final_trips', 'delivery_missing_trips'] as $c) {
            $t->unsignedInteger($c)->default(0);
        }
        foreach (['revenue_main', 'revenue_upsell', 'revenue_refunded', 'cogs_main', 'cogs_upsell', 'logistics_cost', 'delivery_cost',
            'commission_deliverer', 'commission_seller', 'commission_upsell', 'commission_leader', 'commission_other'] as $c) {
            $t->decimal($c, 12, 2)->default(0);
        }
        $t->timestamp('computed_at')->nullable();
        $t->timestamp('stale_at')->nullable();
    });
    Schema::create('order_cancellations', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('user_id')->nullable(),
        $t->text('reason')->nullable(), $t->string('category')->nullable(), $t->string('source')->nullable(), $t->string('status')->default('approved'),
        $t->unsignedBigInteger('previous_status_id')->nullable(), $t->timestamps()]);
    Schema::create('users', fn ($t) => [$t->id(), $t->string('names')->nullable(), $t->unsignedBigInteger('role_id')->nullable()]);
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description')]);
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title')->nullable(), $t->string('showable_name')->nullable()]);
    Schema::create('order_refunds', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('reason')->nullable(), $t->date('refunded_at')]);
    DB::table('statuses')->insert([['id' => 1, 'description' => 'Entregado'], ['id' => 2, 'description' => 'Nuevo']]);

    foreach ([1 => [true, true], 2 => [true, false], 3 => [false, true], 4 => [false, false]] as $id => [$form, $paid]) {
        DB::table('orders')->insert(['id' => $id, 'order_number' => $form ? "WEB-{$id}" : "#{$id}", 'shop_id' => 1, 'city_id' => 10, 'status_id' => 1,
            'prepaid_at' => $paid ? '2026-12-07 09:30:00' : null, 'created_at' => "2026-12-07 09:0{$id}:00", 'updated_at' => '2026-12-07 09:00:00']);
        DB::table('order_financials')->insert(['order_id' => $id, 'product_id' => 5, 'city_id' => 10, 'created_date' => '2026-12-07',
            'outcome' => 'delivered', 'revenue_main' => 10 * $id, 'computed_at' => '2026-12-07 10:00:00']);
        if ($form) {
            DB::table('storefront_orders')->insert(['order_id' => $id]);
        }
    }
    DB::table('storefront_orders')->insert(['order_id' => null]); // un formulario sin pedido todavía: no cuenta para nadie
});

function fopPeriod(): Period
{
    return Period::fromPreset('custom', '2026-12-07', '2026-12-07', CarbonImmutable::parse('2026-12-10 12:00:00'));
}

function fopIds(Filters $f): array
{
    $ids = [];
    foreach (app(OrderFactsReader::class)->facts(fopPeriod(), $f) as $r) {
        $ids[] = (int) round((float) $r->revenue / 10);
    }
    sort($ids);

    return $ids;
}

it('«Formulario propio» son los del formulario y «Shopify» todos los demás', function () {
    expect(fopIds(new Filters()))->toBe([1, 2, 3, 4])
        ->and(fopIds(new Filters(null, null, null, 'form')))->toBe([1, 2])
        ->and(fopIds(new Filters(null, null, null, 'shopify')))->toBe([3, 4]);
});

it('«Pago adelantado» son los que ya pagaron; «Pago al recibir», los demás; y se combinan con el origen y la tienda', function () {
    expect(fopIds(new Filters(null, null, null, null, 'prepaid')))->toBe([1, 3])
        ->and(fopIds(new Filters(null, null, null, null, 'cod')))->toBe([2, 4])
        ->and(fopIds(new Filters(null, null, null, 'shopify', 'prepaid')))->toBe([3])
        ->and(fopIds(new Filters(2, null, null, 'form')))->toBe([]);
});

it('los que el sistema todavía pone al día también respetan origen y pago', function () {
    DB::table('order_financials')->whereIn('order_id', [1, 4])->update(['stale_at' => '2026-12-07 11:00:00']);
    $reader = app(OrderFactsReader::class);

    expect($reader->pending(fopPeriod(), new Filters()))->toBe(2)
        ->and($reader->pending(fopPeriod(), new Filters(null, null, null, 'form')))->toBe(1)
        ->and($reader->pending(fopPeriod(), new Filters(null, null, null, null, 'prepaid')))->toBe(1)
        ->and($reader->pending(fopPeriod(), new Filters(null, null, null, 'shopify', 'prepaid')))->toBe(0);
});

it('«¿Por qué cambian o devuelven?» también: los reembolsos del pedido original con ese origen o ese pago', function () {
    DB::table('order_refunds')->insert([['order_id' => 1, 'reason' => 'talla', 'refunded_at' => '2026-12-07'], ['order_id' => 4, 'reason' => 'defecto', 'refunded_at' => '2026-12-07']]);
    $reader = app(OrderFactsReader::class);

    expect(array_column($reader->returnsWhy(fopPeriod(), new Filters())['refunds'], 'reason'))->toBe(['talla', 'defecto'])
        ->and(array_column($reader->returnsWhy(fopPeriod(), new Filters(null, null, null, 'form'))['refunds'], 'reason'))->toBe(['talla'])
        ->and(array_column($reader->returnsWhy(fopPeriod(), new Filters(null, null, null, null, 'cod'))['refunds'], 'reason'))->toBe(['defecto']);
});

// Revisión: un cambio o una devolución nunca tiene su fila del formulario ni «Ya pagó» (OrderController la crea copiando la tienda y
// el pedido original, nada más). Con «Origen» o «Pago» va con su pedido original, como con el filtro de tienda y como los reembolsos:
// si no, con «Formulario propio» Dinero no restaba lo que costaron los cambios de esos pedidos y se los llevaba «Shopify».
it('un cambio y una devolución van con el origen y el pago de su pedido original', function () {
    // 5: el cambio del 1 (formulario, ya pagó); 6: la devolución del 4 (Shopify, al recibir); los dos con costo de envío
    foreach ([5 => [1, 'exchange', 'talla'], 6 => [4, 'return', null]] as $id => [$parent, $kind, $reason]) {
        DB::table('orders')->insert(['id' => $id, 'order_number' => "#{$id}", 'shop_id' => 1, 'city_id' => 10, 'status_id' => 2,
            'parent_order_id' => $parent, 'is_exchange' => $kind === 'exchange', 'exchange_reason' => $reason,
            'created_at' => "2026-12-07 10:0{$id}:00", 'updated_at' => '2026-12-07 10:00:00']);
        DB::table('order_financials')->insert(['order_id' => $id, 'product_id' => 5, 'city_id' => 10, 'created_date' => '2026-12-07',
            'kind' => $kind, 'outcome' => 'open', 'delivery_cost' => $id, 'computed_at' => '2026-12-07 11:00:00']);
    }
    $reader = app(OrderFactsReader::class);
    $kinds = function (Filters $f) use ($reader) {
        $out = [];
        foreach ($reader->facts(fopPeriod(), $f) as $r) {
            if ($r->kind !== 'normal') {
                $out[] = $r->kind . ':' . (int) $r->shipping;
            }
        }
        sort($out);

        return $out;
    };
    $lossKinds = fn (Filters $f) => collect($reader->losses(fopPeriod(), $f))->where('kind', '!=', 'normal')->pluck('kind')->sort()->values()->all();
    $exchanges = fn (Filters $f) => array_column($reader->returnsWhy(fopPeriod(), $f)['exchanges'], 'reason');

    expect($kinds(new Filters()))->toBe(['exchange:5', 'return:6'])
        ->and($kinds(new Filters(null, null, null, 'form')))->toBe(['exchange:5'])
        ->and($kinds(new Filters(null, null, null, 'shopify')))->toBe(['return:6'])
        ->and($kinds(new Filters(null, null, null, null, 'prepaid')))->toBe(['exchange:5'])
        ->and($kinds(new Filters(null, null, null, null, 'cod')))->toBe(['return:6'])
        ->and($kinds(new Filters(null, null, null, 'form', 'cod')))->toBe([])
        ->and($lossKinds(new Filters(null, null, null, 'form')))->toBe(['exchange'])
        ->and($lossKinds(new Filters(null, null, null, null, 'cod')))->toBe(['return'])
        ->and($exchanges(new Filters(null, null, null, 'form')))->toBe(['talla'])
        ->and($exchanges(new Filters(null, null, null, 'shopify')))->toBe([]);

    // Los pedidos normales siguen como antes
    expect(fopIds(new Filters(null, null, null, 'form')))->toBe([0, 1, 2])
        ->and(fopIds(new Filters(null, null, null, null, 'cod')))->toBe([0, 2, 4]);
});
