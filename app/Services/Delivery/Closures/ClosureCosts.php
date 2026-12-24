<?php

namespace App\Services\Delivery\Closures;

use App\Models\AgencyClosureRow;
use App\Models\AgencyWeeklyClosure;
use App\Services\Agencies\CourierRuns;
use App\Support\SchemaCheck;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lo que cuesta cada carrera en la ganancia, según las filas de los cierres aprobados o pagados. Una sola regla para todos los que la
 * leen (OrderEconomics, CourierRuns::costs, FinanceReportController::order y CheckReader), para que siempre digan lo mismo.
 */
final class ClosureCosts
{
    /** Lo que cuenta una fila (cr): su parte de lo que se pagó con «Otro monto…» (ClosureShares) y, si no hubo, lo aprobado. */
    public static function sql(): string
    {
        return self::ready() ? 'COALESCE(cr.profit_cost, cr.approved_cost, 0)' : 'COALESCE(cr.approved_cost, 0)';
    }

    /** Si la columna ya existe (el código puede llegar antes que su migración). */
    public static function ready(): bool
    {
        return SchemaCheck::hasColumn('agency_closure_rows', 'profit_cost');
    }

    /** Las filas vigentes (cr) con carrera de los cierres (c) aprobados o pagados. */
    public static function rows(): Builder
    {
        return DB::table('agency_closure_rows as cr')->join('agency_weekly_closures as c', 'c.id', '=', 'cr.closure_id')
            ->where('cr.is_current', true)->whereIn('cr.match_status', [AgencyClosureRow::MATCHED, AgencyClosureRow::MANUAL])
            ->whereNotNull('cr.matched_trip_id')->whereIn('c.status', [AgencyWeeklyClosure::READY, AgencyWeeklyClosure::PAID]);
    }

    /**
     * Las carreras anuladas de estos pedidos que igual se pagaron: su pedido carga ese dinero. La de un viaje de encomiendas con otras
     * vivas no viene: la cargan ellas (CourierRuns::costs).
     *
     * @param array<int, int>|Builder $orderIds
     * @return Collection<int, object{id: int, order_id: int, trip_date: string, cost: float}> por id de carrera
     */
    public static function paidVoided(array|Builder $orderIds): Collection
    {
        $paid = self::rows()->join('agency_trips as t', 't.id', '=', 'cr.matched_trip_id')->whereNotNull('t.voided_at')->whereIn('t.order_id', $orderIds)
            ->groupBy('t.id', 't.order_id', 't.trip_date')->selectRaw('t.id, t.order_id, t.trip_date, SUM(' . self::sql() . ') AS cost')->get()
            ->each(fn ($t) => $t->cost = round((float) $t->cost, 2))->filter(fn ($t) => $t->cost > 0)->keyBy('id');

        return $paid->intersectByKeys(app(CourierRuns::class)->dead($paid->keys()->all()));
    }
}
