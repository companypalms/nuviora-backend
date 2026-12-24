<?php

namespace App\Http\Controllers;

use App\Models\CreativeBatch;
use App\Models\CreativePieceAlert;
use App\Models\CreativePieceCheck;
use App\Services\Meta\Queue\EditorRules;
use App\Services\Meta\Queue\EditorWork;
use App\Services\Meta\Queue\PieceDrafts;
use App\Services\Meta\Queue\PieceMeasurer;
use App\Services\Meta\Queue\PieceReviewer;
use App\Services\Meta\Queue\PiecePurpose;
use App\Services\Meta\Queue\PieceStage;
use App\Services\Meta\Queue\PieceWatch;
use Illuminate\Http\Request;

/** Los avisos que salen solos de cada archivo (PLAN-CALIDAD-DE-CREATIVOS, pasos 17 a 20). */
class PieceWatchController extends Controller
{
    /** Cómo va cada archivo que está preparando: se pregunta cada pocos segundos mientras falte algo. */
    public function watch(Request $request, CreativeBatch $batch)
    {
        $user = $request->user();
        abort_unless((int) $batch->editor_id === (int) $user->id, 403, 'Este encargo es de otra persona.');
        $drafts = PieceDrafts::of(CreativeBatch::with(['pieces', 'deliveries'])->whereKey($batch->id)->get(), EditorWork::who($user));

        return response()->json(['pieces' => (object) array_map(fn (array $p) => $p['watch'], $drafts[$batch->id]['pieces'] ?? [])]);
    }

    /** «Dejarlo así», con su porqué (o volver a pensarlo). */
    public function answer(Request $request, CreativePieceAlert $alert)
    {
        abort_unless(PieceWatch::ready(), 404);
        $check = PieceWatch::answer($alert, $request->user(), $request->validate(['answer' => 'present|nullable|in:kept,asked', 'cause' => 'nullable|string|max:20', 'reason' => 'nullable|string|max:1000']));

        return response()->json(['watch' => PieceWatch::forEditor($check), 'late_alerts' => PieceWatch::lateOf($request->user())]);
    }

    /** En prueba: «Acertó» o «Se equivocó». Lo dicen el líder y el dueño. */
    public function judge(Request $request, CreativePieceAlert $alert)
    {
        abort_unless(PieceWatch::ready(), 404);
        abort_if(EditorWork::who($request->user())['role'] === EditorRules::EDITOR, 403, 'Esto lo dice quien revisa.');
        $data = $request->validate(['hit' => 'required|boolean']);
        PieceWatch::judge($alert, $request->user(), (bool) $data['hit']);

        return response()->json(['verdict' => $alert->fresh()->verdict]);
    }

    /** ¿Acertó al decir que cumple, o que no cumple, lo que pedía el batch? */
    public function judgePurpose(Request $request, CreativePieceCheck $check)
    {
        abort_unless(PiecePurpose::ready(), 404);
        abort_if(EditorWork::who($request->user())['role'] === EditorRules::EDITOR, 403, 'Esto lo dice quien revisa.');
        PiecePurpose::judge($check, $request->user(), (bool) $request->validate(['hit' => 'required|boolean'])['hit']);

        return response()->json(['answer' => $check->fresh()->ai_purpose_answer]);
    }

    /** Para el dueño: cada aviso con cuánto acierta, y qué falta para encenderlos. */
    public function index()
    {
        return response()->json([
            'alerts' => PieceWatch::stats(), 'judged' => PieceWatch::ready() ? PieceWatch::judged() : ['measured' => 0, 'ai' => 0, 'purpose' => 0, 'compare' => 0], 'trial' => PieceWatch::TRIAL, 'cases' => PieceWatch::CASES,
            'installed' => PieceMeasurer::installed(), 'voice' => PieceMeasurer::hearsVoice(), 'ai_problem' => PieceReviewer::problem(), 'ai_month' => PieceReviewer::month(), 'stage' => PieceStage::stats(), 'purpose' => PiecePurpose::ready() ? PiecePurpose::stats() : null,
            'files' => PieceWatch::ready() ? CreativePieceCheck::where('created_at', '>=', now()->subDays(30))->whereNotNull('measure_status')->selectRaw('measure_status, count(*) as n')->groupBy('measure_status')->pluck('n', 'measure_status') : [],
        ]);
    }

    /** «¿Está funcionando?»: lo de los editores para el dueño, en su panel. */
    public function results(Request $request)
    {
        $data = $request->validate(['preset' => 'nullable|in:' . implode(',', \App\Services\Metrics\Period::PRESETS), 'from' => 'nullable|date', 'to' => 'nullable|date']);
        abort_if(($data['preset'] ?? null) === 'custom' && (empty($data['from']) || empty($data['to'])), 422, 'Elige las dos fechas.');
        $period = \App\Services\Metrics\Period::fromPreset($data['preset'] ?? 'month', $data['from'] ?? null, $data['to'] ?? null, \Carbon\CarbonImmutable::now(config('app.timezone')));

        return response()->json(\App\Services\Meta\Queue\PieceResults::owner($period));
    }

    public function set(Request $request, string $code)
    {
        PieceWatch::set($code, $request->validate(['show' => 'sometimes|in:off,leader,all', 'red' => 'sometimes|boolean']));

        return $this->index();
    }
}
