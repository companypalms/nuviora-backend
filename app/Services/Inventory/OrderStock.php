<?php

namespace App\Services\Inventory;

use App\Constants\LogisticsStatus;
use App\Constants\OrderStatus;
use App\Constants\ReturnReasons;
use App\Http\Controllers\DefectiveStockController;
use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\LogisticsOrder;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Status;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Stock de una orden (tarea 3a). Una sola regla para descontar y devolver:
 *  - Lo que la orden tiene fuera se lee de sus propios movimientos (reference Order), por almacén,
 *    producto y variante. Al devolver, vuelve exactamente eso y al almacén de donde salió.
 *  - sync() compara eso con lo que debería tener fuera según su estado, su agencia y sus productos, y
 *    registra solo la diferencia. Sirve igual para un cambio de estado, de agencia, de productos o de talla.
 * Las devoluciones (is_return) no mueven stock: el producto se queda con el cliente (Fran §7).
 * Tarea 4: la variante (talla, color) se mueve en su fila de inventory_variants, además del total.
 */
class OrderStock
{
    public const REFERENCE = 'Order';
    /** Pieza defectuosa que la agencia retira en un cambio (Fran §8). No cuenta como stock de la orden. */
    public const DEFECTIVE_REFERENCE = 'DefectivePickup';

    public function __construct(private VariantStock $variants)
    {
    }

    /**
     * Lleva el stock de la orden a lo que corresponde. Devuelve los movimientos que hizo.
     *
     * @return array<int, array{type:string, warehouse_id:int, product_id:int, variant_id:?int, quantity:int}>
     */
    public function sync(Order $order): array
    {
        // Logística propia (§16.1, §16.2.2): con la pieza fuera, en manos del rider, el stock no se mueve. Vuelve cuando
        // el operador recibe el retorno (Returns::receive), no cuando la orden cambia de estado
        if ($this->withRider($order)) {
            return [];
        }
        $status = Status::whereKey($order->status_id)->value('description');
        $held = $this->held($order);

        if ($this->releases($order, $status)) {
            $target = collect();
        } elseif (in_array($status, OrderStatus::DEDUCTION_STATUSES, true) || $held->isNotEmpty()) {
            $target = $this->target($order, $status, $held);
        } else {
            return [];
        }

        $ops = [];
        foreach ($target->keys()->merge($held->keys())->unique() as $key) {
            $delta = ($target[$key]['quantity'] ?? 0) - ($held[$key]['quantity'] ?? 0);
            if ($delta !== 0) {
                $row = $target[$key] ?? $held[$key];
                $ops[] = [
                    'type' => $delta > 0 ? 'out' : 'in',
                    'warehouse_id' => $row['warehouse_id'],
                    'product_id' => $row['product_id'],
                    'variant_id' => $row['variant_id'],
                    'quantity' => abs($delta),
                ];
            }
        }
        if (!$ops) {
            // S1 (dueño, 15/12/2026): volvió de la calle como novedad o reprogramado con su pieza apartada: «Por confirmar» (sin
            // moverla); al volver a salir o entregarse, se cierra o queda lo que el motorizado todavía debe. Revisión de la S1
            // (M2): lo que cierra corre aunque «Por devolver» esté apagado (abrir tarjetas nuevas, no: lo mira settleHolds)
            app(CustodyCases::class)->settleHolds($order, $status);
            // Revisión de la .224 («que nunca pase por alto eso»): sale a la calle o se entrega con su pieza ya apartada. Si es
            // una pieza que el motorizado todavía debía (el pedido la volvió a usar sin que la agencia la confirmara), se mira si
            // sale con el mismo motorizado (se quita sola) o con otro (falta una pieza). No mueve el stock.
            if (CustodyCases::enabled() && in_array($status, [...HoldRelease::STREET, OrderStatus::ENTREGADO], true)) {
                app(CustodyCases::class)->settleOwed($order, $status);
            }
            // P1S2 (P1): la pieza que quedó en «Falta» se aparta del estante (no se vende) hasta que decida el dueño
            app(CustodyCases::class)->holdShorts($order);

            return [];
        }

        // Primero lo que vuelve y después lo que sale: si cambió la agencia, se lee como un traslado
        usort($ops, fn ($a, $b) => ($a['type'] === 'out') <=> ($b['type'] === 'out'));
        // .202: lo que salió con el motorizado no vuelve a la venta solo: queda «Por devolver» en su agencia hasta que ella
        // confirme que llegó. Y si el pedido vuelve a salir, usa su misma pieza
        $custody = CustodyCases::enabled() ? app(CustodyCases::class) : null;
        $departure = $custody && in_array('in', array_column($ops, 'type'), true) ? $custody->departure($order) : null;
        $left = $departure !== null;
        $why = $left ? $this->custodyWhy($order, $status) : '';
        DB::transaction(function () use ($order, $ops, $status, $custody, $left, $departure, $why) {
            foreach ($ops as $op) {
                if ($custody && $op['type'] === 'out') {
                    $custody->reclaim($order, $op['warehouse_id'], $op['product_id'], $op['variant_id'], $op['quantity']);
                }
                $this->move($order, $op, $status);
                if ($left && $op['type'] === 'in' && CustodyCases::agencyOf($op['warehouse_id'])) {
                    // Revisión de la S1 (A2 y M5): lo que la agencia ya confirmó en la bodega desde esta salida (su «Llegó» de
                    // «Por confirmar») vuelve directo a la venta; solo lo demás queda «Por devolver»
                    $back = min($op['quantity'], $custody->confirmedBack($order, $op['warehouse_id'], $op['product_id'], $op['variant_id'], $departure['at']));
                    $toReview = $op['quantity'] - $back;
                    if ($toReview > 0) {
                        $this->intoReview($op['warehouse_id'], $op['product_id'], $op['variant_id'], $toReview, "Por devolver: {$why} (pedido {$order->number_label}).");
                        $custody->open($order, $op['warehouse_id'], $op['product_id'], $op['variant_id'], $toReview, $why);
                    }
                }
            }
        });
        $this->log($order, $ops, $status);
        // S1: «Por confirmar» (se abre, se cierra o queda lo que el motorizado todavía debe). Revisión de la S1 (M2): también
        // con «Por devolver» apagado, para cerrar lo que ya estaba abierto
        app(CustodyCases::class)->settleHolds($order, $status);
        // Revisión de la .224: lo que el motorizado todavía debe de este pedido (la marca de reclaim): sigue, se quita o falta
        $custody?->settleOwed($order, $status);
        // P1S2 (P1): lo que quedó en «Falta» se aparta, ya con el pedido movido (la pieza que la agencia dio por perdida y el
        // pedido vuelve a usar nace antes de que el pedido tome la suya)
        app(CustodyCases::class)->holdShorts($order);

        return $ops;
    }

    /**
     * Al entregarse un cambio, la agencia se queda con la pieza que retiró. Entra a su almacén como
     * defectuosa (defective_stock): existe físicamente, pero no se puede vender hasta revisarla.
     * .249 (inventario-3 y negocio-6; dueño, 14/12/2026): entra con la talla que devolvió el cliente
     * (returned_variant_id). Los cambios de antes no la tienen: ahí la vendedora creaba el cambio y después le cambiaba la
     * talla a la línea, así que entra con la que compró el cliente (la de ese producto en la orden original, si tiene una sola;
     * si no, la de la línea). Si el cambio fue por talla y ESA línea cambió de talla, la pieza está buena: vuelve a la venta en
     * ese momento, como con «Revisar» (DefectiveReview, con su propia nota), y los pedidos de esa agencia en «Sin Stock» que
     * ahora alcanzan siguen. Con «Por devolver» encendido queda «Por devolver» hasta que la agencia la confirme (y al
     * confirmarla vuelve a la venta: CustodyCases::restocksOnArrival). Por defecto, por «No era lo que esperaba», por otro
     * motivo, sin motivo (los de antes) o una línea que no cambió de talla (agregada o vuelta a su talla después), queda en
     * revisión como siempre.
     */
    public function intakeDefective(Order $order): int
    {
        if (!$order->is_exchange) {
            return 0;
        }
        $done = InventoryMovement::where('reference_type', self::DEFECTIVE_REFERENCE)
            ->where('reference_id', $order->id)->exists();
        if ($done) {
            return 0;
        }

        $held = $this->held($order);
        $fallback = $order->resolveStockWarehouseId();
        $bySize = $order->exchange_reason === ReturnReasons::SIZE;
        $count = 0;
        $sizeCount = 0;
        $toCustody = 0;
        $restocked = [];

        DB::transaction(function () use ($order, $held, $fallback, $bySize, &$count, &$sizeCount, &$toCustody, &$restocked) {
            // Todas las columnas: los esquemas de antes (sin returned_variant_id) se leen igual
            foreach ($order->products()->get() as $line) {
                $qty = (int) $line->quantity;
                $warehouseId = $held->firstWhere('product_id', $line->product_id)['warehouse_id'] ?? $fallback;
                if ($qty <= 0 || !$warehouseId) {
                    continue;
                }
                // La talla que devolvió el cliente (en un cambio de talla, la de antes; no la que se llevó)
                $returnedId = $line->getAttribute('returned_variant_id') ? (int) $line->getAttribute('returned_variant_id') : null;
                $variantId = $returnedId ?? $this->boughtVariant($order, (int) $line->product_id) ?? ($line->variant_id ? (int) $line->variant_id : null);
                // Por talla solo la línea que de verdad cambió de talla: la que devuelve es una y la que se lleva, otra
                $lineBySize = $bySize && $returnedId !== null && $line->variant_id && $returnedId !== (int) $line->variant_id;
                $size = $variantId ? ProductVariant::whereKey($variantId)->value('title') : null;
                $size ??= trim((string) $line->size) ?: null;
                $inv = $this->lockedInventory($warehouseId, $line->product_id);
                DB::table('inventories')->where('id', $inv->id)->update([
                    'quantity' => $inv->quantity + $qty,
                    'defective_stock' => $inv->defective_stock + $qty,
                    'updated_at' => now(),
                ]);
                if ($variantId) {
                    $this->variants->add($warehouseId, (int) $line->product_id, $variantId, $qty, $qty);
                }
                InventoryMovement::create([
                    'product_id' => $line->product_id,
                    'variant_id' => $variantId,
                    'from_warehouse_id' => null,
                    'to_warehouse_id' => $warehouseId,
                    'quantity' => $qty,
                    'size' => $size,
                    'movement_type' => 'in',
                    'status' => 'completed',
                    'reference_type' => self::DEFECTIVE_REFERENCE,
                    'reference_id' => $order->id,
                    'user_id' => Auth::id(),
                    'notes' => $lineBySize
                        ? "Pieza que el cliente devolvió por talla en el cambio {$order->number_label}: vuelve a la venta"
                        : "Pieza retirada en el cambio {$order->number_label}: defectuosa, pendiente de revisión",
                ]);
                // .202: la pieza que retira el motorizado también tiene que llegar a la agencia: queda «Por devolver»
                if (CustodyCases::enabled() && CustodyCases::agencyOf((int) $warehouseId)) {
                    app(CustodyCases::class)->open($order, (int) $warehouseId, (int) $line->product_id, $variantId,
                        $qty, $lineBySize ? 'Pieza que el cliente devolvió por talla' : 'Pieza defectuosa que se retiró en el cambio', 'exchange');
                    $toCustody += $qty;
                } elseif ($lineBySize) {
                    // .249: por talla está buena: vuelve a la venta ya, como con «Revisar» (en los lotes vuelve la pieza en
                    // revisión más vieja de esa talla, como siempre)
                    $result = app(DefectiveReview::class)->resolve((int) $warehouseId, (int) $line->product_id,
                        $variantId ? ProductVariant::find($variantId) : null, $qty, 'restock', '',
                        "Pieza que el cliente devolvió por talla en el cambio {$order->number_label}: {qty} de {what} vuelve a la venta.");
                    if ($result['ok']) {
                        $restocked[(int) $line->product_id . '|' . (int) $warehouseId] = [(int) $line->product_id, (int) $warehouseId];
                    } else {
                        report(new \RuntimeException("Cambio {$order->number_label}: la pieza por talla no volvió a la venta: {$result['message']}"));
                    }
                }
                $count += $qty;
                $sizeCount += $lineBySize ? $qty : 0;
            }
        });

        // Lo vendible subió: los pedidos de esa agencia que esperaban este producto en «Sin Stock» pueden seguir
        foreach ($restocked as [$productId, $warehouseId]) {
            try {
                app(\App\Services\InventoryService::class)->recheckStock($productId, $warehouseId, false);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        if ($count > 0) {
            $review = $count - $sizeCount;
            $this->activity($order, match (true) {
                $sizeCount === 0 => "Stock: la agencia retiró {$count} pieza(s) defectuosa(s); quedan en su almacén como pendientes de revisión.",
                $review > 0 => "Stock: la agencia retiró {$count} pieza(s): {$sizeCount} que el cliente devolvió por talla "
                    . ($toCustody > 0 ? 'quedan «Por devolver» y al confirmarlas vuelven a la venta' : 'vuelven a la venta en su talla')
                    . "; {$review} no cambiaron de talla y quedan como pendientes de revisión.",
                $toCustody > 0 => "Stock: la agencia retiró {$count} pieza(s) que el cliente devolvió por talla; quedan «Por devolver»; al confirmarlas vuelven a la venta.",
                default => "Stock: la agencia retiró {$count} pieza(s) que el cliente devolvió por talla; vuelven a la venta en su talla.",
            });
        }

        return $count;
    }

    /**
     * .249 (revisión): la talla que compró el cliente de ese producto, para un cambio de antes (sin returned_variant_id).
     * Antes, para cambiar la talla, la vendedora creaba el cambio con la talla de la orden y después se la cambiaba a la línea:
     * la línea dice la talla nueva, pero lo que vuelve es lo que el cliente compró. Es la talla de ese producto en la orden
     * original si tiene una sola; si tiene varias (o ninguna), null y se usa la de la línea, como antes.
     */
    private function boughtVariant(Order $order, int $productId): ?int
    {
        if (!$order->parent_order_id) {
            return null;
        }
        $variants = DB::table('order_products')->where('order_id', $order->parent_order_id)->where('product_id', $productId)
            ->where('quantity', '>', 0)->pluck('variant_id')->unique()->values();

        return $variants->count() === 1 && $variants->first() ? (int) $variants->first() : null;
    }

    /**
     * Logística propia (§16.1 puntos 4 a 7, §16.2.2 puntos 7 y 8; R5): el retorno de una orden cancelada o rechazada llega
     * al centro y queda EN REVISIÓN (defective_stock): está físicamente, pero no se vende hasta que administración lo
     * apruebe. Son dos movimientos, como los que ya lee la contabilidad de lotes: el reingreso de la orden (vuelve a su
     * lote, con su costo, y la orden queda sin stock) y el "Pasa a revisión" (ReviewIntake: de disponible a revisión).
     *
     * @return array<int, array{warehouse_id:int, product_id:int, variant_id:?int, quantity:int}>
     */
    public function returnToReview(Order $order, string $why): array
    {
        $held = $this->held($order)->filter(fn ($h) => $h['quantity'] > 0)->values()->all();
        if (!$held) {
            return [];
        }
        DB::transaction(function () use ($order, $held, $why) {
            foreach ($held as $h) {
                $this->move($order, ['type' => 'in'] + $h, $why);
                $this->intoReview($h['warehouse_id'], $h['product_id'], $h['variant_id'], $h['quantity'],
                    "Pasa a revisión: {$h['quantity']} pieza(s). Motivo: retorno del rider por la orden {$order->number_label} ({$why}).");
            }
        });
        $total = array_sum(array_column($held, 'quantity'));
        $this->activity($order, "Stock: volvieron {$total} pieza(s) al centro como retorno ({$why}); quedan en revisión.", ['stock_moves' => $held]);

        return $held;
    }

    /**
     * .201 (dueño, 05/12/2026: "las piezas deberían ser liberadas lo más rápido posible para así poderse utilizar para
     * otros clientes"): la pieza que una orden tiene apartada vuelve al almacén de donde salió, aunque la orden siga en su
     * estado. Cuando la orden vuelva a salir, toma una pieza nueva (como cualquier otra). Solo lo que aparta de verdad: lo
     * que devolvió de más no se toca.
     *
     * @return array<int, array{warehouse_id:int, product_id:int, variant_id:?int, quantity:int}>
     */
    public function release(Order $order, string $why): array
    {
        if ($this->withRider($order)) {
            return [];
        }
        $held = $this->held($order)->filter(fn ($h) => $h['quantity'] > 0)->values()->all();
        if (!$held) {
            return [];
        }
        $status = Status::whereKey($order->status_id)->value('description');
        // .202: si la pieza salió con el motorizado, queda «Por devolver» en su agencia (no vuelve a la venta sola)
        $custody = CustodyCases::enabled() ? app(CustodyCases::class) : null;
        $left = $custody && $custody->leftWithRider($order) !== null;
        $custodyWhy = in_array($status, [...OrderStatus::RETURN_STATUSES, ...HoldRelease::NO_HOLD], true)
            ? $this->custodyWhy($order, $status) : 'Pasaron ' . HoldRelease::HOURS . ' horas sin entregarse';
        $toCustody = 0;
        DB::transaction(function () use ($order, $held, $status, $custody, $left, $custodyWhy, &$toCustody) {
            foreach ($held as $h) {
                $this->move($order, ['type' => 'in'] + $h, $status);
                if ($left && CustodyCases::agencyOf($h['warehouse_id'])) {
                    $this->intoReview($h['warehouse_id'], $h['product_id'], $h['variant_id'], $h['quantity'], "Por devolver: {$custodyWhy} (pedido {$order->number_label}).");
                    $custody->open($order, $h['warehouse_id'], $h['product_id'], $h['variant_id'], $h['quantity'], $custodyWhy);
                    $toCustody += $h['quantity'];
                }
            }
        });
        // Revisión de la .224: si el pedido tenía una pieza que el motorizado todavía debía y la suelta sin volver a salir, falta
        $custody?->settleOwed($order, $status);
        app(CustodyCases::class)->holdShorts($order); // P1S2 (P1): y se aparta
        $total = array_sum(array_column($held, 'quantity'));
        $this->activity($order, $toCustody > 0
            ? "Stock: {$toCustody} pieza(s) quedan «Por devolver» porque {$why}: el motorizado tiene que traerlas a la agencia. Cuando el pedido vuelva a salir, usa la misma."
            : "Stock: se soltaron {$total} pieza(s) porque {$why}. Vuelven a la venta en su almacén; cuando el pedido vuelva a salir, toma otra.",
            ['stock_moves' => array_map(fn ($h) => ['type' => 'in'] + $h, $held)]);

        return $held;
    }

    /**
     * .201 (punto cero): cierra lo que la orden tiene fuera SIN tocar el stock. Es para lo que una orden "aparta" pero no
     * está en el estante (un pedido cerrado de hace meses, una pieza que la agencia no tiene): queda el reingreso de la
     * orden (o su salida, si devolvió de más) y un ajuste que deja el total y la talla como estaban. Así el libro cuadra,
     * la orden queda sin nada apartado y los lotes no ven merma (un ajuste es una corrección).
     *
     * @return array<int, array{warehouse_id:int, product_id:int, variant_id:?int, quantity:int}>
     */
    public function closeWithoutAdding(Order $order, string $why): array
    {
        $held = $this->held($order)->values()->all();
        if (!$held) {
            return [];
        }
        DB::transaction(function () use ($order, $held, $why) {
            foreach ($held as $h) {
                $q = (int) $h['quantity'];
                $wh = (int) $h['warehouse_id'];
                $inv = $this->lockedInventory($wh, (int) $h['product_id']);
                $size = $h['variant_id'] ? ProductVariant::whereKey($h['variant_id'])->value('title') : null;
                $type = $q > 0 ? 'in' : 'out';
                InventoryMovement::create([
                    'product_id' => $h['product_id'],
                    'variant_id' => $h['variant_id'],
                    'size' => $size,
                    'from_warehouse_id' => $type === 'out' ? $wh : null,
                    'to_warehouse_id' => $type === 'in' ? $wh : null,
                    'quantity' => abs($q),
                    'movement_type' => $type,
                    'status' => 'completed',
                    'reference_type' => self::REFERENCE,
                    'reference_id' => $order->id,
                    'user_id' => Auth::id(),
                    'notes' => "Punto cero: se cierra lo que la orden {$order->number_label} " . ($q > 0 ? 'seguía apartando' : 'devolvió de más') . " ({$why}), sin cambiar el stock",
                ]);
                $old = (int) $inv->quantity + $q;
                $variants = [];
                if ($h['variant_id']) {
                    $vq = (int) DB::table('inventory_variants')->where('warehouse_id', $wh)->where('product_id', $h['product_id'])
                        ->where('variant_id', $h['variant_id'])->lockForUpdate()->value('quantity');
                    $variants[(int) $h['variant_id']] = [$vq + $q, $vq];
                }
                InventoryMovement::create([
                    'product_id' => $h['product_id'],
                    'variant_id' => $h['variant_id'],
                    'size' => $size,
                    'from_warehouse_id' => null,
                    'to_warehouse_id' => $wh,
                    'quantity' => abs($q),
                    'movement_type' => 'adjustment',
                    'status' => 'completed',
                    'reference_type' => PuntoCero::REFERENCE,
                    'reference_id' => $order->id,
                    'user_id' => Auth::id(),
                    'details' => ['old' => $old, 'new' => (int) $inv->quantity, 'variants' => $variants],
                    // El total no cambia: "(Old/New)" deja el libro en lo que ya había (como lo lee inventory:audit)
                    'notes' => "Punto cero: la orden {$order->number_label} ya no aparta; el stock queda como estaba. (Old: {$old}, New: {$inv->quantity})",
                ]);
            }
        });
        $this->activity($order, "Stock (punto cero): se cerró lo que el sistema creía apartado para este pedido ({$why}), sin sumarle nada al almacén.",
            ['stock_moves' => $held]);

        return $held;
    }

    /**
     * Pasa a revisión piezas que ya están en el almacén: siguen ahí, pero no se venden ni salen. El total no cambia: el ajuste
     * lleva "(Old/New)" con la misma cantidad, como lo lee inventory:audit, y el libro de lotes las pasa a "en revisión".
     */
    public function intoReview(int $warehouseId, int $productId, ?int $variantId, int $qty, string $notes): void
    {
        DB::transaction(function () use ($warehouseId, $productId, $variantId, $qty, $notes) {
            $inv = $this->lockedInventory($warehouseId, $productId);
            DB::table('inventories')->where('id', $inv->id)->update(['defective_stock' => $inv->defective_stock + $qty, 'updated_at' => now()]);
            if ($variantId) {
                $this->variants->add($warehouseId, $productId, $variantId, 0, $qty);
            }
            InventoryMovement::create([
                'product_id' => $productId,
                'variant_id' => $variantId,
                'size' => $variantId ? ProductVariant::whereKey($variantId)->value('title') : null,
                'from_warehouse_id' => null,
                'to_warehouse_id' => $warehouseId,
                'quantity' => $qty,
                'movement_type' => 'adjustment',
                'status' => 'completed',
                'reference_type' => DefectiveStockController::INTAKE_REFERENCE,
                'user_id' => Auth::id(),
                'notes' => "{$notes} (Old: {$inv->quantity}, New: {$inv->quantity})",
            ]);
        });
    }

    /**
     * La pieza apartada de un pedido llegó mala (dueño, 24/12/2026): pasa a revisión y el pedido toma otra. Si no hay, queda en «Sin
     * Stock». Uno programado para otro día no aparta: toma la suya cuando vuelva a salir.
     *
     * @return 'other'|'none'|null null: no le hacía falta otra
     */
    public function dropBad(Order $order, int $warehouseId, int $productId, ?int $variantId, int $qty): ?string
    {
        $status = Status::whereKey($order->status_id)->value('description');
        $n = min($qty, max(0, (int) ($this->held($order)[$this->key($warehouseId, $productId, $variantId)]['quantity'] ?? 0)));
        $op = ['warehouse_id' => $warehouseId, 'product_id' => $productId, 'variant_id' => $variantId, 'quantity' => $n];
        if ($n > 0) {
            $this->move($order, ['type' => 'in'] + $op, $status);
        }
        $this->intoReview($warehouseId, $productId, $variantId, $qty, "Llegó mala la pieza del pedido {$order->number_label}.");
        if ($n === 0) {
            app(\App\Services\InventoryService::class)->recheckStock($productId, $warehouseId, true);

            return null;
        }
        if ($order->is_return || in_array($status, [...OrderStatus::RETURN_STATUSES, ...HoldRelease::NO_HOLD, OrderStatus::ENTREGADO, OrderStatus::SIN_STOCK], true)) {
            return null;
        }
        $inv = $this->lockedInventory($warehouseId, $productId);
        $free = (int) $inv->quantity - (int) $inv->defective_stock;
        if ($variantId) {
            $row = $this->variants->locked($warehouseId, $productId, $variantId);
            $free = min($free, (int) $row->quantity - (int) $row->defective_stock);
        }
        if ($free >= $n) {
            $this->move($order, ['type' => 'out'] + $op, $status);
            $this->activity($order, 'Stock: la pieza llegó mala y quedó en revisión; el pedido tomó otra.');

            return 'other';
        }
        $this->activity($order, 'Stock: la pieza llegó mala y quedó en revisión; no hay otra para este pedido.');
        app(\App\Services\InventoryService::class)->outOfStock($order, $productId, $warehouseId);

        return 'none';
    }

    /** .202: qué pasó con el pedido, en palabras, para la tarjeta «Por devolver». */
    private function custodyWhy(Order $order, ?string $status): string
    {
        return match (true) {
            $status === OrderStatus::CANCELADO => 'El pedido se canceló',
            $status === OrderStatus::RECHAZADO => 'Rechazado en la puerta',
            $status === OrderStatus::POR_APROBAR_RECHAZO => 'Rechazo por aprobar',
            $status === OrderStatus::PROGRAMADO_OTRO_DIA => 'Se reprogramó para ' . ($order->scheduled_for ? 'el ' . $order->scheduled_for->format('d/m') : 'otro día'),
            $status !== null && in_array($status, OrderStatus::RETURN_STATUSES, true) => "El pedido volvió a «{$status}»",
            default => 'Cambió la agencia, la talla o el producto del pedido',
        };
    }

    public function withRider(Order $order): bool
    {
        return $this->withRiderQuery([(int) $order->id])->exists();
    }

    /**
     * Lo mismo para varios pedidos de una vez (revisión de la .224: la barra de la agencia): los ids de los que están con un
     * rider de la logística propia.
     *
     * @param  list<int>  $orderIds
     * @return list<int>
     */
    public function withRiderMany(array $orderIds): array
    {
        return $orderIds ? $this->withRiderQuery($orderIds)->distinct()->pluck('order_id')->map(fn ($id) => (int) $id)->values()->all() : [];
    }

    /** La regla de withRider (una sola, para uno o varios pedidos). */
    private function withRiderQuery(array $orderIds)
    {
        return LogisticsOrder::whereIn('order_id', $orderIds)
            ->where(fn ($q) => $q->where(fn ($w) => $w->whereNotNull('departed_at')->whereNotNull('rider_id')->whereIn('status', LogisticsStatus::WITH_RIDER))
                // §14: mientras se busca reemplazo, el paquete sigue con el rider que tuvo la incidencia
                ->orWhere(fn ($w) => $w->whereNotNull('pickup_rider_id')->whereNotIn('status', LogisticsStatus::FINISHED)));
    }

    /**
     * En ese estado la orden no guarda ninguna pieza (la suelta si la tenía). .201: desde el punto cero, "Programado para otro
     * día" tampoco (HoldRelease::NO_HOLD).
     */
    public function releases(Order $order, ?string $status): bool
    {
        return $order->is_return || in_array($status, OrderStatus::RETURN_STATUSES, true)
            || (in_array($status, HoldRelease::NO_HOLD, true) && PuntoCero::done());
    }

    /**
     * Lo que la orden tiene fuera ahora, por almacén, producto y variante (salidas menos reingresos).
     * Un movimiento viejo sin variante se toma como de la variante de su línea, si el producto tiene una sola.
     *
     * @return Collection<string, array{warehouse_id:int, product_id:int, variant_id:?int, quantity:int}>
     */
    public function held(Order $order): Collection
    {
        $rows = InventoryMovement::where('reference_type', self::REFERENCE)
            ->where('reference_id', $order->id)
            ->whereIn('movement_type', ['out', 'in'])
            ->selectRaw("COALESCE(from_warehouse_id, to_warehouse_id) AS wh, product_id, variant_id, size, SUM(CASE WHEN movement_type = 'out' THEN quantity ELSE -quantity END) AS qty")
            ->groupBy('wh', 'product_id', 'variant_id', 'size')
            ->get();
        if ($rows->isEmpty()) {
            return collect();
        }

        $lineVariants = null;
        $held = collect();
        foreach ($rows as $row) {
            $variantId = $row->variant_id ? (int) $row->variant_id : null;
            if (!$variantId && trim((string) $row->size) !== '') {
                $variantId = ProductVariant::where('product_id', $row->product_id)->where('key', ProductVariant::keyFor($row->size))->value('id');
            }
            if (!$variantId && trim((string) $row->size) === '') {
                $lineVariants ??= $order->products()->get(['product_id', 'variant_id'])
                    ->groupBy('product_id')
                    ->map(fn ($lines) => $lines->pluck('variant_id')->unique()->values());
                $candidates = $lineVariants[$row->product_id] ?? collect();
                $variantId = $candidates->count() === 1 ? $candidates->first() : null;
            }
            $key = $this->key((int) $row->wh, (int) $row->product_id, $variantId);
            $current = $held[$key]['quantity'] ?? 0;
            $held[$key] = [
                'warehouse_id' => (int) $row->wh,
                'product_id' => (int) $row->product_id,
                'variant_id' => $variantId ? (int) $variantId : null,
                'quantity' => $current + (int) $row->qty,
            ];
        }

        return $held->filter(fn ($h) => $h['quantity'] !== 0);
    }

    /** Lo que la orden debería tener fuera: todos sus productos, en el almacén de su agencia. */
    private function target(Order $order, ?string $status, Collection $held): Collection
    {
        $default = $order->resolveStockWarehouseId();
        // Lo entregado ya salió: si después le cambian la agencia, su stock no se mueve de almacén
        $pinned = $status === OrderStatus::ENTREGADO && $held->isNotEmpty();

        $target = collect();
        foreach ($order->products()->get(['product_id', 'variant_id', 'quantity']) as $line) {
            $qty = (int) $line->quantity;
            $warehouseId = $pinned
                ? ($held->firstWhere('product_id', $line->product_id)['warehouse_id'] ?? $held->first()['warehouse_id'])
                : $default;
            if ($qty <= 0 || !$warehouseId) {
                continue;
            }
            $variantId = $line->variant_id ? (int) $line->variant_id : null;
            $key = $this->key($warehouseId, (int) $line->product_id, $variantId);
            $target[$key] = [
                'warehouse_id' => (int) $warehouseId,
                'product_id' => (int) $line->product_id,
                'variant_id' => $variantId,
                'quantity' => ($target[$key]['quantity'] ?? 0) + $qty,
            ];
        }

        return $target;
    }

    /** Aplica un movimiento: cambia el total y, si hay variante, su fila. Puede quedar en negativo para que se vea. */
    private function move(Order $order, array $op, ?string $status): void
    {
        $inv = $this->lockedInventory($op['warehouse_id'], $op['product_id']);
        $sign = $op['type'] === 'out' ? -1 : 1;
        DB::table('inventories')->where('id', $inv->id)->update([
            'quantity' => $inv->quantity + $sign * $op['quantity'],
            'updated_at' => now(),
        ]);
        if ($op['variant_id']) {
            $this->variants->add($op['warehouse_id'], $op['product_id'], $op['variant_id'], $sign * $op['quantity']);
        }

        InventoryMovement::create([
            'product_id' => $op['product_id'],
            'variant_id' => $op['variant_id'],
            'from_warehouse_id' => $op['type'] === 'out' ? $op['warehouse_id'] : null,
            'to_warehouse_id' => $op['type'] === 'in' ? $op['warehouse_id'] : null,
            'quantity' => $op['quantity'],
            'size' => $op['variant_id'] ? ProductVariant::whereKey($op['variant_id'])->value('title') : null,
            'movement_type' => $op['type'],
            'status' => 'completed',
            'reference_type' => self::REFERENCE,
            'reference_id' => $order->id,
            'user_id' => Auth::id(),
            'notes' => ($op['type'] === 'out' ? 'Salida' : 'Reingreso') . " por la orden {$order->number_label} ({$status})",
        ]);
    }

    private function lockedInventory(int $warehouseId, int $productId): Inventory
    {
        $inv = Inventory::where('warehouse_id', $warehouseId)->where('product_id', $productId)->lockForUpdate()->first();
        if (!$inv) {
            Inventory::create(['warehouse_id' => $warehouseId, 'product_id' => $productId, 'quantity' => 0]);
            $inv = Inventory::where('warehouse_id', $warehouseId)->where('product_id', $productId)->lockForUpdate()->first();
        }

        return $inv;
    }

    private function log(Order $order, array $ops, ?string $status): void
    {
        $products = Product::whereIn('id', array_column($ops, 'product_id'))->pluck('title', 'id');
        $variants = ProductVariant::whereIn('id', array_filter(array_column($ops, 'variant_id')))->pluck('title', 'id');
        $warehouses = DB::table('warehouses')->whereIn('id', array_column($ops, 'warehouse_id'))->pluck('name', 'id');
        $parts = array_map(function ($op) use ($products, $variants, $warehouses) {
            $what = "{$op['quantity']} × " . ($products[$op['product_id']] ?? "producto {$op['product_id']}")
                . ($op['variant_id'] ? ' (' . ($variants[$op['variant_id']] ?? "variante {$op['variant_id']}") . ')' : '');

            $where = $warehouses[$op['warehouse_id']] ?? "el almacén {$op['warehouse_id']}";

            return $op['type'] === 'out' ? "salió {$what} de {$where}" : "volvió {$what} a {$where}";
        }, $ops);

        $this->activity($order, 'Stock (' . ($status ?? 'sin estado') . '): ' . implode('; ', $parts) . '.', ['stock_moves' => $ops]);
    }

    private function activity(Order $order, string $description, array $properties = []): void
    {
        try {
            OrderActivityLog::create([
                'order_id' => $order->id,
                'user_id' => Auth::id(),
                'action' => 'stock_movement',
                'description' => $description,
                'properties' => $properties,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function key(int $warehouseId, int $productId, ?int $variantId): string
    {
        return "{$warehouseId}|{$productId}|" . ($variantId ?: 0);
    }
}
