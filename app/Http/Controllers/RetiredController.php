<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

/**
 * .200 (dueño, 05/12/2026: "no quiero que nunca haya diferencias entre lo que tiene la agencia y lo que dice el sistema"):
 * los caminos viejos que movían stock sin compra, sin «En tránsito» o sin historial ya no se usan. Contestan 410 con el
 * camino de hoy, en vez de mover nada.
 */
class RetiredController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Ya no se usa: el stock se mueve desde Inventario › «Inventario Global» (entradas, salidas, ajustes y traslados) y las compras desde Finanzas › «Proveedores».',
        ], 410);
    }
}
