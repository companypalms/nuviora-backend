<?php

namespace Tests\Support;

use App\Services\Replenishment\ReplenishmentConfig;

/**
 * .209: los datos de entrada del motor del plan (lo que arma Replenishment\PlanData), con lo mínimo, para probarlo con
 * números exactos sin base de datos. Cada caso cambia solo lo que le importa.
 */
class PlanFixture
{
    public array $in;

    public function __construct()
    {
        $this->in = [
            'today' => '2026-12-10',
            'coverage_days' => 7,
            'settings' => ReplenishmentConfig::DEFAULTS,
            'maturity_lag_days' => 4,
            'warehouses' => [],
            'routes' => [],
            'products' => [],
            'variants' => [],
            'stock' => [],
            'delivered' => [],
            'days_since_delivery' => [],
            'sin_stock' => [],
            'recent_created' => [],
            'global_effectiveness' => 0.6,
            'meta' => [],
            'cpa' => [],
            'cash_available' => null,
            'transfer_unit_cost' => null,
            'stockout_days' => [], // .210
            'last_stock' => [],    // .211
        ];
    }

    public function warehouse(int $id, ?int $city, string $name = ''): self
    {
        $this->in['warehouses'][$id] = ['id' => $id, 'name' => $name ?: "Almacén {$id}", 'city_id' => $city, 'city' => $city ? "Ciudad {$city}" : null];

        return $this;
    }

    /** Un producto sin tallas, con su proveedor que recibe en $receiving. */
    public function product(int $id, array $extra = [], ?int $receiving = 1, float $lead = 3): self
    {
        $this->in['products'][$id] = $extra + [
            'name' => "Producto {$id}", 'status' => 'active', 'coverage_days' => null, 'safety_days' => null, 'sin_stock_pct' => null,
            'cities' => [], 'has_variants' => false, 'history_days' => 60, 'effectiveness' => 0.6, 'unit_cost' => 5.0,
            'supplier' => $receiving ? ['id' => 1, 'name' => 'Proveedor', 'lead_time_days' => $lead, 'receiving_warehouse_id' => $receiving] : null,
        ];

        return $this;
    }

    public function stock(int $w, int $p, int $available, int $reserved = 0): self
    {
        $this->in['stock']["{$w}|{$p}|0"] = ['available' => $available, 'reserved' => $reserved, 'physical' => $available + $reserved, 'review' => 0,
            'in_transit' => 0, 'incoming' => []];

        return $this;
    }

    /** .210: el almacén no tuvo stock de ese producto esos días (días atrás). */
    public function stockout(int $w, int $p, array $agos): self
    {
        foreach ($agos as $ago) {
            $this->in['stockout_days']["{$w}|{$p}"][$ago] = true;
        }

        return $this;
    }

    /**
     * Plan «.227» (inventario-1): una talla de ese almacén no tuvo stock esos días (días atrás), aunque el producto sí. Con
     * esto el input trae 'stockout_by_size', como los planes de PlanData desde ese plan (sin esto, es un input de antes).
     */
    public function sizeStockout(int $w, int $p, int $v, array $agos): self
    {
        $this->in['stockout_by_size'] ??= [];
        foreach ($agos as $ago) {
            $this->in['stockout_by_size']["{$w}|{$p}|{$v}"][$ago] = true;
        }

        return $this;
    }

    /** .211: pedidos en «Sin Stock» de esa ciudad (creados hace $ago días). */
    public function waiting(int $city, int $p, int $units, int $ago = 1): self
    {
        $this->in['sin_stock']["{$city}|{$p}|0"][$ago] = ($this->in['sin_stock']["{$city}|{$p}|0"][$ago] ?? 0) + $units;

        return $this;
    }

    /** .211: hace cuántos días empezó el día con stock libre por última vez. */
    public function lastStock(int $w, int $p, int $ago): self
    {
        $this->in['last_stock']["{$w}|{$p}"] = $ago;

        return $this;
    }

    /**
     * .211: una compra por recibir que llega en $inDays días. Plan «.227» (inventario-10): con $from, es lo que le llega por un
     * traslado que reparte esa compra (sale de $from el día que llega la compra); en el origen, ese traslado va en negativo.
     */
    public function incoming(int $w, int $p, int $qty, int $inDays, ?int $from = null): self
    {
        $this->in['stock']["{$w}|{$p}|0"]['incoming'][] = ['qty' => $qty, 'expected_at' => date('Y-m-d', strtotime($this->in['today'] . " +{$inDays} days"))]
            + ($from !== null ? ['from_warehouse_id' => $from] : []);

        return $this;
    }

    /** .212: el bulto del producto con su proveedor (y sus tallas, si son fijas: [variante => piezas]). */
    public function pack(int $p, int $size, array $mix = []): self
    {
        $this->in['products'][$p]['supplier']['pack_size'] = $size;
        $this->in['products'][$p]['supplier']['pack_mix'] = $mix;

        return $this;
    }

    /** .212: el mínimo del proveedor (el de PlanFixture es uno solo para todos los productos). */
    public function minimum(?int $units, ?float $usd = null): self
    {
        foreach ($this->in['products'] as $p => $prod) {
            if ($prod['supplier']) {
                $this->in['products'][$p]['supplier']['min_units'] = $units;
                $this->in['products'][$p]['supplier']['min_usd'] = $usd;
            }
        }

        return $this;
    }

    /**
     * Plan «.227» (inventario-11): un proveedor que el dueño puede elegir en el plan, como lo arma PlanData: en el catálogo
     * (nombre y mínimo) y, para ese producto, lo de «Reabastecimiento» › «Proveedores» (lo que tarda, dónde llega, el bulto).
     */
    public function supplierOption(int $p, int $sid, string $name, float $lead, ?int $receiving, ?int $pack = null, ?int $minUnits = null): self
    {
        $this->in['supplier_catalog'][$sid] = ['name' => $name, 'min_units' => $minUnits, 'min_usd' => null];
        $this->in['supplier_options'][$p][$sid] = ['lead_time_days' => $lead, 'receiving_warehouse_id' => $receiving, 'city_id' => null,
            'expected_unit_cost_usd' => null, 'pack_size' => $pack, 'pack_mix' => []];

        return $this;
    }

    /** .212: una talla del producto en un almacén: cuántas tiene y cuántas entregó cada día de los últimos 30. */
    public function size(int $w, int $p, int $v, string $title, int $available, float $perDay): self
    {
        $this->in['products'][$p]['has_variants'] = true;
        $this->in['variants'][$v] = ['id' => $v, 'product_id' => $p, 'title' => $title];
        $this->in['stock']["{$w}|{$p}|{$v}"] = ['available' => $available, 'reserved' => 0, 'physical' => $available, 'review' => 0, 'in_transit' => 0, 'incoming' => []];
        for ($i = 1; $i <= 30; $i++) {
            $this->in['delivered']["{$w}|{$p}|{$v}"][$i] = $perDay;
        }

        return $this;
    }

    /** Entregó $perDay piezas cada día de los últimos $days días. */
    public function sells(int $w, int $p, float $perDay, int $days = 30): self
    {
        for ($i = 1; $i <= $days; $i++) {
            $this->in['delivered']["{$w}|{$p}|0"][$i] = $perDay;
        }
        $this->in['days_since_delivery']["{$w}|{$p}|0"] = 1;

        return $this;
    }
}
