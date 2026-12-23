<?php

namespace App\Http\Controllers\External;

use App\Http\Controllers\Controller;
use App\Services\Finance\PriceCalculatorFacts;
use Illuminate\Http\JsonResponse;

/** Los números reales para la calculadora de precio del espía (GET /api/external/espia/calculadora): solo totales, solo lectura. */
class ExternalPriceCalculatorController extends Controller
{
    public function __invoke(PriceCalculatorFacts $facts): JsonResponse
    {
        return response()->json($facts->build())->header('Cache-Control', 'no-store, private');
    }
}
