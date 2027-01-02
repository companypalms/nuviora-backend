<?php

namespace App\Http\Controllers;

use App\Models\CalendarNote;
use App\Services\Calendar\AdviceWriter;
use App\Services\Calendar\Advisor;
use App\Services\Calendar\BusyHours;
use App\Services\Calendar\Calendar;
use App\Services\Calendar\CalendarSettings;
use App\Services\Calendar\Interview\Interviewer;
use App\Services\Calendar\DayBoard;
use App\Services\Calendar\Rules\DayHours;
use App\Services\Calendar\Rules\DayPlan;
use App\Services\Calendar\Rules\NoteRules;
use App\Services\Calendar\Rules\Schedule;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * El calendario del dueño (Etapa 3). Solo el Admin, por la ruta. Las notas que anota el dueño y lo que marca como hecho o
 * descartado; no toca pedidos ni dinero. La misma API la usará el asistente de IA (guias/CALENDARIO.md).
 */
class CalendarController extends Controller
{
    /** Lo que se le cambia a una cosa con su hora. */
    private const HOUR_FIELDS = ['start', 'minutes', 'priority', 'alarm'];

    /** Los días entre "from" y "to" (máximo 62), con lo que hay en cada uno. */
    public function index(Request $request, Calendar $calendar): JsonResponse
    {
        $data = $request->validate(['from' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d']);
        $from = CarbonImmutable::parse($data['from']);
        $to = CarbonImmutable::parse($data['to']);
        if ($to->lt($from) || $from->diffInDays($to) + 1 > Calendar::MAX_RANGE_DAYS) {
            throw ValidationException::withMessages(['to' => 'Pide como máximo ' . Calendar::MAX_RANGE_DAYS . ' días, y "hasta" después de "desde".']);
        }

        return response()->json($calendar->range($from, $to, CarbonImmutable::now()));
    }

    /** Lo de hoy, las atrasadas y cuántas quedan ("fresh=1": recién calculado, sin lo guardado del último minuto). */
    public function today(Request $request, Calendar $calendar, Advisor $advisor, Interviewer $interview): JsonResponse
    {
        $now = CarbonImmutable::now();
        $today = $calendar->today($now, $request->boolean('fresh'));

        // 24/12/2026 «Tu asistente»: se calcula cada vez (depende de la hora). Si falla, «Tu día» sale igual
        return response()->json($today + [
            'advice' => rescue(fn () => $advisor->show($today, $now)),
            'interview' => rescue(fn () => $interview->brief($today, $now)),
        ]);
    }

    /** La IA escribe la frase de hoy y el porqué de lo primero (una vez al día; la pantalla lo pide si advice.ask). */
    public function writeAdvice(Advisor $advisor): JsonResponse
    {
        return response()->json(['written' => $advisor->write(CarbonImmutable::now())]);
    }

    /** Encender o apagar la IA de «Tu asistente». */
    public function saveAdviceAi(Request $request, CalendarSettings $settings): JsonResponse
    {
        $on = (bool) $request->validate(['on' => 'required|boolean'])['on'];
        if ($on && !AdviceWriter::ready()) {
            throw ValidationException::withMessages(['on' => 'La IA no está conectada en este servidor. Los consejos salen igual, sin ella.']);
        }
        $settings->saveAdviceAi($on, $request->user(), CarbonImmutable::now());

        return response()->json(['message' => $on ? 'Encendida: tu asistente te escribe una vez al día.' : 'Apagada: los consejos siguen saliendo, sin la IA.']);
    }

    /** Las listas de la ventana "Anotar": tipos y cómo se repite. */
    public function options(): JsonResponse
    {
        return response()->json(['kinds' => NoteRules::KINDS, 'repeats' => Schedule::REPEATS]);
    }

    /** Los recordatorios del sistema: qué hace cada uno, cuándo toca y si está encendido. */
    public function settings(Calendar $calendar): JsonResponse
    {
        return response()->json($calendar->settings());
    }

    /** Enciende o apaga recordatorios y cambia el día de la revisión semanal ("rules": clave => {on, weekday, apart}). */
    public function saveSettings(Request $request, Calendar $calendar): JsonResponse
    {
        $data = $request->validate(['rules' => 'required|array', 'rules.*.on' => 'sometimes|boolean', 'rules.*.weekday' => 'sometimes|nullable', 'rules.*.apart' => 'sometimes|boolean']);
        $result = $calendar->saveSettings($data['rules'], $request->user(), CarbonImmutable::now());

        return response()->json(['message' => 'Recordatorios guardados.'] + $result);
    }

    public function storeNote(Request $request, Calendar $calendar): JsonResponse
    {
        $source = $request->validate(['source' => ['nullable', Rule::in(NoteRules::SOURCES)]])['source'] ?? 'owner';
        $note = $calendar->createNote($request->all(), $request->user(), $source);

        return response()->json(['message' => 'Anotado.', 'id' => $note->id], 201);
    }

    public function updateNote(Request $request, CalendarNote $note, Calendar $calendar): JsonResponse
    {
        abort_if($note->archived_at !== null, 404, 'Esa nota ya se borró.');
        $calendar->updateNote($note, $request->all(), $request->user());

        return response()->json(['message' => 'Nota guardada.']);
    }

    public function archiveNote(Request $request, CalendarNote $note, Calendar $calendar): JsonResponse
    {
        abort_if($note->archived_at !== null, 404, 'Esa nota ya se borró.');
        $calendar->archiveNote($note, $request->user());

        return response()->json(['message' => 'Nota borrada.']);
    }

    /** Marca una aparición como hecha o descartada (due_date: el día que le tocaba de verdad). */
    public function mark(Request $request, Calendar $calendar): JsonResponse
    {
        $data = $request->validate([
            'item_key' => 'required|string|max:60',
            'due_date' => 'required|date_format:Y-m-d',
            'status' => ['required', Rule::in(['done', 'dismissed'])],
            'note' => 'nullable|string|max:250',
            'source' => ['nullable', Rule::in(NoteRules::SOURCES)],
        ]);
        $calendar->mark($data['item_key'], $data['due_date'], $data['status'], $data['note'] ?? null, $request->user(), $data['source'] ?? 'owner');

        return response()->json(['message' => $data['status'] === 'done' ? 'Listo, marcado como hecho.' : 'Descartado.']);
    }

    /** .107: la prioridad o los minutos de una o varias cosas, para todos los días ("items": [{item_key, priority?, minutes?}]). */
    public function savePlan(Request $request, Calendar $calendar): JsonResponse
    {
        $request->validate(['items' => 'required|array|min:1|max:60', 'items.*.item_key' => 'required|string|max:60']);
        $items = array_map(fn ($row) => array_intersect_key((array) $row, array_flip(['item_key', 'priority', 'minutes'])), array_values($request->input('items')));
        $calendar->savePlan($items, $request->user());

        return response()->json(['message' => 'Guardado para todos los días.']);
    }

    /** .107: el orden que puso arrastrando: la prioridad del grupo y sus cosas de arriba hacia abajo. */
    public function reorder(Request $request, Calendar $calendar): JsonResponse
    {
        $data = $request->validate(['priority' => 'required|string', 'item_keys' => 'required|array|min:1|max:100', 'item_keys.*' => 'required|string|max:60']);
        $always = $calendar->reorder($data['priority'], $data['item_keys'], $request->user());

        return response()->json(['message' => $always ? 'Orden guardado para todos los días.' : 'Orden guardado solo por hoy.']);
    }

    /**
     * La prioridad libre (24/12/2026): pasa una cosa a otra etapa, también desde Urgente. "scope": today (solo ese día; "date",
     * hoy si no viene) o always (siempre). "order": el grupo donde se soltó, de arriba hacia abajo ("item_key|due_date").
     */
    public function move(Request $request, Calendar $calendar): JsonResponse
    {
        $data = $request->validate([
            'item_key' => 'required|string|max:60',
            'due_date' => 'required|date_format:Y-m-d',
            'priority' => 'required|string',
            'scope' => ['required', Rule::in(['today', 'always'])],
            'date' => 'nullable|date_format:Y-m-d',
            'order' => 'sometimes|array|max:100',
            'order.*' => 'required|string|max:75',
        ]);
        $now = CarbonImmutable::now();
        $day = isset($data['date']) ? CarbonImmutable::parse($data['date']) : $now->startOfDay();
        $undo = $calendar->move($data['item_key'], $data['due_date'], $data['priority'], $data['scope'], $data['order'] ?? [], $day, $request->user(), $now);
        $label = DayPlan::PRIORITIES[$data['priority']];

        return response()->json([
            'message' => $data['scope'] === 'always' ? "{$label}, siempre." : ($day->isSameDay($now) ? "{$label}, solo hoy." : "{$label}, solo ese día."),
            'undo' => $undo,
        ]);
    }

    /** «Deshacer» un cambio de etapa (la clave que devolvió move). */
    public function undoMove(Request $request, Calendar $calendar): JsonResponse
    {
        $calendar->undoMove($request->validate(['undo' => 'required|string|max:40'])['undo'], $request->user());

        return response()->json(['message' => 'Volvió como estaba.']);
    }

    /** 24/12/2026: la frase en grande de arriba de «Tu día» (vacía: se quita). */
    public function savePhrase(Request $request, Calendar $calendar): JsonResponse
    {
        $data = $request->validate(['phrase' => 'present|nullable|string|max:1000']);
        $phrase = $calendar->savePhrase($data['phrase'] ?? '', $request->user(), CarbonImmutable::now());

        return response()->json(['message' => $phrase === '' ? 'Quitaste la frase.' : 'Frase guardada.', 'phrase' => $phrase]);
    }

    /**
     * 24/12/2026, el día por horas: la hora ("start": minutos desde la medianoche en la hora del dueño, o null sin hora), los
     * minutos, la prioridad o la alarma de una cosa. "date": el día en que se ve; "scope": day (solo ese día), weekday (todos
     * los lunes) o always; "whole": el bloque entero; "join": si cae encima de otra, se juntan (si no, la otra se corre);
     * "room": hace sitio, las que chocan se corren (la semana).
     */
    public function saveHours(Request $request, DayBoard $board): JsonResponse
    {
        $data = $request->validate([
            'item_key' => 'required|string|max:60',
            'due_date' => 'required|date_format:Y-m-d',
            'date' => 'required|date_format:Y-m-d',
            'scope' => ['required', Rule::in(DayHours::SCOPES)],
            'start' => 'sometimes|nullable|integer',
            'minutes' => 'sometimes|integer',
            'priority' => 'sometimes|string',
            'alarm' => 'sometimes|string',
            'whole' => 'sometimes|boolean',
            'join' => 'sometimes|boolean',
            'room' => 'sometimes|boolean',
        ]);
        $patch = array_intersect_key($data, array_flip(self::HOUR_FIELDS));
        if ($patch === []) {
            throw ValidationException::withMessages(['start' => 'No llegó nada para cambiar.']);
        }

        return response()->json($board->save($data['item_key'], $data['due_date'], $data['date'], $data['scope'], $patch,
            $data['whole'] ?? false, $data['join'] ?? true, $request->user(), CarbonImmutable::now(), $data['room'] ?? false));
    }

    /** «Acomodar mi día», «Acomodar mi semana» (con "to", hasta 7 días) y «Quitar las horas» (DELETE). */
    public function arrangeHours(Request $request, DayBoard $board): JsonResponse
    {
        $data = $request->validate(['date' => 'required|date_format:Y-m-d', 'to' => 'sometimes|date_format:Y-m-d|after_or_equal:date']);
        [$date, $to, $by, $now] = [$data['date'], $data['to'] ?? null, $request->user(), CarbonImmutable::now()];
        if ($to !== null && $to > CarbonImmutable::parse($date)->addDays(6)->toDateString()) {
            throw ValidationException::withMessages(['to' => 'Se acomoda como mucho una semana.']);
        }

        return response()->json(match (true) {
            $request->isMethod('delete') => $board->clear($date, $by, $now),
            $to !== null => $board->arrangeWeek($date, $to, $by, $now),
            default => $board->arrange($date, $by, $now),
        });
    }

    /** «Deshacer» un cambio de horas (la clave que devolvió). */
    public function undoHours(Request $request, DayBoard $board): JsonResponse
    {
        $board->undo($request->validate(['undo' => 'required|string|max:40'])['undo'], $request->user());

        return response()->json(['message' => 'Volvió como estaba.']);
    }

    /** Las de un mismo bloque: una u otra ("either") o las dos a la vez. */
    public function saveBlock(Request $request, DayBoard $board): JsonResponse
    {
        $data = $request->validate(['item_keys' => 'required|array|min:2|max:12', 'item_keys.*' => 'required|string|max:60', 'either' => 'required|boolean']);

        return response()->json(['message' => $board->choose($data['item_keys'], (bool) $data['either'], $request->user())]);
    }

    /** Pasa una nota a otro día; con "start" (y minutos, prioridad o alarma), ya con su hora. "room": las que chocan se corren. */
    public function moveDay(Request $request, DayBoard $board): JsonResponse
    {
        $data = $request->validate([
            'item_key' => 'required|string|max:60', 'due_date' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d',
            'start' => 'sometimes|nullable|integer', 'minutes' => 'sometimes|integer', 'priority' => 'sometimes|string', 'alarm' => 'sometimes|string', 'room' => 'sometimes|boolean',
        ]);

        return response()->json($board->moveDay($data['item_key'], $data['due_date'], $data['to'], $request->user(), CarbonImmutable::now(),
            array_intersect_key($data, array_flip(self::HOUR_FIELDS)), $data['room'] ?? false));
    }

    /** «Puede esperar»: pasa varias notas al mismo día, con un solo «Deshacer». */
    public function moveDays(Request $request, DayBoard $board): JsonResponse
    {
        $data = $request->validate(['items' => 'required|array|min:1|max:10', 'items.*.item_key' => 'required|string|max:60', 'items.*.due_date' => 'required|date_format:Y-m-d', 'to' => 'required|date_format:Y-m-d']);

        return response()->json($board->moveDays($data['items'], $data['to'], $request->user(), CarbonImmutable::now()));
    }

    /** «Hoy empiezo a las…». */
    public function saveDayStart(Request $request, Calendar $calendar): JsonResponse
    {
        $start = (int) $request->validate(['start' => 'required|integer'])['start'];
        $calendar->saveDayStart($start, $request->user(), CarbonImmutable::now());

        return response()->json(['message' => 'Tu día empieza a las ' . DayHours::label($start) . '.']);
    }

    /** 02/01/2027: cómo está la conexión con la app personal del dueño (sus horas ocupadas). */
    public function busy(BusyHours $busy): JsonResponse
    {
        return response()->json($busy->state());
    }

    /** Crea el código para conectarla. Se ve esta sola vez; si ya había uno, deja de valer. */
    public function linkBusy(Request $request, BusyHours $busy): JsonResponse
    {
        $key = $busy->link($request->user(), CarbonImmutable::now());

        return response()->json(['key' => $key] + $busy->state())->header('Cache-Control', 'no-store, private');
    }

    /** La desconecta: «Tu día» vuelve a repartir de 7:00 a 19:00, como antes. */
    public function unlinkBusy(BusyHours $busy): JsonResponse
    {
        $busy->unlink();

        return response()->json(['message' => 'Desconectada. Tu día vuelve a contar todas las horas.'] + $busy->state());
    }

    /** .107: "Volver al orden automático". */
    public function resetOrder(Calendar $calendar): JsonResponse
    {
        $calendar->resetOrder();

        return response()->json(['message' => 'Volvió el orden automático.']);
    }

    /** .108: el reloj de una tarea de hoy: start (empezar o seguir), pause, extend (+5 min) o later ("Más tarde"). */
    public function timer(Request $request, string $action, Calendar $calendar): JsonResponse
    {
        $data = $request->validate(['item_key' => 'required|string|max:60', 'due_date' => 'required|date_format:Y-m-d']);
        $calendar->timer($action, $data['item_key'], $data['due_date'], $request->user(), CarbonImmutable::now());

        return response()->json(['message' => match ($action) {
            'start' => 'El reloj está corriendo.',
            'pause' => 'En pausa.',
            'extend' => '5 minutos más.',
            default => 'La dejaste para después.',
        }]);
    }

    /** .108 "Tu hora": la zona en que el dueño ve y anota las horas del calendario. */
    public function saveTimezone(Request $request, Calendar $calendar): JsonResponse
    {
        $data = $request->validate(['timezone' => 'required|string|max:40']);
        $calendar->saveTimezone($data['timezone'], $request->user(), CarbonImmutable::now());

        return response()->json(['message' => 'Listo: las horas de tu calendario van en hora de ' . \App\Services\Calendar\CalendarSettings::ZONES[$data['timezone']] . '.']);
    }

    /** "Deshacer": vuelve a quedar pendiente. */
    public function unmark(Request $request, Calendar $calendar): JsonResponse
    {
        $data = $request->validate(['item_key' => 'required|string|max:60', 'due_date' => 'required|date_format:Y-m-d']);
        $calendar->unmark($data['item_key'], $data['due_date']);

        return response()->json(['message' => 'Vuelve a quedar pendiente.']);
    }
}
