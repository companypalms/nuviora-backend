<?php

namespace App\Http\Controllers;

use App\Models\CreativeBatch;
use App\Models\CreativeBatchPiece;
use App\Models\MetaCreative;
use App\Models\StoredFile;
use App\Services\Editors\Commissions;
use App\Services\Files\FileStore;
use App\Services\Files\Uploads;
use App\Services\Meta\Products\ProductModes;
use App\Services\Meta\Queue\EditorFacts;
use App\Services\Meta\Queue\EditorRules;
use App\Services\Meta\Queue\EditorTeam;
use App\Services\Meta\Queue\EditorWork;
use App\Services\Meta\Queue\HookSource;
use App\Services\Meta\Queue\PieceChecks;
use App\Services\Meta\Queue\PieceDrafts;
use App\Services\Meta\Queue\PieceFunnel;
use App\Services\Meta\Queue\PieceLessons;
use App\Services\Meta\Queue\QueueProposer;
use App\Services\Metrics\Period;
use App\Services\Metrics\Readers\TeamReader;
use App\Services\Metrics\Team\EditorKpis;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Las pantallas de los editores (Etapa 5, paso 5a): "Mis encargos" para los dos y, para el editor líder, "Encargos del
 * equipo" (asignar y revisar); y "Mis resultados" (paso 5b). Solo entran los roles "Editor líder" y "Editor de video", y
 * RestrictLimitedRoles no les deja llegar a ninguna otra parte de la API. Los permisos de cada encargo son los de
 * EditorRules. Sin dinero, salvo la comisión del líder (`.153`: solo su monto, aprobado por el dueño).
 */
class EditorQueueController extends Controller
{
    /** Los terminados (en banca, en test, testeados o descartados) que se siguen mostrando, en días. */
    private const RECENT_DAYS = 14;

    public function index(Request $request)
    {
        $user = $request->user();
        $who = EditorWork::who($user);
        $leader = $who['role'] === EditorRules::LEADER;
        $batches = $this->visible($who)->with(EditorWork::WITH)->get();
        // .88: por qué hace falta cada uno y para cuándo (en palabras, sin montos)
        $demand = QueueProposer::demandToday();
        // .99: lo de un producto en pausa, en liquidación o abandonado no hace falta (y lo suyo está en espera)
        $stopped = ProductModes::stoppedIds();
        // .175: cómo va cada uno hoy contra la meta (el líder ve a todos; el editor, lo suyo)
        $team = EditorTeam::today();
        $mine = collect($team)->firstWhere('id', $user->id);
        $pending = EditorRules::pending($who, EditorWork::states($batches));
        if ($leader) {
            $pending = self::withFree($pending, count(array_filter($team, fn ($e) => $e['free'])));
        }

        return response()->json([
            'me' => ['id' => $user->id, 'name' => trim($user->names . ' ' . ($user->surnames ?? '')), 'leader' => $leader],
            'batches' => array_map(fn ($b) => $b + ['need' => $demand['batches'][$b['id']] ?? null], EditorWork::present($batches, $who)),
            // .94: cada editor con lo que tiene y el sugerido para el próximo
            'editors' => $leader ? EditorWork::editorsWithLoad() : [],
            'pending' => $pending,
            // .175: la meta, cómo va quien mira hoy y, para el líder, su equipo (con el horario) y lo que se puede adelantar
            // El editor de video recibe su horario y si está libre, nunca la meta ni cuántos lleva
            // Con quién conviene hablar: a alguien se le repitió el mismo punto
            'talks' => $leader ? PieceLessons::talks() : [],
            // Lo suyo que ya está en la banca y al que le llegó un aviso después
            // Las BOFU que esperan su «sí»
            'bofu' => $leader ? PieceFunnel::waiting() : [],
            'late_alerts' => $leader ? \App\Services\Meta\Queue\PieceWatch::lateOf($user) : [],
            // «Enséñale a la IA»: cuántos creativos van juzgados
            'teach' => \App\Services\Meta\Queue\PieceWatch::teaching($who),
            'goal' => $leader ? EditorTeam::goal() : null,
            'me_today' => EditorTeam::ofMine($mine, $leader),
            'team' => $leader ? self::withSchedules($team, $user) : [],
            'advance' => $leader ? EditorTeam::advance() : [],
            // .177: cuántos productos nuevos hay en la cola (los ve todos en "Productos nuevos")
            'queued' => $leader ? count(\App\Services\Meta\Products\ProductQueue::ids()) : 0,
            // .88: para el líder, lo que hace falta y no se pudo pedir, y si alcanza el equipo
            'unfilled' => $leader ? array_values(array_filter($demand['unfilled'], fn ($u) => !in_array((int) $u['product_id'], $stopped, true))) : [],
            // .99: para el líder, los encargos en espera porque su producto está parado (para que sepa dónde están)
            'on_hold' => $leader ? self::onHold($stopped) : [],
            'forecast' => $leader ? QueueProposer::forecast() : null,
            'today' => now(config('app.timezone'))->toDateString(),
            // .89: entrega + los días de correcciones = lista en la banca
            'corrections_days' => (int) (new \App\Services\Meta\Decisions\DecisionSettings())->get()['corrections_days'],
            // .90: se entrega subiendo cada archivo al sistema (apagado: con el enlace de Drive)
            'uploads' => FileStore::on(),
            // .133: los formatos para elegir al entregar
            'styles' => \App\Services\Meta\Queue\EditorRules::deliveryStyles(),
            // .94: los números del juego (racha, a la primera, ganadores; para el líder, también los del equipo)
            'game' => \App\Services\Meta\Queue\EditorGame::for($who, now(config('app.timezone'))->toDateString(),
                (int) (new \App\Services\Meta\Decisions\DecisionSettings())->get()['corrections_days']),
        ]);
    }

    /**
     * `.177`/`.180`: "Productos" del líder: todos los productos con los que trabaja el equipo (la cola del dueño, los que
     * están en testeo y los que venden) con la hoja de cada uno, lo que el equipo está haciendo del testeo y el equipo hoy
     * (para elegir a quién dárselo al adelantar).
     */
    public function products(Request $request)
    {
        abort_unless(EditorWork::who($request->user())['role'] === EditorRules::LEADER, 403, 'Esta pantalla la ve el editor líder.');

        return response()->json(\App\Services\Meta\Products\ProductCatalog::forLeader() + ['team' => EditorTeam::today()]);
    }

    /** El número del menú: lo que tiene pendiente (se pide cada pocos minutos). */
    public function summary(Request $request)
    {
        $who = EditorWork::who($request->user());
        $batches = $this->visible($who)->whereIn('status', ['approved', 'production', 'review'])->with('deliveries:id,creative_batch_id,editor_id,review,version')->get();
        $pending = EditorRules::pending($who, EditorWork::states($batches));

        // .175: al líder también le cuenta cada editor libre (la misión de asignarle otro)
        return response()->json(['pending' => $who['role'] === EditorRules::LEADER ? self::withFree($pending, EditorTeam::freeCount()) : $pending]);
    }

    /** `.175`: los editores libres suman al número del líder. */
    private static function withFree(array $pending, int $free): array
    {
        return ['free' => $free, 'total' => (int) ($pending['total'] ?? 0) + $free] + $pending;
    }

    /** `.175`: la franja del equipo con el horario de cada uno, sus días de permiso y si el líder puede cambiarlo. */
    private static function withSchedules(array $team, \App\Models\User $viewer): array
    {
        $extra = collect(EditorTeam::listFor($viewer))->keyBy('id');

        return array_map(fn ($e) => $e + ['can_edit' => (bool) ($extra[$e['id']]['can_edit'] ?? false), 'days_off' => $extra[$e['id']]['days_off'] ?? []], $team);
    }

    /** La última mirada de cada video (PieceLook la limpia y dice qué falta). */
    private const LOOK = ['pieces.*.look' => 'nullable|array', 'pieces.*.look.seen_pct' => 'nullable|integer|min:0|max:100', 'pieces.*.look.seen_by_hand' => 'nullable|boolean',
        'pieces.*.look.aida' => 'nullable|array'];

    /** «Una idea distinta» (PieceIdea) y para quién es cada pieza (PieceFunnel). */
    private const IDEA = ['pieces.*.idea_why' => 'sometimes|nullable|string|max:500', 'pieces.*.idea_reference_ids' => 'sometimes|nullable|array|max:2',
        'pieces.*.idea_reference_ids.*' => 'integer', 'pieces.*.funnel' => 'sometimes|nullable|string|in:tofu,mofu,bofu'];

    public function start(Request $request, CreativeBatch $batch, EditorWork $work)
    {
        $work->start($batch, $request->user());

        return $this->one($request, $batch);
    }

    public function deliver(Request $request, CreativeBatch $batch, EditorWork $work)
    {
        $data = $request->validate([
            'concept' => 'required|string|max:255',
            'angle' => 'required|string|max:120',
            'notes' => 'nullable|string|max:2000',
            'pieces' => 'required|array|max:10',
            'pieces.*.id' => 'required|integer',
            'pieces.*.link' => 'nullable|string|max:1000',
            'pieces.*.file_id' => 'nullable|integer',
            'pieces.*.source' => 'nullable|string|in:reference,own,idea,iteration', // .92
            'pieces.*.reference_id' => 'nullable|integer',
            'pieces.*.hook_reference_id' => 'sometimes|nullable|integer',
            'pieces.*.hook' => 'nullable|string|max:300',
            'pieces.*.style' => 'nullable|string|max:30', // .133: el formato de cada pieza (EditorWork lo revisa)
            // Lo que contestó de su checklist (PieceChecks)
            'pieces.*.points' => 'nullable|array',
            'pieces.*.points.*.state' => 'required|in:ok,note',
            'pieces.*.points.*.reason' => 'nullable|string|max:' . PieceChecks::REASON_MAX,
        ] + self::LOOK + self::IDEA, [
            'concept.required' => 'Escribe el concepto del batch.',
            'angle.required' => 'Escribe el ángulo que usaste.',
        ]);
        $work->deliver($batch, $request->user(), $data);

        return $this->one($request, $batch);
    }

    /** `.90`: el enlace para subir el archivo de una pieza directo al almacén. */
    public function upload(Request $request, CreativeBatch $batch, CreativeBatchPiece $piece, EditorWork $work)
    {
        $data = $request->validate(['name' => 'required|string|max:255', 'mime' => 'nullable|string|max:120', 'size' => 'required|integer|min:1']);

        return response()->json($work->uploadPiece($batch, $piece, $request->user(), $data['name'], (string) ($data['mime'] ?? ''), (int) $data['size']));
    }

    /** El video original que se varía, si no está en el sistema: se sube una sola vez (HookSource). */
    public function original(Request $request, MetaCreative $creative)
    {
        $data = $request->validate(['name' => 'required|string|max:255', 'mime' => 'nullable|string|max:120', 'size' => 'required|integer|min:1']);

        return response()->json(HookSource::upload($creative, $request->user(), $data));
    }

    /** «No lo encuentro»: se entrega igual y el líder lee por qué. */
    public function originalMissing(Request $request, CreativeBatch $batch, EditorWork $work)
    {
        $data = $request->validate(['reason' => 'required|string|min:10|max:300'], ['reason.*' => 'Cuenta en una línea por qué no aparece (10 letras o más).']);
        $work->originalMissing($batch, $request->user(), trim($data['reason']));

        return $this->one($request, $batch);
    }

    /** `.90`: terminó de subir: se revisa que llegó y queda listo para entregar. */
    public function confirm(Request $request, StoredFile $file, Uploads $uploads)
    {
        abort_unless(in_array($file->kind, ['piece', 'reference', 'original'], true), 404); // .92: también el video de una referencia; y el original que se varía
        $file = $uploads->confirm($file, $request->user());
        try {
            PieceDrafts::uploaded($file, $request->user()); // queda guardado aunque cierre la ventana sin entregar
        } catch (\Throwable $e) {
            report($e); // el archivo ya subió: se puede entregar igual
        }

        return response()->json(['file' => $file->payload()]);
    }

    /** Lo que va eligiendo antes de entregar (el formato, de dónde salió, el enlace, la nota): queda guardado aunque cierre. */
    public function draft(Request $request, CreativeBatch $batch, EditorWork $work)
    {
        $data = $request->validate([
            'concept' => 'sometimes|nullable|string|max:255',
            'angle' => 'sometimes|nullable|string|max:120',
            'notes' => 'sometimes|nullable|string|max:2000',
            'pieces' => 'sometimes|array|max:10',
            'pieces.*.id' => 'required|integer',
            'pieces.*.link' => 'sometimes|nullable|string|max:1000',
            'pieces.*.source' => 'nullable|string|in:reference,own,idea,iteration',
            'pieces.*.reference_id' => 'nullable|integer',
            'pieces.*.hook_reference_id' => 'sometimes|nullable|integer',
            'pieces.*.style' => 'nullable|string|max:30',
            'pieces.*.points' => 'sometimes|nullable|array',
            'pieces.*.points.*.state' => 'required|in:ok,note',
            'pieces.*.points.*.reason' => 'nullable|string|max:' . PieceChecks::REASON_MAX,
        ] + self::LOOK + self::IDEA);

        return response()->json(['saved' => $work->saveDraft($batch, $request->user(), $data)]);
    }

    public function assign(Request $request, CreativeBatch $batch, EditorWork $work)
    {
        $data = $request->validate(['editor_id' => 'present|nullable|integer', 'reference_id' => 'sometimes|nullable|integer']);
        $work->assign($batch, $data['editor_id'] !== null ? (int) $data['editor_id'] : null, $request->user(),
            array_key_exists('reference_id', $data) ? ['reference_id' => $data['reference_id'] !== null ? (int) $data['reference_id'] : null] : []);

        return $this->one($request, $batch);
    }

    /** El líder terminó de ver una pieza (PieceViews): queda guardado en ese archivo. */
    public function seen(Request $request, CreativeBatch $batch, CreativeBatchPiece $piece, EditorWork $work)
    {
        $data = $request->validate(['pct' => 'required|integer|min:0|max:100', 'by_hand' => 'sometimes|boolean']);
        $work->seen($batch, $request->user(), (int) $piece->id, (int) $data['pct'], (bool) ($data['by_hand'] ?? false));

        return response()->json(['saved' => true]);
    }

    /** El líder dice si acepta una BOFU, o que la cambie, con su porqué; o que la IA se equivocó al verla. */
    public function bofu(Request $request, CreativeBatchPiece $piece)
    {
        $data = $request->validate(['accept' => 'required|boolean', 'wrong' => 'sometimes|boolean', 'reason' => 'nullable|string|max:' . PieceFunnel::REASON_MAX]);
        $p = PieceFunnel::answer($piece, $request->user(), (bool) $data['accept'] && !($data['wrong'] ?? false), $data['reason'] ?? null, (bool) ($data['wrong'] ?? false));

        return response()->json(['piece' => ['id' => $p->id] + PieceFunnel::show($p, PieceFunnel::names(collect([$p])), EditorRules::LEADER), 'bofu' => PieceFunnel::waiting()]);
    }

    public function review(Request $request, CreativeBatch $batch, EditorWork $work)
    {
        $data = $request->validate(EditorWork::REVIEW_RULES);
        $work->review($batch, $request->user(), (bool) $data['approve'], $data['comment'] ?? null, $data['failures'] ?? null, $data['verdicts'] ?? null);

        return $this->one($request, $batch);
    }

    /**
     * "Mis resultados" (paso 5b): sus indicadores y cómo les fue a sus batches, sin dinero (decisión del dueño). El líder
     * ve además los de cada editor y el total del equipo. El editor solo lee lo suyo: ni siquiera se leen los demás.
     */
    public function results(Request $request, TeamReader $reader)
    {
        $data = $request->validate(['periodo' => 'nullable|in:7d,month,last_month']);
        $user = $request->user();
        $leader = $user->role?->description === EditorRules::LEADER;
        $period = Period::fromPreset($data['periodo'] ?? 'month', null, null, CarbonImmutable::now(config('app.timezone')));
        $people = $reader->people(EditorRules::ROLES);
        $facts = (new EditorFacts())->read($period, $leader ? null : [$user->id]) + ['people' => $people];
        $computed = (new EditorKpis())->compute($facts, $period);
        $metrics = EditorKpis::inResults($leader);
        $strip = fn (?array $p) => ['values' => array_intersect_key($p['values'] ?? [], $metrics), 'details' => array_intersect_key($p['details'] ?? [], $metrics)];
        $names = array_map(fn ($p) => $p['name'], $people);

        return response()->json([
            'period' => $period->toArray(),
            'leader' => $leader,
            // .94: el juego (racha a tiempo, a la primera y ganadores del mes)
            'game' => \App\Services\Meta\Queue\EditorGame::for(EditorWork::who($user), now(config('app.timezone'))->toDateString(),
                (int) (new \App\Services\Meta\Decisions\DecisionSettings())->get()['corrections_days']),
            'metrics' => array_map(fn ($key, $m) => ['key' => $key, 'label' => $m['label'], 'format' => $m['format'], 'better' => $m['better'], 'help' => $m['help']],
                array_keys($metrics), $metrics),
            'me' => $strip($computed['people'][$user->id] ?? null),
            // Sus piezas limpias seguidas y lo que le conviene cuidar; al líder, además, lo que se le pasó
            'pieces' => \App\Services\Meta\Queue\PieceResults::mine($user->id),
            'missed' => $leader ? \App\Services\Meta\Queue\PieceResults::missed($period) : [],
            'team' => $leader ? [
                'totals' => $strip($computed['totals']),
                'people' => array_values(array_map(fn ($id, $p) => ['id' => $id, 'name' => $p['name'], 'group' => $p['group'], 'care' => \App\Services\Meta\Queue\PieceResults::careNames((int) $id)] + $strip($p),
                    array_keys($computed['people']), $computed['people'])),
            ] : null,
            'batches' => array_map(fn ($b) => array_diff_key($b, array_flip(['purchases', 'cpa_vs_c', 'verdicts']))
                + ['result' => EditorRules::result($b['status'], $b['verdicts']), 'editor' => $names[$b['editor_id']] ?? null],
                EditorKpis::batches($facts, $leader ? null : [$user->id])),
        ]);
    }

    /** Lo que ve: el editor, lo suyo; el líder, todo lo aprobado. Lo terminado, solo lo reciente. */
    /**
     * `.99` (dueño: "lo de la banca de creativos, queremos que a él le aparezca en el menú del lado izquierdo… subir los
     * batch que ya tenemos listos y ver lo que está en banca, lo que no está en banca"): la banca, para el líder. Por
     * producto, cuántos hay en la banca, en camino, en Meta y en espera; los de la banca y los que están en Meta; y los
     * probados o descartados de los últimos días. Sin dinero ni resultados.
     */
    /**
     * `.153` (dueño, 2026-11-17: "solo su comisión… no se le explica de ninguna manera de dónde se obtiene ese número… todo
     * como si fuera un juego"): la comisión del líder en la quincena, la barra y el día que cobra. Sin la ganancia ni el %.
     */
    public function commission(Request $request, Commissions $commissions)
    {
        $who = EditorWork::who($request->user());
        abort_unless($who['role'] === EditorRules::LEADER, 403, 'La comisión la ve el editor líder.');

        return response()->json($commissions->current($request->user(), CarbonImmutable::now()));
    }

    public function bank(Request $request)
    {
        $who = EditorWork::who($request->user());
        abort_unless($who['role'] === EditorRules::LEADER, 403, 'La banca la ve el editor líder.');
        $batches = CreativeBatch::whereNotNull('number')->where(fn ($q) => $q->whereIn('status', ['bank', 'testing'])
            ->orWhere(fn ($q) => $q->whereIn('status', ['tested', 'discarded'])->where('status_at', '>=', now()->subDays(self::RECENT_DAYS))))
            // un batch ya hecho mientras se suben sus videos todavía no está en la banca
            ->withoutLoading()
            ->with(EditorWork::WITH)->get();
        $counts = [];
        foreach (CreativeBatch::whereNotNull('number')->whereIn('status', [...ProductModes::HOLD, 'bank', 'testing'])
            ->selectRaw('product_id, status, COUNT(*) as n')->groupBy('product_id', 'status')->get() as $c) {
            $counts[(int) $c->product_id][$c->status] = (int) $c->n;
        }
        // los productos con campañas activas (aunque no tengan nada) y los que tienen algo en la banca, en camino o en Meta
        $products = collect(\App\Services\Meta\AngleStats::products())->keyBy('id');
        $ids = $products->filter(fn ($p) => $p['active_campaigns'] > 0)->keys()->merge(array_keys($counts))->map(fn ($v) => (int) $v)->unique();
        $names = $products->map(fn ($p) => $p['name'])->all() + \App\Models\Product::whereIn('id', $ids->diff($products->keys())->all() ?: [0])
            ->get(['id', 'title', 'showable_name'])->mapWithKeys(fn ($p) => [$p->id => $p->showable_name ?: $p->title])->all();

        return response()->json([
            'products' => ProductModes::bankRows(array_intersect_key($names, array_flip($ids->all())), $counts,
                \App\Models\ProductAdSetting::pluck('mode', 'product_id')->all()),
            'batches' => EditorWork::present($batches, $who),
            'today' => now(config('app.timezone'))->toDateString(),
            'recent_days' => self::RECENT_DAYS,
        ]);
    }

    /** `.99`: los encargos en espera por producto parado: "Comprimax (En pausa): B0100". */
    private static function onHold(array $stopped): array
    {
        $tasks = ProductModes::tasksMany($stopped);
        if ($tasks === []) {
            return [];
        }
        $names = \App\Models\Product::whereIn('id', array_keys($tasks))->get(['id', 'title', 'showable_name'])->mapWithKeys(fn ($p) => [$p->id => $p->showable_name ?: $p->title]);
        $modes = \App\Models\ProductAdSetting::whereIn('product_id', array_keys($tasks))->pluck('mode', 'product_id');

        return collect($tasks)->map(fn ($list, $pid) => ['product_id' => (int) $pid, 'product' => $names[$pid] ?? null,
            'mode_label' => ProductModes::LABELS[$modes[$pid] ?? 'paused'] ?? '', 'codes' => array_values(array_filter(array_column($list, 'code')))])->values()->all();
    }

    private function visible(array $who)
    {
        // .99: sin lo que está en espera (su producto está en pausa, en liquidación o abandonado)
        return ProductModes::withoutHeld(CreativeBatch::query())
            ->where('status', '!=', 'proposed')
            // .95: un batch ya hecho mientras se suben sus videos no es un encargo de nadie
            ->withoutLoading()
            ->where(fn ($q) => $q->whereIn('status', ['approved', 'production', 'review', 'bank'])->orWhere('status_at', '>=', now()->subDays(self::RECENT_DAYS)))
            ->when($who['role'] !== EditorRules::LEADER, fn ($q) => $q->where('editor_id', $who['id']));
    }

    private function one(Request $request, CreativeBatch $batch)
    {
        $who = EditorWork::who($request->user());
        $fresh = CreativeBatch::with(EditorWork::WITH)->findOrFail($batch->id);
        if (!EditorRules::canSee($who, ['status' => $fresh->status, 'editor_id' => $fresh->editor_id])) {
            return response()->json(['batch' => null]); // se lo pasaron a otro editor
        }

        return response()->json(['batch' => EditorWork::present(collect([$fresh]), $who)[0]]);
    }
}
