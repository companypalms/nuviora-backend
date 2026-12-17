<?php

namespace App\Http\Controllers;

use App\Models\InventoryMovement;
use App\Services\Agencies\AgencyPrivacy;
use App\Services\InventoryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Exception;

class InventoryMovementController extends Controller
{
    protected $inventoryService;

    public function __construct(InventoryService $inventoryService)
    {
        $this->inventoryService = $inventoryService;
    }

    /**
     * Quién puede mover stock a mano. .200 (dueño, 05/12/2026: "solo yo"): solo el Admin. Antes también el Gerente, el
     * Master y la agencia en su almacén (la pantalla no se lo mostraba, pero el servidor lo dejaba). La agencia corrige su
     * stock con el conteo; el centro de la logística propia, con «Solicitar ajuste».
     *
     * @return bool|string true si puede; si no, el mensaje
     */
    private function validateOwnership($warehouseId)
    {
        $user = \Illuminate\Support\Facades\Auth::user();
        if (!$user) return 'Usuario no autenticado';

        if ($user->role?->description === 'Admin') {
            return true;
        }

        return '⛔ Solo el dueño (Admin) mueve stock a mano.';
    }

    /**
     * Display a listing of inventory movements
     */
    public function index(Request $request)
    {
        // .266: para la agencia, de las bodegas solo hace falta saber de quién son (su ficha no viaja: AgencyPrivacy::movement)
        $isAgency = AgencyPrivacy::isAgency(\Illuminate\Support\Facades\Auth::user());
        $query = InventoryMovement::with($isAgency ? ['product', 'fromWarehouse:id,name,user_id', 'toWarehouse:id,name,user_id']
            : ['product', 'fromWarehouse', 'toWarehouse', 'user']);

        // Filter by product
        if ($request->has('product_id')) {
            $query->where('product_id', $request->product_id);
        }

        // Filter by warehouse (from or to)
        if ($request->has('warehouse_id')) {
            $query->where(function ($q) use ($request) {
                $q->where('from_warehouse_id', $request->warehouse_id)
                  ->orWhere('to_warehouse_id', $request->warehouse_id);
            });
        }

        // 🔒 RESTRICT AGENCY TO OWN WAREHOUSE MOVEMENTS
        $user = \Illuminate\Support\Facades\Auth::user();
        if ($user->role?->description === 'Agencia') {
            $query->where(function($q) use ($user) {
                $q->whereHas('fromWarehouse', function($qw) use ($user) {
                    $qw->where('user_id', $user->id);
                })->orWhereHas('toWarehouse', function($qw) use ($user) {
                    $qw->where('user_id', $user->id);
                });
            });
            // .266 (revisión): por una bodega que no es suya no responde nada, sea cual sea (el principal, otra agencia o una que no
            // existe). Si no, con el filtro distinguía qué movimientos vienen del principal y cuáles de otra agencia
            if ($request->has('warehouse_id') && !in_array((int) $request->warehouse_id, AgencyPrivacy::ownWarehouses((int) $user->id), true)) {
                $query->whereRaw('1 = 0');
            }
        }

        // S10 «a ciegas»: la agencia no ve los movimientos de lo que tiene por contar (con ellos podría sacar el número)
        if ($user->role?->description === 'Agencia' && ($blind = \App\Services\Inventory\Blind::products((int) $user->id)) !== []) {
            $query->whereNotIn('product_id', $blind);
        }

        // Filter by date range
        if ($request->has('from_date')) {
            $query->whereDate('created_at', '>=', $request->from_date);
        }
        if ($request->has('to_date')) {
            $query->whereDate('created_at', '<=', $request->to_date);
        }

        // Filter by status (Fase 4)
        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        // Filter by movement_type
        if ($request->has('movement_type')) {
            $query->where('movement_type', $request->movement_type);
        }

        // Order by most recent
        $query->orderBy('created_at', 'desc');

        // Pagination
        $perPage = $request->get('per_page', 15);
        $movements = $query->paginate($perPage);
        if ($isAgency) {
            $movements = $this->forAgency($movements, (int) $user->id);
        }

        return response()->json([
            'success' => true,
            'data' => $movements,
        ]);
    }

    /**
     * .266 (dueño, 17/12/2026: «las agencias no deben poder ver ningún dato de otra agencia… ni de mis proveedores»): la página
     * del «Historial» como la ve la agencia. Desde / Hacia: su bodega con su nombre, «En tránsito» o «Almacén de Nuviora»;
     * Usuario: solo el nombre (otra agencia, «Nuviora»); Notas de un traslado o una compra: solo su número.
     */
    private function forAgency(\Illuminate\Pagination\LengthAwarePaginator $page, int $agencyId): \Illuminate\Pagination\LengthAwarePaginator
    {
        $own = AgencyPrivacy::ownWarehouses($agencyId);
        $transit = AgencyPrivacy::transitId();
        $names = AgencyPrivacy::userNames($agencyId, $page->getCollection()->pluck('user_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all());

        $foreign = AgencyPrivacy::foreignNames($agencyId);

        return $page->through(fn (InventoryMovement $m) => AgencyPrivacy::movement($m, $own, $transit, $names, $foreign));
    }

    /**
     * Display a specific movement
     */
    public function show($id)
    {
        $movement = InventoryMovement::with(['product', 'fromWarehouse', 'toWarehouse', 'user'])
            ->findOrFail($id);

        // 🔒 CHECK ACCESS
        $user = \Illuminate\Support\Facades\Auth::user();
        if ($user->role?->description === 'Agencia') {
            $canView = false;
            if ($movement->fromWarehouse && $movement->fromWarehouse->user_id === $user->id) $canView = true;
            if ($movement->toWarehouse && $movement->toWarehouse->user_id === $user->id) $canView = true;
            
            if (!$canView) {
                return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
            }
            // S10 «a ciegas»
            if (in_array((int) $movement->product_id, \App\Services\Inventory\Blind::products((int) $user->id), true)) {
                return response()->json(['success' => false, 'message' => 'Ese producto está por contar: lo vuelves a ver cuando lo cuentes y lo firmes.'], 403);
            }

            // .266: como en el «Historial» (forAgency), sin nada de la otra bodega ni de otra agencia
            return response()->json([
                'success' => true,
                'data' => AgencyPrivacy::movement($movement, AgencyPrivacy::ownWarehouses((int) $user->id), AgencyPrivacy::transitId(),
                    AgencyPrivacy::userNames((int) $user->id, $movement->user_id ? [(int) $movement->user_id] : []), AgencyPrivacy::foreignNames((int) $user->id)),
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => $movement,
        ]);
    }

    /**
     * Transfer stock between warehouses
     */
    public function transfer(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'product_id' => 'required|exists:products,id',
            'from_warehouse_id' => 'required|exists:warehouses,id',
            'to_warehouse_id' => 'required|exists:warehouses,id|different:from_warehouse_id',
            'quantity' => 'required|integer|min:1',
            'notes' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        // 🔒 SECURITY CHECK
        $checkFrom = $this->validateOwnership($request->from_warehouse_id);
        if ($checkFrom !== true) return response()->json(['success' => false, 'message' => $checkFrom], 403);

        // Si es Agencia, NO permitimos mover stock HACIA almacenes ajenos (a menos que sea devolución al central, lógica pendiente)
        // Por ahora lo dejamos simple: validar origen.

        // Módulo 5 (§15, R2): el traslado ya no es inmediato. Sale del origen y queda "En tránsito" hasta que se marca
        // "Recibido"; recién ahí entra al destino.
        try {
            $transfers = app(\App\Services\Inventory\InventoryTransfers::class);
            $transfer = $transfers->create(
                (int) $request->from_warehouse_id,
                (int) $request->to_warehouse_id,
                $transfers->linesFor((int) $request->product_id, (int) $request->quantity, $this->variantsFrom($request)),
                $request->notes
            );

            return response()->json([
                'success' => true,
                // Revisión de la S10 (fidelidad 2): hacia una agencia encendida, entra cuando ella lo cuenta y lo firma
                'message' => 'Traslado en camino. ' . InventoryTransferController::arrivesWhen($transfer),
                'transfer' => $transfer->toPayload(),
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['success' => false, 'message' => collect($e->errors())->flatten()->first()], 422);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Add stock to warehouse (incoming)
     */
    public function stockIn(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'product_id' => 'required|exists:products,id',
            'to_warehouse_id' => 'required|exists:warehouses,id',
            'quantity' => 'required|integer|min:1',
            'notes' => 'nullable|string',
            'sizes' => 'nullable|array',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        // 🔒 SECURITY CHECK
        $checkTo = $this->validateOwnership($request->to_warehouse_id);
        if ($checkTo !== true) return response()->json(['success' => false, 'message' => $checkTo], 403);

        // Módulo 4 de Fran (§9, §16, R6): el ingreso de una compra trae su costo, el proveedor y cómo se paga
        if ($request->filled('purchase')) {
            return $this->stockInPurchase($request);
        }

        try {
            $movement = $this->inventoryService->addStock(
                $request->product_id,
                $request->to_warehouse_id,
                $request->quantity,
                auth()->id(),
                $request->notes,
                null, // .200: la referencia la pone el servidor, nunca la pantalla (una falsa cambiaba lo apartado de un pedido o los lotes)
                null,
                $this->variantsFrom($request)
            );
            $this->audit('stock_in', $movement, $request);

            return response()->json([
                'success' => true,
                'message' => 'Stock added successfully',
                'data' => $movement->load(['product', 'toWarehouse']),
            ], 201);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Remove stock from warehouse (outgoing)
     */
    public function stockOut(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'product_id' => 'required|exists:products,id',
            'from_warehouse_id' => 'required|exists:warehouses,id',
            'quantity' => 'required|integer|min:1',
            'notes' => 'nullable|string',
            'sizes' => 'nullable|array',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        // 🔒 SECURITY CHECK
        $checkFrom = $this->validateOwnership($request->from_warehouse_id);
        if ($checkFrom !== true) return response()->json(['success' => false, 'message' => $checkFrom], 403);

        try {
            $movement = $this->inventoryService->removeStock(
                $request->product_id,
                $request->from_warehouse_id,
                $request->quantity,
                auth()->id(),
                $request->notes,
                null, // .200: la referencia la pone el servidor, nunca la pantalla
                null,
                $this->variantsFrom($request)
            );
            $this->audit('stock_out', $movement, $request);

            return response()->json([
                'success' => true,
                'message' => 'Stock removed successfully',
                'data' => $movement->load(['product', 'fromWarehouse']),
            ], 201);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Adjust stock in warehouse
     */
    public function adjust(Request $request)
    {
        // .205 (dueño, 05/12/2026): en el almacén de una agencia el stock se corrige con un conteo, no a mano
        if (\App\Services\Inventory\StockCounts::enabled() && \App\Services\Inventory\CustodyCases::agencyOf((int) $request->input('warehouse_id'))) {
            return response()->json(['success' => false, 'message' => 'En una agencia el stock se corrige con un conteo: en Inventario › «Conteos de las agencias» pide uno o anota el que te pasó la agencia.'], 422);
        }
        $validator = Validator::make($request->all(), [
            'product_id' => 'required|exists:products,id',
            'warehouse_id' => 'required|exists:warehouses,id',
            'new_quantity' => 'required|integer|min:0',
            'notes' => 'nullable|string|required_if:reason,other',
            'sizes' => 'nullable|array',
            // Módulo 5, §94: el tipo del ajuste. Sin tipo es un error de conteo, que es lo que es un ajuste (Fran, 14/10)
            'reason' => 'nullable|in:' . implode(',', array_keys(InventoryMovement::COUNT_REASONS)),
        ], ['notes.required_if' => 'Con "Otro", explica el motivo del ajuste.']);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        // 🔒 SECURITY CHECK
        $check = $this->validateOwnership($request->warehouse_id);
        if ($check !== true) return response()->json(['success' => false, 'message' => $check], 403);

        try {
            $reason = $request->input('reason') ?: 'count_error';
            $movement = $this->inventoryService->adjustStock(
                $request->product_id,
                $request->warehouse_id,
                $request->new_quantity,
                auth()->id(),
                $request->notes,
                $this->variantsFrom($request),
                $reason
            );
            // §95: quién, cuándo, antes, después y motivo
            \App\Models\InventoryAuditLog::record('stock_adjusted', 'inventory_movement', $movement->id,
                ['quantity' => $movement->details['old'] ?? null],
                ['quantity' => $movement->details['new'] ?? null, 'variants' => $movement->details['variants'] ?? null, 'reason' => $reason],
                trim(InventoryMovement::COUNT_REASONS[$reason] . ($request->notes ? " · {$request->notes}" : '')));

            return response()->json([
                'success' => true,
                'message' => 'Stock adjusted successfully',
                'data' => $movement->load(['product', 'toWarehouse']),
            ], 201);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Salida por muestra, regalo o uso interno (Módulo 5 de Fran, §93, §94, R4): sale de los lotes (FIFO) y su costo cuenta
     * como gasto, igual que la merma. No es una venta. Solo el Admin: tiene efecto en la rentabilidad (§81 del Módulo 4).
     */
    public function writeOff(Request $request)
    {
        if (\Illuminate\Support\Facades\Auth::user()?->role?->description !== 'Admin') {
            return response()->json(['success' => false, 'message' => 'Solo el administrador registra muestras, regalos o uso interno.'], 403);
        }
        $data = $request->validate([
            'product_id' => 'required|integer|exists:products,id',
            'warehouse_id' => 'required|integer|exists:warehouses,id',
            'quantity' => 'required|integer|min:1',
            'reason' => 'required|in:' . implode(',', array_keys(InventoryMovement::WRITE_OFF_REASONS)),
            'notes' => 'required|string|min:3|max:500',
            'variants' => 'nullable|array',
            'sizes' => 'nullable|array',
        ], [
            'reason.required' => 'Elige si es muestra, regalo o uso interno.',
            'notes.required' => 'Escribe el motivo: para quién o para qué.',
        ]);

        try {
            $movement = \Illuminate\Support\Facades\DB::transaction(function () use ($data, $request) {
                $inventory = \App\Models\Inventory::where('warehouse_id', $data['warehouse_id'])->where('product_id', $data['product_id'])->lockForUpdate()->first();
                $before = (int) ($inventory->quantity ?? 0);
                // Lo que está en revisión no sale por aquí: tiene su propio camino ("Dar de baja", Módulo 4, R8)
                if ($before - (int) ($inventory->defective_stock ?? 0) < (int) $data['quantity']) {
                    throw new Exception('No hay tantas unidades vendibles en ese almacén (lo que está en revisión no cuenta).');
                }
                $label = InventoryMovement::WRITE_OFF_REASONS[$data['reason']];
                $movement = $this->inventoryService->removeStock(
                    (int) $data['product_id'],
                    (int) $data['warehouse_id'],
                    (int) $data['quantity'],
                    auth()->id(),
                    "{$label}: {$data['notes']}",
                    InventoryMovement::WRITE_OFF_REFERENCE,
                    null,
                    $this->variantsFrom($request),
                    ['reason' => $data['reason'], 'details' => ['old' => $before, 'new' => $before - (int) $data['quantity']]]
                );
                \App\Models\InventoryAuditLog::record('stock_written_off', 'inventory_movement', $movement->id,
                    ['quantity' => $before], ['quantity' => $before - (int) $data['quantity'], 'reason' => $data['reason']], "{$label}: {$data['notes']}");

                return $movement;
            });
        } catch (Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 400);
        }

        return response()->json([
            'success' => true,
            'message' => 'Salida registrada. Su costo cuenta como gasto, igual que la merma.',
            'data' => $movement->load(['product', 'fromWarehouse']),
        ], 201);
    }

    /** Desglose por variante (tarea 4): `variants` ({variant_id: cantidad}) o el viejo `sizes` (por nombre de talla). */
    private function variantsFrom(Request $request)
    {
        return $request->input('variants') ?: $request->input('sizes');
    }

    /**
     * Ingreso con compra (Módulo 4 de Fran, §9, §16, §17, R6): solo el Admin (§81). Entran las unidades, queda la compra
     * con su costo unitario (§9) y nace la deuda con el proveedor: abierta si es a crédito, pagada si es al contado.
     */
    private function stockInPurchase(Request $request)
    {
        if (\Illuminate\Support\Facades\Auth::user()?->role?->description !== 'Admin') {
            return response()->json(['success' => false, 'message' => 'Solo el administrador registra el costo de una compra.'], 403);
        }
        $purchase = Validator::make(
            (array) $request->input('purchase'),
            // inventario-19: con «Costos de traerla» (opcional)
            ['supplier_id' => 'required|integer|exists:suppliers,id'] + \App\Services\Finance\InventoryPurchases::PAYMENT_RULES + \App\Services\Finance\InventoryPurchases::LANDED_RULES,
            \App\Services\Finance\InventoryPurchases::MESSAGES + ['total_amount.required' => 'Escribe cuánto costó la compra en total.'],
        )->validate();

        $purchases = app(\App\Services\Finance\InventoryPurchases::class);
        try {
            $created = $purchases->create($purchase + [
                'product_id' => (int) $request->product_id,
                'warehouse_id' => (int) $request->to_warehouse_id,
                'quantity' => (int) $request->quantity,
                'variants' => $this->variantsFrom($request),
                'notes' => $request->notes,
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (Exception $e) {
            // Lo que rechaza el inventario (por ejemplo, tallas que suman más que la cantidad): no queda nada registrado
            return response()->json(['success' => false, 'message' => $e->getMessage()], 400);
        }
        return response()->json([
            'success' => true,
            // ajuste del dueño 1 (15/12/2026): y lo que pasó con los traslados de «Por conseguir»
            'message' => \App\Services\Finance\InventoryPurchases::receivedMessage($created, 'registrada') . (($note = $purchases->toGetNote()) ? " {$note}" : ''),
            'purchase' => $created->toPayload(),
        ], 201);
    }

    /**
     * .200: la entrada y la salida a mano quedan también en la Auditoría del inventario (Reabastecimiento › Auditoría), con
     * el almacén, el producto, la cantidad y las tallas, como ya quedaban el ajuste y la muestra. (El traslado viejo de
     * «confirmar o rechazar» ya no se usa: RetiredController.)
     */
    private function audit(string $action, InventoryMovement $movement, Request $request): void
    {
        \App\Models\InventoryAuditLog::record($action, 'inventory_movement', $movement->id, null, [
            'product_id' => (int) $request->product_id,
            'warehouse_id' => (int) ($request->to_warehouse_id ?? $request->from_warehouse_id),
            'quantity' => (int) $request->quantity,
            'sizes' => $request->input('sizes'),
        ], $request->notes);
    }
}
