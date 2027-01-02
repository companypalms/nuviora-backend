<?php

namespace App\Services\Delivery\Closures;

use App\Models\AgencyClosureSetting;
use App\Models\AgencyWeeklyClosure;
use App\Services\Finance\EstimatedAgencyDebts;

/**
 * La lista de los cierres semanales de las agencias (Módulo 3, §31): cada cierre con su estado, lo que esperaba el
 * sistema, lo que cobra la agencia y lo aprobado. La usan la pantalla de Cierres (AgencyClosureController) y el
 * asistente del dueño. Solo lee.
 */
class ClosureList
{
    /** Los más recientes primero, como mucho $limit. */
    public function list(?int $agencyId = null, ?string $status = null, int $limit = 200, ?string $weekStart = null): array
    {
        $query = AgencyWeeklyClosure::with(['agency:id,names', 'currentFile'])
            ->orderByDesc('period_start')->orderBy('agency_id');
        if ($agencyId) {
            $query->where('agency_id', $agencyId);
        }
        if ($status) {
            $query->where('status', $status);
        }
        if ($weekStart) {
            $query->whereDate('period_start', $weekStart);
        }
        $settings = AgencyClosureSetting::all()->keyBy('agency_id');

        $closures = $query->limit($limit)->get();
        // Lo que calcula el sistema de las que no tienen archivo, todas de una vez
        $provisional = app(EstimatedAgencyDebts::class)->amounts($closures->filter(fn (AgencyWeeklyClosure $c) => $c->expected_total === null && $c->reported_total === null));

        return $closures->map(fn (AgencyWeeklyClosure $c) => $this->present($c, $settings->get($c->agency_id) ?? AgencyClosureSetting::for($c->agency_id), $provisional[$c->id]['amount'] ?? null))
            ->all();
    }

    public function present(AgencyWeeklyClosure $c, AgencyClosureSetting $setting, ?float $provisional = null): array
    {
        return [
            'id' => $c->id,
            'agency_id' => $c->agency_id,
            'agency' => $c->agency?->names,
            'period_start' => $c->period_start->toDateString(),
            'period_end' => $c->period_end->toDateString(),
            'week' => $c->weekLabel(),
            'status' => $c->status,
            'status_label' => AgencyWeeklyClosure::STATUS_LABEL[$c->status] ?? $c->status,
            'trips_count' => $c->trips_count,
            'expected_total' => $c->expected_total,
            'reported_total' => $c->reported_total,
            'difference' => $c->expected_total !== null && $c->reported_total !== null ? round($c->reported_total - $c->expected_total, 2) : null,
            // .136: si cobra de más, de menos o cuadra (con la tolerancia de la agencia) y, sin archivo, lo que calcula el
            // sistema por sus carreras (el provisional de Finanzas › Agencias)
            'gap_verdict' => ClosureGap::verdict($c->expected_total, $c->reported_total, $setting),
            'provisional' => $c->expected_total === null && $c->reported_total === null ? ($provisional ?? $c->provisionalTotal()) : null,
            'paid_outside' => $c->paidOutside(),
            'final_approved_total' => $c->final_approved_total,
            // .206: lo que se le descuenta a la agencia por faltantes y lo que queda por pagar
            'charges' => $charges = app(\App\Services\Inventory\AgencyCharges::class)->forClosure($c),
            'charges_total' => $chargesTotal = round(array_sum(array_column($charges, 'amount')), 2),
            'to_pay' => $c->final_approved_total !== null ? round((float) $c->final_approved_total - $chargesTotal, 2) : null,
            'manual_total' => $c->manual_total,
            'manual_reason' => $c->manual_reason,
            'summary' => $c->summary,
            'processing_error' => $c->processing_error,
            'uploaded_at' => $c->uploaded_at?->toDateTimeString(),
            'processed_at' => $c->processed_at?->toDateTimeString(),
            'paid_at' => $c->paid_at?->toDateTimeString(),
            'paid_on' => ($c->payment_date ?? $c->paid_at)?->toDateString(),
            'file' => $c->relationLoaded('currentFile') && $c->currentFile ? ['name' => $c->currentFile->original_name, 'version' => $c->currentFile->version] : null,
            'reminder_at' => $c->reminderAt($setting)->toDateTimeString(),
            'required' => $c->isRequired(), // las semanas viejas no se le piden
            'reminder_due' => $c->isRequired() && $c->reminderDue($setting),
        ];
    }
}
