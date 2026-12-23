<?php

namespace App\Services\Payments;

use App\Models\Order;
use App\Models\ReceiptCheck;
use App\Models\SalesGroup;
use App\Models\StorefrontOrder;
use App\Services\Orders\ChangeRules;
use App\Services\Storefront\PrepaidState;
use App\Services\Storefront\StorefrontRules;
use Illuminate\Database\Eloquent\Builder;

/**
 * Las tres colas de "Por aprobar" en un solo lugar: comprobantes que la IA no pudo confirmar, vueltos de agencia por
 * validar y vueltos por pagar. Las usan sus páginas y el calendario del dueño (cuántos hay hoy), así los números son
 * siempre los mismos.
 *
 * `.234` (dueño, 14/12/2026): entran también los «Revisando» atascados (dinero-2); counts() separa lo que frena una entrega
 * de lo que solo avisa (dinero-16), cuántos «Sin revisar» manda «Revisar otra vez todos» (dinero-3) y los pedidos del
 * formulario con la tasa rara que esperan que el Admin apruebe su pago (rate_holds; la decisión del dueño).
 */
class ApprovalQueues
{
    /** No cuadra, no se lee, dudoso o no se pudo revisar. */
    public const RECEIPT_STATUSES = [ReceiptCheck::FAIL, ReceiptCheck::UNREADABLE, ReceiptCheck::WARNING, ReceiptCheck::ERROR];

    /** Un vuelto por validar deja de esperar cuando la orden se cierra. */
    public const CHANGE_CLOSED = ['Entregado', 'Cancelado', 'Rechazado'];

    /** Lo más que lista «Por aprobar» › «Comprobantes» y lo más que manda «Revisar otra vez todos». */
    public const MAX_RECEIPTS = 200;

    /**
     * Comprobantes sin revisar de órdenes que no se cancelaron ni se rechazaron: los de las últimas 2 semanas y, revisión del plan
     * .234 (15/12/2026), los más viejos de un pedido que todavía no se entregó (en «enforce» siguen frenando su entrega: si no
     * estuvieran aquí, nadie los vería).
     * Efectivo sin validar, regla 106 (dueño, 17/12/2026): sin los de un pedido pagado solo en efectivo (con agencia, también en euros)
     * (ReceiptChecker::whereNotCashOnly, con los pagos de ahora). Así tampoco cuentan en «Tu día», en «Revisar otra vez todos» ni
     * en «La IA falló N veces hoy», que usan esta misma cola. Si el pedido deja de ser solo en efectivo, vuelven solos.
     */
    public function receipts(): Builder
    {
        return ReceiptCheck::query()
            // .234 (dinero-2): también los «Revisando» atascados (5 minutos en la fila de siempre; 30 en la de «Revisar otra vez»)
            ->where(fn ($q) => $q->whereIn('status', self::RECEIPT_STATUSES)
                ->orWhere(fn ($p) => $p->where('status', ReceiptCheck::PENDING)->where(fn ($s) => $s
                    ->where(fn ($d) => $d->whereNull('retry_queued_at')->where('updated_at', '<=', now()->subMinutes(ReceiptChecker::STUCK_MINUTES)))
                    ->orWhere('retry_queued_at', '<=', now()->subMinutes(ReceiptChecker::RETRY_LINE_MINUTES)))))
            ->whereNull('reviewed_at')
            ->where(fn ($q) => $q->where('created_at', '>=', now()->subDays(14))
                ->orWhereHas('order', fn ($o) => $o->whereDoesntHave('status', fn ($s) => $s->where('description', 'Entregado'))))
            ->whereHas('order', fn ($q) => $q->whereDoesntHave('status', fn ($s) => $s->whereIn('description', ['Cancelado', 'Rechazado'])))
            ->whereHas('order', fn ($q) => ReceiptChecker::whereNotCashOnly($q));
    }

    /**
     * .234 (dinero-2): los comprobantes que llevan más de $minutes minutos «Revisando» en la fila de siempre (sin
     * aprobar, de los últimos 14 días): «El lector de comprobantes no está corriendo». Los de la fila de «Revisar otra vez» no
     * cuentan: el aviso habla del lector de siempre.
     *
     * @return list<array{order: string, since: string}>
     */
    public function stuckReceipts(int $minutes): array
    {
        return ReceiptCheck::query()
            ->where('status', ReceiptCheck::PENDING)
            ->whereNull('retry_queued_at')
            ->where('updated_at', '<=', now()->subMinutes($minutes))
            ->whereNull('reviewed_at')
            ->where('created_at', '>=', now()->subDays(14))
            ->whereHas('order', fn ($q) => $q->whereDoesntHave('status', fn ($s) => $s->whereIn('description', ['Cancelado', 'Rechazado'])))
            ->with('order:id,name')
            ->orderBy('updated_at')
            ->limit(50)
            ->get()
            ->map(fn (ReceiptCheck $c) => ['order' => $c->order?->name ?? "#{$c->order_id}", 'since' => $c->updated_at->setTimezone(config('app.timezone'))->format('H:i')])
            ->all();
    }

    /**
     * .234, la decisión del dueño (14/12/2026): los pedidos del formulario con la tasa rara cuyo pago todavía no aprobó el
     * Admin, que no se entregaron, cancelaron ni rechazaron. Revisión de la .234 (15/12/2026): sin corte de fecha, porque el
     * freno de «Entregado» no lo tiene (un pedido pagado que esperó stock más de 14 días seguía frenado sin que «Tu día» lo dijera).
     */
    public function rateHolds(): int
    {
        return $this->rateHeldOrders()->count();
    }

    /**
     * Revisión de la .234: esos mismos pedidos, con su orden (el número que «Tu día» muestra: «Pedidos del formulario» solo
     * lista los últimos 30), del más viejo al más nuevo.
     *
     * @return \Illuminate\Support\Collection<int, StorefrontOrder>
     */
    public function rateHeldOrders(): \Illuminate\Support\Collection
    {
        return StorefrontOrder::query()
            ->where('payment', StorefrontOrder::PREPAID)->whereNotNull('order_id')->whereNotNull('system_rate')
            ->whereHas('order', fn ($q) => $q->whereNotNull('prepaid_at')
                ->whereDoesntHave('status', fn ($s) => $s->whereIn('description', ['Entregado', 'Cancelado', 'Rechazado'])))
            ->with('order:id,name')
            ->orderBy('id')
            ->get()
            ->filter(fn (StorefrontOrder $f) => StorefrontRules::rateOff($f->rate, $f->system_rate) && !PrepaidState::rateApproved((int) $f->order_id, $f))
            ->values();
    }

    /**
     * Las órdenes que pueden tener un vuelto de agencia por validar (pago mixto, la agencia da vuelto, orden abierta). Cuáles
     * lo esperan de verdad lo dice ChangeRules::needsApproval (si ya se validó para estos mismos pagos, no).
     */
    public function changesToValidate(): Builder
    {
        return Order::query()
            ->whereIn('change_covered_by', ['agency', 'partial'])
            ->where('change_amount_agency', '>', 0)
            ->whereHas('payments', fn ($q) => $q->whereIn('method', ChangeRules::CASH_METHODS))
            ->whereHas('payments', fn ($q) => $q->whereNotIn('method', ChangeRules::CASH_METHODS))
            ->whereDoesntHave('status', fn ($q) => $q->whereIn('description', self::CHANGE_CLOSED));
    }

    /**
     * Vueltos por pagar: órdenes entregadas con vuelto a cargo de la empresa que todavía no tienen el comprobante del vuelto.
     * Con un grupo, solo las de sus vendedoras (lo que ve la líder).
     */
    public function vueltosToPay(?SalesGroup $group = null): Builder
    {
        return Order::whereHas('status', fn ($q) => $q->where('description', 'Entregado'))
            ->whereIn('change_covered_by', ['company', 'partial'])
            ->where('change_amount_company', '>', 0)
            ->where(function ($q) {
                // No tiene extra o tiene extra pero sin recibo
                $q->whereDoesntHave('changeExtra')
                    ->orWhereHas('changeExtra', fn ($sq) => $sq->whereNull('change_receipt')->orWhere('change_receipt', ''));
            })
            ->when($group, fn ($q) => $q->whereIn('agent_id', $group->openMembers()->pluck('user_id')));
    }

    /**
     * Cuántos hay en cada cola ahora (lo que ve administración). .234: los comprobantes, también separados en los que
     * frenan una entrega y los que solo avisan (sin los de un pedido con la tasa rara, que van en rate_holds para no contarlos
     * dos veces), los «Sin revisar» que manda «Revisar otra vez todos» y el modo de la revisión.
     */
    public function counts(): array
    {
        $queue = $this->receipts()->with(['order.status', 'order.payments:id,order_id,method'])->get();
        $rated = $queue->filter(fn (ReceiptCheck $c) => self::rateHeld($c));
        $rest = $queue->diffKeys($rated);
        $blocking = $rest->filter(fn (ReceiptCheck $c) => ReceiptChecker::blocksDelivery($c, false))->count();
        $held = $this->safeRateHolds();

        return [
            'receipts' => $queue->count(),
            'receipts_blocking' => $blocking,
            'receipts_notice' => $rest->count() - $blocking,
            'receipts_retryable' => $queue->where('status', ReceiptCheck::ERROR)->count(),
            'mode' => ReceiptChecker::mode(),
            'rate_holds' => $held->count(),
            // revisión de la .234: sus números, para «Tu día» (hasta 10)
            'rate_hold_orders' => $held->take(10)->map(fn (StorefrontOrder $f) => $f->order?->name ?? "#{$f->order_id}")->all(),
            'to_validate' => $this->changesToValidate()->get()->filter(fn (Order $o) => ChangeRules::needsApproval($o))->count(),
            'to_pay' => $this->vueltosToPay()->count(),
        ];
    }

    /**
     * .234: el comprobante es de un pedido del formulario con la tasa rara que todavía frena «Entregado» (sin entregar y
     * sin que el Admin apruebe el pago). Uno ya entregado antes de esta versión (la .223 lo dejaba) ya no frena nada: cuenta como
     * cualquier otro. La orden tiene que venir con su estado.
     */
    public static function rateHeld(ReceiptCheck $check): bool
    {
        $order = $check->order;

        return $order && $order->prepaid_at && !$order->is_return && !$order->is_exchange
            && $order->status?->description !== 'Entregado'
            && PrepaidState::needsRateApproval((int) $check->order_id) !== null;
    }

    /** Sin las tablas del formulario (una base a medias en una prueba), ninguno. */
    private function safeRateHolds(): \Illuminate\Support\Collection
    {
        try {
            return $this->rateHeldOrders();
        } catch (\Throwable $e) {
            report($e);

            return collect();
        }
    }
}
