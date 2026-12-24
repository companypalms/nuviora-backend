<?php

namespace App\Http\Controllers;

use App\Services\Finance\CourierAutoPay;
use App\Services\Finance\CourierPayments;
use App\Services\Storefront\StorefrontRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * «Pagado a MRW y Zoom» (Finanzas › «Caja»): las guías por pagar de cada día, «Registrar pago», «Actualizar la caja», «Anular» y la
 * cuenta de la que salen solas.
 * Solo el Admin (las rutas van en /finance, role:Admin). Las reglas, en Services\Finance\CourierPayments.
 */
class FinanceCourierPaymentController extends Controller
{
    public function index(CourierPayments $payments): JsonResponse
    {
        return response()->json($payments->payload());
    }

    public function store(Request $request, CourierPayments $payments): JsonResponse
    {
        $data = $request->validate([
            'company' => ['required', Rule::in(StorefrontRules::COURIERS)],
            'guide_day' => 'required|date_format:Y-m-d',
            'order_ids' => 'required|array|min:1|max:500',
            'order_ids.*' => 'required|integer|distinct',
            'financial_account_id' => 'required|integer|min:1',
            'paid_at' => 'required|date_format:Y-m-d|before_or_equal:today',
            'expected_amount' => 'required|numeric|min:0.01|max:9999999999',
        ], [
            'financial_account_id.required' => 'Elige de qué cuenta salió.',
            'paid_at.before_or_equal' => 'La fecha no puede ser futura.',
        ]);

        return response()->json(['message' => $payments->register($data, $request->user())], 201);
    }

    // El número del pago y no el modelo: sin la migración, el servicio contesta qué pasa en vez de fallar
    public function refresh(Request $request, int $payment, CourierPayments $payments): JsonResponse
    {
        $data = $request->validate(['expected_amount' => 'required|numeric|min:0|max:9999999999']);

        return response()->json(['message' => $payments->refresh($payment, (float) $data['expected_amount'], $request->user())]);
    }

    public function void(Request $request, int $payment, CourierPayments $payments): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:500'], ['reason.required' => 'Escribe por qué se anula.']);

        return response()->json(['message' => $payments->void($payment, trim($data['reason']), $request->user())]);
    }

    /** De qué cuenta sale solo, cada madrugada, lo de una empresa (sin cuenta = a mano). */
    public function auto(Request $request, CourierAutoPay $auto): JsonResponse
    {
        $data = $request->validate([
            'company' => ['required', Rule::in(StorefrontRules::COURIERS)],
            'financial_account_id' => 'present|nullable|integer|min:1',
            'order_ids' => 'present|array|max:2000',
            'order_ids.*' => 'required|integer|distinct',
            'apart_ids' => 'present|array|max:2000',
            'apart_ids.*' => 'required|integer|distinct',
            'again_ids' => 'present|array|max:2000',
            'again_ids.*' => 'required|integer|distinct',
        ]);

        return response()->json(['message' => $auto->choose($data['company'], $data['financial_account_id'] === null ? null : (int) $data['financial_account_id'],
            array_map('intval', $data['order_ids']), array_map('intval', $data['apart_ids']),
            array_map('intval', $data['again_ids']), $request->user())]);
    }
}
