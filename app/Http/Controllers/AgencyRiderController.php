<?php

namespace App\Http\Controllers;

use App\Constants\OrderStatus;
use App\Models\AgencyRider;
use App\Models\Order;
use App\Models\User;
use App\Services\Agencies\AgencyRiderList;
use App\Services\Agencies\AgencyRiders;
use App\Services\Agencies\RiderBrakes;
use App\Services\Agencies\RiderOwners;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * S6 «Mis motorizados» y S7 «Sin devolver, no sale» (dueño, 15/12/2026, con las recomendadas de las preguntas 13 y 14). La
 * agencia administra solo su lista y pide permiso por los suyos; el dueño ve los frenados y los dudosos, deja salir hoy y
 * enciende o apaga el freno. Las reglas, en App\Services\Agencies\AgencyRiderList y RiderBrakes.
 *
 * Motorizado sin teléfono (dueño, 15/12/2026: «no es necesario el número de teléfono, simplemente el nombre del motorizado… No
 * mandes nada de ningún acuerdo»): aquí solo viajan nombres, y el acuerdo de la S3 ya no sale. Los nombres de los motorizados
 * solo los ven su agencia y el dueño; Gerente y Master, en el cuadro de un pedido.
 */
class AgencyRiderController extends Controller
{
    public function __construct(private AgencyRiderList $list, private RiderBrakes $brakes)
    {
    }

    /**
     * GET /custody/riders: el cuadro «¿Qué motorizado lo lleva?» (.224, ampliado en la S6 y la S7). La agencia ve solo los
     * suyos (no importa el ?agency_id= que mande); Admin, Gerente y Master, los de ?agency_id= o los de la agencia del pedido
     * ?order_id=. «current» (y «current_id») es el motorizado que el pedido ya tiene, solo si está hoy en «Asignado a
     * repartidor» (revisión de la .224). «names» sigue como en la .224 (el panel de antes lo lee).
     * S6: «riders», la lista «Mis motorizados» y, al final, los nombres que usó antes y todavía no están en ella (id null). S7:
     * lo de cada uno con el freno (blocked, lo que tiene y cómo se destraba; o el aviso de lo que pasará desde su fecha).
     * Revisión del cambio sin teléfono (rastro, regresiones y pantallas): «list_on» dice si el nombre nuevo que escribe la
     * agencia queda en su lista (el interruptor del dueño, AgencyRiderList::on). Antes lo decía «phone_required»; sin él, el
     * panel prometía «queda en tu lista» también con el interruptor apagado.
     */
    public function index(Request $request): JsonResponse
    {
        $order = $request->filled('order_id') ? Order::find((int) $request->query('order_id')) : null;
        $role = Auth::user()?->role?->description;
        if ($role === 'Agencia') {
            $agencyId = (int) Auth::id();
            $order = $order && (int) $order->agency_id === $agencyId ? $order : null;
        } else {
            $agencyId = (int) ($request->query('agency_id') ?: $order?->agency_id);
        }
        $inAssigned = $order && $order->status_id
            && DB::table('statuses')->where('id', $order->status_id)->value('description') === OrderStatus::ASIGNADO_A_REPARTIDOR;

        $rows = $agencyId ? $this->list->rows($agencyId) : collect();
        $legacy = $agencyId ? $this->list->legacyNames($agencyId) : [];
        $eval = $agencyId && AgencyRiderList::ready() ? $this->brakes->forAgency($agencyId, $rows, $legacy) : [];
        $riders = [];
        foreach ($rows as $row) {
            $riders[] = $this->list->present($row) + ['brake' => $this->brakeFor($eval['id:' . $row->id] ?? null)];
        }
        foreach ($legacy as $name) {
            $riders[] = ['id' => null, 'name' => $name, 'brake' => $this->brakeFor($eval['name:' . AgencyRiders::key($name)] ?? null)];
        }

        // Revisión del arreglo de la .232 (.237; hallazgo 1): el que ya lleva el pedido es su fila de «Mis motorizados» (RiderOwners), con
        // su nombre de HOY. Antes «current» era el nombre guardado en el pedido («Pedro», de cuando Pedro G. se llamaba así) y el
        // cuadro traía elegido al «Pedro» nuevo, que va antes en la lista: si la agencia confirmaba, el pedido pasaba a un inocente
        $current = $currentId = null;
        if ($inAssigned && $order->getAttribute('rider_name') !== null) {
            $owners = (new RiderOwners())->load([(int) $order->agency_id]);
            $currentId = $owners->owner((int) $order->agency_id, $order->getAttribute('agency_rider_id'), (string) $order->getAttribute('rider_name'),
                $order->getAttribute('rider_at'));
            $current = $owners->label((int) $order->agency_id, $currentId, (string) $order->getAttribute('rider_name'));
        }

        return response()->json(['status' => true, 'data' => [
            'agency_id' => $agencyId ?: null,
            'names' => array_values(array_unique(array_column($riders, 'name'))),
            'current' => $current,
            'current_id' => $currentId,
            'riders' => $riders,
            'list_on' => AgencyRiderList::on(),
            'brake' => RiderBrakes::state(),
        ]]);
    }

    /**
     * POST /custody/riders { name }: la agencia agrega un motorizado a «Mis motorizados» (solo el nombre; un «phone» se ignora).
     * «already»: ese nombre ya estaba en su lista y no se agregó a nadie (el panel no lo muestra como «listo»).
     */
    public function store(Request $request): JsonResponse
    {
        $result = $this->list->add((int) Auth::id(), $request->input('name'), Auth::user());

        return $this->answer($result, $result['ok'] ? ['rider' => $this->list->present($result['rider']), 'already' => $result['already']] : []);
    }

    /** PUT /custody/riders/{rider} { name }: corrige el nombre (solo los suyos). */
    public function update(Request $request, int $rider): JsonResponse
    {
        $row = $this->mine($rider);
        if (!$row) {
            return response()->json(['status' => false, 'message' => 'Ese motorizado no está en tu lista.'], 404);
        }
        $result = $this->list->edit($row, $request->input('name'), Auth::user());

        return $this->answer($result, $result['ok'] ? ['rider' => $this->list->present($result['rider'])] : []);
    }

    /** DELETE /custody/riders/{rider}: lo quita de la lista (no lo borra: su historia sigue contando). */
    public function destroy(int $rider): JsonResponse
    {
        $row = $this->mine($rider);
        if (!$row) {
            return response()->json(['status' => false, 'message' => 'Ese motorizado no está en tu lista.'], 404);
        }

        return $this->answer($this->list->remove($row, Auth::user()));
    }

    /** POST /custody/riders/{rider}/ask { reason }: S7, la agencia pide permiso para que su motorizado frenado salga hoy. */
    public function ask(Request $request, int $rider): JsonResponse
    {
        $row = $this->mine($rider);
        if (!$row) {
            return response()->json(['status' => false, 'message' => 'Ese motorizado no está en tu lista.'], 404);
        }

        return $this->answer($this->brakes->ask($row, Auth::user(), $request->input('reason')));
    }

    // ── El dueño ─────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * GET /custody/riders/overview: «Piezas en la calle» › «Motorizados»: el interruptor de la lista, el freno, los que piden
     * permiso y los frenados, y los dudosos.
     */
    public function overview(): JsonResponse
    {
        $dubious = $this->list->dubious();
        $agencies = User::whereIn('id', $dubious->pluck('agency_id')->unique()->all())->pluck('names', 'id');

        return response()->json(['status' => true, 'data' => [
            'ready' => AgencyRiderList::ready(),
            'list' => AgencyRiderList::switchState(),
            ...$this->brakes->overview(),
            'dubious' => $dubious->map(fn (AgencyRider $r) => ['id' => (int) $r->id, 'name' => $r->name, 'agency_id' => (int) $r->agency_id,
                'agency' => $agencies[$r->agency_id] ?? '—', 'flag' => $r->flag, 'at' => $r->flagged_at?->format('d/m G:i')])->values()->all(),
        ]]);
    }

    /** POST /custody/riders/brake { on }: el dueño enciende ya el freno de la S7 o lo apaga. */
    public function brake(Request $request): JsonResponse
    {
        $on = $request->boolean('on');
        $state = $this->brakes->setSwitch($on);

        return response()->json(['status' => true, 'message' => $on ? 'Listo: el freno quedó encendido.' : 'Listo: el freno quedó apagado.', 'data' => $state]);
    }

    /**
     * POST /custody/riders/list { on }: revisión de la S7 (regresiones 5 y trampa 1), el interruptor «Anotar al motorizado nuevo
     * en la lista». Encendido, el motorizado nuevo que escribe una agencia queda en su lista (solo el nombre); apagado, la
     * agencia saca el pedido solo con el nombre, como en la .224. Queda en la auditoría.
     */
    public function listSwitch(Request $request): JsonResponse
    {
        if (!AgencyRiderList::ready()) {
            return response()->json(['status' => false, 'message' => 'Todavía no se puede cambiar. Intenta en un rato.'], 503);
        }
        $on = $request->boolean('on');
        $state = $this->list->setSwitch($on);

        return response()->json(['status' => true, 'message' => $on ? 'Listo: el motorizado nuevo que escribe una agencia queda en su lista «Mis motorizados».'
            : 'Listo: las agencias sacan el pedido solo con el nombre del motorizado, sin guardarlo en su lista.', 'data' => $state]);
    }

    /** POST /custody/riders/{rider}/pass { reason }: «Dejar salir hoy» (solo hoy, con el motivo anotado). */
    public function pass(Request $request, int $rider): JsonResponse
    {
        $row = AgencyRiderList::ready() ? AgencyRider::find($rider) : null;
        if (!$row) {
            return response()->json(['status' => false, 'message' => 'Ese motorizado no existe.'], 404);
        }

        return $this->answer($this->brakes->pass($row, Auth::user(), $request->input('reason')));
    }

    /** POST /custody/riders/{rider}/reviewed: «Ya lo revisé» (el dudoso sale de la lista). */
    public function reviewed(int $rider): JsonResponse
    {
        $row = AgencyRiderList::ready() ? AgencyRider::find($rider) : null;
        if (!$row) {
            return response()->json(['status' => false, 'message' => 'Ese motorizado no existe.'], 404);
        }

        return $this->answer($this->list->review($row, Auth::user()));
    }

    // ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Un motorizado de la lista de la agencia que llama (nunca el de otra). */
    private function mine(int $id): ?AgencyRider
    {
        return $this->list->find((int) Auth::id(), $id);
    }

    /**
     * Lo del freno que ve el cuadro (sin la lista de piezas por dentro, que es del dueño). Revisión de la S7 (fidelidad 6 y
     * trampa 5): del «Dejar salir hoy», solo cuándo; el motivo es del dueño.
     */
    private function brakeFor(?array $e): ?array
    {
        if ($e === null || ($e['reasons'] === [] && $e['pass'] === null)) {
            return null;
        }
        $out = array_intersect_key($e, array_flip(['blocked', 'short', 'message', 'how', 'warning', 'pass', 'asked', 'can_ask']));
        if ($out['pass'] !== null) {
            $out['pass'] = ['at' => $out['pass']['at']];
        }

        return $out;
    }

    private function answer(array $result, array $data = []): JsonResponse
    {
        return response()->json(['status' => $result['ok'], 'message' => $result['message']] + ($data ? ['data' => $data] : []), $result['ok'] ? 200 : 422);
    }
}
