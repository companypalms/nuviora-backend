<?php

namespace App\Services\Delivery\Closures;

use App\Models\AgencyClosureRow;
use App\Models\AgencyTrip;
use App\Models\AgencyWeeklyClosure;
use Illuminate\Support\Collection;

/**
 * El cierre aprobado con «Otro monto…» (dueño, 23/12/2026: «la ganancia usa lo que se pagó»): el monto acordado, antes de los descuentos
 * por piezas perdidas, repartido entre las filas que tienen pedido (agency_closure_rows.profit_cost).
 *  - Pesa lo que de verdad costaba cada carrera, no lo que la agencia cobró de más o dos veces.
 *  - La suma da siempre el monto exacto. Repetirlo da lo mismo: parte de lo aprobado, nunca del reparto anterior.
 *  - Con otro monto, todas las filas llevan número: la que no carga nada, $0. Sin otro monto quedan vacías (vale lo aprobado).
 */
class ClosureShares
{
    /** Deja al día las filas del cierre. Se guarda por el modelo: así se recalculan sus pedidos. */
    public function apply(AgencyWeeklyClosure $closure): void
    {
        if (!ClosureCosts::ready()) {
            return;
        }
        $rows = $closure->rows()->with(['discrepancy', 'trip:id,voided_at'])->get();
        $approved = in_array($closure->status, [AgencyWeeklyClosure::READY, AgencyWeeklyClosure::PAID], true);
        $shares = $approved && $closure->manual_total !== null ? $this->shares($rows, (float) $closure->manual_total) : null;
        foreach ($rows as $row) {
            $share = $shares === null ? null : ($shares[$row->id] ?? 0.0);
            if ($share !== $row->profit_cost) {
                $row->update(['profit_cost' => $share]);
            }
        }
    }

    /**
     * La parte de cada fila con pedido, por id. Vacío = ninguna fila tiene pedido: no hay entre quién repartir.
     * @param Collection<int, AgencyClosureRow> $rows con su caso y su carrera
     * @return array<int, float>
     */
    public function shares(Collection $rows, float $total): array
    {
        $rows = $rows->filter(fn (AgencyClosureRow $r) => $r->isLinked() && $r->trip !== null)->sortBy('position')->values();
        if ($rows->isEmpty()) {
            return [];
        }
        $weights = $rows->mapWithKeys(fn (AgencyClosureRow $r) => [$r->id => self::weight($r)]);
        if ($weights->sum() <= 0) {
            $weights = $rows->mapWithKeys(fn (AgencyClosureRow $r) => [$r->id => max(0.0, (float) $r->approved_cost)]);
        }
        if ($weights->sum() <= 0) {
            $live = $rows->filter(fn (AgencyClosureRow $r) => $r->trip->voided_at === null);
            $weights = ($live->isNotEmpty() ? $live : $rows)->mapWithKeys(fn (AgencyClosureRow $r) => [$r->id => 1.0]);
        }

        return self::split($total, $weights->all());
    }

    /**
     * Lo que de verdad costaba: lo aprobado. En un caso que se aprobó con «lo de la agencia», lo que calculaba el sistema para ese caso:
     * $0 en lo cobrado dos veces y en lo anulado.
     */
    private static function weight(AgencyClosureRow $row): float
    {
        $d = $row->discrepancy;

        return max(0.0, (float) ($d?->resolution === 'agency' && $d->expected_cost !== null ? $d->expected_cost : $row->approved_cost));
    }

    /**
     * $total en proporción a los pesos, al centavo: primero hacia abajo, y los centavos que sobran, a los de mayor resto.
     * @param array<int, float> $weights
     * @return array<int, float>
     */
    public static function split(float $total, array $weights): array
    {
        $cents = (int) round($total * 100);
        $sum = array_sum($weights);
        $exact = array_map(fn ($w) => round($cents * $w / $sum, 6), $weights);
        $parts = array_map(fn ($e) => (int) floor($e), $exact);
        $rest = array_map(fn ($e) => $e - floor($e), $exact);
        arsort($rest); // si empatan, la primera del archivo (el orden se conserva)
        foreach (array_slice(array_keys($rest), 0, $cents - array_sum($parts)) as $id) {
            $parts[$id]++;
        }

        return array_map(fn ($c) => (float) ($c / 100), $parts); // siempre con decimales: 0 / 100 da un entero
    }
}
