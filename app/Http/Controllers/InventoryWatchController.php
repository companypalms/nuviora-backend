<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\Calendar\Calendar;
use App\Services\Inventory\PuntoCero;
use App\Services\Inventory\Watch\Learner;
use App\Services\Inventory\Watch\TheftAlarms;
use App\Services\Inventory\Watch\Watchman;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * .207 El vigilante del inventario, para el dueño: el reporte de hoy, las alertas con su prueba («Es real» / «Falsa alarma»)
 * y encenderlo o apagarlo. Las reglas, en Inventory\Watch\Watchman.
 *
 * S8 · Las alarmas de robo (dueño, 15/12/2026): su propio interruptor, sin el punto cero (GET y POST /inventory-watch/alarms),
 * y las que esperan decisión, para la ventana de «Tu día» («Seguridad del inventario: N por decidir»). Las reglas, en
 * Inventory\Watch\TheftAlarms.
 */
class InventoryWatchController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['status' => true, 'data' => [
            'enabled' => Watchman::enabled(),
            'punto_cero' => PuntoCero::done(), // S8: sin él, el vigilante completo no corre (solo las alarmas de robo)
            'alarms' => TheftAlarms::state(),  // S8
            'report' => Watchman::today(),
            // .208: ordenadas por lo grave y por lo que el dueño decidió antes en las parecidas
            'open' => $this->present(Learner::rank(DB::table('custody_alerts')->where('status', 'open')->orderByDesc('id')->limit(100)->get())),
            'proposals' => Learner::pendingProposals(),
            'radiographies' => array_values(Learner::latestRadiographies()),
            'decided' => $this->present(DB::table('custody_alerts')->where('status', '<>', 'open')->where('decided_at', '>=', now()->subDays(30))->orderByDesc('decided_at')->limit(50)->get()),
        ]]);
    }

    /** S8 GET /inventory-watch/alarms: cómo están las alarmas de robo y las que esperan «Es real» o «Falsa alarma». */
    public function alarms(): JsonResponse
    {
        return response()->json(['status' => true, 'data' => ['state' => TheftAlarms::state(), 'open' => $this->present(TheftAlarms::open())]]);
    }

    /** S8 POST /inventory-watch/alarms { on }: el dueño las enciende o las apaga (queda en la Auditoría). */
    public function setAlarms(Request $request, TheftAlarms $alarms): JsonResponse
    {
        $on = (bool) $request->validate(['on' => 'required|boolean'])['on'];
        $state = $alarms->set($on);

        return response()->json(['status' => true, 'data' => $state, 'message' => $state['on']
            ? 'Las alarmas de robo quedaron encendidas: revisan cada día a las 4:30 a. m. (hora de Venezuela).'
            : 'Las alarmas de robo quedaron apagadas. Las que ya salieron siguen en «Tu día» hasta que las marques.']);
    }

    /** POST /inventory-watch/alerts/{id}/decide { status: real|false_alarm, note } */
    public function decide(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['status' => 'required|in:real,false_alarm', 'note' => 'nullable|string|max:300']);
        $updated = DB::table('custody_alerts')->where('id', $id)->where('status', 'open')
            ->update(['status' => $data['status'], 'note' => $data['note'] ?? null, 'decided_by' => Auth::id(), 'decided_at' => now(), 'updated_at' => now()]);
        if ($updated) {
            Calendar::forgetToday(); // S8: «Seguridad del inventario: N por decidir» baja al momento
        }

        return response()->json(['status' => (bool) $updated, 'message' => $updated ? ($data['status'] === 'real' ? 'Anotado: es real.' : 'Anotado: falsa alarma.') : 'Esa alerta ya estaba decidida.'], $updated ? 200 : 422);
    }

    /** .208 POST /inventory-watch/proposals/{id}/approve: el conteo sorpresa sale hacia la agencia. */
    public function approve(int $id, Learner $learner): JsonResponse
    {
        $count = $learner->approve($id, (int) Auth::id());

        return response()->json(['status' => (bool) $count, 'message' => $count ? 'Conteo sorpresa pedido: a la agencia le llegó el aviso.' : 'Esa propuesta ya estaba decidida.'], $count ? 200 : 422);
    }

    public function dismiss(int $id, Learner $learner): JsonResponse
    {
        $ok = $learner->dismiss($id, (int) Auth::id());

        return response()->json(['status' => $ok, 'message' => $ok ? 'Esta semana no.' : 'Esa propuesta ya estaba decidida.'], $ok ? 200 : 422);
    }

    /** POST /inventory-watch/toggle { enabled } */
    public function toggle(Request $request): JsonResponse
    {
        $data = $request->validate(['enabled' => 'required|boolean']);
        Setting::set(Watchman::SETTING_ENABLED, $data['enabled'] ? '1' : '0');

        return response()->json(['status' => true, 'message' => $data['enabled'] ? 'El vigilante quedó encendido.' : 'El vigilante quedó apagado.']);
    }

    /** Cada alerta como la leen las pantallas. */
    private function present(Collection $alerts): Collection
    {
        $names = DB::table('users')->pluck('names', 'id');

        return $alerts->map(fn ($a) => [
            'id' => (int) $a->id,
            'kind' => $a->kind,
            'kind_label' => Watchman::KINDS[$a->kind] ?? $a->kind,
            'agency' => $a->agency_id ? (string) ($names[$a->agency_id] ?? '') : null,
            'order_id' => $a->order_id ? (int) $a->order_id : null, // S8: «Ver el pedido»
            'title' => $a->title,
            'evidence' => json_decode((string) $a->evidence, true) ?: ['lines' => []],
            'score' => (int) $a->score,
            'status' => $a->status,
            'note' => $a->note,
            'when' => Carbon::parse($a->created_at)->setTimezone(config('app.timezone'))->format('d/m g:i a'),
            'decided_by' => $a->decided_by ? (string) ($names[$a->decided_by] ?? '') : null,
            'learned' => $a->learned ?? null, // .208: lo que el dueño decidió en las parecidas
        ])->values();
    }
}
