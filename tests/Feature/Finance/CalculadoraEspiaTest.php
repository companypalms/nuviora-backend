<?php

use App\Services\Finance\ExpenseLedger;
use App\Services\Finance\FinancialCpa;
use App\Services\Finance\PriceCalculatorFacts;
use App\Services\Finance\Shrinkage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;

// La calculadora de precio del espía (dueño, 23/12/2026): GET /api/external/espia/calculadora. En una base en memoria, hoy es
// 23/12/2026: la cohorte madura va del 21/11 al 18/12. Producto 1 (viejo) y 2 (nuevo); ciudades 1 y 3; estados 1 Entregado,
// 2 Cancelado, 3 Programado, 4 Sin Stock.

const RUTA_CALCULADORA = '/api/external/espia/calculadora';

beforeEach(function () {
    Carbon::setTestNow('2026-12-23 08:00:00');
    config(['app.espia_api_key' => 'clave-del-espia', 'app.external_api_key' => 'clave-de-n8n']);
    Schema::create('orders', function ($t) {
        $t->id();
        $t->unsignedBigInteger('shop_id')->nullable();
        $t->unsignedBigInteger('agency_id')->nullable();
        $t->boolean('was_shipped')->default(false);
        $t->string('client_name')->default('Cliente Secreto');
        $t->timestamps();
    });
    Schema::create('order_financials', function ($t) {
        $t->id();
        $t->unsignedBigInteger('order_id')->nullable();
        $t->unsignedBigInteger('product_id')->nullable();
        $t->unsignedBigInteger('city_id')->nullable();
        $t->date('created_date');
        $t->date('delivered_date')->nullable();
        $t->string('kind')->default('normal');
        $t->string('outcome')->default('open');
        $t->unsignedBigInteger('status_id')->nullable();
        foreach (['revenue_main', 'revenue_upsell', 'revenue_refunded', 'cogs_main', 'cogs_upsell', 'logistics_cost', 'delivery_cost', 'courier_cost',
            'commission_deliverer', 'commission_seller', 'commission_upsell', 'commission_leader', 'commission_other'] as $c) {
            $t->decimal($c, 12, 2)->default(0);
        }
        foreach (['delivery_trips', 'delivery_final_trips', 'delivery_missing_trips', 'cogs_missing_lines'] as $c) {
            $t->unsignedInteger($c)->default(0);
        }
        $t->string('courier_cost_source')->nullable();
        $t->string('cogs_source')->nullable();
        $t->timestamp('computed_at')->nullable();
    });
    Schema::table('order_financials', fn ($t) => $t->decimal('delivery_legacy_cost', 10, 2)->default(0));
    Schema::create('agency_trips', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->timestamp('voided_at')->nullable()]); // la anulada no cuenta como salida
    Schema::create('order_tracking_comprehensive_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('order_id'), $t->unsignedBigInteger('from_status_id')->nullable(),
        $t->unsignedBigInteger('to_status_id')->nullable(), $t->timestamps()]);
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('meta_campaigns', fn ($t) => [$t->id(), $t->string('meta_id'), $t->unsignedBigInteger('product_id')->nullable(), $t->unsignedBigInteger('city_id')->nullable()]);
    Schema::create('meta_insights_daily', fn ($t) => [$t->id(), $t->unsignedBigInteger('meta_ad_account_id')->default(1), $t->string('campaign_meta_id'),
        $t->string('level')->default('campaign'), $t->date('date'), $t->decimal('spend', 12, 2)->default(0), $t->decimal('purchases', 10, 2)->nullable()]);
    DB::table('statuses')->insert([['id' => 1, 'description' => 'Entregado'], ['id' => 2, 'description' => 'Cancelado'],
        ['id' => 3, 'description' => 'Programado para otro dia'], ['id' => 4, 'description' => 'Sin Stock']]);
    DB::table('meta_campaigns')->insert([['meta_id' => 'c1', 'product_id' => 1, 'city_id' => 1], ['meta_id' => 'c2', 'product_id' => 2, 'city_id' => 1],
        ['meta_id' => 'c3', 'product_id' => 1, 'city_id' => 3]]);
    gastosDelMes(0);
});

afterEach(fn () => Carbon::setTestNow());

function gastosDelMes(float $general): void
{
    app()->instance(ExpenseLedger::class, Mockery::mock(ExpenseLedger::class, fn ($m) => $m->allows('forRange')->andReturn(['items' => [], 'general' => $general])));
    app()->instance(Shrinkage::class, Mockery::mock(Shrinkage::class, fn ($m) => $m->allows('forRange')->andReturn(['items' => []])));
}

/** $n pedidos iguales, con su orden. */
function pedidosCalc(int $n, string $day, array $f = [], array $order = []): void
{
    for ($i = 0; $i < $n; $i++) {
        $id = DB::table('orders')->insertGetId($order + ['agency_id' => 5, 'created_at' => "{$day} 10:00:00"]);
        DB::table('order_financials')->insert($f + ['order_id' => $id, 'product_id' => 1, 'city_id' => 1, 'created_date' => $day,
            'status_id' => 3, 'computed_at' => '2026-12-22 00:00:00']);
    }
}

function metaCalc(string $campaign, string $day, float $spend, float $purchases, int $account = 1): void
{
    DB::table('meta_insights_daily')->insert(['campaign_meta_id' => $campaign, 'date' => $day, 'spend' => $spend, 'purchases' => $purchases, 'meta_ad_account_id' => $account]);
}

/** Lo que cuesta y deja un pedido entregado por una agencia. */
function entregadoCalc(array $x = []): array
{
    return $x + ['outcome' => 'delivered', 'status_id' => 1, 'delivered_date' => '2026-12-05', 'revenue_main' => 30, 'delivery_cost' => 3, 'delivery_trips' => 1,
        'commission_seller' => 1, 'commission_leader' => 0.5];
}

/** Datos de Meta desde el 01/09 (el producto 1 es viejo) y un mes con de todo. */
function mesNormal(): void
{
    metaCalc('c1', '2026-09-01', 10, 1);
    metaCalc('c1', '2026-12-01', 60, 15);
    pedidosCalc(4, '2026-12-01', entregadoCalc());
    // Con un repartidor propio: su comisión es el envío, y no tiene carrera de agencia
    pedidosCalc(1, '2026-12-01', entregadoCalc(['delivery_cost' => 0, 'delivery_trips' => 0, 'commission_deliverer' => 2.5]), ['agency_id' => null, 'was_shipped' => true]);
    // Salió con la agencia y no se entregó: su carrera se paga
    pedidosCalc(1, '2026-12-01', ['outcome' => 'not_delivered', 'status_id' => 2, 'delivery_cost' => 3, 'delivery_trips' => 1]);
    // Salió con un repartidor propio y no se entregó
    pedidosCalc(1, '2026-12-01', ['outcome' => 'not_delivered', 'status_id' => 2], ['agency_id' => null, 'was_shipped' => true]);
    // Se canceló sin salir. Otro volvió a la agencia «sin haber salido»: su carrera se anuló aunque quedó marcado como enviado
    pedidosCalc(1, '2026-12-01', ['outcome' => 'not_delivered', 'status_id' => 2]);
    pedidosCalc(1, '2026-12-01', ['outcome' => 'not_delivered', 'status_id' => 2], ['was_shipped' => true]);
    // Sigue abierto
    pedidosCalc(1, '2026-12-01');
}

function calculadora($test): array
{
    return $test->withHeader('X-ESPIA-KEY', 'clave-del-espia')->getJson(RUTA_CALCULADORA)->assertOk()->json();
}

describe('la clave', function () {
    it('sin clave, con otra o con la de n8n, 401', function () {
        $this->getJson(RUTA_CALCULADORA)->assertUnauthorized();
        $this->withHeader('X-ESPIA-KEY', 'otra')->getJson(RUTA_CALCULADORA)->assertUnauthorized();
        $this->withHeader('X-ESPIA-KEY', 'clave-de-n8n')->getJson(RUTA_CALCULADORA)->assertUnauthorized();
    });

    it('sin clave configurada, siempre 401 (también con la cabecera vacía)', function (?string $configured) {
        config(['app.espia_api_key' => $configured]);
        $this->withHeader('X-ESPIA-KEY', '')->getJson(RUTA_CALCULADORA)->assertUnauthorized();
        $this->withHeader('X-ESPIA-KEY', 'clave-del-espia')->getJson(RUTA_CALCULADORA)->assertUnauthorized();
    })->with([null, '']);

    it('no abre lo de n8n', function () {
        $this->withHeaders(['X-ESPIA-KEY' => 'clave-del-espia', 'X-API-KEY' => 'clave-del-espia'])->getJson('/api/external/whatsapp/templates')->assertUnauthorized();
    });

    it('solo lee (GET) y tiene tope de peticiones, también con la clave mala', function () {
        $this->withHeader('X-ESPIA-KEY', 'clave-del-espia')->postJson(RUTA_CALCULADORA)->assertStatus(405);
        for ($i = 0; $i < 10; $i++) {
            $this->withHeader('X-ESPIA-KEY', 'mala')->getJson(RUTA_CALCULADORA)->assertUnauthorized();
        }
        $this->withHeader('X-ESPIA-KEY', 'clave-del-espia')->getJson(RUTA_CALCULADORA)->assertStatus(429);
    });
});

it('las cuentas, a mano', function () {
    mesNormal();
    $r = calculadora($this);

    expect($r['version'])->toBe(1)->and($r['generado'])->toBe('2026-12-23T08:00:00-04:00')->and($r['nuevos'])->toBeNull()
        ->and($r['todos'])->toEqual([
            'desde' => '2026-11-21', 'hasta' => '2026-12-18', 'dias' => 28, 'productos' => 1,
            'pedidos' => 10, 'terminados' => 9,
            'despachados' => 7,          // 5 entregados + 1 fallido de agencia + 1 fallido de repartidor propio
            'entregados' => 5, 'compras_meta' => 15, 'gasto_meta' => 60,
            'vendido' => 150,            // 5 × 30
            'envio_total' => 17.5,       // 5 carreras de $3 (con la fallida) + $2,50 del repartidor propio, una sola vez
            'comisiones_total' => 7.5,   // 5 × 1,50, sin la del repartidor
            'pedidos_todos' => 10, 'entregados_todos' => 5, 'efectividad_pedidos' => 0.5,
            'efectividad_meta' => 0.3333, 'entrega' => 0.7143, 'envio_por_entregado' => 3.5, 'comisiones_por_entregado' => 1.5,
            'cpa_meta' => 4, 'publicidad_por_entregado' => 12, 'ticket' => 30,
        ]);
});

it('la carrera sin costo cuenta el promedio; si ninguna tiene costo, el envío no se sabe (null)', function () {
    metaCalc('c1', '2026-09-01', 10, 1);
    pedidosCalc(1, '2026-12-01', entregadoCalc(['delivery_cost' => 0, 'delivery_missing_trips' => 1]));
    expect(calculadora($this)['todos'])->toMatchArray(['envio_total' => null, 'envio_por_entregado' => null]);

    pedidosCalc(1, '2026-12-01', entregadoCalc(['delivery_cost' => 4]));
    expect(calculadora($this)['todos'])->toMatchArray(['envio_total' => 8, 'envio_por_entregado' => 4]);
});

it('los de «Sin Stock» y los de antes de Meta no cuentan, salvo en la efectividad general', function () {
    mesNormal();
    pedidosCalc(10, '2026-12-01', ['status_id' => 4]);                         // hoy en «Sin Stock»: con ellos se va la mitad de Meta
    metaCalc('c3', '2026-12-10', 20, 5);
    pedidosCalc(3, '2026-12-05', entregadoCalc(['city_id' => 3]));             // en la ciudad 3, antes de su primer gasto en Meta
    pedidosCalc(2, '2026-12-02', ['kind' => 'exchange', 'outcome' => 'delivered']); // un cambio no es un pedido
    $t = calculadora($this)['todos'];

    expect($t['pedidos'])->toBe(10)->and($t['entregados'])->toBe(5)->and($t['compras_meta'])->toEqual(12.5)->and($t['gasto_meta'])->toEqual(50)
        ->and($t['pedidos_todos'])->toBe(23)->and($t['entregados_todos'])->toBe(8)->and($t['efectividad_pedidos'])->toBe(0.3478);
});

it('la efectividad es la misma del Panel del dueño (la cuenta de SalesRules)', function () {
    mesNormal();
    pedidosCalc(3, '2026-12-03', ['status_id' => 4]);
    pedidosCalc(2, '2026-12-22', entregadoCalc()); // fuera de las fechas
    $period = App\Services\Metrics\Period::fromPreset('custom', '2026-11-21', '2026-12-18', \Carbon\CarbonImmutable::now());
    $panel = App\Services\Metrics\Rules\SalesRules::compute(app(App\Services\Metrics\Readers\OrderFactsReader::class)->facts($period, new App\Services\Metrics\Filters()), $period)['totals'];

    expect(round(calculadora($this)['todos']['efectividad_pedidos'] * 100, 1))->toBe($panel['effectiveness']);
});

it('sin ningún dato: todo en 0 pedidos y las divisiones en null', function () {
    $r = calculadora($this);
    expect($r['nuevos'])->toBeNull()->and($r['todos']['pedidos'])->toBe(0)->and($r['todos']['productos'])->toBe(0);
    foreach (['efectividad_pedidos', 'efectividad_meta', 'entrega', 'envio_por_entregado', 'comisiones_por_entregado', 'cpa_meta', 'publicidad_por_entregado',
        'ticket', 'gasto_meta', 'compras_meta'] as $k) {
        expect($r['todos'][$k])->toBeNull();
    }
    expect($r['gastos_fijos'])->toEqual(['registrado_usd' => 0, 'desde' => '2026-11-23', 'hasta' => '2026-12-22', 'pct_de_lo_vendido' => null]);
});

it('los gastos fijos registrados, contra lo vendido en esos días', function () {
    gastosDelMes(15);
    mesNormal();
    expect(calculadora($this)['gastos_fijos'])->toMatchArray(['registrado_usd' => 15, 'pct_de_lo_vendido' => 0.1]);
});

describe('los productos nuevos', function () {
    beforeEach(fn () => mesNormal());

    it('solo sus primeros 30 días y solo días maduros, con el gasto de esos mismos días', function () {
        metaCalc('c2', '2026-10-10', 40, 8);
        metaCalc('c2', '2026-11-08', 10, 2);  // el día 30
        metaCalc('c2', '2026-11-09', 99, 9);  // el día 31: fuera
        pedidosCalc(2, '2026-10-12', entregadoCalc(['product_id' => 2]));
        pedidosCalc(2, '2026-11-08', ['product_id' => 2, 'outcome' => 'not_delivered', 'status_id' => 2]);
        pedidosCalc(5, '2026-11-09', entregadoCalc(['product_id' => 2]));

        expect(calculadora($this)['nuevos'])->toMatchArray(['desde' => '2026-10-10', 'hasta' => '2026-11-08', 'dias' => 30, 'productos' => 1, 'pedidos' => 4,
            'entregados' => 2, 'gasto_meta' => 50, 'compras_meta' => 10, 'pedidos_todos' => 4, 'efectividad_pedidos' => 0.5, 'cpa_meta' => 5, 'publicidad_por_entregado' => 25]);
    });

    it('uno reciente se corta en el último día maduro, y el de ayer todavía no entra', function () {
        metaCalc('c2', '2026-12-10', 40, 8);
        expect(calculadora($this)['nuevos'])->toMatchArray(['desde' => '2026-12-10', 'hasta' => '2026-12-18', 'dias' => 9]);
        DB::table('meta_insights_daily')->where('campaign_meta_id', 'c2')->update(['date' => '2026-12-22']);
        expect(calculadora($this)['nuevos'])->toBeNull();
    });

    it('no es nuevo si empezó hace más de 120 días', function () {
        metaCalc('c1', '2026-01-01', 10, 1);
        metaCalc('c2', '2026-08-24', 40, 8);
        expect(calculadora($this)['nuevos'])->toBeNull();
        DB::table('meta_insights_daily')->where('campaign_meta_id', 'c2')->update(['date' => '2026-08-25']);
        expect(calculadora($this)['nuevos'])->not->toBeNull();
    });

    it('no es nuevo si ya gastaba el primer día guardado de su cuenta; pasar luego a otra cuenta no lo hace viejo', function () {
        metaCalc('c2', '2026-10-10', 40, 8, 2);
        expect(calculadora($this)['nuevos'])->toBeNull();
        metaCalc('c2', '2026-10-05', 40, 8, 1);
        expect(calculadora($this)['nuevos']['desde'])->toBe('2026-10-05');
    });

    it('no es nuevo si ya tenía pedidos claramente anteriores (dos de prueba no cuentan)', function () {
        metaCalc('c2', '2026-10-10', 40, 8);
        pedidosCalc(2, '2026-10-01', ['product_id' => 2]);
        pedidosCalc(4, '2026-10-08', ['product_id' => 2]);
        expect(calculadora($this)['nuevos'])->not->toBeNull();
        pedidosCalc(1, '2026-10-01', ['product_id' => 2]);
        expect(calculadora($this)['nuevos'])->toBeNull();
    });
});

it('solo totales: ni nombres ni otras claves que las del contrato', function () {
    mesNormal();
    metaCalc('c2', '2026-10-10', 40, 8);
    $body = $this->withHeader('X-ESPIA-KEY', 'clave-del-espia')->getJson(RUTA_CALCULADORA)->assertOk();
    $r = $body->json();
    $group = ['desde', 'hasta', 'dias', 'productos', 'pedidos', 'terminados', 'despachados', 'entregados', 'compras_meta', 'gasto_meta', 'vendido', 'envio_total',
        'comisiones_total', 'pedidos_todos', 'entregados_todos', 'efectividad_pedidos', 'efectividad_meta', 'entrega', 'envio_por_entregado', 'comisiones_por_entregado',
        'cpa_meta', 'publicidad_por_entregado', 'ticket'];
    expect(array_keys($r))->toBe(['version', 'generado', 'todos', 'nuevos', 'gastos_fijos'])->and(array_keys($r['todos']))->toBe($group)
        ->and(array_keys($r['nuevos']))->toBe($group)->and($body->getContent())->not->toContain('Secreto')
        ->and($body->headers->get('Cache-Control'))->toContain('no-store');
    foreach (['todos', 'nuevos'] as $g) {
        foreach (array_diff_key($r[$g], ['desde' => 1, 'hasta' => 1]) as $v) {
            expect($v === null || is_int($v) || is_float($v))->toBeTrue();
        }
    }
});

it('suma lo mismo que el C y el BE (FinancialCpa::levels), que no cambia', function () {
    mesNormal();
    pedidosCalc(4, '2026-12-01', ['status_id' => 4]);
    $cpa = app(FinancialCpa::class);
    [$from, $to] = FinancialCpa::window(null, 28);
    $totals = $cpa->cohortTotals([[$from, $to]]);
    $level = (fn () => $this->levels($from, $to, $this->tripCost($from, $to), $this->metaStarts()))->call($cpa)['1|'];

    expect($level)->not->toHaveKeys(['dispatched', 'commissions']);
    foreach (['created', 'delivered', 'closed', 'sin_stock', 'revenue', 'variable', 'purchases', 'spend', 'delivery'] as $k) {
        expect((float) $totals[$k])->toEqualWithDelta((float) $level[$k], 0.0001);
    }
    expect($level['variable'])->toEqualWithDelta(25.0, 0.0001); // 17,50 de envío y 7,50 de comisiones
});

// Una copia de los ajustes tiene todas las claves: nunca puede entrar en un «git add -A». El ejemplo, sin claves, sí se guarda.
it('git no guarda ninguna copia del .env, pero sí el .env.example', function () {
    $ignored = fn (string $file) => Process::path(base_path())->run(['git', 'check-ignore', '--no-index', '-q', $file])->exitCode();

    foreach (['.env', '.env.antes-espia', '.env.backup', '.env.production.local'] as $file) {
        expect($ignored($file))->toBe(0, $file);
    }
    expect($ignored('.env.example'))->toBe(1);
});
