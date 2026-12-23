<?php

namespace App\Http\Controllers;

use App\Models\AdAngle;
use App\Models\CreativeBatch;
use App\Models\CreativeBatchPiece;
use App\Models\LandingTask;
use App\Models\MetaCreative;
use App\Models\Product;
use App\Models\Setting;
use App\Services\Meta\AngleStats;
use App\Services\Meta\Decisions\DecisionSettings;
use App\Services\Meta\Decisions\MetaDecisions;
use App\Services\Meta\Products\ProductModes;
use App\Services\Meta\Queue\BatchQueue;
use App\Services\Meta\Queue\BatchTracker;
use App\Services\Meta\Queue\EditorWork;
use App\Services\Meta\Queue\QueueProposer;
use App\Services\Meta\Queue\QueueRules;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Meta Ads › Cola y banca (Etapa 5, paso 4a). Solo el Administrador, como todo Meta Ads (los editores tienen sus propias
 * pantallas desde el paso 5a: EditorQueueController). Cada encargo es un batch con sus piezas:
 * - se crea a mano, o lo proponen las reglas cada mañana y lo redacta la IA (paso 4b, QueueProposer), y queda "Propuesto";
 * - al aprobarlo, el sistema le da su B#### y a cada pieza su C####, y entra al final de la cola;
 * - el dueño lo mueve (En producción, En revisión, En banca) o lo descarta con un motivo; desde el paso 5a, el editor
 *   líder lo asigna, el editor lo entrega y el líder lo revisa (el dueño también puede asignar y revisar desde aquí);
 * - "En test" y "Testeado" se ponen solos cuando aparece en Meta y cuando las reglas le dan un veredicto (BatchTracker).
 * Nada de esto toca Meta.
 */
class MetaQueueController extends Controller
{
    /** Los testeados y descartados que se muestran (los más nuevos). */
    private const HISTORY = 60;

    private const WITH = [...EditorWork::WITH, 'approver:id,names', 'statusUser:id,names'];

    public function index(DecisionSettings $settings, MetaDecisions $decisions)
    {
        try {
            (new BatchTracker($decisions))->run();
            \App\Services\Meta\Products\TestingPhase::refresh(); // .65: cierra las rondas de testeo con todos sus resultados
        } catch (\Throwable $e) {
            report($e); // la cola se muestra igual
        }
        $open = CreativeBatch::whereNotIn('status', ['tested', 'discarded'])->get();
        $closed = CreativeBatch::whereIn('status', ['tested', 'discarded'])->orderByDesc('status_at')->limit(self::HISTORY)->get();
        $batches = $open->merge($closed);
        $batches->load(self::WITH);
        $s = $settings->get();
        $demand = QueueProposer::demandToday();
        // .175: lo que hace el equipo por día si cada uno cumple su meta
        $team = \App\Services\Meta\Queue\EditorTeam::capacity();

        return response()->json([
            // .88: por qué hace falta cada uno (lo que ve el líder)
            'batches' => array_map(fn ($b) => $b + ['need' => $demand['batches'][$b['id']] ?? null], self::presentAll($batches)),
            'unfilled' => $demand['unfilled'],
            'forecast' => QueueProposer::forecast(),
            'today' => now(config('app.timezone'))->toDateString(),
            'products' => $this->products($decisions),
            'settings' => [
                'batch_pieces' => (int) $s['batch_pieces'], 'due_days' => (int) $s['due_days'], 'bank_min' => (int) $s['bank_min'], 'bank_max' => (int) $s['bank_max'],
                'video_editors' => $team['people'] ?: (int) $s['video_editors'],
                // .175: la meta de cada editor (también el líder) por los días de su horario
                'capacity' => $team['people'] ? round($team['per_day'], 1) : round($s['video_editors'] * $s['batches_per_editor'] / (1 + $s['corrections_pct'] / 100), 1),
            ],
            'statuses' => QueueRules::STATUSES, 'kinds' => QueueRules::KINDS, 'formats' => QueueRules::FORMATS, 'styles' => QueueRules::STYLES,
            'last_run' => Setting::get(QueueProposer::LAST_RUN),
            'editors' => EditorWork::editorsWithLoad(), // .94: con lo que tiene cada uno y el sugerido
            // Paso 6b: los tests de landing en curso (nunca cambiar creativo y landing a la vez)
            'landing_tests' => LandingTask::with('testLanding')->where('status', 'testing')->get()->map(fn (LandingTask $t) => [
                'product_id' => $t->product_id, 'code' => $t->code(), 'landing' => $t->testLanding?->label(),
                'published_at' => $t->published_at?->toIso8601String(), 'max_days' => (int) $s['landing_test_max_days'],
            ])->values()->all(),
        ]);
    }

    /** Asignar el editor (paso 5a): lo mismo que hace el editor líder. */
    public function assign(Request $request, CreativeBatch $batch, EditorWork $work)
    {
        $data = $request->validate(['editor_id' => 'present|nullable|integer', 'reference_id' => 'sometimes|nullable|integer']);
        $work->assign($batch, $data['editor_id'] !== null ? (int) $data['editor_id'] : null, Auth::user(),
            array_key_exists('reference_id', $data) ? ['reference_id' => $data['reference_id'] !== null ? (int) $data['reference_id'] : null] : []);

        return response()->json(['batch' => $this->presentOne($batch)]);
    }

    /** Aprobar (a la banca) o devolver con un comentario la entrega que espera revisión (paso 5a). Las del líder, solo aquí. */
    public function review(Request $request, CreativeBatch $batch, EditorWork $work)
    {
        $data = $request->validate(EditorWork::REVIEW_RULES);
        $work->review($batch, Auth::user(), (bool) $data['approve'], $data['comment'] ?? null, $data['failures'] ?? null, $data['verdicts'] ?? null);

        return response()->json(['batch' => $this->presentOne($batch)]);
    }

    /** `.148`: devolver al líder un batch de la banca, con una nota y las piezas que están mal (desde la misión de lanzarlo). */
    public function sendBack(Request $request, CreativeBatch $batch, EditorWork $work)
    {
        $data = $request->validate(['note' => 'required|string|max:2000', 'pieces' => 'required|array|min:1', 'pieces.*' => 'integer']);
        $batch = $work->sendBack($batch, Auth::user(), $data['note'], array_map('intval', $data['pieces']));

        return response()->json(['batch' => $this->presentOne($batch)]);
    }

    /** "Proponer ahora": lo mismo que corre con el análisis de la mañana (no repite lo ya propuesto hoy). */
    public function propose(QueueProposer $proposer)
    {
        return response()->json(['run' => $proposer->run(Auth::id())]);
    }

    /** Lo que se elige al crear o editar un encargo de un producto: sus ángulos, sus creativos, sus ciudades y su precio. */
    public function options(Request $request)
    {
        $data = $request->validate(['product_id' => 'required|integer|exists:products,id']);
        $pid = (int) $data['product_id'];

        return response()->json([
            'angles' => AdAngle::where('product_id', $pid)->whereNull('alias_of')->orderBy('code')->get(['code', 'name', 'hypothesis'])->values(),
            'creatives' => MetaCreative::where('product_id', $pid)->orderByRaw("FIELD(status, 'winner', 'testing', 'fatigued', 'loser', 'archived')")
                ->orderBy('label')->get(['id', 'label', 'status', 'angle_code', 'batch_code'])->values(),
            'cities' => DB::table('meta_campaigns as c')->join('cities as ci', 'ci.id', '=', 'c.city_id')->where('c.product_id', $pid)
                ->distinct()->orderBy('ci.name')->get(['ci.id', 'ci.name']),
            'price' => ($p = Product::find($pid, ['price'])) && $p->price !== null ? (float) $p->price : null,
            // .64: los buyer personas de su ficha y lo que le falta a la ficha
            'personas' => array_map(fn ($x) => ['id' => $x['id'], 'name' => $x['name']], ($f = \App\Services\Meta\Products\ProductProfiles::get($pid))['personas']),
            'profile_missing' => \App\Services\Meta\Products\ProductProfileRules::missing($f['profile'], $f['personas']),
        ]);
    }

    public function store(Request $request, MetaDecisions $decisions)
    {
        $data = $this->validated($request, null);
        $batch = DB::transaction(function () use ($data, $decisions) {
            $urgency = $data['urgency'] ?? null;
            if ($urgency === null) {
                $plan = $decisions->forProducts([$data['product_id']])[$data['product_id']]['plan'] ?? null;
                $urgency = $plan['urgency']['level'] ?? null;
            }
            $batch = CreativeBatch::create(array_diff_key($data, ['pieces' => 1]) + ['status' => 'proposed', 'source' => 'owner',
                'urgency' => $urgency, 'created_by' => Auth::id(), 'status_at' => now(), 'status_by' => Auth::id()]);
            $this->savePieces($batch, $data['pieces']);

            return $batch;
        });

        return response()->json(['batch' => $this->presentOne($batch)], 201);
    }

    public function update(Request $request, CreativeBatch $batch)
    {
        $data = $this->validated($request, $batch);
        DB::transaction(function () use ($batch, $data) {
            $batch->fill(array_diff_key($data, ['pieces' => 1, 'product_id' => 1]));
            // .128: lo que el dueño escribe a mano en un encargo de las reglas, el editor lo ve tal cual
            if ($batch->source === 'rules' && $this->typedByHand($batch, $data)) {
                $batch->source = 'owner';
            }
            $batch->save();
            if (array_key_exists('pieces', $data)) {
                $this->savePieces($batch, $data['pieces']);
            }
        });

        return response()->json(['batch' => $this->presentOne($batch)]);
    }

    /** ¿Cambió algún texto de los que lee el editor? */
    private function typedByHand(CreativeBatch $batch, array $data): bool
    {
        if (array_intersect(['test_idea', 'goal', 'keep', 'improve', 'concept', 'audience'], array_keys($batch->getDirty()))) {
            return true;
        }
        $before = $batch->pieces()->pluck('change', 'id');

        return collect($data['pieces'] ?? [])->contains(fn ($p) => trim((string) ($p['change'] ?? '')) !== trim((string) ($before[$p['id'] ?? 0] ?? '')));
    }

    /**
     * .57: lo que "Subir a Meta" va a crear para este batch (la campaña, el ad set que se copia, el nombre, los anuncios
     * con sus archivos de Drive y los textos) y lo que lo impide. Es el simulacro: no escribe nada en Meta.
     */
    public function uploadPlan(CreativeBatch $batch, \App\Services\Meta\Upload\UploadPlanner $planner)
    {
        return response()->json(['plan' => $planner->plan($batch), 'simulation' => true]);
    }

    public function approve(CreativeBatch $batch, BatchQueue $queue)
    {
        return response()->json(['batch' => $this->presentOne($queue->approve($batch, (int) Auth::id()))]);
    }

    /** Mover de estado a mano: los de la cola, a la banca, descartar (con motivo) o volver de un descarte. */
    public function status(Request $request, CreativeBatch $batch)
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(QueueRules::STATUSES))],
            'reason' => 'nullable|string|max:255',
        ]);
        if (!QueueRules::canMove($batch->status, $data['status'], $batch->number !== null)) {
            throw ValidationException::withMessages(['status' => 'No se puede pasar de "' . QueueRules::STATUSES[$batch->status] . '" a "'
                . QueueRules::STATUSES[$data['status']] . '".']);
        }
        if ($data['status'] === 'discarded' && trim((string) ($data['reason'] ?? '')) === '') {
            throw ValidationException::withMessages(['reason' => 'Escribe por qué se descarta.']);
        }
        // Paso 5a: una entrega que espera revisión se aprueba o se devuelve (así el editor sabe qué cambiar)
        if ($batch->status === 'review' && $batch->deliveries()->where('review', 'pending')->exists()) {
            if ($data['status'] === 'bank') {
                return $this->review(new Request(['approve' => true]), $batch, app(EditorWork::class));
            }
            if ($data['status'] !== 'discarded') {
                throw ValidationException::withMessages(['status' => 'Tiene una entrega por revisar: usa "Devolver" para que el editor sepa qué cambiar.']);
            }
        }
        $now = now();
        $batch->forceFill(['status' => $data['status'], 'status_at' => $now, 'status_by' => Auth::id(),
            'discard_reason' => $data['status'] === 'discarded' ? trim($data['reason']) : null,
            'testing_at' => $data['status'] === 'testing' ? ($batch->testing_at ?? $now) : $batch->testing_at,
            'tested_at' => $data['status'] === 'tested' ? ($batch->tested_at ?? $now) : $batch->tested_at,
            'position' => in_array($data['status'], QueueRules::QUEUE, true) && !in_array($batch->status, QueueRules::QUEUE, true)
                ? (int) CreativeBatch::whereIn('status', QueueRules::QUEUE)->max('position') + 1 : $batch->position,
        ])->save();
        // .89: si lo pasaste a la banca y una ciudad lo necesita ya, misión en el análisis de hoy
        if ($data['status'] === 'bank') {
            \App\Services\Meta\Queue\BankArrival::safely($batch);
        }

        return response()->json(['batch' => $this->presentOne($batch)]);
    }

    /** El orden de la cola: los ids en el orden nuevo. */
    public function order(Request $request)
    {
        $data = $request->validate(['ids' => 'required|array|max:500', 'ids.*' => 'integer']);
        DB::transaction(function () use ($data) {
            foreach (array_values($data['ids']) as $i => $id) {
                CreativeBatch::whereKey($id)->whereIn('status', QueueRules::QUEUE)->update(['position' => $i + 1]);
            }
        });

        return response()->json(['status' => true]);
    }

    private function validated(Request $request, ?CreativeBatch $batch): array
    {
        $productId = $batch->product_id ?? (int) $request->input('product_id');
        $data = $request->validate([
            'product_id' => $batch ? 'prohibited' : 'required|integer|exists:products,id',
            'kind' => [$batch ? 'sometimes' : 'required', Rule::in(array_keys(QueueRules::KINDS))],
            'angle_code' => ['sometimes', 'nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9]+$/'],
            'concept' => 'sometimes|nullable|string|max:120',
            'hypothesis' => 'sometimes|nullable|string|max:2000',
            'goal' => 'sometimes|nullable|string|max:2000',
            'test_idea' => 'sometimes|nullable|string|max:2000',
            'improve' => 'sometimes|nullable|string|max:2000',
            'audience' => 'sometimes|nullable|string|max:255',
            // .64: el buyer persona de la ficha de este producto al que le habla
            'persona_id' => ['sometimes', 'nullable', 'integer', Rule::exists('product_personas', 'id')->where('product_id', $productId)],
            'reference_creative_id' => ['sometimes', 'nullable', 'integer', Rule::exists('meta_creatives', 'id')->where('product_id', $productId)],
            'learning_city_id' => 'sometimes|nullable|integer|exists:cities,id',
            'format' => ['sometimes', 'nullable', Rule::in(array_keys(QueueRules::FORMATS))],
            'style' => ['sometimes', 'nullable', Rule::in(array_keys(QueueRules::STYLES))], // .66
            'keep' => 'sometimes|nullable|string|max:2000',
            'offer' => 'sometimes|nullable|string|max:255',
            'deliverables' => 'sometimes|nullable|string|max:2000',
            'urgency' => 'sometimes|nullable|integer|min:1|max:5',
            'due_date' => 'sometimes|nullable|date_format:Y-m-d',
            'learning' => 'sometimes|nullable|string|max:2000',
            'pieces' => [$batch ? 'sometimes' : 'present', 'array', 'max:10'],
            'pieces.*.id' => 'sometimes|nullable|integer',
            'pieces.*.change' => 'nullable|string|max:1000',
            'pieces.*.format' => ['nullable', Rule::in(array_keys(QueueRules::FORMATS))],
        ]);
        if (isset($data['angle_code'])) {
            $data['angle_code'] = strtoupper($data['angle_code']);
        }
        if (in_array($batch?->status, ['tested', 'discarded'], true) && array_diff(array_keys($data), ['learning'])) {
            throw ValidationException::withMessages(['status' => 'De un encargo testeado o descartado solo se puede cambiar el aprendizaje.']);
        }

        return $data;
    }

    /** Las piezas: antes de aprobar se agregan y se quitan; después, las nuevas reciben su número y las numeradas no se quitan. */
    private function savePieces(CreativeBatch $batch, array $pieces): void
    {
        $existing = $batch->pieces()->get()->keyBy('id');
        $keep = [];
        foreach (array_values($pieces) as $i => $p) {
            $piece = isset($p['id']) ? $existing->get($p['id']) : null;
            $piece ??= new CreativeBatchPiece(['creative_batch_id' => $batch->id]);
            $piece->fill(['position' => $i + 1, 'change' => $p['change'] ?? null, 'format' => $p['format'] ?? null])->save();
            if ($batch->number !== null && $piece->number === null) {
                BatchQueue::numberPiece($piece);
            }
            $keep[] = $piece->id;
        }
        $gone = $existing->except($keep);
        if ($gone->contains(fn ($p) => $p->number !== null)) {
            throw ValidationException::withMessages(['pieces' => 'Una pieza que ya tiene su número no se quita: si no va, déjala anotada en su texto.']);
        }
        CreativeBatchPiece::whereIn('id', $gone->keys())->delete();
    }

    /** Los productos con campañas, con su banca contra lo que piden las reglas. */
    private function products(MetaDecisions $decisions): array
    {
        $products = AngleStats::products();
        // .65: los productos en testeo, aunque todavía no tengan campañas
        $testing = \App\Models\ProductProfile::where('phase', 'testing')->whereNotIn('product_id', array_column($products, 'id') ?: [0])->pluck('product_id')->all();
        foreach (Product::whereIn('id', $testing ?: [0])->get(['id', 'title', 'showable_name']) as $p) {
            $products[] = ['id' => $p->id, 'name' => $p->showable_name ?: $p->title, 'campaigns' => 0, 'active_campaigns' => 0];
        }
        $active = array_column(array_filter($products, fn ($p) => $p['active_campaigns'] > 0), 'id');
        try {
            $plans = $decisions->forProducts($active);
        } catch (\Throwable $e) {
            report($e);
            $plans = [];
        }
        $bank = CreativeBatch::whereIn('status', QueueRules::BANK)->get(['product_id', 'status'])->groupBy('product_id');
        $modes = \App\Models\ProductAdSetting::pluck('mode', 'product_id');

        return array_map(function ($p) use ($plans, $bank, $modes) {
            $u = $plans[$p['id']]['plan']['urgency'] ?? null;
            $mode = (string) ($modes[$p['id']] ?? 'normal');

            return $p + [
                // .99: en pausa, en liquidación o abandonado (sus encargos sin terminar quedan en espera)
                'mode' => $mode, 'mode_label' => ProductModes::LABELS[$mode] ?? $mode,
                'bank' => ($bank[$p['id']] ?? collect())->count(),
                'ready' => ($bank[$p['id']] ?? collect())->where('status', 'bank')->count(),
                'urgency' => $u ? ['level' => $u['level'], 'label' => $u['label'], 'to_order' => $u['batches'], 'needed' => $u['needed'] ?? $u['batches']] : null,
                // .65: en testeo (o un testeo que terminó hace poco)
                'testing' => \App\Services\Meta\Products\TestingPhase::summary((int) $p['id']),
            ];
        }, $products);
    }

    private function presentOne(CreativeBatch $batch): array
    {
        $batch = $batch->fresh() ?? $batch;
        $batch->load(self::WITH);

        return self::presentAll(collect([$batch]))[0];
    }

    /** @param \Illuminate\Support\Collection<int, CreativeBatch> $batches */
    private static function presentAll($batches): array
    {
        $angleRows = AdAngle::whereIn('product_id', $batches->pluck('product_id')->unique())->get(['product_id', 'code', 'name', 'hypothesis']);
        $angles = $angleRows->whereNotNull('name')->mapWithKeys(fn ($a) => ["{$a->product_id}:{$a->code}" => $a->name]);
        // .93: de qué trata cada ángulo, para tenerlo a la vista al revisar
        $angleAbout = $angleRows->whereNotNull('hypothesis')->mapWithKeys(fn ($a) => ["{$a->product_id}:{$a->code}" => $a->hypothesis]);

        $who = ['id' => (int) Auth::id(), 'role' => 'Admin'];
        $profiles = \App\Services\Meta\Products\ProductProfiles::many($batches->pluck('product_id')->unique()->all());
        // .87: dónde salió cada uno y para qué ciudades sigue en banca
        $cities = \App\Services\Meta\Queue\BatchCities::of($batches);
        // .90: el archivo de cada pieza, para verlo ahí mismo
        $pieceFiles = \App\Models\StoredFile::payloads($batches->flatMap(fn (CreativeBatch $b) => $b->pieces->pluck('file_id'))->all());

        $stopped = ProductModes::stoppedIds();
        // Fallas viejas 17/12, 7: el modo de cada producto parado, para que la pantalla diga «producto en pausa» o «producto
        // abandonado» (antes decía siempre «en pausa»), como ya se le dice al líder (EditorQueueController::onHold)
        $stoppedModes = \App\Models\ProductAdSetting::whereIn('product_id', $stopped ?: [0])->pluck('mode', 'product_id');

        return EditorWork::sorted($batches)->map(function (CreativeBatch $b) use ($angles, $angleAbout, $who, $profiles, $cities, $pieceFiles, $stopped, $stoppedModes) {
                // .81: qué prueba cada pieza, su hipótesis, por qué ese formato y, al terminar el test, si ganó
                $pieces = $b->pieces->map(fn (CreativeBatchPiece $p) => ['id' => $p->id, 'code' => $p->code(), 'change' => $p->change, 'format' => $p->format,
                    'link' => $p->link, 'file' => $pieceFiles[$p->file_id] ?? null, 'hook' => $p->hook,
                    'test_label' => \App\Services\Meta\Queue\PieceRules::TESTS[$p->test ?? $b->kind] ?? null,
                    'style_label' => \App\Services\Meta\Queue\PieceRules::formatLabel($p->style), 'hypothesis' => $p->hypothesis, 'reason' => $p->reason,
                    'result' => $p->result])->values()->all();
                $onHold = in_array((int) $b->product_id, $stopped, true) && in_array($b->status, ProductModes::HOLD, true);
                $out = [
                    'id' => $b->id, 'code' => $b->code(), 'product_id' => $b->product_id, 'product' => $b->product?->showable_name ?: $b->product?->title,
                    'status' => $b->status, 'status_label' => QueueRules::STATUSES[$b->status] ?? $b->status, 'status_at' => $b->status_at?->toIso8601String(),
                    'status_by' => $b->statusUser?->names, 'position' => $b->position, 'source' => $b->source,
                    'kind' => $b->kind, 'angle_code' => $b->angle_code, 'angle_name' => $angles["{$b->product_id}:{$b->angle_code}"] ?? null,
                    // .99: qué hay que hacer, en una frase, y si está en espera (su producto está en pausa o abandonado; en
                    // liquidación ya no, desde la .188), con el nombre de ese modo («En pausa» o «Abandonado»)
                    'task' => EditorWork::task($b, $angles["{$b->product_id}:{$b->angle_code}"] ?? null),
                    'on_hold' => $onHold,
                    'hold_label' => $onHold ? (ProductModes::LABELS[(string) ($stoppedModes[$b->product_id] ?? '')] ?? null) : null,
                    'angle_about' => $angleAbout["{$b->product_id}:{$b->angle_code}"] ?? null,
                    'concept' => $b->concept, 'hypothesis' => $b->hypothesis, 'goal' => $b->goal, 'test_idea' => $b->test_idea, 'improve' => $b->improve, 'audience' => $b->audience,
                    'persona_id' => $b->persona_id, 'testing_round' => $b->testing_round,
                ] + EditorWork::product($b, $profiles) + [
                    'reference_id' => $b->reference_creative_id, 'reference' => EditorWork::referenceName($b->reference), // .103
                    'city_id' => $b->learning_city_id, 'city' => $b->learningCity?->name, 'format' => $b->format, 'style' => $b->style, 'keep' => $b->keep, 'offer' => $b->offer,
                    'deliverables' => $b->deliverables, 'urgency' => $b->urgency, 'due_date' => $b->due_date?->toDateString(),
                    'approved_at' => $b->approved_at?->toIso8601String(), 'approved_by' => $b->approver?->names,
                    'discard_reason' => $b->discard_reason, 'testing_at' => $b->testing_at?->toIso8601String(), 'tested_at' => $b->tested_at?->toIso8601String(),
                    'result' => $b->result, 'learning' => $b->learning, 'pieces' => $pieces, 'cities' => $cities[$b->id] ?? null,
                    'meta_names' => QueueRules::metaNames($b->number, $b->angle_code, $b->pieces->pluck('number')->all()),
                    'uploads' => \App\Services\Files\FileStore::on(), // .90
                ] + EditorWork::fields($b, $who);

                $out['pieces'] = EditorWork::withOrders($out['pieces'], $b, $out['angle_name']);

                // .128: "Copiar encargo" dice lo mismo que lee el editor
                return $out + ['brief' => QueueRules::brief(EditorWork::withoutAiTexts($out, $b))];
            })->all();
    }
}
