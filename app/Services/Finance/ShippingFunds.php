<?php

namespace App\Services\Finance;

use App\Models\CashMovement;
use App\Models\FinancialAccount;
use App\Models\FinancialAuditLog;
use App\Models\Order;
use App\Models\OrderCourierCost;
use App\Models\ShippingFund;
use App\Models\ShippingFundGuide as Guide;
use App\Models\ShippingFundTopup as Topup;
use App\Models\User;
use App\Notifications\ShippingFundNotification;
use App\Services\Calendar\Rules\ExpenseRules;
use App\Services\Orders\DeliveryCase;
use App\Support\SchemaCheck;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * El «Fondo de envíos» (dueño, 30/12/2026; FICHA-FONDO-DE-ENVIOS): él le manda un pago móvil a la agencia y sube la captura; la agencia ve
 * cuánto tiene y cada guía que sube su motorizado descuenta sola lo que cobró MRW o Zoom.
 * - Cargar no es un gasto: el dinero pasa del banco a la cuenta «Fondo de envíos — Agencia». La guía sí sale del negocio, y la ganancia
 *   no cambia: cada pedido ya resta su envío (OrderEconomics).
 * - Una guía sale de un solo lado: la del fondo no se registra también desde el banco (CourierPayments::unpaid).
 * - Solo se descuenta lo que se sabe (leído o corregido). La de cobro a destino nunca: la pagaría el cliente.
 * - Si se corrige el monto, la línea se anula y nace otra que dice cuánto era antes. El saldo puede quedar en contra: es lo que pasó.
 */
class ShippingFunds
{
    /** Cuando el saldo no alcanza para estos días de viaje, se avisa. */
    private const LOW_DAYS = 2;

    /** Para cuántos días de viaje se propone cargar. */
    private const SUGGEST_DAYS = 10;

    /** De cuántos días sale lo que se gasta en promedio. */
    private const HISTORY_DAYS = 14;

    /** Hasta cuántos días atrás puede ser un pago móvil. */
    public const OLDEST_DAYS = 7;

    /** Después de estos minutos «Leyendo la guía» ya no se cree (como en CourierCosts). */
    private const READING_MINUTES = 10;

    public const OWNER_URL = '/finanzas?tab=cash';
    public const AGENCY_URL = '/cierres';

    public static function ready(): bool
    {
        return SchemaCheck::hasTable('shipping_funds') && SchemaCheck::hasTable('shipping_fund_topups') && SchemaCheck::hasTable('shipping_fund_guides');
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Cargar

    /**
     * El dueño mandó un pago móvil a la agencia. $data: agency_id, financial_account_id, amount, paid_on y reference (ya validados).
     * La primera carga abre el fondo: las guías que esa agencia suba desde ese día salen de ahí.
     */
    public function topUp(array $data, UploadedFile $photo, User $by): ShippingFund
    {
        self::assertReady();
        $agency = User::whereKey($data['agency_id'])->whereNull('deactivated_at')->whereHas('role', fn ($q) => $q->where('description', 'Agencia'))->first();
        $agency ?? self::fail('agency_id', 'Elige una agencia activa.');
        $from = FinancialAccount::find($data['financial_account_id']);
        if (!$from || $from->currency !== 'VES' || $from->isManaged()) {
            self::fail('financial_account_id', 'Elige la cuenta en bolívares de donde salió el pago móvil.');
        }
        $day = CarbonImmutable::parse($data['paid_on'])->toDateString();
        if ($day > now()->toDateString() || $day < now()->subDays(self::OLDEST_DAYS)->toDateString()) {
            self::fail('paid_on', 'La fecha tiene que ser de los últimos ' . self::OLDEST_DAYS . ' días.');
        }
        $rate = CourierCosts::rateOn(CarbonImmutable::parse($day)) ?? self::fail('amount', 'Falta la tasa Binance de ese día: ponla en «Tasa y pagos» y vuelve a intentar.');
        $reference = self::reference($data['reference']);

        try {
            [$fund, $opened] = DB::transaction(function () use ($agency, $from, $day, $rate, $reference, $data, $photo, $by) {
                $fund = $this->fundOf($agency);
                $unique = "{$fund->id}|{$reference}";
                if (Topup::where('active_reference', $unique)->exists()) {
                    self::fail('reference', 'Esa referencia ya está cargada.');
                }
                $opened = $fund->started_on === null;
                if ($opened) {
                    $before = CarbonImmutable::parse($day)->subDay()->toDateString();
                    if ($fund->account->opening_date->toDateString() > $before) {
                        $fund->account->update(['opening_date' => $before]); // su saldo inicial es 0: nada cambia
                    }
                    $fund->update(['started_on' => $day]);
                } elseif ($day < $fund->started_on->toDateString()) {
                    self::fail('paid_on', "Este fondo empezó el {$fund->started_on->format('d/m/Y')}: la fecha no puede ser de antes.");
                }
                try {
                    $movement = app(CashMovements::class)->create(['kind' => CashMovement::INTERNAL_TRANSFER, 'occurred_on' => $day, 'from_account_id' => $from->id,
                        'from_amount' => $data['amount'], 'to_account_id' => $fund->financial_account_id, 'to_amount' => $data['amount'], 'rate' => $rate,
                        'reference' => $reference, 'notes' => "Carga del fondo de envíos de {$agency->names}"], $photo, $by->id, true);
                } catch (RuntimeException $e) {
                    self::fail('financial_account_id', $e->getMessage());
                }
                Topup::create(['shipping_fund_id' => $fund->id, 'cash_movement_id' => $movement->id, 'amount' => $movement->to_amount, 'paid_on' => $day,
                    'reference' => $reference, 'active_reference' => $unique, 'created_by' => $by->id]);

                return [$fund, $opened];
            });
        } catch (UniqueConstraintViolationException) {
            self::fail('reference', 'Esa referencia ya está cargada.');
        }
        if ($opened) {
            $this->sweep($fund->id);
        }
        $this->checkLow($fund->id);
        self::tell([$agency], 'Te cargaron el fondo de envíos', 'Son ' . self::bs($data['amount']) . ". Mira si te llegó el pago móvil (referencia {$reference}) y toca «Sí, me llegó».", self::AGENCY_URL);

        return $fund->refresh();
    }

    /** Se anula una carga mal puesta: el dinero vuelve a su cuenta. Sin ninguna carga ni guía descontada, el fondo se apaga. */
    public function void(Topup $topup, string $reason, User $by): void
    {
        self::assertReady();
        DB::transaction(function () use ($topup, $reason, $by) {
            $fund = ShippingFund::whereKey($topup->shipping_fund_id)->lockForUpdate()->firstOrFail();
            $topup = Topup::whereKey($topup->id)->lockForUpdate()->firstOrFail();
            if ($topup->voided_at) {
                self::fail('reason', 'Esa carga ya estaba anulada.');
            }
            try {
                app(CashMovements::class)->void($topup->movement, $reason, $by->id, true);
            } catch (RuntimeException $e) {
                self::fail('reason', $e->getMessage());
            }
            $topup->update(['voided_at' => now(), 'voided_by' => $by->id, 'void_reason' => $reason, 'active_reference' => null]);
            if (!$fund->topups()->whereNull('voided_at')->exists() && !$fund->guides()->whereNull('voided_at')->where('amount', '>', 0)->exists()) {
                $fund->guides()->whereNull('voided_at')->get()->each(fn (Guide $g) => $this->release($g, 'El fondo se apagó.'));
                $fund->update(['started_on' => null, 'low_alerted_at' => null]);
            }
        });
        $this->checkLow($topup->shipping_fund_id);
    }

    /** La agencia dice si el pago móvil le llegó. Si no, el dueño se entera en el momento. */
    public function answer(Topup $topup, bool $received, User $agency): void
    {
        self::assertReady();
        if ($topup->fund->agency_id !== $agency->id) {
            abort(404);
        }
        if ($topup->voided_at) {
            self::fail('received', 'Esa carga se anuló: ya no hace falta contestar.');
        }
        $answer = $received ? Topup::RECEIVED : Topup::MISSING;
        if ($topup->answer === $answer) {
            return; // tocó dos veces
        }
        $topup->update(['answer' => $answer, 'answered_at' => now()]);
        if (!$received) {
            self::tell(self::owners(), "{$agency->names} dice que no le llegó el pago móvil", 'Es la carga de ' . self::bs($topup->amount)
                . " del {$topup->paid_on->format('d/m')} (referencia {$topup->reference}). Revísala en tu banco.", self::OWNER_URL, 'warning');
        }
    }

    /** El mínimo que pone el dueño (null = lo calcula el sistema). */
    public function setMinimum(ShippingFund $fund, ?float $min, User $by): void
    {
        $before = ['min_ves' => $fund->min_ves];
        $fund->update(['min_ves' => $min, 'low_alerted_at' => null]);
        FinancialAuditLog::record('shipping_fund_minimum', 'shipping_fund', $fund->id, $before, ['min_ves' => $fund->min_ves], null, $by->id);
        $this->checkLow($fund->id);
    }

    /** El fondo de esa agencia, apartado; si no tiene, se crea con su cuenta de la caja. */
    private function fundOf(User $agency): ShippingFund
    {
        $fund = ShippingFund::where('agency_id', $agency->id)->lockForUpdate()->first();
        if ($fund) {
            return $fund;
        }
        $account = FinancialAccount::create(['name' => "Fondo de envíos — {$agency->names}", 'kind' => FinancialAccount::SHIPPING_FUND, 'currency' => 'VES',
            'agency_id' => $agency->id, 'opening_balance' => 0, 'opening_date' => now()->toDateString(), 'is_active' => true]);

        return ShippingFund::create(['agency_id' => $agency->id, 'financial_account_id' => $account->id]);
    }

    /** Solo letras y números: «000 123-456» y «000123456» son la misma. */
    private static function reference(string $raw): string
    {
        $clean = mb_substr((string) preg_replace('/[^A-Za-z0-9]/', '', $raw), 0, 60);

        return $clean !== '' ? strtoupper($clean) : self::fail('reference', 'Escribe la referencia del pago móvil.');
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Descontar

    /** Algo cambió en la guía de ese pedido: el fondo se pone al día. Nunca frena lo que lo llamó. */
    public static function touched(int $orderId): void
    {
        try {
            if (self::ready() && ShippingFund::exists()) {
                app(self::class)->syncOrder($orderId);
            }
        } catch (Throwable $e) {
            report($e); // el repaso de cada hora lo vuelve a intentar
        }
    }

    public function syncOrder(int $orderId): void
    {
        $order = Order::with('status:id,description')->find($orderId);
        if (!$order) {
            return; // lo que se gastó en un pedido borrado, se gastó
        }
        $fundId = Guide::where('active_order_id', $orderId)->value('shipping_fund_id')
            ?? ($order->agency_id ? ShippingFund::where('agency_id', $order->agency_id)->whereNotNull('started_on')->value('id') : null);
        if (!$fundId) {
            return;
        }
        DB::transaction(function () use ($order, $fundId) {
            $fund = ShippingFund::whereKey($fundId)->lockForUpdate()->firstOrFail();
            $row = Guide::where('active_order_id', $order->id)->first();
            if (!$order->courier_shipment || !$order->courier_guide_photo) {
                $row && $this->release($row, 'El pedido ya no es una encomienda.');

                return;
            }
            if ($row || $this->belongs($order, $fund)) {
                $this->settle($order, $fund, $row);
            }
        });
        $this->checkLow($fundId);
    }

    /** Una guía sin línea todavía: es del fondo si la agencia subió su primera foto desde que empezó y no se pagó ya desde el banco. */
    private function belongs(Order $order, ShippingFund $fund): bool
    {
        $start = $fund->started_on?->toDateString();

        return $start !== null && (int) $order->agency_id === $fund->agency_id && $order->courier_guide_at?->toDateString() >= $start
            && !DB::table('order_activity_logs')->where('order_id', $order->id)->where('action', 'courier_guide')->where('created_at', '<', "{$start} 00:00:00")->exists()
            && !(CourierPayments::ready() && DB::table('courier_payment_orders')->where('active_order_id', $order->id)->exists());
    }

    /** Deja la línea de esa guía como tiene que estar hoy. */
    private function settle(Order $order, ShippingFund $fund, ?Guide $row): void
    {
        $g = app(CourierPayments::class)->ofFund($order);
        $day = max($g['day'], $fund->started_on?->toDateString() ?? $g['day']);
        $info = ['order_name' => mb_substr($g['order'], 0, 60), 'company' => $g['company'], 'guide_number' => $g['guide_number'], 'corrected' => $g['corrected'],
            'rider' => $row?->rider ?? ($order->rider_name ? mb_substr($order->rider_name, 0, 120) : null)];
        if ($row === null || $row->amount === null) {
            $info['guide_day'] = $day;
        }
        [$state, $note, $hint, $amount] = match (true) {
            $g['stop'] === CourierPayments::READING => [Guide::READING, $g['text'], null, $row?->amount],
            $g['stop'] !== null && $g['collect'] => [Guide::COLLECT, $g['text'], 'photo', null],
            // lo que ya se había descontado sigue así hasta que alguien lo mire: ese dinero se gastó
            $g['stop'] !== null => [Guide::REVIEW, $g['text'], $g['unclear'] ? 'photo' : null, $row?->amount],
            $g['usd'] > 0 && $g['ves'] === null => [Guide::REVIEW, 'Falta la tasa Binance de ese día para saber cuántos bolívares fueron.', null, $row?->amount],
            default => [Guide::CHARGED, null, null, ($g['ves'] ?? 0) / 100],
        };
        $info += ['state' => $state, 'note' => $note === null ? null : mb_substr($note, 0, 500), 'hint' => $hint];
        $money = $amount === null ? ['amount' => null, 'rate' => null, 'amount_usd' => null]
            : ($state === Guide::CHARGED ? ['amount' => $amount, 'rate' => $g['rate'], 'amount_usd' => $g['usd'] / 100] : $row->only(['amount', 'rate', 'amount_usd']));

        if ($row === null) {
            Guide::create($info + $money + ['shipping_fund_id' => $fund->id, 'order_id' => $order->id, 'active_order_id' => $order->id, 'moment' => now()]);

            return;
        }
        if ($row->amount === null) {
            $row->update($info + $money + ($amount !== null ? ['moment' => now()] : []));

            return;
        }
        if ($amount !== null && self::cents($amount) === self::cents($row->amount)) {
            $row->update($info);

            return;
        }
        // cambió lo que se había descontado: se anula y nace otra, en su mismo lugar de la lista
        $old = $row->only(['amount', 'guide_day', 'moment']);
        $this->release($row, $amount === null ? 'Es de cobro a destino: se devolvió al fondo.' : 'Cambió de ' . self::bs($row->amount) . ' a ' . self::bs($amount) . '.');
        $new = Guide::create($info + $money + ['shipping_fund_id' => $fund->id, 'order_id' => $order->id, 'active_order_id' => $order->id, 'moment' => $old['moment'],
            'guide_day' => $old['guide_day'], 'previous_amount' => $old['amount']]);
        $row->update(['replaced_by' => $new->id]);
    }

    private function release(Guide $row, string $reason): void
    {
        $row->update(['active_order_id' => null, 'voided_at' => now(), 'void_reason' => $reason]);
    }

    /**
     * El repaso (cada hora, y antes de registrar los pagos del banco): las guías que esperan, las que cambiaron después y las que se
     * quedaron sin línea. Si algo falló en el momento, aquí se arregla.
     */
    public function sweep(?int $fundId = null): int
    {
        if (!self::ready()) {
            return 0;
        }
        $ids = collect();
        foreach (ShippingFund::whereNotNull('started_on')->when($fundId, fn ($q) => $q->whereKey($fundId))->get() as $fund) {
            $ids = $ids->merge(DB::table('orders')->where('agency_id', $fund->agency_id)->where('courier_shipment', true)->whereNotNull('courier_guide_photo')
                ->where('courier_guide_at', '>=', $fund->started_on->toDateString() . ' 00:00:00')
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('shipping_fund_guides as g')->whereColumn('g.active_order_id', 'orders.id'))->pluck('id'));
        }
        $ids = $ids->merge(DB::table('shipping_fund_guides as g')->join('orders as o', 'o.id', '=', 'g.active_order_id')
            ->leftJoin('order_courier_costs as c', 'c.order_id', '=', 'g.active_order_id')->when($fundId, fn ($q) => $q->where('g.shipping_fund_id', $fundId))
            ->where(fn ($q) => $q->where('g.state', '!=', Guide::CHARGED)->orWhere('o.courier_shipment', false)->orWhereColumn('c.updated_at', '>', 'g.updated_at'))
            ->pluck('g.active_order_id'))->unique()->sort()->values();
        foreach ($ids as $id) {
            self::touched((int) $id);
        }

        return $ids->count();
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Cuánto queda

    /** Lo que se cargó menos lo que se descontó. */
    public static function balance(int $fundId): float
    {
        return round((float) Topup::where('shipping_fund_id', $fundId)->whereNull('voided_at')->sum('amount')
            - (float) Guide::where('shipping_fund_id', $fundId)->whereNull('voided_at')->sum('amount'), 2);
    }

    /**
     * El saldo, para cuánto alcanza y si queda poco, con lo gastado en los últimos días.
     *
     * @return array{balance: float, per_guide: ?float, guides_left: ?int, days_left: ?int, low: bool, suggested: ?float}
     */
    public function state(ShippingFund $fund): array
    {
        $balance = self::balance($fund->id);
        $spent = $fund->guides()->whereNull('voided_at')->where('amount', '>', 0)->where('guide_day', '>=', now()->subDays(self::HISTORY_DAYS)->toDateString())
            ->selectRaw('SUM(amount) AS total, COUNT(*) AS guides, COUNT(DISTINCT guide_day) AS days')->toBase()->first();
        $perGuide = (int) $spent->guides > 0 ? round($spent->total / $spent->guides, 2) : null;
        $perDay = (int) $spent->days > 0 ? $spent->total / $spent->days : null;

        return ['balance' => $balance, 'per_guide' => $perGuide, 'guides_left' => $perGuide ? max(0, (int) floor($balance / $perGuide)) : null,
            'days_left' => $perDay ? max(0, (int) floor($balance / $perDay)) : null,
            'low' => $fund->started_on !== null && ($balance <= 0 || ($fund->min_ves !== null && $balance < $fund->min_ves) || ($perDay !== null && $balance < self::LOW_DAYS * $perDay)),
            // redondeado hacia arriba, a miles: es un pago móvil que se escribe a mano
            'suggested' => $perDay ? max(1000.0, ceil((self::SUGGEST_DAYS * $perDay - $balance) / 1000) * 1000) : null];
    }

    /** Si queda poco, la campanita del dueño una sola vez; se vuelve a armar cuando ya no queda poco. */
    private function checkLow(int $fundId): void
    {
        $fund = ShippingFund::with('agency:id,names')->find($fundId);
        if (!$fund) {
            return;
        }
        $s = $this->state($fund);
        if (!$s['low']) {
            $fund->low_alerted_at && $fund->update(['low_alerted_at' => null]);

            return;
        }
        // de a uno: dos guías a la vez no mandan dos avisos
        if ($fund->low_alerted_at || ShippingFund::whereKey($fundId)->whereNull('low_alerted_at')->update(['low_alerted_at' => now()]) === 0) {
            return;
        }
        self::tell(self::owners(), "Queda poco en el fondo de envíos de {$fund->agency?->names}", self::lowText($s), self::OWNER_URL, 'warning');
    }

    /** «Quedan Bs 4.200,00: alcanza para unos 3 envíos. Conviene cargar Bs 25.000,00.» */
    public static function lowText(array $s): string
    {
        $left = match (true) {
            $s['balance'] < 0 => 'La agencia puso ' . self::bs(-$s['balance']) . ' de su bolsillo.',
            $s['balance'] <= 0 => 'No queda nada.',
            default => 'Quedan ' . self::bs($s['balance']) . ($s['guides_left'] === null ? '.' : ($s['guides_left'] === 0 ? ': no alcanza para otro envío.'
                : ': alcanza para ' . ($s['guides_left'] === 1 ? '1 envío más.' : "unos {$s['guides_left']} envíos."))),
        };

        return $left . ($s['suggested'] ? ' Conviene cargar ' . self::bs($s['suggested']) . '.' : ' Conviene cargarlo hoy.');
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Lo que se ve

    /** Lo del dueño: todos los fondos, las agencias a las que se les puede cargar y la última cuenta de donde salió. */
    public function forOwner(int $limit = 20): array
    {
        if (!self::ready()) {
            return ['ready' => false];
        }
        $last = Topup::whereNull('voided_at')->with('movement:id,from_account_id')->latest('id')->first();

        return [
            'ready' => true, 'today' => now()->toDateString(), 'oldest' => now()->subDays(self::OLDEST_DAYS)->toDateString(),
            'funds' => ShippingFund::with('agency:id,names')->where(fn ($q) => $q->whereNotNull('started_on')->orWhereHas('topups'))->orderBy('id')->get()
                ->map(fn (ShippingFund $f) => $this->detail($f, true, $limit))->all(),
            'agencies' => User::whereNull('deactivated_at')->whereHas('role', fn ($q) => $q->where('description', 'Agencia'))->orderBy('names')->get(['id', 'names'])
                ->map(fn (User $a) => ['id' => $a->id, 'name' => $a->names])->all(),
            'accounts' => FinancialAccount::where('is_active', true)->where('currency', 'VES')->whereNotIn('kind', FinancialAccount::MANAGED)->orderBy('name')->get(['id', 'name'])
                ->map(fn ($a) => ['id' => $a->id, 'name' => $a->name])->all(),
            'last_account' => $last?->movement?->from_account_id, 'last_agency' => $last?->fund?->agency_id ?? self::mostCouriers(),
        ];
    }

    /** La primera vez: la agencia que más encomiendas lleva, ya elegida (si no hay, la elige él). */
    private static function mostCouriers(): ?int
    {
        return Order::where('courier_shipment', true)->whereNotNull('agency_id')->where('created_at', '>=', now()->subDays(60))
            ->groupBy('agency_id')->orderByRaw('COUNT(*) DESC')->value('agency_id');
    }

    /** ¿Esa agencia tiene un fondo encendido? */
    public static function has(int $agencyId): bool
    {
        return self::ready() && ShippingFund::where('agency_id', $agencyId)->whereNotNull('started_on')->exists();
    }

    /** Lo de una agencia: solo su fondo. Null = no tiene. */
    public function forAgency(int $agencyId, int $limit = 20): ?array
    {
        $fund = self::ready() ? ShippingFund::with('agency:id,names')->where('agency_id', $agencyId)->whereNotNull('started_on')->first() : null;

        return $fund ? $this->detail($fund, false, $limit) : null;
    }

    private function detail(ShippingFund $fund, bool $owner, int $limit): array
    {
        $s = $this->state($fund);
        $waiting = $fund->guides()->whereNull('voided_at')->whereIn('state', [Guide::READING, Guide::REVIEW, Guide::COLLECT])->selectRaw('state, COUNT(*) AS n')->groupBy('state')->pluck('n', 'state');
        $entries = $this->entries($fund, $s['balance'], $limit + 1);

        return ['id' => $fund->id, 'agency' => $fund->agency?->names, 'on' => $fund->started_on !== null, 'started_on' => $fund->started_on?->toDateString(),
            'balance' => $s['balance'], 'guides_left' => $s['guides_left'], 'low' => $s['low'],
            'loaded' => round((float) $fund->topups()->whereNull('voided_at')->sum('amount'), 2), 'spent' => round((float) $fund->guides()->whereNull('voided_at')->sum('amount'), 2),
            'waiting' => ['reading' => (int) ($waiting[Guide::READING] ?? 0), 'review' => (int) ($waiting[Guide::REVIEW] ?? 0), 'collect' => (int) ($waiting[Guide::COLLECT] ?? 0)],
            'entries' => array_map(fn ($e) => $this->shown($e, $owner), array_slice($entries, 0, $limit)), 'more' => count($entries) > $limit,
        ] + ($owner ? ['days_left' => $s['days_left'], 'suggested' => $s['suggested'], 'min_ves' => $fund->min_ves]
            // lo que la agencia todavía no confirma: se le pregunta arriba, no perdido en la lista
            : ['to_confirm' => $fund->topups()->whereNull('voided_at')->where(fn ($q) => $q->whereNull('answer')->orWhere('answer', Topup::MISSING))->orderBy('id')->get()
                ->map(fn (Topup $t) => ['id' => $t->id, 'amount' => $t->amount, 'reference' => $t->reference, 'paid_on' => $t->paid_on->toDateString(), 'answer' => $t->answer])->all()]);
    }

    /**
     * Las cargas y las guías juntas, de la más nueva a la más vieja, cada una con lo que quedó después. Se cuenta desde el saldo de hoy hacia
     * atrás: no hace falta leer todo el historial. La línea que se corrigió no sale: la nueva dice cuánto era.
     *
     * @return list<array{kind: string, row: Topup|Guide, moment: CarbonImmutable, change: float, after: float}>
     */
    public function entries(ShippingFund $fund, float $balance, ?int $limit = null): array
    {
        $take = fn ($q) => $limit === null ? $q : $q->limit($limit);
        $topups = $take($fund->topups()->with('movement:id,receipt_path')->orderByDesc('created_at')->orderByDesc('id'))->get()
            ->map(fn (Topup $t) => ['kind' => 'topup', 'row' => $t, 'moment' => $t->created_at, 'change' => $t->voided_at ? 0.0 : $t->amount]);
        $guides = $take($fund->guides()->with('order')->whereNull('replaced_by')->where(fn ($q) => $q->whereNull('voided_at')->orWhere('amount', '>', 0))
            ->orderByDesc('moment')->orderByDesc('id'))->get()
            ->map(fn (Guide $g) => ['kind' => 'guide', 'row' => $g, 'moment' => $g->moment, 'change' => $g->voided_at ? 0.0 : -(float) $g->amount]);
        // en el mismo segundo, primero fue la carga: las guías de ese día se descuentan al abrir el fondo
        $all = $topups->toBase()->merge($guides->toBase())->sort(fn ($a, $b) => $b['moment'] <=> $a['moment'] ?: $a['kind'] <=> $b['kind'] ?: $b['row']->id <=> $a['row']->id)->values();
        $all = $limit === null ? $all : $all->take($limit);
        $after = self::cents($balance);

        return $all->map(function ($e) use (&$after) {
            $e['after'] = $after / 100;
            $after -= self::cents($e['change']);

            return $e;
        })->all();
    }

    private function shown(array $e, bool $owner): array
    {
        $row = $e['row'];
        $common = ['key' => "{$e['kind']}-{$row->id}", 'id' => $row->id, 'kind' => $e['kind'], 'at' => $e['moment']->format('Y-m-d H:i'), 'amount' => $row->amount,
            'after' => $e['after'], 'voided' => $row->voided_at ? (string) $row->void_reason : null];
        if ($e['kind'] === 'topup') {
            return $common + ['paid_on' => $row->paid_on->toDateString(), 'reference' => $row->reference, 'answer' => $row->answer]
                + ($owner ? ['movement_id' => $row->cash_movement_id] : []);
        }

        return $common + ['order' => $row->order_name, 'company' => $row->company, 'guide_number' => $row->guide_number, 'rider' => $row->rider,
            'day' => $row->guide_day->toDateString(), 'state' => self::stateOf($row), 'note' => self::noteOf($row, $owner), 'previous' => $row->previous_amount,
            'corrected' => $row->corrected, 'photo_url' => $row->order ? DeliveryCase::guidePhotoUrl($row->order) : null, 'order_id' => $row->order_id,
            'new_photo' => !$owner && $row->voided_at === null && $row->hint === 'photo' && in_array($row->state, [Guide::REVIEW, Guide::COLLECT], true)]; // la agencia la arregla ahí mismo
    }

    /** «Leyendo» se cree unos minutos: si la IA no contestó, hay que mirarla. */
    public static function stateOf(Guide $g): string
    {
        return $g->state === Guide::READING && $g->updated_at?->lt(now()->subMinutes(self::READING_MINUTES)) ? Guide::REVIEW : $g->state;
    }

    /** Por qué espera esa guía. A la agencia no se le dicen los promedios ni los pedidos de otros: solo qué puede hacer ella. */
    public static function noteOf(Guide $g, bool $owner): ?string
    {
        $state = self::stateOf($g);

        return match (true) {
            $g->voided_at !== null, $state === Guide::CHARGED => null,
            $state === Guide::READING => 'Se está leyendo la guía: en un momento se descuenta.',
            $state === Guide::COLLECT => $owner ? 'El envío lo pagaría el cliente: no se descuenta.'
                : 'El envío lo pagaría el cliente: no se descuenta. Pide en la oficina una guía con el envío pagado y sube la foto nueva.',
            $owner => $g->state === Guide::READING ? 'La IA no pudo leer la guía. Corrige el monto en el pedido, en «Finanzas».'
                : ($g->note === null || str_contains($g->note, 'orrígelo') ? $g->note : $g->note . ' Mira la guía y confirma el monto en el pedido, en «Finanzas».'),
            $g->hint === 'photo' => 'No se lee bien la guía. Sube una foto más clara: completa, sin reflejo y donde se vean el monto y que ya está pagada.',
            default => 'El dueño la está revisando.',
        };
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Avisos

    /** Lo que «Tu día» le dice al dueño: los fondos donde queda poco, las cargas que no llegaron y las guías que esperan. */
    public function forCalendar(): array
    {
        if (!self::ready()) {
            return [];
        }

        return ShippingFund::with('agency:id,names')->whereNotNull('started_on')->get()->map(function (ShippingFund $f) {
            $s = $this->state($f);
            $rows = $f->guides()->whereNull('voided_at')->whereIn('state', [Guide::REVIEW, Guide::COLLECT, Guide::READING])->get();
            $states = $rows->countBy(fn (Guide $g) => self::stateOf($g));

            return ['agency' => (string) $f->agency?->names, 'low' => $s['low'], 'text' => self::lowText($s), 'review' => (int) $states->get(Guide::REVIEW, 0),
                'collect' => (int) $states->get(Guide::COLLECT, 0),
                'missing' => $f->topups()->whereNull('voided_at')->where('answer', Topup::MISSING)->get()->map(fn (Topup $t) => ['amount' => self::bs($t->amount), 'day' => $t->paid_on->format('d/m'),
                    'reference' => $t->reference])->all()];
        })->filter(fn ($f) => $f['low'] || $f['review'] || $f['collect'] || $f['missing'] !== [])->values()->all();
    }

    /** La IA vio que la guía salió con cobro a destino: se le avisa a la agencia para que la cambie. También sin fondo. */
    public static function tellCollect(int $orderId): void
    {
        try {
            $order = Order::find($orderId);
            $agency = $order?->agency_id ? User::whereNull('deactivated_at')->find($order->agency_id) : null;
            if ($agency && $order->courier_shipment && CourierCosts::awaitsCollect(OrderCourierCost::where('order_id', $orderId)->first())) {
                self::tell([$agency], "La guía del pedido {$order->name} salió con cobro a destino",
                    'Así la pagaría el cliente. Pide en la oficina una guía con el envío ya pagado y sube la foto nueva en el pedido.', '/orders', 'warning');
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function owners(): Collection
    {
        return User::whereNull('deactivated_at')->whereHas('role', fn ($q) => $q->where('description', 'Admin'))->get();
    }

    /** @param iterable<User> $users */
    private static function tell(iterable $users, string $title, string $message, string $url, string $type = 'info'): void
    {
        foreach ($users as $user) {
            try {
                $user->notify(new ShippingFundNotification($title, $message, $url, $type));
            } catch (Throwable $e) {
                report($e); // un aviso que no sale no frena lo demás
            }
        }
    }

    // ---------------------------------------------------------------------------------------------------------------

    private static function bs(float|string $amount): string
    {
        return ExpenseRules::amount((float) $amount, 'VES');
    }

    private static function cents(float $v): int
    {
        return (int) round($v * 100);
    }

    private static function assertReady(): void
    {
        self::ready() || self::fail('amount', 'Todavía no se puede: falta actualizar la base de datos.');
    }

    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
