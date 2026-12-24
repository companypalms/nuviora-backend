<?php

namespace App\Console\Commands;

use App\Models\AgencyClosureRow;
use App\Models\AgencyWeeklyClosure;
use App\Services\Agencies\CourierRuns;
use App\Services\Delivery\Closures\ClosureCosts;
use App\Services\Delivery\Closures\ClosureShares;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Los cierres viejos aprobados con «Otro monto…» (dueño, 23/12/2026, FICHA-CINCO-ARREGLOS-DE-DINERO, versión C): sin opciones, solo cuenta
 * cuántos son y cuánto cambia la ganancia. Con --aplicar reparte lo que se pagó entre sus pedidos. No toca pagos, deudas ni la caja, y se
 * puede repetir. También cuenta las carreras anuladas que se pagaron: esas las carga su pedido solo, al recalcularse.
 */
class ManualClosureShares extends Command
{
    protected $signature = 'cierres:otro-monto {--aplicar : repartir lo que se pagó entre los pedidos de esos cierres}';

    protected $description = 'Cuenta (o corrige) los cierres viejos aprobados con «Otro monto…»: la ganancia usa lo que se pagó';

    public function handle(ClosureShares $shares, CourierRuns $runs): int
    {
        if (!ClosureCosts::ready()) {
            $this->error('Falta actualizar la base de datos.');

            return self::FAILURE;
        }
        $pending = 0;
        $total = 0.0;
        $closures = AgencyWeeklyClosure::with('agency:id,names')->whereIn('status', [AgencyWeeklyClosure::READY, AgencyWeeklyClosure::PAID])
            ->whereNotNull('manual_total')->orderBy('period_start')->orderBy('id')->get();
        foreach ($closures as $closure) {
            $rows = $closure->rows()->with(['discrepancy', 'trip:id,voided_at'])->get();
            $new = $shares->shares($rows, (float) $closure->manual_total);
            if ($new === [] || $rows->every(fn (AgencyClosureRow $r) => $r->profit_cost === ($new[$r->id] ?? 0.0))) {
                continue; // sin pedidos, o ya está repartido
            }
            $now = round($rows->whereIn('id', array_keys($new))->sum(fn (AgencyClosureRow $r) => (float) ($r->profit_cost ?? $r->approved_cost)), 2);
            $change = round($now - (float) $closure->manual_total, 2);
            $pending++;
            $total += $change;
            $this->line("{$closure->agency?->names}, semana {$closure->weekLabel()}: pagaste " . CourierRuns::money((float) $closure->manual_total)
                . ' y la ganancia resta ' . CourierRuns::money($now) . '. Cambia ' . ($change < 0 ? '-' : '+') . CourierRuns::money(abs($change)) . '.');
            if ($this->option('aplicar')) {
                DB::transaction(function () use ($closure, $shares) {
                    $shares->apply(AgencyWeeklyClosure::whereKey($closure->id)->lockForUpdate()->firstOrFail());
                });
            }
        }
        $this->info($pending === 0 ? 'No hay ningún cierre con otro monto por corregir.'
            : ($this->option('aplicar') ? 'Corregidos: ' : 'Por corregir: ') . "{$pending}. La ganancia cambia " . ($total < 0 ? '-' : '+') . CourierRuns::money(abs($total)) . ' en total.');

        $voided = ClosureCosts::paidVoided(DB::table('agency_trips')->whereNotNull('voided_at')->select('order_id'));
        $this->info('Carreras anuladas que se pagaron: ' . $voided->count() . ', por ' . CourierRuns::money((float) $voided->sum('cost')) . '.');

        return self::SUCCESS;
    }
}
