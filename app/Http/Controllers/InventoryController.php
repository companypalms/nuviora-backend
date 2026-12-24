<?php

namespace App\Http\Controllers;

use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class InventoryController extends Controller
{
    // Inventario general (Admin / Gerente)
    public function index(Request $request)
    {
        $role = Auth::user()->role?->description;

        if (!in_array($role, ['Admin', 'Gerente', 'Master', 'Agencia'])) {
            return response()->json([
                'status'  => false,
                'message' => 'No autorizado'
            ], 403);
        }

        $query = \App\Models\Inventory::with(['product.variants', 'warehouse']);
        // Tarea 4: stock por variante (talla, color) de cada fila, y lo que quedó sin variante
        $variantStock = app(\App\Services\Inventory\VariantStock::class);
        $breakdown = $variantStock->breakdown();

        if ($role === 'Agencia') {
            $query->whereHas('warehouse', function ($q) {
                $q->where('user_id', '=', Auth::id());
            });
        }

        if ($request->has('main') && $request->main === 'true') {
            $query->whereHas('warehouse', function ($q) {
                $q->where('is_main', '=', true);
            });
        }

        $rawInventory = $query->get();
        // S10 «a ciegas»: lo que la agencia tiene por contar (lo que le llega, su conteo abierto, la pregunta de un número) va sin
        // números; el dueño y los demás roles ven todo
        $blind = $role === 'Agencia' ? \App\Services\Inventory\Blind::products((int) Auth::id()) : [];
        $hide = fn (array $row) => in_array((int) $row['product_id'], $blind, true) ? \App\Services\Inventory\Blind::mask($row) : $row + ['blind' => false];
        // Módulo 5 (§15): "En tránsito" solo aparece cuando de verdad hay algo en camino
        $transitId = \App\Models\Warehouse::transitId();
        $badId = (int) (\App\Services\Inventory\BadPieces::place()?->id ?? 0); // «Piezas malas»: igual
        $rawInventory = $rawInventory->reject(fn ($inv) => in_array((int) $inv->warehouse_id, [$transitId, $badId], true) && (int) $inv->quantity === 0)->values();

        if ($request->has('overview') && $request->overview === 'true') {
            $allProducts = \App\Models\Product::with('variants')->get();

            $flattened = [];
            $processedProductIds = [];
            // .202: lo «Por devolver» de cada almacén (está en revisión hasta que la agencia confirme que llegó)
            // Revisión de la P1S2 (trampa 6a): la agencia, sin lo apartado por una «Falta» (eso es del dueño)
            $toReturn = \App\Services\Inventory\CustodyCases::openByStock($role !== 'Agencia');

            // 1. Process existing inventories
            foreach ($rawInventory as $inv) {
                if (!$inv->product) continue;
                
                $flattened[] = $hide([
                    'product_id'   => $inv->product_id,
                    'product'      => $inv->product,
                    'warehouse_id' => $inv->warehouse_id,
                    'warehouse'    => $inv->warehouse ? $inv->warehouse->toArray() : null,
                    'quantity'     => (int) $inv->quantity,
                    'defective_stock' => (int) $inv->defective_stock,
                    'to_return'    => (int) ($toReturn["{$inv->warehouse_id}|{$inv->product_id}"] ?? 0),
                ] + $variantStock->present((int) $inv->quantity, $inv->product->variants, $breakdown->get("{$inv->warehouse_id}|{$inv->product_id}")));
                $processedProductIds[] = $inv->product_id;
            }

            // 2. Add products that have NO inventory record
            $processedProductIds = array_unique($processedProductIds);
            foreach ($allProducts as $p) {
                if (!in_array($p->id, $processedProductIds)) {
                    // S10: un producto que la agencia nunca tuvo y le viene en camino dice «Por contar», no «0»
                    $flattened[] = $hide([
                        'product_id'   => $p->id,
                        'product'      => $p,
                        'warehouse_id' => 0,
                        'warehouse'    => [
                            'name' => 'Sin Stock (General)',
                            'code' => 'N/A'
                        ],
                        'quantity'     => 0,
                        'defective_stock' => 0,
                    ] + $variantStock->present(0, $p->variants, null));
                }
            }

            return response()->json([
                'status' => true,
                'data'   => $flattened,
            ]);
        }

        // Revisión de la S10 (trampa 4; ya pasaba antes): la agencia, también aquí, solo lo de sus bodegas (si no, veía el stock de
        // todas, y «En tránsito» decía cuántas piezas le vienen a otra)
        $rawInventory = \App\Models\Inventory::with(['product.variants', 'warehouse'])
            ->when($role === 'Agencia', fn ($q) => $q->whereHas('warehouse', fn ($w) => $w->where('user_id', '=', Auth::id())))
            ->get();
        $allProducts = Product::with('variants')->get();
        $processedProductIds = [];
        $mappedInventory = [];

        // 1. Procesar registros existentes
        foreach ($rawInventory as $inv) {
            $mappedInventory[] = $hide([
                'id'              => $inv->id,
                'inventory_id'    => $inv->id,
                'product_id'      => $inv->product_id,
                'product'         => $inv->product,
                'name'            => $inv->product?->name ?? 'Sin nombre',
                'sku'             => $inv->product?->sku ?? 'S/SKU',
                'stock_available' => $inv->quantity,
                'warehouse_name'  => $inv->warehouse?->name ?? 'N/A',
            ] + $variantStock->present((int) $inv->quantity, $inv->product?->variants ?? collect(), $breakdown->get("{$inv->warehouse_id}|{$inv->product_id}")));
            $processedProductIds[] = $inv->product_id;
        }

        // 2. Añadir productos sin inventario para que salgan en los tests
        foreach ($allProducts as $p) {
            if (!in_array($p->id, $processedProductIds)) {
                $mappedInventory[] = [
                    'id'              => 0,
                    'inventory_id'    => 0,
                    'product_id'      => $p->id,
                    'product'         => $p,
                    'name'            => $p->title ?? $p->name ?? 'Sin nombre',
                    'sku'             => $p->sku ?? 'S/SKU',
                    'stock_available' => 0,
                    'warehouse_name'  => 'Sin Stock',
                ] + $variantStock->present(0, $p->variants, null);
            }
        }

        // 3. Ordenar alfabéticamente por nombre
        usort($mappedInventory, function($a, $b) {
            return strcasecmp($a['name'], $b['name']);
        });

        return response()->json([
            'status' => true,
            'data'   => $mappedInventory,
        ]);
    }

    // Stock personal del repartidor (se puede usar después)
    public function myStock(Request $request)
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();
        $role = $user->role?->description;

        if ($role !== 'Repartidor') {
            return response()->json([
                'status'  => false,
                'message' => 'Solo repartidores pueden ver su stock personal',
            ], 403);
        }

        // Movimientos que afectan al repartidor
        $movs = $user->stockMovements()
            ->with('product')
            ->get();

        $grouped = $movs->groupBy('product_id')->map(function ($items, $productId) {
            $product = $items->first()->product;

            $in = $items->whereIn('type', ['ASSIGN'])->sum('quantity');
            $out = $items->whereIn('type', ['RETURN', 'SALE'])->sum('quantity');

            return [
                'product_id' => $productId,
                'name'       => $product->name,
                'sku'        => $product->sku,
                'stock'      => $in - $out,
            ];
        })->values();

        return response()->json([
            'status' => true,
            'data'   => $grouped,
        ]);
    }
}
