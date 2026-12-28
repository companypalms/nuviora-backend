<?php

namespace App\Services\Inventory;

use App\Constants\OrderStatus;
use App\Events\OrderUpdated;
use App\Models\CustodyCase;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\User;
use App\Notifications\CustodyReminderNotification;
use App\Observers\OrderObserver;
use App\Services\Agencies\AgencyTrips;
use App\Support\SchemaCheck;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * «¿Se lo entregaron al cliente?» (dueño, 26/12/2026; secciones/inventario › regla 125). El cierre del 23/12 devolvió a «Llamado 1» pedidos
 * que ya se habían entregado y seguían en novedad. Ahora, en un inventario completo, el pedido que salió con el motorizado y está en
 * «Novedades» o «Novedad Solucionada» se queda ahí hasta que su agencia contesta:
 *  - «Sí, se entregó»: pasa a «Entregado» por el camino de siempre (OrderController), sin pagar otra carrera y sin avisarle a n8n.
 *  - «No, la mercancía volvió» (no): las piezas entran a la bodega y el pedido vuelve a «Llamado 1» con su vendedora.
 *  - «La tiene el motorizado» (rider): sigue pendiente, y la agencia no queda en orden.
 * Mientras espera, nadie lo envía, cancela ni reprograma (solo el Admin), y el conteo no busca su pieza en el estante. Se apoya en la tarjeta
 * «Por confirmar» (CustodyCases::HOLD), que ya existe por cada pieza que salió.
 */
class DeliveredQuestions
{
    public const STATUSES = [OrderStatus::NOVEDADES, OrderStatus::NOVEDAD_SOLUCIONADA];

    private const ACTION = 'delivered_question';

    public function __construct(private CustodyCases $custody)
    {
    }

    /** @return Collection<int, CustodyCase> las piezas que esperan la respuesta de su agencia. */
    public function cases(?array $orderIds = null, ?int $agencyId = null, ?int $warehouseId = null): Collection
    {
        if ($orderIds === [] || !SchemaCheck::hasTable('custody_cases')) {
            return collect();
        }
        $agencies = app(InventoryPause::class)->agencies();
        $agencies = $agencyId ? array_values(array_intersect($agencies, [$agencyId])) : $agencies;
        if ($agencies === []) {
            return collect();
        }
        $opened = app(ReadyToStart::class)->openedAt($agencies);
        $statuses = DB::table('statuses')->whereIn('description', self::STATUSES)->pluck('id')->all();

        return CustodyCase::where('kind', CustodyCases::HOLD)->whereIn('status', CustodyCases::IN_COLUMN)->whereIn('agency_id', $agencies)
            ->when($orderIds, fn ($q) => $q->whereIn('order_id', $orderIds))->when($warehouseId, fn ($q) => $q->where('warehouse_id', $warehouseId))
            ->whereIn('order_id', Order::whereIn('status_id', $statuses ?: [0])->select('id'))->orderBy('id')->get()
            // Lo que salió después de abrir el inventario sigue como siempre. Antes de abrirlo (de noche), esperan todas
            ->filter(fn (CustodyCase $c) => $c->remaining() > 0 && (($at = $opened[(int) $c->agency_id] ?? null) === null || ($c->left_at ?? $c->created_at)->lt($at)))
            ->values();
    }

    /** @return array<int, int> de esos pedidos, los que esperan => la agencia que tiene que contestar. */
    public function waitingMany(array $orderIds): array
    {
        return $this->cases(array_map('intval', $orderIds))->mapWithKeys(fn (CustodyCase $c) => [(int) $c->order_id => (int) $c->agency_id])->all();
    }

    /** La agencia que tiene que contestar por este pedido, o null si no espera. */
    public function agencyFor(Order $order): ?int
    {
        return in_array($order->status?->description, self::STATUSES, true) ? ($this->waitingMany([(int) $order->id])[(int) $order->id] ?? null) : null;
    }

    /** Por qué el pedido no puede pasar a ese estado mientras se espera la respuesta; null si puede. La vendedora sí puede corregir la novedad. */
    public function blocks(Order $order, ?string $to, ?User $user): ?string
    {
        $from = $order->status?->description;
        if (!in_array($from, self::STATUSES, true) || in_array($to, [$from, OrderStatus::ENTREGADO, OrderStatus::NOVEDAD_SOLUCIONADA], true)) {
            return null;
        }
        $role = $user?->role?->description;
        if ($role === 'Admin' || $this->agencyFor($order) === null) {
            return null;
        }

        return $role === 'Agencia' ? 'Primero dinos si se lo entregaron al cliente. Contéstalo en «Para recibir órdenes, deja todo en orden».'
            : 'Falta que la agencia diga si se entregó. Hasta que conteste, no se puede enviar, reprogramar ni cancelar.';
    }

    /** El cliente cambió la forma de pago y nadie la ha corregido. */
    public static function paymentPending(Order $order): bool
    {
        return $order->status?->description === OrderStatus::NOVEDADES && mb_stripos((string) $order->getAttribute('novedad_type'), 'pago') !== false;
    }

    /** La agencia dice que se entregó, pero el pago no está corregido: se le pide a la vendedora, una sola vez. null si puede seguir. */
    public function paymentFirst(Order $order): ?string
    {
        if (!self::paymentPending($order)) {
            return null;
        }
        if (OrderActivityLog::where('order_id', $order->id)->where('action', self::ACTION)->where('created_at', '>=', now()->subHours(12))->doesntExist()) {
            $this->log($order, 'La agencia dice que se entregó, pero el pago cambió: primero lo corrige la vendedora.');
            $agent = $order->agent_id ? User::active()->find($order->agent_id) : null;
            $to = $agent ? collect([$agent]) : User::active()->whereHas('role', fn ($q) => $q->whereIn('description', ['Admin', 'Gerente']))->get();
            foreach ($to as $user) {
                rescue(fn () => $user->notify(new CustodyReminderNotification("Corrige el pago del {$order->number_label}",
                    'La agencia dice que se entregó y que el cliente cambió la forma de pago. Corrígelo y márcalo en «Novedad Solucionada».')));
            }
        }

        return 'El cliente cambió la forma de pago. Ya le avisamos a la vendedora para que la corrija; cuando lo haga, toca otra vez «Sí, se entregó».';
    }

    /** Guarda el pedido como respuesta de la pregunta: sin avisarle a n8n y sin pagar otra carrera. */
    public function quietly(callable $save): mixed
    {
        [$mute, $trips] = [OrderObserver::$muteWebhooks, AgencyTrips::$answering];
        OrderObserver::$muteWebhooks = AgencyTrips::$answering = true;
        try {
            return $save();
        } finally {
            [OrderObserver::$muteWebhooks, AgencyTrips::$answering] = [$mute, $trips];
        }
    }

    public function noteDelivered(Order $order): void
    {
        $this->log($order, 'Se contestó «Sí, se entregó» a la pregunta del inventario. No se anotó otra carrera y al cliente no se le escribió.');
    }

    /**
     * «No, la mercancía volvió». Se hace todo o nada.
     *
     * @param array<int, bool> $bad pieza => volvió mala
     * @throws DomainException con lo que hay que decirle a la agencia
     */
    public function returned(Order $order, int $agencyId, array $bad, int $by): void
    {
        $cases = $this->mine($order, $agencyId);
        foreach ($cases as $case) {
            if (!array_key_exists((int) $case->id, $bad)) {
                throw new DomainException('Di si cada pieza está buena o está mala.');
            }
            if ($bad[(int) $case->id] && !$this->custody->hasFreshPhoto($case)) {
                throw new DomainException('Toma una foto de la pieza mala antes de confirmarla.');
            }
        }
        DB::transaction(function () use ($order, $cases, $bad, $by) {
            $before = CustodyCase::where('order_id', $order->id)->pluck('id')->all();
            // Primero el pedido: así la mala no hace que tome otra del estante
            $this->quietly(fn () => app(InventoryReset::class)->toSeller($order, 'La agencia dijo que no se entregó y que la mercancía volvió'));
            $after = CustodyCase::where('order_id', $order->id)->where('kind', 'return')->whereIn('status', CustodyCases::IN_COLUMN)
                ->where(fn ($q) => $q->whereIn('id', $cases->pluck('id')->all())->orWhereNotIn('id', $before))->orderBy('id')->get();
            if ($cases->pluck('id')->diff($after->pluck('id'))->isNotEmpty()) {
                throw new DomainException('No se pudo recibir la mercancía. Inténtalo otra vez.');
            }
            foreach ($after as $case) {
                $result = $this->custody->arrive($case, $case->remaining(), $bad[(int) $case->id] ?? false, $by);
                if (!$result['ok']) {
                    throw new DomainException($result['message']);
                }
            }
        });
        rescue(fn () => event(new OrderUpdated($order->fresh())));
    }

    /** «La tiene el motorizado»: queda anotado y sigue pendiente. */
    public function withRider(Order $order, int $agencyId, int $by): void
    {
        foreach ($this->mine($order, $agencyId) as $case) {
            $this->custody->answer($case, false, false, 'rider_has', null, $by); // si ya lo había dicho, no cambia nada
        }
    }

    /** Cómo le sale a la agencia, un pedido por pregunta. Sin montos. $riders: quién lleva cada pieza. */
    public function present(int $agencyId, callable $rider): array
    {
        $byOrder = $this->cases(null, $agencyId)->groupBy('order_id');
        $orders = Order::with(['status', 'client'])->whereIn('id', $byOrder->keys()->all())->get()->keyBy('id');

        return $byOrder->map(function (Collection $cases, $orderId) use ($orders, $rider) {
            $order = $orders[$orderId];
            $first = $cases->first();

            return [
                'order_id' => (int) $orderId,
                'order' => $order->number_label,
                'client' => (string) ($order->client?->first_name ?? ''),
                'rider' => $rider($first),
                'since' => $first->left_at ? $this->custody->near($first->left_at) : null,
                // La vendedora corrige el pago antes de poder marcarlo entregado
                'payment_first' => self::paymentPending($order),
                'with_rider' => $cases->every(fn (CustodyCase $c) => $c->no_reason !== null),
                'pieces' => $cases->map(fn (CustodyCase $c) => ['case_id' => (int) $c->id, 'quantity' => $c->remaining(), 'photo_fresh' => $this->custody->hasFreshPhoto($c),
                    'for_driver' => BadPieces::on(),
                    'piece' => $this->custody->pieceLabel((int) $c->product_id, $c->variant_id ? (int) $c->variant_id : null)])->values()->all(),
            ];
        })->sortBy(fn ($q) => [$q['with_rider'], $q['order_id']])->values()->all();
    }

    /** Cuántas de esas piezas no tiene que buscar el conteo de esa bodega. @return array<string, int> "producto|talla" => piezas */
    public function offShelf(int $warehouseId): array
    {
        return $this->cases(null, null, $warehouseId)->groupBy(fn (CustodyCase $c) => "{$c->product_id}|" . (int) $c->variant_id)
            ->map(fn (Collection $g) => $g->sum(fn (CustodyCase $c) => $c->remaining()))->all();
    }

    /** @return Collection<int, CustodyCase> */
    private function mine(Order $order, int $agencyId): Collection
    {
        $cases = $this->cases([(int) $order->id], $agencyId);
        if ($cases->isEmpty()) {
            throw new DomainException('Ese pedido ya está contestado.');
        }

        return $cases;
    }

    private function log(Order $order, string $text): void
    {
        rescue(fn () => OrderActivityLog::create(['order_id' => $order->id, 'user_id' => auth()->id(), 'action' => self::ACTION, 'description' => $text]));
    }
}
