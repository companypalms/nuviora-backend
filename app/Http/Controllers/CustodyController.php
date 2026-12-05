<?php

namespace App\Http\Controllers;

use App\Models\CustodyCase;
use App\Services\Inventory\CustodyCases;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * .202 Por devolver: la columna del Kanban y la ventana del día siguiente de la agencia, y la pantalla «Piezas en la calle»
 * del dueño. La agencia solo ve y confirma lo suyo; el dueño lo ve todo, confirma por la agencia (con motivo) y decide lo
 * que no vuelve. Las reglas, en Inventory\CustodyCases.
 */
class CustodyController extends Controller
{
    public function __construct(private CustodyCases $custody)
    {
    }

    /** GET /custody/agency: la columna «Por devolver» (la agencia: lo suyo; el dueño: ?agency_id=). */
    public function agency(Request $request): JsonResponse
    {
        $agencyId = $this->isAdmin() ? (int) $request->query('agency_id') : (int) Auth::id();

        return response()->json(['status' => true, 'data' => $agencyId ? $this->byOrder($this->custody->forAgency($agencyId)) : []]);
    }

    /** GET /custody/morning: la ventana del día siguiente (solo la agencia). */
    public function morning(): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->isAdmin() ? ['pieces' => [], 'street' => []] : $this->custody->morning((int) Auth::id())]);
    }

    /** POST /custody/arrive { lines: [{ case_id, qty, damaged }], note }: «Llegó». El dueño, por la agencia, con motivo. */
    public function arrive(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lines' => 'required|array|min:1',
            'lines.*.case_id' => 'required|integer',
            'lines.*.qty' => 'required|integer|min:1',
            'lines.*.damaged' => 'boolean',
            'note' => 'nullable|string|max:300',
        ]);
        $note = trim((string) ($data['note'] ?? ''));
        if ($this->isAdmin() && $note === '') {
            return response()->json(['status' => false, 'message' => 'Escribe por qué lo confirmas tú por la agencia.'], 422);
        }
        $done = 0;
        $messages = [];
        foreach ($data['lines'] as $line) {
            $case = $this->mine((int) $line['case_id']);
            if (!$case) {
                return response()->json(['status' => false, 'message' => 'Esa pieza no es de tu agencia.'], 403);
            }
            $result = DB::transaction(fn () => $this->custody->arrive($case, (int) $line['qty'], (bool) ($line['damaged'] ?? false), (int) Auth::id(),
                $this->isAdmin() ? $note : null));
            $done += $result['ok'] ? 1 : 0;
            if (!$result['ok']) {
                $messages[] = $result['message'];
            }
        }

        return response()->json(['status' => $done > 0, 'message' => $done > 0 ? 'Listo: lo que llegó vuelve a la venta.' : implode(' ', $messages)], $done > 0 ? 200 : 422);
    }

    /** POST /custody/undo { case_ids }: deshacer el último «Llegó» propio, dentro del minuto. */
    public function undo(Request $request): JsonResponse
    {
        $data = $request->validate(['case_ids' => 'required|array|min:1', 'case_ids.*' => 'integer']);
        $last = null;
        foreach ($data['case_ids'] as $id) {
            $case = $this->mine((int) $id);
            if (!$case) {
                return response()->json(['status' => false, 'message' => 'Esa pieza no es de tu agencia.'], 403);
            }
            $last = DB::transaction(fn () => $this->custody->undo($case, (int) Auth::id()));
            if (!$last['ok']) {
                return response()->json(['status' => false, 'message' => $last['message']], 422);
            }
        }

        return response()->json(['status' => true, 'message' => $last['message'] ?? 'Deshecho.']);
    }

    /** POST /custody/answer { answers: [{ case_id, arrived, damaged, reason, note }] }: la ventana del día siguiente. */
    public function answer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'answers' => 'required|array|min:1',
            'answers.*.case_id' => 'required|integer',
            'answers.*.arrived' => 'required|boolean',
            'answers.*.damaged' => 'boolean',
            'answers.*.reason' => 'nullable|string',
            'answers.*.note' => 'nullable|string|max:500',
        ]);
        $errors = [];
        foreach ($data['answers'] as $a) {
            $case = $this->mine((int) $a['case_id']);
            if (!$case || $this->isAdmin()) {
                return response()->json(['status' => false, 'message' => 'Esa pieza no es de tu agencia.'], 403);
            }
            $result = DB::transaction(fn () => $this->custody->answer($case, (bool) $a['arrived'], (bool) ($a['damaged'] ?? false),
                $a['reason'] ?? null, $a['note'] ?? null, (int) Auth::id()));
            if (!$result['ok']) {
                $errors[(string) $case->id] = $result['message'];
            }
        }

        return response()->json(['status' => $errors === [], 'message' => $errors === [] ? 'Gracias: quedó anotado.' : 'Revisa las piezas marcadas.', 'errors' => $errors],
            $errors === [] ? 200 : 422);
    }

    /** GET /custody/overview (el dueño): «Piezas en la calle». */
    public function overview(Request $request): JsonResponse
    {
        $agencyId = (int) $request->query('agency_id') ?: null;

        return response()->json(['status' => true, 'data' => $this->custody->overview($agencyId, trim((string) $request->query('q')) ?: null)]);
    }

    /** GET /custody/cases/{case} (el dueño): el historial de una pieza. */
    public function show(CustodyCase $case): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->custody->present($case) + ['history' => $this->custody->history($case)]]);
    }

    /** POST /custody/cases/{case}/decide { decision: found|lost|charge|wait, note } (el dueño). */
    public function decide(Request $request, CustodyCase $case): JsonResponse
    {
        $data = $request->validate(['decision' => 'required|string', 'note' => 'nullable|string|max:300']);
        $result = DB::transaction(fn () => $this->custody->decide($case, $data['decision'], (int) Auth::id(), $data['note'] ?? null));

        return response()->json(['status' => $result['ok'], 'message' => $result['message']], $result['ok'] ? 200 : 422);
    }

    private function isAdmin(): bool
    {
        return Auth::user()?->role?->description === 'Admin';
    }

    /** La pieza, si es de la agencia que pregunta (el dueño, cualquiera). */
    private function mine(int $id): ?CustodyCase
    {
        $case = CustodyCase::find($id);

        return $case && ($this->isAdmin() || (int) $case->agency_id === (int) Auth::id()) ? $case : null;
    }

    /** Las piezas de la columna, una tarjeta por pedido. */
    private function byOrder(array $cases): array
    {
        return collect($cases)->groupBy('order_id')->map(function ($group) {
            $first = $group->first();
            $deadline = $group->sortBy('deadline_at')->first();

            return [
                'order_id' => $first['order_id'],
                'order' => $first['order'],
                'client' => $first['client'],
                'why' => $first['why'],
                'left' => $first['left'],
                'deadline' => $deadline['deadline'],
                'deadline_at' => $deadline['deadline_at'],
                'overdue' => $group->contains('overdue', true),
                'status' => $group->contains('status', 'late') ? 'late' : ($group->contains('status', 'extended') ? 'extended' : 'pending'),
                'pieces' => $group->values()->all(),
            ];
        })->sortBy([['overdue', 'desc'], ['deadline_at', 'asc']])->values()->all();
    }
}
