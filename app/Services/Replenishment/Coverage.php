<?php

namespace App\Services\Replenishment;

use App\Services\Inventory\StockStatus;
use Illuminate\Support\Facades\DB;

/**
 * .214 (dueño, 05/12/2026, «apruebo»): un solo número de «días de stock» para todo el sistema. El plan guarda lo que vende
 * por día cada línea (stock_coverage: cada noche y cada vez que se genera un plan) y aquí se cruza con lo disponible de
 * ahora. Lo usan el aviso de «Stock bajo» del Dashboard, «Tu día» y el asistente; reemplaza al semáforo viejo
 * (SupplyChainEngine), que contaba distinto. Meta Ads sigue con el suyo (el dueño decide aparte).
 *
 * El color: rojo si se acaba antes de que pueda llegar una compra (o ya no hay y se vende); naranja si no llega a lo que
 * tarda la compra + la cobertura + la seguridad; verde si alcanza.
 */
class Coverage
{
    public const LIGHT_TEXT = ['red' => 'se acaba antes de que llegue una compra', 'orange' => 'no llega a tu cobertura', 'green' => 'alcanza'];

    public function __construct(private PlanData $data, private PlanEngine $engine, private ReplenishmentConfig $config, private StockStatus $stock)
    {
    }

    /** Lo de cada línea de un plan recién calculado (las de antes se reemplazan). */
    public function store(array $plan): void
    {
        $now = now();
        $rows = [];
        foreach ($plan['lines'] as $l) {
            if ($l['allowed']) {
                $rows[] = ['warehouse_id' => $l['warehouse_id'], 'product_id' => $l['product_id'], 'variant_id' => (int) $l['variant_id'], 'city_id' => $l['city_id'],
                    'forecast_daily' => round((float) $l['forecast_daily'], 4), 'lead_days' => $l['lead_days'], 'target_days' => (float) $l['target_days'], 'computed_at' => $now];
            }
        }
        DB::transaction(function () use ($rows) {
            DB::table('stock_coverage')->delete();
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('stock_coverage')->insert($chunk);
            }
        });
    }

    /** Cada noche: el plan con la cobertura de la configuración, solo para saber lo que vende cada línea (no se guarda). */
    public function refresh(): void
    {
        $this->store($this->engine->compute($this->data->build((float) $this->config->settings()['coverage_days'])));
    }

    /**
     * Los días de stock de cada producto y talla en cada almacén, con lo disponible de ahora, del más urgente al menos:
     * [warehouse_id, warehouse, product_id, product, variant, available, per_day, days, lead_days, light].
     */
    public function rows(): array
    {
        $cov = DB::table('stock_coverage')->get()->keyBy(fn ($r) => "{$r->warehouse_id}|{$r->product_id}|" . (int) $r->variant_id);
        if ($cov->isEmpty()) {
            return [];
        }
        $names = DB::table('products')->get(['id', 'title', 'showable_name'])->mapWithKeys(fn ($p) => [(int) $p->id => $p->showable_name ?: $p->title]);
        $sizes = DB::table('product_variants')->pluck('title', 'id');
        $warehouses = DB::table('warehouses')->pluck('name', 'id');
        $available = [];
        foreach ($this->stock->rows() as $r) {
            $available["{$r['warehouse_id']}|{$r['product_id']}|" . (int) $r['variant_id']] = (int) $r['available'];
        }
        $out = [];
        foreach ($cov as $k => $c) {
            $perDay = (float) $c->forecast_daily;
            $have = $available[$k] ?? 0;
            if ($perDay <= 0) {
                continue; // no se vende ahí: no hay días que contar
            }
            $days = round(max(0, $have) / $perDay, 1);
            $lead = $c->lead_days !== null ? (float) $c->lead_days : 1.0;
            $out[] = ['warehouse_id' => (int) $c->warehouse_id, 'warehouse' => $warehouses[$c->warehouse_id] ?? '', 'product_id' => (int) $c->product_id,
                'product' => $names[(int) $c->product_id] ?? '', 'variant' => $c->variant_id ? ($sizes[$c->variant_id] ?? null) : null,
                'available' => $have, 'per_day' => round($perDay, 2), 'days' => $days, 'lead_days' => $c->lead_days !== null ? (float) $c->lead_days : null,
                'light' => $have <= 0 || $days <= $lead ? 'red' : ($days < $lead + (float) $c->target_days ? 'orange' : 'green')];
        }
        $order = ['red' => 0, 'orange' => 1, 'green' => 2];
        usort($out, fn ($a, $b) => [$order[$a['light']], $a['days']] <=> [$order[$b['light']], $b['days']]);

        return $out;
    }

    /** Cuántos en cada color. */
    public static function counts(array $rows): array
    {
        $n = array_count_values(array_column($rows, 'light'));

        return ['red' => $n['red'] ?? 0, 'orange' => $n['orange'] ?? 0, 'green' => $n['green'] ?? 0];
    }
}
