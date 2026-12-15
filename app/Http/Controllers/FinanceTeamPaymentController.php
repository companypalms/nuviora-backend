<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Models\TeamPayment;
use App\Services\Finance\TeamPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Plan «.237» (dinero-13 = calendario-6): «Registrar pago» a una vendedora (por semana) o al líder de editores (por quincena)
 * desde «Tu día», y «Anular». Solo el Admin (las rutas van en /finance, role:Admin). Las reglas, en Services\Finance\TeamPayments.
 */
class FinanceTeamPaymentController extends Controller
{
    public function store(Request $request, TeamPayments $payments): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(TeamPayment::KINDS)],
            'user_id' => 'required|integer|exists:users,id',
            'period_start' => 'required|date_format:Y-m-d',
            'period_end' => 'nullable|date_format:Y-m-d',
            'amount' => 'required|numeric|min:0.01|max:9999999999',
            'currency' => ['required', Rule::in(Expense::CURRENCIES)],
            'rate' => 'nullable|required_if:currency,VES|numeric|min:0.0001|max:99999999',
            'paid_at' => 'required|date_format:Y-m-d|before_or_equal:today',
            'financial_account_id' => 'nullable|integer|exists:financial_accounts,id',
        ], [
            'paid_at.before_or_equal' => 'La fecha no puede ser futura.',
            'rate.required_if' => 'Escribe la tasa del pago en bolívares.',
            'amount.min' => 'Escribe cuánto le pagaste.',
        ]);

        return response()->json(['message' => $payments->register($data, $request->user())], 201);
    }

    public function void(Request $request, TeamPayment $payment, TeamPayments $payments): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|max:500'], ['reason.required' => 'Escribe por qué se anula.']);
        $payments->void($payment, trim($data['reason']), $request->user());

        return response()->json(['message' => 'Pago anulado: vuelve a quedar por pagar.']);
    }
}
