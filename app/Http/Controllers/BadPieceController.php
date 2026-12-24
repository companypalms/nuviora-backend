<?php

namespace App\Http\Controllers;

use App\Models\BadPiece;
use App\Models\DriverTripStop;
use App\Services\Inventory\BadPieces;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/** La mercancía mala, para el dueño: dónde se llevan, dónde está cada una y qué se hace con las que llegaron. Las reglas, en BadPieces. */
class BadPieceController extends Controller
{
    public function __construct(private BadPieces $bad)
    {
    }

    public function index(): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->bad->overview()]);
    }

    /** A dónde se llevan. Sin dirección, los viajes no llevan piezas malas. */
    public function setPlace(Request $request): JsonResponse
    {
        $data = $request->validate(['address' => 'required|string|min:5|max:255', 'maps_url' => ['nullable', 'string', 'max:500', 'regex:#^https://(maps\.app\.goo\.gl|goo\.gl|(www\.)?google\.[a-z.]+|maps\.google\.[a-z.]+)/#i']],
            ['address.*' => 'Escribe la dirección completa.', 'maps_url.*' => 'Pega el enlace de Google Maps, o déjalo vacío.']);
        $this->bad->setPlace($data['address'], $data['maps_url'] ?? null);

        return $this->done('Listo: el chofer las deja ahí desde el próximo viaje que armes.');
    }

    /** «Que recoja algo más»: una bolsa con cosas que no están en el inventario. */
    public function addBag(Request $request): JsonResponse
    {
        $data = $request->validate(['warehouse_id' => 'required|integer', 'note' => 'required|string|min:3|max:300'], ['warehouse_id.*' => 'Elige en qué agencia se recoge.', 'note.*' => 'Escribe qué tiene que recoger.']);

        return $this->run(function () use ($data) {
            $this->bad->addBag((int) $data['warehouse_id'], $data['note'], (int) Auth::id());

            return 'Listo: el chofer la recoge en su próximo viaje.';
        });
    }

    public function removeBag(BadPiece $piece): JsonResponse
    {
        return $this->run(function () use ($piece) {
            $this->bad->removeBag($piece, (int) Auth::id());

            return 'Listo: ya no la recoge.';
        });
    }

    /** «La decido yo»: no espera al chofer. */
    public function takeOver(BadPiece $piece): JsonResponse
    {
        return $this->run(function () use ($piece) {
            $this->bad->takeOver($piece, (int) Auth::id());

            return 'Listo: está en «Te toca decidir».';
        });
    }

    /** «Botar»: las que marcó. No se puede deshacer. */
    public function discard(Request $request): JsonResponse
    {
        $data = $request->validate(['pieces' => 'required|array|min:1', 'pieces.*' => 'integer']);

        return $this->run(function () use ($data) {
            $n = $this->bad->discard($data['pieces'], (int) Auth::id());
            if ($n === 0) {
                throw ValidationException::withMessages(['pieces' => 'Esas piezas ya se decidieron.']);
            }

            return $n === 1 ? 'Listo: 1 pieza botada. Salió del inventario.' : "Listo: {$n} piezas botadas. Salieron del inventario.";
        });
    }

    /** «Está buena, a la venta» (en qué agencia) o «No llegó: es del chofer». */
    public function decide(Request $request, BadPiece $piece): JsonResponse
    {
        $data = $request->validate(['decision' => 'required|in:sell,driver', 'to_warehouse_id' => 'required_if:decision,sell|nullable|integer', 'note' => 'nullable|string|max:300'],
            ['to_warehouse_id.*' => 'Elige a qué agencia va.']);

        return $this->run(fn () => $this->bad->decideDelivered($piece, $data['decision'], $data['to_warehouse_id'] ?? null, (int) Auth::id(), $data['note'] ?? null));
    }

    /** Un viaje cancelado con piezas malas en el carro: «Ya las dejó». */
    public function received(int $trip): JsonResponse
    {
        return $this->run(function () use ($trip) {
            if ($this->bad->received($trip) === 0) {
                throw ValidationException::withMessages(['trip' => 'Ese viaje no lleva piezas malas.']);
            }

            return 'Listo: quedaron en «Piezas malas».';
        });
    }

    /** Las dos fotos de una pieza: la de la agencia y la del chofer. */
    public function photo(BadPiece $piece, string $who)
    {
        return $this->bad->photo($who === 'driver' ? $piece->driver_photo : $piece->custodyCase?->photo_path);
    }

    /** La foto de las que dejó el chofer. */
    public function dropPhoto(DriverTripStop $stop)
    {
        return $this->bad->photo($stop->bad_photo);
    }

    private function run(callable $do): JsonResponse
    {
        try {
            return $this->done($do());
        } catch (ValidationException $e) {
            return response()->json(['status' => false, 'message' => collect($e->errors())->flatten()->first()], 422);
        }
    }

    private function done(string $message): JsonResponse
    {
        return response()->json(['status' => true, 'message' => $message, 'data' => $this->bad->overview()]);
    }
}
