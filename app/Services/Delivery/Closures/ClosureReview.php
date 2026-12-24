<?php

namespace App\Services\Delivery\Closures;

use App\Models\AgencyClosureDiscrepancy;
use App\Models\AgencyClosureRow;
use App\Models\AgencyClosureSetting;
use App\Models\AgencyTrip;
use App\Models\AgencyWeeklyClosure;
use App\Models\DeliveryAuditLog;
use App\Models\DeliveryCheck;
use App\Services\Agencies\CourierRuns;
use App\Support\SchemaCheck;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * La revisión de un cierre (Módulo 3 de Fran, §29 a §37):
 *  - cada fila emparejada se compara con lo calculado, con la tolerancia de la agencia (§29, §30); si cuadra, no pide
 *    atención (§32) y se aprueba lo que cobra la agencia;
 *  - lo que no cuadra es una discrepancia: importe diferente, sin emparejar, ambigua, cobrada dos veces o sin cálculo
 *    interno (§32, §42);
 *  - el Admin resuelve cada una (§33, §34). Mientras haya alguna abierta, el cierre está "Pendiente de revisión"; cuando
 *    no queda ninguna, el monto final aprobado es la suma de lo aprobado y el cierre queda "Listo para pago" (§35, caso 14);
 *  - el pago se registra con sus datos (§37). Todo queda en la auditoría (§40);
 *  - las encomiendas de un día son una sola carrera (CourierRuns): sus filas se comparan juntas con el precio del viaje;
 *  - la carrera anulada que la agencia igual cobra es un «Importe diferente» con $0 (voidedRow): decide el Admin.
 */
class ClosureReview
{
    public function __construct(private CourierRuns $runs, private ClosureShares $shares)
    {
    }

    /** Compara todas las filas del cierre y crea sus discrepancias (después de procesar el archivo). */
    public function evaluate(AgencyWeeklyClosure $closure): void
    {
        $this->compare($closure, $closure->rows()->get(), []);
        // Con una venta no reportada ya cobrada, lo que cobra la agencia no cuadra aunque no quede nada que decidir: lo aprueba el Admin
        $this->refreshTotals($closure, approve: $closure->discrepancies()->where('status', 'resolved')->doesntExist());
    }

    /**
     * Compara estas filas: las de una carrera de encomiendas, juntas; las demás, una por una.
     * @param Collection<int, AgencyClosureRow> $rows
     * @param array<int, int> $seen carreras ya tomadas por otra fila de este cierre
     * @param int[] $later cierres que se comparan después: lo que cobren ellos no cuenta todavía
     */
    private function compare(AgencyWeeklyClosure $closure, Collection $rows, array $seen, array $later = []): void
    {
        $setting = AgencyClosureSetting::for($closure->agency_id);
        $tripIds = $rows->pluck('matched_trip_id')->filter()->unique()->all();
        $usedElsewhere = $this->tripsInOtherClosures($closure, $tripIds, $later);
        $members = $this->runs->members($tripIds);
        $dead = $this->runs->dead($tripIds); // las anuladas que ya no carga nadie
        $byRun = [];
        foreach ($rows as $row) {
            if ($row->isLinked() && $members->has($row->matched_trip_id)) {
                $byRun[$members[$row->matched_trip_id]->run][] = $row;
            } else {
                $this->evaluateRow($row, $setting, $seen, $usedElsewhere, $dead->get($row->matched_trip_id));
            }
        }
        foreach ($byRun as $run => $group) {
            $elsewhere = $usedElsewhere[$group[0]->matched_trip_id] ?? null;
            if ($elsewhere === null && $dead->has($group[0]->matched_trip_id)) {
                $this->evaluateDeadRun(collect($group), $dead);
                continue;
            }
            $trips = $members->where('run', $run);
            $price = round((float) ($trips->firstWhere('voided_at', null) ?? $trips->first())->courier_run_usd, 2);
            $which = $this->runs->several($trips->first()) ? 'ese viaje' : 'ese día';
            $this->evaluateRun(collect($group), $price, $setting, $elsewhere, $which);
        }
    }

    /**
     * Las filas de una carrera de encomiendas, contra el precio del viaje entero ($price): la agencia la puede cobrar en una fila o
     * repartida. Lo que espera el sistema en todas ellas suma siempre $price, y cada fila cuenta una sola vez.
     * @param Collection<int, AgencyClosureRow> $rows
     * @param ?string $elsewhere la semana del otro cierre donde ya se cobró
     * @param string $which «ese día» o, si ese día hubo más de un viaje, «ese viaje»
     */
    private function evaluateRun(Collection $rows, float $price, AgencyClosureSetting $setting, ?string $elsewhere, string $which): void
    {
        if ($elsewhere !== null) {
            foreach ($rows as $row) {
                $this->settle($row, 'duplicate', $price, "Esta carrera ya se cobró en el cierre de la semana {$elsewhere}.");
            }
            return;
        }
        $charged = $rows->filter(fn (AgencyClosureRow $r) => (float) $r->reported_cost != 0.0);
        // Repartido entre varias filas, puede faltar o sobrar el redondeo: medio centavo por fila
        $fits = fn (float $amount, int $n) => $setting->withinTolerance($price, $amount) || abs(round($amount - $price, 2)) <= 0.005 * $n + 0.0001;
        $total = round($rows->sum(fn (AgencyClosureRow $r) => (float) $r->reported_cost), 2);
        // La principal: la que cuadra sola; si ninguna, la de mayor monto (la primera, si empatan)
        $main = $charged->first(fn (AgencyClosureRow $r) => $setting->withinTolerance($price, $r->reported_cost))
            ?? $charged->sortByDesc('reported_cost')->first() ?? $rows->first();
        $others = round($total - (float) $main->reported_cost, 2);
        $alone = $main->reported_cost !== null && $setting->withinTolerance($price, $main->reported_cost);
        $one = "Las encomiendas de {$which} son una sola carrera de " . CourierRuns::money($price);
        $amount = "{$one}. " . ($rows->count() > 1 ? "Entre sus {$rows->count()} filas la agencia cobra " : 'La agencia cobra ') . CourierRuns::money($total) . '.';

        $together = $charged->isNotEmpty() && $fits($total, $charged->count());
        $twice = !$together && ($alone || $others > $price);
        foreach ($rows as $row) {
            if ($row->is($main)) {
                $this->settle($row, $together || $alone ? null : 'amount', $twice ? $price : round($price - $others, 2), $amount);
            } elseif ($twice && (float) $row->reported_cost != 0.0) {
                $this->settle($row, 'duplicate', $price, "{$one}, y ya se cobra en la fila {$main->position}.");
            } else {
                $this->settle($row, null, (float) $row->reported_cost);
            }
        }
    }

    /**
     * Las filas de un viaje de encomiendas al que se le anularon todos los pedidos: la primera que cobra algo se decide como anulada, y las
     * demás, como repetidas.
     * @param Collection<int, AgencyClosureRow> $rows
     * @param Collection<int, object> $dead
     */
    private function evaluateDeadRun(Collection $rows, Collection $dead): void
    {
        $first = null;
        foreach ($rows as $row) {
            if ($first !== null && (float) $row->reported_cost != 0.0) {
                $this->settle($row, 'duplicate', 0.0, "Ese viaje de encomiendas se anuló, y ya se cobra en la fila {$first->position}.");
            } elseif ($this->voidedRow($row, $dead[$row->matched_trip_id])) {
                $first = $row;
            }
        }
    }

    /**
     * La fila de una carrera anulada: el sistema calcula $0 y decide el Admin; si la paga, la carga su pedido (ClosureCosts::paidVoided).
     * La de una venta no reportada que ya se le cobró a la agencia nace decidida en $0 (se puede reabrir). True = la agencia cobra algo.
     */
    private function voidedRow(AgencyClosureRow $row, object $trip): bool
    {
        $charged = (float) $row->reported_cost != 0.0;
        $sale = $charged ? $this->chargedSale($trip) : null;
        $row->update(['expected_cost' => 0.0, 'approved_cost' => $charged && $sale === null ? null : 0.0]);
        if (!$charged) {
            return false;
        }
        $why = trim((string) $trip->void_reason);
        $case = $this->openCase($row, 'amount', 0.0, $sale !== null ? 'La carrera se anuló porque ya le cobraste a la agencia esa venta no reportada.'
            : 'Esta carrera se anuló' . ($why !== '' ? " ({$why})" : '') . ': el sistema no la paga. Si de verdad se hizo, puedes pagarla.');
        if ($sale !== null) {
            $case->update(['status' => 'resolved', 'resolution' => 'system', 'approved_cost' => 0.0, 'resolved_by' => $sale->decided_by ?? Auth::id(), 'resolved_at' => now()]);
        }

        return true;
    }

    /** La venta no reportada por la que se anuló esa carrera, si se le cobró a la agencia (UnreportedSales). */
    private function chargedSale(object $trip): ?DeliveryCheck
    {
        return !SchemaCheck::hasColumn('delivery_checks', 'voided_trips') ? null : DeliveryCheck::where('order_id', $trip->order_id)->whereNotNull('voided_trips')->get()
            ->first(fn (DeliveryCheck $c) => in_array((int) $trip->id, array_map('intval', (array) $c->voided_trips), true));
    }

    /** Deja la fila de una carrera de encomiendas aprobada con lo que cobra ($kind null) o con su caso. */
    private function settle(AgencyClosureRow $row, ?string $kind, float $expected, ?string $reason = null): void
    {
        $row->update(['expected_cost' => $expected, 'approved_cost' => $kind === null ? (float) $row->reported_cost : null]);
        if ($kind !== null) {
            $this->openCase($row, $kind, $kind === 'duplicate' ? 0.0 : $expected, $reason);
        }
    }

    /**
     * Una fila: si cuadra, queda aprobada con lo que cobra la agencia; si no, su discrepancia.
     * @param array<int, int> $seen carreras ya tomadas por otra fila de este cierre
     * @param array<int, string> $usedElsewhere carreras cobradas en otro cierre → su semana
     * @param ?object $voided su carrera, si está anulada
     */
    private function evaluateRow(AgencyClosureRow $row, AgencyClosureSetting $setting, array &$seen, array $usedElsewhere, ?object $voided = null): void
    {
        $kind = null;
        $reason = null;
        if ($row->match_status === AgencyClosureRow::UNMATCHED) {
            $kind = 'unmatched';
        } elseif ($row->match_status === AgencyClosureRow::POSSIBLE) {
            $kind = 'ambiguous';
        } elseif (isset($seen[$row->matched_trip_id])) {
            $kind = 'duplicate';
            $reason = 'Otra fila del archivo ya cobra esta carrera.';
        } elseif (isset($usedElsewhere[$row->matched_trip_id])) {
            $kind = 'duplicate';
            $reason = "Esta carrera ya se cobró en el cierre de la semana {$usedElsewhere[$row->matched_trip_id]}.";
        } elseif ($voided !== null) {
            $seen[$row->matched_trip_id] = $row->id;
            $this->voidedRow($row, $voided);

            return;
        } elseif ($row->expected_cost === null) {
            $kind = 'no_expected';
        } elseif ($row->reported_cost === null || !$setting->withinTolerance($row->expected_cost, $row->reported_cost)) {
            $kind = 'amount';
        }
        if ($row->matched_trip_id) {
            $seen[$row->matched_trip_id] ??= $row->id;
        }

        $row->update(['approved_cost' => $kind === null ? $row->reported_cost : null]);
        if ($kind === null) {
            return;
        }
        // Una carrera ya cobrada en otra fila: para el sistema, esta fila vale 0 y todo lo que cobra es la diferencia
        $this->openCase($row, $kind, $kind === 'duplicate' ? 0.0 : $row->expected_cost, $reason);
    }

    private function openCase(AgencyClosureRow $row, string $kind, ?float $expected, ?string $reason): AgencyClosureDiscrepancy
    {
        return AgencyClosureDiscrepancy::create([
            'closure_id' => $row->closure_id,
            'closure_row_id' => $row->id,
            'kind' => $kind,
            'expected_cost' => $expected,
            'reported_cost' => $row->reported_cost,
            'difference' => $expected !== null && $row->reported_cost !== null ? round($row->reported_cost - $expected, 2) : null,
            'status' => 'open',
            'reason' => $reason !== null ? mb_substr($reason, 0, 500) : null,
        ]);
    }

    /** Las carreras que ya están en filas emparejadas de otro cierre de la agencia (un cobro repetido entre semanas). */
    private function tripsInOtherClosures(AgencyWeeklyClosure $closure, array $tripIds, array $later): array
    {
        if (!$tripIds) {
            return [];
        }
        // Una carrera de encomiendas está cobrada si lo está cualquiera de las suyas
        $members = $this->runs->members($tripIds);

        $weeks = AgencyClosureRow::query()
            ->join('agency_weekly_closures as c', 'c.id', '=', 'agency_closure_rows.closure_id')
            ->where('c.agency_id', $closure->agency_id)->whereNotIn('c.id', [$closure->id, ...$later])
            ->where('agency_closure_rows.is_current', true)
            ->whereIn('agency_closure_rows.match_status', [AgencyClosureRow::MATCHED, AgencyClosureRow::MANUAL])
            ->whereIn('agency_closure_rows.matched_trip_id', [...$tripIds, ...$members->keys()])
            ->get(['agency_closure_rows.matched_trip_id', 'c.period_start', 'c.period_end'])
            ->mapWithKeys(fn ($r) => [$r->matched_trip_id => \Illuminate\Support\Carbon::parse($r->period_start)->format('d/m') . '–' . \Illuminate\Support\Carbon::parse($r->period_end)->format('d/m')])
            ->all();
        $byRun = [];
        foreach ($weeks as $tripId => $week) {
            if ($members->has($tripId)) {
                $byRun[$members[$tripId]->run] = $week;
            }
        }

        return $weeks + $members->map(fn ($m) => $byRun[$m->run] ?? null)->filter()->all();
    }

    /**
     * §31 y §35: los totales, los conteos y el estado. Sin casos abiertos, el monto final y "Listo para pago"; con $approve en false,
     * sigue pendiente hasta que el Admin lo apruebe.
     */
    public function refreshTotals(AgencyWeeklyClosure $closure, ?int $userId = null, bool $approve = true): void
    {
        if ($closure->status === AgencyWeeklyClosure::PAID) {
            return;
        }
        $rows = $closure->rows()->get();
        $discrepancies = $closure->discrepancies()->get();
        $open = $discrepancies->where('status', 'open');
        $duplicateRows = $discrepancies->where('kind', 'duplicate')->pluck('closure_row_id')->all();

        $summary = [
            'rows' => $rows->count(),
            'ok' => $rows->count() - $discrepancies->count(),
            'discrepancies' => $discrepancies->whereIn('kind', ['amount', 'duplicate', 'no_expected'])->count(),
            'unmatched' => $discrepancies->whereIn('kind', ['unmatched', 'ambiguous'])->count(),
            'open' => $open->count(),
            'open_by_kind' => $open->countBy('kind')->all(),
            'by_method' => $rows->whereIn('match_status', [AgencyClosureRow::MATCHED, AgencyClosureRow::MANUAL])->countBy('match_method')->all(),
            'trips_without_row' => $this->tripsWithoutRow($closure, $rows),
        ] + array_intersect_key($closure->summary ?? [], array_flip(['ai_note', 'warnings']));

        $ready = $approve && $rows->isNotEmpty() && $open->isEmpty();
        $before = $closure->only(['status', 'final_approved_total']);
        $closure->fill([
            'reported_total' => round($rows->sum(fn ($r) => (float) $r->reported_cost), 2),
            // El cálculo interno de las carreras emparejadas, cada carrera una vez
            'expected_total' => round($rows->reject(fn ($r) => in_array($r->id, $duplicateRows, true))->filter(fn ($r) => $r->matched_trip_id !== null && $r->match_status !== AgencyClosureRow::POSSIBLE)->sum(fn ($r) => (float) $r->expected_cost), 2),
            'summary' => $summary,
            'status' => $ready ? AgencyWeeklyClosure::READY : AgencyWeeklyClosure::PENDING_REVIEW,
            // El otro monto que eligió Fran para el cierre completo (approveAll) manda mientras el cierre siga listo
            'final_approved_total' => $ready ? ($closure->manual_total ?? round($rows->sum(fn ($r) => (float) $r->approved_cost), 2)) : null,
        ]);
        if (!$ready) {
            $closure->fill(['manual_total' => null, 'manual_reason' => null]);
        }
        if ($ready && $before['status'] !== AgencyWeeklyClosure::READY) {
            // §40: quién aprobó. Si todo cuadró solo, nadie (lo aprobó el sistema por el §32)
            $closure->fill(['approved_at' => now(), 'approved_by' => $userId]);
        } elseif (!$ready) {
            $closure->fill(['approved_at' => null, 'approved_by' => null]);
        }
        $closure->save();
        $this->shares->apply($closure); // con «Otro monto…», lo que cuenta cada pedido en la ganancia
        if ($before['status'] !== $closure->status && in_array(AgencyWeeklyClosure::READY, [$before['status'], $closure->status], true)) {
            DeliveryAuditLog::record($ready ? 'closure_approved' : 'closure_reopened', 'agency_weekly_closure', $closure->id, $before,
                $closure->only(['status', 'final_approved_total']), $userId);
        }
    }

    /** Las carreras de la semana que la agencia no cobró en el archivo (solo se cuentan; §31 no las pide). */
    private function tripsWithoutRow(AgencyWeeklyClosure $closure, $rows): int
    {
        $linked = $rows->pluck('matched_trip_id')->filter()->unique();

        $linked = $linked->merge($this->runs->members($linked->all())->keys()); // una carrera de encomiendas con una fila está cobrada

        return CourierRuns::countTrips(AgencyTrip::where('agency_id', $closure->agency_id)->whereNull('voided_at')
            ->whereBetween('trip_date', [$closure->period_start->toDateString(), $closure->period_end->toDateString()])
            ->whereNotIn('id', $linked->all() ?: [0])->get());
    }

    /**
     * §33 y §34: resolver un caso. Opciones: el cálculo del sistema, lo de la agencia, un monto a mano o incidencia (con
     * el monto que se decida, que puede ser 0). Guarda el monto, quién, cuándo, el motivo y la opción.
     */
    public function resolve(AgencyClosureDiscrepancy $d, string $option, ?float $amount, ?string $reason, int $userId): AgencyClosureDiscrepancy
    {
        $closure = $d->closure;
        $this->assertEditable($closure);
        if (!$d->is_current) {
            throw new RuntimeException('Ese caso ya no es del archivo vigente.');
        }
        $approved = match ($option) {
            'system' => $d->expected_cost ?? throw new RuntimeException('No hay cálculo del sistema para esta carrera.'),
            'agency' => $d->reported_cost ?? throw new RuntimeException('La agencia no puso monto en esta fila.'),
            'manual', 'incident' => $amount ?? throw new RuntimeException('Escribe el monto que se va a pagar (puede ser 0).'),
            default => throw new RuntimeException('Opción no válida.'),
        };
        if (in_array($option, ['manual', 'incident'], true) && trim((string) $reason) === '') {
            throw new RuntimeException('Escribe el motivo.');
        }
        if (in_array($d->kind, ['unmatched', 'ambiguous'], true) && $option === 'system') {
            throw new RuntimeException('Esta fila no tiene carrera: enlázala primero o decide el monto.');
        }

        $this->runs->syncWeek($closure);
        DB::transaction(function () use ($d, $option, $approved, $reason, $userId, $closure) {
            $this->lock($closure->id);
            if (!$d->fresh()?->is_current) {
                throw new RuntimeException('Ese caso cambió mientras lo resolvías: recarga la página.');
            }
            $before = $d->only(['status', 'resolution', 'approved_cost', 'reason']);
            $d->update([
                'status' => 'resolved',
                'resolution' => $option,
                'approved_cost' => round((float) $approved, 2),
                'reason' => $reason !== null ? mb_substr(trim($reason), 0, 500) : $d->reason,
                'resolved_by' => $userId,
                'resolved_at' => now(),
            ]);
            $d->row->update(['approved_cost' => round((float) $approved, 2)]);
            DeliveryAuditLog::record('discrepancy_resolved', 'agency_closure_discrepancy', $d->id, $before,
                $d->only(['status', 'resolution', 'approved_cost', 'reason']) + ['closure_id' => $closure->id], $userId);
            $this->refreshTotals($closure->fresh(), $userId);
        });

        return $d->fresh();
    }

    /**
     * Aprobar el cierre completo con un botón (Fran, 15/10/2026: "que yo pueda aprobar el monto de la agencia y le dé a un
     * botón, o que pueda elegir otro monto y le dé a un botón"). Los casos que siguen abiertos se aprueban con lo que cobra la
     * agencia (sin monto, $0). Con otro monto ($total), ese es el monto final del cierre, con su motivo. Los casos que el
     * Admin ya resolvió uno por uno no se tocan. Deja el cierre "Listo para pago".
     */
    public function approveAll(AgencyWeeklyClosure $closure, ?float $total, ?string $reason, int $userId): AgencyWeeklyClosure
    {
        $this->assertEditable($closure);
        if ($total !== null && trim((string) $reason) === '') {
            throw new RuntimeException('Escribe el motivo del otro monto.');
        }
        if ($total !== null && $total < 0) {
            throw new RuntimeException('El monto no puede ser negativo.');
        }

        $this->runs->syncWeek($closure);
        DB::transaction(function () use ($closure, $total, $reason, $userId) {
            $closure = $this->lock($closure->id);
            if ($closure->rows()->doesntExist()) {
                throw new RuntimeException('El archivo no tiene filas.');
            }
            $before = $closure->only(['status', 'final_approved_total', 'manual_total']);
            $why = $total === null ? 'Aprobado con el cierre completo: lo que cobra la agencia.'
                : 'Aprobado con el cierre completo, por otro monto: ' . trim((string) $reason);
            $cases = [];
            foreach ($closure->discrepancies()->where('status', 'open')->with('row')->get() as $d) {
                $amount = round((float) ($d->reported_cost ?? 0), 2);
                $d->update([
                    'status' => 'resolved',
                    'resolution' => $d->reported_cost !== null ? 'agency' : 'manual',
                    'approved_cost' => $amount,
                    'reason' => mb_substr($d->reported_cost !== null ? $why : 'La agencia no puso monto en esta fila. ' . $why, 0, 500),
                    'resolved_by' => $userId,
                    'resolved_at' => now(),
                ]);
                $d->row->update(['approved_cost' => $amount]);
                $cases[$d->id] = $amount;
            }
            $closure->fill([
                'manual_total' => $total !== null ? round($total, 2) : null,
                'manual_reason' => $total !== null ? mb_substr(trim((string) $reason), 0, 500) : null,
            ])->save();
            $this->refreshTotals($closure, $userId);
            // Quien aprueba es quien tocó el botón, aunque el cierre ya estuviera listo
            $closure->update(['approved_at' => now(), 'approved_by' => $userId]);
            // §40: un solo registro con los casos que aprobó el botón (cada caso guarda además quién, cuándo y el motivo)
            DeliveryAuditLog::record('closure_bulk_approved', 'agency_weekly_closure', $closure->id, $before, [
                'option' => $total === null ? 'agency' : 'manual',
                'final_approved_total' => $closure->final_approved_total,
                'reason' => $closure->manual_reason,
                'cases' => $cases,
            ], $userId);
        });

        return $closure->fresh();
    }

    /** Deshacer una resolución equivocada (mientras el cierre no esté pagado). */
    public function reopen(AgencyClosureDiscrepancy $d, int $userId): void
    {
        $this->assertEditable($d->closure);
        DB::transaction(function () use ($d, $userId) {
            $this->lock($d->closure_id);
            // Una pestaña vieja: ese caso ya se comparó otra vez (la carrera se anuló o volvió), o alguien lo reabrió
            $d = $d->fresh();
            if (!$d?->is_current || $d->status !== 'resolved') {
                throw new RuntimeException('Ese caso cambió: recarga la página.');
            }
            $before = $d->only(['status', 'resolution', 'approved_cost', 'reason']);
            $d->update(['status' => 'open', 'resolution' => null, 'approved_cost' => null, 'resolved_by' => null, 'resolved_at' => null]);
            $d->row->update(['approved_cost' => null]);
            DeliveryAuditLog::record('discrepancy_reopened', 'agency_closure_discrepancy', $d->id, $before, $d->only(['status']), $userId);
            $this->refreshTotals($d->closure->fresh(), $userId);
        });
    }

    /** §33 "añadir nota": se agregan, no se borran. */
    public function addNote(AgencyClosureDiscrepancy $d, string $text, int $userId, string $userName): void
    {
        $notes = $d->notes ?? [];
        $notes[] = ['user_id' => $userId, 'user' => $userName, 'at' => now()->toDateTimeString(), 'text' => mb_substr(trim($text), 0, 1000)];
        $d->update(['notes' => $notes]);
        DeliveryAuditLog::record('discrepancy_note', 'agency_closure_discrepancy', $d->id, null, ['text' => end($notes)['text']], $userId);
    }

    /**
     * §33 "enlazar manualmente una fila": la fila pasa a esa carrera (manually_matched, método manual, §28). Su caso
     * anterior queda en el historial y la fila se vuelve a comparar. Si va o iba en una carrera de encomiendas, también las otras
     * filas de esa carrera.
     */
    public function link(AgencyClosureRow $row, AgencyTrip $trip, int $userId, ClosureMatcher $matcher): void
    {
        $closure = $row->closure;
        $this->assertEditable($closure);
        if (!$row->is_current) {
            throw new RuntimeException('Esa fila ya no es del archivo vigente.');
        }
        if ((int) $trip->agency_id !== (int) $closure->agency_id || $trip->voided_at) {
            throw new RuntimeException('Esa carrera no es de esta agencia o está anulada.');
        }
        $this->runs->syncWeek($closure);
        DB::transaction(function () use ($row, $trip, $userId, $matcher, $closure) {
            $this->lock($closure->id);
            $trip->refresh(); // el precio de la carrera de encomiendas de este momento
            $others = $closure->rows()->where('id', '!=', $row->id)->whereNotNull('matched_trip_id')
                ->whereIn('match_status', [AgencyClosureRow::MATCHED, AgencyClosureRow::MANUAL])->get();
            $mates = $others->whereIn('matched_trip_id', $this->runs->members(array_filter([$row->matched_trip_id, $trip->id]))->keys()->all());
            if ($resolved = $this->resolvedRow($mates)) {
                throw new RuntimeException("Reabre primero el caso de la fila {$resolved->position}: va en la misma carrera de encomiendas.");
            }
            $before = $row->only(['match_status', 'match_method', 'matched_trip_id', 'matched_order_id']);
            $matcher->link($row, $trip, 'manual', AgencyClosureRow::MANUAL);
            $row->save();
            AgencyClosureDiscrepancy::whereIn('closure_row_id', [$row->id, ...$mates->pluck('id')])->where('is_current', true)
                ->update(['is_current' => false, 'updated_at' => now()]);
            $this->compare($closure, $mates->push($row)->sortBy('position')->values(), $others->pluck('id', 'matched_trip_id')->all());
            DeliveryAuditLog::record('row_linked', 'agency_closure_row', $row->id, $before,
                $row->only(['match_status', 'match_method', 'matched_trip_id', 'matched_order_id']) + ['closure_id' => $closure->id], $userId);
            $this->refreshTotals($closure->fresh(), $userId);
        });
    }

    /**
     * Las filas del cierre emparejadas con estas carreras.
     * @param int[] $tripIds
     * @return Collection<int, AgencyClosureRow>
     */
    public function rowsOf(AgencyWeeklyClosure $closure, array $tripIds): Collection
    {
        return $closure->rows()->whereIn('matched_trip_id', $tripIds)->whereIn('match_status', [AgencyClosureRow::MATCHED, AgencyClosureRow::MANUAL])->get();
    }

    /** La primera de estas filas con un caso ya resuelto. */
    public function resolvedRow(Collection $rows): ?AgencyClosureRow
    {
        $ids = AgencyClosureDiscrepancy::whereIn('closure_row_id', $rows->pluck('id'))->where('is_current', true)->where('status', 'resolved')->pluck('closure_row_id');

        return $rows->sortBy('position')->first(fn (AgencyClosureRow $r) => $ids->contains($r->id));
    }

    /**
     * Una encomienda cambió de viaje (CourierRuns::move), o una carrera se anuló o volvió (AgencyTrips), en su transacción y con el cierre
     * bloqueado: sus filas se comparan otra vez. Solo con el cierre pendiente de revisión, y así se queda: eso no aprueba un pago.
     * @param int[] $tripIds las carreras de los dos viajes, o la que se anuló (con las de su viaje)
     * @param int[] $later cierres que se comparan después de este
     */
    public function recompare(AgencyWeeklyClosure $closure, array $tripIds, array $later): void
    {
        if ($closure->status !== AgencyWeeklyClosure::PENDING_REVIEW) {
            return;
        }
        $rows = $this->rowsOf($closure, $tripIds);
        $this->pickAgain($rows, $tripIds);
        $this->toLiving($closure, $rows);
        foreach ($rows as $row) {
            // La que estuvo anulada valía $0: si volvió, otra vez lo suyo
            $row->update(['expected_cost' => ClosureMatcher::expectedOf($row->trip()->first(), $row->route()->first())]);
        }
        AgencyClosureDiscrepancy::whereIn('closure_row_id', $rows->pluck('id'))->where('is_current', true)->update(['is_current' => false, 'updated_at' => now()]);
        $this->compare($closure, $rows, [], $later);
        $this->refreshTotals($closure->fresh(), approve: false);
    }

    /**
     * El pedido que salió varias veces en esos viajes: mientras iban en uno solo daba igual cuál salida cobraba su fila. Se elige otra vez,
     * como al procesar el archivo (ClosureMatcher::pickRun). Las enlazadas a mano no se tocan.
     */
    private function pickAgain(Collection $rows, array $tripIds): void
    {
        $trips = AgencyTrip::whereIn('id', $tripIds)->orderBy('started_at')->orderBy('id')->get()->keyBy('id');
        $several = $trips->whereNull('voided_at')->groupBy('order_id')->filter(fn ($same) => $same->count() > 1);
        $mine = $rows->filter(fn (AgencyClosureRow $r) => $r->match_status === AgencyClosureRow::MATCHED && $several->has($r->matched_order_id));
        $taken = $rows->whereNotIn('id', $mine->pluck('id'))->pluck('matched_trip_id', 'matched_trip_id')->all();
        foreach ($mine->sortBy(fn (AgencyClosureRow $r) => [$r->row_date === null ? 1 : 0, $r->position]) as $row) {
            $charged = $trips->only(array_keys($taken))->map(fn (AgencyTrip $t) => CourierRuns::key($t))->flip();
            $same = $several[$row->matched_order_id];
            $trip = ClosureMatcher::pickRun($row, $same->reject(fn (AgencyTrip $t) => isset($taken[$t->id])), $charged) ?? $same->last();
            $taken[$trip->id] = $trip->id;
            if ((int) $row->matched_trip_id !== (int) $trip->id) {
                $row->update(['matched_trip_id' => $trip->id, 'delivery_route_id' => ClosureMatcher::routeOf($trip)?->id]);
            }
        }
    }

    /**
     * La carrera de una fila se anuló y el pedido tiene otra viva esa semana que nadie cobró: la fila pasa a esa, como al procesar el
     * archivo con la carrera ya anulada. Las enlazadas a mano no se tocan.
     */
    private function toLiving(AgencyWeeklyClosure $closure, Collection $rows): void
    {
        $runs = app(CourierRuns::class);
        $mine = $rows->where('match_status', AgencyClosureRow::MATCHED);
        $dead = $runs->dead($mine->pluck('matched_trip_id')->map(fn ($id) => (int) $id)->all());
        foreach ($mine->filter(fn (AgencyClosureRow $r) => $dead->has($r->matched_trip_id))->sortBy('position') as $row) {
            $free = AgencyTrip::where('order_id', $row->matched_order_id)->where('agency_id', $closure->agency_id)->whereNull('voided_at')
                ->whereBetween('trip_date', [$closure->period_start->toDateString(), $closure->period_end->toDateString() . ' 23:59:59'])
                ->orderBy('started_at')->orderBy('id')->get();
            // La cobra otra fila, de este cierre o de otro, o ya se cobra su viaje de encomiendas
            $free = $free->reject(fn (AgencyTrip $t) => AgencyClosureRow::whereIn('matched_trip_id', $runs->members([(int) $t->id])->keys()->push((int) $t->id))
                ->where('is_current', true)->whereIn('match_status', [AgencyClosureRow::MATCHED, AgencyClosureRow::MANUAL])->exists());
            if ($trip = ClosureMatcher::pickRun($row, $free, collect())) {
                $row->update(['matched_trip_id' => $trip->id, 'delivery_route_id' => ClosureMatcher::routeOf($trip)?->id]);
                $row->unsetRelations();
            }
        }
    }

    /** §37: el pago. Solo de un cierre listo para pago (caso 13: con casos abiertos no se puede). */
    public function pay(AgencyWeeklyClosure $closure, array $data, int $userId): void
    {
        if ($closure->status !== AgencyWeeklyClosure::READY) {
            throw new RuntimeException($closure->status === AgencyWeeklyClosure::PAID
                ? 'Este cierre ya está pagado.'
                : 'El cierre todavía no está listo para pago: quedan casos por resolver.');
        }
        $before = $closure->only(['status', 'paid_at', 'payment_amount']);
        // .206: lo reservado por faltantes queda descontado
        $charges = app(\App\Services\Inventory\AgencyCharges::class)->applyOnPay($closure);
        $data['amount'] = $data['amount'] ?? round((float) $closure->final_approved_total - $charges, 2);
        $closure->update([
            'status' => AgencyWeeklyClosure::PAID,
            'paid_at' => now(),
            'paid_by' => $userId,
            'payment_amount' => round((float) ($data['amount'] ?? $closure->final_approved_total), 2),
            'payment_date' => $data['date'],
            'payment_method' => $data['method'] ?? null,
            'payment_reference' => $data['reference'] ?? null,
            'payment_receipt_path' => $data['receipt_path'] ?? null,
        ]);
        DeliveryAuditLog::record('closure_paid', 'agency_weekly_closure', $closure->id, $before,
            $closure->only(['status', 'paid_at', 'payment_amount', 'payment_date', 'payment_method', 'payment_reference']), $userId);
    }

    /** El cierre, bloqueado hasta terminar (primero el cierre, después sus carreras: CourierRuns) y que todavía se puede cambiar. */
    private function lock(int $closureId): AgencyWeeklyClosure
    {
        $closure = AgencyWeeklyClosure::whereKey($closureId)->lockForUpdate()->firstOrFail();
        $this->assertEditable($closure);

        return $closure;
    }

    public function assertEditable(AgencyWeeklyClosure $closure): void
    {
        if ($closure->status === AgencyWeeklyClosure::PAID) {
            throw new RuntimeException('El cierre ya está pagado: no se puede cambiar.');
        }
        if (in_array($closure->status, [AgencyWeeklyClosure::PENDING_FILE, AgencyWeeklyClosure::FILE_RECEIVED, AgencyWeeklyClosure::PROCESSING], true)) {
            throw new RuntimeException('El archivo todavía no está procesado.');
        }
    }
}
