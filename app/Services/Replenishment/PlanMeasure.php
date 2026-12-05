<?php

namespace App\Services\Replenishment;

use Illuminate\Support\Facades\DB;

/**
 * .214 (dueño, 05/12/2026, «apruebo»): certeza que se puede medir. Cada noche (replenishment:medir, 04:00) el plan rehace el
 * pronóstico que habría dado hace 7 y 14 días (con los datos de ese día: PlanData::build con esa fecha) y lo compara con lo
 * que de verdad se entregó desde entonces, por almacén, producto y talla. Cuánto acierta una línea: 1 − Σ|pronóstico −
 * entregado| ÷ Σ entregado, en las últimas 4 semanas (las mediciones de 7 días). Lo que no se puede saber del pasado (el
 * stock de ese día, el estado de Meta de ese día) se toma de hoy: el pronóstico casi no depende de eso.
 */
class PlanMeasure
{
    public const HORIZONS = [7, 14];
    public const WEEKS = 4;
    /** con menos mediciones que estas, todavía se está midiendo */
    public const MIN_DAYS = 7;

    public function __construct(private PlanData $data, private PlanEngine $engine, private ReplenishmentConfig $config)
    {
    }

    /** Mide hoy (lo de hace 7 y 14 días). Devuelve cuántas filas guardó. */
    public function measure(?string $today = null): int
    {
        $today ??= today()->toDateString();
        $coverage = (float) $this->config->settings()['coverage_days'];
        $cities = DB::table('warehouses')->pluck('city_id', 'id');
        $saved = 0;
        foreach (self::HORIZONS as $h) {
            $from = date('Y-m-d', strtotime("{$today} -{$h} days"));
            $plan = $this->engine->compute($this->data->build($coverage, $from));
            $actual = $this->data->deliveredBetween($from, date('Y-m-d', strtotime("{$today} -1 day")));
            $rows = [];
            $now = now();
            $row = fn (int $w, int $p, int $v, float $f, float $a) => ['measured_on' => $today, 'horizon' => $h, 'warehouse_id' => $w, 'product_id' => $p,
                'variant_id' => $v, 'city_id' => $cities[$w] ?? null, 'forecast_units' => round($f, 2), 'actual_units' => round($a, 2), 'created_at' => $now, 'updated_at' => $now];
            foreach ($plan['lines'] as $l) {
                $k = "{$l['warehouse_id']}|{$l['product_id']}|" . (int) $l['variant_id'];
                $f = $l['allowed'] ? (float) $l['forecast_daily'] * $h : 0.0;
                $a = (float) ($actual[$k] ?? 0);
                unset($actual[$k]);
                if ($f > 0 || $a > 0) {
                    $rows[] = $row((int) $l['warehouse_id'], (int) $l['product_id'], (int) $l['variant_id'], $f, $a);
                }
            }
            foreach ($actual as $k => $a) { // se entregó donde el plan no veía venta: el pronóstico era 0
                [$w, $p, $v] = array_map('intval', explode('|', $k));
                if ($a > 0) {
                    $rows[] = $row($w, $p, $v, 0.0, (float) $a);
                }
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('forecast_accuracy')->upsert($chunk, ['measured_on', 'horizon', 'warehouse_id', 'product_id', 'variant_id'],
                    ['city_id', 'forecast_units', 'actual_units', 'updated_at']);
            }
            $saved += count($rows);
        }

        return $saved;
    }

    /**
     * Cuánto acierta cada línea en las últimas 4 semanas: "almacén|producto|talla" => ['pct' => 0–100 o null, 'days' => n].
     * $group 'line' (por almacén) o 'sku' ("producto|talla", todos los almacenes juntos).
     */
    public function accuracy(string $group = 'line', ?string $today = null): array
    {
        $today ??= today()->toDateString();
        $cols = $group === 'sku' ? ['product_id', 'variant_id'] : ['warehouse_id', 'product_id', 'variant_id'];
        $rows = DB::table('forecast_accuracy')->where('horizon', 7)
            ->where('measured_on', '>=', date('Y-m-d', strtotime("{$today} -" . (self::WEEKS * 7) . ' days')))
            ->groupBy($cols)
            ->selectRaw(implode(', ', $cols) . ', SUM(ABS(forecast_units - actual_units)) AS err, SUM(actual_units) AS actual, SUM(forecast_units) AS forecast, COUNT(DISTINCT measured_on) AS days')
            ->get();
        $out = [];
        foreach ($rows as $r) {
            $key = implode('|', array_map(fn ($c) => (int) $r->{$c}, $cols));
            $out[$key] = ['pct' => self::pct((float) $r->err, (float) $r->actual, (float) $r->forecast), 'days' => (int) $r->days];
        }

        return $out;
    }

    /** Por producto (todas las agencias y tallas), del que menos acierta al que más: para «Precisión». */
    public function byProduct(?string $today = null): array
    {
        $today ??= today()->toDateString();
        $names = DB::table('products')->get(['id', 'title', 'showable_name'])->mapWithKeys(fn ($p) => [(int) $p->id => $p->showable_name ?: $p->title]);
        $rows = DB::table('forecast_accuracy')->where('horizon', 7)
            ->where('measured_on', '>=', date('Y-m-d', strtotime("{$today} -" . (self::WEEKS * 7) . ' days')))
            ->groupBy('product_id', 'measured_on')
            ->selectRaw('product_id, measured_on, SUM(forecast_units) AS forecast, SUM(actual_units) AS actual')->get()->groupBy('product_id');
        $out = [];
        foreach ($rows as $p => $days) {
            // por producto: el error de cada noche con todo el producto junto (lo que sobra en una agencia y falta en otra se compensa)
            $err = $days->sum(fn ($d) => abs((float) $d->forecast - (float) $d->actual));
            $out[] = ['product_id' => (int) $p, 'product' => $names[(int) $p] ?? '', 'days' => $days->count(),
                'pct' => self::pct($err, (float) $days->sum('actual'), (float) $days->sum('forecast')),
                'forecast' => round((float) $days->avg('forecast'), 1), 'actual' => round((float) $days->avg('actual'), 1)];
        }
        usort($out, fn ($a, $b) => [$a['pct'] ?? 101, $a['product']] <=> [$b['pct'] ?? 101, $b['product']]);

        return $out;
    }

    /** con menos de estas piezas (lo dicho + lo vendido, en las 4 semanas) no hay nada que medir: «pocas ventas» */
    public const MIN_UNITS = 3;

    private static function pct(float $err, float $actual, float $forecast): ?int
    {
        if ($actual + $forecast < self::MIN_UNITS) {
            return null;
        }
        if ($actual <= 0) {
            return $forecast > 0 ? 0 : null;
        }

        return (int) max(0, round(100 * (1 - $err / $actual)));
    }
}
