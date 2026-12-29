<?php

namespace App\Services\Inventory;

use App\Constants\OrderStatus;
use App\Models\CustodyCase;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Warehouse;
use App\Services\Agencies\AgencyRouter;

/**
 * Lo que hay para UN pedido (dueño, 29/12/2026: el buscador decía «30 libres» y su agencia tenía 2; y un pedido con sus piezas
 * apartadas pasó a una agencia que no las tenía y la dejó en −1). Dos preguntas:
 *  - ¿cuánto se le puede agregar? (el buscador, la talla y la cantidad): una sola cuenta para la pantalla y para el rechazo;
 *  - ¿ese almacén puede con el pedido entero? contando las piezas que el propio pedido ya tiene ahí.
 */
class OrderAvailability
{
    public function __construct(private StockCheck $check, private OrderStock $stock)
    {
    }

    /** Almacenes donde se mira el stock de una orden: el de su agencia y, si todavía puede cambiar, los de su ciudad. */
    public function warehouses(Order $order): array
    {
        // Entregado: sus piezas se quedan en el almacén de donde salieron aunque le cambien la agencia (OrderStock::target)
        if ($order->loadMissing('status')->status?->description === OrderStatus::ENTREGADO && ($held = $this->stock->held($order))->isNotEmpty()) {
            return $held->pluck('warehouse_id')->unique()->values()->all();
        }
        $warehouseIds = array_filter([$order->resolveStockWarehouseId()]);
        if (!$order->agency_locked && !$order->isStockDeducted()) {
            $city = app(AgencyRouter::class)->cityFor($order);
            if ($city) {
                $cityWarehouses = app(CityStock::class)->warehousesByCity($city->id)[$city->id] ?? [];
                $warehouseIds = array_values(array_unique(array_merge($warehouseIds, $cityWarehouses)));
            }
        }

        return $warehouseIds;
    }

    /** Lo que el pedido ya lleva de eso y todavía no salió del almacén (también tiene que alcanzar). */
    public function already(Order $order, int $productId, ?int $variantId = null): int
    {
        return $order->isStockDeducted() ? 0 : (int) $order->products()->where('product_id', $productId)
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId))->sum('quantity');
    }

    /**
     * Cuántas más se le pueden agregar de cada producto (lo de la agencia que más tiene: una sola entrega la orden). De un
     * producto con tallas, lo de la talla que más tiene: la pantalla dice «según la talla», no el número, porque el total de
     * todas no dice si hay la que se busca. null = no se sabe o no se mira (un cambio, una devolución o sin dónde mirar).
     *
     * @return array<int, int>|null  product_id => piezas
     */
    public function forProducts(Order $order, array $productIds): ?array
    {
        $warehouseIds = $order->is_return || $order->is_exchange ? [] : $this->warehouses($order);
        if ($warehouseIds === []) {
            return null;
        }
        $lines = $order->isStockDeducted() ? collect() : $this->check->lines($order);
        $best = Inventory::whereIn('warehouse_id', $warehouseIds)->whereIn('product_id', $productIds)->get()
            ->groupBy('product_id')->map(fn ($rows) => (int) $rows->max('useful_stock'));
        $variants = ProductVariant::whereIn('product_id', $productIds)->where('is_active', true)->get(['id', 'product_id'])->groupBy('product_id');
        $bySize = $variants->isEmpty() ? [] : CityStock::bestByVariant($warehouseIds, $variants->flatten()->pluck('id')->all());

        return collect($productIds)->mapWithKeys(fn ($id) => [(int) $id => max(0, $variants->has($id)
            ? (int) $variants[$id]->max(fn ($v) => ($bySize[$v->id] ?? 0) - (int) $lines->where('variant_id', $v->id)->sum('quantity'))
            : ($best[$id] ?? 0) - (int) $lines->where('product_id', $id)->sum('quantity'))])->all();
    }

    /** Esa agencia puede con el pedido usando la pieza que él mismo dejó «Por devolver» ahí (el reparto automático no la cuenta). */
    public function servesReturning(Order $order, int $agencyId): bool
    {
        if (!CustodyCases::enabled()
            || !CustodyCase::where('order_id', $order->id)->where('kind', 'return')->whereIn('status', CustodyCases::OPEN)->exists()) {
            return false;
        }
        $warehouseId = Warehouse::where('user_id', $agencyId)->where('is_active', true)->value('id');

        return $warehouseId && $this->missingAt($order, (int) $warehouseId, true) === [];
    }

    /**
     * Lo que le falta a ese almacén para el pedido entero, en palabras («Fit Legs (talla M)»); [] = lo tiene todo. Las piezas que
     * el pedido ya tiene apartadas ahí cuentan. $withReturning: también su propia pieza «Por devolver» en ese almacén, que es la
     * que usa al volver a apartar (CustodyCases::reclaim).
     *
     * @return list<string>
     */
    public function missingAt(Order $order, int $warehouseId, bool $withReturning = false): array
    {
        $lines = $this->check->lines($order);
        $held = $this->stock->held($order)->where('warehouse_id', $warehouseId);
        $products = Inventory::where('warehouse_id', $warehouseId)->whereIn('product_id', $lines->pluck('product_id'))->get()->keyBy('product_id');
        $returning = fn (int $productId, ?int $variantId = null) => $withReturning && CustodyCases::enabled()
            ? app(CustodyCases::class)->reclaimable($order, $warehouseId, $productId, $variantId) : 0;

        $missing = [];
        foreach ($lines->groupBy('product_id') as $productId => $group) {
            $needed = (int) $group->sum('quantity') - (int) $held->where('product_id', $productId)->sum('quantity');
            $short = $needed > 0 && $needed > (int) ($products->get($productId)?->useful_stock ?? 0) + $returning((int) $productId);
            $sizes = [];
            foreach ($group->whereNotNull('variant_id')->groupBy('variant_id') as $variantId => $same) {
                $of = (int) $same->sum('quantity') - (int) $held->where('variant_id', $variantId)->sum('quantity');
                if ($of > 0 && $of > (CityStock::bestByVariant([$warehouseId], [(int) $variantId])[$variantId] ?? 0) + $returning((int) $productId, (int) $variantId)) {
                    $sizes[] = ProductVariant::whereKey($variantId)->value('title');
                }
            }
            if ($short || $sizes) {
                $product = Product::find($productId);
                $name = $product?->showable_name ?: ($product?->title ?: "el producto {$productId}");
                $missing[] = $name . ($sizes ? ' (' . (count($sizes) === 1 ? 'talla ' : 'tallas ') . implode(', ', $sizes) . ')' : '');
            }
        }

        return $missing;
    }

    /**
     * Antes de guardar un cambio de agencia o de almacén: lo que le falta al lugar nuevo, si el pedido va a apartar ahí. $status es
     * el estado en que va a quedar. [] = se puede: lo tiene, o el pedido no aparta nada (un Llamado, una devolución) o ya se entregó.
     *
     * @return list<string>
     */
    public function missingAfterMove(Order $order, ?string $status): array
    {
        if ($status === OrderStatus::ENTREGADO || $this->stock->releases($order, $status)
            || (!in_array($status, OrderStatus::DEDUCTION_STATUSES, true) && $this->stock->held($order)->isEmpty())) {
            return [];
        }
        $warehouseId = $order->resolveStockWarehouseId();

        return $warehouseId ? $this->missingAt($order, $warehouseId, true) : [];
    }
}
