<?php

namespace App\Services\Agencies;

use App\Constants\OrderStatus;
use App\Models\AgencyClosureRow;
use App\Models\AgencyTrip;
use App\Models\AgencyWeeklyClosure;
use App\Models\Earning;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\Status;
use App\Models\User;
use App\Services\Delivery\Closures\ClosureCosts;
use App\Services\Delivery\Closures\ClosureReview;
use App\Support\DbRetry;
use App\Support\SchemaCheck;
use DomainException;
use Illuminate\Support\Collection;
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
 *  - Las encomiendas que una agencia saca el mismo día a una misma empresa son una sola carrera, repartida entre ellas (CourierRuns).
 */
class AgencyTrips
{
    /** La agencia está contestando «Sí, se entregó» en el inventario completo (Inventory\DeliveredQuestions::quietly). */
    public static bool $answering = false;

    public function __construct(private CourierRuns $runs)
    {
    }

    private const BEFORE_ROUTE = [OrderStatus::ASIGNAR_A_AGENCIA, OrderStatus::ASIGNADO_A_REPARTIDOR, OrderStatus::ASIGNAR_REPARTIDOR];
    private const FROZEN = [AgencyWeeklyClosure::READY, AgencyWeeklyClosure::PAID];
    private const FROZEN_MESSAGE = 'El cierre de esa semana ya está aprobado: esta carrera ya no se cambia.';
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
                return $this->void($open, Auth::id(), "La orden volvió a \"{$to}\" sin haber salido", true);
            } catch (DomainException) {
                // Con el cierre que la paga ya aprobado, el dinero no se mueve: queda como «No salió»
                $this->activity($open, "La orden volvió a \"{$to}\" sin haber salido. El cierre de esa semana ya está aprobado: la carrera queda como «No salió» y su pago no cambia.");

                return $this->close($open, 'no_salio', $toId);
            }
        }
        // «Sí, se entregó» cuenta lo que ya pasó: la carrera de esa salida ya está anotada. Solo si no hay ninguna, se anota una
        if (self::$answering && $to === OrderStatus::ENTREGADO) {
            $has = AgencyTrip::where('order_id', $order->id)->whereNull('voided_at')->where(fn ($q) => $q->whereNull('result')->orWhere('result', '<>', 'no_salio'))->exists();
            $trip = $has ? null : $this->open($order);

            return $trip ? $this->close($trip, self::RESULTS[$to], $toId) : null;
        }
        if ($from === OrderStatus::NOVEDAD_SOLUCIONADA && in_array($to, [OrderStatus::ENTREGADO, OrderStatus::NOVEDADES], true)) {
            $trip = $this->open($order);

            return $trip ? $this->close($trip, self::RESULTS[$to] ?? 'otro', $toId) : null;
        }

        return null;
    }

    /**
     * Anula una carrera (error de estado o carrera que no se hizo): deja de pagarse, pero queda a la vista. Si la agencia ya la cobró en
     * un cierre por revisar, su fila vuelve a revisión con $0. Repetirlo (dos personas a la vez) no hace nada.
     *
     * @param bool $neverLeft el pedido volvió sin haber salido: un domicilio que la agencia no cobró se anula aunque su semana esté aprobada
     * @throws DomainException si el cierre que la paga ya está aprobado
     */
    public function void(AgencyTrip $trip, ?int $userId, string $reason, bool $neverLeft = false): AgencyTrip
    {
        $closureIds = $this->closuresOf($trip);
        $done = DB::transaction(function () use ($trip, $userId, $reason, $neverLeft, $closureIds) {
            // Primero se apartan los cierres: quien los esté aprobando termina antes, y aquí ya se ve
            $closures = $this->lockClosures($trip, $closureIds);
            if ($trip->voided_at !== null) {
                return false;
            }
            $frozen = $trip->courier_run !== null ? !$this->runs->lockWeek((int) $trip->agency_id, $trip->trip_date->toDateString())
                : $closures->whereIn('id', $this->closuresOf($trip, !$neverLeft))->contains(fn (AgencyWeeklyClosure $c) => in_array($c->status, self::FROZEN, true));
            if ($frozen) {
                throw new DomainException(self::FROZEN_MESSAGE);
            }
            $earningId = $trip->earning_id;
            $trip->update(['voided_at' => now(), 'voided_by' => $userId, 'void_reason' => $reason, 'earning_id' => null]);
            if ($earningId) {
                Earning::whereKey($earningId)->delete();
            }
            // Una encomienda con otras vivas en su viaje: el viaje cuesta lo mismo y su fila no cambia
            $this->compareAgain($closures, $trip, $this->runs->dead([(int) $trip->id])->isNotEmpty());

            return true;
        });
        if (!$done) {
            return $trip;
        }
        $this->activity($trip, "Carrera anulada ({$reason}). " . match (true) {
            $this->toReview($trip) => 'La agencia ya la cobró: en el cierre de esa semana se decide si se paga.',
            $trip->courier_run !== null => 'Su parte pasa a las demás encomiendas de ese viaje. Si iba sola, esa carrera ya no se paga.',
            default => 'Ya no se le paga a la agencia.',
        });
        if ($trip->courier_run !== null) {
            $this->runs->request((int) $trip->agency_id, $trip->trip_date->toDateString());
        }

        return $trip;
    }

    /** La carrera se anuló, la agencia ya la había cobrado y su fila espera una decisión en el cierre. */
    public function toReview(AgencyTrip $trip): bool
    {
        return SchemaCheck::hasTable('agency_closure_rows') && $this->runs->dead([(int) $trip->id])->isNotEmpty()
            // en un viaje de encomiendas, la fila puede estar a nombre de otro de sus pedidos
            && AgencyClosureRow::whereIn('matched_trip_id', $this->runs->members([(int) $trip->id])->keys()->push((int) $trip->id))->where('is_current', true)->whereHas('discrepancy', fn ($q) => $q->where('status', 'open'))->exists();
    }

    /**
     * Una carrera anulada vuelve (se deshizo el cobro de la venta no reportada): se paga otra vez, y su fila del cierre por revisar se
     * compara de nuevo. False = no volvió: no estaba anulada, o iba en un viaje de encomiendas de un cierre ya aprobado (lo llevan las demás).
     */
    public function revive(AgencyTrip $trip): bool
    {
        // Lo llama quien deshace un cobro (AgencyCharges::cancel), que lo intenta otra vez entero si el cierre cambió en ese instante
        $closureIds = $this->closuresOf($trip);
        $work = function () use ($trip, $closureIds) {
            $closures = $this->lockClosures($trip, $closureIds);
            $date = $trip->trip_date->toDateString();
            if ($trip->voided_at === null || ($trip->courier_run !== null && !$this->runs->lockWeek((int) $trip->agency_id, $date))) {
                return false;
            }
            $wasDead = $this->runs->dead([(int) $trip->id])->isNotEmpty();
            $earning = Earning::create(['order_id' => $trip->order_id, 'user_id' => $trip->agency_id, 'role_type' => 'agencia',
                'amount_usd' => (float) $trip->price_usd, 'currency' => 'USD', 'rate' => 1, 'earning_date' => $trip->trip_date]);
            $trip->update(['voided_at' => null, 'voided_by' => null, 'void_reason' => null, 'earning_id' => $earning->id]
                + ($trip->courier_run !== null ? ['courier_run_usd' => $this->runs->price((int) $trip->agency_id, $date, (float) $trip->courier_run_usd, (int) $trip->courier_run)] : []));
            $this->compareAgain($closures, $trip, $wasDead);

            return true;
        };
        // Dentro de la transacción de quien deshace, sin abrir otra: en MariaDB, un choque (1020) adentro saldría como otro error y no se repetiría
        $done = DB::transactionLevel() > 0 ? $work() : DB::transaction($work);
        if ($done && $trip->courier_run !== null) {
            $this->runs->request((int) $trip->agency_id, $trip->trip_date->toDateString());
        }

        return $done;
    }

    /**
     * De estas carreras, las que ya no se anulan porque el cierre que las paga está aprobado o pagado (el de su semana, o el de otra donde
     * la agencia la cobró): su id => el porqué. Pocas consultas, para las listas.
     *
     * @param iterable<AgencyTrip> $trips
     * @return array<int, string>
     */
    public function blocked(iterable $trips): array
    {
        $trips = collect($trips)->whereNull('voided_at');
        if ($trips->isEmpty() || !SchemaCheck::hasTable('agency_weekly_closures')) {
            return [];
        }
        $weeks = DB::table('agency_weekly_closures')->whereIn('agency_id', $trips->pluck('agency_id')->unique())->whereIn('status', self::FROZEN)
            ->where('period_end', '>=', $trips->min(fn (AgencyTrip $t) => $t->trip_date->toDateString()))->get(['agency_id', 'period_start', 'period_end']);
        $charged = !SchemaCheck::hasTable('agency_closure_rows') ? collect() : ClosureCosts::rows()->whereIn('cr.matched_trip_id', $trips->pluck('id'))->pluck('cr.matched_trip_id')->flip();
        $runs = [];

        return $trips->filter(function (AgencyTrip $t) use ($weeks, $charged, &$runs) {
            $date = $t->trip_date->toDateString();

            return $charged->has($t->id)
                || $weeks->contains(fn ($w) => (int) $w->agency_id === (int) $t->agency_id && substr((string) $w->period_start, 0, 10) <= $date && substr((string) $w->period_end, 0, 10) >= $date)
                || ($t->courier_run !== null && ($runs["{$t->agency_id}|{$date}"] ??= $this->runs->frozen((int) $t->agency_id, $date)));
        })->mapWithKeys(fn (AgencyTrip $t) => [(int) $t->id => self::FROZEN_MESSAGE])->all();
    }

    /** Los cierres que tocan esas carreras, para apartarlos antes de leer nada más. @param iterable<AgencyTrip> $trips @return int[] */
    public function closuresOfAll(iterable $trips): array
    {
        return collect($trips)->flatMap(fn (AgencyTrip $t) => $this->closuresOf($t))->unique()->values()->all();
    }

    /**
     * Los cierres que tocan esa carrera: el de su semana ($week) y los que tienen una fila suya. Los de un viaje de encomiendas, los de todo
     * el viaje. @return int[]
     */
    private function closuresOf(AgencyTrip $trip, bool $week = true): array
    {
        if (!SchemaCheck::hasTable('agency_weekly_closures')) {
            return [];
        }
        $date = $trip->trip_date->toDateString();
        if ($trip->courier_run !== null) {
            return $this->runs->closuresOf((int) $trip->agency_id, $date);
        }

        $charged = !SchemaCheck::hasTable('agency_closure_rows') ? collect() : DB::table('agency_closure_rows')->where('is_current', true)
            ->whereIn('match_status', [AgencyClosureRow::MATCHED, AgencyClosureRow::MANUAL])->where('matched_trip_id', $trip->id)->pluck('closure_id');

        return $charged->merge(!$week ? [] : DB::table('agency_weekly_closures')->where('agency_id', $trip->agency_id)->where('period_start', '<=', "{$date} 23:59:59")
            ->where('period_end', '>=', $date)->pluck('id'))->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** Aparta esos cierres y después la carrera, que se vuelve a leer: puede haber cambiado mientras se esperaba. @return Collection<int, AgencyWeeklyClosure> */
    private function lockClosures(AgencyTrip $trip, array $closureIds): Collection
    {
        $closures = $closureIds === [] ? collect() : AgencyWeeklyClosure::whereIn('id', $closureIds)->orderBy('id')->lockForUpdate()->get();
        $trip->setRawAttributes(AgencyTrip::whereKey($trip->id)->lockForUpdate()->firstOrFail()->getAttributes(), true);
        if (array_diff($this->closuresOf($trip), $closures->pluck('id')->all()) !== []) {
            throw new DomainException('El cierre de esa semana cambió mientras tanto: intenta otra vez.');
        }

        return $closures;
    }

    /** La carrera se anuló o volvió: la cuenta de su semana y, si nadie más la carga ($rows), sus filas. Del cierre más viejo al más nuevo. */
    private function compareAgain(Collection $closures, AgencyTrip $trip, bool $rows): void
    {
        $date = $trip->trip_date->toDateString();
        $tripIds = $trip->courier_run !== null ? $this->runs->members([(int) $trip->id])->keys()->all() : [(int) $trip->id];
        $closures = $closures->sortBy('period_start')->values();
        foreach ($closures as $i => $closure) {
            if ($closure->status !== AgencyWeeklyClosure::PAID && $closure->period_start->toDateString() <= $date && $closure->period_end->toDateString() >= $date) {
                CourierRuns::recount($closure);
            }
            if ($rows && SchemaCheck::hasTable('agency_closure_rows')) {
                app(ClosureReview::class)->recompare($closure, $tripIds, $closures->slice($i + 1)->pluck('id')->all());
            }
        }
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
            $this->activity($trip, (!empty($run['courier_company']) ? 'Va en el viaje ' . (!empty($run['courier_extra']) ? 'extra ' : '') . "a {$run['courier_company']}" : 'Va en la carrera de encomiendas')
                . " de {$agency->names} de hoy: " . CourierRuns::money($price) . ' en total, en partes iguales.');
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
