<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\Inventory\Watch\Watchman;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * .207 El vigilante del inventario, para el dueño: el reporte de hoy, las alertas con su prueba («Es real» / «Falsa alarma»)
 * y encenderlo o apagarlo. Las reglas, en Inventory\Watch\Watchman.
 */
class InventoryWatchController extends Controller
{
    public function index(): JsonResponse
    {
        $names = DB::table('users')->pluck('names', 'id');
        $present = fn ($a) => [
            'id' => (int) $a->id,
            'kind' => $a->kind,
            'kind_label' => Watchman::KINDS[$a->kind] ?? $a->kind,
            'agency' => $a->agency_id ? (string) ($names[$a->agency_id] ?? '') : null,
            'title' => $a->title,
            'evidence' => json_decode((string) $a->evidence, true) ?: ['lines' => []],
            'score' => (int) $a->score,
            'status' => $a->status,
            'note' => $a->note,
            'when' => \Illuminate\Support\Carbon::parse($a->created_at)->setTimezone(config('app.timezone'))->format('d/m g:i a'),
            'decided_by' => $a->decided_by ? (string) ($names[$a->decided_by] ?? '') : null,
        ];

        return response()->json(['status' => true, 'data' => [
            'enabled' => Watchman::enabled(),
            'report' => Watchman::today(),
            'open' => DB::table('custody_alerts')->where('status', 'open')->orderByDesc('score')->orderByDesc('id')->limit(100)->get()->map($present)->values(),
            'decided' => DB::table('custody_alerts')->where('status', '<>', 'open')->where('decided_at', '>=', now()->subDays(30))->orderByDesc('decided_at')->limit(50)->get()->map($present)->values(),
        ]]);
    }

    /** POST /inventory-watch/alerts/{id}/decide { status: real|false_alarm, note } */
    public function decide(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['status' => 'required|in:real,false_alarm', 'note' => 'nullable|string|max:300']);
        $updated = DB::table('custody_alerts')->where('id', $id)->where('status', 'open')
            ->update(['status' => $data['status'], 'note' => $data['note'] ?? null, 'decided_by' => Auth::id(), 'decided_at' => now(), 'updated_at' => now()]);

        return response()->json(['status' => (bool) $updated, 'message' => $updated ? ($data['status'] === 'real' ? 'Anotado: es real.' : 'Anotado: falsa alarma.') : 'Esa alerta ya estaba decidida.'], $updated ? 200 : 422);
    }

    /** POST /inventory-watch/toggle { enabled } */
    public function toggle(Request $request): JsonResponse
    {
        $data = $request->validate(['enabled' => 'required|boolean']);
        Setting::set(Watchman::SETTING_ENABLED, $data['enabled'] ? '1' : '0');

        return response()->json(['status' => true, 'message' => $data['enabled'] ? 'El vigilante quedó encendido.' : 'El vigilante quedó apagado.']);
    }
}
