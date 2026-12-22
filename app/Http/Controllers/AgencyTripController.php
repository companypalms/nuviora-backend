<?php

namespace App\Http\Controllers;

use App\Models\AgencyTrip;
use App\Models\Order;
use App\Services\Agencies\AgencyTrips;
use App\Services\Agencies\CourierRuns;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/** Carreras de las agencias (tarea 5): las de una orden y la anulación por el Admin. */
class AgencyTripController extends Controller
{
    public function __construct(private CourierRuns $runs)
    {
    }

    /** GET /orders/{order}/trips — solo Admin/Master (la ruta lo exige): la agencia no ve sus carreras. */
    public function index(Order $order): JsonResponse
    {
        $trips = $order->agencyTrips()->with(['order:id,name', 'agency:id,names', 'deliverer:id,names', 'voider:id,names'])->orderBy('id')->get();
        $paid = $trips->whereNull('voided_at');

        return response()->json([
            'status' => true,
            'data' => [
                'trips' => $this->present($trips),
                'count' => $paid->count(),
                'total_usd' => round($paid->sum('price_usd'), 2),
            ],
        ]);
    }

    /** POST /agency-trips/{trip}/void { reason } — solo Admin/Master: deja de pagarse, pero queda a la vista. */
    public function void(Request $request, AgencyTrip $trip, AgencyTrips $trips): JsonResponse
    {
        $data = $request->validate(['reason' => 'required|string|min:3|max:255'], ['reason.required' => 'Escribe por qué se anula la carrera.']);
        if ($trip->voided_at) {
            return response()->json(['status' => false, 'message' => 'Esa carrera ya estaba anulada.'], 422);
        }

        $date = $trip->trip_date->toDateString();
        if ($trip->courier_run !== null && $this->runs->frozen((int) $trip->agency_id, $date)) {
            return response()->json(['status' => false, 'message' => 'El cierre de esa semana ya está aprobado: esta carrera ya no se cambia.'], 422);
        }

        $trips->void($trip, Auth::id(), $data['reason']);
        if ($trip->courier_run !== null) {
            rescue(fn () => $this->runs->sync((int) $trip->agency_id, $date)); // que la pantalla quede bien al momento
        }

        return response()->json([
            'status' => true,
            'message' => 'Carrera anulada',
            'data' => $this->present(collect([$trip->fresh(['order:id,name', 'agency:id,names', 'deliverer:id,names', 'voider:id,names'])]))[0],
        ]);
    }

    /** Cada carrera, con el viaje de encomiendas en el que va (null = una carrera normal). */
    private function present(Collection $trips): Collection
    {
        $runs = $this->runs->present($trips->pluck('id')->all());

        return $trips->map(fn (AgencyTrip $t) => $t->toPayload() + ['courier_run' => isset($runs[$t->id])
            ? $runs[$t->id] + ['frozen' => $this->runs->frozen((int) $t->agency_id, $t->trip_date->toDateString())] : null])->values();
    }
}
