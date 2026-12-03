<?php

namespace App\Services\Orders;

use App\Constants\OrderStatus;
use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\InventoryVariant;
use App\Models\OrderProduct;
use App\Models\Setting;
use App\Models\Shop;
use App\Models\Warehouse;
use App\Models\WhatsappMessage;
use App\Services\Inventory\StockCheck;
use Illuminate\Support\Collection;

/**
 * .197 (dueño, 03/12/2026: "el sistema está lento"): lo que las listas de órdenes calculan de cada orden se lee de una
 * vez para toda la página, en vez de orden por orden (unas 10 consultas por orden; el tablero de una agencia hacía 1.302):
 * el stock de su almacén, si su mercancía ya se descontó, sus WhatsApp sin leer, las tasas y si la tienda está abierta.
 * Las reglas no cambian: Order usa estos datos si los tiene (Order::$listData) y, si no, lee como siempre. Una instancia
 * por petición: lo que no cambia entre páginas (almacenes, tasas) se lee una sola vez.
 */
class OrderListData
{
    private ?array $rates = null;
    private bool $mainLoaded = false;
    private ?int $mainWarehouseId = null;
    /** @var array<int, ?int> almacén de cada agencia (el primero, como Order::resolveStockWarehouseId) */
    private array $agencyWarehouses = [];
    private ?bool $defaultShopOpen = null;
    private ?Collection $activeWarehouses = null;

    public function load(iterable $orders): void
    {
        $orders = collect($orders)->filter()->values();
        if ($orders->isEmpty()) {
            return;
        }
        $ids = $orders->pluck('id')->all();

        $this->rates ??= [
            'binance' => Setting::get('rate_binance_usd', 0),
            'bcv' => Setting::get('rate_bcv_usd', 0),
        ];

        // El almacén de cada orden: el de su agencia, el suyo propio o el principal (Order::resolveStockWarehouseId)
        $newAgencies = $orders->pluck('agency_id')->filter()->unique()->reject(fn ($id) => array_key_exists($id, $this->agencyWarehouses));
        if ($newAgencies->isNotEmpty()) {
            $found = Warehouse::whereIn('user_id', $newAgencies->all())->orderBy('id')->get(['id', 'user_id'])->unique('user_id')->pluck('id', 'user_id');
            foreach ($newAgencies as $agencyId) {
                $this->agencyWarehouses[$agencyId] = isset($found[$agencyId]) ? (int) $found[$agencyId] : null;
            }
        }
        $warehouseOf = [];
        foreach ($orders as $order) {
            $warehouseId = $order->agency_id ? $this->agencyWarehouses[$order->agency_id] : null;
            if (!$warehouseId && $order->warehouse_id) {
                $warehouseId = (int) $order->warehouse_id;
            }
            if (!$warehouseId) {
                $warehouseId = $this->mainWarehouseId();
            }
            $warehouseOf[$order->id] = $warehouseId;
        }

        $lines = OrderProduct::whereIn('order_id', $ids)->orderBy('id')
            ->get(['id', 'order_id', 'product_id', 'variant_id', 'quantity'])->groupBy('order_id');
        $warehouseIds = array_values(array_unique(array_filter($warehouseOf)));
        $productIds = $lines->flatten(1)->pluck('product_id')->unique()->values()->all();
        $variantIds = $lines->flatten(1)->pluck('variant_id')->filter()->unique()->values()->all();
        $stock = ($warehouseIds && $productIds)
            ? Inventory::whereIn('warehouse_id', $warehouseIds)->whereIn('product_id', $productIds)->get()->groupBy('warehouse_id')
            : collect();
        $variantStock = ($warehouseIds && $variantIds)
            ? InventoryVariant::whereIn('warehouse_id', $warehouseIds)->whereIn('variant_id', $variantIds)->get()->groupBy('warehouse_id')
            : collect();

        // Order::isStockDeducted: salió mercancía por la orden y no volvió toda
        $moved = InventoryMovement::where('reference_type', 'Order')->whereIn('reference_id', $ids)
            ->whereIn('movement_type', ['out', 'in'])
            ->selectRaw('reference_id, movement_type, SUM(quantity) AS total')
            ->groupBy('reference_id', 'movement_type')->get()
            ->groupBy('reference_id');

        // Order::getWhatsappUnreadCountAttribute
        $unread = WhatsappMessage::whereIn('order_id', $ids)->where('is_from_client', true)->where('status', '!=', 'read')
            ->selectRaw('order_id, COUNT(*) AS total')->groupBy('order_id')->pluck('total', 'order_id');

        // Order::getIsStoreOpenAttribute, para la orden sin tienda
        if ($this->defaultShopOpen === null && $orders->contains(fn ($o) => !$o->shop)) {
            $defaultShop = Shop::where('auto_schedule_enabled', true)->first();
            $this->defaultShopOpen = $defaultShop ? $defaultShop->is_open : true;
        }

        // Order::getStockAvailabilityElsewhere ("dónde sí hay"), solo si hay órdenes en "Sin Stock"
        if ($this->activeWarehouses === null && $orders->contains(fn ($o) => $o->status?->description === OrderStatus::SIN_STOCK)) {
            $this->activeWarehouses = Warehouse::where('is_active', true)->orderBy('id')->get();
        }

        $checker = app(StockCheck::class);
        foreach ($orders as $order) {
            $warehouseId = $warehouseOf[$order->id];
            $orderLines = StockCheck::toLines($lines[$order->id] ?? collect());
            $check = null;
            if ($warehouseId) {
                $check = $checker->evaluate(
                    $orderLines,
                    ($stock[$warehouseId] ?? collect())->keyBy('product_id'),
                    ($variantStock[$warehouseId] ?? collect())->keyBy('variant_id'),
                );
            }
            $movements = ($moved[$order->id] ?? collect())->pluck('total', 'movement_type');

            $order->listData = [
                // Vale mientras la orden siga con la misma agencia y el mismo almacén (el reparto puede cambiarla)
                'stock' => [
                    'for' => [$order->agency_id, $order->warehouse_id],
                    'warehouse' => $warehouseId,
                    'check' => $check,
                    'lines' => $orderLines,
                    'has_products' => isset($lines[$order->id]),
                ],
                'active_warehouses' => $this->activeWarehouses,
                'deducted' => ((float) ($movements['out'] ?? 0) - (float) ($movements['in'] ?? 0)) > 0,
                'unread' => (int) ($unread[$order->id] ?? 0),
                'rates' => $this->rates,
                'default_shop_open' => $this->defaultShopOpen,
            ];
        }
    }

    private function mainWarehouseId(): ?int
    {
        if (!$this->mainLoaded) {
            $id = Warehouse::where('is_main', true)->orderBy('id')->value('id');
            $this->mainWarehouseId = $id ? (int) $id : null;
            $this->mainLoaded = true;
        }

        return $this->mainWarehouseId;
    }
}
