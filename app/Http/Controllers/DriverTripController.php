<?php

namespace App\Http\Controllers;

use App\Models\DriverTrip;
use App\Models\DriverTripStop;
use App\Models\InventoryAuditLog;
use App\Models\Setting;
use App\Services\Inventory\DriverTrips;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * .298: el viaje del chofer entre ciudades. Tres puertas: el chofer (/driver, solo su viaje), el dueño (/driver-trips) y la
 * agencia que entrega (/custody/pickups: «¿Es así?»). Las reglas, en App\Services\Inventory\DriverTrips.
 */
class DriverTripController extends Controller
{
    public function __construct(private DriverTrips $trips)
    {
    }

    // ── El chofer ─────────────────────────────────────────────────────────────────────────────────────────────────

    public function mine(): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->mineData()]);
    }

    public function act(Request $request): JsonResponse
    {
        $data = $this->step($request);
        $trip = DriverTrip::where('driver_id', Auth::id())->find($data['trip_id'] ?? 0);
        if (!$trip) {
            return response()->json(['status' => false, 'message' => 'Ese viaje no es tuyo.'], 403);
        }

        return $this->answerWith(fn () => $this->trips->act($trip, $data['action'], $data, Auth::user()), fn () => $this->mineData());
    }

    private function mineData(): array
    {
        $trip = $this->trips->currentFor((int) Auth::id());

        return ['trip' => $trip ? $this->trips->present($trip) : null, 'next_date' => $this->trips->nextDate((int) Auth::id()), 'call' => DriverTrips::call()];
    }

    /** La foto que tomó la agencia de una pieza mala: solo las de su viaje. */
    public function badPhoto(\App\Models\BadPiece $piece, \App\Services\Inventory\BadPieces $bad)
    {
        $trip = $this->trips->currentFor((int) Auth::id());
        abort_unless($trip && collect($this->trips->present($trip)['bad'])->contains('id', (int) $piece->id), 403, 'Esa pieza no es de tu viaje.');

        return $bad->photo($piece->custodyCase?->photo_path);
    }

    // ── El dueño ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function index(): JsonResponse
    {
        $open = DriverTrip::whereIn('status', DriverTrip::OPEN)->orderBy('trip_date')->orderBy('id')->get();
        $past = DriverTrip::whereNotIn('status', DriverTrip::OPEN)->orderByDesc('updated_at')->limit(10)->get();

        return response()->json(['status' => true, 'data' => [
            'open' => $open->map(fn ($t) => $this->trips->presentForOwner($t))->all(),
            'past' => $past->map(fn ($t) => $this->trips->presentForOwner($t))->all(),
            'candidates' => $this->trips->candidates(),
            'routes' => array_map(fn ($r) => ['id' => $r['id'], 'name' => $r['name']], array_values(DriverTrips::paths())),
            'drivers' => DriverTrips::drivers()->map(fn ($u) => ['id' => (int) $u->id, 'name' => trim("{$u->names} {$u->surnames}")])->all(),
            'min_pieces' => DriverTrips::MIN_PIECES,
            'call' => DriverTrips::call(),
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'driver_id' => 'required|integer',
            'trip_date' => 'required|date_format:Y-m-d|after_or_equal:today',
            'route_id' => 'required|integer',
            'transfers' => 'required|array|min:1',
            'transfers.*' => 'integer',
        ], ['trip_date.after_or_equal' => 'Elige hoy o un día que viene.', 'transfers.required' => 'Elige al menos un traslado.', 'driver_id.required' => 'Elige el chofer.']);
        $trip = $this->trips->create((int) $data['driver_id'], $data['trip_date'], (int) $data['route_id'], $data['transfers'], (int) Auth::id());

        return response()->json(['status' => true, 'message' => 'Viaje armado. El chofer ya lo tiene en su teléfono.', 'data' => $this->trips->presentForOwner($trip)], 201);
    }

    /** El dueño hace un paso por el chofer, con su motivo. */
    public function actFor(Request $request, DriverTrip $trip): JsonResponse
    {
        $reason = $request->validate(['reason' => 'required|string|min:3|max:500'], ['reason.*' => 'Escribe por qué lo haces tú.'])['reason'];
        $data = $this->step($request);

        return $this->answerWith(fn () => $this->trips->act($trip, $data['action'], $data, Auth::user(), $reason), fn ($t) => $this->trips->presentForOwner($t));
    }

    public function cancel(Request $request, DriverTrip $trip): JsonResponse
    {
        $reason = $request->validate(['reason' => 'required|string|min:3|max:500'], ['reason.*' => 'Escribe por qué se cancela.'])['reason'];
        $onBoard = $this->trips->cancel($trip, $reason, (int) Auth::id());

        return response()->json(['status' => true, 'message' => $onBoard
            ? "Viaje cancelado. El chofer todavía lleva {$onBoard} piezas: termínalas en «En camino» (las malas, en «Piezas en la calle»)."
            : 'Viaje cancelado. Los traslados quedaron libres para otro viaje.']);
    }

    /** A quién llama el botón «Llamar» del chofer. */
    public function setCall(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => 'required|string|max:60', 'phone' => ['required', 'string', 'regex:/^\+?[0-9][0-9 ()\-]{6,20}$/']],
            ['phone.regex' => 'Escribe el teléfono con números, por ejemplo 0414 1234567.', 'name.required' => 'Escribe a quién llama.']);
        $before = DriverTrips::call();
        Setting::set(DriverTrips::SETTING_CALL, $data);
        InventoryAuditLog::record('driver_call_changed', 'setting', 0, $before, $data);

        return response()->json(['status' => true, 'message' => "Listo: el botón «Llamar» llama a {$data['name']}.", 'data' => DriverTrips::call()]);
    }

    // ── La agencia que entrega ────────────────────────────────────────────────────────────────────────────────────

    public function questions(): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->trips->questionsFor((int) Auth::id())]);
    }

    public function answer(Request $request, DriverTripStop $stop): JsonResponse
    {
        $data = $request->validate(['same' => 'required|boolean', 'counts' => 'nullable|array', 'counts.*.item' => 'required|string|max:40', 'counts.*.quantity' => 'required|integer|min:0|max:100000']);
        if ((int) $stop->warehouse?->user_id !== (int) Auth::id()) {
            return response()->json(['status' => false, 'message' => 'Esa pregunta no es de tu bodega.'], 403);
        }
        $said = $data['same'] ? null : collect($data['counts'] ?? [])->mapWithKeys(fn ($c) => [$c['item'] => (int) $c['quantity']])->all();
        if ($said === []) {
            return response()->json(['status' => false, 'message' => 'Escribe cuántas le diste.'], 422);
        }
        try {
            return response()->json(['status' => true, 'message' => $this->trips->answer($stop, (int) Auth::id(), $said)]);
        } catch (ValidationException $e) {
            return response()->json(['status' => false, 'message' => collect($e->errors())->flatten()->first()], 422);
        }
    }

    /** Lo que el chofer dice de una pieza mala y la agencia no ha contestado. */
    public function badQuestions(): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->trips->badQuestionsFor((int) Auth::id())]);
    }

    public function badAnswer(Request $request, \App\Models\BadPiece $piece): JsonResponse
    {
        $data = $request->validate(['ok' => 'required|boolean', 'why' => 'nullable|required_if:ok,false|string|min:3|max:300'], ['why.*' => 'Escribe por qué.']);
        if (!$this->isMine($piece)) {
            return response()->json(['status' => false, 'message' => 'Esa pieza no es de tu bodega.'], 403);
        }
        try {
            return response()->json(['status' => true, 'message' => $this->trips->answerBad($piece, (bool) $data['ok'], trim((string) ($data['why'] ?? '')) ?: null, (int) Auth::id())]);
        } catch (ValidationException $e) {
            return response()->json(['status' => false, 'message' => collect($e->errors())->flatten()->first()], 422);
        }
    }

    /** Las dos fotos, para la agencia que tiene la pieza. */
    public function badQuestionPhoto(\App\Models\BadPiece $piece, string $who, \App\Services\Inventory\BadPieces $bad)
    {
        abort_unless($this->isMine($piece) && $piece->state === \App\Models\BadPiece::ASKING, 403, 'Esa pieza no es de tu bodega.');

        return $bad->photo($who === 'driver' ? $piece->driver_photo : $piece->custodyCase?->photo_path);
    }

    private function isMine(\App\Models\BadPiece $piece): bool
    {
        return (int) \App\Models\Warehouse::whereKey($piece->warehouse_id)->value('user_id') === (int) Auth::id();
    }

    // ── Piezas sueltas ────────────────────────────────────────────────────────────────────────────────────────────

    private function step(Request $request): array
    {
        return $request->validate([
            'trip_id' => 'nullable|integer',
            'action' => ['required', Rule::in(DriverTrips::ACTIONS)],
            'stop_id' => 'nullable|integer',
            'item' => 'nullable|string|max:40',
            'quantity' => 'nullable|integer|min:0|max:100000',
            'key' => 'nullable|string|max:60',
            'ago' => 'nullable|integer|min:0|max:2592000', // hace cuántos segundos lo tocó (sin internet, se manda después)
            'claimed' => 'nullable|boolean',
            'piece' => 'nullable|integer',
            'said' => ['nullable', Rule::in(['bad', 'good', 'missing'])],
            'why' => 'nullable|string|max:300',
            'photo' => 'nullable|string|max:2100000', // data:image/…;base64 (1,5 MB)
        ]);
    }

    /** El teléfono recibe siempre cómo quedó el viaje, también cuando el paso no se pudo. */
    private function answerWith(callable $do, callable $data): JsonResponse
    {
        try {
            $trip = $do();
        } catch (ValidationException $e) {
            return response()->json(['status' => false, 'message' => collect($e->errors())->flatten()->first(), 'data' => $data($this->tripIn())], 422);
        }

        return response()->json(['status' => true, 'message' => 'Listo.', 'data' => $data($trip)]);
    }

    private function tripIn(): ?DriverTrip
    {
        $trip = request()->route('trip');

        return $trip instanceof DriverTrip ? $trip->fresh() : null;
    }
}
