<?php

namespace App\Services\Replenishment;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Genera y guarda el plan de inventario (Módulo 5 de Fran, entrega 3; §4, §96, §106). "Generar plan" junta los datos
 * (PlanData), calcula (PlanEngine) y guarda el resultado completo con la configuración usada y la versión del algoritmo.
 * Un plan guardado nunca se sobrescribe: cada vez que se genera es uno nuevo (§96).
 * .209 (dueño, 05/12/2026, «apruebo»): solo vale el último plan. Al generar uno, los anteriores sin aprobar quedan
 * «Reemplazados»; uno con más de 24 horas queda «Vencido». Ninguno de los dos se aprueba (PlanApproval).
 * .213 (dueño, 05/12/2026, «apruebo»): cada plan guarda los datos con los que se calculó; «simulate» recalcula con los cambios
 * del dueño sin guardar, y «revise» guarda su versión (un plan hijo) para aprobarla.
 */
class PlanService
{
    /** .209: un plan vale estas horas desde que se genera. */
    public const VALID_HOURS = 24;

    public const STATE_TEXT = [
        'live' => 'Vigente',
        'approved' => 'Aprobado',
        'superseded' => 'Reemplazado: hay uno más nuevo',
        'expired' => 'Vencido: tiene más de 24 horas',
    ];

    /** .209: vigente, aprobado, reemplazado o vencido. */
    public static function state(object $forecast): string
    {
        return match (true) {
            $forecast->approved_at !== null => 'approved',
            ($forecast->status ?? null) === 'superseded' => 'superseded',
            \Illuminate\Support\Carbon::parse($forecast->created_at)->lt(now()->subHours(self::VALID_HOURS)) => 'expired',
            default => 'live',
        };
    }

    public function __construct(private PlanData $data, private PlanEngine $engine, private ReplenishmentConfig $config)
    {
    }

    /** @return array{id:int} + el plan */
    public function generate(?float $coverageDays = null): array
    {
        $settings = $this->config->settings();
        $coverage = $coverageDays ?? (float) $settings['coverage_days'];
        $input = $this->data->build($coverage);
        $plan = $this->engine->compute($input);
        $plan['pending_settings'] = $this->config->pending();
        // .210: las compras con más de 7 días de atraso no se cuentan: salen aparte, con su aviso
        $names = DB::table('products')->pluck('title', 'id');
        $plan['overdue_purchases'] = array_map(fn ($o) => $o + ['product' => (string) ($names[$o['product_id']] ?? '')], $input['overdue_purchases'] ?? []);
        $plan = $this->decorate($plan);
        app(Coverage::class)->store($plan); // .214: el número único de días de stock, al día

        $id = $this->store($plan, $input, $settings, $coverage);

        return ['id' => $id] + $this->show($id);
    }

    /**
     * .213: recalcular el plan con los cambios del dueño, sin guardar nada: con los mismos datos con los que se generó, así
     * da siempre lo mismo. Trae también cuánto tiene libre cada origen de los traslados (para avisar antes de aprobar).
     */
    public function simulate(int $id, array $constraints): array
    {
        $row = DB::table('inventory_forecasts')->where('id', $id)->first(['id', 'input']);
        abort_if(!$row, 404);
        $plan = $this->decorate($this->engine->compute($this->inputOf($row) + ['constraints' => $constraints, 'to_get_transfers' => ToGetTransfers::on()]));
        $plan['free'] = app(PlanApproval::class)->freeMap($plan['transfers']);
        $plan['to_get_transfers'] = ToGetTransfers::on(); // ajuste del dueño 1 (15/12/2026): «Se crea solo cuando registres la compra»

        return $plan;
    }

    /**
     * .213: la versión del dueño: un plan hijo, con los mismos datos y sus cambios, que reemplaza al que estaba vigente
     * (PlanApproval::approveVersion lo aprueba en el mismo paso). Solo de un plan vigente.
     */
    public function revise(int $id, array $constraints): int
    {
        $row = DB::table('inventory_forecasts')->where('id', $id)->lockForUpdate()->first();
        abort_if(!$row, 404);
        $state = self::state($row);
        if ($state !== 'live') {
            throw ValidationException::withMessages(['plan' => 'Este plan ya no vale (' . mb_strtolower(self::STATE_TEXT[$state]) . '): genera uno nuevo.']);
        }
        $input = $this->inputOf($row);
        $plan = $this->decorate($this->engine->compute($input + ['constraints' => $constraints, 'to_get_transfers' => ToGetTransfers::on()]));
        $parent = json_decode((string) $row->result, true) ?: [];
        $plan['pending_settings'] = $parent['pending_settings'] ?? [];
        $plan['overdue_purchases'] = $parent['overdue_purchases'] ?? [];
        $settings = json_decode((string) $row->settings, true) ?: [];
        unset($settings['pending']);

        return $this->store($plan, $input, $settings + ['safety_days' => (float) $row->safety_days], (float) $row->coverage_days, (int) $row->id, $constraints);
    }

    /**
     * .214: cuánto acierta cada línea y cada compra (las últimas 4 semanas, PlanMeasure), su rango probable de ventas en 7
     * días y si el stock de cada almacén es cierto (el último conteo aceptado, .205) o provisional. Y lo que la gente quiso y no
     * pudo pedir en el formulario de la tienda (SoldOutDemand).
     */
    public function decorate(array $plan): array
    {
        $measure = app(PlanMeasure::class);
        $byLine = $measure->accuracy('line');
        $bySku = $measure->accuracy('sku');
        $verified = [];
        foreach (DB::table('inventories')->whereNotNull('verified_at')->get(['warehouse_id', 'product_id', 'verified_at']) as $r) {
            $verified["{$r->warehouse_id}|{$r->product_id}"] = substr((string) $r->verified_at, 0, 10);
        }
        $linesBySku = [];
        foreach ($plan['lines'] as &$l) {
            $k = "{$l['warehouse_id']}|{$l['product_id']}|" . (int) $l['variant_id'];
            $l['accuracy'] = $byLine[$k]['pct'] ?? null;
            $l['accuracy_days'] = $byLine[$k]['days'] ?? 0;
            $l['stock_confirmed'] = $verified["{$l['warehouse_id']}|{$l['product_id']}"] ?? null;
            $linesBySku["{$l['product_id']}|" . (int) $l['variant_id']][] = $l;
        }
        unset($l);
        foreach ($plan['purchases'] as &$p) {
            $ls = array_filter($linesBySku["{$p['product_id']}|" . (int) $p['variant_id']] ?? [], fn ($l) => $l['allowed']);
            $p['accuracy'] = $bySku["{$p['product_id']}|" . (int) $p['variant_id']]['pct'] ?? null;
            $p['accuracy_days'] = $bySku["{$p['product_id']}|" . (int) $p['variant_id']]['days'] ?? 0;
            $ranges = array_filter(array_column($ls, 'range7'));
            $p['range7'] = $ranges ? [array_sum(array_column($ranges, 0)), array_sum(array_column($ranges, 1))] : null;
            $open = array_values(array_unique(array_column(array_filter($ls, fn ($l) => $l['stock_confirmed'] === null), 'warehouse')));
            $p['stock_note'] = $ls ? ($open ? 'Stock sin conteo en ' . implode(', ', $open) : 'Stock contado') : null;
        }
        unset($p);

        // Lo agotado (dueño, 14/12/2026): cuánta gente quiso cada compra en el formulario de la tienda y no pudo pedirla (o,
        // con «Nunca decir «Agotado»», no había en su ciudad), y lo que no tiene compra en el plan. Solo informa: ninguna cantidad cambia
        return app(SoldOutDemand::class)->decorate($plan, today()->toDateString());
    }

    /** .213: los datos con los que se calculó un plan (los de antes de la .213 no los guardaron) */
    private function inputOf(object $row): array
    {
        $raw = $row->input ? @gzuncompress((string) base64_decode((string) $row->input)) : false;
        $input = $raw !== false ? json_decode($raw, true) : null;
        if (!is_array($input)) {
            throw ValidationException::withMessages(['plan' => 'Este plan es de antes de poder cambiarlo: genera uno nuevo.']);
        }

        return $input;
    }

    /**
     * Guarda un plan (§96) con sus líneas y recomendaciones; .213: también los datos con los que se calculó (comprimidos) y,
     * si es la versión del dueño, de qué plan nace y qué cambió. .209: solo vale el último: los anteriores sin aprobar
     * quedan reemplazados.
     */
    private function store(array $plan, array $input, array $settings, float $coverage, ?int $parentId = null, ?array $constraints = null): int
    {
        return DB::transaction(function () use ($plan, $input, $settings, $coverage, $parentId, $constraints) {
            $id = DB::table('inventory_forecasts')->insertGetId([
                'user_id' => Auth::id(),
                'parent_id' => $parentId,
                'coverage_days' => $coverage,
                'safety_days' => (float) $settings['safety_days'],
                'algorithm_version' => PlanEngine::VERSION,
                'settings' => json_encode($settings + ['pending' => $plan['pending_settings']]),
                'input' => base64_encode(gzcompress((string) json_encode($input), 6)),
                'constraints' => $constraints !== null ? json_encode($constraints) : null,
                'result' => json_encode($plan),
                'capital_required_usd' => $plan['capital']['required_usd'],
                'status' => 'generated',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $now = now();
            foreach (array_chunk($plan['lines'], 300) as $chunk) {
                DB::table('inventory_forecast_lines')->insert(array_map(fn ($l) => [
                    'forecast_id' => $id, 'product_id' => $l['product_id'], 'variant_id' => $l['variant_id'], 'warehouse_id' => $l['warehouse_id'],
                    'city_id' => $l['city_id'], 'physical' => $l['physical'], 'reserved' => $l['reserved'], 'available' => $l['available'],
                    'in_transit' => $l['in_transit'], 'incoming' => $l['incoming'], 'base_daily' => $l['base_daily'], 'forecast_daily' => $l['forecast_daily'],
                    'trend_pct' => $l['trend_pct'], 'target_days' => $l['target_days'], 'coverage_days' => $l['coverage_days'], 'need_units' => $l['need_units'],
                    'light' => $l['light'], 'score' => $l['score'], 'confidence' => $l['confidence'],
                    'detail' => json_encode(['d7' => $l['d7'], 'd14' => $l['d14'], 'd30' => $l['d30'], 'reasons' => $l['reasons'], 'cpa' => $l['cpa'], 'after' => $l['after']]),
                    'created_at' => $now, 'updated_at' => $now,
                ], $chunk));
            }
            foreach ($plan['purchases'] as $p) {
                DB::table('forecast_purchase_recommendations')->insert([
                    'forecast_id' => $id, 'product_id' => $p['product_id'], 'variant_id' => $p['variant_id'], 'ideal_qty' => $p['ideal'],
                    'recommended_qty' => $p['recommended'], 'unit_cost_usd' => $p['unit_cost_usd'], 'supplier_id' => $p['supplier_id'],
                    'receiving_warehouse_id' => $p['receiving_warehouse_id'], 'score' => $p['score'], 'reason' => $p['reason'] !== null ? mb_substr($p['reason'], 0, 500) : null,
                    // .217: lo que tarda el proveedor según el plan (el configurado o lo que tardó la última compra), para la fecha del pedido
                    'detail' => json_encode(['explanation' => $p['explanation'], 'lead_time_days' => $p['lead_time_days'] ?? null]), 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            foreach ($plan['transfers'] as $t) {
                DB::table('forecast_transfer_recommendations')->insert([
                    'forecast_id' => $id, 'from_warehouse_id' => $t['from_warehouse_id'], 'to_warehouse_id' => $t['to_warehouse_id'],
                    'product_id' => $t['product_id'], 'variant_id' => $t['variant_id'], 'quantity' => $t['quantity'],
                    'depends_on_purchase' => $t['depends_on_purchase'], 'reason' => mb_substr((string) $t['reason'], 0, 300), 'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            // .209: solo vale el último: los anteriores sin aprobar quedan reemplazados
            DB::table('inventory_forecasts')->where('id', '<>', $id)->whereNull('approved_at')->where('status', 'generated')
                ->update(['status' => 'superseded', 'updated_at' => now()]);

            return $id;
        });
    }

    /** Un plan guardado, tal como se generó. */
    public function show(int $id): array
    {
        $row = DB::table('inventory_forecasts as f')->leftJoin('users as u', 'u.id', '=', 'f.user_id')->leftJoin('users as a', 'a.id', '=', 'f.approved_by')
            ->where('f.id', $id)->first(['f.id', 'f.result', 'f.created_at', 'f.algorithm_version', 'f.approved_at', 'f.evaluated_at', 'f.evaluation', 'f.status', 'u.names', 'a.names as approver',
                'f.parent_id', 'f.constraints', DB::raw('f.input IS NOT NULL AS editable')]); // .213
        abort_if(!$row, 404);
        $plan = json_decode($row->result, true);

        // Entrega 4 (§89): cada recomendación con su id y lo aprobado (se guardaron en el mismo orden que el resultado)
        $recP = DB::table('forecast_purchase_recommendations')->where('forecast_id', $id)->orderBy('id')->get()->values();
        foreach ($plan['purchases'] as $i => &$p) {
            $r = $recP[$i] ?? null;
            $p += ['id' => $r?->id, 'approved_qty' => $r?->approved_qty, 'approved_supplier_id' => $r?->approved_supplier_id,
                'approved_receiving_warehouse_id' => $r?->approved_receiving_warehouse_id, 'approved_unit_cost_usd' => $r?->approved_unit_cost_usd !== null ? (float) $r->approved_unit_cost_usd : null,
                'approved_expected_at' => $r?->approved_expected_at, 'inventory_purchase_id' => $r?->inventory_purchase_id];
        }
        unset($p);
        $recT = DB::table('forecast_transfer_recommendations')->where('forecast_id', $id)->orderBy('id')->get()->values();
        foreach ($plan['transfers'] as $i => &$t) {
            $r = $recT[$i] ?? null;
            $t += ['id' => $r?->id, 'approved_qty' => $r?->approved_qty, 'approved_from_warehouse_id' => $r?->approved_from_warehouse_id,
                'approved_to_warehouse_id' => $r?->approved_to_warehouse_id, 'inventory_transfer_id' => $r?->inventory_transfer_id];
        }
        unset($t);

        return ['id' => (int) $row->id, 'generated_at' => substr((string) $row->created_at, 0, 16), 'generated_by' => $row->names,
            'approved_at' => $row->approved_at ? substr((string) $row->approved_at, 0, 16) : null, 'approved_by' => $row->approver,
            'evaluated_at' => $row->evaluated_at ? substr((string) $row->evaluated_at, 0, 16) : null,
            'evaluation' => $row->evaluation ? json_decode($row->evaluation, true) : null,
            // .209: si todavía se puede aprobar
            'state' => self::state($row), 'state_text' => self::STATE_TEXT[self::state($row)],
            // .213: la versión del dueño (de qué plan nace y qué cambió) y si se puede cambiar (los de antes no guardaron sus datos)
            'parent_id' => $row->parent_id ? (int) $row->parent_id : null, 'constraints' => $row->constraints ? json_decode($row->constraints, true) : null,
            'editable' => (bool) $row->editable,
            // ajuste del dueño 1 (15/12/2026): los traslados de una compra sin proveedor se crean solos al registrarla
            'to_get_transfers' => ToGetTransfers::on()] + $plan;
    }

    /** La lista de planes generados, el más nuevo primero. */
    public function history(int $limit = 50): array
    {
        return DB::table('inventory_forecasts as f')->leftJoin('users as u', 'u.id', '=', 'f.user_id')->orderByDesc('f.id')->limit($limit)
            ->get(['f.id', 'f.parent_id', 'f.created_at', 'f.coverage_days', 'f.safety_days', 'f.capital_required_usd', 'f.algorithm_version', 'f.status', 'f.approved_at', 'u.names'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'generated_at' => substr((string) $r->created_at, 0, 16), 'generated_by' => $r->names,
                'coverage_days' => (float) $r->coverage_days, 'safety_days' => (float) $r->safety_days,
                'capital_required_usd' => (float) $r->capital_required_usd, 'version' => $r->algorithm_version, 'parent_id' => $r->parent_id ? (int) $r->parent_id : null,
                'state' => self::state($r), 'state_text' => self::STATE_TEXT[self::state($r)]])
            ->all();
    }
}
