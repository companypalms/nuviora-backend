<?php

namespace App\Services\Finance;

use App\Models\EditorCommission;
use App\Models\Earning;
use App\Models\FinancialAuditLog;
use App\Models\LeaderCommission;
use App\Models\TeamPayment;
use App\Models\User;
use App\Services\Calendar\Calendar;
use App\Services\Calendar\Rules\ExpenseRules;
use App\Services\Editors\CommissionRules;
use App\Services\Meta\Queue\EditorRules;
use App\Services\Metrics\PersonName;
use App\Models\Expense;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Plan «.237» (dinero-13 = calendario-6; dueño 14/12/2026): los pagos al equipo. En «Tu día», «Pagar a las vendedoras» (por
 * persona y semana, de lunes a domingo) y «Pagar la comisión del líder de editores» (por persona y quincena) traen «Registrar
 * pago»: cuánto, cuándo y de qué cuenta. Sale de la caja ese día (CashLedger::syncTeamPayment) y la ganancia no cambia: la
 * comisión de la vendedora ya se restó al entregar, y la del líder no se resta en ninguna parte (por decidir). Cada persona
 * tiene un solo pago por semana (o quincena); un pago se anula con su motivo y vuelve a quedar por pagar. Las dos tareas se
 * tildan solas cuando cada persona tiene su pago (Calendar\Rules\ReminderRules).
 */
class TeamPayments
{
    /**
     * Lo que ganó cada vendedora esa semana (de lunes a domingo, por la fecha de cada comisión), igual que su pantalla de
     * Ganancias (EarningsService::forUser): comisiones por pedido, upsells y, si es líder, su parte del grupo.
     *
     * @return list<array{id: int, name: string, orders: float, upsells: float, leadership: float, total: float}>
     */
    public function sellerWeek(string $monday): array
    {
        $from = $monday;
        $to = CarbonImmutable::parse($monday)->addDays(6)->toDateString();
        $people = [];
        $earnings = Earning::whereIn('role_type', ['vendedor', 'upsell'])->whereBetween('earning_date', [$from, $to])
            ->selectRaw('user_id, role_type, SUM(amount_usd) AS usd')->groupBy('user_id', 'role_type')->get();
        foreach ($earnings as $e) {
            $people[$e->user_id][$e->role_type === 'upsell' ? 'upsells' : 'orders'] = (float) $e->usd;
        }
        $leaders = LeaderCommission::whereBetween('earning_date', [$from, $to])
            ->selectRaw('leader_id, SUM(amount_usd) AS usd')->groupBy('leader_id')->get();
        foreach ($leaders as $l) {
            $people[$l->leader_id]['leadership'] = (float) $l->usd;
        }
        $names = User::whereIn('id', array_keys($people))->get(['id', 'names', 'surnames'])->keyBy('id');

        $rows = [];
        foreach ($people as $id => $p) {
            $row = ['id' => (int) $id, 'name' => PersonName::of($names->get($id)?->names, $names->get($id)?->surnames) ?: "Usuario {$id}",
                'orders' => round($p['orders'] ?? 0, 2), 'upsells' => round($p['upsells'] ?? 0, 2), 'leadership' => round($p['leadership'] ?? 0, 2)];
            $row['total'] = round($row['orders'] + $row['upsells'] + $row['leadership'], 2);
            if ($row['total'] > 0) {
                $rows[] = $row;
            }
        }
        usort($rows, fn ($a, $b) => $b['total'] <=> $a['total'] ?: strcmp($a['name'], $b['name']));

        return $rows;
    }

    /**
     * «Registrar pago». $data: kind, user_id, period_start, amount, currency, rate (en VES), paid_at y financial_account_id
     * (ya validados en el controlador). Las reglas del negocio fallan con un 422 que dice qué pasa.
     *
     * @return string lo que se le dice al dueño
     */
    public function register(array $data, User $by): string
    {
        $kind = (string) $data['kind'];
        $user = User::findOrFail((int) $data['user_id']);
        $start = CarbonImmutable::parse($data['period_start'])->toDateString();

        return Cache::lock("team-pay:{$kind}:{$user->id}:{$start}", 10)->block(5, function () use ($kind, $user, $start, $data, $by) {
            $name = PersonName::of($user->names, $user->surnames) ?: "Usuario {$user->id}";
            $today = CarbonImmutable::now(config('app.timezone'))->toDateString();
            [$end, $earned] = $kind === TeamPayment::EDITOR_LEADER ? $this->leaderPeriod($user, $name, $start) : $this->sellerPeriod($user->id, $name, $start, $today);

            $what = $kind === TeamPayment::EDITOR_LEADER ? 'esa quincena' : 'esa semana';
            if ($old = $this->active($kind, $user->id, $start)) {
                throw ValidationException::withMessages(['user_id' => "Ya registraste el pago de {$name} de {$what} (" . ExpenseRules::amount($old->amount, $old->currency)
                    . ', el ' . $old->paid_at->format('j/n') . '). Si fue un error, anúlalo primero.']);
            }
            $paidAt = CarbonImmutable::parse($data['paid_at'])->toDateString();
            if ($paidAt > $today) {
                throw ValidationException::withMessages(['paid_at' => 'La fecha no puede ser futura.']);
            }
            $currency = (string) $data['currency'];
            ['rate' => $rate, 'amount_usd' => $usd] = Expense::toUsd((float) $data['amount'], $currency, isset($data['rate']) ? (float) $data['rate'] : null);
            if ($usd <= 0) {
                throw ValidationException::withMessages(['rate' => 'Escribe la tasa del pago en bolívares.']);
            }
            $accountId = isset($data['financial_account_id']) ? (int) $data['financial_account_id'] : null;
            CashLedger::assertAccount($accountId, $currency, $paidAt);

            $payment = DB::transaction(function () use ($kind, $user, $start, $end, $earned, $data, $currency, $rate, $usd, $paidAt, $accountId, $by) {
                $payment = TeamPayment::create([
                    'kind' => $kind, 'user_id' => $user->id, 'period_start' => $start, 'period_end' => $end, 'earned_usd' => $earned,
                    'amount' => round((float) $data['amount'], 2), 'currency' => $currency, 'rate' => $currency === 'VES' ? $rate : null, 'amount_usd' => $usd,
                    'paid_at' => $paidAt, 'financial_account_id' => $accountId, 'recorded_by' => $by->id,
                ]);
                FinancialAuditLog::record('team_payment_created', 'team_payment', $payment->id, null, self::snapshot($payment), null, $by->id);

                return $payment;
            });
            Calendar::forgetToday();

            return 'Pago registrado: ' . ExpenseRules::amount($payment->amount, $currency) . " a {$name} (" . self::periodText($payment) . ')'
                . ($payment->account ? ", desde {$payment->account->name}" : '') . '.';
        });
    }

    /** Anular con el motivo: su salida de la caja se anula y la persona vuelve a quedar por pagar. */
    public function void(TeamPayment $payment, string $reason, User $by): void
    {
        if ($payment->voided_at) {
            throw ValidationException::withMessages(['reason' => 'Ese pago ya estaba anulado.']);
        }
        $before = self::snapshot($payment);
        $payment->update(['voided_at' => now(), 'void_reason' => mb_substr($reason, 0, 500), 'voided_by' => $by->id]);
        FinancialAuditLog::record('team_payment_voided', 'team_payment', $payment->id, $before, self::snapshot($payment), $reason, $by->id);
        Calendar::forgetToday();
    }

    /**
     * Los pagos no anulados de cada periodo, para el calendario: [period_start][user_id] => {id, amount, currency, amount_usd,
     * paid_at, account}. Sin periodos no pregunta nada (el calendario lo pide aunque no haya «Pagar a las vendedoras»).
     *
     * @param list<string> $starts
     * @return array<string, array<int, array{id: int, amount: float, currency: string, amount_usd: float, paid_at: string, account: ?string}>>
     */
    public static function paidMap(string $kind, array $starts): array
    {
        $starts = array_values(array_unique(array_filter($starts)));
        if ($starts === []) {
            return [];
        }
        $out = [];
        $rows = TeamPayment::with('account:id,name')->where('kind', $kind)->whereNull('voided_at')
            ->where(function ($q) use ($starts) {
                foreach ($starts as $s) {
                    $q->orWhereDate('period_start', $s);
                }
            })
            ->orderBy('id')->get();
        foreach ($rows as $p) {
            $out[$p->period_start->toDateString()][(int) $p->user_id] = [
                'id' => $p->id, 'amount' => $p->amount, 'currency' => $p->currency, 'amount_usd' => $p->amount_usd,
                'paid_at' => $p->paid_at->toDateString(), 'account' => $p->account?->name,
            ];
        }

        return $out;
    }

    /** "semana del 7/12 al 13/12" o "quincena del 1/12 al 15/12". */
    public static function periodText(TeamPayment $p): string
    {
        return ($p->kind === TeamPayment::EDITOR_LEADER ? 'quincena' : 'semana') . ' del ' . $p->period_start->format('j/n') . ' al ' . $p->period_end->format('j/n');
    }

    /** @return array{0: string, 1: float} el domingo y lo que ganó */
    private function sellerPeriod(int $userId, string $name, string $start, string $today): array
    {
        $monday = CarbonImmutable::parse($start);
        if ($monday->dayOfWeekIso !== 1) {
            throw ValidationException::withMessages(['period_start' => 'La semana tiene que empezar un lunes.']);
        }
        $end = $monday->addDays(6)->toDateString();
        if ($end >= $today) {
            throw ValidationException::withMessages(['period_start' => 'Esa semana todavía no termina.']);
        }
        $row = collect($this->sellerWeek($start))->firstWhere('id', $userId);
        if (!$row) {
            throw ValidationException::withMessages(['user_id' => "{$name} no ganó comisiones esa semana."]);
        }

        return [$end, (float) $row['total']];
    }

    /** @return array{0: string, 1: float} el último día de la quincena y lo que se congeló */
    private function leaderPeriod(User $user, string $name, string $start): array
    {
        $isLeader = $user->role?->description === EditorRules::LEADER || EditorCommission::where('user_id', $user->id)->exists();
        if (!$isLeader) {
            throw ValidationException::withMessages(['user_id' => "{$name} no es líder de editores."]);
        }
        $frozen = EditorCommission::where('user_id', $user->id)->whereDate('period_start', $start)->first();
        if (!$frozen) {
            throw ValidationException::withMessages(['period_start' => 'Esa quincena todavía no se congela: se paga desde el '
                . CommissionRules::dayLabel(CommissionRules::quincena($start)['payday']) . '.']);
        }

        return [$frozen->period_end->toDateString(), (float) $frozen->amount_usd];
    }

    private function active(string $kind, int $userId, string $start): ?TeamPayment
    {
        return TeamPayment::where('kind', $kind)->where('user_id', $userId)->whereDate('period_start', $start)->whereNull('voided_at')->first();
    }

    private static function snapshot(TeamPayment $p): array
    {
        return [
            'kind' => $p->kind, 'user_id' => $p->user_id, 'period_start' => $p->period_start?->toDateString(), 'earned_usd' => $p->earned_usd,
            'amount' => $p->amount, 'currency' => $p->currency, 'rate' => $p->rate, 'amount_usd' => $p->amount_usd, 'paid_at' => $p->paid_at?->toDateString(),
            'financial_account_id' => $p->financial_account_id, 'voided_at' => $p->voided_at?->toDateTimeString(), 'void_reason' => $p->void_reason,
        ];
    }
}
