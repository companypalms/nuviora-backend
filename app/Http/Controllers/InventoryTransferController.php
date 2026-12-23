<?php

namespace App\Http\Controllers;

use App\Models\InventoryTransfer;
use App\Models\ProductVariant;
use App\Models\Warehouse;
use App\Services\Agencies\AgencyPrivacy;
use App\Services\Calendar\Calendar;
use App\Services\Inventory\DriverTrips;
use App\Services\Inventory\InventoryTransfers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Traslados con tránsito (Módulo 5 de Fran, §15, §92, R2). Crear uno es como el traslado de siempre (el Admin, o la agencia
 * desde su almacén); recibirlo, cancelarlo o hacerlo salir lo hace un supervisor (R2: "lo marcas tú").
 */
class InventoryTransferController extends Controller
{
    public function __construct(private InventoryTransfers $transfers)
    {
    }

    /** Los traslados, por estado: en tránsito por defecto. La agencia ve solo los suyos. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in([...array_keys(InventoryTransfer::STATUSES), 'open', 'all'])],
            'warehouse_id' => 'nullable|integer',
        ]);
        $status = $data['status'] ?? InventoryTransfer::IN_TRANSIT;
        $user = Auth::user();
        $isAgency = AgencyPrivacy::isAgency($user);
        $own = $isAgency ? Warehouse::where('user_id', $user->id)->pluck('id')->map(fn ($id) => (int) $id)->all() : [];
        $warehouse = $data['warehouse_id'] ?? null;
        $transfers = InventoryTransfer::with(['lines.product:id,title,showable_name', 'lines.variant:id,title', 'fromWarehouse:id,name', 'toWarehouse:id,name', 'creator:id,names', 'purchase:id,status'])
            ->when($status === 'open', fn ($q) => $q->whereIn('status', [...InventoryTransfer::NOT_DISPATCHED, InventoryTransfer::IN_TRANSIT]))
            ->when(!in_array($status, ['open', 'all'], true), fn ($q) => $q->where('status', $status))
            ->when($warehouse, fn ($q, $w) => $q->where(fn ($s) => $s->where('from_warehouse_id', $w)->orWhere('to_warehouse_id', $w)))
            ->when($isAgency, function ($q) use ($own, $warehouse) {
                $q->where(fn ($s) => $s->whereIn('from_warehouse_id', $own)->orWhereIn('to_warehouse_id', $own));
                // .266 (revisión): por una bodega que no es suya no responde nada, sea cual sea (el principal, otra agencia o una
                // que no existe). Si no, con el filtro distinguía qué envíos salen del principal y cuáles de otra agencia
                if ($warehouse && !in_array((int) $warehouse, $own, true)) {
                    $q->whereRaw('1 = 0');
                }
            })
            ->orderByDesc('id')->limit(300)->get();

        // S10 «a ciegas»: lo que viene hacia la agencia y espera su conteo (o va a esperarlo) va sin cantidades para ella
        $payload = $transfers->map(function (InventoryTransfer $t) use ($own, $isAgency) {
            $row = $t->toPayload();
            // .266 (dueño, 17/12/2026): para la agencia, el otro extremo es «Almacén de Nuviora» (sin id), y sin la nota del
            // dueño, quién lo creó ni los motivos (pueden nombrar a otra agencia o a un proveedor). Lo guardado no cambia
            if ($isAgency) {
                $row = AgencyPrivacy::transfer($row, $own);
            }
            if (!\App\Services\Inventory\Blind::hidesTransfer($t, $own)) {
                return $row + ['blind' => false];
            }
            $row['units'] = null;
            $row['lines'] = array_map(fn (array $l) => array_merge($l, ['quantity' => null]), $row['lines']);
            $row['notes'] = null; // revisión de la S10 (trampa 6): la nota del dueño puede decir cuántas van («Van 12 Wake Easy»)

            return $row + ['blind' => true];
        });

        return response()->json([
            'transfers' => $payload->values(),
            'statuses' => InventoryTransfer::STATUSES,
        ]);
    }

    /** Un traslado nuevo, con varias líneas. Sale en el momento: queda "En tránsito" (R2). */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from_warehouse_id' => 'required|integer|exists:warehouses,id',
            'to_warehouse_id' => 'required|integer|exists:warehouses,id|different:from_warehouse_id',
            'notes' => 'nullable|string|max:500',
            'lines' => 'required|array|min:1',
            'lines.*.product_id' => 'required|integer|exists:products,id',
            'lines.*.variant_id' => 'nullable|integer',
            'lines.*.quantity' => 'required|integer|min:1',
        ], [
            'to_warehouse_id.different' => 'El origen y el destino tienen que ser distintos.',
            'lines.required' => 'Agrega al menos un producto.',
        ]);
        if (($denied = $this->ownsWarehouse((int) $data['from_warehouse_id'])) !== true) {
            return response()->json(['success' => false, 'message' => $denied], 403);
        }
        foreach ($data['lines'] as $i => $line) {
            if (!empty($line['variant_id']) && !ProductVariant::whereKey($line['variant_id'])->where('product_id', $line['product_id'])->exists()) {
                throw ValidationException::withMessages(["lines.{$i}.variant_id" => 'Esa talla no es de ese producto.']);
            }
        }

        try {
            $transfer = $this->transfers->create((int) $data['from_warehouse_id'], (int) $data['to_warehouse_id'], $data['lines'], $data['notes'] ?? null);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 400);
        }

        return response()->json([
            'success' => true,
            // Revisión de la S10 (fidelidad 2): hacia una agencia que cuenta lo que le llega, no se marca «Recibido»
            'message' => "Traslado en camino: {$transfer->units()} unidades. " . self::arrivesWhen($transfer),
            'transfer' => $transfer->toPayload(),
        ], 201);
    }

    /** Cuándo entra al destino lo que se acaba de mandar (S10: la agencia encendida lo cuenta y lo firma). */
    public static function arrivesWhen(InventoryTransfer $transfer): string
    {
        $name = (string) ($transfer->toWarehouse?->name ?? 'el destino');

        return $transfer->count_required
            ? "Entra a la venta en {$name} cuando la agencia lo cuente y lo firme en «Por recibir». Si no puede, en Inventario › Traslados usa «Recibir por la agencia», con un motivo."
            : "Entran a {$name} cuando lo marques \"Recibido\" (Inventario › Traslados).";
    }

    /** .298: el que va en un viaje del chofer sale desde el viaje (ahí firma lo que se lleva). */
    private function onTrip(InventoryTransfer $transfer): ?JsonResponse
    {
        return in_array($transfer->status, InventoryTransfer::NOT_DISPATCHED, true) && DriverTrips::isOnOpenTrip($transfer)
            ? response()->json(['success' => false, 'message' => 'Este traslado va en el viaje del chofer. Haz el paso desde el viaje, en «En camino».'], 422) : null;
    }

    public function send(InventoryTransfer $transfer): JsonResponse
    {
        if ($blocked = $this->onTrip($transfer)) {
            return $blocked;
        }

        return $this->step(fn () => $this->transfers->dispatch($transfer), 'El traslado salió: va en tránsito.');
    }

    /**
     * .204: hacia una agencia, solo «Recibir por la agencia», con su motivo (si no, la agencia lo recibe contando).
     * .249 (inventario-12): con dispatch_too, uno que todavía no salió se marca que salió y que llegó, de una vez (lo usa
     * «Traslados olvidados» de «Tu día»). Si algo falla (la compra no llegó, el origen no tiene lo vendible), no se mueve nada.
     */
    public function receive(Request $request, InventoryTransfer $transfer): JsonResponse
    {
        $data = $request->validate(['reason' => 'nullable|string|max:500', 'dispatch_too' => 'nullable|boolean']);
        if ($blocked = $this->onTrip($transfer)) {
            return $blocked;
        }
        if ($request->boolean('dispatch_too') && in_array($transfer->status, InventoryTransfer::NOT_DISPATCHED, true)) {
            return $this->step(fn () => DB::transaction(fn () => $this->transfers->receive($this->transfers->dispatch($transfer), $data['reason'] ?? null)),
                'Listo: el traslado salió y llegó; las unidades ya están en el destino.');
        }

        return $this->step(fn () => $this->transfers->receive($transfer, $data['reason'] ?? null), 'Traslado recibido: las unidades ya están en el destino.');
    }

    /** .249 GET /inventory-transfers/forgotten (Admin): los traslados olvidados, para la ventana de «Tu día». */
    public function forgotten(): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->transfers->forgotten()]);
    }

    public function cancel(Request $request, InventoryTransfer $transfer): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:3|max:500'], ['reason.required' => 'Escribe por qué se cancela.']);

        return $this->step(fn () => $this->transfers->cancel($transfer, $data['reason']), 'Traslado cancelado.');
    }

    private function step(callable $fn, string $message): JsonResponse
    {
        try {
            $transfer = $fn();
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 400);
        }
        Calendar::forgetToday(); // .249: «Traslados olvidados» de «Tu día» baja al momento

        return response()->json(['success' => true, 'message' => $message, 'transfer' => $transfer->toPayload()]);
    }

    /** .200 (dueño, 05/12/2026: "solo yo"): solo el Admin crea traslados. Antes también el Gerente, el Master y la agencia desde el suyo. */
    private function ownsWarehouse(int $warehouseId): bool|string
    {
        if (Auth::user()?->role?->description === 'Admin') {
            return true;
        }

        return '⛔ Solo el dueño (Admin) mueve stock a mano.';
    }
}
