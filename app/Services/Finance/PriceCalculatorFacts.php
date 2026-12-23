<?php

namespace App\Services\Finance;

use App\Services\Metrics\Filters;
use App\Services\Metrics\Period;
use App\Services\Metrics\Readers\OrderFactsReader;
use App\Services\Metrics\Rules\SalesRules;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Los números reales con los que la calculadora de precio del espía de competencia pone el precio de un producto a prueba
 * (dueño, 23/12/2026; secciones/panel-y-reportes › regla 88). Solo lee y solo da totales: sin clientes, pedidos, productos,
 * ciudades, agencias ni personas. Son los números reales, sin margen de prudencia: ese lo pone el espía.
 *
 * - Los pedidos, Meta, el envío y las comisiones salen de FinancialCpa::cohortTotals: los mismos pedidos que el C y el BE
 *   (cohorte madura de 28 días, sin los de «Sin Stock» ni los de antes de Meta, con las carreras sin costo al promedio).
 * - pedidos_todos y entregados_todos salen de la cuenta de «Efectividad general» del Panel (SalesRules), con todos los pedidos.
 * - Lo que no se puede calcular va en null, nunca en 0.
 */
class PriceCalculatorFacts
{
    public const VERSION = 1;

    /** Producto nuevo: su primer gasto en Meta fue en estos días. De cada uno, solo sus primeros NEW_FIRST_DAYS. */
    public const NEW_LOOKBACK_DAYS = 120;
    public const NEW_FIRST_DAYS = 30;

    /** Ya se vendía antes de Meta: más de estos pedidos, creados más de estos días antes de su primer gasto (unas pruebas no cuentan). */
    public const OLD_ORDERS = 2;
    public const OLD_GRACE_DAYS = 3;

    public function __construct(private FinancialCpa $cpa, private OrderFactsReader $orders)
    {
    }

    public function build(?CarbonInterface $today = null): array
    {
        $today = ($today ?? now())->copy();
        $new = $this->newRanges($today);
        $fixed = $this->cpa->fixedShare($today);

        return [
            'version' => self::VERSION,
            'generado' => now()->toIso8601String(),
            'todos' => $this->group([FinancialCpa::window($today, FinancialCpa::longDays())], $today),
            'nuevos' => $new === [] ? null : $this->group($new, $today),
            'gastos_fijos' => [
                'registrado_usd' => $fixed['expenses'],
                'desde' => $fixed['from'],
                'hasta' => $fixed['to'],
                // Sin nada registrado no se sabe cuánto son: null, no 0 %
                'pct_de_lo_vendido' => $fixed['expenses'] > 0 && $fixed['real_pct'] !== null ? round($fixed['real_pct'] / 100, 4) : null,
            ],
        ];
    }

    /** @param list<array{0: CarbonInterface, 1: CarbonInterface, 2?: int}> $ranges */
    private function group(array $ranges, CarbonInterface $today): array
    {
        $c = $this->cpa->cohortTotals($ranges, $today);
        $created = $delivered = 0;
        foreach ($ranges as $r) {
            $period = Period::fromPreset('custom', $r[0]->toDateString(), $r[1]->toDateString(), CarbonImmutable::instance(now()));
            $sales = SalesRules::compute($this->orders->facts($period, new Filters(productId: $r[2] ?? null)), $period)['totals'];
            $created += $sales['created'];
            $delivered += $sales['delivered'];
        }
        $from = min(array_map(fn ($r) => $r[0]->toDateString(), $ranges));
        $to = max(array_map(fn ($r) => $r[1]->toDateString(), $ranges));

        return ['desde' => $from, 'hasta' => $to, 'dias' => (int) CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) + 1]
            + self::figures($c, $created, $delivered);
    }

    /**
     * Las cuentas de un grupo (PHP puro): las sumas de FinancialCpa::cohortTotals y los pedidos de la «Efectividad general».
     */
    public static function figures(array $c, int $allCreated, int $allDelivered): array
    {
        $delivered = (int) $c['delivered'];
        $dispatched = (int) $c['dispatched'];
        // Sin gasto en esos días faltan los datos de Meta: no es publicidad gratis
        $spend = $c['spend'] > 0 ? round((float) $c['spend'], 2) : null;
        $purchases = $spend !== null ? round((float) $c['purchases'], 2) : null;
        // Salieron pedidos y el envío da $0, o hay carreras sin costo y ninguna con costo para el promedio: no se sabe
        $unknown = ($c['missing_trips'] > 0 && !$c['trip_cost_known']) || ($dispatched > 0 && $c['delivery'] <= 0);
        $shipping = $unknown ? null : round((float) $c['delivery'], 2);
        $commissions = round((float) $c['commissions'], 2);
        $revenue = round((float) $c['revenue'], 2);
        $div = fn (int|float|null $a, int|float|null $b, int $decimals) => $a !== null && $b !== null && $b > 0 ? round($a / $b, $decimals) : null;

        return [
            'productos' => (int) $c['products'],
            'pedidos' => (int) $c['created'],
            'terminados' => (int) $c['closed'],
            'despachados' => $dispatched,
            'entregados' => $delivered,
            'compras_meta' => $purchases,
            'gasto_meta' => $spend,
            'vendido' => $revenue,
            'envio_total' => $shipping,
            'comisiones_total' => $commissions,
            'pedidos_todos' => $allCreated,
            'entregados_todos' => $allDelivered,
            'efectividad_pedidos' => $div($allDelivered, $allCreated, 4),
            'efectividad_meta' => $div($delivered, $purchases, 4),
            'entrega' => $div($delivered, $dispatched, 4),
            'envio_por_entregado' => $div($shipping, $delivered, 2),
            'comisiones_por_entregado' => $div($commissions, $delivered, 2),
            'cpa_meta' => $div($spend, $purchases, 2),
            'publicidad_por_entregado' => $div($spend, $delivered, 2),
            'ticket' => $div($revenue, $delivered, 2),
        ];
    }

    /**
     * Los productos nuevos: [desde, hasta, producto], sus primeros 30 días desde su primer gasto en Meta que ya maduraron. No es
     * nuevo el que ya gastaba el primer día guardado de su cuenta de anuncios (los datos empiezan ahí, no el producto) ni el que
     * ya tenía pedidos claramente anteriores.
     *
     * @return list<array{0: CarbonImmutable, 1: CarbonImmutable, 2: int}>
     */
    private function newRanges(CarbonInterface $today): array
    {
        $since = CarbonImmutable::instance($today)->startOfDay()->subDays(self::NEW_LOOKBACK_DAYS)->toDateString();
        $mature = CarbonImmutable::instance(FinancialCpa::window($today)[1]);
        // El primer día guardado de cada cuenta, con o sin gasto
        $accounts = DB::table('meta_insights_daily')->where('level', 'campaign')->groupBy('meta_ad_account_id')
            ->selectRaw('meta_ad_account_id, MIN(date) AS day')->pluck('day', 'meta_ad_account_id')->map(fn ($d) => substr((string) $d, 0, 10));

        $first = [];
        $old = []; // por producto: si su primer gasto fue el primer día guardado de esa cuenta
        $rows = DB::table('meta_insights_daily as d')->join('meta_campaigns as c', 'c.meta_id', '=', 'd.campaign_meta_id')
            ->where('d.level', 'campaign')->where('d.spend', '>', 0)->whereNotNull('c.product_id')
            ->groupBy('c.product_id', 'd.meta_ad_account_id')->selectRaw('c.product_id, d.meta_ad_account_id, MIN(d.date) AS day')->get();
        foreach ($rows as $r) {
            $day = substr((string) $r->day, 0, 10);
            $id = (int) $r->product_id;
            $atStart = $day <= $accounts[$r->meta_ad_account_id];
            // Solo cuenta la cuenta donde empezó: pasar después a una cuenta nueva no lo hace viejo
            if (!isset($first[$id]) || $day < $first[$id]) {
                [$first[$id], $old[$id]] = [$day, $atStart];
            } elseif ($day === $first[$id]) {
                $old[$id] = $old[$id] || $atStart;
            }
        }

        $ranges = [];
        foreach ($first as $id => $day) {
            $from = CarbonImmutable::parse($day);
            if ($old[$id] || $day < $since || $from > $mature) {
                continue;
            }
            $before = DB::table('order_financials')->where('product_id', $id)->where('kind', 'normal')
                ->where('created_date', '<', $from->subDays(self::OLD_GRACE_DAYS)->toDateString())->count();
            if ($before <= self::OLD_ORDERS) {
                $ranges[] = [$from, $from->addDays(self::NEW_FIRST_DAYS - 1)->min($mature), $id];
            }
        }

        return $ranges;
    }
}
