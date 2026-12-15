<?php

namespace App\Http\Controllers;

use App\Models\Warehouse;
use App\Models\WarehouseType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;

class WarehouseController extends Controller
{
    /**
     * Display a listing of warehouses
     */
    public function index(Request $request)
    {
        $query = Warehouse::with(['warehouseType', 'user'])
            ->withCount('inventories as total_products_unique')
            ->withSum('inventories as total_items_stock', 'quantity');

        // 🔒 RESTRICT AGENCY TO OWN WAREHOUSE
        $user = Auth::user();
        if ($user->role?->description === 'Agencia') {
            $query->where('user_id', $user->id);
        }

        // Filter by active status
        if ($request->has('active')) {
            $query->where('is_active', $request->boolean('active'));
        }

        // Filter by warehouse type
        if ($request->has('type_id')) {
            $query->where('warehouse_type_id', $request->type_id);
        }

        // Filter by warehouse type code
        if ($request->has('type_code')) {
            $query->whereHas('warehouseType', function ($q) use ($request) {
                $q->where('code', $request->type_code);
            });
        }
        
        // Search by name or code or user name
        if ($request->filled('q')) {
            $term = $request->q;
            $query->where(function($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")
                  ->orWhere('code', 'like', "%{$term}%")
                  ->orWhereHas('user', function($qu) use ($term){
                      $qu->where('names', 'like', "%{$term}%")
                         ->orWhere('surnames', 'like', "%{$term}%");
                  });
            });
        }

        $warehouses = $query->get();
        // S10 «a ciegas»: con algo por contar, la agencia no ve el total de su bodega (total menos lo que sí ve = lo que no ve)
        if ($user->role?->description === 'Agencia' && \App\Services\Inventory\Blind::products((int) $user->id) !== []) {
            $warehouses->each(fn ($w) => $w->setAttribute('total_items_stock', null));
        }

        return response()->json([
            'success' => true,
            'data' => $warehouses,
        ]);
    }

    /**
     * Store a newly created warehouse
     */
    public function store(Request $request)
    {
        $user = Auth::user();
        if ($user->role?->description === 'Agencia') {
             return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $validator = Validator::make($request->all(), [
            'warehouse_type_id' => 'required|exists:warehouse_types,id',
            'user_id' => 'nullable|exists:users,id',
            'code' => 'required|string|max:50|unique:warehouses,code',
            'name' => 'required|string|max:100',
            'description' => 'nullable|string',
            'location' => 'nullable|string',
            'is_active' => 'boolean',
            'is_main' => 'boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $warehouse = \Illuminate\Support\Facades\DB::transaction(function () use ($validator) {
            $warehouse = Warehouse::create($validator->validated());
            $this->onlyOneMain($warehouse);

            return $warehouse;
        });
        $this->audit('warehouse_created', $warehouse, null);

        return response()->json([
            'success' => true,
            'message' => 'Warehouse created successfully',
            'data' => $warehouse->load(['warehouseType', 'user']),
        ], 201);
    }

    /**
     * Display the specified warehouse
     */
    public function show($id)
    {
        $warehouse = Warehouse::with('warehouseType')->findOrFail($id);

        // 🔒 CHECK ACCESS
        $user = Auth::user();
        if ($user->role?->description === 'Agencia' && $warehouse->user_id !== $user->id) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        return response()->json([
            'success' => true,
            'data' => $warehouse,
        ]);
    }

    /**
     * Update the specified warehouse
     */
    public function update(Request $request, $id)
    {
        // .200: solo el Admin (la ruta ya lo exige). Antes la agencia podía cambiarle el dueño, apagarlo o volverlo principal
        $warehouse = Warehouse::findOrFail($id);
        $before = $warehouse->only(self::AUDITED);

        $validator = Validator::make($request->all(), [
            'warehouse_type_id' => 'sometimes|exists:warehouse_types,id',
            'user_id' => 'nullable|exists:users,id',
            'code' => 'sometimes|string|max:50|unique:warehouses,code,' . $id,
            'name' => 'sometimes|string|max:100',
            'description' => 'nullable|string',
            'location' => 'nullable|string',
            'is_active' => 'boolean',
            'is_main' => 'boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($warehouse, $validator) {
            $warehouse->update($validator->validated());
            $this->onlyOneMain($warehouse);
        });
        $this->audit('warehouse_updated', $warehouse, $before);

        return response()->json([
            'success' => true,
            'message' => 'Warehouse updated successfully',
            'data' => $warehouse->load(['warehouseType', 'user']),
        ]);
    }

    /**
     * Remove the specified warehouse
     */
    public function destroy($id)
    {
        $warehouse = Warehouse::findOrFail($id);
        
        // 🔒 CHECK ACCESS
        $user = Auth::user();
        // Prevent agency from deleting warehouses
        if ($user->role?->description === 'Agencia') {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        // Prevent deletion of main warehouse
        if ($warehouse->is_main) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete the main warehouse',
            ], 403);
        }

        // Check if warehouse has inventory
        if ($warehouse->inventories()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot delete warehouse with existing inventory',
            ], 403);
        }

        $before = $warehouse->only(self::AUDITED);
        $warehouse->delete();
        \App\Models\InventoryAuditLog::record('warehouse_deleted', 'warehouse', (int) $id, $before, null);

        return response()->json([
            'success' => true,
            'message' => 'Warehouse deleted successfully',
        ]);
    }

    /** .200: lo que queda en la Auditoría de cada cambio de un almacén (Reabastecimiento › Auditoría). */
    private const AUDITED = ['name', 'code', 'warehouse_type_id', 'user_id', 'is_main', 'is_active', 'location', 'description'];

    /** .200: un solo almacén principal. Al marcar uno, los demás dejan de serlo (antes podían quedar varios). */
    private function onlyOneMain(Warehouse $warehouse): void
    {
        if ($warehouse->is_main) {
            Warehouse::whereKeyNot($warehouse->id)->where('is_main', true)->update(['is_main' => false]);
        }
    }

    private function audit(string $action, Warehouse $warehouse, ?array $before): void
    {
        $after = $warehouse->fresh()?->only(self::AUDITED);
        if ($before !== null && $before == $after) {
            return;
        }
        \App\Models\InventoryAuditLog::record($action, 'warehouse', $warehouse->id, $before, $after);
    }

    /**
     * Get inventory for a specific warehouse
     */
    public function inventory(Request $request, $id)
    {
        $warehouse = Warehouse::findOrFail($id);

        // 🔒 CHECK ACCESS
        $user = Auth::user();
        if ($user->role?->description === 'Agencia' && $warehouse->user_id !== $user->id) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $query = $warehouse->inventories()->with('product.variants');

        if ($request->has('product_id')) {
            $query->where('product_id', $request->product_id);
        }

        // Tarea 4: cada fila lleva su stock por variante y lo que quedó sin variante
        $variantStock = app(\App\Services\Inventory\VariantStock::class);
        $breakdown = $variantStock->breakdown([$warehouse->id]);
        // S10 «a ciegas»: lo que la agencia tiene por contar va sin números
        $blind = $user->role?->description === 'Agencia' ? \App\Services\Inventory\Blind::products((int) $user->id) : [];
        $inventory = $query->get()->map(function ($inv) use ($variantStock, $breakdown, $blind) {
            $extra = $variantStock->present((int) $inv->quantity, $inv->product?->variants ?? collect(), $breakdown->get("{$inv->warehouse_id}|{$inv->product_id}"));
            $extra = in_array((int) $inv->product_id, $blind, true)
                ? \App\Services\Inventory\Blind::mask($extra + ['quantity' => $inv->quantity, 'defective_stock' => $inv->defective_stock])
                : $extra + ['blind' => false];
            foreach ($extra as $key => $value) {
                $inv->setAttribute($key, $value);
            }

            return $inv;
        });

        $currentStock = 0;
        $currentVariants = [];
        if ($request->has('product_id')) {
            $currentStock = $inventory->first()?->quantity ?? 0;
            $currentVariants = $inventory->first()?->variants_stock ?? [];
        }

        return response()->json([
            'success' => true,
            'warehouse' => $warehouse,
            'inventory' => $inventory,
            'current_stock' => $currentStock,
            'current_variants' => $currentVariants,
        ]);
    }
    /**
     * Get all warehouse types
     */
    public function getTypes()
    {
        $types = WarehouseType::all();
        return response()->json([
            'success' => true,
            'data' => $types
        ]);
    }
}
