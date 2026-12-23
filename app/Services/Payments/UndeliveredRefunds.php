<?php

namespace App\Services\Payments;

use App\Constants\OrderStatus;
use App\Constants\ReturnReasons;
use App\Models\CompanyAccount;
use App\Models\DeliveryCheck;
use App\Models\FinancialAccount;
use App\Models\FinancialTransaction as Tx;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\ReceiptCheck;
use App\Models\ReconciliationItem;
use App\Models\StorefrontOrder;
use App\Models\User;
use App\Services\Finance\CashLedger;
use App\Services\Reconciliation\DayBuilder;
use App\Services\Storefront\PrepaidState;
use App\Support\SchemaCheck;
use Illuminate\Support\Collection;

/**
 * Devolver el dinero de un pedido pagado que no se entregó (dueño, 23/12/2026: «Sí, apruebo la ficha», guias/trabajo/
 * FICHA-DEVOLVER-LO-PAGADO.md, versión 1). La regla en un solo lugar: cuánto pagó de verdad el cliente, si ese dinero llegó,
 * cuánto queda por devolver, quién la puede anotar y qué frena una devolución anotada. La usan OrderRefundController,
 * CancelledLock (no se reabre), OrderController (los pagos no se cambian), BusinessService, PrepaidState y UnreportedSales.
 *
 * Es un order_refunds con el motivo ReturnReasons::UNDELIVERED, que no se elige: el de la cancelación ya está escrito.
 */
final class UndeliveredRefunds
{
    /** Los estados de un pedido que no se entregó. */
    public const STATUSES = [OrderStatus::CANCELADO, OrderStatus::RECHAZADO];

    /** Quién la anota (decisión 1 de la ficha). La anula solo el Admin. */
    public const ROLES = ['Admin', 'Gerente'];

    public const REOPEN_MESSAGE = 'A este cliente ya se le devolvió dinero: el pedido no se puede reabrir, porque saldría sin cobrar. Haz un pedido nuevo.';

    public const PAYMENTS_MESSAGE = 'Este pedido no se entregó y tiene dinero del cliente: solo el Admin y el Gerente cambian sus pagos o borran sus comprobantes.';

    /** Los métodos que se pagan en bolívares: la devolución dice cuántos salieron. */
    public const VES_METHODS = ['Pago móvil', 'Transferencia'];

    /** Si es un pedido original que terminó sin entregarse. */
    public static function applies(Order $order): bool
    {
        return !$order->is_return && !$order->is_exchange && in_array($order->status?->description, self::STATUSES, true);
    }

    /** Las devoluciones vivas de cuando no se entregó. Las de un pedido entregado no cuentan: no frenan nada. */
    public static function live(int $orderId): Collection
    {
        if (!SchemaCheck::hasColumn('order_refunds', 'reason')) {
            return collect();
        }

        return OrderRefund::alive()->where('order_id', $orderId)->where('reason', ReturnReasons::UNDELIVERED)->orderBy('id')->get();
    }

    /** Por qué este pedido no pasa a $target, o null. Vale para todos, también para el Admin: primero se anula la devolución. */
    public static function reopenProblem(Order $order, string $target): ?string
    {
        return !in_array($target, self::STATUSES, true) && self::blocksReopen($order) ? self::REOPEN_MESSAGE : null;
    }

    public static function blocksReopen(Order $order): bool
    {
        return self::applies($order) && self::live((int) $order->id)->isNotEmpty();
    }

    /** Si este usuario no puede cambiar los pagos ni borrar los comprobantes: se perdería cuánto pagó el cliente. */
    public static function locksPayments(?User $user, Order $order): bool
    {
        return self::applies($order) && !in_array($user?->role?->description, self::ROLES, true)
            && (self::live((int) $order->id)->isNotEmpty() || self::paid($order)['lines'] !== []);
    }

    /**
     * Lo que pagó el cliente, línea por línea, con el estado de cada pago:
     * - bank: apareció en el banco; validated: el comprobante se aceptó; no_cash: se aceptó, pero su pago no entra a la caja (no se
     *   sabe la cuenta o es un posible duplicado); no_receipt: lo anotaron sin comprobante;
     * - unchecked: nadie lo comprobó; not_found: no apareció en el banco; not_received: el Admin dijo que no llegó.
     *
     * De dónde sale: lo leído en los comprobantes digitales, sin repetidos; si no se leyó, lo que guardó el formulario; si no, los
     * pagos digitales anotados (con un comprobante, o de una encomienda «Ya pagó»). Nunca el total del pedido ni el efectivo.
     *
     * @return array{lines: list<array>, state: ?string, usd: float, bs: float, bs_usd: float, later: bool}
     */
    public static function paid(Order $order): array
    {
        $order->loadMissing(['payments', 'status']);
        $checks = SchemaCheck::hasTable('receipt_checks')
            ? ReceiptCheck::with('receipt')->where('order_id', $order->id)->orderBy('id')->get()->each(fn (ReceiptCheck $c) => $c->setRelation('order', $order)) : collect();
        $items = SchemaCheck::hasTable('reconciliation_items') && SchemaCheck::hasColumn('reconciliation_items', 'payment_receipt_id')
            ? ReconciliationItem::where('order_id', $order->id)->get() : collect();
        $front = SchemaCheck::hasTable('storefront_orders')
            ? StorefrontOrder::where('order_id', $order->id)->where('payment', StorefrontOrder::PREPAID)->first() : null;
        $digital = $order->payments->filter(fn ($p) => in_array(ReceiptChecker::METHOD_KIND[$p->method] ?? null, DayBuilder::DIGITAL, true));

        $lines = [];
        $read = $checks->filter(fn (ReceiptCheck $c) => in_array($c->kind, DayBuilder::DIGITAL, true) && (float) $c->amount > 0 && !self::repeated($c));
        foreach ($read as $c) {
            $bs = self::isBs($c);
            $rate = $bs ? self::rate($front, $digital) : 1.0;
            $lines[] = self::line($c->kind, $bs ? round($c->amount / $rate, 2) : (float) $c->amount, $bs ? (float) $c->amount : null)
                + self::arrival($order, $c, $items->firstWhere('receipt_check_id', $c->id), $c->kind);
        }
        if ($lines === [] && ($unread = self::unread($order, $checks, $front, $digital)) !== null) {
            $lines = $unread;
            $check = $checks->first(fn (ReceiptCheck $c) => $c->isApproved()) ?? $checks->first();
            foreach ($lines as $i => $line) {
                $lines[$i] += self::arrival($order, $check, $check ? $items->first(fn (ReconciliationItem $it) => $it->receipt_check_id === $check->id
                    || ($it->payment_receipt_id === $check->payment_receipt_id && self::family($it->method) === self::family($line['kind']))) : null, $line['kind']);
            }
        }

        $good = collect($lines)->whereIn('state', ['bank', 'validated', 'no_cash', 'no_receipt']);
        $states = collect($lines)->pluck('state');
        $state = null;
        foreach ($good->isNotEmpty() ? ['no_receipt', 'no_cash', 'validated', 'bank'] : ['not_found', 'unchecked', 'not_received'] as $s) {
            if ($states->contains($s)) {
                $state = $s; // el más delicado manda
                break;
            }
        }

        return ['lines' => $lines, 'state' => $state, 'usd' => round($good->sum('usd'), 2), 'bs' => round($good->sum('bs'), 2),
            'bs_usd' => round($good->whereNotNull('bs')->sum('usd'), 2), 'later' => $good->contains('later', true)];
    }

    /** Todo lo que necesita la ventana, o null si no aplica. Lo manda el servidor: el panel no calcula cuánto se puede devolver. */
    public static function summary(Order $order, ?User $user): ?array
    {
        if (!self::applies($order)) {
            return null;
        }
        $role = $user?->role?->description;
        $paid = self::paid($order);
        $refunded = self::refunded($order);
        $remaining = round(max(0, $paid['usd'] - $refunded), 2);
        $allowed = in_array($role, self::ROLES, true);
        $adminOnly = in_array($paid['state'], ['no_cash', 'no_receipt'], true);
        $blocked = $paid['lines'] !== [] ? self::blocked($order, $paid['state']) : null;

        return [
            'paid' => $paid['lines'] !== [],
            'state' => $paid['state'],
            'lines' => array_map(fn (array $l) => $allowed ? $l : array_diff_key($l, ['check_id' => 1, 'approve_problem' => 1]), $paid['lines']),
            'paid_usd' => $paid['usd'],
            'remaining_usd' => $remaining,
            'refunded_usd' => $refunded,
            // los Bs que pagó por cada dólar: «los mismos bolívares que pagó» (decisión 2)
            'bs_per_usd' => $paid['bs_usd'] > 0 ? $paid['bs'] / $paid['bs_usd'] : null,
            'later' => $paid['later'],
            'blocked' => $blocked,
            'admin_only' => $adminOnly,
            'has_live' => self::live((int) $order->id)->isNotEmpty(),
            'can_register' => $allowed && $paid['lines'] !== [] && $remaining > 0 && $blocked === null && (!$adminOnly || $role === 'Admin'),
            // hay algo que mirar aunque todavía no se pueda anotar (aprobar el comprobante, por ejemplo)
            'can_open' => $allowed && $paid['lines'] !== [] && ($remaining > 0 || $paid['usd'] <= 0
                || collect($paid['lines'])->contains('state', 'unchecked')),
            'can_void' => $role === 'Admin',
            'payer_phone' => $allowed && PayerPhone::stored() ? $order->payments->firstWhere('payer_phone', '!=', null)?->payer_phone : null,
        ];
    }

    /** Lo que se le manda a la agencia o al repartidor (listas y avisos en vivo): sin lo devuelto de un pedido que no se entregó. */
    public static function hideFromField(Order $order, array $data): array
    {
        return array_key_exists('refunded_usd', $data) && self::applies($order) ? ['refunded_usd' => 0] + $data : $data;
    }

    /** Las cuentas de la caja, solo para el Admin (el Gerente no las ve): de dónde puede salir y cuál sale sola con cada método. */
    public static function accounts(?User $user): ?array
    {
        if ($user?->role?->description !== 'Admin') {
            return null;
        }
        $ledger = app(CashLedger::class);

        return [
            'options' => FinancialAccount::where('is_active', true)->where('kind', '!=', FinancialAccount::AGENCY_CASH)
                ->whereIn('currency', CashLedger::OUT_CURRENCIES)->orderBy('name')->get(['id', 'name', 'currency'])->toArray(),
            'by_method' => collect(OrderRefund::METHODS)->mapWithKeys(fn (string $m) => [$m => $ledger->accountForRefundMethod($m)?->id])->all(),
        ];
    }

    /** Lo ya devuelto y no anulado, con lo que se reembolsó cuando estaba entregado. */
    public static function refunded(Order $order): float
    {
        return round((float) OrderRefund::alive()->where('order_id', $order->id)->sum('amount_usd'), 2);
    }

    /** Por qué todavía no se puede anotar, para todos, o null. */
    public static function blocked(Order $order, ?string $state): ?string
    {
        if ($order->unreported_sale_at) {
            return 'Esta venta se le cobró a la agencia porque el cliente sí la recibió: no queda dinero por devolver.';
        }
        if (SchemaCheck::hasTable('delivery_checks') && DeliveryCheck::where('order_id', $order->id)->whereNotNull('alarm_at')
            ->where(fn ($q) => $q->whereNull('decision')->orWhereIn('decision', ['wait', 'delivered', 'charge']))->exists()) {
            return 'El cliente dice que sí lo recibió. Decide primero la posible venta no reportada.';
        }

        return match ($state) {
            'not_found' => 'El pago no apareció en el banco. El Admin lo resuelve primero en «Conciliación».',
            'not_received' => 'En «Conciliación» quedó como «No se recibió»: no hay dinero que devolver.',
            'unchecked' => 'Nadie ha comprobado que el dinero llegó. Revísalo en el banco y aprueba el comprobante.',
            default => null,
        };
    }

    // ---------------------------------------------------------------------------------------------------------------

    /** Sin nada leído: lo que guardó el formulario o los pagos digitales anotados. Null si no hay señal de que haya pagado. */
    private static function unread(Order $order, Collection $checks, ?StorefrontOrder $front, Collection $digital): ?array
    {
        $photo = $checks->contains(fn (ReceiptCheck $c) => $c->kind === null || in_array($c->kind, [...DayBuilder::DIGITAL, 'ilegible'], true));
        if ($front && ($order->prepaid_at || $photo) && (float) $front->total_usd > 0) {
            return [self::line('pago_movil', (float) $front->total_usd, $front->total_bs !== null ? (float) $front->total_bs : null)];
        }
        // El que paga al recibir también tiene pagos anotados: solo valen con una foto o en una encomienda «Ya pagó»
        if ($digital->isEmpty() || (!$photo && !$order->prepaid_at)) {
            return null;
        }

        return $digital->map(function ($p) {
            $kind = ReceiptChecker::METHOD_KIND[$p->method];
            $bs = in_array($kind, CashLedger::VES_KINDS, true) && (float) $p->rate > 0;

            return self::line($kind, (float) $p->amount, $bs ? round($p->amount * $p->rate, 2) : null);
        })->values()->all();
    }

    private static function line(string $kind, float $usd, ?float $bs): array
    {
        return ['kind' => $kind, 'label' => ReceiptChecker::KIND_LABEL[$kind] ?? $kind, 'usd' => round($usd, 2), 'bs' => $bs];
    }

    /** Si ese pago llegó, y si está (o va a estar) en la caja. */
    private static function arrival(Order $order, ?ReceiptCheck $check, ?ReconciliationItem $item, string $kind): array
    {
        $base = ['check_id' => $check?->id, 'approve_problem' => $check ? ReceiptChecker::adminOnlyApproval($check) : null, 'later' => false];
        if ($item?->status === ReconciliationItem::NOT_RECEIVED) {
            return ['state' => 'not_received'] + $base;
        }
        if (in_array($item?->status, ReconciliationItem::RESOLVED, true)) {
            return ['state' => self::inCash($item) ? 'bank' : 'no_cash'] + $base;
        }
        if (in_array($item?->status, ReconciliationItem::UNMATCHED, true)) {
            return ['state' => 'not_found'] + $base;
        }
        if (!$check) {
            return ['state' => 'no_receipt'] + $base;
        }
        if (!$check->isApproved() && !in_array($check->status, [ReceiptCheck::OK, ReceiptCheck::WARNING], true)) {
            return ['state' => 'unchecked'] + $base;
        }
        // el «posible duplicado» y el pago con la tasa rara tampoco valen hasta que alguien los apruebe
        if ((!$check->isApproved() && DayBuilder::isDuplicate($check)) || ($order->prepaid_at && PrepaidState::needsRateApproval((int) $order->id) !== null)) {
            return ['state' => 'unchecked'] + $base;
        }
        if ($item) {
            return ['state' => self::inCash($item) ? 'validated' : 'no_cash'] + $base;
        }
        // Todavía no está en ninguna conciliación: la de hoy se arma mañana a las 06:00
        $account = app(DayBuilder::class)->accountOf($check, $order, $kind);
        $fresh = $check->receipt?->created_at?->gte(now()->subDay()->startOfDay()) ?? false;
        $enters = $fresh && $account?->financial_account_id && !DayBuilder::isDuplicate($check);

        return ['state' => $enters ? 'validated' : 'no_cash', 'later' => (bool) $enters] + $base;
    }

    /** Si su pago está en la caja, o no entra porque ya está en el saldo inicial de su cuenta. */
    private static function inCash(ReconciliationItem $item): bool
    {
        if (Tx::whereNull('voided_at')->where('source_type', 'reconciliation_item')->where('source_id', $item->id)->exists()) {
            return true;
        }
        $account = $item->company_account_id ? CompanyAccount::find($item->company_account_id) : null;
        $cash = $account?->financial_account_id ? FinancialAccount::find($account->financial_account_id) : null;
        $date = ($item->paid_on ?? $item->day?->date)?->toDateString();

        return $cash !== null && $date !== null && $date <= $cash->opening_date->toDateString();
    }

    private static function repeated(ReceiptCheck $check): bool
    {
        // sin duplicate_reason es el mismo pago dos veces en este pedido: cuenta una. Con él, es el «posible duplicado» de otro
        return DayBuilder::isDuplicate($check) && $check->duplicate_reason === null;
    }

    private static function isBs(ReceiptCheck $check): bool
    {
        return $check->currency === 'VES' || ($check->currency === null && in_array($check->kind, CashLedger::VES_KINDS, true));
    }

    /** La tasa con que pagó: la del formulario, que no cambia al volver a guardar los pagos; si no, la del pago anotado. */
    private static function rate(?StorefrontOrder $front, Collection $digital): float
    {
        if ($front && (float) $front->rate > 0) {
            return (float) $front->rate;
        }

        return (float) ($digital->first(fn ($p) => (float) $p->rate > 0 && in_array(ReceiptChecker::METHOD_KIND[$p->method] ?? null, CashLedger::VES_KINDS, true))?->rate
            ?: CashLedger::binanceRate()) ?: 1.0;
    }

    private static function family(?string $kind): ?string
    {
        return in_array($kind, CashLedger::VES_KINDS, true) ? 'bs' : $kind;
    }
}
