<?php

namespace App\Services\Metrics\Readers;

use App\Constants\ReturnReasons;
use App\Models\StatusChangeLog;
use App\Services\Finance\TripCostAverage;
use App\Services\Metrics\Filters;
use App\Services\Metrics\Period;
use App\Support\SchemaCheck;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/**
 * Lee, sin cambiar nada, los hechos de cada pedido para el panel del dueño. Salen de order_financials, la economía de
 * cada orden que ya mantiene Finanzas (la recalcula `finance:rebuild` al minuto de cualquier cambio), unida a la orden
 * para la hora exacta de creación y la tienda. Las reglas que convierten esto en números están en Metrics\Rules.
 */
class OrderFactsReader
{
    /**
     * Un hecho por pedido creado en el período: hora de creación, tipo (normal, cambio o devolución), qué pasó con él,
     * lo que dejó en dólares si se entregó y lo que costó (como lo agrupa Finanzas › Rentabilidad: el producto con su
     * traslado; las comisiones de vendedora, upsell y líder; el envío con la comisión del repartidor propio y, desde la
     * `.49`, sus carreras sin costo al promedio de su ciudad).
     *
     * @return LazyCollection<int, object>
     */
    public function facts(Period $period, Filters $filters): LazyCollection
    {
        return $this->withEstimatedTrips($period, $this->base($period, $filters)
            ->whereNotNull('f.computed_at')
            ->select('o.created_at', 'o.shop_id', 'f.delivered_date', 'f.kind', 'f.outcome', 'f.product_id', 'f.city_id', 'f.cogs_source',
                'f.cogs_missing_lines', 'f.delivery_trips', 'f.delivery_final_trips', 'f.delivery_missing_trips')
            ->selectRaw('(f.revenue_main + f.revenue_upsell - f.revenue_refunded) AS revenue')
            ->selectRaw('(f.cogs_main + f.cogs_upsell + f.logistics_cost) AS product_cost')
            ->selectRaw('(f.commission_seller + f.commission_upsell + f.commission_leader + f.commission_other) AS commissions')
            ->selectRaw('(f.delivery_cost + f.commission_deliverer) AS shipping')
            ->cursor());
    }

    /**
     * `.49` (decisión del dueño del 2026-10-31): una carrera que todavía no tiene costo no es gratis. Cuenta lo que costó en
     * promedio una carrera con costo en su ciudad en los 28 días hasta el final del período (como Finanzas › CPA), y queda
     * aparte en shipping_estimated para avisarlo. Cuando llega su costo real (cierre aprobado o ruta calculada), deja de
     * estar sin costo y el estimado desaparece solo.
     */
    private function withEstimatedTrips(Period $period, LazyCollection $rows): LazyCollection
    {
        $average = TripCostAverage::forPanel($period->toDate());

        return $rows->map(function (object $r) use ($average) {
            $fill = TripCostAverage::fill((int) $r->delivery_missing_trips, $r->city_id !== null ? (int) $r->city_id : null, $average);
            $r->shipping = (float) $r->shipping + $fill;
            $r->shipping_estimated = $fill;

            return $r;
        });
    }

    /**
     * El recorrido de cada pedido creado en el período, para el embudo: su estado de hoy y la primera vez que llegó a los
     * estados de cada paso, del historial de cambios de estado (StatusChangeLog: order_status_logs hasta su CUTOFF,
     * order_tracking_comprehensive_logs desde ahí). El historial se lee solo de los pedidos del período.
     *
     * @param array<string, string[]> $steps paso => descripciones de sus estados (FunnelRules::STATUSES)
     * @return LazyCollection<int, object>
     */
    public function funnel(Period $period, Filters $filters, array $steps): LazyCollection
    {
        $ids = DB::table('statuses')->whereIn('description', array_merge(...array_values($steps)))->pluck('id', 'description');
        $idsOf = fn (string $step) => collect($steps[$step] ?? [])->map(fn ($d) => $ids[$d] ?? null)->filter()->values()->all() ?: [0];
        $all = $ids->values()->all() ?: [0];
        $orders = DB::table('order_financials')->whereBetween('created_date', [$period->fromDate(), $period->toDate()])->select('order_id');

        $columns = ['order_id', 'to_status_id', 'created_at'];
        $old = DB::table('order_status_logs')->select($columns)->where('created_at', '<', StatusChangeLog::CUTOFF)
            ->whereIn('order_id', $orders)->whereIn('to_status_id', $all);
        $new = DB::table('order_tracking_comprehensive_logs')->select($columns)->where('created_at', '>=', StatusChangeLog::CUTOFF)
            ->where(fn ($q) => $q->whereNull('from_status_id')->orWhereColumn('from_status_id', '!=', 'to_status_id'))
            ->whereIn('order_id', (clone $orders))->whereIn('to_status_id', $all);
        $first = fn (string $step) => 'MIN(CASE WHEN l.to_status_id IN (' . implode(',', array_map('intval', $idsOf($step))) . ') THEN l.created_at END)';
        $journey = DB::query()->fromSub($old->unionAll($new), 'l')->groupBy('l.order_id')
            ->selectRaw("l.order_id, {$first('assigned')} AS assigned_at, {$first('confirmed')} AS confirmed_at, {$first('on_route')} AS route_at");

        return $this->base($period, $filters)
            ->whereNotNull('f.computed_at')
            ->join('statuses as s', 's.id', '=', 'o.status_id')
            ->leftJoinSub($journey, 'j', 'j.order_id', '=', 'o.id')
            ->select('o.created_at', 'o.delivered_at', 'f.kind', 'f.outcome', 's.description as status', 'j.assigned_at', 'j.confirmed_at', 'j.route_at')
            ->cursor();
    }

    /**
     * Cada pedido creado en el período con lo que hace falta para las pérdidas: su estado de hoy, la última novedad, el
     * envío, lo devuelto al cliente, el motivo del rechazo (panel-y-reportes-12) y su última cancelación (order_cancellations,
     * solo las aplicadas): el motivo de la lista y el escrito, el estado de antes y quién canceló.
     *
     * @return LazyCollection<int, object>
     */
    public function losses(Period $period, Filters $filters): LazyCollection
    {
        $orders = DB::table('order_financials')->whereBetween('created_date', [$period->fromDate(), $period->toDate()])->select('order_id');
        $last = DB::table('order_cancellations')->where('status', 'approved')->whereIn('order_id', $orders)
            ->groupBy('order_id')->selectRaw('order_id, MAX(id) AS id');

        return $this->withEstimatedTrips($period, $this->base($period, $filters)
            ->whereNotNull('f.computed_at')
            ->join('statuses as s', 's.id', '=', 'o.status_id')
            ->leftJoinSub($last, 'lc', 'lc.order_id', '=', 'o.id')
            ->leftJoin('order_cancellations as c', 'c.id', '=', 'lc.id')
            ->leftJoin('statuses as ps', 'ps.id', '=', 'c.previous_status_id')
            ->leftJoin('users as u', 'u.id', '=', 'c.user_id')
            ->leftJoin('roles as r', 'r.id', '=', 'u.role_id')
            ->select('o.created_at', 'o.order_number', 'o.novedad_type', 'f.kind', 'f.outcome', 's.description as status',
                'c.category', 'c.source', 'c.reason', 'c.created_at as cancelled_at', 'ps.description as previous_status',
                'u.names as user_name', 'r.description as user_role', 'f.revenue_refunded as refunded', 'f.city_id', 'f.delivery_missing_trips')
            ->selectRaw('(f.delivery_cost + f.commission_deliverer) AS shipping')
            // panel-y-reportes-12: por qué no lo recibió (el motivo de la lista al marcarlo «Rechazado»)
            ->selectRaw(SchemaCheck::hasColumn('orders', 'rejection_reason') ? 'o.rejection_reason' : 'NULL AS rejection_reason')
            ->cursor());
    }

    /**
     * .249 (negocio-6; secciones/panel-y-reportes › regla 80): ¿por qué cambian o devuelven? Los cambios creados en el
     * período (por la fecha del cambio, con los filtros de siempre) y los reembolsos registrados en el período (por la fecha
     * del reembolso; tienda, ciudad y producto de la orden original). De cada uno, el producto principal del pedido y el
     * motivo (null: de antes, sin motivo).
     *
     * @return array{exchanges: list<array{product: string, reason: ?string}>, refunds: list<array{product: string, reason: ?string}>}
     */
    public function returnsWhy(Period $period, Filters $filters): array
    {
        $name = fn ($r) => ['product' => (string) ($r->product_name ?: $r->product_title ?: 'Sin producto'), 'reason' => $r->reason !== null ? (string) $r->reason : null];
        $exchanges = $this->base($period, $filters)->where('o.is_exchange', true)
            ->leftJoin('products as p', 'p.id', '=', 'f.product_id')
            ->select('o.exchange_reason as reason', 'p.title as product_title', 'p.showable_name as product_name')
            ->get()->map($name)->all();
        $refunds = DB::table('order_refunds as r')
            ->join('orders as o', 'o.id', '=', 'r.order_id')
            ->join('order_financials as f', 'f.order_id', '=', 'o.id')
            ->leftJoin('products as p', 'p.id', '=', 'f.product_id')
            ->whereBetween('r.refunded_at', [$period->fromDate(), $period->toDate()])
            // lo devuelto de un pedido que no se entregó no es una devolución de producto: el cliente no recibió nada
            ->where(fn ($q) => $q->whereNull('r.reason')->orWhere('r.reason', '<>', ReturnReasons::UNDELIVERED))
            ->when($filters->shopId, fn ($q, $id) => $q->where('o.shop_id', $id))
            ->when($filters->cityId, fn ($q, $id) => $q->where('f.city_id', $id))
            ->when($filters->productId, fn ($q, $id) => $q->where('f.product_id', $id))
            // panel-y-reportes-11: también el origen y el pago del pedido original
            ->tap(fn ($q) => self::ordersScope($q, $filters))
            ->select('r.reason', 'p.title as product_title', 'p.showable_name as product_name')
            ->get()->map($name)->all();

        return ['exchanges' => $exchanges, 'refunds' => $refunds];
    }

    /**
     * Pedidos normales creados cada día por producto y ciudad, de todas las tiendas. Con el filtro de tienda, origen o pago
     * (Filters::byOrders), la publicidad de cada producto y ciudad se reparte según cuántos de esos pedidos son de ese grupo:
     * por eso este total va siempre sin filtros.
     *
     * @return array<int, array{date: string, product_id: ?int, city_id: ?int, orders: int}>
     */
    public function ordersByCell(Period $period): array
    {
        return DB::table('order_financials as f')->join('orders as o', 'o.id', '=', 'f.order_id')
            ->whereBetween('f.created_date', [$period->fromDate(), $period->toDate()])
            ->whereBetween('o.created_at', [$period->start->format('Y-m-d H:i:s'), $period->end->format('Y-m-d H:i:s')])
            ->whereNotNull('f.computed_at')->where('f.kind', 'normal')
            ->groupBy('f.created_date', 'f.product_id', 'f.city_id')
            ->selectRaw('f.created_date, f.product_id, f.city_id, COUNT(*) AS orders')
            ->get()
            ->map(fn ($r) => [
                'date' => substr((string) $r->created_date, 0, 10),
                'product_id' => $r->product_id !== null ? (int) $r->product_id : null,
                'city_id' => $r->city_id !== null ? (int) $r->city_id : null,
                'orders' => (int) $r->orders,
            ])->all();
    }

    /**
     * Pedidos del período que el sistema todavía está poniendo al día (un pedido nuevo o recién cambiado tarda hasta un
     * minuto). Sin el filtro de producto: el producto principal se conoce recién al calcularlo.
     */
    public function pending(Period $period, Filters $filters): int
    {
        return DB::table('order_financials as f')->join('orders as o', 'o.id', '=', 'f.order_id')
            ->whereBetween('o.created_at', [$period->start->format('Y-m-d H:i:s'), $period->end->format('Y-m-d H:i:s')])
            ->where(fn ($q) => $q->whereNotNull('f.stale_at')->orWhereNull('f.computed_at'))
            ->when($filters->shopId, fn ($q, $id) => $q->where('o.shop_id', $id))
            ->when($filters->cityId, fn ($q, $id) => $q->where('o.city_id', $id))
            ->tap(fn ($q) => self::ordersScope($q, $filters))
            ->count();
    }

    /**
     * panel-y-reportes-11 (dueño, 14/12/2026): el origen y la forma de pago de los pedidos (alias «o» de orders). «Formulario
     * propio» = tiene su fila en storefront_orders (WEB-…; StorefrontOrders); «Shopify» = los demás, también los cargados a mano.
     * «Pago adelantado» = tiene «Ya pagó» (orders.prepaid_at: el pago móvil del formulario o una encomienda pagada completa,
     * DeliveryCase::syncPrepaid); «Pago al recibir» = los demás. Lo usan este lector, TeamReader y WhatsappReader.
     * Un cambio o una devolución va con el origen y el pago de su pedido original (parent_order_id), como con el filtro de tienda
     * (la orden de cambio copia shop_id) y como los reembolsos: nunca tiene su propia fila del formulario ni «Ya pagó», y lo que
     * costó es de esa venta.
     */
    public static function ordersScope(Builder $q, Filters $filters, string $orders = 'o'): Builder
    {
        $root = "COALESCE({$orders}.parent_order_id, {$orders}.id)";
        $form = fn ($sub) => $sub->select(DB::raw(1))->from('storefront_orders as so')->whereRaw("so.order_id = {$root}");
        $parentPaid = fn ($sub) => $sub->select(DB::raw(1))->from('orders as po')->whereColumn('po.id', "{$orders}.parent_order_id")
            ->whereNotNull('po.prepaid_at');
        $prepaid = fn ($w) => $w->where(fn ($own) => $own->whereNull("{$orders}.parent_order_id")->whereNotNull("{$orders}.prepaid_at"))
            ->orWhere(fn ($child) => $child->whereNotNull("{$orders}.parent_order_id")->whereExists($parentPaid));
        $cod = fn ($w) => $w->where(fn ($own) => $own->whereNull("{$orders}.parent_order_id")->whereNull("{$orders}.prepaid_at"))
            ->orWhere(fn ($child) => $child->whereNotNull("{$orders}.parent_order_id")->whereNotExists($parentPaid));

        return $q
            ->when($filters->origin === 'form', fn ($w) => $w->whereExists($form))
            ->when($filters->origin === 'shopify', fn ($w) => $w->whereNotExists($form))
            ->when($filters->payment === 'prepaid', fn ($w) => $w->where($prepaid))
            ->when($filters->payment === 'cod', fn ($w) => $w->where($cod));
    }

    private function base(Period $period, Filters $filters): Builder
    {
        return DB::table('order_financials as f')
            ->join('orders as o', 'o.id', '=', 'f.order_id')
            // La fecha primero (tiene índice) y después la hora exacta: "hoy" llega hasta este momento
            ->whereBetween('f.created_date', [$period->fromDate(), $period->toDate()])
            ->whereBetween('o.created_at', [$period->start->format('Y-m-d H:i:s'), $period->end->format('Y-m-d H:i:s')])
            ->when($filters->shopId, fn ($q, $id) => $q->where('o.shop_id', $id))
            ->when($filters->cityId, fn ($q, $id) => $q->where('f.city_id', $id))
            ->when($filters->productId, fn ($q, $id) => $q->where('f.product_id', $id))
            ->tap(fn ($q) => self::ordersScope($q, $filters));
    }
}
