<?php

namespace App\Services\Agencies;

use App\Jobs\SyncCourierRuns;
use App\Models\AgencyClosureRow;
use App\Models\AgencyTrip;
use App\Models\AgencyWeeklyClosure;
use App\Models\Order;
use App\Models\User;
use App\Services\Finance\OrderEconomics;
use App\Services\Storefront\StorefrontCatalog;
use App\Support\SchemaCheck;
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
 * - Con el cierre de esa semana aprobado o pagado (o el de otra semana, si allí se cobró el viaje) no entra, no sale y no se reparte
 *   nada.
 * - Lo de antes no tiene viaje (courier_run null) y sigue como siempre.
 * Orden de los candados, en todo el sistema: el cierre, las carreras por id, las ganancias.
 */
class CourierRuns
{
    private const FROZEN = [AgencyWeeklyClosure::READY, AgencyWeeklyClosure::PAID];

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

    /**
     * Lo que costaría hoy el viaje: el que ya está abierto conserva su precio; si no hay, el ajuste o la tarifa normal.
     */
    public function price(int $agencyId, string $date, float $normal): float
    {
        $open = $this->live($agencyId, $date)->where('courier_run', 1)->orderBy('id')->value('courier_run_usd');

        return round((float) ($open ?? $this->priceNow() ?? $normal), 2);
    }

    /** Las columnas con las que nace la carrera de una encomienda; [] = una carrera normal. */
    public function entering(Order $order, int $agencyId, string $date, float $normal): array
    {
        // de la base: el pedido en memoria puede estar viejo
        if (!self::ready() || !DB::table('orders')->where('id', $order->id)->value('courier_shipment') || $this->frozen($agencyId, $date)) {
            return [];
        }
        $price = $this->price($agencyId, $date, $normal);

        return $price > 0 ? ['courier_run' => 1, 'courier_run_usd' => $price] : [];
    }

    /** Si el viaje de ese día ya no se mueve: el cierre que cubre ese día, o el de otra semana donde se cobró, está aprobado o pagado. */
    public function frozen(int $agencyId, string $date): bool
    {
        return in_array($this->closure($agencyId, $date)?->status, self::FROZEN, true) || $this->chargedIn($agencyId, $date) !== [];
    }

    /** Las carreras con viaje de ese día (también las anuladas) que tienen fila en un cierre aprobado o pagado, de cualquier semana. */
    private function chargedIn(int $agencyId, string $date): array
    {
        if (!self::ready() || !SchemaCheck::hasTable('agency_closure_rows')) {
            return [];
        }

        return DB::table('agency_trips as t')->join('agency_closure_rows as cr', 'cr.matched_trip_id', '=', 't.id')->join('agency_weekly_closures as c', 'c.id', '=', 'cr.closure_id')
            ->where('t.agency_id', $agencyId)->whereBetween('t.trip_date', self::day($date))->whereNotNull('t.courier_run')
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
                $price = $courier ? $this->price((int) $agencyId, $date, $normal) : 0.0;
                $ids = AgencyTrip::where('order_id', $order->id)->where('agency_id', $agencyId)->whereNull('voided_at')->whereBetween('trip_date', self::day($date))
                    ->when($courier, fn ($q) => $q->whereNull('courier_run'), fn ($q) => $q->whereNotNull('courier_run'))->orderBy('id')->pluck('id');
                $trips = $courier && $price <= 0 ? collect() : DB::table('agency_trips')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id', 'earning_id', 'voided_at']);
                foreach ($trips->whereNull('voided_at') as $t) {
                    $courier ? DB::table('agency_trips')->where('id', $t->id)->update(['courier_run' => 1, 'courier_run_usd' => $price]) : $this->takeOut($t, $normal);
                }

                return $trips->isNotEmpty();
            });
            if ($changed) {
                OrderEconomics::markStale((int) $order->id);
                $this->request((int) $agencyId, $date);
            }
        }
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
            ->get(['id', 'order_id', 'earning_id', 'price_usd', 'voided_at', 'courier_run', 'courier_run_usd'])
            ->filter(fn ($t) => $t->voided_at === null && $t->courier_run !== null);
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

    /** La carrera deja el viaje: vuelve a ser una normal, con su tarifa. */
    private function takeOut(object $trip, float $normal): void
    {
        DB::table('agency_trips')->where('id', $trip->id)->update(['courier_run' => null, 'courier_run_usd' => null, 'price_usd' => $normal]);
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

    /** Bloquea el cierre de esa semana, si existe. False = el viaje ya no se mueve (frozen). */
    private function lockWeek(int $agencyId, string $date): bool
    {
        $closure = $this->closure($agencyId, $date);
        if ($closure && in_array(DB::table('agency_weekly_closures')->where('id', $closure->id)->lockForUpdate()->value('status'), self::FROZEN, true)) {
            return false;
        }

        return $this->chargedIn($agencyId, $date) === [];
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
            ->orderBy('m.id')->get(['m.id', 'm.order_id', 'o.name as order_name', 'm.agency_id', 'm.trip_date', 'm.courier_run', 'm.courier_run_usd', 'm.price_usd', 'm.voided_at'])
            ->each(fn ($m) => $m->run = self::key($m))->keyBy('id');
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
     * filas (final); si no, su parte del precio. Dos consultas. Las carreras sin viaje (o anuladas) no vienen.
     *
     * @return array<int, array{cost: float, final: bool, total: float, orders: int, run: string, week: ?array{0: string, 1: string}}>
     */
    public function costs(array $tripIds): array
    {
        $members = $this->members($tripIds);
        if ($members->isEmpty()) {
            return [];
        }
        $rows = DB::table('agency_closure_rows as cr')->join('agency_weekly_closures as c', 'c.id', '=', 'cr.closure_id')
            ->where('cr.is_current', true)->whereIn('cr.match_status', [AgencyClosureRow::MATCHED, AgencyClosureRow::MANUAL])
            ->whereIn('c.status', self::FROZEN)->whereIn('cr.matched_trip_id', $members->keys())
            ->get(['cr.matched_trip_id', 'cr.approved_cost', 'c.period_start', 'c.period_end'])
            ->groupBy(fn ($r) => $members[$r->matched_trip_id]->run); // también la fila de una que se anuló: ese dinero se paga
        $asked = array_flip($tripIds);
        $out = [];
        foreach ($members->whereNull('voided_at')->groupBy('run') as $run => $trips) {
            $paid = $rows->get($run);
            $total = round($paid ? (float) $paid->sum(fn ($r) => (float) $r->approved_cost) : (float) $trips->first()->courier_run_usd, 2);
            $parts = $paid ? $this->parts($trips, $total) : [];
            $orders = $trips->unique('order_id')->count();
            foreach ($trips as $t) {
                if (isset($asked[$t->id])) {
                    $out[$t->id] = ['cost' => $parts[$t->id] ?? round((float) $t->price_usd, 2), 'final' => $paid !== null, 'total' => $total, 'orders' => $orders,
                        'run' => $run, 'week' => $paid ? [(string) $paid->first()->period_start, (string) $paid->first()->period_end] : null];
                }
            }
        }

        return $out;
    }

    /**
     * El viaje de cada carrera, para las pantallas: su número, su precio y sus pedidos vivos.
     *
     * @return array<int, array{number: int, total_usd: float, orders: list<array{id: int, name: ?string}>}>
     */
    public function present(array $tripIds): array
    {
        $members = $this->members($tripIds);
        $live = $members->whereNull('voided_at')->groupBy('run');

        return $members->only($tripIds)->map(fn ($t) => [
            'number' => (int) $t->courier_run,
            'total_usd' => round((float) ($live->get($t->run)?->first() ?? $t)->courier_run_usd, 2),
            'orders' => ($live->get($t->run) ?? collect())->unique('order_id')->map(fn ($m) => ['id' => (int) $m->order_id, 'name' => $m->order_name])->values()->all(),
        ])->all();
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
