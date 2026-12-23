<?php

namespace App\Services\Delivery;

use App\Jobs\ResolveOrderLocation;
use App\Models\AgencyTrip;
use App\Models\Order;
use App\Models\OrderDeliveryRoute;
use App\Models\Status;
use App\Support\DbRetry;
use Illuminate\Support\Collection;

/**
 * Los pedidos que se quedaron sin la ruta de su agencia (pregunta 124, 23/12/2026): cada hora se les crea, y su carrera la toma.
 * Sin ruta no se sabe cuánto debía costar la carrera, y el cierre dice «Sin cálculo interno».
 *  - Solo lo que falta: el pedido que ya tiene la ruta activa de su agencia no se recalcula (a diferencia de `delivery:backfill`).
 *  - La ruta nueva usa el tarifario del día de la carrera, no el de hoy.
 *  - Con 10 minutos de espera, para no meterse con lo que se está guardando, y de los últimos 14 días.
 */
class MissingRoutes
{
    public const WAIT_MINUTES = 10;

    public const DAYS = 14;

    /** Los que se arreglan en cada vuelta; el resto, en la hora siguiente. */
    public const MAX_PER_RUN = 300;

    public function __construct(private DeliveryRoutes $routes)
    {
    }

    /** @return array{routes: int, trips: int} */
    public function repair(): array
    {
        $made = ['routes' => 0, 'trips' => 0];
        foreach ($this->pending() as $id) {
            try {
                $done = $this->repairOne((int) $id);
                $made['routes'] += $done['routes'];
                $made['trips'] += $done['trips'];
            } catch (\Throwable $e) {
                report($e); // uno que falle no frena a los demás; se vuelve a intentar en una hora
            }
        }

        return $made;
    }

    /** Los pedidos a los que les falta la ruta de su agencia, o que tienen una carrera viva de esa agencia sin ruta. */
    public function pending(): Collection
    {
        $stage = Status::whereIn('description', DeliveryRoutes::AGENCY_STAGE)->pluck('id');
        $noRoute = fn ($r) => $r->where('is_active', true)->whereColumn('order_delivery_routes.agency_id', 'orders.agency_id');
        $looseTrip = fn ($t) => $t->whereNull('voided_at')->whereNull('delivery_route_id')->whereColumn('agency_trips.agency_id', 'orders.agency_id');

        return Order::whereNotNull('agency_id')
            ->whereBetween('updated_at', [now()->subDays(self::DAYS), now()->subMinutes(self::WAIT_MINUTES)])
            ->where(fn ($q) => $q->where(fn ($o) => $o->whereIn('status_id', $stage)->whereDoesntHave('deliveryRoutes', $noRoute))
                ->orWhereHas('agencyTrips', $looseTrip))
            ->orderBy('id')->limit(self::MAX_PER_RUN)->pluck('id');
    }

    /** @return array{routes: int, trips: int} */
    private function repairOne(int $orderId): array
    {
        $order = Order::find($orderId);
        if (!$order?->agency_id) {
            return ['routes' => 0, 'trips' => 0];
        }
        $trips = AgencyTrip::where('order_id', $order->id)->where('agency_id', $order->agency_id)->whereNull('voided_at')->orderBy('id')->get();
        $loose = $trips->whereNull('delivery_route_id');
        $route = OrderDeliveryRoute::where('order_id', $order->id)->where('agency_id', $order->agency_id)->where('is_active', true)->latest('id')->first();
        $created = false;
        if (!$route) {
            $day = ($loose->first() ?? $trips->first())?->trip_date?->toDateString();
            $route = $this->routes->refresh($order, 'faltaba', null, $day);
            $created = $route !== null;
            // Si el mismo choque se llevó la lectura de su ubicación, se lee ahora: la cola completa después esta misma ruta
            if ($created && $order->location_status === null && trim((string) $order->location) !== '') {
                ResolveOrderLocation::dispatch($order->id);
            }
        }
        $linked = 0;
        foreach ($route ? $loose : [] as $trip) {
            DbRetry::onConflict(fn () => $trip->update(['delivery_route_id' => $route->id])); // por el modelo: su costo se vuelve a calcular
            $linked++;
        }

        return ['routes' => $created ? 1 : 0, 'trips' => $linked];
    }
}
