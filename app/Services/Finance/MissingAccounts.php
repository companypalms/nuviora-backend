<?php

namespace App\Services\Finance;

use App\Constants\OrderStatus;
use App\Models\FinancialAccount;
use App\Models\FinancialAuditLog;
use App\Models\FinancialTransaction as Tx;
use App\Models\Order;
use App\Models\RiderPayout;
use App\Models\Status;
use App\Models\User;
use App\Services\Calendar\Calendar;
use App\Services\EarningsService;
use App\Services\Logistics\RiderPay;
use App\Services\Metrics\PersonName;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Plan «.237» (dinero-9 y dinero-13): lo que salió de la caja sin que la caja sepa de qué cuenta, para que el Admin la diga.
 * - «Vueltos sin cuenta»: los vueltos de la empresa de órdenes entregadas después del arranque de la caja que no salen de
 *   ninguna cuenta («Dólares efectivo», pago móvil cuando sus cuentas van a cuentas de la caja distintas, o sin decir por
 *   dónde, como los de la app del repartidor). Cada uno dice si ya se le devolvió al cliente (tiene su comprobante).
 * - «Pagos a repartidores sin cuenta»: lo que la operadora le pagó a un repartidor propio (regla 50).
 * Lo leen Finanzas › «Caja» y la tarea de «Tu día», así las dos cuentan lo mismo. Al elegir la cuenta, en bolívares, los Bs
 * quedan fijos (los escritos, o a la tasa de ese momento) para que la pasada de la noche no los cambie.
 *
 * Fuera de aquí (la respuesta recomendada al dueño: en una versión chica aparte, justo después): el efectivo que la caja del
 * centro le entrega al Admin («Me lo entregaron», center_cash_movements) todavía no entra a la caja. Haría falta: sus cuentas
 * (dólares y bolívares) y su tasa en center_cash_movements; CashLedger::syncCenterCash con dos patas internas, como «Liquidar
 * efectivo» (sale de «Efectivo pendiente — repartidores propios» y entra a la cuenta elegida), incluido en resyncAll; una
 * tercera lista aquí («Efectivo del centro sin cuenta») con su ruta solo del Admin, su tarjeta en «Caja» y su parte en la tarea
 * de «Tu día».
 */
class MissingAccounts
{
    /** Cuántos de cada uno se listan en «Tu día» (el total se dice aparte). */
    public const CALENDAR_LIMIT = 20;

    private const EUROS = 'Esa cuenta es en euros: elige una en dólares, USDT o bolívares.';

    public function __construct(private CashLedger $ledger)
    {
    }

    /**
     * Los vueltos de la empresa que no salen de ninguna cuenta, del más viejo al más nuevo.
     *
     * @return Collection<int, array{order_id: int, order: ?string, amount_usd: float, method: string, delivered_on: string, paid: bool}>
     */
    public function changes(): Collection
    {
        $after = Carbon::parse(CashLedger::startDate())->addDay()->toDateString();

        return Order::with(['payments', 'changeExtra'])
            ->where('status_id', $this->deliveredId())->where('delivered_at', '>=', $after)
            ->whereIn('change_covered_by', ['company', 'partial'])
            ->where(fn ($q) => $q->where('change_amount_company', '>', 0)->orWhere('change_amount', '>', 0))
            ->whereNotIn('id', Tx::whereNull('voided_at')->where('source_type', 'order')->where('leg', 'change')->select('source_id'))
            ->orderBy('delivered_at')->orderBy('id')
            ->get()
            ->map(function (Order $o) {
                $cash = EarningsService::orderCash($o, 1, 1);
                $change = round((float) $cash['change_company'], 2);
                // Lo que sale solo (un método con una sola cuenta) se pone al día en el minuto siguiente: no falta nada
                if ($change <= 0.005 || $this->ledger->changeAccountOf($o, $cash['method_company'] ?? null)) {
                    return null;
                }

                return [
                    'order_id' => $o->id,
                    'order' => $o->name,
                    'amount_usd' => $change,
                    'method' => self::methodLabel($cash['method_company'] ?? null),
                    'delivered_on' => Carbon::parse($o->delivered_at)->toDateString(),
                    // La misma regla de «Por aprobar» › «Vueltos por pagar»: ya se pagó si tiene su comprobante
                    'paid' => trim((string) $o->changeExtra?->change_receipt) !== '',
                ];
            })
            ->filter()
            ->values();
    }

    /** «Pago Móvil (Bolívares)», «Dólares efectivo»… o «sin decir por dónde». */
    public static function methodLabel(?string $method): string
    {
        return $method ? (CashLedger::CHANGE_METHOD_LABEL[$method] ?? $method) : CashLedger::CHANGE_NO_METHOD;
    }

    /**
     * «Poner cuenta» de un vuelto: sale de esa cuenta el día de la entrega (aunque todavía esté en «Vueltos por pagar»). En
     * bolívares, los Bs escritos o, si no, el vuelto a su tasa BCV euro; quedan fijos.
     *
     * @return string lo que se le dice al Admin
     */
    public function setChange(Order $order, FinancialAccount $account, ?float $bolivares, User $by): string
    {
        $order->load(['payments', 'changeExtra']);
        $change = round((float) EarningsService::orderCash($order, 1, 1)['change_company'], 2);
        if ((int) $order->status_id !== $this->deliveredId() || !$order->delivered_at || $change <= 0.005) {
            throw ValidationException::withMessages(['order' => 'Esta orden no tiene un vuelto de la empresa.']);
        }
        if (!in_array($account->currency, CashLedger::OUT_CURRENCIES, true)) {
            throw ValidationException::withMessages(['financial_account_id' => self::EUROS]);
        }
        CashLedger::assertAccount($account->id, $account->currency, Carbon::parse($order->delivered_at)->toDateString());

        $extra = $order->changeExtra ?? $order->changeExtra()->create([]);
        $before = ['account' => $extra->change_financial_account_id, 'paid_ves' => $extra->change_paid_ves];
        $paidVes = $account->currency === 'VES' ? round($bolivares ?? $change * CashLedger::changeRate($order), 2) : null;
        $extra->update(['change_financial_account_id' => $account->id, 'change_paid_ves' => $paidVes]);
        FinancialAuditLog::record('change_account_set', 'order', $order->id, $before, ['account' => $account->id, 'paid_ves' => $paidVes], null, $by->id);

        $this->ledger->syncOrders([$order->id]);
        Calendar::forgetToday();

        return "El vuelto de {$order->name} sale de {$account->name}.";
    }

    /**
     * Lo llama FinanceTriggers cuando se corrige el vuelto de una orden (por cualquier camino: «Gestión de Vuelto», los pagos,
     * el estado…). Solo si el Admin ya le había puesto la cuenta:
     * - si cambió cómo se dio (el método o quién lo cubre) o el vuelto de la empresa quedó en 0, la cuenta elegida se borra:
     *   vuelve a «Vueltos sin cuenta» o sale de la cuenta de su método;
     * - si solo cambió el monto, los Bs se recalculan con la misma tasa con que quedaron fijos (fixedRate).
     * La caja se pone al día en el `finance:rebuild` del minuto siguiente (Order::saved ya marca la orden).
     */
    public function afterChangeEdited(Order $order): void
    {
        $extra = $order->changeExtra()->first();
        if (!$extra || !$extra->change_financial_account_id) {
            return;
        }
        $fresh = Order::with('payments')->find($order->id);
        $change = $fresh ? round((float) EarningsService::orderCash($fresh, 1, 1)['change_company'], 2) : 0.0;
        $before = ['account' => $extra->change_financial_account_id, 'paid_ves' => $extra->change_paid_ves];

        if ($order->wasChanged(['change_method_company', 'change_covered_by']) || $change <= 0.005) {
            $extra->update(['change_financial_account_id' => null, 'change_paid_ves' => null]);
            FinancialAuditLog::record('change_account_cleared', 'order', $order->id, $before, ['account' => null, 'paid_ves' => null], 'Cambió cómo se dio el vuelto');
            Calendar::forgetToday();

            return;
        }
        if ((float) $extra->change_paid_ves <= 0) {
            return; // en dólares: sale el vuelto nuevo, sin nada que recalcular
        }
        $rate = $this->fixedRate($order, (float) $extra->change_paid_ves) ?: CashLedger::changeRate($fresh);
        $paidVes = round($change * $rate, 2);
        if (abs($paidVes - (float) $extra->change_paid_ves) >= 0.005) {
            $extra->update(['change_paid_ves' => $paidVes]);
            FinancialAuditLog::record('change_account_set', 'order', $order->id, $before, ['account' => $extra->change_financial_account_id, 'paid_ves' => $paidVes],
                'Cambió el monto del vuelto: los Bs salen con la misma tasa');
        }
    }

    /**
     * La tasa con que quedaron fijos los Bs del vuelto: los Bs guardados ÷ el vuelto de antes de corregirlo. Sale de lo guardado
     * y no del movimiento de la caja, porque ese movimiento no existe mientras la orden está fuera de «Entregado» (y entonces
     * se perdía la tasa, sobre todo la de los Bs escritos a mano). Dentro de Order::saved, getRawOriginal todavía trae los
     * valores de antes de guardar. Si no se puede, la del movimiento vivo del vuelto; 0 si tampoco hay.
     */
    private function fixedRate(Order $order, float $paidVes): float
    {
        $before = (new Order())->setRawAttributes($order->getRawOriginal(), true);
        $before->setRelation('payments', $order->relationLoaded('payments') ? $order->payments : collect());
        $old = round((float) EarningsService::orderCash($before, 1, 1)['change_company'], 2);
        if ($old > 0.005 && $paidVes > 0) {
            return $paidVes / $old;
        }

        return (float) Tx::whereNull('voided_at')->where('source_type', 'order')->where('source_id', $order->id)->where('leg', 'change')->value('rate');
    }

    /**
     * Lo que la operadora les pagó a los repartidores propios después del arranque de la caja y todavía no dice de qué cuenta
     * salió, del más viejo al más nuevo.
     *
     * @return Collection<int, array{id: int, rider: string, center: ?string, amount_usd: float, method_label: string, pay_date: string}>
     */
    public function riderPayouts(): Collection
    {
        return RiderPayout::with(['rider:id,names,surnames', 'center:id,name'])
            ->whereNull('financial_account_id')->where('pay_date', '>', CashLedger::startDate())
            ->orderBy('pay_date')->orderBy('id')
            ->get()
            ->map(fn (RiderPayout $p) => [
                'id' => $p->id,
                'rider' => PersonName::of($p->rider?->names, $p->rider?->surnames) ?: "Repartidor {$p->rider_id}",
                'center' => $p->center?->name,
                'amount_usd' => round((float) $p->amount_usd, 2),
                'method_label' => RiderPay::METHODS[$p->method] ?? $p->method,
                'pay_date' => $p->pay_date->toDateString(),
            ])
            ->values();
    }

    /**
     * «Poner cuenta» de un pago a un repartidor: sale de esa cuenta el día que se pagó. En bolívares, los Bs escritos o, si
     * no, el pago a la Binance de este momento; quedan fijos. Una vez con cuenta no se quita: si fue un error, se compensa con
     * un «Ajuste de saldo».
     */
    public function setRiderPayout(RiderPayout $payout, FinancialAccount $account, ?float $bolivares, User $by): string
    {
        if (!in_array($account->currency, CashLedger::OUT_CURRENCIES, true)) {
            throw ValidationException::withMessages(['financial_account_id' => self::EUROS]);
        }
        $date = ($payout->paid_at ? $payout->paid_at->copy()->setTimezone(config('app.timezone')) : $payout->pay_date)->toDateString();
        CashLedger::assertAccount($account->id, $account->currency, $date);
        $paidVes = null;
        if ($account->currency === 'VES') {
            $rate = CashLedger::binanceRate();
            if ($bolivares === null && $rate <= 0) {
                throw ValidationException::withMessages(['amount' => 'No hay tasa Binance guardada: escribe los bolívares que salieron.']);
            }
            $paidVes = round($bolivares ?? (float) $payout->amount_usd * $rate, 2);
        }

        $before = ['account' => $payout->financial_account_id, 'paid_ves' => $payout->paid_ves];
        $payout->update(['financial_account_id' => $account->id, 'paid_ves' => $paidVes]);
        FinancialAuditLog::record('rider_payout_account_set', 'rider_payout', $payout->id, $before, ['account' => $account->id, 'paid_ves' => $paidVes], null, $by->id);
        $this->ledger->syncRiderPayout($payout->id);
        Calendar::forgetToday();

        $payout->loadMissing('rider:id,names,surnames');

        return 'El pago a ' . (PersonName::of($payout->rider?->names, $payout->rider?->surnames) ?: 'el repartidor') . " sale de {$account->name}.";
    }

    /**
     * Lo que lee la tarea «Caja: … sin cuenta» de «Tu día»: los primeros 20 de cada lista y cuántos son.
     *
     * @return array{changes: list<array>, changes_count: int, payouts: list<array>, payouts_count: int}
     */
    public function forCalendar(): array
    {
        $changes = $this->changes();
        $payouts = $this->riderPayouts();

        return [
            'changes' => $changes->take(self::CALENDAR_LIMIT)->values()->all(),
            'changes_count' => $changes->count(),
            'payouts' => $payouts->take(self::CALENDAR_LIMIT)->values()->all(),
            'payouts_count' => $payouts->count(),
        ];
    }

    private function deliveredId(): ?int
    {
        return Status::where('description', OrderStatus::ENTREGADO)->value('id');
    }
}
