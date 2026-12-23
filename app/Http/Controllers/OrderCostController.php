<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\Finance\CourierCosts;
use App\Services\Finance\OrderProfit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Lo que cuesta un pedido (dueño, 22/12/2026): lo que cobró MRW o Zoom (Admin y Gerente) y «Lo que te deja este pedido» (solo el
 * Admin). La ruta exige el rol; al Gerente la ganancia ni siquiera se le calcula. Los demás roles reciben 403.
 */
class OrderCostController extends Controller
{
    public function __construct(private CourierCosts $costs)
    {
    }

    /** GET /orders/{order}/costs */
    public function show(Order $order): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->data($order)]);
    }

    /** PUT /orders/{order}/courier-cost { amount, currency, reason } */
    public function correct(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'amount' => 'required|numeric|min:0|max:99999999',
            'currency' => ['required', Rule::in(['USD', 'VES'])],
            'reason' => 'required|string|min:3|max:255',
        ], [
            'amount.*' => 'Escribe cuánto cobró MRW o Zoom.',
            'currency.*' => 'Elige si el monto está en dólares o en bolívares.',
            'reason.*' => 'Escribe por qué lo corriges (hasta 255 letras).',
        ]);
        try {
            $row = $this->costs->correct($order, (float) $data['amount'], $data['currency'], trim($data['reason']), Auth::user());
        } catch (InvalidArgumentException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['status' => true, 'message' => match (CourierCosts::counts($order)) {
            'yes' => 'Guardado. El pedido ya cuenta con ese monto.',
            'later' => 'Guardado. Se suma cuando el pedido termine, se entregue o no.',
            'no' => (float) $row->amount_usd > 0 ? 'Guardado. Se suma aunque el pedido no se entregó: ya lo cobraron.' : 'Guardado. Este pedido no suma nada de envío.',
        }, 'data' => $this->data($order->fresh())]);
    }

    private function data(Order $order): array
    {
        return ['courier' => $this->costs->payload($order)]
            + (Auth::user()->role?->description === 'Admin' ? ['profit' => app(OrderProfit::class)->of($order)] : []);
    }
}
