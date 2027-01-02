<?php

namespace App\Http\Controllers\External;

use App\Http\Controllers\Controller;
use App\Services\Calendar\BusyHours;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * La app personal del dueño dice a qué horas ya está ocupado (PUT /api/external/horario). Reemplaza lo de antes; una lista vacía
 * lo borra. No devuelve nada del negocio.
 */
class ExternalBusyHoursController extends Controller
{
    public function __invoke(Request $request, BusyHours $busy): JsonResponse
    {
        $data = $request->validate([
            'hours' => 'present|array|max:400',
            'hours.*.start' => 'required|date_format:Y-m-d\TH:i:sP',
            'hours.*.end' => 'required|date_format:Y-m-d\TH:i:sP',
        ]);

        return response()->json(['saved' => $busy->receive($data['hours'], CarbonImmutable::now())])->header('Cache-Control', 'no-store, private');
    }
}
