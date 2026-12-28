<?php

use App\Http\Controllers\StoreFormController;
use App\Models\Product;
use App\Services\Storefront\StorefrontCatalog;
use App\Services\Storefront\StorefrontCount;
use App\Services\Storefront\StorefrontKpis;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Contar bien el formulario (dueño, 28/12/2026, «Sí, apruebo la ficha»; FICHA-CUENTA-Y-RESPALDO-DEL-FORMULARIO): cada producto con su
// propia cuenta, solo días terminados, los pedidos de Releasit aparte, contra el mismo producto antes, y por qué salió Releasit.
// Hoy es el lunes 28/12/2026 a las 12:00. Cervimax (9) vendía con Releasit y tiene el formulario desde el 26/12.

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-12-28 12:00:00', 'America/Caracas'));
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->longText('value')->nullable(), $t->timestamps()]);
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description')]);
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title'), $t->string('showable_name')->nullable(), $t->unsignedBigInteger('product_id')->nullable(), $t->timestamps()]);
    Schema::create('orders', fn ($t) => [$t->id(), $t->string('name'), $t->decimal('current_total_price', 10, 2)->default(0), $t->unsignedBigInteger('status_id')->default(1),
        $t->boolean('is_return')->default(false), $t->boolean('is_exchange')->default(false), $t->timestamps()]);
    Schema::create('order_products', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('product_id'), $t->decimal('price', 10, 2)->default(0),
        $t->integer('quantity')->default(1), $t->boolean('is_upsell')->default(false)]);
    Schema::create('storefront_orders', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id')->nullable(), $t->unsignedBigInteger('product_id'), $t->decimal('express_fee', 8, 2)->nullable(),
        $t->string('capi_status')->nullable(), $t->string('placed_capi_status')->nullable(), $t->timestamps()]);
    Schema::create('storefront_events', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->date('date'), $t->string('kind', 40), $t->unsignedInteger('count')->default(0),
        $t->unique(['product_id', 'date', 'kind'])]);
    Schema::create('meta_campaigns', fn ($t) => [$t->id(), $t->string('meta_id'), $t->unsignedBigInteger('product_id')->nullable()]);
    Schema::create('meta_insights_daily', fn ($t) => [$t->id(), $t->date('date'), $t->timestamp('synced_at')->nullable(), $t->unsignedBigInteger('meta_ad_account_id')->nullable(), $t->string('level'), $t->string('meta_id'), $t->decimal('landing_page_views', 12, 2)->nullable(),
        $t->decimal('purchases', 12, 2)->nullable(), $t->decimal('spend', 12, 2)->nullable()]);
    Schema::create('order_sources', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('ad_meta_id')->nullable()]);
    Schema::create('order_cancellations', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->string('category')->nullable()]);
    Schema::create('inventory_audit_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('action'), $t->string('entity_type')->nullable(),
        $t->unsignedBigInteger('entity_id')->nullable(), $t->json('before')->nullable(), $t->json('after')->nullable(), $t->string('reason')->nullable(), $t->string('ip')->nullable(), $t->timestamps()]);
    DB::table('statuses')->insert([['id' => 1, 'description' => 'Nuevo'], ['id' => 2, 'description' => 'Entregado']]);
    DB::table('products')->insert([['id' => 9, 'title' => 'Cervimax', 'product_id' => 77], ['id' => 7, 'title' => 'Cerofrizz', 'product_id' => 78]]);
    DB::table('meta_campaigns')->insert([['meta_id' => 'c9', 'product_id' => 9]]);
});
afterEach(fn () => Carbon::setTestNow());

function dia328(string $day, float $visits, int $views = 0, float $purchases = 0, array $kinds = [], int $product = 9): void
{
    DB::table('meta_insights_daily')->insert(['date' => $day, 'level' => 'campaign', 'meta_id' => "c{$product}", 'landing_page_views' => $visits, 'purchases' => $purchases]);
    foreach (array_filter(['view' => $views] + $kinds) as $kind => $n) {
        DB::table('storefront_events')->insert(['product_id' => $product, 'date' => $day, 'kind' => $kind, 'count' => $n]);
    }
}

/** $n pedidos de un producto ese día: WEB- (del formulario) o de Releasit. */
function pedidos328(string $day, int $n, string $prefix = '#', int $product = 9, array $order = [], bool $upsell = false): void
{
    for ($i = 0; $i < $n; $i++) {
        $at = "{$day} 10:00:00";
        $id = DB::table('orders')->insertGetId($order + ['name' => 'x', 'created_at' => $at]);
        DB::table('orders')->where('id', $id)->update(['name' => $prefix . $id]);
        DB::table('order_products')->insert(['order_id' => $id, 'product_id' => $product, 'is_upsell' => $upsell]);
        if ($prefix === 'WEB-') {
            DB::table('storefront_orders')->insert(['order_id' => $id, 'product_id' => $product, 'created_at' => $at]);
        }
    }
}

/** Cervimax como en el sistema real: 14 días con Releasit, el cambio el 26 y un día entero, el 27. */
function cervimax328(): void
{
    foreach (range(10, 25) as $d) {
        dia328("2026-12-{$d}", 1000);
        pedidos328("2026-12-{$d}", 2);
    }
    dia328('2026-12-26', 1000, 600, 0, ['fallback' => 5, 'releasit:carga' => 5]);
    dia328('2026-12-27', 1000, 900, 18, ['fallback' => 3, 'releasit:carga' => 2, 'releasit:envio' => 1, 'carga_falla:tiempo' => 1]);
    dia328('2026-12-28', 400, 300);
}

describe('desde cuándo se cuenta', function () {
    $days = fn (array $v) => collect($v)->mapWithKeys(fn ($n, $i) => ['2026-12-' . str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT) => $n])->all();
    $ep = fn (array $visits, array $views, ?string $manual = null, array $fallbacks = []) => StorefrontCount::episode($days($visits), $days($views), $days($fallbacks), $manual);

    it('empieza el día siguiente al primero con el formulario en la mitad de las visitas; unas pruebas antes no cuentan', function () use ($ep) {
        expect($ep([900, 900, 900, 900], [0, 20, 500, 880]))->toMatchArray(['changed' => '2026-12-03', 'from' => '2026-12-04', 'to' => null, 'off' => '2026-12-02', 'manual' => false])
            ->and($ep([900, 900], [0, 30]))->toBeNull()
            // con pocas visitas no se sabe
            ->and($ep([49, 40], [49, 40]))->toBeNull();
    });

    it('si se quita, se detiene el día antes (el día mezclado tampoco cuenta) y si vuelve empieza otra', function () use ($ep) {
        expect($ep([100, 100, 100, 100], [90, 90, 90, 0]))->toMatchArray(['from' => '2026-12-02', 'to' => '2026-12-03'])
            ->and($ep([100, 100, 100, 100], [90, 90, 30, 0]))->toMatchArray(['from' => '2026-12-02', 'to' => '2026-12-02'])
            ->and($ep([100, 100, 100, 100, 100], [90, 90, 0, 90, 90]))->toMatchArray(['from' => '2026-12-05', 'to' => null, 'off' => '2026-12-03']);
    });

    it('un día malo no la detiene: el formulario está en la página aunque salga Releasit de respaldo', function () use ($ep) {
        expect($ep([100, 100, 100], [90, 90, 2], null, [0, 0, 80])['to'])->toBeNull()
            ->and($ep([100, 100, 10], [90, 90, 0])['to'])->toBeNull();
    });

    it('la fecha del Admin vale para esa cuenta; si después se quitó y volvió, manda la nueva', function () use ($ep) {
        expect($ep([100, 100, 100, 100], [0, 90, 90, 90], '2026-12-04'))->toMatchArray(['from' => '2026-12-04', 'manual' => true, 'auto' => '2026-12-03', 'off' => '2026-12-01'])
            ->and($ep([100, 100, 100, 100], [0, 90, 90, 90], '2026-12-01')['manual'])->toBeFalse()
            ->and($ep([100, 100, 100, 100, 100], [90, 90, 0, 90, 90], '2026-12-02'))->toMatchArray(['from' => '2026-12-05', 'manual' => false])
            // con pocas visitas no sale sola, pero se puede poner a mano
            ->and($ep([20, 20], [10, 10], '2026-12-02'))->toMatchArray(['from' => '2026-12-02', 'manual' => true, 'auto' => null]);
    });
});

describe('la cuenta de un producto', function () {
    it('Cervimax: cuenta desde el 27, sin las pruebas, sin las semanas de Releasit, sin hoy y con los de Releasit aparte', function () {
        cervimax328();
        pedidos328('2026-11-25', 3, 'WEB-');       // pruebas
        pedidos328('2026-12-26', 4, 'WEB-');       // el día del cambio
        pedidos328('2026-12-27', 15, 'WEB-');
        pedidos328('2026-12-27', 3);               // por Releasit
        pedidos328('2026-12-27', 1, 'MAN-');
        pedidos328('2026-12-27', 1, '#', 9, ['is_exchange' => true]);
        pedidos328('2026-12-27', 1, '#', 9, ['is_return' => true]);
        pedidos328('2026-12-27', 1, '#', 9, [], true); // venta extra en el pedido de otro producto
        pedidos328('2026-12-28', 5, 'WEB-');       // hoy no terminó

        $w = (new StorefrontKpis())->web(9);
        expect([$w['orders'], $w['releasit'], $w['visits'], $w['meta_purchases'], $w['days'], $w['funnel']['view']])->toBe([15, 3, 1000.0, 18.0, 1, 900])
            ->and($w['count'])->toMatchArray(['status' => 'counting', 'from' => '2026-12-27', 'until' => '2026-12-27', 'fails_from' => '2026-12-26', 'off' => '2026-12-25'])
            // las fallas, desde el día del cambio y con hoy
            ->and($w['fallback'])->toBe(8)->and($w['why'])->toMatchArray(['view' => 1800, 'releasit:carga' => 7]);

        $p = (new StorefrontKpis())->current([9])['products'][0];
        $by = array_column($p['kpis'], null, 'key');
        // contra Cervimax del 12 al 25: 28 pedidos en 14.000 visitas = 0,2
        expect($p['name'])->toBe('Cervimax')
            ->and($p['count'])->toMatchArray(['basis' => 'own', 'base_from' => '2026-12-12', 'base_to' => '2026-12-25'])
            ->and($by['conversion'])->toMatchArray(['value' => 1.8, 'base' => 0.2, 'state' => 'wait'])
            ->and($by['conversion']['rows'])->toBe([['label' => 'Por el formulario', 'value' => '15 · 1,5 por cada 100'], ['label' => 'Por Releasit', 'value' => '3 · 0,3 por cada 100']])
            ->and($by['meta']['value'])->toBe(100.0)
            ->and($p['verdict'])->toBe(['key' => 'measuring', 'text' => 'Midiendo: opina con 3 días terminados y 20 pedidos de la página, con los de Releasit (van 1 día y 18 pedidos).']);
    });

    it('con 3 días terminados y 20 pedidos opina; muchos pedidos de hoy no lo adelantan', function () {
        cervimax328();
        pedidos328('2026-12-27', 5, 'WEB-');
        pedidos328('2026-12-28', 40, 'WEB-');
        expect((new StorefrontKpis())->current([9])['verdict']['key'])->toBe('measuring');

        Carbon::setTestNow(Carbon::parse('2026-12-30 12:00:00', 'America/Caracas'));
        dia328('2026-12-29', 1000, 900);
        $r = (new StorefrontKpis())->current([9]);
        expect($r['window'])->toBe(['days' => 3, 'orders' => 45, 'releasit' => 0])->and(array_column($r['kpis'], 'state', 'key')['conversion'])->toBe('ok');
        // y si vende más de 10 % por debajo de antes, lo dice
        DB::table('meta_insights_daily')->where('date', '2026-12-29')->update(['landing_page_views' => 50000, 'purchases' => 0]);
        DB::table('storefront_events')->where('date', '2026-12-29')->update(['count' => 40000]);
        StorefrontKpis::forget([9]);
        expect((new StorefrontKpis())->current([9])['verdict'])->toMatchArray(['key' => 'review'])
            ->and((new StorefrontKpis())->current([9])['verdict']['text'])->toContain('antes del formulario');
    });

    it('sin 14 días antes se compara con el arranque de los demás; sin nada con qué comparar, no dice «Por debajo»', function () {
        dia328('2026-12-22', 1000);
        dia328('2026-12-23', 1000, 900);
        foreach (['24', '25', '26', '27'] as $d) {
            dia328("2026-12-{$d}", 1000, 900);
            pedidos328("2026-12-{$d}", 10, 'WEB-');
        }
        $p = (new StorefrontKpis())->current([9])['products'][0];
        expect($p['count'])->toMatchArray(['from' => '2026-12-24', 'basis' => 'launches', 'base_from' => null])
            ->and(array_column($p['kpis'], 'state', 'key'))->toMatchArray(['conversion' => 'wait', 'attribution' => 'wait', 'duplicates' => 'wait']);
    });

    it('cada producto con la suya; sin anuncios se ven sus pedidos y sus fallas, sin conversión', function () {
        cervimax328();
        pedidos328('2026-12-27', 2, 'WEB-');
        pedidos328('2026-12-20', 6, 'WEB-', 7);
        DB::table('storefront_events')->insert(['product_id' => 7, 'date' => '2026-12-28', 'kind' => 'fallback', 'count' => 2]);

        $r = (new StorefrontKpis())->current([7, 9]);
        [$cervimax, $cerofrizz] = $r['products'];
        expect([$cervimax['id'], $cerofrizz['id']])->toBe([9, 7])
            ->and($r['window'])->toBe($cervimax['window']) // arriba, el primero: lo que lee un panel de antes
            ->and($cerofrizz['verdict'])->toBe(['key' => 'no_ads', 'text' => 'Sin anuncios: no se mide la conversión.'])
            ->and($cerofrizz['window']['orders'])->toBe(6)
            ->and(array_column($cerofrizz['kpis'], 'value', 'key'))->toMatchArray(['conversion' => null, 'meta' => null, 'technical' => 2.0]);
    });

    it('con anuncios y sin el formulario en la página, todavía no cuenta; si se quita, se detiene y lo dice', function () {
        dia328('2026-12-26', 500);
        dia328('2026-12-27', 500);
        expect((new StorefrontKpis())->current([9])['verdict']['key'])->toBe('waiting');

        DB::table('storefront_events')->insert(['product_id' => 9, 'date' => '2026-12-24', 'kind' => 'view', 'count' => 400]);
        DB::table('storefront_events')->insert(['product_id' => 9, 'date' => '2026-12-25', 'kind' => 'view', 'count' => 400]);
        dia328('2026-12-24', 500);
        dia328('2026-12-25', 500);
        StorefrontKpis::forget([9]);
        $r = (new StorefrontKpis())->current([9])['products'][0];
        expect($r['count'])->toMatchArray(['status' => 'stopped', 'from' => '2026-12-25', 'to' => '2026-12-25', 'until' => '2026-12-25'])
            ->and($r['window']['days'])->toBe(1)
            ->and($r['verdict']['text'])->toContain('desde el 26/12 el formulario ya no está en la página');
    });

    it('si Meta lleva días sin contestar, no se cuentan pedidos sin sus visitas; el primer día dice cuándo empieza', function () {
        cervimax328();
        pedidos328('2026-12-29', 8, 'WEB-');
        // el 28 se leyó por última vez a media mañana: trae solo una parte y no entra
        DB::table('meta_insights_daily')->where('date', '2026-12-28')->update(['synced_at' => '2026-12-28 10:00:00']);
        Carbon::setTestNow(Carbon::parse('2026-12-31 12:00:00', 'America/Caracas'));
        $w = (new StorefrontKpis())->web(9);
        expect([$w['count']['until'], $w['days'], $w['orders'], $w['visits']])->toBe(['2026-12-27', 1, 0, 1000.0]);
        DB::table('meta_insights_daily')->where('date', '2026-12-28')->update(['synced_at' => '2026-12-29 00:10:00']);
        expect((new StorefrontKpis())->web(9)['count']['until'])->toBe('2026-12-28');
        DB::table('meta_insights_daily')->where('date', '2026-12-28')->delete();

        Carbon::setTestNow(Carbon::parse('2026-12-27 12:00:00', 'America/Caracas'));
        $r = (new StorefrontKpis())->current([9]);
        expect($r['window']['days'])->toBe(0)->and($r['verdict']['text'])->toBe('La cuenta empieza el 27/12: todavía no hay un día terminado.');
    });

    it('con la fecha puesta a mano y cargando en menos de la mitad: cuenta, y al quitarlo se detiene en vez de desaparecer', function () {
        $v = array_fill_keys(array_map(fn ($d) => sprintf('2026-12-%02d', $d), range(1, 10)), 100.0);
        $days = fn (array $n) => array_combine(array_slice(array_keys($v), 0, count($n)), $n);
        $ep = fn (array $n, ?string $m) => StorefrontCount::episode(array_slice($v, 0, count($n), true), $days($n), [], $m);
        expect($ep([0, 30, 30, 30, 30], '2026-12-03'))->toMatchArray(['from' => '2026-12-03', 'to' => null, 'manual' => true])
            ->and($ep([0, 30, 30, 30, 30, 0], '2026-12-03'))->toMatchArray(['from' => '2026-12-03', 'to' => '2026-12-05', 'manual' => true])
            ->and($ep([0, 30, 30, 30, 30, 0, 80], '2026-12-03'))->toMatchArray(['from' => '2026-12-08', 'to' => null, 'manual' => false])
            ->and($ep([80, 80, 80, 0, 0, 30, 30, 30, 30, 0], '2026-12-07'))->toMatchArray(['from' => '2026-12-07', 'to' => '2026-12-09', 'manual' => true])
            ->and($ep([0, 30, 30, 80, 80], '2026-12-02'))->toMatchArray(['from' => '2026-12-02', 'to' => null, 'manual' => true, 'auto' => '2026-12-05'])
            ->and($ep([0, 30, 30, 30], null))->toBeNull();
    });

    it('con dos cuentas publicitarias, el día no entra hasta que las dos se leyeron completas', function () {
        cervimax328();
        DB::table('meta_campaigns')->insert(['meta_id' => 'c9b', 'product_id' => 9]);
        DB::table('meta_insights_daily')->where('date', '2026-12-27')->update(['meta_ad_account_id' => 1, 'synced_at' => '2026-12-28 09:00:00']);
        DB::table('meta_insights_daily')->insert(['date' => '2026-12-27', 'level' => 'campaign', 'meta_id' => 'c9b', 'meta_ad_account_id' => 2, 'landing_page_views' => 100, 'synced_at' => '2026-12-27 10:00:00']);
        expect((new StorefrontCount())->visits(9))->not->toHaveKey('2026-12-27');
        DB::table('meta_insights_daily')->where('meta_id', 'c9b')->update(['landing_page_views' => 400, 'synced_at' => '2026-12-28 09:00:00']);
        expect((new StorefrontCount())->visits(9)['2026-12-27'])->toBe(1400.0);
    });

    it('con los anuncios en pausa no cuentan esos días ni sus pedidos: la conversión no sube sola', function () {
        cervimax328();
        pedidos328('2026-12-27', 18, 'WEB-');
        DB::table('meta_insights_daily')->where('date', '2026-12-28')->delete();
        dia328('2026-12-31', 1000, 900, 0, [], 7); // otro producto sigue con anuncios
        foreach (['28', '29', '30', '31'] as $d) {
            pedidos328("2026-12-{$d}", 5, 'WEB-');
            pedidos328("2026-12-{$d}", 2);
        }
        Carbon::setTestNow(Carbon::parse('2027-01-02 12:00:00', 'America/Caracas'));
        $p = (new StorefrontKpis())->current([9])['products'][0];
        expect($p['window'])->toBe(['days' => 1, 'orders' => 18, 'releasit' => 0])->and($p['count']['until'])->toBe('2026-12-27')
            ->and(array_column($p['kpis'], 'value', 'key')['conversion'])->toBe(1.8);

        // apagados desde que empezó: lo dice y se ven sus pedidos
        DB::table('meta_insights_daily')->where('date', '2026-12-27')->delete();
        StorefrontKpis::forget([9]);
        $p = (new StorefrontKpis())->current([9])['products'][0];
        expect($p['verdict'])->toMatchArray(['key' => 'no_ads'])->and($p['verdict']['text'])->toContain('Sin visitas de Meta desde el 27/12')
            ->and($p['window']['orders'])->toBe(38)->and(array_column($p['kpis'], 'value', 'key')['conversion'])->toBeNull();
    });

    it('si casi todo entra por Releasit, lo dice aunque la página venda bien; «Efectividad» también espera los 3 días', function () {
        cervimax328();
        pedidos328('2026-12-27', 25, 'WEB-', 9, ['status_id' => 2]);
        DB::table('statuses')->insert(['id' => 3, 'description' => 'Cancelado']);
        pedidos328('2026-12-27', 15, 'WEB-', 9, ['status_id' => 3]);
        DB::table('orders')->where('created_at', '<', '2026-12-26')->update(['status_id' => 2]);
        expect(array_column((new StorefrontKpis())->current([9])['kpis'], 'state', 'key')['effectiveness'])->toBe('wait');

        dia328('2026-12-29', 1000, 900);
        pedidos328('2026-12-29', 60);
        Carbon::setTestNow(Carbon::parse('2026-12-30 12:00:00', 'America/Caracas'));
        StorefrontKpis::forget([9]);
        $r = (new StorefrontKpis())->current([9]);
        expect(array_column($r['kpis'], 'state', 'key'))->toMatchArray(['conversion' => 'ok', 'effectiveness' => 'bad'])
            ->and($r['verdict'])->toMatchArray(['key' => 'review'])->and($r['verdict']['text'])->toContain('(60 de 100)');
    });

    it('un pedido de Releasit con dos productos cuenta solo para el principal', function () {
        cervimax328();
        foreach ([[30, 10], [10, 30], [20, 20]] as $i => [$own, $other]) {
            $id = DB::table('orders')->insertGetId(['name' => "#D{$i}", 'created_at' => '2026-12-27 11:00:00']);
            DB::table('order_products')->insert([['order_id' => $id, 'product_id' => 9, 'price' => $own], ['order_id' => $id, 'product_id' => 7, 'price' => $other]]);
        }
        expect((new StorefrontKpis())->web(9)['releasit'])->toBe(2);
    });

    it('con pocas visitas por día no dice que el formulario falla; un día agotado no la detiene', function () {
        foreach (range(20, 27) as $d) {
            dia328("2026-12-{$d}", 30, 28);
        }
        DB::table('meta_insights_daily')->update(['landing_page_views' => 2]); // muy pocas también son anuncios
        expect((new StorefrontKpis())->current([9])['verdict']['key'])->toBe('waiting');
        StorefrontKpis::forget([9]);
        DB::table('meta_insights_daily')->update(['landing_page_views' => 30]);
        expect((new StorefrontKpis())->current([9])['verdict'])->toBe(['key' => 'waiting', 'text' => 'Todavía no se cuenta: hacen falta 50 visitas de Meta en un mismo día. También puedes poner la fecha tú.']);

        DB::table('meta_insights_daily')->update(['landing_page_views' => 50]);
        DB::table('storefront_events')->where('date', '2026-12-27')->update(['kind' => 'carga:agotado']);
        expect((new StorefrontKpis())->web(9)['count'])->toMatchArray(['status' => 'counting', 'from' => '2026-12-21', 'to' => null]);
    });

    it('dos productos a la vez, cada uno con su fecha y sus números; quitado y puesto otra vez no suma la cuenta anterior', function () {
        cervimax328();
        pedidos328('2026-12-27', 4, 'WEB-');
        DB::table('meta_campaigns')->insert(['meta_id' => 'c7', 'product_id' => 7]);
        foreach ([20 => 0, 21 => 400, 22 => 450, 23 => 0, 24 => 450, 25 => 450, 26 => 450, 27 => 450] as $d => $views) {
            dia328("2026-12-{$d}", 500, $views, 0, [], 7);
        }
        pedidos328('2026-12-22', 9, 'WEB-', 7); // la primera vez
        pedidos328('2026-12-25', 2, 'WEB-', 7);
        pedidos328('2026-12-26', 5, 'WEB-', 7);
        $by = array_column((new StorefrontKpis())->current([7, 9])['products'], null, 'id');
        expect([$by[7]['count']['from'], $by[7]['window']['orders'], $by[7]['window']['days']])->toBe(['2026-12-25', 7, 3])
            ->and([$by[9]['count']['from'], $by[9]['window']['orders'], $by[9]['window']['days']])->toBe(['2026-12-27', 4, 1])
            ->and((new StorefrontKpis())->web(7)['visits'])->toBe(1500.0);
    });

    it('sin productos no se rompe', function () {
        expect((new StorefrontKpis())->current([]))->toMatchArray(['products' => [], 'window' => ['days' => 0, 'orders' => 0, 'releasit' => 0]]);
    });
});

describe('por qué salió Releasit', function () {
    it('en filas cortas: el motivo, su detalle y cuánto tarda en cargar', function () {
        expect(StorefrontKpis::whyRows(['view' => 90, 'fallback' => 12, 'releasit:carga' => 8, 'releasit:dibujo' => 1, 'releasit:envio' => 2, 'carga_falla:tiempo' => 3,
            'carga_falla:salio' => 1, 'carga:menos_1s' => 6, 'carga:1_a_2s' => 3, 'carga:2_a_4s' => 1, 'carga:tope' => 4]))->toBe([
                ['label' => 'Salió Releasit de respaldo', 'value' => '12 de 100 cargas'],
                ['label' => 'No alcanzó a cargar', 'value' => '8'],
                ['label' => 'Tardó más de 4 segundos', 'value' => '3', 'sub' => true],
                ['label' => 'Se fue antes de que cargara', 'value' => '1', 'sub' => true],
                ['label' => 'Sin detalle (de antes de contarlo)', 'value' => '4', 'sub' => true],
                ['label' => 'Falló al dibujarse', 'value' => '1'],
                ['label' => 'No se pudo enviar', 'value' => '2'],
                ['label' => 'Sin motivo guardado', 'value' => '1'],
                ['label' => 'Cuánto tardó en cargar', 'value' => "menos\u{A0}de\u{A0}1\u{A0}s:\u{A0}60\u{A0}% · 1\u{A0}a\u{A0}2\u{A0}s:\u{A0}30\u{A0}% · 2\u{A0}a\u{A0}4\u{A0}s:\u{A0}10\u{A0}%"],
                ['label' => 'Cargas frenadas por el tope de la conexión', 'value' => '4'],
            ])
            ->and(StorefrontKpis::whyRows([]))->toBe([]);
    });

    it('el tope de cargas: contesta igual (429) y lo cuenta solo el servidor; las demás rutas, como siempre', function () {
        foreach (range(1, 120) as $n) {
            Illuminate\Support\Facades\RateLimiter::hit(md5('tienda-ver' . '127.0.0.1'), 60);
        }
        $this->get('/tienda/productos/77')->assertStatus(429);
        $this->get('/tienda/productos/77?prueba=1')->assertStatus(429);
        $this->get('/tienda/productos/77?equipo=1')->assertStatus(429);
        $this->get('/tienda/productos/123')->assertStatus(429);
        // el cargador comparte el tope: quien ni lo recibe también cuenta (no llega a pedir lo demás)
        $this->get('/tienda/cargador.js?p=77')->assertStatus(429);
        $this->get('/tienda/cargador.js?p=77&prueba=1')->assertStatus(429);
        $this->get('/tienda/oficinas')->assertStatus(429);
        expect(DB::table('storefront_events')->get(['product_id', 'kind', 'count'])->map(fn ($r) => (array) $r)->all())->toBe([['product_id' => 9, 'kind' => 'carga:tope', 'count' => 2]]);
    });
});

describe('«Corregir la fecha»', function () {
    $save = function ($date, int $id = 9) {
        return app(StoreFormController::class)->saveCountFrom(Request::create('/', 'PUT', ['date' => $date]), Product::find($id), new StorefrontKpis())->getData(true);
    };

    it('la guarda para ese producto, queda en la auditoría y se puede volver a la automática', function () use ($save) {
        cervimax328();
        StorefrontCatalog::saveSettings(['product_ids' => [7, 9]]);
        StorefrontCount::save(7, '2026-12-10');
        $r = $save('2026-12-26');
        expect($r['kpis']['products'][0]['count'])->toMatchArray(['from' => '2026-12-26', 'manual' => true, 'auto' => '2026-12-27', 'fails_from' => '2026-12-26'])
            // con la misma fecha puesta a mano, las fallas del día del cambio se siguen viendo
            ->and($save('2026-12-27')['kpis']['products'][0]['count'])->toMatchArray(['manual' => true, 'fails_from' => '2026-12-26'])
            ->and($save('2026-12-26')['kpis']['products'][0]['count']['from'])->toBe('2026-12-26')
            ->and(StorefrontCount::saved())->toBe([7 => '2026-12-10', 9 => '2026-12-26'])
            ->and(DB::table('inventory_audit_logs')->where('action', 'storefront_count_from')->count())->toBe(3);
        expect($save(null)['kpis']['products'][0]['count'])->toMatchArray(['from' => '2026-12-27', 'manual' => false])
            ->and(StorefrontCount::saved())->toBe([7 => '2026-12-10']);
    });

    it('no acepta un día sin el formulario, uno que no llegó ni otro producto', function () use ($save) {
        cervimax328();
        StorefrontCatalog::saveSettings(['product_ids' => [9]]);
        expect(fn () => $save('2026-12-25'))->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class, 'no estaba en la página')
            ->and(fn () => $save('2026-12-29'))->toThrow(Illuminate\Validation\ValidationException::class)
            ->and(fn () => $save('2026-12-27', 7))->toThrow(Symfony\Component\HttpKernel\Exception\HttpException::class, 'ya no usa el formulario')
            ->and(StorefrontCount::saved())->toBe([]);
    });

    it('solo el Admin', function () {
        $route = collect(Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->first(fn ($r) => str_ends_with($r->uri(), 'store-form/products/{product}/count-from'));
        expect($route->gatherMiddleware())->toContain('role:Admin');
    });
});
