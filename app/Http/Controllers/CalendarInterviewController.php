<?php

namespace App\Http\Controllers;

use App\Services\Calendar\CalendarSettings;
use App\Services\Calendar\DayBoard;
use App\Services\Calendar\Interview\Interviewer;
use App\Services\Calendar\Interview\InterviewKeeper;
use App\Services\Calendar\Interview\InterviewRules;
use App\Services\Calendar\Interview\InterviewVoice;
use App\Services\Calendar\Interview\InterviewWriter;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** «Tu entrevista de la mañana» en «Tu día» (24/12/2026). Solo el Admin, por la ruta. Cada respuesta devuelve cómo quedó la entrevista. */
class CalendarInterviewController extends Controller
{
    public function __construct(private Interviewer $interview)
    {
    }

    public function show(): JsonResponse
    {
        return response()->json($this->interview->show(CarbonImmutable::now()));
    }

    public function begin(): JsonResponse
    {
        return response()->json($this->interview->begin(CarbonImmutable::now()));
    }

    public function skip(): JsonResponse
    {
        $this->interview->skip(CarbonImmutable::now());

        return response()->json(['message' => 'Está bien. Tu día sale como siempre.']);
    }

    /** Sus metas en palabras: con la entrevista abierta devuelve cómo quedó. */
    public function goals(Request $request): JsonResponse
    {
        $goals = $request->validate(['goals' => 'present|array|max:' . InterviewRules::MAX_GOALS, 'goals.*' => 'nullable|string|max:120'], ['goals.*.max' => 'Cada meta puede tener hasta 120 letras.'])['goals'];

        return response()->json($this->interview->saveGoals($goals, $request->user(), CarbonImmutable::now()));
    }

    public function said(Request $request): JsonResponse
    {
        $said = $request->validate(['said' => 'present|nullable|string|max:' . InterviewRules::MAX_SAID], ['said.max' => 'Es muy largo: hasta ' . InterviewRules::MAX_SAID . ' letras.'])['said'];

        return response()->json($this->interview->said((string) $said, CarbonImmutable::now()));
    }

    /** El micrófono: lo que dijo, en texto, para la casilla (el audio no se guarda). */
    public function voice(Request $request, InterviewVoice $voice): JsonResponse
    {
        $data = $request->validate(['audio' => 'required|file|max:25600', 'seconds' => 'required|integer|min:0', 'for' => ['required', Rule::in(['todo', 'meta'])]], [
            'audio.required' => 'No llegó el audio. Prueba de nuevo.',
            'audio.max' => 'La grabación es muy larga. Habla por partes.',
            'audio.uploaded' => 'No se pudo subir el audio. Prueba de nuevo.',
        ]);

        return response()->json($voice->write($request->file('audio'), (int) $data['seconds'], $data['for'], CarbonImmutable::now()));
    }

    public function top(Request $request): JsonResponse
    {
        return response()->json($this->interview->top($request->validate(['id' => 'required|string|max:80'])['id'], CarbonImmutable::now()));
    }

    /** answers: id => minutos (0: no sé), o true/false si alguien de Venezuela tiene que contestar. */
    public function answers(Request $request): JsonResponse
    {
        return response()->json($this->interview->answers($request->validate(['answers' => 'required|array|max:2'])['answers'], CarbonImmutable::now()));
    }

    public function task(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => 'required|string|max:80',
            'when' => ['sometimes', Rule::in(InterviewRules::WHEN)],
            'adds' => 'sometimes|boolean',
            'venezuela' => 'sometimes|boolean',
            'start' => 'sometimes|nullable|integer|min:0|max:1440',
            'minutes' => 'sometimes|integer|min:5|max:240',
        ]);
        foreach (['adds', 'venezuela'] as $flag) {
            if (isset($data[$flag])) {
                $data[$flag] = (bool) $data[$flag];
            }
        }

        return response()->json($this->interview->task($data['id'], array_diff_key($data, ['id' => 0]), CarbonImmutable::now()));
    }

    public function step(Request $request): JsonResponse
    {
        return response()->json($this->interview->step($request->validate(['step' => ['required', Rule::in(InterviewRules::STEPS)]])['step'], CarbonImmutable::now()));
    }

    /** «Ponerlo en mi día». */
    public function save(Request $request, InterviewKeeper $keeper): JsonResponse
    {
        return response()->json($keeper->save($request->user(), CarbonImmutable::now()));
    }

    public function undo(Request $request, InterviewKeeper $keeper): JsonResponse
    {
        $keeper->undo($request->validate(['undo' => 'required|string|max:60'])['undo'], $request->user(), CarbonImmutable::now());

        return response()->json(['message' => 'Volvió todo como estaba.']);
    }

    /** Encender o apagar su IA. */
    public function saveAi(Request $request, CalendarSettings $settings): JsonResponse
    {
        $on = (bool) $request->validate(['on' => 'required|boolean'])['on'];
        if ($on && !InterviewWriter::ready()) {
            throw ValidationException::withMessages(['on' => 'La IA no está conectada en este servidor. La entrevista se puede hacer igual, sin ella.']);
        }
        $settings->saveInterviewAi($on, $request->user(), CarbonImmutable::now());

        return response()->json(['message' => $on ? 'Encendida: la IA separa tus tareas y te dice qué suma a tus metas.' : 'Apagada: la entrevista sigue, y tú marcas qué suma.']);
    }

    /** Si una tarea espera la respuesta de alguien en Venezuela (desde su ventana, en «Tu día»). */
    public function waits(Request $request, DayBoard $board): JsonResponse
    {
        $data = $request->validate(['item_key' => ['required', 'string', 'max:60', 'regex:/^(note|rule|expense|group):\w+$/'], 'on' => 'required|boolean']);

        return response()->json(['message' => $board->waits($data['item_key'], (bool) $data['on'], $request->user())]);
    }
}
