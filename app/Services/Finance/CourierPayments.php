<?php

namespace App\Services\Finance;

use App\Models\CourierPayment;
use App\Models\CourierPaymentOrder;
use App\Models\FinancialAccount;
use App\Models\FinancialAuditLog;
use App\Models\Order;
use App\Models\OrderCourierCost;
use App\Models\Setting;
use App\Models\User;
use App\Services\Calendar\Rules\ExpenseRules;
use App\Services\Orders\CourierZone;
use App\Services\Storefront\StorefrontRules;
use App\Support\SchemaCheck;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * «Pagado a MRW y Zoom» (dueño, 22/12/2026; FICHA-COSTOS-ENCOMIENDAS, paso 3): lo que se le pagó a cada empresa por las guías de un
 * día sale de la cuenta que dice el dueño (CashLedger::syncCourierPayment). No es un gasto y la ganancia no cambia: cada pedido ya
 * resta su envío (OrderEconomics).
 * - Un pago por empresa y por día de las guías, con todas las que están listas. Nadie escribe el monto: si está mal, se corrige la
 *   guía en su pedido.
 * - Solo sale lo que de verdad cobraron (leído de la guía o corregido). Con el promedio, la guía queda detenida.
 * - Si después se corrige una guía pagada, se avisa, y «Actualizar la caja» anula el pago y hace otro.
 * - Desde la versión D (dueño, 23/12/2026) los registra y los ajusta el sistema cada madrugada, si el dueño eligió la cuenta: qué sale solo
 *   lo decide CourierAutoPay. A mano funciona igual que siempre.
 * Las sumas van en centavos enteros.
 */
class CourierPayments
{
    private const START = 'finance.courier_pay_start';

    /** Por qué está detenida una guía (el texto lo arma stop()). */
    public const READING = 'reading';
    private const COMPANY = 'company';
    private const UNMARKED = 'unmarked';

    private const CHANGED = 'Las guías cambiaron mientras mirabas. Revisa la suma y confirma otra vez.';
    /** Lo que se le agrega a la guía de otra empresa (Tealca…) en un pedido sin empresa: esta tarjeta no la paga. */
    private const NOT_OURS = ' Al corregir el monto sale de esta lista; lo que pagaste se anota abajo, en «Nuevo movimiento» › «Ajuste de saldo».';
    private const NO_RATE = 'Falta la tasa Binance de ese día: elige una cuenta en dólares.';

    /** @var array<string, ?float> la Binance de cada día y el promedio de cada empresa, para no preguntarlos por cada guía */
    private array $rates = [];
    private array $fees = [];

    /** Si ya corrió su migración (el código puede llegar antes). */
    public static function ready(): bool
    {
        return SchemaCheck::hasTable('courier_payments') && SchemaCheck::hasTable('courier_payment_orders')
            && SchemaCheck::hasColumn('order_courier_costs', 'replaced');
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Lo que se ve en la tarjeta

    public function payload(): array
    {
        if (!self::ready()) {
            return ['ready' => false];
        }
        $guides = $this->unpaid();
        $auto = CourierAutoPay::ready();
        $accounts = $auto ? collect(StorefrontRules::COURIERS)->mapWithKeys(fn ($c) => [$c => CourierAutoPay::account($c)]) : collect();

        return [
            'ready' => true,
            'start' => self::start(),
            'today' => now()->toDateString(),
            'groups' => $guides->filter(fn ($g) => self::payable($g))->groupBy(fn ($g) => "{$g['day']}|{$g['company']}")
                ->map(fn (Collection $list) => $this->group($list, $accounts->get($list->first()['company'])))->sort(fn ($a, $b) => $b['day'] <=> $a['day'] ?: $a['company'] <=> $b['company'])->values()->all(),
            'apart' => $guides->filter(fn ($g) => $g['apart'] && self::listed($g))->map(fn ($g) => ['company' => $g['company'], 'day' => $g['day'],
                'order_id' => $g['order_id'], 'order' => $g['order'], 'guide_number' => $g['guide_number'], 'usd' => $g['usd'] / 100,
                'ves' => $g['ves'] === null ? null : $g['ves'] / 100, 'doubt' => $g['doubt']])->values()->all(),
            'held' => $guides->filter(fn ($g) => $g['stop'] !== null)->sortByDesc('day')->map(fn ($g) => [
                'order_id' => $g['order_id'], 'order' => $g['order'], 'company' => $g['company'], 'day' => $g['day'],
                'reading' => $g['stop'] === self::READING, 'text' => $g['text'] . ($g['not_ours'] ? self::NOT_OURS : ''),
                'profit_usd' => $g['adds'] ? $g['usd'] / 100 : null, 'guide_number' => $g['guide_number'], 'apart' => $g['apart'], 'skip' => $g['skip'], 'not_ours' => $g['not_ours'],
            ])->values()->all(),
            'changed' => $this->changed(),
            'auto' => $auto ? ['accounts' => $accounts->map(fn ($a) => $a ? array_diff_key($a, ['model' => 1]) : null)->all(),
                'info' => CourierAutoPay::accountsInfo(self::start())] : null,
            'last_accounts' => collect(StorefrontRules::COURIERS)->mapWithKeys(fn ($c) => [$c => $this->lastAccount($c)])->all(),
        ];
    }

    /**
     * @param Collection<int, array> $list las guías listas de una empresa y un día
     * @param ?array $account la cuenta de la que salen solas (CourierAutoPay::account)
     */
    private function group(Collection $list, ?array $account): array
    {
        $ves = self::vesOf($list);
        $works = $account !== null && $account['problem'] === null;

        return [
            'company' => $list->first()['company'], 'day' => $list->first()['day'], 'usd' => $list->sum('usd') / 100, 'ves' => $ves === null ? null : $ves / 100,
            'ves_approx' => $list->where('approx', true)->pluck('order')->values()->all(),
            'not_delivered_usd' => $list->where('counts', 'no')->sum('usd') / 100,
            'guides' => $list->map(fn ($g) => ['order_id' => $g['order_id'], 'order' => $g['order'], 'guide_number' => $g['guide_number'], 'usd' => $g['usd'] / 100,
                'ves' => $g['ves'] === null ? null : $g['ves'] / 100, 'source_label' => $g['source_label'], 'counts' => $g['counts'],
                'same_guide_as' => $g['same_guide_as'], 'skip' => $g['skip'], 'doubt' => $g['doubt'],
                'alone' => $works && CourierAutoPay::why($g, $account['model']) === null, 'why' => $works ? CourierAutoPay::why($g, $account['model']) : null])->values()->all(),
        ];
    }

    /** Los pagos vivos que ya no coinciden con sus guías. Solo mira los que tienen una guía tocada después de pagarla o un pedido que ya no es encomienda. */
    private function changed(): array
    {
        $touched = CourierPayment::with(['account', 'lines'])->whereNull('voided_at')->whereExists(fn ($q) => $q->selectRaw('1')
            ->from('courier_payment_orders as l')->join('orders as o', 'o.id', '=', 'l.active_order_id')->leftJoin('order_courier_costs as c', 'c.order_id', '=', 'o.id')
            ->whereColumn('l.courier_payment_id', 'courier_payments.id')
            ->where(fn ($w) => $w->whereColumn('c.updated_at', '>=', 'courier_payments.created_at')->orWhere('o.courier_shipment', false)
                ->orWhereColumn('o.courier_company', '!=', 'courier_payments.company')))
            ->orderByDesc('guide_day')->orderBy('company')->orderBy('id')->get();
        $alone = array_filter(StorefrontRules::COURIERS, fn ($c) => CourierAutoPay::accountId($c) !== null);

        return $touched->map(function (CourierPayment $p) use ($alone) {
            $now = $this->nowOf($p);
            if ($now['review'] === [] && ($now['reading'] || !self::moved($p, $now))) {
                return null;
            }
            $known = $now['review'] === [];

            return ['id' => $p->id, 'company' => $p->company, 'day' => $p->guide_day->toDateString(), 'account' => $p->account?->name, 'currency' => $p->currency,
                'amount' => $p->amount, 'amount_usd' => $p->amount_usd, 'now_amount' => $known && $now['amount'] !== null ? $now['amount'] / 100 : null,
                'now_usd' => $known ? $now['usd'] / 100 : null, 'review' => $now['review'],
                'alone' => in_array($p->company, $alone, true) && $this->adjustable($p, $now),
                'note' => $known && $now['usd'] > 0 ? self::accountProblem($p) : null];
        })->filter()->values()->all();
    }

    /** La cuenta del último pago vivo a esa empresa, si todavía sirve. */
    private function lastAccount(string $company): ?int
    {
        $a = CourierPayment::with('account')->where('company', $company)->whereNull('voided_at')->orderByDesc('id')->first()?->account;

        return $a && $a->is_active && !$a->isManaged() && in_array($a->currency, CashLedger::OUT_CURRENCIES, true) ? $a->id : null;
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Registrar, actualizar y anular

    /**
     * «Registrar pago». $data: company, guide_day, order_ids, financial_account_id, paid_at y expected_amount (ya validados en el
     * controlador). order_ids no elige las guías: comprueba que el dueño vio la misma lista.
     *
     * @return string lo que se le dice al dueño
     */
    public function register(array $data, User $by): string
    {
        self::assertReady();

        return $this->locked($data['company'], array_map('intval', $data['order_ids']), function (array $orderIds) use ($data, $by) {
            $list = $this->unpaid()->filter(fn ($g) => self::payable($g) && $g['company'] === $data['company'] && $g['day'] === $data['guide_day']);
            if ($list->pluck('order_id')->sort()->values()->all() !== $orderIds) {
                self::fail('order_ids', self::CHANGED);
            }
            $account = self::account((int) $data['financial_account_id'], $data['paid_at']);
            $payment = $this->create($data['company'], $data['guide_day'], $data['paid_at'], $account, $list, (float) $data['expected_amount'], $by);

            return 'Pago registrado: ' . ExpenseRules::amount($payment->amount, $payment->currency) . " a {$payment->company}, desde {$account->name}.";
        });
    }

    /** «Actualizar la caja»: se corrigió una guía pagada. Anula el pago y hace otro igual, con los montos de hoy. */
    public function refresh(int $id, float $expected, User $by): string
    {
        self::assertReady();
        $old = CourierPayment::findOrFail($id);

        return $this->locked($old->company, $old->lines()->pluck('order_id')->all(), function () use ($id, $expected, $by) {
            $p = $this->alive($id, 'expected_amount');
            $now = $this->nowOf($p);
            if ($now['reading'] || $now['review'] !== []) {
                self::fail('expected_amount', 'Una de esas guías está por revisar: corrígela en su pedido antes de actualizar la caja.');
            }
            if (!self::moved($p, $now)) {
                self::fail('expected_amount', 'La caja ya coincide con esas guías.');
            }
            $new = $this->renew($p, $now, $expected, $by);

            return $new === null ? 'Pago anulado: esas guías quedaron en $0.'
                : 'Caja actualizada: salen ' . ExpenseRules::amount($new->amount, $new->currency) . " de {$new->account->name} en vez de " . ExpenseRules::amount($p->amount, $p->currency) . '.';
        });
    }

    /**
     * Anula el pago y hace otro igual con lo de hoy. Null = todas quedaron en $0 y solo se anuló.
     *
     * @param array $now de nowOf()
     * @param ?float $expected lo que vio el dueño (null = lo ajusta el sistema)
     */
    private function renew(CourierPayment $p, array $now, ?float $expected, ?User $by): ?CourierPayment
    {
        $list = $now['guides']->filter(fn ($g) => $g['usd'] > 0); // las que quedaron en $0 no llevan línea
        if ($list->isEmpty()) {
            if ($expected !== null && self::cents($expected) !== 0) {
                self::fail('expected_amount', self::CHANGED);
            }
            $this->cancel($p, 'Se corrigió una guía', $by);

            return null;
        }
        $account = self::account((int) $p->financial_account_id, $p->paid_at->toDateString());
        $this->cancel($p, 'Se corrigió una guía', $by);

        return $this->create($p->company, $p->guide_day->toDateString(), $p->paid_at->toDateString(), $account, $list, $expected, $by, (bool) $p->automatic);
    }

    /** Anular con el motivo: el dinero vuelve a la caja y las guías, a la lista. El sistema no las registra solo otra vez, mientras no cambien. */
    public function void(int $id, string $reason, User $by): string
    {
        self::assertReady();
        $p = CourierPayment::findOrFail($id);
        $lines = $p->lines()->get()->keyBy('order_id')->toBase();
        $this->locked($p->company, $lines->keys()->all(), function () use ($id, $reason, $by, $lines) {
            $this->cancel($this->alive($id, 'reason'), $reason, $by);
            CourierAutoPay::skip($lines, CourierAutoPay::VOIDED);
        });

        return 'Pago anulado: el dinero vuelve a la caja y las guías quedan por registrar.'
            . (CourierAutoPay::accountId($p->company) !== null ? ' El sistema no las registra solo: hazlo tú si hace falta.' : '');
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Lo que hace solo cada madrugada (lo llama CourierAutoPay)

    /**
     * Las guías por registrar de una empresa, también las que pagó aparte y las que están por revisar (o sin empresa), con su candado: si no son las que vio el dueño, no sigue.
     *
     * @param ?list<int> $seen null = no hace falta mirarlas
     */
    public function withPending(string $company, ?array $seen, Closure $do): mixed
    {
        return $this->locked($company, $seen ?? [], function (array $orderIds) use ($company, $seen, $do) {
            $list = $this->unpaid()->filter(fn ($g) => $g['stop'] !== null ? !$g['not_ours'] && in_array($g['company'], [$company, null], true)
                : self::listed($g) && $g['company'] === $company);
            if ($seen !== null && $list->pluck('order_id')->sort()->values()->all() !== $orderIds) {
                self::fail('order_ids', 'Las guías cambiaron mientras mirabas. Revísalas y guarda otra vez.');
            }

            return $do($list);
        });
    }

    /** @return array<string, list<int>> por día, hasta ayer, las guías que salen solas de esa cuenta */
    public function daysAlone(string $company, FinancialAccount $account): array
    {
        return $this->unpaid()->filter(fn ($g) => self::payable($g) && $g['company'] === $company && $g['day'] < now()->toDateString()
            && CourierAutoPay::why($g, $account) === null)->groupBy('day')->sortKeys()->map(fn (Collection $l) => $l->pluck('order_id')->all())->all();
    }

    /** @param list<int> $orderIds las de daysAlone(); la que cambió mientras tanto, se queda para otra noche */
    public function payAlone(string $company, string $day, array $orderIds, FinancialAccount $account): ?CourierPayment
    {
        return $this->locked($company, $orderIds, function (array $orderIds) use ($company, $day, $account) {
            $list = $this->unpaid()->filter(fn ($g) => self::payable($g) && $g['company'] === $company && $g['day'] === $day
                && in_array($g['order_id'], $orderIds, true) && CourierAutoPay::why($g, $account) === null);

            return $list->isEmpty() ? null : $this->create($company, $day, $day, self::account($account->id, $day), $list, null, null, true);
        });
    }

    /** @return list<int> los pagos del sistema que esta noche se ajustan solos */
    public function movedAlone(string $company): array
    {
        return array_column(array_filter($this->changed(), fn ($c) => $c['company'] === $company && $c['alone']), 'id');
    }

    /** «Actualizar la caja», sin que nadie lo toque: solo en un pago que hizo el sistema y sin nada que revisar. */
    public function adjustAlone(int $id): ?CourierPayment
    {
        $old = CourierPayment::findOrFail($id);

        return $this->locked($old->company, $old->lines()->pluck('order_id')->all(), function () use ($id) {
            $p = CourierPayment::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($p->voided_at || !$this->adjustable($p, $now = $this->nowOf($p))) {
                return null;
            }

            return $this->renew($p, $now, null, null) ?? $p;
        });
    }

    private function adjustable(CourierPayment $p, array $now): bool
    {
        if (!$p->automatic || $now['reading'] || $now['review'] !== [] || $now['amount'] === null || !self::moved($p, $now) || ($now['usd'] > 0 && self::accountProblem($p) !== null)) {
            return false;
        }
        // la guía que ya se pagó no se pone en duda; si ahora es otra, sí
        $paid = $p->lines->pluck('guide_number', 'order_id');
        $other = $now['guides']->filter(fn ($g) => $g['usd'] > 0 && $g['guide_number'] !== null && $g['guide_number'] !== $paid[$g['order_id']]);

        return $other->isEmpty() || CourierAutoPay::doubts($other) === [];
    }

    /** Por qué de la cuenta de ese pago ya no puede salir otro ese día, y entonces no se puede actualizar (null = sí puede). */
    private static function accountProblem(CourierPayment $p): ?string
    {
        $a = $p->account;

        return match (true) {
            $a === null || $a->isManaged() => 'Su cuenta ya no existe: anula el pago.',
            !$a->is_active => "La cuenta {$a->name} está inactiva: actívala o anula el pago.",
            !$a->opening_date->lt($p->paid_at) => "Es de antes del saldo inicial de {$a->name}: ya está en ese saldo. Anula el pago.",
            default => null,
        };
    }

    /**
     * Si las guías de hoy ya no suman lo que se pagó. En bolívares también cuenta un cambio de menos de un centavo de dólar (los pagos de
     * antes de la versión D no guardaron los bolívares de cada guía: en esos, solo los dólares).
     */
    private static function moved(CourierPayment $p, array $now): bool
    {
        return $now['usd'] !== self::cents($p->amount_usd) || ($p->currency === 'VES' && $now['amount'] !== null
            && $now['amount'] !== self::cents($p->amount) && $p->lines->every(fn ($l) => $l->amount !== null));
    }

    // ---------------------------------------------------------------------------------------------------------------

    /**
     * De a un pago por empresa, y en una sola transacción. Lo primero que hace es apartar las filas de esos pedidos: quien esté
     * corrigiendo una guía termina antes, y lo que se lee después ya lo trae.
     *
     * @param list<int> $orderIds
     * @param Closure(list<int>): mixed $do recibe los pedidos en orden
     */
    private function locked(string $company, array $orderIds, Closure $do): mixed
    {
        sort($orderIds);
        try {
            return Cache::lock("courier-pay:{$company}", 15)->block(5, fn () => DB::transaction(function () use ($orderIds, $do) {
                if ($orderIds !== []) {
                    OrderCourierCost::whereIn('order_id', $orderIds)->orderBy('order_id')->lockForUpdate()->get(['id']);
                }

                return $do($orderIds);
            }));
        } catch (LockTimeoutException) {
            self::fail('company', 'Se está registrando otro pago. Intenta de nuevo.');
        } catch (UniqueConstraintViolationException) {
            self::fail('order_ids', 'Una de esas guías ya está pagada.');
        }
    }

    /** @param Collection<int, array> $list */
    private function create(string $company, string $day, string $paidAt, FinancialAccount $account, Collection $list, ?float $expected, ?User $by, bool $automatic = false): CourierPayment
    {
        $usd = (int) $list->sum('usd');
        $amount = $account->currency === 'VES' ? self::vesOf($list) : $usd;
        if ($amount === null) {
            self::fail('financial_account_id', self::NO_RATE);
        }
        if ($expected !== null && $amount !== self::cents($expected)) {
            self::fail('expected_amount', self::CHANGED);
        }
        $payment = CourierPayment::create([
            'company' => $company, 'guide_day' => $day, 'guides_count' => $list->count(), 'amount' => $amount / 100, 'currency' => $account->currency,
            'rate' => $account->currency === 'VES' ? round($amount / $usd, 4) : null, 'amount_usd' => $usd / 100, 'paid_at' => $paidAt,
            'financial_account_id' => $account->id, 'recorded_by' => $by?->id,
        ] + ($automatic ? ['automatic' => true] : []));
        CourierAutoPay::forget($list->pluck('order_id')->all()); // lo marcado antes ya no vale
        $keeps = CourierAutoPay::ready(); // su columna llega con la versión D
        foreach ($list as $g) {
            $payment->lines()->create(['order_id' => $g['order_id'], 'active_order_id' => $g['order_id'], 'guide_number' => $g['guide_number'], 'usd' => $g['usd'] / 100]
                + ($keeps ? ['amount' => ($account->currency === 'VES' ? $g['ves'] : $g['usd']) / 100] : []));
        }
        FinancialAuditLog::record('courier_payment_created', 'courier_payment', $payment->id, null, self::snapshot($payment), $automatic ? 'Lo registró el sistema' : null, $by?->id);

        return $payment;
    }

    private function cancel(CourierPayment $p, string $reason, ?User $by): void
    {
        $before = self::snapshot($p);
        $p->update(['voided_at' => now(), 'void_reason' => mb_substr($reason, 0, 500), 'voided_by' => $by?->id]);
        CourierPaymentOrder::where('courier_payment_id', $p->id)->update(['active_order_id' => null, 'updated_at' => now()]);
        FinancialAuditLog::record('courier_payment_voided', 'courier_payment', $p->id, $before, self::snapshot($p), $reason, $by?->id);
    }

    /** El pago, apartado y sin anular (dos toques seguidos: el segundo se entera aquí). */
    private function alive(int $id, string $field): CourierPayment
    {
        $p = CourierPayment::whereKey($id)->lockForUpdate()->firstOrFail();
        if ($p->voided_at) {
            self::fail($field, 'Ese pago ya estaba anulado.');
        }

        return $p;
    }

    /** La cuenta de donde salió: de la caja, activa, abierta ese día y nunca en euros. */
    private static function account(int $id, string $date): FinancialAccount
    {
        $account = FinancialAccount::find($id);
        if (!$account) {
            self::fail('financial_account_id', 'Esa cuenta ya no existe: elige otra.');
        }
        if (!in_array($account->currency, CashLedger::OUT_CURRENCIES, true)) {
            self::fail('financial_account_id', 'Elige una cuenta en bolívares, en dólares o en USDT.');
        }
        CashLedger::assertAccount($account->id, $account->currency, $date);

        return $account;
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Las guías

    /** Las guías sin pagar desde el día del arranque, listas o detenidas. No importa el estado del pedido: la empresa ya cobró. */
    private function unpaid(): Collection
    {
        $start = self::start() . ' 00:00:00';
        $orders = Order::with('status:id,description')->where('courier_shipment', true)->whereNotNull('courier_guide_photo')->where('courier_guide_at', '>=', $start)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('courier_payment_orders as l')->whereColumn('l.active_order_id', 'orders.id'))
            // una encomienda vieja a la que le cambian la foto no es nueva: su guía ya se pagó por fuera
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('order_activity_logs as a')->whereColumn('a.order_id', 'orders.id')
                ->where('a.action', 'courier_guide')->where('a.created_at', '<', $start))
            // 30/12/2026: la que sale del fondo de envíos de la agencia no se paga también desde el banco
            ->when(ShippingFunds::ready(), fn ($w) => $w->whereNotExists(fn ($q) => $q->selectRaw('1')->from('shipping_fund_guides as f')->whereColumn('f.active_order_id', 'orders.id')))
            ->orderBy('id')->get();

        $guides = $this->guides($orders);
        $doubts = CourierAutoPay::ready() ? CourierAutoPay::doubts($guides->filter(fn ($g) => self::listed($g))) : [];

        return $guides->map(fn ($g) => $g + ['doubt' => $doubts[$g['order_id']] ?? null]);
    }

    /**
     * Lo que suman hoy las guías de un pago, y las que hay que revisar antes de saberlo. Los dólares que se pasan a bolívares van con
     * la tasa que quedó guardada con la guía o, si no hay, con la del día de ese pago.
     *
     * @return array{guides: Collection<int, array>, usd: int, amount: ?int, reading: bool, review: list<array>}
     */
    private function nowOf(CourierPayment $p): array
    {
        $lines = $p->lines->keyBy('order_id');
        $guides = $this->guides(Order::with('status:id,description')->whereIn('id', $lines->keys())->orderBy('id')->get(), $p->guide_day->toDateString());
        foreach ($lines->whereNotIn('order_id', $guides->pluck('order_id')) as $l) { // el pedido ya no existe: lo que se pagó por él no cambia
            $guides->push(['order_id' => $l->order_id, 'order' => "#{$l->order_id}", 'guide_number' => $l->guide_number, 'usd' => self::cents($l->usd),
                'ves' => $p->rate ? self::cents($l->usd * $p->rate) : null, 'in_ves' => false, 'stop' => null, 'text' => null]);
        }
        $guides = $guides->map(function (array $g) use ($p, $lines) {
            $paid = $lines[$g['order_id']];
            // a la que nadie tocó le siguen valiendo los bolívares que salieron, aunque la tasa de ese día haya cambiado
            if ($p->currency === 'VES' && $paid->amount !== null && $g['usd'] === self::cents($paid->usd) && !$g['in_ves']) {
                $g['ves'] = self::cents($paid->amount);
            }
            // se le pagó a una empresa y el pedido ahora dice la otra: no hay nada que sumar distinto, hay que decidir
            if ($p->automatic && $g['stop'] === null && ($g['company'] ?? $p->company) !== $p->company) {
                $g['stop'] = 'moved';
                $g['text'] = "Ahora dice {$g['company']} y se le pagó a {$p->company}. Corrige la empresa o, si ese pago no iba, anúlalo.";
            }

            return $g;
        });

        return [
            'guides' => $guides, 'usd' => (int) $guides->sum('usd'), 'amount' => $p->currency === 'VES' ? self::vesOf($guides) : (int) $guides->sum('usd'),
            'reading' => $guides->contains('stop', self::READING),
            // a quién se le pagó ya se sabe: que hoy le falte la empresa no cambia nada
            'review' => $guides->reject(fn ($g) => in_array($g['stop'], [null, self::READING, self::COMPANY], true))->map(fn ($g) => ['order_id' => $g['order_id'],
                'order' => $g['order'], 'text' => $g['text'], 'paid_usd' => $lines[$g['order_id']]->usd])->values()->all(),
        ];
    }

    /** @param Collection<int, Order> $orders */
    private function guides(Collection $orders, ?string $rateDay = null): Collection
    {
        $this->rates = $this->fees = [];
        $rows = OrderCourierCost::whereIn('order_id', $orders->pluck('id'))->get()->keyBy('order_id');

        return $orders->map(fn (Order $o) => $this->guide($o, $rows->get($o->id), $rateDay))->values()->toBase();
    }

    /**
     * La misma guía, para el fondo de envíos (ShippingFunds). Ahí no hace falta saber si es de MRW o de Zoom: el dinero ya salió del fondo.
     *
     * @return array de guide(), más: collect (cobro a destino), unclear (una foto mejor lo arregla) y corrected
     */
    public function ofFund(Order $order): array
    {
        $row = OrderCourierCost::where('order_id', $order->id)->first();
        $this->rates = $this->fees = [];
        $g = $this->guide($order, $row, null);
        if ($g['stop'] === self::COMPANY) {
            $g['stop'] = $g['text'] = null;
        }

        return $g + ['collect' => CourierCosts::awaitsCollect($row), 'corrected' => $row?->corrected_at !== null,
            'unclear' => $g['stop'] === 'review' && array_intersect(array_column($row->reasons ?? [], 'key'), ['unsure', 'no_price', 'not_guide']) !== []];
    }

    /** Una guía: cuánto cobraron, de qué día es y, si no se puede pagar todavía, por qué. Los montos, en centavos. */
    private function guide(Order $o, ?OrderCourierCost $row, ?string $rateDay): array
    {
        $value = CourierCosts::value($row, $this->fee($o->courier_company), $o->courier_company);
        $dated = $row?->guide_number !== null && ($row->dated['number'] ?? null) === $row->guide_number;
        $day = $dated ? Carbon::parse($row->dated['day'])->toDateString() : ($o->courier_guide_at ?? now())->toDateString();
        $company = $o->courier_company ?? $row?->guide_company;
        $company = in_array($company, StorefrontRules::COURIERS, true) ? $company : null;
        $real = in_array($value['source'], CourierCosts::REAL, true);
        $inVes = $real && $row->currency === 'VES';
        // La tasa que quedó guardada al leer la guía: si la Binance de ese mismo día cambia después, lo que se pagó no cambia
        $kept = $dated && ($rateDay ?? $day) === $day ? ($row->dated['rate'] ?? null) : null;
        $rate = $inVes ? null : ($kept !== null ? (float) $kept : $this->rate($rateDay ?? $day));
        $notOurs = $company === null && $row?->guide_company === 'otra';
        [$stop, $text] = $this->stop($o, $row, $value, $company, $notOurs);

        return [
            'order_id' => $o->id, 'order' => (string) ($o->name ?: "#{$o->id}"), 'company' => $company, 'day' => $day, 'guide_number' => $row?->guide_number,
            'usd' => self::cents($value['usd']), 'ves' => $inVes ? self::cents($row->amount) : ($rate !== null ? self::cents($value['usd'] * $rate) : null),
            'rate' => $inVes ? $row->rate : $rate, 'approx' => !$inVes, 'source_label' => CourierCosts::label($value['source'], $row?->corrected_role), 'counts' => CourierCosts::counts($o),
            'adds' => CourierCosts::adds(CourierCosts::outcome($o), $value['source']),
            // las dos corregidas a mano suman las dos, como en la ganancia; solo se avisa
            'same_guide_as' => $stop === null && $value['source'] === CourierCosts::CORRECTED ? CourierCosts::repeatedIn($row) : null,
            'stop' => $stop, 'text' => $text, 'not_ours' => $notOurs, 'in_ves' => $inVes, 'skip' => CourierAutoPay::skipped($row), 'apart' => CourierAutoPay::apart($row),
        ];
    }

    /**
     * El primer motivo por el que esa guía no se puede pagar todavía. La que de verdad costó $0 no espera la empresa (no hay nada que
     * pagar), y la que se sabe que es de otra empresa tampoco: no se le paga a MRW ni a Zoom.
     *
     * @param array{usd: float, source: string} $value
     * @return array{0: ?string, 1: ?string}
     */
    private function stop(Order $o, ?OrderCourierCost $row, array $value, ?string $company, bool $notOurs): array
    {
        $source = $value['source'];
        $before = CourierCosts::replacedPending($row);

        return match (true) {
            // solo en un pago ya hecho: sin la casilla, ese envío deja de restar en la ganancia
            !$o->courier_shipment && $value['usd'] > 0 => [self::UNMARKED, 'Ya no está marcado como encomienda y su envío no resta en la ganancia. Márcalo otra vez o, si ese pago no iba, anúlalo.'],
            CourierCosts::isReading($row) => [self::READING, 'Se está leyendo la guía.'],
            $source === CourierCosts::CORRECTED && $row->photo !== $o->courier_guide_photo => ['photo', 'La foto es de después de la corrección: revisa el monto.'],
            $before !== [] => ['replaced', 'Antes tuvo ' . (count($before) > 1 ? 'las guías ' : 'la guía ')
                . implode(' y ', array_map(fn ($r) => $r['number'] . (($r['usd'] ?? null) !== null ? ' (' . ExpenseRules::amount((float) $r['usd'], 'USD') . ')' : ''), $before))
                . '. Corrige el pedido con lo que se pagó en total.'],
            $source === CourierCosts::IN_REVIEW => ['review', implode(' ', array_column($row->reasons ?? [], 'text'))
                . (in_array('repeated', array_column($row->reasons ?? [], 'key'), true) ? ' Si fue un solo cobro, corrige este pedido a $0.' : '')],
            !in_array($source, CourierCosts::REAL, true) => ['estimated', 'No se sabe cuánto cobró: corrígelo en el pedido.'],
            $company === null && !$notOurs && $value['usd'] > 0 => [self::COMPANY, 'Falta decir si es de MRW o de Zoom: elígela en el pedido, en «Detalle» › «Empresa», y guarda los datos de la encomienda.'],
            default => [null, null],
        };
    }

    /** Lista para pagar: de MRW o Zoom, sin nada que la detenga y con algo que pagar (la que de verdad costó $0 no sale). */
    private static function payable(array $g): bool
    {
        return !$g['apart'] && self::listed($g);
    }

    /** Las que se saben: su empresa y su monto. Con las que el dueño dijo que pagó aparte (payable no). */
    private static function listed(array $g): bool
    {
        return $g['stop'] === null && $g['company'] !== null && $g['usd'] > 0;
    }

    /** Lo que suman en bolívares, en centavos. Null = a alguna le falta la tasa. */
    private static function vesOf(Collection $list): ?int
    {
        return $list->contains(fn ($g) => $g['ves'] === null && $g['usd'] > 0) ? null : (int) $list->sum('ves');
    }

    private function rate(string $day): ?float
    {
        if (!array_key_exists($day, $this->rates)) {
            $this->rates[$day] = CourierCosts::rateOn(Carbon::parse($day));
        }

        return $this->rates[$day];
    }

    /** El promedio de hoy de esa empresa, igual que en el pedido. */
    private function fee(?string $company): ?float
    {
        $key = $company ?? 'all';
        if (!array_key_exists($key, $this->fees)) {
            $this->fees[$key] = CourierZone::id() !== null ? CourierZone::feeUsd($company) : null;
        }

        return $this->fees[$key];
    }

    /** Desde qué día cuenta: el de su migración. */
    private static function start(): string
    {
        return (string) Setting::get(self::START, now()->toDateString());
    }

    private static function cents(float $v): int
    {
        return (int) round($v * 100);
    }

    private static function assertReady(): void
    {
        if (!self::ready()) {
            self::fail('company', 'Todavía no se puede registrar: falta actualizar la base de datos.');
        }
    }

    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private static function snapshot(CourierPayment $p): array
    {
        return [
            'company' => $p->company, 'guide_day' => $p->guide_day->toDateString(), 'amount' => $p->amount, 'currency' => $p->currency, 'rate' => $p->rate,
            'amount_usd' => $p->amount_usd, 'paid_at' => $p->paid_at->toDateString(), 'financial_account_id' => $p->financial_account_id,
            'automatic' => (bool) $p->automatic, 'orders' => $p->lines()->pluck('usd', 'order_id')->all(), 'voided_at' => $p->voided_at?->toDateTimeString(), 'void_reason' => $p->void_reason,
        ];
    }
}
