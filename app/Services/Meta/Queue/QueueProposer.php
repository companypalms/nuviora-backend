<?php

namespace App\Services\Meta\Queue;

use App\Models\AdAngle;
use App\Models\CreativeBatch;
use App\Models\CreativeBatchPiece;
use App\Models\MetaAnalysis;
use App\Models\ProductAdSetting;
use App\Models\Setting;
use App\Models\User;
use App\Services\Meta\Analysis\AnalysisSender;
use App\Services\Meta\Analysis\MetaAnalyzer;
use App\Services\Meta\Decisions\DecisionSettings;
use App\Services\Meta\Decisions\MetaDecisions;
use App\Services\Meta\Products\AngleProposals;
use App\Services\Meta\Products\ProductProfileRules;
use App\Services\Meta\Products\ProductProfiles;
use App\Services\Meta\Products\ProductQueue;
use App\Services\Meta\Products\TestingPhase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Las propuestas de encargos de cada mañana (Etapa 5, paso 4b), con el análisis de las 00:30 o "Volver a analizar", o con
 * "Proponer ahora" en la cola:
 * 1. las propuestas de días anteriores que nadie aprobó se reemplazan (quedan descartadas, "reemplazada");
 * 2. las reglas deciden cuántos encargos, de qué productos y de qué tipo (ProposalRules), sin repetir lo ya propuesto hoy;
 *    `.64`: solo de los productos con la ficha completa (los demás quedan en missing_profile, para avisarle al dueño);
 *    `.65`: los productos en testeo piden sus batches del testeo (TestingPhase) y no los de las reglas de siempre;
 * 3. la IA los redacta (QueueWriter) y escribe el aprendizaje de los batches que ya se testearon;
 * 4. quedan en "Para aprobar": nada se manda a nadie ni se toca Meta.
 *
 * `.88` (dueño, 2026-11-03: "que al editor líder le aparezca todo lo que tengamos que hacer y el tiempo en que lo
 * necesitamos… sin contar cuántos editores tenemos disponibles… en orden de lo más urgente a lo menos urgente"): cuántos
 * y para cuándo lo dicen las fechas de cada producto (DemandPlanner: hoy y la reserva), sin tope de editores. Lo que ya
 * viene en camino cuenta (se adelanta su fecha); lo que falta se pide, primero la iteración del análisis (AnalysisSender) y
 * después lo que redacta la IA, y le llega directo al líder: aprobado, con su número y su fecha (el dueño lo ve en Cola y
 * banca y puede descartarlo). El porqué de cada uno queda en DEMAND, en palabras y sin montos, para el líder.
 */
class QueueProposer
{
    /** Lo de la última vez (cuándo, cuántos, si redactó la IA), para la pantalla. */
    public const LAST_RUN = 'meta.queue.last_run';

    /** `.88`: lo que necesita cada producto hoy: el porqué de cada encargo y lo que no se pudo pedir (para el líder). */
    public const DEMAND = 'meta.queue.demand';

    /** `.88`: el porqué de los batches de inicio de un producto nuevo. */
    public const START = 'Producto nuevo: uno de sus batches de inicio, para probar sus ángulos.';

    /** `.233`: lo que lee el líder en el batch urgente de un producto sin ficha (sin montos). */
    public const NO_PROFILE = ' Este producto todavía no tiene ficha: es una variación del creativo de referencia (el mismo mensaje).';

    /** `.233`: por qué no se pidió el urgente de un producto sin ficha. */
    public const NO_REFERENCE = 'Falta la ficha del producto y no hay un creativo libre para variar: el dueño completa la ficha para que la IA escriba el encargo.';

    /** Cuántos batches testeados sin aprendizaje se mandan por vez. */
    private const MAX_LEARNINGS = 10;

    public function __construct(
        private ?MetaDecisions $decisions = null,
        private ?QueueWriter $writer = null,
        private DecisionSettings $settings = new DecisionSettings(),
        private ?AnalysisSender $sender = null,
        private AngleProposals $proposals = new AngleProposals(),
    ) {
    }

    /** @return array{at: string, created: int, replaced: int, learnings: int, status: string, model: ?string, error: ?string, missing_profile: list<string>, sent: list<string>, unfilled: int, template_urgent: list<string>} */
    public function run(?int $userId = null, ?MetaAnalysis $analysis = null): array
    {
        $now = now(config('app.timezone'));
        $today = $now->toDateString();
        $s = $this->settings->get();

        $replaced = CreativeBatch::where('status', 'proposed')->where('source', 'rules')->where('proposed_on', '<', $today)
            ->update(['status' => 'discarded', 'discard_reason' => 'Reemplazada por las propuestas del ' . $now->format('d/m') . '.', 'status_at' => now(), 'status_by' => null]);

        $decisions = ($this->decisions ?? app(MetaDecisions::class))->forProducts(MetaAnalyzer::products());
        $pieces = max(1, (int) $s['batch_pieces']);
        // .65: las rondas de testeo que ya tienen todos sus resultados se cierran (con un ganador, el producto pasa a iterar)
        TestingPhase::refresh();
        // .154: si el equipo tiene chance, sale el siguiente de la cola de productos por montar (sus batches se piden abajo)
        (new ProductQueue())->release($decisions, $today, (int) $s['corrections_days']);
        $testingIds = \App\Models\ProductProfile::where('phase', 'testing')->pluck('product_id')->map(fn ($v) => (int) $v)->all();
        // .64: sin ficha completa, la IA no escribe encargos de ese producto (no sabría qué es ni para qué sirve)
        $complete = ProductProfiles::completeIds(array_unique(array_merge(array_keys($decisions), $testingIds)));
        $missingProfile = [];
        foreach ($decisions as $pid => $d) {
            if (!in_array((int) $pid, $complete, true) && ($d['product']['mode'] ?? 'normal') === 'normal' && !in_array((int) $pid, $testingIds, true)) {
                $missingProfile[] = (string) ($d['product']['name'] ?? $pid);
            }
        }
        $missingProfile = array_merge($missingProfile, \Illuminate\Support\Facades\DB::table('products')->whereIn('id', array_diff($testingIds, $complete) ?: [0])
            ->get(['title', 'showable_name'])->map(fn ($p) => $p->showable_name ?: $p->title)->all());
        // .233 (meta-ads-3; dueño, 14/12/2026: "pedir el batch urgente también en testeo/sin stock/sin ficha"): las campañas que
        // esperan el batch urgente de la escalera. Sus productos piden ese batch aunque estén en testeo o sin ficha; sin ficha
        // (iterate_only), como variación de un creativo que funciona, con la plantilla y sin la IA ("sin ficha, la IA no escribe")
        $urgent = BatchAsks::awaiting($decisions);
        $iterOnly = array_values(array_diff(array_keys($urgent), $complete));
        $normal = array_diff_key(array_intersect_key($decisions, array_flip($complete)) + array_intersect_key($decisions, $urgent),
            array_flip(array_diff($testingIds, array_keys($urgent))));
        foreach ($normal as $pid => &$d) {
            $d['profile_angles'] = TestingPhase::profileAngles((int) $pid);
        }
        unset($d);
        // .65: el testeo, solo de los productos en modo normal (no en pausa, abandonados ni en liquidación)
        $stopped = ProductAdSetting::where('mode', '!=', 'normal')->pluck('product_id')->map(fn ($v) => (int) $v)->all();
        // .139: ni el de un producto que salió Malo por su efectividad, mientras el dueño decide
        $stopped = array_merge($stopped, array_keys(array_filter($decisions, fn ($d) => (bool) ($d['product']['worth']['stop'] ?? false))));
        // .88: lo que necesita cada producto y para cuándo; lo que ya viene en camino cuenta (se adelanta su fecha)
        $demand = DemandPlanner::plan($decisions, $testingIds, $s, $today);
        $reasons = [];
        // Revisión de la .233: el porqué se rearma en cada corrida; el de la variación de un producto sin ficha lo sigue diciendo
        $variations = CreativeBatch::whereIn('id', array_merge([0], ...array_map(fn ($pid) => array_keys($demand[$pid]['slots']['covered'] ?? []), $iterOnly)))
            ->where('kind', 'iteration')->pluck('id')->map(fn ($v) => (int) $v)->all();
        foreach ($demand as $pid => $dm) {
            foreach ($dm['slots']['advance'] as $id => $date) {
                CreativeBatch::whereKey($id)->update(['due_date' => $date]);
            }
            foreach ($dm['slots']['covered'] as $id => $date) {
                $reasons[$id] = self::reason($dm, $date, $today) . (in_array((int) $id, $variations, true) ? self::NO_PROFILE : '');
            }
        }
        $quotas = array_filter(array_map(fn ($dm) => $dm['slots']['new'], $demand));
        // 1. La iteración del creativo más importante de cada producto (.71/.78), con las indicaciones del análisis de hoy
        $analysis ??= MetaAnalysis::where('date', $today)->orderByDesc('version')->first();
        // .116: si el dueño eligió un ángulo, el siguiente encargo es de ese ángulo
        $chosen = array_filter($normal, fn ($d) => ($d['profile_angles']['chosen'] ?? null) !== null);
        $sent = $analysis && $quotas ? ($this->sender ?? new AnalysisSender($this->settings))->fill($analysis, array_diff_key($quotas, $chosen)) : ['sent' => [], 'used' => []];
        $done = [];
        foreach ($sent['used'] as $pid => $used) {
            $quotas[$pid] = array_slice($quotas[$pid], count($used));
            $done[$pid] = count($used);
            foreach ($used as $id => $date) {
                // .233: la iteración del análisis de un producto sin ficha también es una variación del creativo de referencia
                $reasons[$id] = self::reason($demand[$pid], $date, $today) . (in_array((int) $pid, $iterOnly, true) ? self::NO_PROFILE : '');
            }
        }
        // 2. Lo demás lo piden las reglas y lo redacta la IA (.64: solo con la ficha completa); el testeo, para la fecha de la reserva
        $later = $now->copy()->addDays((int) $s['reserve_due_days'])->toDateString();
        // .233: el batch que cubre un pedido urgente (anotado, o el de hoy) no entra a la ronda de testeo: es para la ciudad que lo espera
        $keep = BatchAsks::reserved();
        foreach (array_keys($urgent) as $pid) {
            foreach (['covered', 'advance'] as $k) {
                foreach ($demand[$pid]['slots'][$k] ?? [] as $id => $date) {
                    if ($date <= $today) {
                        $keep[] = (int) $id;
                    }
                }
            }
            // Revisión de la .233: también la iteración que el análisis (AnalysisSender) acaba de mandar para hoy en esta corrida
            foreach ($sent['used'][$pid] ?? [] as $id => $date) {
                if ($date <= $today) {
                    $keep[] = (int) $id;
                }
            }
        }
        $testing = array_map(fn ($items) => array_map(fn ($i) => $i + ['due' => $later], $items),
            TestingPhase::candidates(array_values(array_diff(array_intersect($testingIds, $complete), $stopped)), $decisions, array_values(array_unique($keep))));
        // .133: un creativo con una variación sin resultado (o que hoy no se itera) tampoco lo iteran las reglas. .233: tampoco la
        // referencia de una variación urgente sin ficha (todos los creativos activos de esos productos)
        $winners = array_filter(array_map(fn ($d) => (int) ($d['plan']['work']['winner']['id'] ?? 0), $normal));
        $variable = [];
        foreach ($iterOnly as $pid) {
            foreach ($decisions[$pid]['creatives'] ?? [] as $cr) {
                if ($cr['active'] ?? false) {
                    $variable[] = (int) $cr['id'];
                }
            }
        }
        $iterations = IterationRules::state(array_values(array_unique([...array_values($winners), ...$variable])));
        $plan = ProposalRules::plan($normal, array_filter($quotas), $testing, $done,
            ['skip' => array_values(array_unique([...$iterations['busy'], ...($sent['skipped'] ?? [])])), 'prev' => $iterations['prev']], false,
            array_map(fn ($pid) => ['iterate_only' => in_array($pid, $iterOnly, true)], array_combine(array_keys($urgent), array_keys($urgent))));
        // .116: sin ángulos disponibles no se pide nada: la IA se lo propone al dueño (solo a él) en su calendario
        $noAngle = array_unique(array_column(array_filter($plan, fn ($p) => $p['needs_angle'] ?? false), 'product_id'));
        // .233: el urgente sin ficha y sin un creativo libre para variar no se pide (la misión dice por qué)
        $noReference = array_unique(array_column(array_filter($plan, fn ($p) => $p['needs_reference'] ?? false), 'product_id'));
        $plan = array_values(array_filter($plan, fn ($p) => !($p['needs_angle'] ?? false) && !($p['needs_reference'] ?? false)));
        foreach ($noAngle as $pid) {
            $this->proposals->ensure((int) $pid);
        }
        // Lo que no se puede pedir: sin la ficha del producto o sin una ciudad donde probarlo (el líder lo ve igual)
        $planned = array_count_values(array_column($plan, 'product_id'));
        $unfilled = [];
        foreach (array_filter($quotas) as $pid => $dates) {
            foreach (array_slice($dates, (int) ($planned[$pid] ?? 0)) as $date) {
                // .233: `code`, para que BatchAsks anote por qué no se pudo pedir el urgente
                $code = match (true) {
                    in_array($pid, $noAngle, false) => 'angle',
                    in_array($pid, $noReference, false) => 'reference',
                    isset($normal[$pid]) => 'city',
                    default => 'profile',
                };
                $unfilled[] = ['product_id' => (int) $pid, 'product' => $demand[$pid]['product'], 'due' => $date, 'why' => self::reason($demand[$pid], $date, $today),
                    'blocked' => match ($code) {
                        'angle' => 'El dueño tiene que elegir el ángulo.',
                        'reference' => self::NO_REFERENCE,
                        'city' => 'No hay una ciudad activa con stock donde probarlo.',
                        default => 'Falta la ficha del producto: el dueño la completa para que la IA escriba el encargo.',
                    }, 'code' => $code];
            }
        }
        foreach ($plan as $i => &$p) {
            $p['key'] = 'E' . ($i + 1);
            $p['pieces'] = $pieces;
            // .233: la variación urgente sin ficha no va a la IA: no hace falta lo del producto
            $p['context'] = ($p['iterate_only'] ?? false) ? ['personas' => []] : $this->context($p, $decisions);
        }
        unset($p);
        $tested = CreativeBatch::with(['product:id,title,showable_name', 'persona:id,name'])->where('status', 'tested')->whereNull('learning')->whereNotNull('result')
            ->orderBy('tested_at')->limit(self::MAX_LEARNINGS)->get();
        $testedRows = $tested->map(fn (CreativeBatch $b) => [
            'key' => 'T' . $b->id, 'product' => $b->product?->showable_name ?: $b->product?->title, 'code' => (string) $b->code(), 'kind' => $b->kind,
            'angle' => $b->angle_code, 'hypothesis' => $b->hypothesis, 'verdicts' => $b->result['verdicts'] ?? [],
            'spend' => (float) ($b->result['spend'] ?? 0), 'purchases' => (float) ($b->result['purchases'] ?? 0), 'cpa' => $b->result['cpa'] ?? null,
            // .66: qué se probó (para que el aprendizaje diga qué hipótesis ganó o perdió)
            'test_idea' => $b->test_idea, 'persona' => $b->persona?->name, 'style' => $b->style, 'concept' => $b->concept,
        ])->values()->all();

        // Revisión de la .233: template_urgent, los productos sin ficha cuyo batch urgente salió con la plantilla («Cola y banca» lo dice)
        $run = ['at' => now()->toIso8601String(), 'created' => 0, 'replaced' => $replaced, 'learnings' => 0, 'status' => 'nothing', 'model' => null, 'error' => null,
            'missing_profile' => $missingProfile, 'sent' => $sent['sent'], 'unfilled' => count($unfilled), 'template_urgent' => []];
        $created = [];
        if ($plan !== [] || $testedRows !== []) {
            // .233: a la IA, solo lo que tiene ficha; la variación urgente sin ficha sale con la plantilla (si no queda nada, no se la llama)
            $forAi = array_values(array_filter($plan, fn ($p) => !($p['iterate_only'] ?? false)));
            if ($forAi !== [] || $testedRows !== []) {
                [$text, $run] = $this->write($forAi, $testedRows, $run);
            } else {
                $text = ['encargos' => [], 'aprendizajes' => []];
                $run['status'] = config('services.openai.key') ? 'template' : (app()->environment('local') ? 'example' : 'no_ai');
            }
            DB::transaction(function () use ($plan, $text, $testedRows, $tested, $today, $userId, $demand, &$reasons, &$run, &$created) {
                $drafts = collect($text['encargos'] ?? [])->keyBy('clave');
                $queue = new BatchQueue($this->settings);
                foreach ($plan as $p) {
                    // .88: directo al líder, aprobado y con su fecha. Revisión de la .233: la variación urgente sin ficha, siempre con la
                    // plantilla, aunque la IA conteste una clave que no se le mandó
                    $draft = ($p['iterate_only'] ?? false) ? null : ($drafts[$p['key']] ?? null);
                    $batch = $this->create($p, $draft ?? QueueWriter::example([$p], [])['encargos'][0], $today, $userId);
                    $batch->forceFill(['due_date' => $p['due']])->save();
                    $batch = $queue->approve($batch, null);
                    $reasons[$batch->id] = isset($p['testing']) ? self::START : self::reason($demand[$p['product_id']], $p['due'], $today)
                        . (($p['iterate_only'] ?? false) ? self::NO_PROFILE : '');
                    // .233: lo que puede cubrir el pedido urgente (BatchAsks::record). Revisión de la .233: los de la ronda de testeo, no
                    // (con la reserva en 0 días vencen hoy y salen antes que el urgente)
                    if (!isset($p['testing'])) {
                        $created[$p['product_id']][] = ['id' => (int) $batch->id, 'due' => (string) $p['due']];
                    }
                    $run['created']++;
                    if (($p['iterate_only'] ?? false) && !in_array($p['product'], $run['template_urgent'], true)) {
                        $run['template_urgent'][] = (string) $p['product'];
                    }
                }
                $keys = array_column($testedRows, 'key');
                foreach ($text['aprendizajes'] ?? [] as $l) {
                    $b = in_array($l['clave'] ?? '', $keys, true) ? $tested->firstWhere('id', (int) substr($l['clave'], 1)) : null;
                    if ($b && trim((string) $l['texto']) !== '') {
                        $b->forceFill(['learning' => mb_substr(trim($l['texto']), 0, 2000)])->save();
                        $run['learnings']++;
                    }
                }
            });
        }
        // .233: lo que pasó hoy con el pedido urgente de cada ciudad que lo espera (de ahí cuentan sus días). Si falla, el resto queda
        try {
            BatchAsks::record($decisions, $demand, $sent['used'], $created, $unfilled, $today);
        } catch (\Throwable $e) {
            report($e);
        }
        Setting::set(self::LAST_RUN, $run);
        Setting::set(self::DEMAND, ['date' => $today, 'at' => now()->toIso8601String(), 'batches' => (object) $reasons, 'unfilled' => $unfilled]);

        return $run;
    }

    /**
     * `.175` (dueño, 2026-11-23: "el líder de editores sí debe ver absolutamente todo lo que se tiene que hacer… para que él
     * vaya asignando y adelantando creativos si ve que al editor le sobra tiempo o a él mismo"): el líder adelanta algo de
     * "Para adelantar" (EditorTeam::advance).
     * - El siguiente batch de un producto que vende: se arma como los de cada mañana (las reglas y la IA), con la fecha de la
     *   reserva, aprobado y, si eligió a alguien, asignado. Lo que pide el sistema solo sigue igual (`.100`): cuando se lance
     *   el que está pedido, este ya viene en camino y no se pide otro.
     * - Un producto nuevo de la cola: sale ya (como si hubiera chance) y sus batches del testeo se piden en la misma corrida;
     *   el primero queda asignado a quien eligió.
     *
     * @return list<CreativeBatch> lo que se creó
     */
    public function advance(int $productId, User $actor, ?int $editorId = null): array
    {
        $item = collect(EditorTeam::advance())->firstWhere('product_id', $productId);
        if ($item === null) {
            throw ValidationException::withMessages(['product_id' => 'Este producto ya no tiene nada para adelantar: vuelve a abrir la pantalla.']);
        }
        if ($item['kind'] === 'new') {
            $since = now();
            ProductQueue::startNow($productId);
            $this->run($actor->id);
            $made = CreativeBatch::where('product_id', $productId)->where('status', 'approved')->where('created_at', '>=', $since)->orderBy('id')->get()->all();
            $this->remember($made, 'Adelantado por el líder. ' . self::START);
        } else {
            $made = [$this->next($productId, $actor->id, $item['why'])];
        }
        if ($editorId !== null && $made !== []) {
            $made[0] = (new EditorWork())->assign($made[0], $editorId, $actor);
        }

        return $made;
    }

    /** `.175`: el siguiente batch de un producto que vende, armado ahora (las reglas eligen qué y la IA lo redacta). */
    private function next(int $productId, int $userId, string $why): CreativeBatch
    {
        $now = now(config('app.timezone'));
        $today = $now->toDateString();
        $s = $this->settings->get();
        $decisions = ($this->decisions ?? app(MetaDecisions::class))->forProducts([$productId]);
        $d = $decisions[$productId] ?? null;
        if ($d === null) {
            throw ValidationException::withMessages(['product_id' => 'Este producto ya no está activo en Meta: no hay qué adelantar.']);
        }
        $d['profile_angles'] = TestingPhase::profileAngles($productId);
        $winner = (int) ($d['plan']['work']['winner']['id'] ?? 0);
        $iterations = IterationRules::state($winner ? [$winner] : []);
        $due = $now->copy()->addDays((int) $s['reserve_due_days'])->toDateString();
        $done = CreativeBatch::where('product_id', $productId)->where('proposed_on', $today)->count();
        // El dueño (2026-11-23): "nosotros testeamos sin stock, y dependiendo de los resultados de las campañas decidimos si
        // compramos stock o no": lo adelantado no mira el stock y se lanza como cualquier otro
        $plan = ProposalRules::plan([$productId => $d], [$productId => [$due]], [], [$productId => $done], ['skip' => $iterations['busy'], 'prev' => $iterations['prev']], true);
        if (($plan[0]['needs_angle'] ?? false) === true) {
            $this->proposals->ensure($productId);
            self::block($productId, 'A este producto no le queda un ángulo para probar: el dueño tiene que elegir uno (ya se lo pedimos en su calendario).');
        }
        if ($plan === []) {
            self::block($productId, 'No tiene ninguna campaña prendida donde probarlo: no se puede adelantar hoy.');
        }
        $p = $plan[0] + ['key' => 'E1', 'pieces' => max(1, (int) $s['batch_pieces'])];
        $p['context'] = $this->context($p, $decisions);
        $run = ['at' => now()->toIso8601String(), 'created' => 0, 'replaced' => 0, 'learnings' => 0, 'status' => 'nothing', 'model' => null, 'error' => null];
        [$text] = $this->write([$p], [], $run);
        $batch = DB::transaction(function () use ($p, $text, $today, $userId) {
            $draft = collect($text['encargos'] ?? [])->firstWhere('clave', 'E1') ?? QueueWriter::example([$p], [])['encargos'][0];
            $batch = $this->create($p, $draft, $today, $userId);
            $batch->forceFill(['due_date' => $p['due']])->save();

            return (new BatchQueue($this->settings))->approve($batch, null);
        });
        $this->remember([$batch], "Adelantado por el líder. {$why}");

        return $batch;
    }

    /** `.175`: por qué hoy no se puede adelantar un producto (lo dice "Para adelantar" hasta mañana, sin volver a intentarlo). */
    public static function blocked(int $productId): ?string
    {
        return Cache::get('editor-advance:blocked:' . now(config('app.timezone'))->toDateString() . ":{$productId}");
    }

    private static function block(int $productId, string $why): never
    {
        Cache::put('editor-advance:blocked:' . now(config('app.timezone'))->toDateString() . ":{$productId}", $why, now()->addDay());

        throw ValidationException::withMessages(['product_id' => $why]);
    }

    /** `.175`: el porqué de lo adelantado, en "Lo que necesitamos" de hoy. */
    private function remember(array $batches, string $why): void
    {
        $today = now(config('app.timezone'))->toDateString();
        $d = (array) Setting::get(self::DEMAND);
        if (($d['date'] ?? null) !== $today) {
            $d = ['date' => $today, 'at' => now()->toIso8601String(), 'batches' => [], 'unfilled' => []];
        }
        $reasons = (array) ($d['batches'] ?? []);
        foreach ($batches as $b) {
            $reasons[$b->id] = $why;
        }
        Setting::set(self::DEMAND, ['batches' => (object) $reasons] + $d);
    }

    /**
     * `.88`: lo de hoy para la pantalla: el porqué de cada encargo (por su id) y lo que hace falta pero no se pudo pedir.
     *
     * @return array{batches: array<int|string, string>, unfilled: list<array>}
     */
    public static function demandToday(): array
    {
        $d = Setting::get(self::DEMAND);

        return ($d['date'] ?? null) === now(config('app.timezone'))->toDateString()
            ? ['batches' => (array) ($d['batches'] ?? []), 'unfilled' => array_values($d['unfilled'] ?? [])] : ['batches' => [], 'unfilled' => []];
    }

    /** `.89`: ya hay un recálculo pendiente en este proceso (varias cuentas de Meta, uno solo). */
    private static bool $pending = false;

    /**
     * `.89` (dueño, 2026-11-03: "no quiero tener que darle a un botón que diga proponer ahora… todo mantiene el flujo
     * correcto sin necesidad de mi intervención"): cuando la revisión de Meta (cada 30 minutos) ve que se lanzó un batch de
     * la banca, se recalcula lo que necesita cada producto al terminar, y el líder recibe el reemplazo en ese momento.
     */
    public static function later(): void
    {
        if (self::$pending) {
            return;
        }
        self::$pending = true;
        \Illuminate\Support\defer(function () {
            self::$pending = false;
            try {
                (new self())->run();
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    /** `.88`: el pronóstico de los editores; si falla, la pantalla se muestra igual. */
    public static function forecast(): ?array
    {
        try {
            return (new EditorForecast())->get();
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** `.88`: por qué un encargo hace falta para esa fecha, en palabras y sin montos: lo de hoy o la reserva. */
    private static function reason(array $dm, string $date, string $today): string
    {
        return $date <= $today && $dm['why'] ? $dm['why'] : DemandRules::RESERVE;
    }

    /** @return array{0: array, 1: array} el texto (de la IA o de la plantilla) y lo de esta vez */
    private function write(array $plan, array $tested, array $run): array
    {
        if (!config('services.openai.key')) {
            $run['status'] = app()->environment('local') ? 'example' : 'no_ai';

            return [QueueWriter::example($plan, $tested), $run];
        }
        try {
            $ai = ($this->writer ?? new QueueWriter())->ask(QueueWriter::input($plan, $tested));
            $run['status'] = 'ok';
            $run['model'] = $ai['model'];

            return [$ai['text'], $run];
        } catch (RuntimeException $e) {
            report($e);
            $run['status'] = 'error';
            $run['error'] = 'La IA no pudo redactar los encargos: quedan con una plantilla. (' . $e->getMessage() . ')';

            return [QueueWriter::example($plan, $tested), $run];
        }
    }

    private function create(array $p, array $t, string $today, ?int $userId): CreativeBatch
    {
        $clean = fn ($v) => is_string($v) && trim($v) !== '' ? trim($v) : null;
        $angle = $p['angle_code'];
        $hypothesis = $clean($t['hipotesis'] ?? null);
        $batch = CreativeBatch::create([
            'product_id' => $p['product_id'], 'kind' => $p['kind'], 'angle_code' => $angle, 'concept' => mb_substr((string) $clean($t['concepto'] ?? null), 0, 120) ?: null,
            'hypothesis' => $hypothesis,
            // .64: el buyer persona de la ficha que eligió la IA (el editor solo ve ese); .65: en el testeo, el del ángulo
            'persona_id' => $p['persona_id'] ?? ProductProfileRules::findByName($p['context']['personas'] ?? [], is_string($t['buyer'] ?? null) ? $t['buyer'] : null)['id'] ?? null,
            'testing_round' => $p['testing']['round'] ?? null,
            // .128: una línea general de qué se prueba (en una variación, ni eso: sus textos son fijos, BatchTask)
            'test_idea' => $p['kind'] === 'iteration' ? null : $clean($t['probando'] ?? null),
            'reference_creative_id' => $p['reference_id'], 'learning_city_id' => $p['city_id'], 'format' => $p['format'],
            'style' => isset(QueueRules::STYLES[$t['estilo'] ?? '']) ? $t['estilo'] : null,
            // .69: la oferta ya no se llena con el precio (el editor no lo ve)
            'offer' => null, 'deliverables' => $clean($t['entregables'] ?? null),
            'urgency' => $p['urgency'], 'source' => 'rules', 'proposed_on' => $today, 'status' => 'proposed', 'status_at' => now(), 'created_by' => $userId,
        ]);
        // .133: una variación de formato dice en qué formatos (los que no se probaron, como en la del análisis)
        $formats = [];
        if (($p['piece_test'] ?? null) === 'format' && $p['reference_id']) {
            $stats = PieceFacts::formatStats();
            $formats = PieceRules::pickFormats($p['pieces'], $stats[$p['product_id']] ?? [], PieceFacts::others($stats, $p['product_id']),
                PieceFacts::exclude($p['product_id'], (int) $p['reference_id']));
        }
        for ($i = 0; $i < $p['pieces']; $i++) {
            // .81: cada pieza sabe qué prueba (el tipo del encargo); su hipótesis es la del encargo
            // .99: en una iteración, lo que prueba (el hook, un tramo o el formato), para que el encargo lo diga
            $f = $formats ? $formats[$i % count($formats)] : null;
            CreativeBatchPiece::create(['creative_batch_id' => $batch->id, 'position' => $i + 1, 'test' => $p['piece_test'] ?? $p['kind']]
                + ($f ? ['style' => $f['style'], 'format' => $f['style'] === 'imagen' ? 'image' : 'video', 'reason' => $f['reason']] : []));
        }

        return $batch;
    }

    /** Lo del producto para la IA: su ficha, sus avales reales, sus ángulos y los textos y el video de la referencia (.69: sin el precio). */
    private function context(array $p, array $decisions): array
    {
        $pid = $p['product_id'];
        $profile = ProductProfiles::get($pid);
        $refTexts = $p['reference_id'] ? DB::table('meta_ads')->where('meta_creative_ref_id', $p['reference_id'])
            ->where(fn ($q) => $q->whereNotNull('ad_body')->orWhereNotNull('ad_title'))->orderByDesc('created_time')->limit(2)->get(['ad_title', 'ad_body'])
            ->map(fn ($a) => trim(($a->ad_title ? $a->ad_title . ' — ' : '') . mb_strimwidth((string) $a->ad_body, 0, 280, '…')))->unique()->values()->all() : [];

        return [
            // .64: la ficha del producto, en texto para la IA, y sus buyer personas (con su id, para guardar el que elija)
            'profile' => ProductProfileRules::forAi($profile['profile'], $profile['personas']),
            'personas' => $profile['personas'],
            // .66: lo que sabemos de este producto (lo que funcionó, lo que no y las notas del dueño)
            'memory' => \App\Services\Meta\Products\ProductMemories::forWriter($pid),
            'proof' => ProductAdSetting::where('product_id', $pid)->value('proof'),
            'angles' => AdAngle::where('product_id', $pid)->whereNull('alias_of')->orderBy('code')->get(['code', 'name', 'hypothesis'])
                ->mapWithKeys(fn ($a) => [$a->code => trim(($a->name ?? '') . ($a->hypothesis ? ": {$a->hypothesis}" : ''))])->all(),
            'reference_texts' => $refTexts,
            'reference_video' => $p['reference_id'] ? ($decisions[$pid]['creatives'][$p['reference_id']]['video']['diagnosis'] ?? []) : [],
            // .63: cómo le fue a cada parte del video (hook, retención, clic, compra) y dónde se va la gente
            'reference_grades' => $p['reference_id'] ? ($decisions[$pid]['creatives'][$p['reference_id']]['video']['grades'] ?? []) : [],
            'reference_leaves' => $p['reference_id'] ? ($decisions[$pid]['creatives'][$p['reference_id']]['video']['leaves'] ?? null) : null,
            // .56: lo que dice el video de la referencia (si es un ganador transcrito)
            'reference_script' => $p['reference_id'] ? (\App\Services\Meta\Videos\Scripts::forCreatives([$p['reference_id']])[$p['reference_id']] ?? null) : null,
        ];
    }
}
