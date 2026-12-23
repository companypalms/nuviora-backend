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
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Devolver el dinero de un pedido pagado que no se entregó (dueño, 23/12/2026: «Sí, apruebo la ficha», guias/trabajo/
 * FICHA-DEVOLVER-LO-PAGADO.md, versión 1). La regla en un solo lugar: cuánto pagó de verdad el cliente, si ese dinero llegó,
 * cuánto queda por devolver, quién la puede anotar y qué frena una devolución anotada. La usan OrderRefundController,
 * CancelledLock (no se reabre), OrderController (los pagos no se cambian), BusinessService, PrepaidState y UnreportedSales.
 *
 * Versión 2 («que no se olvide»): lo que falta por devolver (debt), la lista de «Tu día» (waiting) y «No hay más que devolver» (closed).
 *
 * Es un order_refunds con el motivo ReturnReasons::UNDELIVERED, que no se elige: el de la cancelación ya está escrito.
 */
final class UndeliveredRefunds
{
    /** Los estados de un pedido que no se entregó. */
    public const STATUSES = [OrderStatus::CANCELADO, OrderStatus::RECHAZADO];

    /** Quién la anota (decisión 1 de la ficha). La anula solo el Admin. */
    public const ROLES = ['Admin', 'Gerente'];

    public const CASH_MESSAGE = 'Los pagos de este pedido están anotados en efectivo y el comprobante es de otro método. Corrige primero los pagos del pedido y después aprueba el comprobante.';

    public const REOPEN_MESSAGE = 'A este cliente ya se le devolvió dinero: el pedido no se puede reabrir, porque saldría sin cobrar. Haz un pedido nuevo.';

    public const CLOSED_MESSAGE = 'Este pedido quedó como «No hay más que devolver»: no se puede reabrir, porque diría que ya pagó. Primero el Admin lo deshace en «Devoluciones», en la ventana del pedido.';

    public const PAYMENTS_MESSAGE = 'Este pedido no se entregó y tiene dinero del cliente: solo el Admin y el Gerente cambian sus pagos o borran sus comprobantes.';

    /** Quién la ve: ni la agencia, ni el repartidor, ni el operador logístico (la ficha: «Nada»). */
    public const VIEWERS = ['Admin', 'Gerente', 'Master', 'Vendedor'];

    /** Los métodos que se pagan en bolívares: la devolución dice cuántos salieron. */
    public const VES_METHODS = ['Pago móvil', 'Transferencia'];

    /** Si es un pedido original que terminó sin entregarse. */
    public static function applies(Order $order): bool
    {
        return !$order->is_return && !$order->is_exchange && in_array($order->status?->description, self::STATUSES, true);
    }

    public static function visibleTo(?User $user): bool
    {
        return in_array($user?->role?->description, self::VIEWERS, true);
    }

    /** Las devoluciones vivas de cuando no se entregó. Las de un pedido entregado no cuentan: no frenan nada. */
    public static function live(int $orderId, bool $locked = false): Collection
    {
        if (!SchemaCheck::hasColumn('order_refunds', 'reason')) {
            return collect();
        }

        return OrderRefund::alive()->where('order_id', $orderId)->where('reason', ReturnReasons::UNDELIVERED)
            ->when($locked, fn ($q) => $q->lockForUpdate())->orderBy('id')->get();
    }

    /** Por qué este pedido no pasa a $target, o null. Vale para todos, también para el Admin: primero se anula la devolución. */
    public static function reopenProblem(Order $order, string $target): ?string
    {
        if (in_array($target, self::STATUSES, true) || !self::blocksReopen($order)) {
            return null;
        }

        return self::live((int) $order->id)->isNotEmpty() ? self::REOPEN_MESSAGE : self::CLOSED_MESSAGE;
    }

    /** $locked: dentro de una transacción larga («Reabrir jornada»), lee lo último guardado y no lo que había cuando empezó. */
    public static function blocksReopen(Order $order, bool $locked = false): bool
    {
        return self::applies($order) && (self::live((int) $order->id, $locked)->isNotEmpty() || self::closed($order, $locked) !== null);
    }

    /**
     * «No hay más que devolver» (el comprobante era falso, ya se le había devuelto…): cuándo, quién y por qué, o null. Mientras esté, el
     * pedido no se reabre: seguiría diciendo «Ya pagó, no cobrar». Siempre lee lo guardado, no lo que traiga el pedido.
     *
     * @return ?array{at: string, by: ?string, reason: string}
     */
    public static function closed(Order $order, bool $locked = false): ?array
    {
        if (!SchemaCheck::hasColumn('orders', 'refund_closed_at')) {
            return null;
        }
        $row = DB::table('orders')->where('id', $order->id)->when($locked, fn ($q) => $q->lockForUpdate())->first(['refund_closed_at', 'refund_closed_by', 'refund_closed_reason']);

        return $row?->refund_closed_at ? ['at' => Carbon::parse($row->refund_closed_at)->toDateString(),
            'by' => $row->refund_closed_by ? User::whereKey($row->refund_closed_by)->value('names') : null, 'reason' => (string) $row->refund_closed_reason] : null;
    }

    /** Si la venta no lleva devolución: se le cobró a la agencia, o el cliente dice que sí lo recibió y falta decidirlo. */
    private static function saleProblem(Order $order): ?string
    {
        if ($order->unreported_sale_at) {
            return 'Esta venta se le cobró a la agencia porque el cliente sí la recibió: no queda dinero por devolver.';
        }
        if (SchemaCheck::hasTable('delivery_checks') && DeliveryCheck::where('order_id', $order->id)->whereNotNull('alarm_at')
            ->where(fn ($q) => $q->whereNull('decision')->orWhereIn('decision', ['wait', 'delivered', 'charge']))->exists()) {
            return 'El cliente dice que sí lo recibió. Decide primero la posible venta no reportada.';
        }

        return null;
    }

    /**
     * Lo que falta por devolver, o null si nada. Sirve también antes de cancelar (el aviso de la ventana): no mira el estado del pedido.
     * - owed: ese dinero llegó y falta devolverlo;
     * - check: nadie ha comprobado que llegó (sin revisar, no apareció en el banco, o anotado sin comprobante): «Revisa si pagó».
     * Se separa pago por pago: lo que llegó por un lado y la duda por otro. Lo ya devuelto baja primero lo que llegó y, si sobra, la duda.
     * doubt_usd: además, cuánto falta por comprobar cuando una parte llegó y la otra no se sabe. Un «No se recibió» no cuenta.
     * not_found: ya se buscó y no apareció en el banco: se resuelve en «Conciliación».
     *
     * @return ?array{kind: string, usd: float, doubt_usd: float, not_found: bool}
     */
    public static function debt(Order $order, ?array $paid = null): ?array
    {
        if ($order->is_return || $order->is_exchange) {
            return null;
        }
        $paid ??= self::paid($order);
        if ($paid['lines'] === [] || self::closed($order) !== null || self::saleProblem($order) !== null) {
            return null;
        }
        $lines = collect($paid['lines']);
        $arrived = (float) $lines->whereIn('state', ['bank', 'validated', 'no_cash'])->sum('usd');
        // anotado sin comprobante también es duda: lo puede devolver el Admin, pero nadie ha visto que ese dinero llegó
        $unsure = (float) $lines->whereIn('state', ['no_receipt', 'unchecked', 'not_found'])->sum('usd');
        $back = self::refunded($order);
        $left = round(max(0, $arrived - $back), 2);
        $doubt = round(max(0, $unsure - max(0, $back - $arrived)), 2);
        if ($left > 0) {
            return ['kind' => 'owed', 'usd' => $left, 'doubt_usd' => $doubt, 'not_found' => false];
        }

        return $doubt > 0 ? ['kind' => 'check', 'usd' => $doubt, 'doubt_usd' => 0.0, 'not_found' => $paid['state'] === 'not_found'] : null;
    }

    /**
     * Los pedidos «Cancelado» o «Rechazado» con dinero del cliente por devolver o por comprobar, para «Tu día»: todos, también los de
     * antes (decisión 4), primero los que ya se sabe que se deben y, en cada grupo, el que más lleva esperando.
     *
     * @return list<array{id: int, name: string, kind: string, usd: float, doubt_usd: float, not_found: bool, days: int, product: string}>
     */
    public static function waiting(): array
    {
        $closed = DB::table('statuses')->whereIn('description', self::STATUSES)->pluck('id')->all();
        $orders = Order::with(['status', 'payments'])->whereIn('status_id', $closed)
            ->where(fn ($q) => $q->whereNull('is_return')->orWhere('is_return', false))->where(fn ($q) => $q->whereNull('is_exchange')->orWhere('is_exchange', false))
            ->when(SchemaCheck::hasColumn('orders', 'refund_closed_at'), fn ($q) => $q->whereNull('refund_closed_at'))
            ->where(fn ($q) => $q->whereNotNull('prepaid_at')
                ->when(SchemaCheck::hasTable('receipt_checks'), fn ($w) => $w->orWhereIn('id', ReceiptCheck::query()->select('order_id')))
                ->when(SchemaCheck::hasColumn('orders', 'courier_shipment'), fn ($w) => $w->orWhere(fn ($c) => $c->where('courier_shipment', true)->whereHas('payments'))))
            ->get();
        $rows = [];
        foreach ($orders as $order) {
            try {
                if ($debt = self::debt($order)) {
                    $rows[$order->id] = ['id' => (int) $order->id, 'name' => (string) $order->name] + $debt;
                }
            } catch (\Throwable $e) {
                report($e); // uno que no se pudo leer no esconde a los demás
            }
        }
        if ($rows === []) {
            return [];
        }
        // desde cuándo no se va a entregar: cuándo entró a esos estados (pasar de «Rechazado» a «Cancelado» no reinicia la cuenta)
        $since = !SchemaCheck::hasTable('order_tracking_comprehensive_logs') ? collect() : DB::table('order_tracking_comprehensive_logs')
            ->whereIn('order_id', array_keys($rows))->whereIn('to_status_id', $closed)->where(fn ($q) => $q->whereNull('from_status_id')->orWhereNotIn('from_status_id', $closed))
            ->groupBy('order_id')->selectRaw('order_id, MAX(created_at) AS at')->pluck('at', 'order_id');
        $products = DB::table('order_products as op')->join('products as p', 'p.id', '=', 'op.product_id')->whereIn('op.order_id', array_keys($rows))->orderBy('op.id')
            ->get(['op.order_id', DB::raw('COALESCE(p.showable_name, p.title, p.name) AS product')])->unique('order_id')->pluck('product', 'order_id');
        foreach ($orders->whereIn('id', array_keys($rows)) as $order) {
            $at = Carbon::parse($since[$order->id] ?? $order->cancelled_at ?? $order->updated_at ?? $order->created_at ?? now());
            $rows[$order->id] += ['days' => max(0, (int) floor($at->diffInDays(now()))), 'product' => (string) ($products[$order->id] ?? '')];
        }

        return collect($rows)->sortBy([fn ($a, $b) => ($a['kind'] !== 'owed') <=> ($b['kind'] !== 'owed'), fn ($a, $b) => $b['days'] <=> $a['days']])->values()->all();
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
     * pagos digitales anotados (con un comprobante o de una encomienda). Si pagó por dos vías y una no se leyó, esa sale de lo anotado. Nunca el total del pedido ni el efectivo.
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
        $used = []; // cada fila de «Conciliación» vale para un solo pago
        $read = $checks->filter(fn (ReceiptCheck $c) => in_array($c->kind, DayBuilder::DIGITAL, true) && (float) $c->amount > 0 && !self::repeated($c));
        foreach ($read as $c) {
            $bs = self::isBs($c);
            $rate = $bs ? self::rate($front, $digital) : 1.0;
            $item = self::itemOf($items, $c, $c->kind, $used);
            $used[] = $item?->id;
            $lines[] = self::line($c->kind, $bs ? round($c->amount / $rate, 2) : (float) $c->amount, $bs ? (float) $c->amount : null)
                + self::arrival($order, $c, $item, $c->kind);
        }
        // lo que no se pudo leer: todo el pago, o la otra parte de uno que se hizo por dos vías
        $photos = $checks->filter(fn (ReceiptCheck $c) => !$read->contains('id', $c->id) && !self::repeated($c)
            && ($c->kind === null || in_array($c->kind, [...DayBuilder::DIGITAL, 'ilegible', 'otro'], true)));
        $unread = $lines === [] ? self::unread($order, $photos, $front, $digital) : self::otherWay($order, $lines, $photos, $items, $digital);
        $mine = []; // sin leer, «Conciliación» tiene una sola fila para todos los pagos de esa vía: vale para cada uno de ellos
        foreach ($unread as $line) {
            $family = self::family($line['kind']);
            $same = fn (ReceiptCheck $c) => in_array($c->kind, DayBuilder::DIGITAL, true) && self::family($c->kind) === $family;
            // primero la foto ya aprobada de esa vía, después la aprobada que no se sabe de cuál es, y luego la que nadie aprobó
            $check = $photos->first(fn (ReceiptCheck $c) => $c->isApproved() && $same($c))
                ?? $photos->first(fn (ReceiptCheck $c) => $c->isApproved() && !in_array($c->kind, DayBuilder::DIGITAL, true))
                ?? $photos->first($same) ?? $photos->first(fn (ReceiptCheck $c) => $c->isApproved()) ?? $photos->first();
            $item = self::itemOf($items, $check, $line['kind'], [...$used, ...array_values(array_diff_key($mine, [$family => 1]))]);
            $mine[$family] = $item?->id;
            $lines[] = $line + self::arrival($order, $check, $item, $line['kind']);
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
        $closed = self::closed($order);
        $blocked = $paid['lines'] !== [] ? ($closed ? 'Quedó como «No hay más que devolver». Si hay que devolverle, el Admin lo deshace primero.' : self::blocked($order, $paid['state'])) : null;
        $debt = $closed ? null : self::debt($order, $paid);
        // «Aprobar» no sirve si los pagos quedaron anotados en efectivo (regla 106): se dice antes de que lo toque
        $cash = ReceiptChecker::cashOnly($order, true);
        $lines = array_map(fn (array $l) => match (true) {
            !$allowed => array_diff_key($l, ['check_id' => 1, 'approve_problem' => 1]),
            $cash => ['approve_problem' => self::CASH_MESSAGE] + $l,
            default => ['approve_problem' => $role === 'Admin' ? null : $l['approve_problem']] + $l,
        }, $paid['lines']);
        $bsBack = (float) OrderRefund::alive()->where('order_id', $order->id)->where('currency', 'VES')->sum('amount_usd');

        return [
            'paid' => $paid['lines'] !== [],
            'state' => $paid['state'],
            'lines' => $lines,
            'paid_usd' => $paid['usd'],
            'remaining_usd' => $remaining,
            'refunded_usd' => $refunded,
            // los Bs que pagó por cada dólar: «los mismos bolívares que pagó» (decisión 2)
            'bs_per_usd' => $paid['bs_usd'] > 0 ? $paid['bs'] / $paid['bs_usd'] : null,
            // cuánto pagó en Bs y cuántos dólares de eso faltan: si parte la pagó en dólares, los Bs no se ponen solos por todo
            'paid_bs' => $paid['bs'],
            'paid_bs_usd' => $paid['bs_usd'],
            'bs_left_usd' => round(max(0, $paid['bs_usd'] - $bsBack), 2),
            'later' => $paid['later'],
            'blocked' => $blocked,
            'admin_only' => $adminOnly,
            'has_live' => self::live((int) $order->id)->isNotEmpty(),
            'can_register' => $allowed && $paid['lines'] !== [] && $remaining > 0 && $blocked === null && (!$adminOnly || $role === 'Admin'),
            // hay algo que mirar aunque todavía no se pueda anotar (aprobar el comprobante, por ejemplo)
            'can_open' => $allowed && !$closed && $paid['lines'] !== [] && ($remaining > 0 || $paid['usd'] <= 0
                || collect($paid['lines'])->contains('state', 'unchecked')),
            'can_void' => $role === 'Admin',
            // versión 2: lo que falta (por devolver o por comprobar), la última fecha y «No hay más que devolver»
            'debt' => $debt,
            // charged: la venta se le cobró a la agencia; undecided: el cliente dice que sí lo recibió y falta decidirlo
            'sale' => $order->unreported_sale_at ? 'charged' : (self::saleProblem($order) !== null ? 'undecided' : null),
            'last_refund_on' => self::live((int) $order->id)->max(fn (OrderRefund $r) => $r->refunded_at?->toDateString()),
            'closed' => $closed,
            'can_close' => $allowed && $debt !== null && SchemaCheck::hasColumn('orders', 'refund_closed_at'),
            'can_undo_close' => $role === 'Admin' && $closed !== null,
            'payer_phone' => $allowed && PayerPhone::stored() ? $order->payments->firstWhere('payer_phone', '!=', null)?->payer_phone : null,
        ];
    }

    /** El pedido que se le responde a quien no la ve: sin lo devuelto. Solo en la respuesta: no queda como un cambio por guardar. */
    public static function hideFrom(?User $user, Order $order): Order
    {
        if ((float) $order->refunded_usd > 0 && !self::visibleTo($user) && self::applies($order->loadMissing('status'))) {
            $order->setAttribute('refunded_usd', 0)->syncOriginalAttribute('refunded_usd');
        }

        return $order;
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
        if ($sale = self::saleProblem($order)) {
            return $sale;
        }

        return match ($state) {
            'not_found' => 'El pago no apareció en el banco. El Admin lo resuelve primero en «Conciliación».',
            'not_received' => 'En «Conciliación» quedó como «No se recibió»: no hay dinero que devolver.',
            'unchecked' => 'Nadie ha comprobado que el dinero llegó. Revísalo en el banco y aprueba el comprobante.',
            default => null,
        };
    }

    // ---------------------------------------------------------------------------------------------------------------

    /** Sin nada leído: lo que guardó el formulario o los pagos digitales anotados. Vacío si no hay señal de que haya pagado. */
    private static function unread(Order $order, Collection $photos, ?StorefrontOrder $front, Collection $digital): array
    {
        $photo = $photos->contains(fn (ReceiptCheck $c) => $c->kind !== 'otro' || $c->isApproved());
        if ($front && ($order->prepaid_at || $photo) && (float) $front->total_usd > 0) {
            return [self::line('pago_movil', (float) $front->total_usd, $front->total_bs !== null ? (float) $front->total_bs : null)];
        }

        // El que paga al recibir también tiene pagos anotados: solo valen con una foto o en una encomienda (se paga antes)
        return $photo || $order->prepaid_at || $order->courier_shipment ? $digital->map(fn ($p) => self::noted($p))->values()->all() : [];
    }

    /**
     * La otra parte del pago cuando una se leyó y la otra no: los pagos digitales anotados de otra vía, con su foto, su fila en
     * «Conciliación» o en una encomienda. Nunca más de lo anotado: si el método anotado no es el de la foto, no se cuenta dos veces.
     */
    private static function otherWay(Order $order, array $lines, Collection $photos, Collection $items, Collection $digital): array
    {
        $families = array_map(fn (array $l) => self::family($l['kind']), $lines);
        $sum = array_sum(array_column($lines, 'usd'));
        $limit = (float) $digital->sum('amount') * 1.05;
        $out = [];
        foreach ($digital as $p) {
            $line = self::noted($p);
            $family = self::family($line['kind']);
            $sign = $order->courier_shipment || $photos->contains(fn (ReceiptCheck $c) => $c->kind !== 'otro' || $c->isApproved())
                || $items->contains(fn (ReconciliationItem $it) => $it->receipt_check_id === null && self::family($it->method) === $family);
            if ($sign && !in_array($family, $families, true) && $sum + $line['usd'] <= $limit) {
                $out[] = $line;
                $sum += $line['usd'];
            }
        }

        return $out;
    }

    /** Un pago digital anotado en el pedido, como línea. */
    private static function noted(object $payment): array
    {
        $kind = ReceiptChecker::METHOD_KIND[$payment->method];
        $bs = in_array($kind, CashLedger::VES_KINDS, true) && (float) $payment->rate > 0;

        return self::line($kind, (float) $payment->amount, $bs ? round($payment->amount * $payment->rate, 2) : null);
    }

    /**
     * La fila de «Conciliación» de este pago: la de su comprobante; si se leyó después o se borró, la que quedó sin él (así un «No se
     * recibió» no se pierde). Como DayBuilder::oncePerPayment: lo que el Admin resolvió a mano ese día vale también para la foto nueva.
     */
    private static function itemOf(Collection $items, ?ReceiptCheck $check, string $kind, array $used): ?ReconciliationItem
    {
        $free = $items->reject(fn (ReconciliationItem $it) => in_array($it->id, $used, true));
        $loose = $free->filter(fn (ReconciliationItem $it) => $it->receipt_check_id === null && self::family($it->method) === self::family($kind));
        $day = $check?->receipt?->created_at?->toDateString();

        return ($check ? $free->firstWhere('receipt_check_id', $check->id) ?? $loose->firstWhere('payment_receipt_id', $check->payment_receipt_id) : null)
            ?? $loose->first(fn (ReconciliationItem $it) => !$check || (in_array($it->status, ReconciliationItem::MANUAL, true) && $it->day?->date?->toDateString() === $day));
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
        // la misma duda que frena una entrega (la cuenta, el monto o una foto que no se ve bien): primero alguien mira el banco
        if (!$check->isApproved() && ReceiptChecker::doubtful($check)) {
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
        // el pago móvil y la transferencia son siempre bolívares, aunque la IA lea «USD» en la foto: 800 Bs no son $800
        return in_array($check->kind, CashLedger::VES_KINDS, true) || $check->currency === 'VES';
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

    /** La tasa con que se pagó, para volver a guardar los pagos de un pedido sin entregar con otro método en bolívares. Null si no se sabe. */
    public static function paidRate(Order $order): ?float
    {
        $front = SchemaCheck::hasTable('storefront_orders') ? (float) StorefrontOrder::where('order_id', $order->id)->where('payment', StorefrontOrder::PREPAID)->value('rate') : 0.0;

        return ($front ?: (float) $order->payments()->where('rate', '>', 0)->orderBy('id')->value('rate')) ?: null;
    }

    private static function family(?string $kind): ?string
    {
        return in_array($kind, CashLedger::VES_KINDS, true) ? 'bs' : $kind;
    }
}
