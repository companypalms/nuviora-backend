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
 * - Lo que se anuló tampoco, mientras no cambien la guía ni su monto, aunque cambie de cuenta: solo si el dueño lo marca. Lo que desmarcó
 *   («la pagué aparte») sale de la lista: no vuelve aunque se corrija su monto (las dos marcas, en pay_skip).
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

    /** Si el dueño dijo que esa guía ya la pagó aparte: no está por registrar, ni sola ni a mano. */
    public static function apart(?OrderCourierCost $row): bool
    {
        return ($row?->pay_skip['why'] ?? null) === self::APART && self::sameNumber($row);
    }

    /** Por qué no sale sola una guía cuyo pago se anuló (null = nada lo impide, o ya cambió la guía o su monto). */
    public static function skipped(?OrderCourierCost $row): ?string
    {
        $skip = $row?->pay_skip;
        if (($skip['why'] ?? null) !== self::VOIDED || !self::sameNumber($row)) {
            return null;
        }
        // sin monto todavía (se está leyendo o quedó por revisar), sigue anulada
        $same = $row->amount_usd === null || (($skip['amount'] ?? null) !== null ? $skip['amount'] === self::cents($row->amount) && ($skip['currency'] ?? null) === $row->currency
            : ($skip['usd'] ?? null) === self::cents($row->amount_usd));

        return $same ? 'Se anuló su pago.' : null;
    }

    /** Si sigue siendo la guía que se marcó. Sin número, sí: se está leyendo, o no se leyó y no se sabe que sea otra (replaced). */
    private static function sameNumber(OrderCourierCost $row): bool
    {
        $marked = $row->pay_skip['number'] ?? null;

        return $marked === null || $marked === $row->guide_number
            || ($row->guide_number === null && ($row->amount_usd === null || !in_array($marked, array_column($row->replaced ?? [], 'number'), true)));
    }

    /** @param Collection<int, ?object> $orders por order_id, la línea del pago que se anula (null = la desmarcó el dueño) */
    public static function skip(Collection $orders, string $why): void
    {
        if (!self::ready()) {
            return;
        }
        $photos = DB::table('orders')->whereIn('id', $orders->keys())->pluck('courier_guide_photo', 'id');
        foreach (OrderCourierCost::whereIn('order_id', $orders->keys())->get() as $row) {
            $paid = $orders[$row->order_id];
            // si al anular hay otra foto leyéndose o por revisar, lo que dice la fila no es firme: vale lo que se pagó
            $firm = $paid === null || (CourierCosts::replacedPending($row) === []
                && ($row->corrected_at !== null ? $row->photo === $photos[$row->order_id] : $row->status === OrderCourierCost::READ));
            $before = ($row->pay_skip['why'] ?? null) === $why ? ($row->pay_skip['number'] ?? null) : null;
            $mark = $firm ? ['number' => $row->guide_number ?? $paid?->guide_number ?? $before, 'currency' => $row->currency, 'amount' => self::cents($row->amount),
                'usd' => self::cents($row->amount_usd)] : ['number' => $paid->guide_number, 'currency' => null, 'amount' => null, 'usd' => self::cents($paid->usd)];
            // sin updated_at: la guía no cambió, y con él los pagos se volverían a comparar
            DB::table('order_courier_costs')->where('id', $row->id)->update(['pay_skip' => json_encode(['why' => $why, 'at' => now()->toDateTimeString()] + $mark)]);
        }
    }

    /** @param list<int> $orderIds */
    public static function forget(array $orderIds): void
    {
        if ($orderIds !== [] && self::ready()) {
            DB::table('order_courier_costs')->whereIn('order_id', $orderIds)->whereNotNull('pay_skip')->update(['pay_skip' => null]);
        }
    }

    private static function cents(?float $v): ?int
    {
        return $v === null ? null : (int) round($v * 100);
    }

    /** La guía de antes la pagó aparte y ahora tiene otra: lo que dice el pedido puede traer las dos. */
    private static function halfPaid(?OrderCourierCost $row): ?string
    {
        return ($row?->pay_skip['why'] ?? null) === self::APART && !self::sameNumber($row)
            ? "Dijiste que su guía anterior ({$row->pay_skip['number']}) la pagaste aparte: revisa que este monto no la traiga también." : null;
    }

    /**
     * Las guías que podrían ser el mismo cobro que otra (por order_id, el motivo). La que no tiene número no se puede comparar. Su número:
     * - ya se pagó en otro pedido;
     * - también estuvo en otro pedido que después cambió de guía (pudo ser una foto equivocada);
     * - está en otro pedido, y este se corrigió a mano (o las dos se leyeron a la vez). El que quedó corregido a $0 ya está aclarado.
     *
     * @param Collection<int, array> $guides de CourierPayments
     * @return array<int, string>
     */
    public static function doubts(Collection $guides): array
    {
        $half = OrderCourierCost::whereIn('order_id', $guides->pluck('order_id'))->whereNotNull('pay_skip')->get()->mapWithKeys(fn ($r) => [$r->order_id => self::halfPaid($r)])->filter();
        $why = $half->all() + $guides->whereNull('guide_number')->mapWithKeys(fn ($g) => [$g['order_id'] => 'No se leyó el número de su guía: revisa que no esté también en otro pedido.'])->all();
        $guides = $guides->whereNotNull('guide_number')->whereNotIn('order_id', $half->keys()->all());
        if ($guides->isEmpty()) {
            return $why;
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

        return $why + array_map(fn ($x) => "Su guía {$x[0]} también está en el pedido " . ($names[$x[1]] ?? "#{$x[1]}") . ': revisa que no sea el mismo cobro.', $out);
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
     * «Elegir cuenta», «Cambiar» y «Quitar». $seen son las guías que vio el dueño (también las que están por revisar), $apart las que
     * desmarcó porque ya las pagó, y $again las de un pago anulado que marcó para que salgan otra vez.
     *
     * @param list<int> $seen
     * @param list<int> $apart
     * @param list<int> $again
     */
    public function choose(string $company, ?int $accountId, array $seen, array $apart, array $again, User $by): string
    {
        if (!self::ready()) {
            throw ValidationException::withMessages(['company' => 'Todavía no se puede: falta actualizar la base de datos.']);
        }

        return app(CourierPayments::class)->withPending($company, $accountId === null ? null : $seen, function (?Collection $list) use ($company, $accountId, $apart, $again, $by) {
            $before = self::accountId($company);
            $account = $accountId === null ? null : FinancialAccount::find($accountId);
            if ($accountId !== null) {
                if ($problem = self::problem($account)) {
                    throw ValidationException::withMessages(['financial_account_id' => $problem]);
                }
                $ids = $list->pluck('order_id');
                self::skip($ids->intersect($apart)->mapWithKeys(fn ($id) => [$id => null]), self::APART);
                self::forget($list->where('apart', true)->pluck('order_id')->merge($ids->intersect($again))->diff($apart)->values()->all()); // las que volvió a marcar
            }
            Setting::set(self::ACCOUNT . $company, (string) ($accountId ?? 0));
            FinancialAuditLog::record('courier_auto_account', 'courier_payment', null, ['company' => $company, 'financial_account_id' => $before],
                ['company' => $company, 'financial_account_id' => $accountId, 'apart' => $apart, 'again' => $again], null, $by->id);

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
