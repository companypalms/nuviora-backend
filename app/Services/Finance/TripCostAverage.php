<?php

namespace App\Services\Finance;

use App\Support\SchemaCheck;
use Illuminate\Support\Facades\DB;

/**
 * Lo que cuesta en promedio una carrera con costo, por ciudad y en total (de order_financials, por fecha de creación), para
 * completar las que todavía no tienen costo: una carrera sin costo no es gratis. Lo usan Finanzas › CPA y, desde la `.49`
 * (decisión del dueño del 2026-10-31), el panel del dueño y sus reportes.
 */
final class TripCostAverage
{
    /** El panel usa las carreras de estos días, hasta el último día que mira. */
    public const PANEL_DAYS = 28;

    /** @return array{cities: array<int, float>, all: float} */
    public static function between(string $from, string $to): array
    {
        return self::average($from, $to, 'delivery_cost');
    }

    /**
     * Lo mismo, pero solo las carreras: sin lo que cobró MRW o Zoom, que en between() sube el promedio de una ciudad con encomiendas.
     * No mueve ningún total: sirve para decir aparte ese sobrante (extra) y para el promedio de una carrera que se ve en el pedido.
     *
     * @return array{cities: array<int, float>, all: float}
     */
    public static function tripsOnly(string $from, string $to): array
    {
        return self::average($from, $to, SchemaCheck::hasColumn('order_financials', 'courier_cost') ? 'delivery_cost - courier_cost' : 'delivery_cost');
    }

    /** Lo que le sobra al relleno de esas carreras sin costo, por llevar en el promedio lo de MRW o Zoom. */
    public static function extra(int $missingTrips, ?int $cityId, array $average, array $tripsOnly): float
    {
        return self::fill($missingTrips, $cityId, $average) - self::fill($missingTrips, $cityId, $tripsOnly);
    }

    private static function average(string $from, string $to, string $cost): array
    {
        // La encomienda que cuenta en la ciudad del cliente no entra en el promedio: su costo lleva lo que cobra MRW o Zoom y su
        // carrera fue en la ciudad de donde salió. Contarla haría parecer más cara cada carrera de esa ciudad
        $rows = DB::table('order_financials')->whereBetween('created_date', [$from, $to])
            ->when(SchemaCheck::hasColumn('orders', 'courier_from_city_id'), fn ($q) => $q->whereNotExists(fn ($w) => $w->selectRaw('1')->from('orders as co')
                ->whereColumn('co.id', 'order_financials.order_id')->where('co.courier_shipment', true)->whereNotNull('co.courier_from_city_id')))
            ->groupBy('city_id')->selectRaw("city_id, SUM({$cost}) cost, SUM(delivery_trips - delivery_missing_trips) trips")->get();
        $cities = [];
        foreach ($rows as $r) {
            if ($r->city_id !== null && (int) $r->trips > 0) {
                $cities[(int) $r->city_id] = (float) $r->cost / (int) $r->trips;
            }
        }
        $trips = (int) $rows->sum('trips');

        return ['cities' => $cities, 'all' => $trips > 0 ? (float) $rows->sum('cost') / $trips : 0.0];
    }

    /** Los 28 días que terminan en $to (el panel). */
    public static function forPanel(string $to): array
    {
        return self::between(self::panelFrom($to), $to);
    }

    /** Lo mismo que forPanel, solo las carreras (tripsOnly). */
    public static function tripsOnlyForPanel(string $to): array
    {
        return self::tripsOnly(self::panelFrom($to), $to);
    }

    private static function panelFrom(string $to): string
    {
        return \Carbon\CarbonImmutable::parse($to)->subDays(self::PANEL_DAYS - 1)->toDateString();
    }

    /** Lo que se le suma a un pedido por sus carreras sin costo: cada una, el promedio de su ciudad (o el de todas). */
    public static function fill(int $missingTrips, ?int $cityId, array $average): float
    {
        if ($missingTrips <= 0) {
            return 0.0;
        }

        return $missingTrips * ($cityId !== null && isset($average['cities'][$cityId]) ? $average['cities'][$cityId] : $average['all']);
    }
}
