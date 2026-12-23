<?php

namespace App\Services\Finance;

use App\Constants\OrderStatus;
use App\Models\FinancialAccount;
use App\Models\FinancialAuditLog;
use App\Models\FinancialTransaction as Tx;
use App\Models\LogisticsCenter;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\RiderPayout;
use App\Models\Status;
use App\Models\User;
use App\Services\Calendar\Calendar;
use App\Services\EarningsService;
use App\Services\Logistics\CenterCash;
use App\Services\Logistics\RiderPay;
use App\Services\Metrics\PersonName;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * .250 (dinero-9 y dinero-13): lo que salió de la caja sin que la caja sepa de qué cuenta, para que el Admin la diga.
 * - «Vueltos sin cuenta»: los vueltos de la empresa de órdenes entregadas después del arranque de la caja que no salen de
 *   ninguna cuenta («Dólares efectivo», pago móvil cuando sus cuentas van a cuentas de la caja distintas, o sin decir por
 *   dónde, como los de la app del repartidor). Cada uno dice si ya se le devolvió al cliente (tiene su comprobante).
 * - «Pagos a repartidores sin cuenta»: lo que la operadora le pagó a un repartidor propio (regla 50).
 * - .251 (la caja del centro; el dueño eligió «sí, en una versión chica aparte»): «Efectivo del centro sin cuenta», el
 *   efectivo que la caja del centro le entregó al Admin («Me lo entregaron», center_cash_movements) y todavía no dice a qué
 *   cuenta entró. Al decirlo pasa de «Efectivo pendiente — repartidores propios» a esa cuenta (CashLedger::syncCenterCash).
 * Lo leen Finanzas › «Caja» y la tarea de «Tu día», así las dos cuentan lo mismo. Al elegir la cuenta, en bolívares, los Bs
 * quedan fijos (los escritos, o a la tasa de ese momento) para que la pasada de la noche no los cambie.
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
     * una «Transferencia entre cuentas» (o un «Cambio de moneda») de la cuenta de donde salió de verdad a la elegida, que es
     * interna. Un «Ajuste de saldo» no: saldría como una entrada y una salida del negocio que no existieron.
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
     * .251: lo que la caja del centro le entregó al Admin después del arranque de la caja y todavía no dice a qué cuenta
     * entró (la parte en dólares, la de bolívares o las dos), de la más vieja a la más nueva. Lo de antes del arranque ya está
     * en los saldos iniciales. received_by es quien marcó «Me lo entregaron» (el que recibió el efectivo; también lo marca el
     * Master), para que el Admin no ponga en su cuenta un dinero que tiene otro; null si ese usuario ya no existe.
     *
     * @return Collection<int, array{id: int, center: ?string, usd: float, ves: float, usd_missing: bool, ves_missing: bool, method: ?string, delivered_on: string, received_by: ?string, note: ?string}>
     */
    public function centerCash(): Collection
    {
        $rows = DB::table('center_cash_movements')->where('type', CenterCash::DELIVERED_TO_ADMIN)
            ->whereDate('created_at', '>', CashLedger::startDate())
            ->where(fn ($q) => $q->where(fn ($u) => $u->where('usd', '>', 0)->whereNull('usd_account_id'))
                ->orWhere(fn ($v) => $v->where('ves', '>', 0)->whereNull('ves_account_id')))
            ->orderBy('created_at')->orderBy('id')
            ->get();
        $centers = $rows->isEmpty() ? collect() : LogisticsCenter::whereIn('id', $rows->pluck('center_id')->unique())->pluck('name', 'id');
        $people = $rows->isEmpty() ? collect() : User::whereIn('id', $rows->pluck('recorded_by')->filter()->unique())->get(['id', 'names', 'surnames'])
            ->mapWithKeys(fn (User $u) => [$u->id => PersonName::of($u->names, $u->surnames) ?: null]);

        return $rows->map(fn ($r) => [
            'id' => (int) $r->id,
            'center' => $centers->get($r->center_id),
            'usd' => round((float) $r->usd, 2),
            'ves' => round((float) $r->ves, 2),
            'usd_missing' => (float) $r->usd > 0 && !$r->usd_account_id,
            'ves_missing' => (float) $r->ves > 0 && !$r->ves_account_id,
            'method' => $r->method,
            'delivered_on' => Carbon::parse($r->created_at)->toDateString(),
            'received_by' => $r->recorded_by ? $people->get($r->recorded_by) : null,
            'note' => trim((string) $r->note) !== '' ? trim((string) $r->note) : null,
        ])->values();
    }

    /**
     * .251, «¿A qué cuenta entró?»: los dólares a una cuenta en dólares o USDT, los bolívares a una en bolívares (una de
     * las dos, o las dos de una vez; todo o nada). Los Bs se pasan a dólares con la Binance de este momento, que queda fija.
     * Lo que ya dice a qué cuenta entró no se cambia aquí: si fue un error, se corrige con una «Transferencia entre cuentas» de
     * la cuenta elegida a la correcta, que es interna (un «Ajuste de saldo» saldría como entrada y salida del negocio).
     *
     * @return string lo que se le dice al Admin
     */
    public function setCenterCash(int $id, ?FinancialAccount $usdAccount, ?FinancialAccount $vesAccount, User $by): string
    {
        $message = DB::transaction(function () use ($id, $usdAccount, $vesAccount, $by) {
            $row = DB::table('center_cash_movements')->where('id', $id)->where('type', CenterCash::DELIVERED_TO_ADMIN)->lockForUpdate()->first();
            if (!$row) {
                abort(404, 'Esa entrega de la caja del centro no existe.');
            }
            $date = Carbon::parse($row->created_at)->toDateString();
            if ($date <= CashLedger::startDate()) {
                throw ValidationException::withMessages(['center_cash' => 'Esta entrega es de antes del arranque de la caja: ya está en los saldos iniciales.']);
            }
            if (!$usdAccount && !$vesAccount) {
                throw ValidationException::withMessages(['usd_account_id' => 'Elige a qué cuenta entró el efectivo.']);
            }
            $changes = [];
            $parts = [];
            if ($usdAccount) {
                $this->assertCenterPart($row, 'usd', $usdAccount, $date);
                $changes['usd_account_id'] = $usdAccount->id;
                $parts[] = "a {$usdAccount->name} (los dólares)";
            }
            if ($vesAccount) {
                $this->assertCenterPart($row, 'ves', $vesAccount, $date);
                $changes['ves_account_id'] = $vesAccount->id;
                if (!((float) $row->ves_rate > 0)) {
                    $rate = CashLedger::binanceRate();
                    if ($rate <= 0) {
                        throw ValidationException::withMessages(['ves_account_id' => 'No hay tasa Binance guardada: guárdala en «Tasa del dólar» y vuelve a intentar.']);
                    }
                    $changes['ves_rate'] = round($rate, 4);
                }
                $parts[] = "a {$vesAccount->name} (los bolívares)";
            }

            $before = ['usd_account' => $row->usd_account_id, 'ves_account' => $row->ves_account_id, 'ves_rate' => $row->ves_rate];
            DB::table('center_cash_movements')->where('id', $id)->update($changes);
            FinancialAuditLog::record('center_cash_account_set', 'center_cash_movement', $id, $before, [
                'usd_account' => $changes['usd_account_id'] ?? $row->usd_account_id,
                'ves_account' => $changes['ves_account_id'] ?? $row->ves_account_id,
                'ves_rate' => $changes['ves_rate'] ?? $row->ves_rate,
            ], null, $by->id);
            $center = LogisticsCenter::whereKey($row->center_id)->value('name');

            return 'El efectivo de ' . ($center ?: 'la caja del centro') . ' entró ' . implode(' y ', $parts) . '.';
        });
        $this->ledger->syncCenterCash($id);
        Calendar::forgetToday();

        return $message;
    }

    /** Una parte de la entrega (los dólares o los bolívares): que la traiga, que todavía no tenga cuenta y que la cuenta sirva. */
    private function assertCenterPart(object $row, string $part, FinancialAccount $account, string $date): void
    {
        $field = "{$part}_account_id";
        [$name, $currencies, $where] = $part === 'usd'
            ? ['dólares', ['USD', 'USDT'], 'una cuenta en dólares o USDT']
            : ['bolívares', ['VES'], 'una cuenta en bolívares'];
        if ((float) $row->{$part} <= 0) {
            throw ValidationException::withMessages([$field => "Esta entrega no trae {$name}."]);
        }
        if ($row->{$field}) {
            $current = FinancialAccount::whereKey($row->{$field})->value('name') ?? 'otra cuenta';
            throw ValidationException::withMessages([$field => "Los {$name} de esta entrega ya entraron a {$current}. Si fue un error, se corrige con una «Transferencia entre cuentas» de {$current} a la cuenta correcta."]);
        }
        if (!in_array($account->currency, $currencies, true)) {
            throw ValidationException::withMessages([$field => "La cuenta {$account->name} es en {$account->currency}: los {$name} van a {$where}."]);
        }
        CashLedger::assertAccount($account->id, $account->currency, $date, $field);
    }

    /**
     * Lo que lee la tarea «Caja: … sin cuenta» de «Tu día»: los primeros 20 de cada lista y cuántos son.
     *
     * @return array{changes: list<array>, changes_count: int, payouts: list<array>, payouts_count: int, center: list<array>, center_count: int}
     */
    public function forCalendar(): array
    {
        $changes = $this->changes();
        $payouts = $this->riderPayouts();
        $center = $this->centerCash();
        $refunds = $this->refunds();

        return [
            'changes' => $changes->take(self::CALENDAR_LIMIT)->values()->all(),
            'changes_count' => $changes->count(),
            'payouts' => $payouts->take(self::CALENDAR_LIMIT)->values()->all(),
            'payouts_count' => $payouts->count(),
            'center' => $center->take(self::CALENDAR_LIMIT)->values()->all(),
            'center_count' => $center->count(),
            'refunds' => $refunds->take(self::CALENDAR_LIMIT)->values()->all(),
            'refunds_count' => $refunds->count(),
        ];
    }

    /**
     * «Reembolsos sin cuenta» (§77): los que no salen de ninguna cuenta (en efectivo, «Otro» o sin método): el Admin dice de cuál. Ni los
     * anulados, ni los de antes del saldo inicial de su cuenta (ya están en ese saldo). La misma lista en «Caja» y en «Tu día».
     *
     * @return Collection<int, array{id: int, order_id: int, order: ?string, amount_usd: float, method: ?string, refunded_at: ?string, amount_bs: ?float}>
     */
    public function refunds(): Collection
    {
        return OrderRefund::alive()->with('order:id,name')->where('refunded_at', '>', CashLedger::startDate())
            ->whereNotIn('id', Tx::whereNull('voided_at')->where('source_type', 'refund')->select('source_id'))
            ->orderBy('refunded_at')->get()->reject(fn (OrderRefund $r) => $this->ledger->refundInOpening($r))
            ->map(fn (OrderRefund $r) => ['id' => $r->id, 'order_id' => $r->order_id, 'order' => $r->order?->name, 'amount_usd' => $r->amount_usd,
                'method' => $r->method, 'refunded_at' => $r->refunded_at?->toDateString(),
                'amount_bs' => $r->currency === 'VES' ? (float) $r->amount : null])->values();
    }

    private function deliveredId(): ?int
    {
        return Status::where('description', OrderStatus::ENTREGADO)->value('id');
    }
}
