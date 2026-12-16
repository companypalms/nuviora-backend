<?php

namespace App\Http\Controllers;

use App\Models\InventoryPurchase;
use App\Services\Finance\InventoryPurchases;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Compras por recibir (Módulo 5 de Fran, §16, §90, §91, R3). Solo el Admin, como las compras del Módulo 4 (§81). Se
 * registran al hacerlas, con la fecha en que deberían llegar, y se reciben con la cantidad y el costo reales.
 */
class FinancePurchaseController extends Controller
{
    public function __construct(private InventoryPurchases $purchases)
    {
    }

    /** Las compras por recibir, de la que llega antes a la que llega después. Con ?status=all, también las demás. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['status' => ['nullable', Rule::in([...array_keys(InventoryPurchase::STATUSES), 'all'])]]);
        $status = $data['status'] ?? InventoryPurchase::PENDING;
        $rows = InventoryPurchase::with(['supplier:id,name', 'product:id,title', 'product.variants:id,product_id,title,is_active', 'warehouse:id,name', 'creator:id,names'])
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->orderByRaw('expected_at IS NULL')->orderBy('expected_at')->orderByDesc('id')->limit(300)->get();

        // Con las tallas del producto, para repartir lo recibido (tarea 4)
        return response()->json(['purchases' => $rows->map(fn (InventoryPurchase $p) => $p->toPayload() + [
            'product_variants' => $p->product?->variants->map(fn ($v) => ['id' => $v->id, 'title' => $v->title, 'is_active' => (bool) $v->is_active])->values() ?? [],
        ])->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(self::PENDING_RULES, self::pendingMessages());

        $purchase = $this->guard(fn () => $this->purchases->createPending($data));
        if ($purchase instanceof JsonResponse) {
            return $purchase;
        }

        return response()->json([
            'message' => "Compra por recibir: {$purchase->quantity} unidades, llega el {$purchase->expected_at?->format('d/m')}. No suma stock hasta que la recibas."
                . (($note = $this->purchases->toGetNote()) ? " {$note}" : ''), // ajuste del dueño 1 (15/12/2026): los traslados de «Por conseguir»
            'purchase' => $purchase->toPayload(),
        ], 201);
    }

    public function receive(Request $request, InventoryPurchase $purchase): JsonResponse
    {
        $data = $request->validate(self::RECEIVE_RULES, self::receiveMessages());

        $received = $this->guard(fn () => $this->purchases->receive($purchase, $data));
        if ($received instanceof JsonResponse) {
            return $received;
        }

        return response()->json([
            // revisión del ajuste del dueño 1 (15/12/2026): y lo que pasó con los traslados de «Por conseguir» que creó
            'message' => InventoryPurchases::receivedMessage($received) . (($note = $this->purchases->toGetNote()) ? " {$note}" : ''),
            'purchase' => $received->toPayload(),
        ]);
    }

    public function cancel(Request $request, InventoryPurchase $purchase): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:3|max:500'], ['reason.required' => 'Escribe por qué se cancela.']);
        $cancelled = $this->guard(fn () => $this->purchases->cancel($purchase, $data['reason']));
        if ($cancelled instanceof JsonResponse) {
            return $cancelled;
        }

        return response()->json(['message' => 'Compra cancelada.', 'purchase' => $cancelled->toPayload()]);
    }

    /** Lo que rechaza el inventario (por ejemplo, tallas que suman más que la cantidad) vuelve como mensaje: no queda nada. */
    private function guard(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }
    }

    private function messages(): array
    {
        return InventoryPurchases::MESSAGES;
    }

    /** Una compra por recibir: las reglas de la pantalla, que usa también el asistente (paso 7). */
    public const PENDING_RULES = [
        'supplier_id' => 'required|integer|exists:suppliers,id',
        'product_id' => 'required|integer|exists:products,id',
        'warehouse_id' => 'required|integer|exists:warehouses,id',
        'quantity' => 'required|integer|min:1',
        'variants' => 'nullable|array',
        'total_amount' => 'required|numeric|min:0.01|max:9999999999',
        'currency' => 'required|in:USD,USDT,VES',
        'rate' => 'nullable|required_if:currency,VES|numeric|min:0.0001',
        'expected_at' => 'required|date|after_or_equal:today',
        'notes' => 'nullable|string|max:500',
    ];

    public static function pendingMessages(): array
    {
        return InventoryPurchases::MESSAGES + [
            'expected_at.required' => 'Elige la fecha en que debería llegar.',
            'expected_at.after_or_equal' => 'La fecha en que llega no puede ser anterior a hoy.',
            'total_amount.required' => 'Escribe cuánto debería costar la compra en total.',
        ];
    }

    /** Recibir una compra: las reglas de la pantalla, que usa también el asistente (paso 7). */
    public const RECEIVE_RULES = [
        'quantity' => 'required|integer|min:1',
        'variants' => 'nullable|array',
        'warehouse_id' => 'nullable|integer|exists:warehouses,id',
        'notes' => 'nullable|string|max:500',
    ] + InventoryPurchases::PAYMENT_RULES + InventoryPurchases::LANDED_RULES; // inventario-19: «Costos de traerla» (opcional)

    public static function receiveMessages(): array
    {
        return InventoryPurchases::MESSAGES + ['total_amount.required' => 'Escribe cuánto costó de verdad la compra.'];
    }
}
