<?php

namespace App\Services\Agencies;

use App\Constants\OrderStatus;
use App\Models\AgencyTrip;
use App\Models\Earning;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\Status;
use App\Models\User;
use App\Support\DbRetry;
use DomainException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Carreras de las agencias (tarea 5, Fran §4-6): se paga cada intento de entrega, con la tarifa de la
 * agencia, y cuenta en la semana en que se hizo.
 *  - Pasar a "En ruta" abre una carrera. El siguiente resultado (Entregado, Novedades, Rechazado,
 *    Cancelado…) la cierra. Si la orden vuelve a un estado previo sin haber salido, se anula.
 *  - De "Novedad Solucionada" la agencia va otra vez y marca Entregado o Novedades sin pasar por
 *    "En ruta": eso también es una carrera (re-entrega), que se abre y se cierra a la vez.
 *  - Un cambio (entregar la pieza buena y retirar la defectuosa) es una sola carrera, de tipo cambio.
 * Cada carrera tiene su ganancia (earnings, role_type agencia) con la fecha de la carrera.
 *  - Las encomiendas que una agencia saca el mismo día son una sola carrera, repartida entre ellas (CourierRuns).
 */
class AgencyTrips
{
    public function __construct(private CourierRuns $runs)
    {
    }

    private const BEFORE_ROUTE = [OrderStatus::ASIGNAR_A_AGENCIA, OrderStatus::ASIGNADO_A_REPARTIDOR, OrderStatus::ASIGNAR_REPARTIDOR];
    private const RESULTS = [
        OrderStatus::ENTREGADO => 'entregado',
        OrderStatus::NOVEDADES => 'novedad',
        OrderStatus::RECHAZADO => 'rechazado',
        OrderStatus::CANCELADO => 'cancelado',
    ];

    public function onStatusChange(Order $order, ?int $fromId, int $toId): ?AgencyTrip
    {
        $names = Status::whereIn('id', array_filter([$fromId, $toId]))->pluck('description', 'id');
        $from = $fromId ? ($names[$fromId] ?? null) : null;
        $to = $names[$toId] ?? null;

        $open = AgencyTrip::where('order_id', $order->id)->whereNull('closed_at')->whereNull('voided_at')->latest('id')->first();

        if ($to === OrderStatus::EN_RUTA) {
            return $open ?? $this->open($order);
        }
        if ($open) {
            if (!in_array($to, self::BEFORE_ROUTE, true)) {
                return $this->close($open, self::RESULTS[$to] ?? 'otro', $toId);
            }
            try {
                return $this->void($open, Auth::id(), "La orden volvió a \"{$to}\" sin haber salido");
            } catch (DomainException) {
                // Con el cierre de su viaje ya aprobado, el dinero no se mueve: queda como «No salió»
                $this->activity($open, "La orden volvió a \"{$to}\" sin haber salido. El cierre de esa semana ya está aprobado: la carrera queda como «No salió» y su pago no cambia.");

                return $this->close($open, 'no_salio', $toId);
            }
        }
        if ($from === OrderStatus::NOVEDAD_SOLUCIONADA && in_array($to, [OrderStatus::ENTREGADO, OrderStatus::NOVEDADES], true)) {
            $trip = $this->open($order);

            return $trip ? $this->close($trip, self::RESULTS[$to] ?? 'otro', $toId) : null;
        }

        return null;
    }

    /**
     * Anula una carrera (error de estado o carrera que no se hizo): deja de pagarse, pero queda a la vista.
     *
     * @throws DomainException si va en un viaje de encomiendas y su cierre ya está aprobado
     */
    public function void(AgencyTrip $trip, ?int $userId, string $reason): AgencyTrip
    {
        DB::transaction(function () use ($trip, $userId, $reason) {
            // Primero se aparta el cierre: quien lo esté aprobando termina antes, y aquí ya se ve
            if ($trip->courier_run !== null && !$this->runs->lockWeek((int) $trip->agency_id, $trip->trip_date->toDateString())) {
                throw new DomainException('El cierre de esa semana ya está aprobado: esta carrera ya no se cambia.');
            }
            $earningId = $trip->earning_id;
            $trip->update(['voided_at' => now(), 'voided_by' => $userId, 'void_reason' => $reason, 'earning_id' => null]);
            if ($earningId) {
                Earning::whereKey($earningId)->delete();
            }
        });
        $this->activity($trip, "Carrera anulada ({$reason}). " . ($trip->courier_run !== null
            ? 'Su parte pasa a las demás encomiendas de ese viaje. Si iba sola, esa carrera ya no se paga.' : 'Ya no se le paga a la agencia.'));
        if ($trip->courier_run !== null) {
            $this->runs->request((int) $trip->agency_id, $trip->trip_date->toDateString());
        }

        return $trip;
    }

    /** Tarifa de la agencia; si no tiene, la de la ciudad de la orden. */
    public function price(Order $order, User $agency): float
    {
        return (float) $agency->delivery_cost > 0 ? (float) $agency->delivery_cost : (float) ($order->delivery_cost ?? 0);
    }

    private function open(Order $order): ?AgencyTrip
    {
        $agency = $order->agency_id ? User::find($order->agency_id) : null;
        if (!$agency) {
            return null;
        }

        // Si ya se le pagó un intento de esta orden (también las ganancias de antes de este registro), es re-entrega
        // (la que quedó «No salió» conserva su pago, pero no fue un intento)
        $hadAttempt = Earning::where('order_id', $order->id)->where('role_type', 'agencia')->where('user_id', $agency->id)
            ->whereNotIn('id', AgencyTrip::where('order_id', $order->id)->where('result', 'no_salio')->whereNotNull('earning_id')->select('earning_id'))->exists();
        $type = $order->is_exchange ? 'cambio' : ($hadAttempt ? 'reentrega' : 'normal');
        $price = round($this->price($order, $agency), 2);
        // Módulo 3, §18: la carrera usa la ruta activa al salir (almacén → la dirección de ese momento)
        $routeId = $this->routeFor($order);
        $date = now()->toDateString();
        // Una encomienda entra al viaje del día; hasta el reparto (la cola, enseguida) lleva el precio entero
        $run = $this->runFor($order, $agency, $date, $price);
        $price = $run['courier_run_usd'] ?? $price;

        $trip = DB::transaction(function () use ($order, $agency, $type, $price, $routeId, $date, $run) {
            $earning = Earning::create([
                'order_id' => $order->id,
                'user_id' => $agency->id,
                'role_type' => 'agencia',
                'amount_usd' => $price,
                'currency' => 'USD',
                'rate' => 1,
                'earning_date' => $date,
            ]);

            return AgencyTrip::create([
                'order_id' => $order->id,
                'agency_id' => $agency->id,
                'delivery_route_id' => $routeId,
                'deliverer_id' => $order->deliverer_id,
                'type' => $type,
                'price_usd' => $price,
                'trip_date' => $date,
                'started_at' => now(),
                'earning_id' => $earning->id,
            ] + $run + ($order->rider_name !== null ? ['rider_name' => $order->rider_name] : []) // .224: el motorizado de esa salida
              + ($order->agency_rider_id !== null ? ['agency_rider_id' => $order->agency_rider_id] : [])); // S6: el de la lista «Mis motorizados»
        });
        if ($run) {
            $this->activity($trip, "Va en la carrera de encomiendas de {$agency->names} de hoy: " . CourierRuns::money($price) . ' en total, en partes iguales.');
            $this->runs->request((int) $agency->id, $date);
        } else {
            $this->activity($trip, 'Carrera de ' . strtolower(AgencyTrip::TYPES[$type]) . " para {$agency->names}: $" . number_format($price, 2) . '.');
        }

        return $trip;
    }

    /** El viaje de encomiendas en el que entra. Si falla, la carrera se abre como una normal. */
    private function runFor(Order $order, User $agency, string $date, float $normal): array
    {
        try {
            return $this->runs->entering($order, (int) $agency->id, $date, $normal);
        } catch (\Throwable $e) {
            report($e);
            return [];
        }
    }

    /** La ruta activa de la orden (se crea si todavía no existe). Si falla, la carrera se abre igual. */
    private function routeFor(Order $order): ?int
    {
        try {
            return app(\App\Services\Delivery\DeliveryRoutes::class)->refresh($order, 'carrera')?->id;
        } catch (\Throwable $e) {
            if (DbRetry::undidTransaction($e)) {
                throw $e;
            }
            report($e);
            return null;
        }
    }

    private function close(AgencyTrip $trip, string $result, int $toId): AgencyTrip
    {
        $trip->update([
            'result' => $result,
            'result_status_id' => $toId,
            'closed_at' => now(),
        ]);

        return $trip;
    }

    private function activity(AgencyTrip $trip, string $description): void
    {
        try {
            OrderActivityLog::create([
                'order_id' => $trip->order_id,
                'user_id' => Auth::id(),
                'action' => 'agency_trip',
                'description' => $description,
                'properties' => ['trip_id' => $trip->id],
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
