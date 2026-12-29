<?php

namespace App\Services\Payments;

use App\Constants\OrderStatus;
use App\Models\CompanyAccount;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\ReceiptCheck;
use App\Services\Calendar\Calendar;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Varias cuentas de pago móvil, una por orden (`.60`, pedido del dueño del 2026-10-31: el banco le pone problemas si todo
 * entra a una sola cuenta). Cuando la vendedora registra un pago por Pago Móvil, la orden recibe su cuenta
 * (PaymentAccountRules: la que menos Bs lleva hoy) y se queda con ella; el Admin la puede cambiar a mano. La plantilla
 * que copia la agencia y el cuadro de cuentas de la orden muestran esa.
 * .244 (dinero-17, dueño 14/12/2026): una cuenta desactivada ya no se da; el Admin pasa todas sus órdenes abiertas a
 * otra cuenta de una vez (moveOpenOrders) y, mientras quede alguna, lo ve en «Tu día» (inactiveWithOpenOrders).
 */
class PaymentAccounts
{
    /** El método de pago de la orden y el de la cuenta (Tasa y pagos › Cuentas). */
    public const METHOD = 'PAGOMOVIL';
    public const KIND = 'pago_movil';

    /** Las órdenes que ya no van a cobrar: no reciben cuenta y no cuentan en la carga del día. */
    public const CLOSED = [OrderStatus::ENTREGADO, OrderStatus::CANCELADO, OrderStatus::RECHAZADO];

    /** Las cuentas que pueden recibir órdenes nuevas: de pago móvil, activas y sin pausar. */
    public function candidates(): Collection
    {
        return CompanyAccount::where('method', self::KIND)->where('is_active', true)->where('takes_orders', true)->orderBy('id')->get();
    }

    /**
     * Lo que lleva hoy cada cuenta de pago móvil: las órdenes que la recibieron hoy (sin las canceladas ni rechazadas) y
     * lo que pagan por pago móvil, en Bs.
     * @return array<int, array{orders: int, bs: float}> por id de cuenta
     */
    public function today(): array
    {
        $rows = DB::table('orders')
            ->leftJoin('statuses', 'statuses.id', '=', 'orders.status_id')
            ->leftJoin('order_payments', function ($j) {
                $j->on('order_payments.order_id', '=', 'orders.id')->where('order_payments.method', self::METHOD);
            })
            ->whereNotNull('orders.payment_account_id')
            ->whereBetween('orders.payment_account_at', [now()->startOfDay(), now()->endOfDay()])
            ->where(fn ($q) => $q->whereNull('statuses.description')->orWhereNotIn('statuses.description', [OrderStatus::CANCELADO, OrderStatus::RECHAZADO]))
            ->groupBy('orders.payment_account_id')
            ->selectRaw('orders.payment_account_id AS id, COUNT(DISTINCT orders.id) AS orders,
                COALESCE(SUM(order_payments.amount * COALESCE(NULLIF(order_payments.rate, 0), order_payments.binance_usd_rate, 0)), 0) AS bs')
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->id] = ['orders' => (int) $r->orders, 'bs' => round((float) $r->bs, 2)];
        }

        return $out;
    }

    /** @return array<int, array{id: int, bs: float, orders: int, last_at: ?string}> */
    private function load(Collection $accounts): array
    {
        $today = $this->today();
        $last = DB::table('orders')->whereIn('payment_account_id', $accounts->pluck('id'))->groupBy('payment_account_id')
            ->selectRaw('payment_account_id AS id, MAX(payment_account_at) AS last_at')->pluck('last_at', 'id');

        return $accounts->map(fn (CompanyAccount $a) => [
            'id' => $a->id, 'bs' => $today[$a->id]['bs'] ?? 0.0, 'orders' => $today[$a->id]['orders'] ?? 0, 'last_at' => $last[$a->id] ?? null,
        ])->values()->all();
    }

    /** Si la orden necesita cuenta: tiene un pago por pago móvil, todavía no la tiene y no está cerrada. */
    public function needsAccount(Order $order): bool
    {
        return !$order->payment_account_id
            && $order->payments()->where('method', self::METHOD)->exists()
            && !in_array($order->status?->description, self::CLOSED, true);
    }

    /**
     * Le da su cuenta a la orden si la necesita (se llama al guardar los pagos). De a una a la vez, para que dos órdenes
     * al mismo tiempo no lean la misma carga.
     */
    public function ensure(Order $order): ?CompanyAccount
    {
        $order->loadMissing('status');
        if (!$this->needsAccount($order)) {
            return $order->payment_account_id ? CompanyAccount::find($order->payment_account_id) : null;
        }

        return Cache::lock('payment-account-pick', 10)->block(5, function () use ($order) {
            $order->refresh();
            if ($order->payment_account_id) {
                return CompanyAccount::find($order->payment_account_id);
            }
            $accounts = $this->candidates();
            $id = PaymentAccountRules::pick($this->load($accounts));
            if ($id === null) {
                return null;
            }
            $account = $accounts->firstWhere('id', $id);
            $this->assign($order, $account, null);

            return $account;
        });
    }

    /**
     * `.168`: la cuenta que le tocaría ahora a una orden, sin dársela. El formulario de la tienda se la muestra al cliente
     * que paga por adelantado; al llegar su pedido, la orden se queda con esa (la que vio y a la que pagó).
     */
    public function suggest(): ?CompanyAccount
    {
        $accounts = $this->candidates();
        $id = PaymentAccountRules::pick($this->load($accounts));

        return $id !== null ? $accounts->firstWhere('id', $id) : null;
    }

    /** El Admin cambia la cuenta de una orden a mano (queda en el historial). */
    public function change(Order $order, CompanyAccount $account, ?int $userId): void
    {
        $this->assign($order, $account, $userId, $order->payment_account_id ? CompanyAccount::find($order->payment_account_id) : null);
        // CLIENTE (S9): si el cliente ya recibió la cuenta de la tienda, le sale otra vez con la nueva
        try {
            app(\App\Services\Clients\PayNotices::class)->onAccountChanged($order->fresh());
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * El comando de una vez: las órdenes abiertas con pago móvil que no tienen cuenta (o la tienen desactivada) reciben
     * una, repartidas igual que las nuevas.
     * @return array<int, array{order: Order, from: ?CompanyAccount, to: ?CompanyAccount}>
     */
    public function backfill(int $days, bool $write): array
    {
        $accounts = $this->candidates();
        $inactive = CompanyAccount::where('method', self::KIND)->where('is_active', false)->pluck('id');
        $orders = Order::with('payments', 'status')
            ->where('created_at', '>=', now()->subDays($days)->startOfDay())
            ->whereHas('payments', fn ($q) => $q->where('method', self::METHOD))
            ->whereDoesntHave('status', fn ($q) => $q->whereIn('description', self::CLOSED))
            ->where(fn ($q) => $q->whereNull('payment_account_id')->orWhereIn('payment_account_id', $inactive))
            ->orderBy('id')->get();

        $bs = $orders->mapWithKeys(fn (Order $o) => [$o->id => PaymentAccountRules::orderBs($o->payments)])->all();
        $picked = PaymentAccountRules::spread($this->load($accounts), $bs, now()->toDateTimeString());

        $out = [];
        foreach ($orders as $order) {
            $from = $order->payment_account_id ? CompanyAccount::find($order->payment_account_id) : null;
            $to = $picked[$order->id] ? $accounts->firstWhere('id', $picked[$order->id]) : null;
            if ($write && $to) {
                $this->assign($order, $to, null, $from);
            }
            $out[] = ['order' => $order, 'from' => $from, 'to' => $to];
        }

        return $out;
    }

    // --- .244 (dinero-17, dueño 14/12/2026): «Pasar sus órdenes abiertas a otra cuenta» ---

    /**
     * Las órdenes abiertas de esas cuentas: tienen un pago por pago móvil, no están entregadas, canceladas ni rechazadas, no
     * pagaron por adelantado y no tienen un comprobante en Bs aceptado (acceptedBs). Las que ya le pagaron a la cuenta se quedan
     * con ella: si se movieran, la conciliación buscaría su pago en el extracto de la otra cuenta y el cliente que ya pagó
     * recibiría la cuenta nueva en «Antes de recibir».
     */
    public function openOrders(array $accountIds): Builder
    {
        return $this->withPagoMovil($accountIds)->whereDoesntHave('paymentReceipts.check', fn ($q) => self::acceptedBs($q));
    }

    /** Las abiertas que ya le pagaron a esa cuenta (comprobante en Bs aceptado): se quedan con ella. */
    public function paidToAccount(int $accountId): int
    {
        return $this->withPagoMovil([$accountId])->whereHas('paymentReceipts.check', fn ($q) => self::acceptedBs($q))->count();
    }

    /** Cuántas órdenes abiertas tiene cada cuenta (las que no tienen ninguna no están). @return array<int, int> */
    public function openCounts(array $accountIds): array
    {
        if ($accountIds === []) {
            return [];
        }

        return $this->openOrders($accountIds)->toBase()->groupBy('payment_account_id')
            ->selectRaw('payment_account_id AS id, COUNT(*) AS n')->pluck('n', 'id')
            ->mapWithKeys(fn ($n, $id) => [(int) $id => (int) $n])->all();
    }

    /**
     * Para «Tu día» (la tarea «N órdenes siguen con una cuenta desactivada»): las cuentas de pago móvil desactivadas que todavía
     * tienen órdenes abiertas.
     * @return list<array{id: int, name: string, open: int}>
     */
    public function inactiveWithOpenOrders(): array
    {
        $inactive = CompanyAccount::where('method', self::KIND)->where('is_active', false)->orderBy('id')->get(['id', 'name']);
        $counts = $this->openCounts($inactive->pluck('id')->all());

        return $inactive->filter(fn (CompanyAccount $a) => ($counts[$a->id] ?? 0) > 0)
            ->map(fn (CompanyAccount $a) => ['id' => (int) $a->id, 'name' => (string) $a->name, 'open' => $counts[$a->id]])->values()->all();
    }

    /**
     * Pasa las órdenes abiertas de $from a $to o, sin $to, las reparte entre las que reciben órdenes (cada una a la que menos Bs
     * lleva hoy, PaymentAccountRules::spread). Cada orden lo anota en su historial. Si el cliente ya había recibido la cuenta
     * vieja en el aviso «Antes de recibir» y el pedido va en camino, le sale otra vez con la nueva (lo mismo que al cambiarla a
     * mano, change()). Con el candado de siempre, para que no choque con una orden que recibe su cuenta en ese momento.
     * @return array{moved: array<int, int>, kept: int} moved: por orden, la cuenta nueva; kept: las que ya le pagaron a $from
     */
    public function moveOpenOrders(CompanyAccount $from, ?CompanyAccount $to, ?int $userId): array
    {
        $result = Cache::lock('payment-account-pick', 60)->block(10, function () use ($from, $to, $userId) {
            $orders = $this->openOrders([$from->id])->with('payments')->orderBy('id')->get();
            $kept = $this->paidToAccount($from->id);
            if ($orders->isEmpty()) {
                return ['moved' => [], 'kept' => $kept];
            }
            if ($to) {
                $picked = $orders->mapWithKeys(fn (Order $o) => [$o->id => $to->id])->all();
                $accounts = collect([$to]);
            } else {
                $accounts = $this->candidates();
                $bs = $orders->mapWithKeys(fn (Order $o) => [$o->id => PaymentAccountRules::orderBs($o->payments)])->all();
                $picked = PaymentAccountRules::spread($this->load($accounts), $bs, now()->toDateTimeString());
            }
            $moved = [];
            foreach ($orders as $order) {
                $account = isset($picked[$order->id]) ? $accounts->firstWhere('id', $picked[$order->id]) : null;
                if ($account) {
                    $this->assign($order, $account, $userId, $from);
                    $moved[$order->id] = (int) $account->id;
                }
            }

            return ['moved' => $moved, 'kept' => $kept];
        });
        foreach (array_keys($result['moved']) as $orderId) {
            try {
                app(\App\Services\Clients\PayNotices::class)->onAccountChanged(Order::find($orderId));
            } catch (\Throwable $e) {
                report($e);
            }
        }
        Calendar::forgetToday();

        return $result;
    }

    /** Las órdenes de esas cuentas que siguen abiertas y pagan por pago móvil (con o sin comprobante). */
    private function withPagoMovil(array $accountIds): Builder
    {
        // 28/12/2026: ni la encomienda con los pagos anotados completos a la que solo le falta el comprobante
        return Order::query()->whereIn('orders.payment_account_id', $accountIds)->whereNot(fn ($q) => \App\Services\Orders\DeliveryCase::wherePaidOrNoted($q))
            ->whereHas('payments', fn ($q) => $q->where('method', self::METHOD))
            ->whereDoesntHave('status', fn ($q) => $q->whereIn('description', self::CLOSED));
    }

    /**
     * Un comprobante en Bs que el sistema da por recibido: cuadra, cuadra con advertencia o lo aprobó administración (el mismo
     * «aceptado» de la conciliación, DayBuilder::accepted). .244 (revisión): también el que administración aprobó sin que
     * la IA dijera qué era («Sin revisar» o «No se lee»): en una orden que paga por pago móvil, ese es el pago a su cuenta (la
     * conciliación lo cuenta como pago sin datos). Una foto aprobada de efectivo, Zelle u otra cosa no es un pago a la cuenta.
     */
    private static function acceptedBs($query): void
    {
        $query->where(fn ($q) => $q
            ->where(fn ($read) => $read->whereIn('kind', ['pago_movil', 'transferencia'])
                ->where(fn ($s) => $s->whereIn('status', [ReceiptCheck::OK, ReceiptCheck::WARNING])->orWhereNotNull('reviewed_at')))
            ->orWhere(fn ($unread) => $unread->whereNotNull('reviewed_at')->where(fn ($k) => $k->whereNull('kind')->orWhere('kind', 'ilegible'))));
    }

    private function assign(Order $order, CompanyAccount $account, ?int $userId, ?CompanyAccount $from = null): void
    {
        $order->forceFill(['payment_account_id' => $account->id, 'payment_account_at' => now()])->saveQuietly();
        OrderActivityLog::create([
            'order_id' => $order->id,
            'user_id' => $userId,
            'action' => 'payment_account',
            'description' => $from
                ? "Cambió la cuenta de pago móvil de «{$from->name}» a «{$account->name}»"
                : "Pago móvil: se asignó la cuenta «{$account->name}»",
            'properties' => ['from' => $from?->id, 'to' => $account->id],
        ]);
    }

    /** Lo que ve el panel de la cuenta de una orden (la plantilla de la agencia y el cuadro de cuentas). */
    public static function present(?CompanyAccount $account): ?array
    {
        return $account ? [
            'id' => $account->id,
            'name' => $account->name,
            'details' => array_values(array_filter((array) $account->details, fn ($d) => is_array($d) && trim((string) ($d['value'] ?? '')) !== '')),
            'is_active' => (bool) $account->is_active,
        ] : null;
    }
}
