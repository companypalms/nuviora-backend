<?php

namespace App\Services\Finance;

use App\Models\AccountPayable;
use App\Models\AgencyClosureRow;
use App\Models\AgencyClosureSetting;
use App\Models\AgencyWeeklyClosure;
use App\Models\OrderDeliveryRoute;
use App\Services\Agencies\CourierRuns;
use App\Services\Delivery\Closures\ClosureCosts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lo que se le debe a una agencia por una semana que el dueño todavía no aprobó (dueño, 31/12/2026: «si yo no lo apruebo, no importa. Si
 * pasó la fecha, se descuenta eso que es lo que dice el sistema»; FICHA-CIERRE-OBLIGATORIO-AGENCIAS, parte B).
 * - Cuenta al terminar el día del cierre (el miércoles; si es feriado, el siguiente día de trabajo), con o sin archivo.
 * - Se calcula al leer y no se guarda: al aprobar o pagar el cierre, su deuda de verdad (AgencyCash) toma su lugar. Nunca las dos.
 * - El monto sale de las carreras, en el mismo orden que la ganancia (OrderEconomics): su parte del viaje de encomiendas, la distancia y,
 *   si falta, la tarifa de la agencia. Una carrera que ya se cobró en otro cierre aprobado no se cuenta otra vez.
 * - No se descuenta contra un estimado: «Liquidar efectivo» y los faltantes siguen solo con los cierres aprobados.
 */
class EstimatedAgencyDebts
{
    public function __construct(private CourierRuns $runs)
    {
    }

    /**
     * Las semanas vencidas sin aprobar, de la más vieja a la más nueva.
     *
     * @return Collection<int, array{closure_id: int, agency_id: int, agency: string, week: string, period_start: string, period_end: string,
     *     due_on: string, status: string, status_label: string, trips: int, amount_usd: float, without_distance: int, can_pay_outside: bool}>
     */
    public function due(?int $agencyId = null): Collection
    {
        $closures = AgencyWeeklyClosure::with('agency:id,names')->whereNotIn('status', [AgencyWeeklyClosure::READY, AgencyWeeklyClosure::PAID])
            ->when($agencyId, fn ($q) => $q->where('agency_id', $agencyId))
            // Un cierre que se reabrió con una parte ya pagada conserva su deuda: esa es la que cuenta
            ->whereNotIn('id', AccountPayable::where('source_type', AgencyCash::SOURCE_CLOSURE)->whereNull('voided_at')->select('source_id'))
            ->orderBy('period_start')->orderBy('agency_id')->get();
        if ($closures->isEmpty()) {
            return collect();
        }
        $settings = AgencyClosureSetting::whereIn('agency_id', $closures->pluck('agency_id'))->get()->keyBy('agency_id');
        $today = today(config('app.timezone'))->toDateString();
        $start = CashLedger::startDate();
        $dueOn = fn (AgencyWeeklyClosure $c) => $c->reminderAt($settings->get($c->agency_id) ?? new AgencyClosureSetting(['agency_id' => $c->agency_id]))->toDateString();
        // Lo que se pagaba antes de arrancar la caja ya está en los saldos iniciales
        $closures = $closures->filter(fn (AgencyWeeklyClosure $c) => ($day = $dueOn($c)) < $today && $day > $start);
        $amounts = $this->amounts($closures);
        $withRows = AgencyClosureRow::whereIn('closure_id', $closures->pluck('id'))->where('is_current', true)->distinct()->pluck('closure_id')->flip();

        return $closures->map(fn (AgencyWeeklyClosure $c) => [
            'closure_id' => $c->id,
            'agency_id' => (int) $c->agency_id,
            'agency' => (string) $c->agency?->names,
            'week' => $c->weekLabel(),
            'period_start' => $c->period_start->toDateString(),
            'period_end' => $c->period_end->toDateString(),
            'due_on' => $dueOn($c),
            'status' => $c->status,
            'status_label' => AgencyWeeklyClosure::STATUS_LABEL[$c->status] ?? $c->status,
            'trips' => $amounts[$c->id]['trips'],
            'amount_usd' => $amounts[$c->id]['amount'],
            'without_distance' => $amounts[$c->id]['without_distance'],
            'can_pay_outside' => $c->withoutReadFile() && !$withRows->has($c->id),
        ])->filter(fn (array $r) => $r['amount_usd'] > 0.005)->values();
    }

    /** Lo mismo, una línea por agencia. */
    public static function byAgency(Collection $due): Collection
    {
        return $due->groupBy('agency_id')->map(fn (Collection $rows, $id) => [
            'agency_id' => (int) $id, 'agency' => $rows->first()['agency'], 'weeks' => $rows->count(),
            'amount_usd' => round($rows->sum('amount_usd'), 2), 'oldest' => $rows->min('due_on'),
        ])->values();
    }

    /**
     * Lo que calcula el sistema por las carreras de estas semanas, vencidas o no.
     *
     * @param Collection<int, AgencyWeeklyClosure> $closures
     * @return array<int, array{amount: float, trips: int, without_distance: int}> por id de cierre
     */
    public function amounts(Collection $closures): array
    {
        if ($closures->isEmpty()) {
            return [];
        }
        $out = $closures->mapWithKeys(fn (AgencyWeeklyClosure $c) => [$c->id => ['amount' => 0.0, 'trips' => 0, 'without_distance' => 0]])->all();
        $weeks = $closures->mapWithKeys(fn (AgencyWeeklyClosure $c) => [$c->agency_id . '|' . $c->period_start->toDateString() => $c->id])->all();
        $agencies = $closures->pluck('agency_id')->unique()->values();
        $from = $closures->min(fn (AgencyWeeklyClosure $c) => $c->period_start->toDateString());
        $to = $closures->max(fn (AgencyWeeklyClosure $c) => $c->period_end->toDateString());
        $closureOf = fn (int $agency, string $date) => $weeks[$agency . '|' . Carbon::parse(substr($date, 0, 10))->startOfWeek(Carbon::MONDAY)->toDateString()] ?? null;

        $trips = DB::table('agency_trips as t')->leftJoin('order_delivery_routes as r', 'r.id', '=', 't.delivery_route_id')
            ->whereNull('t.voided_at')->whereIn('t.agency_id', $agencies)->whereBetween('t.trip_date', [$from, $to . ' 23:59:59'])
            ->get([...(CourierRuns::ready() ? ['t.courier_run'] : []), 't.id', 't.agency_id', 't.trip_date', 't.price_usd', 'r.calculation_status', 'r.expected_cost'])
            ->each(fn ($t) => $t->closure = $closureOf((int) $t->agency_id, (string) $t->trip_date))->whereNotNull('closure');
        $shares = [];
        foreach ($trips->filter(fn ($t) => ($t->courier_run ?? null) !== null)->pluck('id')->chunk(1000) as $ids) {
            $shares += $this->runs->costs($ids->values()->all());
        }
        $charged = [];
        foreach ($trips->pluck('id')->chunk(1000) as $ids) {
            $charged += ClosureCosts::rows()->whereIn('cr.matched_trip_id', $ids)->pluck('cr.matched_trip_id', 'cr.matched_trip_id')->all();
        }
        foreach ($trips as $t) {
            $share = $shares[$t->id] ?? null;
            if (isset($charged[$t->id]) || ($share['final'] ?? false)) {
                continue; // se cobró en el cierre aprobado de otra semana: ya es su deuda
            }
            $out[$t->closure]['trips']++;
            if ($share !== null) {
                $out[$t->closure]['amount'] += $share['cost'];
            } elseif ($t->calculation_status === OrderDeliveryRoute::CALCULATED && $t->expected_cost !== null) {
                $out[$t->closure]['amount'] += (float) $t->expected_cost;
            } else {
                $out[$t->closure]['amount'] += (float) $t->price_usd;
                $out[$t->closure]['without_distance']++;
            }
        }

        // Antes de que las carreras se anotaran una por una: lo que ganó la agencia por cada orden que salió
        $old = DB::table('earnings as e')->join('orders as o', 'o.id', '=', 'e.order_id')->where('e.role_type', 'agencia')->where('o.was_shipped', true)
            ->whereIn('e.user_id', $agencies)->whereBetween('e.earning_date', [$from, $to . ' 23:59:59'])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('agency_trips as x')->whereColumn('x.earning_id', 'e.id'))
            ->get(['e.user_id', 'e.earning_date', 'e.amount_usd']);
        foreach ($old as $e) {
            if ($id = $closureOf((int) $e->user_id, (string) $e->earning_date)) {
                $out[$id]['amount'] += (float) $e->amount_usd;
                $out[$id]['trips']++;
                $out[$id]['without_distance']++;
            }
        }

        return array_map(fn (array $r) => ['amount' => round($r['amount'], 2)] + $r, $out);
    }
}
