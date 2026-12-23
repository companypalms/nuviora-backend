<?php

namespace App\Http\Controllers;

use App\Models\AgencyTrip;
use App\Models\Order;
use App\Services\Agencies\AgencyTrips;
use App\Services\Agencies\CourierRuns;
use DomainException;
use Illuminate\Contracts\Cache\LockTimeoutException;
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
        return response()->json(['status' => true, 'data' => $this->ofOrder($order)]);
    }

    private function ofOrder(Order $order): array
    {
        $trips = $order->agencyTrips()->with(['order:id,name,courier_shipment', 'agency:id,names', 'deliverer:id,names', 'voider:id,names'])->orderBy('id')->get();
        $paid = $trips->whereNull('voided_at');

        return [
            'trips' => $this->present($trips),
            'count' => $paid->count(),
            'total_usd' => round($paid->sum('price_usd'), 2),
        ];
    }

    /**
     * POST /agency-trips/{trip}/courier-run { run: int|null } — solo Admin: «Salió en otro viaje». null = un viaje nuevo, ella sola; un
     * número = ese viaje de la misma agencia y día. Devuelve las carreras del pedido, como index.
     */
    public function courierRun(Request $request, AgencyTrip $trip): JsonResponse
    {
        $data = $request->validate(['run' => 'present|nullable|integer|min:1'], array_fill_keys(['run.present', 'run.integer', 'run.min'], 'Elige en cuál viaje salió.'));
        try {
            $weeks = $this->runs->move($trip, isset($data['run']) ? (int) $data['run'] : null, (int) Auth::id());
        } catch (DomainException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        } catch (LockTimeoutException) {
            return response()->json(['status' => false, 'message' => 'Ese viaje se está repartiendo en este momento: intenta otra vez en unos segundos.'], 422);
        }

        $message = 'Listo: las carreras se repartieron de nuevo.'
            . ($weeks ? ' Ya no quedan casos en el cierre de la semana ' . implode(' ni en el de la ', $weeks) . ': falta que lo apruebes.' : '');

        return response()->json(['status' => true, 'message' => $message, 'data' => $this->ofOrder(Order::findOrFail($trip->order_id))]);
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
            'data' => $this->present(collect([$trip->fresh(['order:id,name,courier_shipment', 'agency:id,names', 'deliverer:id,names', 'voider:id,names'])]))[0],
        ]);
    }

    /**
     * Cada carrera, con el viaje de encomiendas en el que va (null = una carrera normal). Solo al Admin: los otros viajes de ese día, a los
     * que la puede pasar (courier_run.others). Una encomienda que todavía no va en ninguno los trae en courier_others.
     */
    private function present(Collection $trips): Collection
    {
        $runs = $this->runs->present($trips->pluck('id')->all());
        $admin = CourierRuns::ready() && Auth::user()?->role?->description === 'Admin';

        return $trips->map(function (AgencyTrip $t) use ($runs, $admin) {
            $date = $t->trip_date->toDateString();
            $run = $runs[$t->id] ?? null;
            $others = $admin && !$t->voided_at ? array_values(array_filter($this->runs->ofDay((int) $t->agency_id, $date), fn ($r) => $r['number'] !== ($run['number'] ?? null))) : null;
            if ($run) {
                return $t->toPayload() + ['courier_run' => $run + ['frozen' => $this->runs->frozen((int) $t->agency_id, $date)] + ($others !== null ? ['others' => $others] : [])];
            }
            $movable = $others !== null && $t->order?->courier_shipment && !$this->runs->frozen((int) $t->agency_id, $date, (int) $t->id);

            return $t->toPayload() + ['courier_run' => null] + ($movable ? ['courier_others' => $others] : []);
        })->values();
    }
}
