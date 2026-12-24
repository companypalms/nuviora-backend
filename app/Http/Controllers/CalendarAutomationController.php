<?php

namespace App\Http\Controllers;

use App\Services\Calendar\Automation\AutomationBoard;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** «Qué automatizar» en «Tu día» (24/12/2026). Solo el Admin, por la ruta. Solo propone: nada de aquí enciende algo. */
class CalendarAutomationController extends Controller
{
    public function index(AutomationBoard $board): JsonResponse
    {
        return response()->json($board->show(CarbonImmutable::now()));
    }

    /** «Me interesa» (yes), «Todavía no» (later), «Esta la hago yo» (mine) o null: vuelve a la lista. */
    public function answer(Request $request, AutomationBoard $board): JsonResponse
    {
        $data = $request->validate(['id' => 'required|string|max:60', 'answer' => ['present', 'nullable', Rule::in(['yes', 'later', 'mine'])]]);
        $message = $board->answer($data['id'], $data['answer'], $request->user(), CarbonImmutable::now());

        return response()->json(['message' => $message]);
    }

    public function storeIdea(Request $request, AutomationBoard $board): JsonResponse
    {
        $idea = $board->addIdea((string) ($request->validate(['text' => 'required|string|max:500'], ['text.required' => 'Escribe qué quieres dejar de hacer.'])['text']), $request->user(), CarbonImmutable::now());

        return response()->json(['message' => 'Anotado.', 'id' => $idea->key], 201);
    }

    /** La IA le busca la manera (hasta un minuto). Si no puede, queda anotado para el lunes. */
    public function adviseIdea(Request $request, AutomationBoard $board): JsonResponse
    {
        $ok = $board->adviseIdea($request->validate(['id' => 'required|string|max:60'])['id']);

        return response()->json(['ok' => $ok, 'message' => $ok ? 'Listo: ya te busqué la manera.' : 'La IA no pudo ahora. Quedó anotado y lo intento otra vez el lunes.']);
    }

    public function destroyIdea(Request $request, AutomationBoard $board): JsonResponse
    {
        $board->removeIdea($request->validate(['id' => 'required|string|max:60'])['id'], CarbonImmutable::now());

        return response()->json(['message' => 'Quitado.']);
    }
}
