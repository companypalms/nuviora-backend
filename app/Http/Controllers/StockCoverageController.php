<?php

namespace App\Http\Controllers;

use App\Services\Replenishment\Coverage;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

/**
 * .214 (dueño, 05/12/2026, «apruebo»): el aviso de «Stock bajo» del Dashboard (GET /scm/dashboard) con el número único de
 * días de stock (Coverage), el mismo del plan, del calendario y del asistente. Reemplaza al motor viejo (SupplyChainEngine).
 */
class StockCoverageController extends Controller
{
    public function dashboard(Coverage $coverage): JsonResponse
    {
        if (!in_array(Auth::user()->role?->description, ['Admin', 'Gerente', 'Master', 'SuperAdmin'], true)) {
            return response()->json(['message' => 'No autorizado'], 403);
        }
        $rows = $coverage->rows();
        $n = Coverage::counts($rows);

        return response()->json([
            'status' => true,
            'data' => $rows,
            'meta' => ['total' => count($rows), 'red_count' => $n['red'], 'orange_count' => $n['orange'], 'yellow_count' => 0, 'green_count' => $n['green']],
        ]);
    }
}
