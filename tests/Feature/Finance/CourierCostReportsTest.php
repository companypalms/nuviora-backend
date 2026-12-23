<?php

use App\Services\Finance\FinancialCpa;
use App\Services\Finance\OrderProfit;
use App\Services\Finance\ProfitAndLoss;
use App\Services\Finance\ReportExcel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CostosBase;
use Tests\Support\PedidosBase;

// Dueño, 22/12/2026 (FICHA-COSTOS-ENCOMIENDAS, paso 1): sin guías leídas, los mismos números de antes; con ellas, «Delivery» se abre en
// «Carreras» y «MRW y Zoom» y los dos suman el mismo total. «Lo que te deja este pedido» son los números de order_financials.

beforeEach(function () {
    Carbon::setTestNow('2026-12-22 15:00:00');
    CostosBase::esquema(false); // como está hoy: sin la migración
    PedidosBase::fingir(true);
    CostosBase::promedio(5);
    // sin publicidad
    Schema::create('meta_campaigns', fn ($t) => [$t->id(), $t->string('meta_id'), $t->unsignedBigInteger('product_id')->nullable(), $t->unsignedBigInteger('city_id')->nullable()]);
    Schema::create('meta_insights_daily', fn ($t) => [$t->id(), $t->string('campaign_meta_id'), $t->unsignedBigInteger('meta_ad_account_id')->nullable(), $t->string('level'),
        $t->date('date'), $t->decimal('spend', 12, 2)->default(0), $t->decimal('purchases', 10, 2)->nullable()]);
    Schema::create('meta_ad_accounts', fn ($t) => [$t->id(), $t->string('currency')->nullable()]);
});

afterEach(fn () => Carbon::setTestNow());

/** Tres encomiendas (dos de MRW, una de Zoom), un domicilio con su carrera de $3 y una carrera sin costo. */
function reportePedidos(): array
{
    $e = [CostosBase::encomienda('MRW'), CostosBase::encomienda('MRW'), CostosBase::encomienda('Zoom')];
    foreach ([3.0, null] as $i => $price) {
        $d = PedidosBase::pedidoEn('Entregado', ['delivered_at' => now(), 'city_id' => 103, 'agency_id' => 5, 'was_shipped' => true]);
        PedidosBase::linea($d, 50);
        $route = DB::table('order_delivery_routes')->insertGetId(['calculation_status' => $price === null ? 'error' : 'calculated', 'expected_cost' => $price]);
        DB::table('agency_trips')->insert(['order_id' => $d->id, 'agency_id' => 5, 'trip_date' => '2026-12-22', 'delivery_route_id' => $route]);
        $e[] = $d;
    }
    DB::table('earnings')->insert(['order_id' => $e[0]->id, 'user_id' => 7, 'role_type' => 'vendedor', 'amount_usd' => 1.5, 'earning_date' => '2026-12-22']);

    return $e;
}

/** Los números de cada pedido como los guarda hoy (sin lo que se agrega ni la hora del cálculo). */
function reporteFilas(): array
{
    CostosBase::numeros();

    return DB::table('order_financials')->orderBy('order_id')->get()
        ->map(fn ($r) => array_diff_key((array) $r, array_flip(['id', 'courier_cost', 'courier_cost_source', 'computed_at', 'stale_at'])))->all();
}

function reportePyg(): array
{
    return app(ProfitAndLoss::class)->report(Carbon::parse('2026-12-22'), Carbon::parse('2026-12-22'))['company'];
}

it('sin guías leídas, los mismos números de antes: cada pedido y el P&L', function () {
    reportePedidos();
    $filas = reporteFilas();
    $pyg = reportePyg();
    expect($pyg['courier'])->toBe(0.0) // sin la migración no se sabe la parte de MRW o Zoom, y el total es el de siempre
        ->and($pyg['delivery'])->toBe(21.0); // 3 envíos de $5, la carrera de $3 y la que no tiene costo, al promedio de su ciudad ($3)

    CostosBase::migrar();
    expect(reporteFilas())->toEqual($filas);
    $nuevo = reportePyg();
    $abierto = array_flip(['delivery_trips_cost', 'courier', 'courier_real', 'courier_estimated', 'courier_review', 'delivery_extra']);
    expect(array_diff_key($nuevo, $abierto))->toEqual(array_diff_key($pyg, $abierto))
        ->and([$nuevo['courier'], $nuevo['courier_real'], $nuevo['courier_estimated']])->toBe([15.0, 0.0, 15.0]);
});

it('la migración guarda el promedio de hoy en lo ya entregado: cambiarlo después no lo toca', function () {
    [$a] = reportePedidos();
    $filas = reporteFilas();
    CostosBase::migrar();
    expect(json_decode(DB::table('order_courier_costs')->where('order_id', $a->id)->value('estimates'), true))->toEqual(['all' => 5, 'MRW' => 5, 'Zoom' => 5])
        ->and(DB::table('order_courier_costs')->count())->toBe(3);
    CostosBase::promedio(20);

    expect(reporteFilas())->toEqual($filas);
});

it('«Delivery» abierto suma lo mismo que el total: en la empresa, por producto y por ciudad', function () {
    CostosBase::migrar();
    [$a, $b] = reportePedidos();
    DB::table('order_courier_costs')->insert([
        ['order_id' => $a->id, 'status' => 'read', 'amount_usd' => 7.25, 'corrected_at' => null],
        ['order_id' => $b->id, 'status' => 'review', 'amount_usd' => 40, 'corrected_at' => null],
    ]);
    CostosBase::numeros();
    $c = reportePyg();

    expect([$c['courier'], $c['courier_real'], $c['courier_estimated'], $c['courier_review']])->toBe([17.25, 7.25, 10.0, 1])
        ->and(round($c['delivery_trips_cost'] + $c['courier'], 2))->toBe($c['delivery'])
        ->and(round($c['courier_real'] + $c['courier_estimated'], 2))->toBe($c['courier']);
    foreach (['product', 'city'] as $by) {
        $groups = app(ProfitAndLoss::class)->report(Carbon::parse('2026-12-22'), Carbon::parse('2026-12-22'), $by)['groups'];
        expect($groups)->not->toBeEmpty()->and(round(array_sum(array_column($groups, 'courier')), 2))->toBe($c['courier'])
            ->and(round(array_sum(array_column($groups, 'delivery')), 2))->toBe($c['delivery']);
        foreach ($groups as $g) {
            expect(round($g['delivery_trips_cost'] + $g['courier'], 2))->toBe($g['delivery']);
        }
    }
});

it('en el CPA, el delivery de V se abre igual y V no cambia', function () {
    CostosBase::migrar();
    [$a] = reportePedidos();
    DB::table('order_courier_costs')->insert(['order_id' => $a->id, 'status' => 'read', 'amount_usd' => 7.25]);
    CostosBase::numeros();
    $cpa = app(FinancialCpa::class);
    $cells = (new ReflectionMethod($cpa, 'cells'))->invoke($cpa, Carbon::parse('2026-12-01'), Carbon::parse('2026-12-22'), ['cities' => [], 'all' => 3.0]);
    $sum = fn (string $k) => round(array_sum(array_column($cells['cells'], $k)), 2);
    $v = round((float) DB::table('order_financials')->selectRaw('SUM(cogs_main + cogs_upsell + logistics_cost + delivery_cost + commission_deliverer + commission_seller
        + commission_upsell + commission_leader + commission_other) AS v')->value('v'), 2);
    foreach ($cells['cells'] as $cell) {
        $d = FinancialCpa::deliverySplit($cell);
        expect(round($d['trips'] + $d['courier'], 2))->toBe($d['total'])->and(round($d['courier_real'] + $d['courier_estimated'], 2))->toBe($d['courier'])
            ->and($d['total'])->toBeLessThanOrEqual(round($cell['variable'], 2));
    }
    expect($sum('courier'))->toBe(17.25)->and($sum('courier_real'))->toBe(7.25)->and($sum('variable'))->toBe(round($v + $sum('shipping_filled'), 2))
        ->and(FinancialCpa::deliverySplit(null))->toBeNull();

    // la versión que se guarda lo lleva en su detalle (cuando esos días ya entran en la ventana)
    Carbon::setTestNow('2026-12-30 06:30:00');
    $cpa->compute();
    $detail = json_decode((string) DB::table('target_cpa_versions')->whereNull('city_id')->value('detail'), true);
    expect($detail['delivery'])->toEqual(['total' => 23.25, 'trips' => 6.0, 'courier' => 17.25, 'courier_real' => 7.25, 'courier_estimated' => 10.0, 'extra' => 0.0]);
});

/** Una encomienda con su carrera (null = la carrera quedó sin costo). */
function reporteConCarrera(?float $carrera, array $extra = [])
{
    $o = CostosBase::encomienda('MRW', $extra);
    $route = DB::table('order_delivery_routes')->insertGetId(['calculation_status' => $carrera === null ? 'error' : 'calculated', 'expected_cost' => $carrera]);
    DB::table('agency_trips')->insert(['order_id' => $o->id, 'agency_id' => 5, 'trip_date' => '2026-12-22', 'delivery_route_id' => $route]);

    return $o;
}

it('una carrera sin costo en una encomienda: «Carreras» no lleva nada de MRW ni Zoom, y el total es el de siempre', function () {
    CostosBase::migrar();
    [$a, $b] = [reporteConCarrera(3), reporteConCarrera(null)];
    DB::table('order_courier_costs')->insert(['order_id' => $a->id, 'status' => 'read', 'amount_usd' => 8]);
    CostosBase::numeros();
    $c = reportePyg();

    // el promedio de hoy es (3 + 8 + 5) ÷ 1 carrera = 16: 13 son de MRW o Zoom, y se dicen aparte
    expect([$c['delivery'], $c['delivery_trips_cost'], $c['courier'], $c['delivery_extra']])->toBe([32.0, 6.0, 13.0, 13.0])
        ->and(app(OrderProfit::class)->of($b->fresh())['trips_missing_usd'])->toBe(3.0);
    $day = '2026-12-22';
    $cpa = app(FinancialCpa::class);
    $cells = (new ReflectionMethod($cpa, 'cells'))->invoke($cpa, Carbon::parse($day), Carbon::parse($day),
        (new ReflectionMethod($cpa, 'tripCost'))->invoke($cpa, Carbon::parse($day), Carbon::parse($day)));
    expect(FinancialCpa::deliverySplit(array_values($cells['cells'])[0]))
        ->toBe(['total' => 32.0, 'trips' => 6.0, 'courier' => 13.0, 'courier_real' => 8.0, 'courier_estimated' => 5.0, 'extra' => 13.0]);
});

it('la revisión de los números llega al mismo envío por el segundo camino: leída, estimada, corregida, sin entregar (con y sin guía), venta no reportada y en la ciudad del cliente', function () {
    CostosBase::migrar();
    $p = [reporteConCarrera(3), reporteConCarrera(null), reporteConCarrera(4), CostosBase::encomienda('Zoom'), reporteConCarrera(null, ['courier_from_city_id' => 104])];
    // un domicilio de la ciudad de donde salen, con otro precio: si buscara el promedio en esa ciudad, daría otro número
    $d = PedidosBase::pedidoEn('Entregado', ['delivered_at' => now(), 'city_id' => 103, 'agency_id' => 5, 'was_shipped' => true]);
    PedidosBase::linea($d, 50);
    $route = DB::table('order_delivery_routes')->insertGetId(['calculation_status' => 'calculated', 'expected_cost' => 40]);
    DB::table('agency_trips')->insert(['order_id' => $d->id, 'agency_id' => 5, 'trip_date' => '2026-12-22', 'delivery_route_id' => $route]);
    PedidosBase::pedidoEn('Rechazado', ['courier_shipment' => true, 'courier_company' => 'MRW', 'city_id' => 103, 'agency_id' => 5]);
    DB::table('order_courier_costs')->insert([
        ['order_id' => $p[0]->id, 'status' => 'read', 'amount_usd' => 7.25, 'corrected_at' => null],
        ['order_id' => $p[2]->id, 'status' => 'review', 'amount_usd' => 6.1, 'corrected_at' => now()],
    ]);
    // sin entregar: cada uno con lo suyo (leída, por revisar, corregida); un cambio; y la venta no reportada ya cobrada, una sola vez
    foreach ([['Rechazado', 'read', 5.3, null, []], ['Cancelado', 'review', 9.9, null, []], ['Cancelado', 'review', 4.2, now(), []],
        ['Rechazado', 'read', 3.1, null, ['is_exchange' => true]], ['En ruta', 'read', 8.8, null, []]] as [$estado, $status, $usd, $corregida, $x]) {
        $o = PedidosBase::pedidoEn($estado, $x + ['courier_shipment' => true, 'courier_company' => 'Zoom', 'city_id' => 103, 'agency_id' => 5]);
        DB::table('order_courier_costs')->insert(['order_id' => $o->id, 'status' => $status, 'amount_usd' => $usd, 'corrected_at' => $corregida]);
    }
    if (!Schema::hasColumn('orders', 'unreported_sale_at')) {
        Schema::table('orders', fn ($t) => $t->timestamp('unreported_sale_at')->nullable());
        app()->forgetInstance('schema-check:orders.unreported_sale_at');
    }
    $v = PedidosBase::pedidoEn('Cancelado', ['courier_shipment' => true, 'courier_company' => 'MRW', 'city_id' => 103, 'agency_id' => 5]);
    DB::table('orders')->where('id', $v->id)->update(['unreported_sale_at' => now()]);
    CostosBase::numeros();
    // 7,25 + 6,10 + el promedio de los otros tres entregados y de la venta no reportada + los tres sin entregar con monto real
    expect(reportePyg()['courier'])->toBe(round(7.25 + 6.1 + 5 * 4 + 5.3 + 4.2 + 3.1, 2))->and(reportePyg()['courier_real'])->toBe(25.95);
    $period = App\Services\Metrics\Period::fromPreset('today', null, null, \Carbon\CarbonImmutable::now());

    expect(app(App\Services\Metrics\Readers\CheckReader::class)->shipping($period))->toBe(reportePyg()['delivery']);
});

it('«Lo que te deja este pedido» sale de order_financials, y recién cambiado da lo mismo que su recálculo', function () {
    CostosBase::migrar();
    [$a] = reportePedidos();
    DB::table('order_courier_costs')->insert(['order_id' => $a->id, 'status' => 'read', 'amount_usd' => 7.25]);
    $f = CostosBase::numeros($a);
    $p = app(OrderProfit::class)->of($a->fresh());

    expect($p['courier'])->toBe(7.25)->and($p['courier_source'])->toBe('guide')->and($p['commissions'])->toBe(1.5)->and($p['trips'])->toBe(0.0)
        ->and(round($p['trips'] + $p['courier'], 2))->toBe((float) $f->delivery_cost)
        ->and($p['result'])->toBe(round($p['sale'] - $p['product'] - $p['trips'] - $p['courier'] - $p['commissions'], 2));

    DB::table('order_courier_costs')->where('order_id', $a->id)->update(['amount_usd' => 6]);
    App\Services\Finance\OrderEconomics::markStale($a->id);
    $now = app(OrderProfit::class)->of($a->fresh());
    CostosBase::numeros();
    expect($now['courier'])->toBe(6.0)->and(app(OrderProfit::class)->of($a->fresh()))->toEqual($now);
});

it('el PDF y el Excel abren «Delivery» igual, y un reporte guardado antes se sigue viendo', function () {
    CostosBase::migrar();
    reportePedidos();
    CostosBase::numeros();
    $c = reportePyg();
    $pdf = fn (array $company) => view('finance.report-pdf', ['r' => ['company' => $company, 'from' => '2026-12-22', 'to' => '2026-12-22'],
        'report' => new App\Models\FinancialReport(['type' => 'monthly', 'period_from' => '2026-12-22', 'period_to' => '2026-12-22']),
        'version' => new App\Models\FinancialReportVersion(['status' => 'PROVISIONAL', 'version' => 1, 'generated_at' => now()])])->render();
    $viejo = array_diff_key($c, array_flip(['delivery_trips_cost', 'courier', 'courier_real', 'courier_estimated', 'courier_review', 'delivery_extra']));

    expect($pdf($c))->toContain('MRW y Zoom ($0,00 real, $15,00 estimado)')->and($pdf($viejo))->not->toContain('MRW y Zoom')->toContain('Delivery');

    $excel = app(ReportExcel::class);
    $book = new PhpOffice\PhpSpreadsheet\Spreadsheet();
    $dia = Carbon::parse('2026-12-22');
    (new ReflectionMethod($excel, 'groups'))->invoke($excel, $book, 'Ciudades', app(ProfitAndLoss::class)->report($dia, $dia, 'city')['groups']);
    (new ReflectionMethod($excel, 'orders'))->invoke($excel, $book, $dia, $dia);
    [$groups, $orders] = array_map(fn ($n) => $book->getSheet($book->getSheetCount() - $n)->toArray(null, false, false), [2, 1]);
    expect($groups[0])->toContain('Carreras')->toContain('MRW y Zoom')->toContain('De más en el promedio de carreras')
        ->and($orders[0][26])->toBe('MRW o Zoom (dentro de Delivery)')->and((float) $orders[1][26])->toBe(5.0)->and($orders[1][27])->toBe('Estimado');
});
