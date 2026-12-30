<?php

namespace App\Services\Agencies;

use App\Constants\OrderStatus;
use App\Http\Controllers\OrderController;
use App\Models\CourierTrip;
use App\Models\DeliveryAuditLog;
use App\Models\Order;
use App\Models\Status;
use App\Models\User;
use App\Services\CommissionService;
use App\Services\Logistics\LogisticsOrders;
use App\Services\Payments\ReceiptChecker;
use App\Services\Storefront\StorefrontCatalog;
use App\Services\Storefront\StorefrontRules;
use App\Support\SchemaCheck;
use DomainException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Las encomiendas salen juntas, en dos viajes al día: un motorizado a MRW y otro a Zoom (dueño, 30/12/2026: «necesito que todas las
 * encomiendas se hagan en un único viaje… serían dos motorizados: uno que va a MRW y uno que va a Zoom»; FICHA-ENCOMIENDAS-DOS-VIAJES,
 * paso 1).
 * - Entra lo que a la hora del cierre ya está con la agencia, pagado y con sus datos. Lo demás sale el próximo día de viaje.
 * - «Sale el viaje»: un motorizado, y todos esos pedidos pasan juntos a «En ruta», cada uno con los mismos frenos de siempre
 *   (OrderController::updateStatus). Al que un freno no deja, se queda y se dice por qué; los demás salen.
 * - La agencia no saca una encomienda suelta (blocks). El Admin puede permitir un viaje extra (allow): otra carrera.
 * - La foto de la guía la pasa sola a «Entregado» (delivered).
 * Los días y las horas, en CourierCalendar. Cuánto se le paga a la agencia, en CourierRuns: cada viaje es una carrera.
 */
class CourierTrips
{
    /** Marca del cambio de estado que hace un viaje: no pasa por la lista de estados de cada rol. Solo la pone el servidor. */
    public const FLOW = 'courier_trip_flow';

    /** Lo que un freno dejó afuera (o si se cortó la conexión) todavía sale con el mismo motorizado estos minutos después. */
    public const JOIN_MINUTES = 30;

    private const WAITING = [OrderStatus::ASIGNAR_A_AGENCIA, OrderStatus::ASIGNADO_A_REPARTIDOR, OrderStatus::NOVEDAD_SOLUCIONADA];

    /** Una «Novedad Solucionada» más vieja que esto ya no espera viaje (como el tablero, que la esconde). */
    private const OLD_DAYS = 35;

    public static function ready(): bool
    {
        return SchemaCheck::hasTable('courier_trips') && SchemaCheck::hasColumn('agency_trips', 'courier_extra');
    }

    /** Si las encomiendas salen en viajes: el interruptor de «Formulario de la tienda» y las tablas puestas. */
    public static function on(): bool
    {
        return self::ready() && StorefrontCatalog::settings()['courier_trips_on'];
    }

    /** Por qué la agencia no puede sacar este pedido suelto, o null. */
    public static function blocks(?User $user, Order $order, string $to): ?string
    {
        if ($user?->role?->description !== 'Agencia' || !$order->courier_shipment || !in_array($to, [OrderStatus::ASIGNADO_A_REPARTIDOR, OrderStatus::EN_RUTA], true) || !self::on()) {
            return null;
        }

        return $order->courier_company
            ? "Las encomiendas salen todas juntas: esta va en el «Viaje a {$order->courier_company}». Toca «Sale el viaje» en esa tarjeta, arriba del tablero."
            : 'A esta encomienda le falta si va por MRW o por Zoom. Avísale a la vendedora: cuando la elija, entra sola en su viaje.';
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Lo que se ve

    /**
     * Los viajes de cada agencia que tiene encomiendas por salir o que sacó alguna hoy. $agencyId: solo la suya.
     *
     * @return list<array<string, mixed>>
     */
    public function board(?int $agencyId = null): array
    {
        $packages = $this->waiting($agencyId);
        $today = now()->toDateString();
        $trips = CourierTrip::whereBetween('trip_date', [$today, "{$today} 23:59:59"])->when($agencyId, fn ($q) => $q->where('agency_id', $agencyId))->get();
        $gone = $this->gone($trips);
        $names = User::whereIn('id', $packages->pluck('agency_id')->merge($trips->pluck('agency_id'))->unique())->pluck('names', 'id');
        $settings = StorefrontCatalog::settings();
        $calendar = CourierCalendar::fromSettings($settings);

        return $names->sort()->map(function ($name, $id) use ($packages, $trips, $gone, $calendar, $settings) {
            $mine = $packages->where('agency_id', $id);
            $cards = [];
            foreach (StorefrontRules::COURIERS as $company) {
                $list = $mine->where('company', $company)->values();
                $done = $trips->where('agency_id', $id)->where('company', $company);
                foreach ($this->cards($list, $done, $gone, $calendar) as $card) {
                    $cards[] = $card + ['company' => $company, 'dropoff' => $settings['courier_dropoff'][$company] ?: null];
                }
            }

            return ['agency_id' => (int) $id, 'agency' => $name, 'time' => CourierCalendar::clock($calendar->time), 'cutoff' => CourierCalendar::clock($calendar->cutoff),
                'trips' => $cards, 'held' => $mine->whereNotNull('problem')->map(fn ($p) => self::line($p) + ['why' => $p['problem']])->values()->all()];
        })->filter(fn ($a) => $a['trips'] !== [] || $a['held'] !== [])->values()->all();
    }

    /** Las tarjetas de una empresa: la del día y, si el Admin lo permitió, la del viaje extra. */
    private function cards(Collection $list, Collection $trips, Collection $gone, CourierCalendar $calendar): array
    {
        $ok = $list->whereNull('problem');
        $plan = $this->plan($ok, $trips, $calendar);
        $day = $trips->firstWhere('extra', 0);
        $waitsExtra = $trips->contains(fn ($t) => $t->extra > 0 && $t->left_at === null); // las que esperaban otro día van hoy en él
        $cards = [];
        if ($day?->left_at || $ok->isNotEmpty()) {
            $cards[] = [
                'extra' => 0,
                // left: ya salió · open: puede salir · building: la lista se cierra a su hora · next: sale otro día
                'state' => match (true) {
                    $day?->left_at !== null => 'left',
                    $plan['now']->isEmpty() => 'next',
                    $plan['closed'] => 'open',
                    default => 'building',
                },
                'packages' => $plan['now']->map(fn ($p) => self::line($p))->values()->all(),
                'later' => $waitsExtra ? [] : $plan['later']->map(fn ($p) => self::line($p) + ['day' => CourierCalendar::label($p['day'])])->values()->all(),
                'left' => $this->left($day, $gone),
                // el Admin puede permitir un viaje extra con lo que espera otro día
                'can_allow' => $plan['now']->isEmpty() && $plan['later']->isNotEmpty() && !$waitsExtra,
            ];
        }
        foreach ($trips->where('extra', '>', 0)->sortBy('extra') as $t) {
            $joins = self::joins($t) || $t->left_at === null;
            $cards[] = ['extra' => $t->extra, 'state' => $t->left_at ? 'left' : ($plan['later']->isEmpty() ? 'next' : 'open'),
                'packages' => $joins ? $plan['later']->map(fn ($p) => self::line($p))->values()->all() : [], 'later' => [], 'left' => $this->left($t, $gone), 'can_allow' => false];
        }

        return $cards;
    }

    /**
     * Qué sale ahora y qué espera: lo que estaba listo a la hora del cierre sale hoy; lo demás, en su día.
     *
     * @return array{now: Collection, later: Collection, closed: bool}
     */
    private function plan(Collection $ok, Collection $trips, CourierCalendar $calendar): array
    {
        $now = now();
        $day = $trips->firstWhere('extra', 0);
        $open = $calendar->isTripDay($now) && ($day?->left_at === null || self::joins($day));
        $ok = $ok->map(function ($p) use ($calendar, $now, $open) {
            $own = $calendar->dayFor($p['ready']);
            // lo de días anteriores que no salió va en el que sigue
            $p['day'] = $own->isAfter($now) ? $own : ($open ? $now->copy()->startOfDay() : ($calendar->isTripDay($now) ? $calendar->dayAfter($now) : $calendar->dayFrom($now)));

            return $p;
        });

        return ['now' => $ok->filter(fn ($p) => $open && $p['day']->isSameDay($now))->values(), 'later' => $ok->reject(fn ($p) => $open && $p['day']->isSameDay($now))->values(),
            'closed' => $calendar->isTripDay($now) && $now->gte($calendar->cutoffOf($now))];
    }

    /** Ya salió hace poco: lo que se quedó por un freno todavía va con ese motorizado. */
    private static function joins(CourierTrip $t): bool
    {
        return $t->left_at !== null && $t->left_at->gte(now()->subMinutes(self::JOIN_MINUTES));
    }

    private function left(?CourierTrip $t, Collection $gone): ?array
    {
        return $t?->left_at === null ? null : ['at' => CourierCalendar::clock($t->left_at), 'rider' => $t->rider_name, 'joins' => self::joins($t),
            'orders' => collect($t->order_ids ?? [])->map(fn ($id) => $gone->get($id))->filter()->values()->all()];
    }

    private static function line(array $p): array
    {
        return ['id' => $p['id'], 'name' => $p['name']];
    }

    /** Cuándo sale la encomienda de este pedido (para la vendedora y la agencia); null si no espera viaje. */
    public function forOrder(Order $order): ?array
    {
        if (!$order->courier_shipment || !$order->agency_id || !in_array($order->status?->description, self::WAITING, true) || !self::on()) {
            return null;
        }
        $p = $this->waiting((int) $order->agency_id, (int) $order->id)->first();
        if ($p === null) {
            return null;
        }
        if ($p['problem'] !== null) {
            return ['ok' => false, 'text' => "Todavía no sale: {$p['problem']}"];
        }
        $calendar = CourierCalendar::fromSettings();
        $today = now()->toDateString();
        $trips = CourierTrip::where('agency_id', $order->agency_id)->whereBetween('trip_date', [$today, "{$today} 23:59:59"])->where('company', $p['company'])->get();
        if ($trips->contains(fn ($t) => $t->extra > 0 && $t->left_at === null)) {
            return ['ok' => true, 'text' => "Sale hoy, en el viaje extra a {$p['company']}."];
        }
        $plan = $this->plan(collect([$p]), $trips, $calendar);
        $time = CourierCalendar::clock($calendar->time);
        if ($plan['now']->isEmpty()) {
            return ['ok' => true, 'text' => 'Sale ' . CourierCalendar::label($plan['later']->first()['day']) . " a las {$time}, en el viaje a {$p['company']}."];
        }
        $left = $trips->firstWhere('extra', 0)?->left_at;

        return ['ok' => true, 'text' => match (true) {
            // un freno la dejó afuera, y todavía hay minutos para sumarla
            $left !== null => "El viaje a {$p['company']} salió a las " . CourierCalendar::clock($left) . ' sin esta encomienda. Si no la suman, sale ' . CourierCalendar::label($calendar->dayAfter(now())) . '.',
            now()->gt(now()->setTimeFromTimeString($calendar->time)) => "Sale hoy, en el viaje a {$p['company']}. Era a las {$time} y todavía no ha salido.",
            default => "Sale hoy a las {$time}, en el viaje a {$p['company']}.",
        }];
    }

    /**
     * Las encomiendas que esperan viaje: con la agencia, sin la foto de la guía. ready = desde cuándo está lista (la última vez que le
     * llegó a la agencia, o el momento en que quedó pagada, lo que pasó después); problem = lo que le falta.
     *
     * @return Collection<int, array{id: int, name: string, agency_id: int, company: ?string, ready: Carbon, problem: ?string}>
     */
    private function waiting(?int $agencyId = null, ?int $orderId = null): Collection
    {
        $status = Status::whereIn('description', self::WAITING)->pluck('description', 'id');
        $orders = Order::whereIn('status_id', $status->keys())->where('courier_shipment', true)->whereNotNull('agency_id')->whereNull('courier_guide_photo')
            ->when($agencyId, fn ($q) => $q->where('agency_id', $agencyId))->when($orderId, fn ($q) => $q->whereKey($orderId))->orderBy('id')
            ->with('status:id,description')->get();
        $arrived = DB::table('order_tracking_comprehensive_logs')->whereIn('order_id', $orders->pluck('id'))
            ->whereIn('to_status_id', $status->reject(fn ($d) => $d === OrderStatus::ASIGNADO_A_REPARTIDOR)->keys())
            // no la fila que solo cambió de vendedora
            ->where(fn ($q) => $q->whereNull('from_status_id')->orWhereColumn('from_status_id', '<>', 'to_status_id'))
            ->groupBy('order_id')->selectRaw('order_id, MAX(created_at) AS at')->pluck('at', 'order_id');

        return $orders->map(function (Order $o) use ($arrived, $status) {
            $at = isset($arrived[$o->id]) ? Carbon::parse($arrived[$o->id]) : ($o->received_at ?? $o->updated_at);
            $free = $o->is_return || $o->is_exchange; // un cambio no se cobra
            if (!$free && $o->prepaid_at?->gt($at)) {
                $at = $o->prepaid_at;
            }

            return ['id' => (int) $o->id, 'name' => $o->number_label, 'agency_id' => (int) $o->agency_id, 'company' => $o->courier_company, 'ready' => Carbon::parse($at),
                'old' => $status[$o->status_id] === OrderStatus::NOVEDAD_SOLUCIONADA && Carbon::parse($at)->lt(now()->subDays(self::OLD_DAYS)),
                'problem' => match (true) {
                    !in_array($o->courier_company, StorefrontRules::COURIERS, true) => 'falta elegir si va por MRW o por Zoom.',
                    !$free && $o->prepaid_at === null => 'falta el pago completo con su comprobante.',
                    ($missing = OrderController::locationProblem($o)) !== null => mb_strtolower(mb_substr($missing, 0, 1)) . mb_substr($missing, 1),
                    // el paquete no sale con un pago que después no dejaría marcarlo «Entregado»
                    app(ReceiptChecker::class)->deliveryBlockMessage($o) !== null => 'falta que se apruebe el comprobante de su pago.',
                    default => null,
                }];
        })->reject(fn ($p) => $p['old'])->values();
    }

    /** Los pedidos que salieron en estos viajes, por su id. No sale de las carreras: una agencia sin precio o un cierre aprobado no las juntan. */
    private function gone(Collection $trips): Collection
    {
        $ids = $trips->flatMap(fn (CourierTrip $t) => $t->order_ids ?? [])->unique();

        return $ids->isEmpty() ? collect() : Order::whereIn('id', $ids)->with('status:id,description')->get(['id', 'name', 'status_id', 'courier_guide_photo'])
            ->mapWithKeys(fn (Order $o) => [$o->id => ['id' => (int) $o->id, 'name' => $o->number_label, 'guide' => $o->courier_guide_photo !== null, 'status' => $o->status?->description]]);
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Lo que se hace

    /**
     * «Sale el viaje»: todos los que tocan pasan a «En ruta» con el mismo motorizado. $answers: «¿Está aquí la pieza?» por pedido.
     *
     * @return array{left: list<string>, stayed: list<array>, rider: ?string}|array{refused: array} refused: el motorizado no sirve (nadie salió)
     * @throws DomainException con el porqué, si el viaje no puede salir
     */
    public function leave(User $agency, string $company, bool $extra, ?string $rider, ?int $riderId, array $answers = []): array
    {
        try {
            // Una por una en cada agencia: dos toques seguidos, o los dos viajes a la vez, no abren carreras de más
            return Cache::lock("courier-trips:{$agency->id}", 300)->block(5, fn () => $this->leaveNow($agency, $company, $extra, $rider, $riderId, $answers));
        } catch (LockTimeoutException) {
            throw new DomainException('Ese viaje ya está saliendo. Espera unos segundos y mira la tarjeta.');
        }
    }

    private function leaveNow(User $agency, string $company, bool $extra, ?string $rider, ?int $riderId, array $answers): array
    {
        $calendar = CourierCalendar::fromSettings();
        $today = now()->toDateString();
        $trips = CourierTrip::where('agency_id', $agency->id)->whereBetween('trip_date', [$today, "{$today} 23:59:59"])->where('company', $company)->orderBy('extra')->get();
        $plan = $this->plan($this->waiting((int) $agency->id)->where('company', $company)->whereNull('problem'), $trips, $calendar);
        if ($extra) {
            $trip = $trips->where('extra', '>', 0)->first(fn ($t) => $t->left_at === null || self::joins($t))
                ?? throw new DomainException('Ese viaje extra ya salió, o el Admin todavía no lo permite.');
            $packages = $plan['later'];
        } else {
            $trip = $trips->firstWhere('extra', 0) ?? new CourierTrip(['agency_id' => $agency->id, 'trip_date' => $today, 'company' => $company, 'extra' => 0]);
            $packages = $plan['now'];
            if ($trip->left_at !== null && !self::joins($trip)) {
                throw new DomainException("El viaje a {$company} de hoy ya salió. Lo que falta sale en el próximo.");
            }
            if ($packages->isNotEmpty() && !$plan['closed']) {
                throw new DomainException('La lista se cierra a las ' . CourierCalendar::clock($calendar->cutoff) . ': desde esa hora puede salir el viaje.');
            }
        }
        if ($packages->isEmpty()) {
            throw new DomainException("No hay ninguna encomienda de {$company} lista para salir ahora.");
        }
        if ($trip->left_at !== null) {
            [$rider, $riderId] = [$trip->rider_name, $trip->agency_rider_id]; // los que faltaron van con el mismo
        }

        $left = [];
        $stayed = [];
        CourierRuns::$extra = $trip->extra;
        try {
            foreach ($packages as $p) {
                $order = Order::find($p['id']);
                $data = $this->pass($order, OrderStatus::EN_RUTA, array_filter(['rider_name' => $rider, 'rider_id' => $riderId, 'street_hold_answer' => $answers[$p['id']] ?? null]));
                if (!empty($data['status'])) {
                    $left[] = $order->refresh();
                    if ($trip->left_at === null) {
                        $trip->fill(['left_at' => now(), 'left_by' => Auth::id(), 'rider_name' => $order->rider_name, 'agency_rider_id' => $order->agency_rider_id]);
                    }
                    // con cada uno, por si se corta a mitad de camino
                    $trip->fill(['order_ids' => array_values(array_unique([...($trip->order_ids ?? []), (int) $order->id]))])->save();
                    continue;
                }
                if (!empty($data['rider_name_required']) && $left === []) {
                    return ['refused' => $data];
                }
                $stayed[] = self::line($p) + ['why' => $data['message'] ?? 'El sistema no lo dejó salir.']
                    + (!empty($data['street_hold_required']) ? ['hold' => array_intersect_key($data, array_flip(['message', 'pieces', 'delivering', 'not_back']))] : []);
            }
        } finally {
            CourierRuns::$extra = 0;
        }

        return ['left' => array_map(fn (Order $o) => $o->number_label, $left), 'stayed' => $stayed, 'rider' => $trip->rider_name];
    }

    /** El Admin permite un viaje extra hoy, con lo que espera otro día. */
    public function allow(int $agencyId, string $company, User $by): CourierTrip
    {
        $today = now()->toDateString();
        $trips = CourierTrip::where('agency_id', $agencyId)->whereBetween('trip_date', [$today, "{$today} 23:59:59"])->where('company', $company)->get();
        if ($open = $trips->first(fn ($t) => $t->extra > 0 && $t->left_at === null)) {
            return $open;
        }
        $plan = $this->plan($this->waiting($agencyId)->where('company', $company)->whereNull('problem'), $trips, CourierCalendar::fromSettings());
        if ($plan['now']->isNotEmpty()) {
            throw new DomainException("El viaje a {$company} de hoy todavía no ha salido: esas encomiendas van en él.");
        }
        if ($plan['later']->isEmpty()) {
            throw new DomainException("No hay ninguna encomienda de {$company} esperando.");
        }
        $trip = CourierTrip::create(['agency_id' => $agencyId, 'trip_date' => $today, 'company' => $company, 'extra' => (int) $trips->max('extra') + 1, 'allowed_by' => $by->id]);
        DeliveryAuditLog::record('courier_extra_allowed', 'courier_trip', (int) $trip->id, null, ['agency_id' => $agencyId, 'company' => $company, 'extra' => $trip->extra], (int) $by->id);

        return $trip;
    }

    /**
     * La foto de la guía ya está: el paquete quedó en la oficina y el pedido pasa solo a «Entregado», con los frenos de siempre.
     *
     * @return ?array{ok: bool, message: string} null = no le toca (no está en la calle, o lo lleva el centro propio)
     */
    public function delivered(Order $order): ?array
    {
        $status = $order->status()->value('description');
        if (!self::on() || $order->is_return || app(LogisticsOrders::class)->active($order)) {
            return null;
        }
        if (in_array($status, [OrderStatus::ASIGNAR_A_AGENCIA, OrderStatus::ASIGNADO_A_REPARTIDOR], true)) {
            return ['ok' => false, 'message' => 'Todavía no pasa a «Entregado»: falta tocar «Sale el viaje».'];
        }
        if (!in_array($status, [OrderStatus::EN_RUTA, OrderStatus::NOVEDAD_SOLUCIONADA], true)) {
            return null;
        }
        $data = $this->pass($order, OrderStatus::ENTREGADO);

        return !empty($data['status']) ? ['ok' => true, 'message' => 'El pedido pasó a «Entregado».']
            : ['ok' => false, 'message' => 'Todavía no pasa a «Entregado»: ' . ($data['message'] ?? 'revisa el pedido.')];
    }

    /** El mismo cambio de estado de siempre (sus reglas, el stock, el historial y los avisos), sin la lista de estados del rol. */
    private function pass(Order $order, string $status, array $extra = []): array
    {
        $request = Request::create("/api/orders/{$order->id}/status", 'PUT', ['status' => $status] + $extra);
        $request->attributes->set(self::FLOW, true);
        try {
            $response = app(OrderController::class)->updateStatus($request, $order, app(CommissionService::class));
            $data = (array) $response->getData(true);
            if ($response->getStatusCode() < 500) {
                return $data;
            }
            Log::error("Viaje de encomiendas: el pedido {$order->id} no pasó a {$status}. " . ($data['message'] ?? ''));
        } catch (\Throwable $e) {
            report($e);
        }

        return ['message' => 'no se pudo cambiar en este momento. Intenta otra vez.'];
    }
}
