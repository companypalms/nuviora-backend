<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Agencies\CourierCalendar;
use App\Services\Agencies\CourierTrips;
use App\Services\Storefront\StorefrontRules;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Los viajes de encomiendas a MRW y a Zoom (dueño, 30/12/2026): las tarjetas del tablero, «Sale el viaje» y el viaje extra. */
class CourierTripController extends Controller
{
    public function __construct(private CourierTrips $trips)
    {
    }

    /** GET /courier-trips — la agencia, los suyos; el Admin, el Gerente y el Master, los de todas (la ruta lo exige). Sin precios. */
    public function index(Request $request): JsonResponse
    {
        $own = $request->user()->role?->description === 'Agencia' ? (int) $request->user()->id : null;

        $calendar = CourierCalendar::fromSettings();

        return response()->json(['on' => CourierTrips::on(),
            'schedule' => ['time' => CourierCalendar::clock($calendar->time), 'cutoff' => CourierCalendar::clock($calendar->cutoff), 'days' => $calendar->daysLabel()],
            'agencies' => CourierTrips::on() ? $this->trips->board($own) : []]);
    }

    /** POST /courier-trips/leave { company, extra?, rider_name?, rider_id?, answers? } — solo la agencia. */
    public function leave(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company' => 'required|string|in:' . implode(',', StorefrontRules::COURIERS),
            'extra' => 'sometimes|boolean',
            'rider_name' => 'nullable|string|max:120',
            'rider_id' => 'nullable|integer',
            'answers' => 'sometimes|array',
            'answers.*' => 'in:here,not_back',
        ]);
        abort_unless(CourierTrips::on(), 422, 'Los viajes de encomiendas están apagados.');
        try {
            $r = $this->trips->leave($request->user(), $data['company'], (bool) ($data['extra'] ?? false), $data['rider_name'] ?? null,
                isset($data['rider_id']) ? (int) $data['rider_id'] : null, $data['answers'] ?? []);
        } catch (DomainException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        }
        if (isset($r['refused'])) {
            return response()->json($r['refused'], 422);
        }
        $n = count($r['left']);

        return response()->json(['status' => $n > 0, 'left' => $r['left'], 'stayed' => $r['stayed'],
            'message' => $n > 0 ? 'Salió el viaje a ' . $data['company'] . ' con ' . ($n === 1 ? '1 encomienda' : "{$n} encomiendas") . ($r['rider'] ? ". Las lleva {$r['rider']}." : '.')
                : 'No salió ninguna encomienda.', 'agencies' => $this->trips->board((int) $request->user()->id)]);
    }

    /** POST /courier-trips/extra { agency_id, company } — solo el Admin. */
    public function extra(Request $request): JsonResponse
    {
        $data = $request->validate(['agency_id' => 'required|integer|exists:users,id', 'company' => 'required|string|in:' . implode(',', StorefrontRules::COURIERS)]);
        abort_unless(CourierTrips::on(), 422, 'Los viajes de encomiendas están apagados.');
        try {
            $this->trips->allow((int) $data['agency_id'], $data['company'], $request->user());
        } catch (DomainException $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['status' => true, 'message' => 'Listo: ' . User::whereKey($data['agency_id'])->value('names') . " puede sacar hoy un viaje extra a {$data['company']}. Se paga como otra carrera.",
            'agencies' => $this->trips->board()]);
    }
}
