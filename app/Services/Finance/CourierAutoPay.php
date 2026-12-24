<?php

namespace App\Services\Finance;

use App\Models\CourierPayment;
use App\Models\FinancialAccount;
use App\Models\FinancialAuditLog;
use App\Models\FinancialTransaction as Tx;
use App\Models\OrderCourierCost;
use App\Models\Setting;
use App\Models\User;
use App\Services\Storefront\StorefrontRules;
use App\Support\DbRetry;
use App\Support\SchemaCheck;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * El pago a MRW y Zoom se registra solo (dueño, 23/12/2026, pregunta 121; FICHA-CINCO-ARREGLOS-DE-DINERO, versión D). El dueño elige una
 * vez la cuenta de cada empresa; cada madrugada (finance:courier-pay) sale un pago por empresa y por día de las guías, hasta ayer.
 * - Sin cuenta elegida, todo sigue a mano. Quitarla lo apaga.
 * - Lo dudoso no sale solo (doubts): queda en la tarjeta con su motivo, para registrarlo a mano.
 * - Lo que se anuló tampoco, mientras no cambien la guía ni su monto. Lo que el dueño desmarcó («la pagué aparte») sale de la lista: no
 *   vuelve aunque se corrija su monto, solo si es otra guía (las dos, en pay_skip).
 * - Si se corrige una guía de un pago hecho por el sistema, la caja se ajusta sola esa noche. Los hechos a mano, no.
 * Las guías, las sumas y el candado son los de CourierPayments: aquí solo se decide qué sale solo.
 */
class CourierAutoPay
{
    private const ACCOUNT = 'finance.courier_pay_auto.'; // + la empresa

    /** Por qué el dueño no quiere que una guía salga sola (pay_skip.why). */
    public const VOIDED = 'voided';
    public const APART = 'apart';

    /** Si ya corrió su migración (el código puede llegar antes). */
    public static function ready(): bool
    {
        return CourierPayments::ready() && SchemaCheck::hasColumn('courier_payments', 'automatic')
            && SchemaCheck::hasColumn('courier_payment_orders', 'amount') && SchemaCheck::hasColumn('order_courier_costs', 'pay_skip');
    }

    // ---------------------------------------------------------------------------------------------------------------
    // La cuenta de cada empresa

    public static function accountId(string $company): ?int
    {
        return self::ready() ? ((int) Setting::get(self::ACCOUNT . $company, 0) ?: null) : null;
    }

    /** La cuenta elegida y, si ya no sirve, por qué (null = no hay ninguna elegida). */
    public static function account(string $company): ?array
    {
        $id = self::accountId($company);
        if ($id === null) {
            return null;
        }
        $a = FinancialAccount::find($id);

        return ['id' => $id, 'name' => $a?->name, 'currency' => $a?->currency, 'problem' => self::problem($a), 'model' => $a];
    }

    private static function problem(?FinancialAccount $a): ?string
    {
        return match (true) {
            $a === null => 'La cuenta elegida ya no existe: elige otra.',
            !$a->is_active || $a->isAgencyCash() => "La cuenta {$a->name} está inactiva: elige otra.",
            !in_array($a->currency, CashLedger::OUT_CURRENCIES, true) => 'Elige una cuenta en bolívares, en dólares o en USDT.',
            default => null,
        };
    }

    /** Lo que la ventana necesita saber de cada cuenta: desde cuándo cuenta y si le ajustaron el saldo desde que se registran estos pagos. */
    public static function accountsInfo(string $start): array
    {
        $adjusted = Tx::where('kind', Tx::ADJUSTMENT)->whereNull('voided_at')->where('occurred_on', '>=', $start)
            ->groupBy('financial_account_id')->selectRaw('financial_account_id, MAX(occurred_on) AS last')->pluck('last', 'financial_account_id');

        return FinancialAccount::where('is_active', true)->whereIn('currency', CashLedger::OUT_CURRENCIES)->where('kind', '!=', FinancialAccount::AGENCY_CASH)
            ->get()->map(fn ($a) => ['id' => $a->id, 'opening' => $a->opening_date->toDateString(),
                'adjusted' => isset($adjusted[$a->id]) ? substr((string) $adjusted[$a->id], 0, 10) : null])->values()->all();
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Qué no sale solo

    /** Lo que identifica lo que se cobró por una guía: si cambia, vuelve a salir sola. */
    public static function mark(OrderCourierCost $row): array
    {
        return ['number' => $row->guide_number, 'currency' => $row->currency, 'amount' => $row->amount === null ? null : (int) round($row->amount * 100)];
    }

    /** Si el dueño dijo que esa guía ya la pagó aparte: no está por registrar, ni sola ni a mano. */
    public static function apart(?OrderCourierCost $row): bool
    {
        return ($row?->pay_skip['why'] ?? null) === self::APART && ($row->pay_skip['number'] ?? null) === $row->guide_number;
    }

    /** Por qué el dueño no quiere que salga sola (null = nada lo impide, o la guía ya cambió). */
    public static function skipped(?OrderCourierCost $row): ?string
    {
        $skip = $row?->pay_skip;
        if (!$skip || $skip['why'] === self::APART) {
            return null;
        }
        foreach (self::mark($row) as $key => $value) { // uno por uno: la base puede devolver las claves en otro orden
            if (($skip[$key] ?? null) !== $value) {
                return null;
            }
        }

        return 'Se anuló su pago.';
    }

    /** @param list<int> $orderIds */
    public static function skip(array $orderIds, string $why): void
    {
        if (!self::ready()) {
            return;
        }
        foreach (OrderCourierCost::whereIn('order_id', $orderIds)->get() as $row) {
            // sin updated_at: la guía no cambió, y con él los pagos se volverían a comparar
            DB::table('order_courier_costs')->where('id', $row->id)->update(['pay_skip' => json_encode(self::mark($row) + ['why' => $why, 'at' => now()->toDateTimeString()])]);
        }
    }

    /**
     * Las guías que podrían ser el mismo cobro que otra (por order_id, el motivo). Su número:
     * - ya se pagó en otro pedido;
     * - también estuvo en otro pedido que después cambió de guía (pudo ser una foto equivocada);
     * - está en otro pedido, y este se corrigió a mano (o las dos se leyeron a la vez). El que quedó corregido a $0 ya está aclarado.
     *
     * @param Collection<int, array> $guides de CourierPayments
     * @return array<int, string>
     */
    public static function doubts(Collection $guides): array
    {
        $guides = $guides->filter(fn ($g) => ($g['guide_number'] ?? null) !== null);
        if ($guides->isEmpty()) {
            return [];
        }
        $numbers = $guides->pluck('guide_number')->unique()->values()->all();
        $paid = DB::table('courier_payment_orders as l')->join('courier_payments as p', 'p.id', '=', 'l.courier_payment_id')->whereNotNull('l.active_order_id')
            ->whereNull('p.voided_at')->whereIn('l.guide_number', $numbers)->get(['l.order_id', 'l.guide_number', 'p.company'])->groupBy('guide_number');
        $rows = OrderCourierCost::whereIn('guide_number', $numbers)->get()->groupBy('guide_number');
        $before = OrderCourierCost::whereNotNull('replaced')->get(['id', 'order_id', 'replaced'])
            ->flatMap(fn ($r) => array_map(fn ($x) => (object) ['order_id' => $r->order_id, 'guide_number' => (string) ($x['number'] ?? ''), 'company' => $x['company'] ?? null], $r->replaced ?? []))
            ->groupBy('guide_number');
        $out = [];
        foreach ($guides as $g) {
            $mine = $rows->get($g['guide_number'])?->firstWhere('order_id', $g['order_id']);
            $same = fn (?Collection $list, string $field = 'company') => ($list ?? collect())->first(fn ($x) => (int) $x->order_id !== $g['order_id']
                && ($x->{$field} === null || $g['company'] === null || $x->{$field} === $g['company'])); // MRW y Zoom pueden repetir un número
            $twin = $same($rows->get($g['guide_number'])?->filter(fn ($r) => $mine?->corrected_at !== null
                ? !($r->corrected_at !== null && (float) $r->amount_usd === 0.0) : $r->corrected_at === null && $r->status === OrderCourierCost::READ), 'guide_company');
            $found = $same($paid->get($g['guide_number'])) ?? $twin ?? $same($before->get($g['guide_number']));
            if ($found) {
                $out[$g['order_id']] = [$g['guide_number'], (int) $found->order_id];
            }
        }
        $names = DB::table('orders')->whereIn('id', array_column($out, 1))->pluck('name', 'id');

        return array_map(fn ($x) => "Su guía {$x[0]} también está en el pedido " . ($names[$x[1]] ?? "#{$x[1]}") . ': revisa que no sea el mismo cobro.', $out);
    }

    /** Por qué esa guía, que está lista, no sale sola de esa cuenta (null = sale sola). */
    public static function why(array $g, FinancialAccount $a): ?string
    {
        return $g['skip'] ?? $g['doubt'] ?? match (true) {
            $g['day'] <= $a->opening_date->toDateString() => "Es de antes del saldo inicial de {$a->name}: ya está en ese saldo.",
            $a->currency === 'VES' && $g['ves'] === null => 'Falta la tasa Binance de ese día.',
            default => null,
        };
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Encender y apagar

    /**
     * «Elegir cuenta», «Cambiar» y «Quitar». $seen son las guías que el dueño vio por registrar y $apart las que desmarcó.
     *
     * @param list<int> $seen
     * @param list<int> $apart
     */
    public function choose(string $company, ?int $accountId, array $seen, array $apart, User $by): string
    {
        if (!self::ready()) {
            throw ValidationException::withMessages(['company' => 'Todavía no se puede: falta actualizar la base de datos.']);
        }

        return app(CourierPayments::class)->withPending($company, $accountId === null ? null : $seen, function (?Collection $list) use ($company, $accountId, $apart, $by) {
            $before = self::accountId($company);
            $account = $accountId === null ? null : FinancialAccount::find($accountId);
            if ($accountId !== null) {
                if ($problem = self::problem($account)) {
                    throw ValidationException::withMessages(['financial_account_id' => $problem]);
                }
                self::skip(array_values(array_intersect($list->pluck('order_id')->all(), $apart)), self::APART);
                // las que dejó marcadas salen solas, aunque antes las hubiera apartado o anulado
                $back = $list->filter(fn ($g) => $g['apart'] || $g['skip'] !== null)->pluck('order_id')->diff($apart)->all();
                DB::table('order_courier_costs')->whereIn('order_id', $back)->update(['pay_skip' => null]);
            }
            Setting::set(self::ACCOUNT . $company, (string) ($accountId ?? 0));
            FinancialAuditLog::record('courier_auto_account', 'courier_payment', null, ['company' => $company, 'financial_account_id' => $before],
                ['company' => $company, 'financial_account_id' => $accountId, 'apart' => $apart], null, $by->id);

            return $account ? "Listo: cada madrugada, lo de {$company} sale solo de {$account->name}." : "Listo: lo de {$company} vuelve a registrarse a mano.";
        });
    }

    // ---------------------------------------------------------------------------------------------------------------
    // La madrugada

    /**
     * Ajusta los pagos del sistema que ya no coinciden y registra las guías hasta ayer. Cada pago es un intento aparte: si uno falla, los
     * demás siguen. Correrlo otra vez no repite nada.
     *
     * @return array{adjusted: list<string>, paid: list<string>, failed: list<string>}
     */
    public function run(): array
    {
        $done = ['adjusted' => [], 'paid' => [], 'failed' => []];
        if (!self::ready()) {
            return $done;
        }
        $payments = app(CourierPayments::class);
        foreach (StorefrontRules::COURIERS as $company) {
            $account = self::account($company);
            if ($account === null) {
                continue;
            }
            foreach ($this->attempt($done, $company, fn () => $payments->movedAlone($company)) ?? [] as $id) {
                $this->keep($done, 'adjusted', "{$company}, pago {$id}", fn () => $payments->adjustAlone($id));
            }
            if ($account['problem'] !== null) {
                $done['failed'][] = "{$company}: {$account['problem']}";
                continue;
            }
            foreach ($this->attempt($done, $company, fn () => $payments->daysAlone($company, $account['model'])) ?? [] as $day => $orderIds) {
                $this->keep($done, 'paid', "{$company} del {$day}", fn () => $payments->payAlone($company, $day, $orderIds, $account['model']));
            }
        }

        return $done;
    }

    /** @param Closure(): ?CourierPayment $do */
    private function keep(array &$done, string $list, string $what, Closure $do): void
    {
        $p = $this->attempt($done, $what, $do);
        if ($p !== null) {
            $done[$list][] = "{$p->company}, guías del {$p->guide_day->format('j/n')}: " . ($p->voided_at ? 'anulado, quedaron en $0' : "{$p->amount} {$p->currency}");
        }
    }

    private function attempt(array &$done, string $what, Closure $do): mixed
    {
        try {
            return DbRetry::onConflict($do);
        } catch (ValidationException $e) {
            $done['failed'][] = "{$what}: {$e->getMessage()}";
        } catch (\Throwable $e) {
            report($e);
            $done['failed'][] = "{$what}: {$e->getMessage()}";
        }

        return null;
    }
}
