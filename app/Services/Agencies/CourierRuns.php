<?php

namespace App\Services\Agencies;

use App\Jobs\SyncCourierRuns;
use App\Models\AgencyClosureRow;
use App\Models\AgencyTrip;
use App\Models\AgencyWeeklyClosure;
use App\Models\DeliveryAuditLog;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\User;
use App\Services\Delivery\Closures\ClosureCosts;
use App\Services\Delivery\Closures\ClosureReview;
use App\Services\Finance\OrderEconomics;
use App\Services\Storefront\StorefrontCatalog;
use App\Support\SchemaCheck;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * La carrera conjunta de las encomiendas (dueño, 22/12/2026; FICHA-COSTOS-ENCOMIENDAS, paso 2): las que una misma agencia saca el
 * mismo día son UNA carrera, con un precio, repartido en partes iguales entre sus pedidos.
 * - El viaje es agencia + día + número (agency_trips.courier_run). Sigue habiendo una fila por pedido y salida: su price_usd y su
 *   ganancia son su parte, y courier_run_usd es el precio del viaje entero.
 * - El pedido entra al viaje al abrir su carrera (AgencyTrips::open) y el reparto va después, por la cola: nada frena el despacho.
 * - Si de verdad salió en otro viaje, el Admin la separa (move): ese viaje es otra carrera, con el número que sigue.
 * - Con el cierre de esa semana aprobado o pagado (o el de otra semana, si allí se cobró el viaje) no entra, no sale y no se reparte
 *   nada.
 * - Lo de antes no tiene viaje (courier_run null) y sigue como siempre.
 * - Desde los dos viajes (dueño, 30/12/2026: «uno que va a MRW y uno que va a Zoom»; Agencies\CourierTrips), cada empresa es su propia
 *   carrera (courier_company), y el viaje extra que permite el Admin, otra (courier_extra). Sin empresa (lo de antes, o un pedido que el
 *   Admin sacó sin elegirla), una sola para todas las que no la tienen.
 * Orden de los candados, en todo el sistema: el cierre, las carreras por id, las ganancias.
 */
class CourierRuns
{
    private const FROZEN = [AgencyWeeklyClosure::READY, AgencyWeeklyClosure::PAID];

    /** El viaje extra que está saliendo ahora (CourierTrips::leave); 0 = el del día. */
    public static int $extra = 0;

    /** Si las columnas ya existen (el código puede llegar antes que su migración). */
    public static function ready(): bool
    {
        return SchemaCheck::hasColumn('agency_trips', 'courier_run');
    }

    /** $total entre $n, al centavo: los primeros llevan el centavo que sobra. */
    public static function splitCents(float $total, int $n): array
    {
        $cents = (int) round(abs($total) * 100);
        $sign = $total < 0 ? -1 : 1;
        $base = intdiv($cents, $n);
        $extra = $cents % $n;

        return array_map(fn ($i) => $sign * ($base + ($i < $extra ? 1 : 0)) / 100, range(0, $n - 1));
    }

    /** «$3,00», para los textos. */
    public static function money(float $usd): string
    {
        return '$' . number_format($usd, 2, ',', '.');
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Entrar, repartir y salir

    /** El ajuste «Precio de la carrera de encomiendas (USD)»; null = la tarifa normal de la agencia. */
    public function priceNow(): ?float
    {
        return StorefrontCatalog::settings()['courier_trip_usd'];
    }

    /** Si cada empresa es su propia carrera: los dos viajes prendidos y las columnas puestas. */
    private static function byCompany(): bool
    {
        return CourierTrips::on();
    }

    /**
     * El viaje de esa empresa ese día: el que ya está abierto (el de número más bajo) o uno nuevo. Con los dos viajes apagados, el 1.
     *
     * @return array{run: int, price: ?float, columns: array<string, mixed>} price null = nadie ha salido en él
     */
    private function runOf(int $agencyId, string $date, ?string $company): array
    {
        if (!self::byCompany()) {
            return ['run' => 1, 'price' => $this->live($agencyId, $date)->where('courier_run', 1)->orderBy('id')->value('courier_run_usd'), 'columns' => []];
        }
        $columns = ['courier_company' => $company ?: null, 'courier_extra' => self::$extra];
        $open = $this->live($agencyId, $date)->where($columns)->orderBy('courier_run')->orderBy('id')->first(['courier_run', 'courier_run_usd']);
        // también las anuladas: su número no se repite
        $run = $open->courier_run ?? (int) DB::table('agency_trips')->where('agency_id', $agencyId)->whereBetween('trip_date', self::day($date))->max('courier_run') + 1;

        return ['run' => (int) $run, 'price' => $open->courier_run_usd ?? null, 'columns' => $columns];
    }

    /** Lo que costaría un viaje: el que ya está abierto conserva su precio; si no, el ajuste o la tarifa normal. */
    private function cost(mixed $open, float $normal): float
    {
        return round((float) ($open ?? $this->priceNow() ?? $normal), 2);
    }

    /** Lo que vale hoy el viaje de una carrera que vuelve: el de los que siguen en él o, si no queda nadie, el ajuste o lo que valía. */
    public function price(int $agencyId, string $date, float $was, int $run): float
    {
        return $this->cost($this->live($agencyId, $date)->where('courier_run', $run)->orderBy('id')->value('courier_run_usd'), $was);
    }

    /** Las columnas con las que nace la carrera de una encomienda; [] = una carrera normal. */
    public function entering(Order $order, int $agencyId, string $date, float $normal): array
    {
        // de la base: el pedido en memoria puede estar viejo
        $row = self::ready() ? DB::table('orders')->where('id', $order->id)->first(['courier_shipment', 'courier_company']) : null;
        if (!$row?->courier_shipment || $this->frozen($agencyId, $date)) {
            return [];
        }
        $to = $this->runOf($agencyId, $date, $row->courier_company);
        $price = $this->cost($to['price'], $normal);

        return $price > 0 ? ['courier_run' => $to['run'], 'courier_run_usd' => $price] + $to['columns'] : [];
    }

    /** Si el viaje de ese día ya no se mueve: el cierre que cubre ese día, o el de otra semana donde se cobró, está aprobado o pagado.
     * $tripId: también esa carrera, aunque todavía no vaya en un viaje. */
    public function frozen(int $agencyId, string $date, ?int $tripId = null): bool
    {
        return in_array($this->closure($agencyId, $date)?->status, self::FROZEN, true) || $this->chargedIn($agencyId, $date, $tripId) !== [];
    }

    /** Las carreras con viaje de ese día (también las anuladas) que tienen fila en un cierre aprobado o pagado, de cualquier semana. */
    private function chargedIn(int $agencyId, string $date, ?int $tripId = null): array
    {
        if (!self::ready() || !SchemaCheck::hasTable('agency_closure_rows')) {
            return [];
        }

        return DB::table('agency_trips as t')->join('agency_closure_rows as cr', 'cr.matched_trip_id', '=', 't.id')->join('agency_weekly_closures as c', 'c.id', '=', 'cr.closure_id')
            ->where('t.agency_id', $agencyId)->whereBetween('t.trip_date', self::day($date))
            ->where(fn ($q) => $q->whereNotNull('t.courier_run')->when($tripId, fn ($w) => $w->orWhere('t.id', $tripId)))
            ->where('cr.is_current', true)->whereIn('cr.match_status', [AgencyClosureRow::MATCHED, AgencyClosureRow::MANUAL])
            ->whereIn('c.status', self::FROZEN)->pluck('t.id')->all();
    }

    /** Pide el reparto de ese día (por la cola, al confirmar). Nunca lanza: si falla, lo hace el repaso. */
    public function request(int $agencyId, string $date): void
    {
        $dispatch = function () use ($agencyId, $date) {
            try {
                SyncCourierRuns::dispatch($agencyId, $date);
            } catch (\Throwable $e) {
                report($e);
            }
        };
        try {
            DB::afterCommit($dispatch);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Reparte los viajes de esa agencia ese día. Se puede repetir: solo escribe lo que cambió. */
    public function sync(int $agencyId, string $date): void
    {
        if (!self::ready()) {
            return;
        }
        $changed = Cache::lock("courier-run:{$agencyId}:{$date}", 60)
            ->block(10, fn () => DB::transaction(fn () => $this->share($agencyId, $date), 3));
        OrderEconomics::markStale($changed);
    }

    /** Los repasos: los días con viaje desde esa fecha (hasta $to y de esa agencia, si se dicen). Un día que falla no frena a los demás. */
    public function syncDays(string $from, ?string $to = null, ?int $agencyId = null): void
    {
        if (!self::ready()) {
            return;
        }
        $days = DB::table('agency_trips')->whereNotNull('courier_run')->whereNull('voided_at')->where('trip_date', '>=', $from)
            ->when($to, fn ($q) => $q->where('trip_date', '<=', "{$to} 23:59:59"))->when($agencyId, fn ($q) => $q->where('agency_id', $agencyId))
            ->distinct()->get(['agency_id', 'trip_date']);
        foreach ($days as $d) {
            try {
                $this->sync((int) $d->agency_id, substr((string) $d->trip_date, 0, 10));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /** Antes de comparar o aprobar un cierre: que sus viajes estén repartidos. Nunca lanza. */
    public function syncWeek(AgencyWeeklyClosure $closure): void
    {
        rescue(fn () => $this->syncDays($closure->period_start->toDateString(), $closure->period_end->toDateString(), (int) $closure->agency_id));
    }

    /**
     * Cambió la casilla «encomienda» del pedido: solo cuenta para lo que salió hoy. Lo de otros días queda como era al salir.
     */
    public function onMark(Order $order): void
    {
        if (!self::ready()) {
            return;
        }
        $date = now()->toDateString();
        $courier = (bool) $order->courier_shipment;
        $agencies = AgencyTrip::where('order_id', $order->id)->whereNull('voided_at')->whereBetween('trip_date', self::day($date))->pluck('agency_id')->unique();
        foreach ($agencies as $agencyId) {
            $changed = DB::transaction(function () use ($order, $agencyId, $date, $courier) {
                $agency = User::find($agencyId);
                if (!$agency || !$this->lockWeek((int) $agencyId, $date)) {
                    return false;
                }
                $normal = round(app(AgencyTrips::class)->price($order, $agency), 2);
                $to = $courier ? $this->runOf((int) $agencyId, $date, $order->courier_company) : null;
                $price = $to ? $this->cost($to['price'], $normal) : 0.0;
                $ids = AgencyTrip::where('order_id', $order->id)->where('agency_id', $agencyId)->whereNull('voided_at')->whereBetween('trip_date', self::day($date))
                    ->when($courier, fn ($q) => $q->whereNull('courier_run'), fn ($q) => $q->whereNotNull('courier_run'))->orderBy('id')->pluck('id');
                $trips = $courier && $price <= 0 ? collect() : DB::table('agency_trips')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id', 'earning_id', 'voided_at']);
                foreach ($trips->whereNull('voided_at') as $t) {
                    $courier ? DB::table('agency_trips')->where('id', $t->id)->update(['courier_run' => $to['run'], 'courier_run_usd' => $price] + $to['columns']) : $this->takeOut($t, $normal);
                }

                return $trips->isNotEmpty();
            });
            if ($changed) {
                OrderEconomics::markStale((int) $order->id);
                $this->request((int) $agencyId, $date);
            }
        }
    }

    /**
     * «Salió en otro viaje» (solo el Admin): la carrera pasa a otro viaje de esa agencia ese día ($run) o a uno nuevo, ella sola (null).
     * Reparte los dos viajes y compara otra vez sus filas en los cierres pendientes de revisión. Nunca aprueba un cierre: si se queda sin
     * casos, sigue pendiente hasta que el Admin lo apruebe, y mientras tanto se puede devolver.
     *
     * @return string[] las semanas de los cierres que ya no tienen casos y esperan su aprobación
     * @throws DomainException con el porqué, si no se puede
     */
    public function move(AgencyTrip $trip, ?int $run, int $userId): array
    {
        if (!self::ready()) {
            throw new DomainException('Todavía no se puede: falta actualizar la base de datos.');
        }
        $agencyId = (int) $trip->agency_id;
        $date = $trip->trip_date->toDateString();
        // Los cierres se buscan antes y se bloquean primero: así, lo que se lee después ya trae lo último
        $closureIds = $this->closuresOf($agencyId, $date);
        [$orders, $weeks] = Cache::lock("courier-run:{$agencyId}:{$date}", 60)
            ->block(10, fn () => DB::transaction(fn () => $this->moveNow((int) $trip->id, $agencyId, $date, $run, $userId, $closureIds), 3));
        OrderEconomics::markStale($orders);

        return $weeks;
    }

    /** @return array{0: int[], 1: string[]} los pedidos a los que les cambió algo, y las semanas de los cierres sin casos por aprobar */
    private function moveNow(int $tripId, int $agencyId, string $date, ?int $run, int $userId, array $closureIds): array
    {
        AgencyWeeklyClosure::whereIn('id', $closureIds)->orderBy('id')->lockForUpdate()->get(['id']);
        $free = $this->lockWeek($agencyId, $date, $tripId);
        if (array_diff($this->closuresOf($agencyId, $date), $closureIds) !== []) {
            throw new DomainException('El cierre de esa semana cambió mientras tanto: intenta otra vez.');
        }
        $trips = DB::table('agency_trips')->whereIn('id', [...$this->live($agencyId, $date)->pluck('id'), $tripId])->orderBy('id')->lockForUpdate()
            ->get()->whereNull('voided_at');
        $me = $trips->firstWhere('id', $tripId) ?? throw new DomainException('Esa carrera está anulada.');
        if (!$free) {
            throw new DomainException('El cierre de esa semana ya está aprobado: esta carrera ya no se cambia.');
        }
        $order = Order::findOrFail($me->order_id);
        if ($me->courier_run === null && !$order->courier_shipment) {
            throw new DomainException('Ese pedido no es una encomienda.');
        }

        $from = $me->courier_run === null ? null : (int) $me->courier_run;
        $all = DB::table('agency_trips')->where('agency_id', $agencyId)->whereBetween('trip_date', self::day($date)); // también las anuladas
        if ($run === null) {
            $origin = $from === null ? collect() : $trips->where('courier_run', $from);
            if ($origin->count() === 1) {
                throw new DomainException('Ya va sola.');
            }
            $to = max(1, (int) (clone $all)->max('courier_run')) + 1;
            $company = $me->courier_run === null ? $order->courier_company : ($me->courier_company ?? null);
            $extra = (int) ($me->courier_extra ?? 0);
            $price = $from !== null ? (float) $origin->first()->courier_run_usd : (float) ($this->priceNow() ?? app(AgencyTrips::class)->price($order, User::findOrFail($agencyId)));
        } else {
            $target = $trips->where('courier_run', $run);
            if ($run === $from) {
                throw new DomainException('Ya va en ese viaje.');
            }
            if ($target->isEmpty()) {
                throw new DomainException('Ese viaje ya no tiene pedidos: recarga la página.');
            }
            $to = $run;
            $price = (float) $target->first()->courier_run_usd;
            // va con ese motorizado: ahora es de ese viaje, aunque su paquete sea de la otra empresa
            $company = $target->first()->courier_company ?? null;
            $extra = (int) ($target->first()->courier_extra ?? 0);
        }
        if (round($price, 2) <= 0) {
            throw new DomainException('Esa agencia no tiene precio por carrera: ponlo primero en su ficha o en «Formulario de la tienda».');
        }

        $both = (clone $all)->where(fn ($q) => $q->where('id', $tripId)->orWhereIn('courier_run', array_filter([$from, $to])))->get(['id', 'order_id', 'courier_run']);
        $tripIds = $both->pluck('id')->all();
        $review = app(ClosureReview::class);
        $closures = AgencyWeeklyClosure::whereIn('id', $closureIds)->orderBy('period_start')->get();
        foreach ($closures as $closure) {
            if ($row = $review->resolvedRow($review->rowsOf($closure, $tripIds))) {
                throw new DomainException("Reabre primero el caso de la fila {$row->position} del cierre.");
            }
        }

        DB::table('agency_trips')->where('id', $tripId)->update(['courier_run' => $to, 'courier_run_usd' => round($price, 2)]
            + (CourierTrips::ready() ? ['courier_company' => $company, 'courier_extra' => $extra] : []));
        $mateIds = $trips->where('courier_run', $to)->pluck('order_id');
        if ($from === 1 && $trips->where('courier_run', 1)->count() === 1) {
            // El viaje 1 quedó vacío: el que sigue pasa a ser el 1. Si no, con los dos viajes apagados, la próxima abriría otra carrera, sola
            DB::table('agency_trips')->whereIn('id', $both->where('courier_run', $to)->pluck('id')->push($tripId))->update(['courier_run' => 1]);
            $to = 1;
        }
        // Reparte todos los viajes del día: también avisa por los pedidos de uno que no se movió
        $shared = $this->share($agencyId, $date);

        $mates = Order::whereIn('id', $mateIds)->where('id', '!=', $order->id)->orderBy('id')->pluck('name')->all();
        // Al confirmar: escribirlo pide el candado del pedido, y con las carreras bloqueadas podría chocar con quien le cambia el estado
        $log = [
            'order_id' => $order->id, 'user_id' => $userId, 'action' => 'agency_trip', 'properties' => ['trip_id' => $tripId],
            'description' => $run === null ? 'Salió en otro viaje: va sola en otra carrera de encomiendas de ' . self::money($price) . '.'
                : "Pasó al viaje {$to} de encomiendas de ese día" . ($mates ? ', con ' . implode(', ', $mates) : '') . ': ' . self::money($price) . ' en total, en partes iguales.',
        ];
        DB::afterCommit(fn () => rescue(fn () => OrderActivityLog::create($log)));
        $week = $this->closure($agencyId, $date)?->id;
        DeliveryAuditLog::record('courier_trip_moved', 'agency_trip', $tripId, ['courier_run' => $from],
            ['courier_run' => $to, 'courier_run_usd' => round($price, 2), 'order' => $order->name, 'closure_id' => $week], $userId);

        // Del más viejo al más nuevo: lo que cobran dos cierres se paga en el primero
        foreach ($closures as $i => $closure) {
            if ((int) $closure->id === (int) $week) {
                self::recount($closure);
            }
            $review->recompare($closure, $tripIds, $closures->slice($i + 1)->pluck('id')->all());
        }

        $weeks = AgencyWeeklyClosure::whereIn('id', $closureIds)->where('status', AgencyWeeklyClosure::PENDING_REVIEW)->orderBy('period_start')->get()
            ->filter(fn ($c) => ($c->summary['rows'] ?? 0) > 0 && ($c->summary['open'] ?? null) === 0)->map(fn ($c) => $c->weekLabel())->values()->all();

        return [$both->pluck('order_id')->merge($shared)->map(fn ($id) => (int) $id)->unique()->values()->all(), $weeks];
    }

    /** Los cierres que tocan las carreras de ese día: el de su semana y los que tienen filas de ellas. @return int[] */
    public function closuresOf(int $agencyId, string $date): array
    {
        if (!SchemaCheck::hasTable('agency_closure_rows')) {
            return [];
        }
        $ids = DB::table('agency_closure_rows as cr')->join('agency_trips as t', 't.id', '=', 'cr.matched_trip_id')->where('cr.is_current', true)
            ->where('t.agency_id', $agencyId)->whereBetween('t.trip_date', self::day($date))->distinct()->pluck('cr.closure_id');

        return $ids->push($this->closure($agencyId, $date)?->id)->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** @return int[] los pedidos a los que les cambió su parte */
    private function share(int $agencyId, string $date): array
    {
        if (!$this->lockWeek($agencyId, $date)) {
            return $this->late($agencyId, $date);
        }
        // Se leen sin candado y se bloquean por id: un bloqueo por rango frenaría la salida de otra encomienda
        $ids = $this->live($agencyId, $date)->pluck('id');
        $trips = DB::table('agency_trips')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()
            ->get()->filter(fn ($t) => $t->voided_at === null && $t->courier_run !== null);
        $this->untangle($trips, $agencyId, $date);
        $changed = [];
        foreach ($trips->groupBy('courier_run') as $run) {
            $total = round((float) $run->first()->courier_run_usd, 2); // el de la carrera viva más antigua
            foreach ($this->parts($run, $total) as $id => $part) {
                $t = $run->firstWhere('id', $id);
                if (abs((float) $t->price_usd - $part) < 0.005 && abs((float) $t->courier_run_usd - $total) < 0.005) {
                    continue;
                }
                DB::table('agency_trips')->where('id', $id)->update(['price_usd' => $part, 'courier_run_usd' => $total]);
                $changed[$id] = [$t, $part];
            }
        }
        // sin eventos: un solo aviso al terminar
        foreach ($changed as [$t, $part]) {
            if ($t->earning_id) {
                DB::table('earnings')->where('id', $t->earning_id)->update(['amount_usd' => $part]);
            }
        }

        return array_map(fn ($c) => (int) $c[0]->order_id, array_values($changed));
    }

    /** Dos viajes que se abrieron en el mismo instante pueden nacer con el mismo número: el de la otra empresa pasa al que sigue. */
    private function untangle(Collection $trips, int $agencyId, string $date): void
    {
        $company = fn ($t) => ($t->courier_company ?? '') . '|' . ($t->courier_extra ?? 0);
        foreach ($trips->groupBy('courier_run') as $run) {
            foreach ($run->groupBy($company)->slice(1) as $other) {
                $next = (int) DB::table('agency_trips')->where('agency_id', $agencyId)->whereBetween('trip_date', self::day($date))->max('courier_run') + 1;
                DB::table('agency_trips')->whereIn('id', $other->pluck('id'))->update(['courier_run' => $next]);
                $other->each(fn ($t) => $t->courier_run = $next);
            }
        }
    }

    /** La carrera deja el viaje: vuelve a ser una normal, con su tarifa. */
    private function takeOut(object $trip, float $normal): void
    {
        DB::table('agency_trips')->where('id', $trip->id)->update(['courier_run' => null, 'courier_run_usd' => null, 'price_usd' => $normal]
            + (CourierTrips::ready() ? ['courier_company' => null, 'courier_extra' => 0] : []));
        if ($trip->earning_id) {
            DB::table('earnings')->where('id', $trip->earning_id)->update(['amount_usd' => $normal]);
        }
    }

    /**
     * La que salió justo cuando se aprobaba el cierre de su semana y alcanzó a entrar al viaje: es una carrera normal, como toda la que
     * sale después de aprobado. Solo la que nunca se repartió (sigue con el precio entero) y no está cobrada en ninguna fila.
     *
     * @return int[] sus pedidos
     */
    private function late(int $agencyId, string $date): array
    {
        $closure = $this->closure($agencyId, $date);
        $approvedAt = $closure ? DB::table('agency_weekly_closures')->where('id', $closure->id)->value('approved_at') : null;
        if ($approvedAt === null) {
            return [];
        }
        $ids = $this->live($agencyId, $date)->where('started_at', '>=', $approvedAt)->whereColumn('price_usd', 'courier_run_usd')
            ->whereNotIn('id', $this->chargedIn($agencyId, $date))->pluck('id');
        $trips = DB::table('agency_trips')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id', 'order_id', 'earning_id', 'voided_at'])->whereNull('voided_at');
        $agency = User::find($agencyId);
        foreach ($trips as $t) {
            $order = Order::find($t->order_id);
            if ($order && $agency) {
                $this->takeOut($t, round(app(AgencyTrips::class)->price($order, $agency), 2));
            }
        }

        return $trips->pluck('order_id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /**
     * La parte de cada carrera, por id. Se reparte entre pedidos: si uno salió dos veces en el mismo viaje, la primera lleva su parte y
     * la otra queda en $0.
     *
     * @return array<int, float>
     */
    private function parts(Collection $trips, float $total): array
    {
        $orders = $trips->sortBy('id')->unique('order_id')->values();
        $out = array_fill_keys($trips->pluck('id')->all(), 0.0);
        foreach (self::splitCents($total, $orders->count()) as $i => $part) {
            $out[$orders[$i]->id] = $part;
        }

        return $out;
    }

    /** Bloquea el cierre de esa semana, si existe (dentro de una transacción). False = el viaje ya no se mueve (frozen). */
    public function lockWeek(int $agencyId, string $date, ?int $tripId = null): bool
    {
        $closure = $this->closure($agencyId, $date);
        if ($closure && in_array(DB::table('agency_weekly_closures')->where('id', $closure->id)->lockForUpdate()->value('status'), self::FROZEN, true)) {
            return false;
        }

        return $this->chargedIn($agencyId, $date, $tripId) === [];
    }

    private function closure(int $agencyId, string $date): ?object
    {
        return !SchemaCheck::hasTable('agency_weekly_closures') ? null : DB::table('agency_weekly_closures')->where('agency_id', $agencyId)
            ->where('period_start', '<=', "{$date} 23:59:59")->where('period_end', '>=', $date)->orderByDesc('period_start')->first(['id', 'status']);
    }

    /** Las carreras vivas con viaje de esa agencia ese día. */
    private function live(int $agencyId, string $date): Builder
    {
        return DB::table('agency_trips')->where('agency_id', $agencyId)->whereBetween('trip_date', self::day($date))
            ->whereNotNull('courier_run')->whereNull('voided_at');
    }

    /** @return array{0: string, 1: string} */
    private static function day(string $date): array
    {
        return [$date, "{$date} 23:59:59"];
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Leer (los números, el cierre y las pantallas)

    /**
     * Todas las carreras (también las anuladas) de los viajes de estas, por id, con la clave de su viaje (run). Una consulta.
     *
     * @return Collection<int, object>
     */
    public function members(array $tripIds): Collection
    {
        if ($tripIds === [] || !self::ready()) {
            return collect();
        }

        return $this->sameRun(DB::table('agency_trips')->whereIn('id', $tripIds)->select('id'))->leftJoin('orders as o', 'o.id', '=', 'm.order_id')->distinct()
            ->orderBy('m.id')->get([...(CourierTrips::ready() ? ['m.courier_company', 'm.courier_extra'] : []), 'm.id', 'm.order_id', 'o.name as order_name', 'm.agency_id', 'm.trip_date', 'm.courier_run', 'm.courier_run_usd', 'm.price_usd', 'm.voided_at'])
            ->each(fn ($m) => $m->run = self::key($m))->keyBy('id');
    }

    /**
     * De estas carreras, las anuladas que ya no carga nadie: un domicilio, o una encomienda de un viaje sin ningún pedido vivo.
     *
     * @return Collection<int, object> por id
     */
    public function dead(array $tripIds): Collection
    {
        $voided = $tripIds === [] ? collect() : DB::table('agency_trips')->whereIn('id', $tripIds)->whereNotNull('voided_at')
            ->get(['id', 'order_id', 'void_reason'])->keyBy('id');
        $members = $this->members($voided->keys()->all());
        $alive = $members->whereNull('voided_at')->pluck('id', 'run');

        return $voided->reject(fn ($t) => $members->has($t->id) && $alive->has($members[$t->id]->run));
    }

    /** Los pedidos de los viajes de estas carreras (ids de carreras). */
    public function mates(Builder $tripIds): Builder
    {
        return $this->sameRun($tripIds)->distinct()->select('m.order_id');
    }

    private function sameRun(Builder $tripIds): Builder
    {
        return DB::table('agency_trips as t')->whereIn('t.id', $tripIds)->whereNotNull('t.courier_run')
            ->join('agency_trips as m', fn ($j) => $j->on('m.agency_id', '=', 't.agency_id')->on('m.trip_date', '=', 't.trip_date')->on('m.courier_run', '=', 't.courier_run'));
    }

    /**
     * Lo que cuesta cada carrera con viaje: con el viaje cobrado en un cierre aprobado o pagado, su parte de todo lo aprobado en sus
     * filas (final), o de lo que se pagó si fue con «Otro monto…» (manual); si no, su parte del precio. Dos consultas. Las carreras sin viaje (o anuladas) no vienen.
     *
     * @return array<int, array{cost: float, final: bool, total: float, orders: int, run: string, week: ?array{0: string, 1: string}, manual: bool}>
     */
    public function costs(array $tripIds): array
    {
        $members = $this->members($tripIds);
        if ($members->isEmpty()) {
            return [];
        }
        $rows = ClosureCosts::rows()->whereIn('cr.matched_trip_id', $members->keys())
            ->selectRaw('cr.matched_trip_id, ' . ClosureCosts::sql() . ' AS cost, c.manual_total, c.period_start, c.period_end')->get()
            ->groupBy(fn ($r) => $members[$r->matched_trip_id]->run); // también la fila de una que se anuló: ese dinero se paga
        $asked = array_flip($tripIds);
        $out = [];
        foreach ($members->whereNull('voided_at')->groupBy('run') as $run => $trips) {
            $paid = $rows->get($run);
            $total = round($paid ? (float) $paid->sum(fn ($r) => (float) $r->cost) : (float) $trips->first()->courier_run_usd, 2);
            $parts = $paid ? $this->parts($trips, $total) : [];
            $orders = $trips->unique('order_id')->count();
            foreach ($trips as $t) {
                if (isset($asked[$t->id])) {
                    $out[$t->id] = ['cost' => $parts[$t->id] ?? round((float) $t->price_usd, 2), 'final' => $paid !== null, 'total' => $total, 'orders' => $orders,
                        'run' => $run, 'week' => $paid ? [(string) $paid->first()->period_start, (string) $paid->first()->period_end] : null, 'manual' => $paid !== null && $paid->contains(fn ($r) => $r->manual_total !== null)];
                }
            }
        }

        return $out;
    }

    /**
     * El viaje de cada carrera, para las pantallas: su número, su precio y sus pedidos vivos.
     *
     * @return array<int, array{number: int, company?: string, total_usd: float, orders: list<array{id: int, name: ?string}>}>
     */
    public function present(array $tripIds): array
    {
        $members = $this->members($tripIds);
        $live = $members->whereNull('voided_at')->groupBy('run');

        return $members->only($tripIds)->map(fn ($t) => [
            'number' => (int) $t->courier_run,
            'total_usd' => round((float) ($live->get($t->run)?->first() ?? $t)->courier_run_usd, 2),
            'orders' => ($live->get($t->run) ?? collect())->unique('order_id')->map(fn ($m) => ['id' => (int) $m->order_id, 'name' => $m->order_name])->values()->all(),
        ] + self::companyOf($t))->all();
    }

    /**
     * Los viajes de esa agencia ese día con pedidos vivos: número y nombres de sus pedidos.
     *
     * @return list<array{number: int, company?: string, orders: list<?string>}>
     */
    public function ofDay(int $agencyId, string $date): array
    {
        return !self::ready() ? [] : DB::table('agency_trips as t')->whereIn('t.id', $this->live($agencyId, $date)->select('id'))
            ->leftJoin('orders as o', 'o.id', '=', 't.order_id')->orderBy('t.id')->get([...(CourierTrips::ready() ? ['t.courier_company'] : []), 't.courier_run', 't.order_id', 'o.name'])->groupBy('courier_run')->sortKeys()
            ->map(fn ($trips, $n) => ['number' => (int) $n, 'orders' => $trips->unique('order_id')->pluck('name')->values()->all()] + self::companyOf($trips->first()))->values()->all();
    }

    /** A cuál empresa fue ese viaje; [] = uno de antes, sin empresa. */
    private static function companyOf(object $trip): array
    {
        return !empty($trip->courier_company) ? ['company' => $trip->courier_company] : [];
    }

    /** Si el día de esa carrera hubo más de un viaje con pedidos. */
    public function several(object $trip): bool
    {
        return $this->live((int) $trip->agency_id, Carbon::parse($trip->trip_date)->toDateString())->distinct()->count('courier_run') > 1;
    }

    /** Las carreras del cierre, contadas otra vez: una se anuló, volvió o cambió de viaje. */
    public static function recount(AgencyWeeklyClosure $closure): void
    {
        $closure->update(['trips_count' => self::countTrips(AgencyTrip::where('agency_id', $closure->agency_id)->whereNull('voided_at')
            ->whereBetween('trip_date', [$closure->period_start->toDateString(), $closure->period_end->toDateString() . ' 23:59:59'])->get())]);
    }

    /** Cuántas carreras son para la agencia: un viaje cuenta 1. */
    public static function countTrips(iterable $trips): int
    {
        return collect($trips)->map(fn ($t) => ($t->courier_run ?? null) !== null ? self::key($t) : "t{$t->id}")->unique()->count();
    }

    /** La clave del viaje de una carrera: agencia, día y número. */
    public static function key(object $trip): string
    {
        return "{$trip->agency_id}|" . Carbon::parse($trip->trip_date)->toDateString() . "|{$trip->courier_run}";
    }
}
