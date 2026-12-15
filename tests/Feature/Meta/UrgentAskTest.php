<?php

use App\Models\MetaBatchAsk;
use App\Models\Setting;
use App\Services\Meta\Analysis\UrgentList;
use App\Services\Meta\Decisions\DecisionSettings;
use App\Services\Meta\Decisions\MetaDecisions;
use App\Services\Meta\Decisions\Readers\AdFacts;
use App\Services\Meta\Decisions\Readers\OpsFacts;
use App\Services\Meta\Decisions\Rules\CampaignRules;
use App\Services\Meta\Products\NewProductMissions;
use App\Services\Meta\Products\ProductQueue;
use App\Services\Meta\Products\TestingPhase;
use App\Services\Meta\Queue\BatchAsks;
use App\Services\Meta\Queue\DemandPlanner;
use App\Services\Meta\Queue\ProposalRules;
use App\Services\Meta\Queue\QueueProposer;
use App\Services\Meta\Queue\QueueWriter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// .233 (meta-ads-3; dueño, 14/12/2026: "pedir el batch urgente también en testeo/sin stock/sin ficha; si no se puede, la misión
// dice por qué y no cuenta los 3 días; los días desde que el pedido existe en la cola del líder"; sin ficha: "una variación de un
// creativo que funciona, con la plantilla y sin la IA"). DrainBlast Carabobo, en $25 desde el principio y sin nada en la banca.

const URG_CAR = '120000000000000700';
const URG_CCS = '120000000000000701';

beforeEach(function () {
    Schema::create('products', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id')->nullable(), $t->string('title'), $t->string('showable_name')->nullable(), $t->timestamps()]);
    Schema::create('product_profiles', function ($t) {
        $t->id();
        $t->unsignedBigInteger('product_id');
        foreach (['what_it_is', 'benefits', 'mechanism', 'not_this', 'key_info', 'photos_url'] as $c) {
            $t->text($c)->nullable();
        }
        $t->string('phase', 12)->default('iterate');
        $t->unsignedTinyInteger('testing_round')->default(0);
        $t->unsignedInteger('queue_position')->nullable();
        $t->timestamp('phase_at')->nullable();
        $t->timestamp('released_at')->nullable();
        $t->json('testing_results')->nullable();
        $t->timestamps();
    });
    Schema::create('product_personas', function ($t) {
        $t->id();
        $t->unsignedBigInteger('product_id');
        $t->string('name');
        $t->text('who')->nullable();
        $t->text('pain')->nullable();
        $t->unsignedInteger('position')->default(0);
        $t->timestamp('archived_at')->nullable();
        $t->timestamps();
    });
    Schema::create('ad_angles', function ($t) {
        $t->id();
        $t->unsignedBigInteger('product_id');
        $t->string('code');
        $t->string('name')->nullable();
        $t->text('hypothesis')->nullable();
        $t->unsignedBigInteger('persona_id')->nullable();
        $t->unsignedInteger('position')->nullable();
        $t->unsignedBigInteger('alias_of')->nullable();
        $t->timestamps();
    });
    Schema::create('meta_angle_proposals', function ($t) {
        $t->id();
        $t->unsignedBigInteger('product_id');
        $t->string('decided_angle')->nullable();
        $t->timestamp('decided_at')->nullable();
        $t->timestamps();
    });
    Schema::create('creative_batches', function ($t) {
        $t->id();
        $t->unsignedBigInteger('product_id');
        $t->unsignedInteger('number')->nullable();
        $t->unsignedInteger('position')->nullable();
        $t->string('status');
        $t->string('kind')->nullable();
        $t->string('angle_code')->nullable();
        $t->string('concept')->nullable();
        $t->text('hypothesis')->nullable();
        $t->text('test_idea')->nullable();
        $t->unsignedBigInteger('persona_id')->nullable();
        $t->unsignedTinyInteger('testing_round')->nullable();
        $t->unsignedBigInteger('reference_creative_id')->nullable();
        $t->unsignedBigInteger('learning_city_id')->nullable();
        $t->string('format')->nullable();
        $t->string('style')->nullable();
        $t->string('offer')->nullable();
        $t->text('deliverables')->nullable();
        $t->unsignedTinyInteger('urgency')->nullable();
        $t->date('due_date')->nullable();
        $t->string('source')->nullable();
        $t->date('proposed_on')->nullable();
        $t->timestamp('approved_at')->nullable();
        $t->unsignedBigInteger('approved_by')->nullable();
        $t->timestamp('status_at')->nullable();
        $t->unsignedBigInteger('status_by')->nullable();
        $t->string('discard_reason')->nullable();
        $t->timestamp('tested_at')->nullable();
        $t->json('result')->nullable();
        $t->text('learning')->nullable();
        $t->unsignedBigInteger('created_by')->nullable();
        $t->unsignedBigInteger('editor_id')->nullable();
        $t->timestamp('delivered_at')->nullable();
        $t->timestamps();
    });
    Schema::create('creative_batch_pieces', fn ($t) => [$t->id(), $t->unsignedBigInteger('creative_batch_id'), $t->unsignedInteger('number')->nullable(),
        $t->unsignedInteger('position')->nullable(), $t->string('test')->nullable(), $t->string('style')->nullable(), $t->string('format')->nullable(),
        $t->text('reason')->nullable(), $t->text('hypothesis')->nullable(), $t->string('result')->nullable(), $t->timestamp('result_at')->nullable(), $t->timestamps()]);
    Schema::create('product_ad_settings', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id')->unique(), $t->string('mode')->default('normal'), $t->text('proof')->nullable(), $t->timestamps()]);
    Schema::create('product_notes', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->string('kind')->nullable(), $t->text('text'), $t->timestamp('archived_at')->nullable(), $t->timestamps()]);
    Schema::create('product_memories', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->text('summary')->nullable(), $t->string('facts_hash')->nullable(), $t->timestamps()]);
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->json('value')->nullable(), $t->timestamps()]);
    Schema::create('meta_analyses', fn ($t) => [$t->id(), $t->date('date'), $t->unsignedInteger('version')->default(1), $t->json('urgent')->nullable(), $t->json('marks')->nullable(), $t->timestamps()]);
    Schema::create('meta_adsets', fn ($t) => [$t->id(), $t->string('meta_id')->nullable(), $t->string('batch_code')->nullable(), $t->timestamps()]);
    Schema::create('meta_ads', fn ($t) => [$t->id(), $t->string('meta_id')->nullable(), $t->string('creative_code')->nullable(), $t->unsignedBigInteger('meta_creative_ref_id')->nullable(),
        $t->string('ad_title')->nullable(), $t->text('ad_body')->nullable(), $t->timestamp('created_time')->nullable(), $t->timestamps()]);
    Schema::create('meta_insights_daily', fn ($t) => [$t->id(), $t->string('level')->nullable(), $t->date('date')->nullable(), $t->string('campaign_meta_id')->nullable(),
        $t->decimal('spend', 12, 2)->default(0), $t->timestamps()]);
    Schema::create('meta_campaigns', fn ($t) => [$t->id(), $t->string('meta_id')->nullable(), $t->unsignedBigInteger('product_id')->nullable(), $t->string('effective_status')->nullable(),
        $t->timestamp('missing_since')->nullable(), $t->timestamps()]);
    Schema::create('stored_files', fn ($t) => [$t->id(), $t->string('kind')->nullable(), $t->unsignedBigInteger('product_id')->nullable(), $t->timestamps()]);
    (require database_path('migrations/2026_11_09_120000_create_meta_new_product_missions_table.php'))->up();
    (require database_path('migrations/2026_12_14_153244_create_meta_batch_asks_table.php'))->up();

    DB::table('products')->insert([['id' => 5, 'title' => 'FLEXISTEP', 'showable_name' => 'FlexiStep'], ['id' => 7, 'title' => 'DRAINBLAST DESTAPADOR', 'showable_name' => 'DrainBlast'],
        ['id' => 9, 'title' => 'TERMAFIT', 'showable_name' => 'Termafit']]);
});

/**
 * Un producto en las decisiones de hoy: Carabobo (y, si se pide, Caracas) con su acción. Por defecto, Carabobo espera su batch
 * urgente (en el mínimo y sin nada en la banca) y no tiene stock.
 */
function urgDecision(int $pid, string $name, array $o = []): array
{
    $car = ['city' => 'Carabobo', 'city_id' => 3, 'active' => $o['active'] ?? true, 'stock' => $o['stock'] ?? 0, 'purchases7' => 6.0,
        'action' => $o['action'] ?? ['key' => 'hold_prune', 'label' => 'Mantener y podar', 'ladder' => ['await' => true, 'days' => 3]],
        'numbers' => ['offers' => [], 'live' => 2, 'mode' => 'normal'], 'ladder_facts' => array_key_exists('facts', $o) ? $o['facts'] : ['since' => '2026-12-12', 'batch' => null]];
    $campaigns = [URG_CAR => $car];
    if ($o['caracas'] ?? false) {
        $campaigns[URG_CCS] = ['city' => 'Distrito Capital', 'city_id' => 1, 'active' => true, 'stock' => 10, 'purchases7' => 12.0,
            'action' => ['key' => 'hold', 'label' => 'Mantener'], 'numbers' => ['offers' => [], 'live' => 2, 'mode' => 'normal'], 'ladder_facts' => null];
    }

    return ['product' => ['id' => $pid, 'name' => $name, 'mode' => $o['mode'] ?? 'normal', 'worth' => ['stop' => $o['malo'] ?? false]],
        'plan' => ['urgency' => ['level' => $o['level'] ?? 2, 'label' => 'U' . ($o['level'] ?? 2) . ' · atención', 'reasons' => []],
            'work' => ['winner' => $o['winner'] ?? null, 'main_angle' => null, 'rested' => [], 'saturated' => []], 'money_at_risk' => 0.0],
        'campaigns' => $campaigns, 'creatives' => $o['creatives'] ?? []];
}

/** Un creativo activo de las decisiones (para la referencia de una variación). */
function urgCreativo(int $id, string $label, string $verdict = 'proven', string $type = 'video', int $purchases = 9): array
{
    return ['id' => $id, 'label' => $label, 'type' => $type, 'active' => true, 'verdict' => ['key' => $verdict], 'cross' => ['key' => 'transversal'],
        'week' => ['purchases' => $purchases, 'cpa' => 6.0], 'angle_code' => 'DOL'];
}

/** El ganador de un producto, como lo arma MetaDecisions (plan.work.winner). */
function urgGanador(int $id, string $label): array
{
    return ['id' => $id, 'label' => $label, 'p7' => 9.0, 'gain' => 20.0, 'iterate' => null, 'iterate_key' => null, 'angle' => 'DOL', 'type' => 'video'];
}

/** Un producto en testeo (sin ficha, salvo que se pida). */
function urgEnTesteo(int $pid, bool $ficha = false, int $round = 0): void
{
    DB::table('product_profiles')->insert(['product_id' => $pid, 'what_it_is' => $ficha ? 'a' : null, 'benefits' => $ficha ? 'b' : null, 'mechanism' => $ficha ? 'c' : null,
        'phase' => 'testing', 'testing_round' => $round, 'phase_at' => now()->subDays(5)]);
    if ($ficha) {
        DB::table('product_personas')->insert(['product_id' => $pid, 'name' => 'Ana', 'who' => 'x', 'pain' => 'y']);
    }
}

/** QueueProposer con las decisiones de hoy (sin MetaDecisions de verdad) y, si se pide, una IA falsa. */
function urgProponer(array $decisions, ?QueueWriter $writer = null): array
{
    $md = Mockery::mock(MetaDecisions::class);
    $md->allows('forProducts')->andReturn($decisions);

    return (new QueueProposer($md, $writer))->run();
}

/** Una IA falsa que guarda lo que le mandan y redacta cada encargo que ve. */
function urgIaFalsa(): QueueWriter
{
    return new class extends QueueWriter {
        public array $inputs = [];

        public function ask(string $input): array
        {
            $this->inputs[] = $input;
            preg_match_all('/== ENCARGO (E\d+)/', $input, $m);

            return ['text' => ['encargos' => array_map(fn ($k) => ['clave' => $k, 'hipotesis' => "Escrito por la IA ({$k}).", 'probando' => 'Una idea.', 'buyer' => null,
                'concepto' => 'x', 'estilo' => 'ugc', 'entregables' => '3 videos'], $m[1]), 'aprendizajes' => []], 'model' => 'falsa', 'tokens_in' => 1, 'tokens_out' => 1];
        }
    };
}

function urgFila(string $campaign = URG_CAR): ?array
{
    $r = MetaBatchAsk::where('campaign_meta_id', $campaign)->orderByDesc('id')->first();

    return $r ? ['status' => $r->status, 'creative_batch_id' => $r->creative_batch_id, 'asked_on' => $r->asked_on?->toDateString(), 'blocked_reason' => $r->blocked_reason,
        'blocked_on' => $r->blocked_on?->toDateString(), 'blocked_since' => $r->blocked_since?->toDateString(), 'closed_on' => $r->closed_on?->toDateString()] : null;
}

describe('.233: quién recibe el batch urgente (DemandPlanner)', function () {
    it('también en testeo o sin trabajo (U5); un producto Malo no; uno en testeo que no espera, tampoco (como antes)', function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 00:35:00', 'America/Caracas'));
        $decisions = [5 => urgDecision(5, 'FlexiStep'), 6 => urgDecision(6, 'Comprimax', ['level' => 5]), 7 => urgDecision(7, 'DrainBlast', ['malo' => true]),
            8 => urgDecision(8, 'ZenPulse', ['action' => ['key' => 'hold', 'label' => 'Mantener']])];
        // un batch de la ronda de testeo de FlexiStep en la banca: es de la ronda, no cubre el urgente
        DB::table('creative_batches')->insert(['product_id' => 5, 'number' => 150, 'status' => 'bank', 'testing_round' => 1]);
        $plan = DemandPlanner::plan($decisions, [5, 8], DecisionSettings::defaults(), '2026-12-14');

        expect(array_keys($plan))->toBe([5, 6])
            ->and($plan[5])->toMatchArray(['today' => 1, 'cities' => ['Carabobo' => 'está en su límite o encima']])
            ->and($plan[5]['slots'])->toBe(['advance' => [], 'covered' => [], 'new' => ['2026-12-14']])
            ->and($plan[6]['today'])->toBe(1);
    });
});

describe('.233: qué se pide (ProposalRules)', function () {
    $angles = ['profile_angles' => ['order' => ['DOL'], 'lost' => [], 'used' => [], 'chosen' => null]];

    it('el urgente se pide aunque la ciudad no tenga stock (se testea sin stock, como «Adelantar»)', function () use ($angles) {
        $d = [5 => urgDecision(5, 'FlexiStep') + $angles];
        $plan = ProposalRules::plan($d, [5 => ['2026-12-14']], [], [], [], false, [5 => ['iterate_only' => false]]);

        expect($plan)->toHaveCount(1)->and($plan[0])->toMatchArray(['city' => 'Carabobo', 'due' => '2026-12-14'])
            ->and(ProposalRules::plan($d, [5 => ['2026-12-14']]))->toBe([]);
        // la única ciudad, en «Pausa» por el tope de «Reglas» (con la marca: si se destrabó, se pide para ella)
        $d[5]['campaigns'][URG_CAR]['action'] = ['key' => 'pause_city', 'label' => 'Pausar la ciudad', 'ladder' => ['await' => true, 'days' => 3, 'blocked' => 'x']];
        expect(ProposalRules::plan($d, [5 => ['2026-12-14']], [], [], [], false, [5 => ['iterate_only' => false]])[0]['city'] ?? null)->toBe('Carabobo');
    });

    it('sin ficha: una variación de un creativo que funciona y que no tenga ya otra variación esperando; si no queda ninguno, no se pide', function () use ($angles) {
        $creativos = [410 => urgCreativo(410, 'C0410'), 388 => urgCreativo(388, 'C0388', 'promising', 'video', 5), 377 => urgCreativo(377, 'C0377', 'intermediate', 'image', 2)];
        $d = fn (array $o = []) => [7 => urgDecision(7, 'DrainBlast', $o + ['creatives' => $creativos, 'winner' => urgGanador(410, 'C0410')]) + $angles];
        $u = [7 => ['iterate_only' => true]];
        $plan = fn (array $iterations, array $o = []) => ProposalRules::plan($d($o), [7 => ['2026-12-14']], [], [], $iterations, false, $u)[0];

        // el ganador, libre: su hook
        expect($plan([]))->toMatchArray(['kind' => 'iteration', 'reference_id' => 410, 'reference' => 'C0410', 'piece_test' => 'winner_hook',
            'iterate' => 'el hook (los primeros segundos)', 'needs_angle' => false, 'needs_reference' => false, 'iterate_only' => true, 'city' => 'Carabobo']);
        // el ganador con una variación sin resultado (busy): el siguiente libre; su variación anterior fue de hook, así que ahora el formato
        expect($plan(['skip' => [410], 'prev' => [388 => ['hook']]]))->toMatchArray(['reference_id' => 388, 'piece_test' => 'format',
            'iterate' => 'el formato: el mismo mensaje en otro formato']);
        // sin ganador, el mejor de la lista (de una imagen, el formato: pasa a video)
        expect($plan(['skip' => [410, 388]]))->toMatchArray(['reference_id' => 377, 'piece_test' => 'format', 'iterate' => 'el formato: la imagen ganadora pasa a video']);
        // el que ya probó los dos tipos tampoco
        expect($plan(['skip' => [410, 388], 'prev' => [377 => ['hook', 'format']]])['needs_reference'])->toBeTrue()
            ->and($plan([], ['creatives' => [], 'winner' => null])['needs_reference'])->toBeTrue();
    });

    it('revisión de la .233: la hipótesis dice lo mismo que prueban las piezas', function () use ($angles) {
        // el ganador pide arreglar el medio del video (como lo arma MetaDecisions con video.iterate = 'middle')
        $w = ['iterate_key' => 'middle', 'iterate' => 'el medio del video (el ritmo y la duración)'] + urgGanador(410, 'C0410');
        $creativos = [410 => urgCreativo(410, 'C0410'), 377 => urgCreativo(377, 'C0377', 'intermediate', 'image', 2)];
        $d = [7 => urgDecision(7, 'DrainBlast', ['creatives' => $creativos, 'winner' => $w]) + $angles];
        $plan = fn (array $iterations) => ProposalRules::plan($d, [7 => ['2026-12-14']], [], [], $iterations, false, [7 => ['iterate_only' => true]])[0];

        // el medio, en la hipótesis y en las piezas (antes la hipótesis decía «el hook»)
        expect($plan([]))->toMatchArray(['reference_id' => 410, 'piece_test' => 'middle', 'iterate' => 'el medio del video (el ritmo y la duración)']);
        // ya se le varió el medio: ahora el formato, y la hipótesis lo dice
        expect($plan(['prev' => [410 => ['middle']]]))->toMatchArray(['reference_id' => 410, 'piece_test' => 'format', 'iterate' => 'el formato: el mismo mensaje en otro formato']);
        // una imagen: el formato (pasa a video)
        expect($plan(['skip' => [410]]))->toMatchArray(['reference_id' => 377, 'piece_test' => 'format', 'iterate' => 'el formato: la imagen ganadora pasa a video']);
        // a esa imagen ya se le probó el formato: hooks nuevos, y la hipótesis dice el hook (antes decía el formato)
        expect($plan(['skip' => [410], 'prev' => [377 => ['format']]]))->toMatchArray(['reference_id' => 377, 'piece_test' => 'winner_hook',
            'iterate' => 'el hook (los primeros segundos)']);
    });

    it('revisión de la .233: no se varía un creativo que descansa (.116: «No pidas más versiones»)', function () use ($angles) {
        $creativos = [410 => urgCreativo(410, 'C0410'),
            388 => urgCreativo(388, 'C0388', 'promising', 'video', 5) + ['rest' => 'No pidas más versiones de este creativo hasta el 20/12: perdieron sus últimas 3 iteraciones.'],
            377 => urgCreativo(377, 'C0377', 'intermediate', 'image', 2)];
        $d = [7 => urgDecision(7, 'DrainBlast', ['creatives' => $creativos, 'winner' => urgGanador(410, 'C0410')]) + $angles];
        $plan = fn (array $iterations) => ProposalRules::plan($d, [7 => ['2026-12-14']], [], [], $iterations, false, [7 => ['iterate_only' => true]])[0];

        // el ganador ocupado: C0388 descansa, así que la imagen C0377
        expect($plan(['skip' => [410]]))->toMatchArray(['reference_id' => 377, 'piece_test' => 'format']);
        // si solo queda el que descansa, no se pide
        expect($plan(['skip' => [410, 377]])['needs_reference'])->toBeTrue();
    });
});

describe('.233: el pedido se anota de verdad (QueueProposer y BatchAsks)', function () {
    it('DrainBlast en testeo, sin stock y sin ficha: se pide una variación con la plantilla, fuera de la ronda; la espera cuenta desde ese día', function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 00:35:00', 'America/Caracas'));
        config(['services.openai.key' => null]);
        urgEnTesteo(7);
        $d = [7 => urgDecision(7, 'DrainBlast', ['level' => 5, 'creatives' => [410 => urgCreativo(410, 'C0410')], 'winner' => urgGanador(410, 'C0410')])];
        urgProponer($d);

        $b = DB::table('creative_batches')->where('product_id', 7)->get();
        expect($b)->toHaveCount(1)
            ->and($b[0])->toMatchArray(['status' => 'approved', 'kind' => 'iteration', 'reference_creative_id' => 410, 'testing_round' => null,
                'hypothesis' => 'Iteración de C0410: el hook (los primeros segundos).'])
            ->and(substr((string) $b[0]->due_date, 0, 10))->toBe('2026-12-14')
            ->and(urgFila())->toMatchArray(['status' => 'asked', 'creative_batch_id' => $b[0]->id, 'asked_on' => '2026-12-14', 'closed_on' => null])
            // para el líder: es una variación del creativo de referencia (sin montos)
            ->and(QueueProposer::demandToday()['batches'][$b[0]->id])->toEndWith('Este producto todavía no tiene ficha: es una variación del creativo de referencia (el mismo mensaje).');

        // al día siguiente no se pide otro y el día del pedido no cambia
        $this->travelTo(CarbonImmutable::parse('2026-12-15 00:35:00', 'America/Caracas'));
        $d[7]['campaigns'][URG_CAR]['action']['ladder'] += ['hold' => true];
        urgProponer($d);
        expect(DB::table('creative_batches')->where('product_id', 7)->count())->toBe(1)
            ->and(urgFila())->toMatchArray(['status' => 'asked', 'asked_on' => '2026-12-14', 'closed_on' => null])
            ->and(MetaBatchAsk::count())->toBe(1);
    });

    it('revisión de la .233: el líder sigue leyendo que es una variación en las corridas siguientes y en la iteración del análisis', function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 00:35:00', 'America/Caracas'));
        config(['services.openai.key' => null]);
        $d = [7 => urgDecision(7, 'DrainBlast', ['creatives' => [410 => urgCreativo(410, 'C0410')], 'winner' => urgGanador(410, 'C0410')])];
        urgProponer($d);
        $id = (int) DB::table('creative_batches')->value('id');
        expect(QueueProposer::demandToday()['batches'][$id])->toEndWith(QueueProposer::NO_PROFILE);

        // «Volver a analizar» el mismo día y la corrida del día siguiente: el encargo ya está pedido (cubierto) y el porqué lo sigue diciendo
        urgProponer($d);
        expect(QueueProposer::demandToday()['batches'][$id])->toEndWith(QueueProposer::NO_PROFILE);
        $this->travelTo(CarbonImmutable::parse('2026-12-15 00:35:00', 'America/Caracas'));
        $d[7]['campaigns'][URG_CAR]['action']['ladder'] += ['hold' => true];
        urgProponer($d);
        expect(DB::table('creative_batches')->count())->toBe(1)
            ->and(QueueProposer::demandToday()['batches'][$id])->toStartWith('Carabobo está en su límite o encima')->toEndWith(QueueProposer::NO_PROFILE);

        // la iteración que manda el análisis (AnalysisSender) a un producto sin ficha también lo dice
        DB::table('creative_batches')->delete();
        MetaBatchAsk::query()->delete();
        DB::table('meta_analyses')->insert(['date' => '2026-12-15', 'version' => 1]);
        $sender = new class extends \App\Services\Meta\Analysis\AnalysisSender {
            public function fill(\App\Models\MetaAnalysis $analysis, array $quotas): array
            {
                $id = DB::table('creative_batches')->insertGetId(['product_id' => 7, 'number' => 230, 'status' => 'approved', 'kind' => 'iteration', 'reference_creative_id' => 410]);

                return ['sent' => ['B0230'], 'used' => [7 => [$id => $quotas[7][0]]], 'skipped' => []];
            }
        };
        $md = Mockery::mock(MetaDecisions::class);
        $md->allows('forProducts')->andReturn($d);
        (new QueueProposer($md, null, new DecisionSettings(), $sender))->run();
        $iter = (int) DB::table('creative_batches')->where('number', 230)->value('id');
        expect(DB::table('creative_batches')->count())->toBe(1)
            ->and(QueueProposer::demandToday()['batches'][$iter])->toEndWith(QueueProposer::NO_PROFILE);
    });

    it('con la IA: el urgente sin ficha no se le manda (va con la plantilla); si era lo único, no se la llama', function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 00:35:00', 'America/Caracas'));
        config(['services.openai.key' => 'sk-prueba']);
        // Termafit, con su ficha, pide su reserva (la escribe la IA); DrainBlast, sin ficha, su urgente
        DB::table('product_profiles')->insert(['product_id' => 9, 'what_it_is' => 'a', 'benefits' => 'b', 'mechanism' => 'c']);
        DB::table('product_personas')->insert(['product_id' => 9, 'name' => 'Ana', 'who' => 'x', 'pain' => 'y']);
        DB::table('ad_angles')->insert(['product_id' => 9, 'code' => 'POSP', 'name' => 'Posparto', 'position' => 1]);
        $termafit = urgDecision(9, 'Termafit', ['stock' => 10, 'action' => ['key' => 'hold', 'label' => 'Mantener'], 'level' => 4]);
        $termafit['campaigns'] = [URG_CCS => $termafit['campaigns'][URG_CAR]];
        $drain = urgDecision(7, 'DrainBlast', ['creatives' => [410 => urgCreativo(410, 'C0410')], 'winner' => urgGanador(410, 'C0410')]);
        $ia = urgIaFalsa();
        urgProponer([7 => $drain, 9 => $termafit], $ia);

        expect($ia->inputs)->toHaveCount(1)
            ->and($ia->inputs[0])->toContain('· Termafit ·')->not->toContain('DrainBlast')
            ->and(DB::table('creative_batches')->where('product_id', 7)->value('hypothesis'))->toBe('Iteración de C0410: el hook (los primeros segundos).')
            ->and(DB::table('creative_batches')->where('product_id', 9)->value('hypothesis'))->toStartWith('Escrito por la IA');

        // solo el urgente sin ficha: la IA no se llama
        DB::table('creative_batches')->delete();
        MetaBatchAsk::query()->delete();
        $ia = urgIaFalsa();
        urgProponer([7 => $drain], $ia);
        expect($ia->inputs)->toBe([])->and(DB::table('creative_batches')->where('product_id', 7)->count())->toBe(1);
    });

    it('revisión de la .233: aunque la IA devuelva la clave del urgente sin ficha, ese encargo sale con la plantilla', function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 00:35:00', 'America/Caracas'));
        config(['services.openai.key' => 'sk-prueba']);
        DB::table('product_profiles')->insert(['product_id' => 9, 'what_it_is' => 'a', 'benefits' => 'b', 'mechanism' => 'c']);
        DB::table('product_personas')->insert(['product_id' => 9, 'name' => 'Ana', 'who' => 'x', 'pain' => 'y']);
        DB::table('ad_angles')->insert(['product_id' => 9, 'code' => 'POSP', 'name' => 'Posparto', 'position' => 1]);
        $termafit = urgDecision(9, 'Termafit', ['stock' => 10, 'action' => ['key' => 'hold', 'label' => 'Mantener'], 'level' => 4]);
        $termafit['campaigns'] = [URG_CCS => $termafit['campaigns'][URG_CAR]];
        $drain = urgDecision(7, 'DrainBlast', ['creatives' => [410 => urgCreativo(410, 'C0410')], 'winner' => urgGanador(410, 'C0410')]);
        // una IA que contesta también claves que no se le mandaron (E1 es el urgente de DrainBlast)
        $ia = new class extends QueueWriter {
            public function ask(string $input): array
            {
                return ['text' => ['encargos' => array_map(fn ($k) => ['clave' => $k, 'hipotesis' => "Escrito por la IA ({$k}).", 'probando' => 'Una idea.', 'buyer' => null,
                    'concepto' => 'x', 'estilo' => 'ugc', 'entregables' => '3 videos'], ['E1', 'E2']), 'aprendizajes' => []], 'model' => 'falsa', 'tokens_in' => 1, 'tokens_out' => 1];
            }
        };
        $run = urgProponer([7 => $drain, 9 => $termafit], $ia);

        expect(DB::table('creative_batches')->where('product_id', 7)->value('hypothesis'))->toBe('Iteración de C0410: el hook (los primeros segundos).')
            ->and(DB::table('creative_batches')->where('product_id', 9)->value('hypothesis'))->toBe('Escrito por la IA (E2).')
            // «Cola y banca»: los encargos los redactó la IA, salvo el urgente de DrainBlast, que salió con la plantilla
            ->and($run)->toMatchArray(['status' => 'ok', 'created' => 2, 'template_urgent' => ['DrainBlast']]);

        // solo el urgente sin ficha: la plantilla, y también se dice de cuál
        DB::table('creative_batches')->delete();
        MetaBatchAsk::query()->delete();
        expect(urgProponer([7 => $drain], $ia))->toMatchArray(['status' => 'template', 'created' => 1, 'template_urgent' => ['DrainBlast']]);
    });

    it('si de verdad no se puede pedir, queda anotado por qué (y se pone al día cada corrida)', function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 00:35:00', 'America/Caracas'));
        // producto Malo, con la ciudad que entrega bien
        urgProponer([7 => urgDecision(7, 'DrainBlast', ['malo' => true])]);
        expect(urgFila())->toMatchArray(['status' => 'blocked', 'blocked_reason' => BatchAsks::MALO, 'blocked_on' => '2026-12-14', 'blocked_since' => '2026-12-14']);
        $this->travelTo(CarbonImmutable::parse('2026-12-15 00:35:00', 'America/Caracas'));
        urgProponer([7 => urgDecision(7, 'DrainBlast', ['malo' => true])]);
        expect(urgFila())->toMatchArray(['status' => 'blocked', 'blocked_on' => '2026-12-15', 'blocked_since' => '2026-12-14'])->and(MetaBatchAsk::count())->toBe(1);

        // sin ficha y sin un creativo libre para variar
        MetaBatchAsk::query()->delete();
        urgProponer([7 => urgDecision(7, 'DrainBlast')]);
        expect(urgFila())->toMatchArray(['status' => 'blocked', 'blocked_reason' => BatchAsks::PROFILE])
            ->and(QueueProposer::demandToday()['unfilled'][0]['blocked'])
            ->toBe('Falta la ficha del producto y no hay un creativo libre para variar: el dueño completa la ficha para que la IA escriba el encargo.')
            ->and(DB::table('creative_batches')->count())->toBe(0);
    });

    it('el encargo urgente que descartaste hoy: lo dice, y mañana se vuelve a pedir', function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 00:35:00', 'America/Caracas'));
        $d = [7 => urgDecision(7, 'DrainBlast', ['creatives' => [410 => urgCreativo(410, 'C0410')], 'winner' => urgGanador(410, 'C0410')])];
        urgProponer($d);
        $id = DB::table('creative_batches')->value('id');
        DB::table('creative_batches')->where('id', $id)->update(['status' => 'discarded', 'status_at' => now(), 'status_by' => 1]);
        // al abrir «Tu día en Meta Ads», antes de otra corrida, ya lo dice
        $aviso = ['key' => '7:' . URG_CAR . ':hold_prune', 'group' => 'aviso', 'title' => 'Hoy se le pide…', 'detail' => [], 'ask' => URG_CAR, 'ask_days' => 3];
        expect(BatchAsks::live([$aviso], '2026-12-14')[0]['title'])->toBe('No se pudo pedir el batch urgente al líder: ' . BatchAsks::discarded('2026-12-14') . '. Mientras tanto, la ciudad no se pausa');

        urgProponer($d);
        expect(urgFila())->toMatchArray(['status' => 'blocked', 'blocked_reason' => 'lo descartaste el 14/12 en «Cola y banca»; al día siguiente se vuelve a pedir'])
            ->and(DB::table('creative_batches')->count())->toBe(1);
        $this->travelTo(CarbonImmutable::parse('2026-12-15 00:35:00', 'America/Caracas'));
        urgProponer($d);
        expect(DB::table('creative_batches')->count())->toBe(2)
            ->and(urgFila())->toMatchArray(['status' => 'asked', 'asked_on' => '2026-12-15', 'blocked_since' => null]);
    });
});

describe('.233: un día suelto no reinicia la cuenta', function () {
    // DrainBlast Carabobo pierde desde el 09/12 (la racha, desde el 11/12): $25 por día y 2 compras ($12,50; BE $8,83)
    $h = function (string $today, array $newAds = []) {
        $daily = [];
        for ($d = '2026-12-01'; $d < $today; $d = date('Y-m-d', strtotime("{$d} +1 day"))) {
            $daily[$d] = ['spend' => 25.0, 'purchases' => 2.0];
        }

        return ['daily' => $daily, 'budget_events' => [], 'new_ads' => $newAds];
    };
    // Lo que decide la escalera ese día, con el pedido anotado (como OpsFacts → MetaDecisions::plan)
    $escalera = function (string $today, array $newAds = []) use ($h) {
        $yesterday = date('Y-m-d', strtotime("{$today} -1 day"));
        $l = MetaDecisions::ladder($h($today, $newAds), ['adsets' => []], URG_CAR, '2026-12-11', $yesterday, 2, 30.0, BatchAsks::open([URG_CAR])[URG_CAR] ?? null);
        $a = (new CampaignRules(DecisionSettings::defaults()))->action(['c' => 5.65, 'be' => 8.83, 'mode' => 'normal', 'budget' => 25.0, 'spend3' => 75.0, 'purchases3' => 6,
            'running' => 4, 'bank_ready' => [], 'ladder' => $l]);

        return ['action' => $a, 'facts' => ['since' => $l['since'], 'batch' => $l['batch']['date'] ?? null]];
    };
    $anotar = function (string $today, array $action, ?array $facts, ?int $batchId = null, bool $active = true) {
        $d = [7 => urgDecision(7, 'DrainBlast', ['action' => $action, 'facts' => $facts, 'active' => $active])];
        BatchAsks::record($d, [7 => ['slots' => ['advance' => [], 'covered' => $batchId ? [$batchId => $today] : [], 'new' => []]]], [], [], [], $today);
    };

    it('una «Pausa» que no aplicaste sigue al día siguiente; un día frenado por las 24 horas o «se está recuperando» no cambia la fecha', function () use ($escalera, $anotar) {
        $id = DB::table('creative_batches')->insertGetId(['product_id' => 7, 'number' => 201, 'status' => 'approved']);
        // 14/12: hoy se pide; queda anotado
        $e = $escalera('2026-12-14');
        expect($e['action']['reading'])->toEndWith('hoy se le pide uno urgente al líder.');
        $anotar('2026-12-14', $e['action'], $e['facts'], $id);
        expect(urgFila())->toMatchArray(['status' => 'asked', 'asked_on' => '2026-12-14']);
        // 15/12: la bajada frenada por las 24 horas (sin la marca); 16/12: «se está recuperando» (sin la marca)
        $anotar('2026-12-15', ['key' => 'wait', 'label' => 'Esperar', 'cooldown' => ['held' => 'bajar el presupuesto']], $e['facts']);
        $anotar('2026-12-16', ['key' => 'hold', 'label' => 'Mantener'], $e['facts']);
        expect(urgFila())->toMatchArray(['status' => 'asked', 'asked_on' => '2026-12-14', 'closed_on' => null]);
        // 17/12: sigue esperando, con la misma fecha
        $e = $escalera('2026-12-17');
        expect($e['action']['key'])->toBe('hold_prune')
            ->and(UrgentList::waiting('hold_prune', null, null, $e['action']['ladder']))->toStartWith('Espera hasta el 18/12: el 14/12 se le pidió un batch urgente al líder');
        $anotar('2026-12-17', $e['action'], $e['facts'], $id);
        // 18/12: 3 días cerrados sin llegar: «Pausa». No la aplicas
        $e = $escalera('2026-12-18');
        expect($e['action']['key'])->toBe('pause_city');
        $anotar('2026-12-18', $e['action'], $e['facts'], $id);
        expect(urgFila())->toMatchArray(['asked_on' => '2026-12-14', 'closed_on' => null]);
        // 19/12: sigue siendo «Pausa», no «hoy se le pide»
        $e = $escalera('2026-12-19');
        expect($e['action']['key'])->toBe('pause_city')
            ->and($e['action']['reading'])->toContain('El 14/12 se le pidió un batch urgente al líder y en 4 días cerrados no llegó.');
    });

    it('revisión de la .233: si descartas el batch urgente mientras espera, al día siguiente no sale «Pausa»: se vuelve a pedir', function () use ($escalera, $anotar) {
        $id = DB::table('creative_batches')->insertGetId(['product_id' => 7, 'number' => 201, 'status' => 'approved']);
        $e = $escalera('2026-12-14');
        $anotar('2026-12-14', $e['action'], $e['facts'], $id);
        $e = $escalera('2026-12-17');
        $anotar('2026-12-17', $e['action'], $e['facts'], $id);
        // el 17/12 (su último día de espera) lo descartas en «Cola y banca»
        DB::table('creative_batches')->where('id', $id)->update(['status' => 'discarded', 'status_at' => CarbonImmutable::parse('2026-12-17 15:00:00', 'America/Caracas'),
            'status_by' => 1]);

        // 18/12: no es «Pausa» (no se le dio su batch): dice que lo descartaste y que se vuelve a pedir
        $e = $escalera('2026-12-18');
        expect($e['action']['key'])->toBe('hold_prune')
            ->and($e['action']['ladder'])->toMatchArray(['await' => true, 'blocked' => BatchAsks::discarded('2026-12-17')])
            ->and($e['action']['reading'])->toEndWith('no se pudo pedir uno urgente al líder: lo descartaste el 17/12 en «Cola y banca»; al día siguiente se vuelve a pedir.');
        // las propuestas de ese día lo vuelven a pedir y la espera cuenta desde ahí
        $nuevo = DB::table('creative_batches')->insertGetId(['product_id' => 7, 'number' => 202, 'status' => 'approved']);
        $anotar('2026-12-18', $e['action'], $e['facts'], $nuevo);
        expect(urgFila())->toMatchArray(['status' => 'asked', 'creative_batch_id' => $nuevo, 'asked_on' => '2026-12-18'])
            ->and($escalera('2026-12-19')['action']['ladder'])->toMatchArray(['hold' => true, 'since' => '2026-12-18']);
    });

    it('se cierra cuando entra el batch, cuando se pausa la campaña o cuando la racha termina; con el mismo batch y la misma racha, se reabre', function () use ($escalera, $anotar) {
        $id = DB::table('creative_batches')->insertGetId(['product_id' => 7, 'number' => 201, 'status' => 'approved']);
        $pedir = function (string $day) use ($escalera, $anotar, $id) {
            $e = $escalera($day);
            $anotar($day, $e['action'], $e['facts'], $id);
        };
        $pedir('2026-12-14');
        // entró el batch el 17/12
        $e = $escalera('2026-12-18', ['2026-12-17']);
        $anotar('2026-12-18', $e['action'], $e['facts']);
        expect(urgFila()['closed_on'])->toBe('2026-12-18');

        // la campaña se pausó
        MetaBatchAsk::query()->delete();
        $pedir('2026-12-14');
        $anotar('2026-12-15', ['key' => 'none', 'label' => 'Nada'], null, null, false);
        expect(urgFila()['closed_on'])->toBe('2026-12-15');

        // la racha terminó (volvió a vender debajo del BE) y empezó otra: con el mismo batch todavía en camino, se reabre con su día
        MetaBatchAsk::query()->delete();
        $pedir('2026-12-14');
        $anotar('2026-12-15', ['key' => 'scale', 'label' => 'Subir'], null);
        expect(urgFila()['closed_on'])->toBe('2026-12-15');
        $anotar('2026-12-16', ['key' => 'hold_prune', 'label' => 'Mantener y podar', 'ladder' => ['await' => true, 'days' => 3]], ['since' => '2026-12-14', 'batch' => null], $id);
        expect(urgFila())->toMatchArray(['status' => 'asked', 'asked_on' => '2026-12-14', 'closed_on' => null])->and(MetaBatchAsk::count())->toBe(1);
        // con una racha que empezó después del pedido, es otro pedido
        $anotar('2026-12-20', ['key' => 'hold_prune', 'label' => 'Mantener y podar', 'ladder' => ['await' => true, 'days' => 3]], ['since' => '2026-12-18', 'batch' => null], $id);
        expect(urgFila())->toMatchArray(['asked_on' => '2026-12-20'])->and(MetaBatchAsk::whereNotNull('closed_on')->count())->toBe(1);
    });
});

describe('.233: el urgente de un producto en testeo', function () {
    it('no entra a la ronda de testeo: queda para la ciudad que lo espera, que lo lanza cuando llega a la banca', function () {
        urgEnTesteo(5, true, 1);
        foreach (['RODI', 'ESPA', 'CAMI'] as $i => $code) {
            DB::table('ad_angles')->insert(['product_id' => 5, 'code' => $code, 'name' => $code, 'position' => $i + 1]);
        }
        $id = DB::table('creative_batches')->insertGetId(['product_id' => 5, 'number' => 201, 'status' => 'approved', 'angle_code' => 'RODI']);
        MetaBatchAsk::create(['product_id' => 5, 'campaign_meta_id' => URG_CAR, 'city' => 'Carabobo', 'status' => 'asked', 'creative_batch_id' => $id, 'asked_on' => '2026-12-14']);

        expect(BatchAsks::reserved())->toBe([$id]);
        TestingPhase::candidates([5], [], BatchAsks::reserved());
        expect(DB::table('creative_batches')->where('id', $id)->value('testing_round'))->toBeNull();
        // sin el pedido, entraría a la ronda (como antes)
        expect(TestingPhase::adopt(5))->toBe(1);

        // en la banca y fuera de la ronda, la ciudad lo lanza
        $a = (new CampaignRules(DecisionSettings::defaults()))->action(['c' => 5.65, 'be' => 8.83, 'mode' => 'normal', 'budget' => 25.0, 'spend3' => 75.0, 'purchases3' => 6,
            'running' => 4, 'bank_ready' => ['B0201'], 'ladder' => ['batch' => null, 'lowered' => null, 'span' => null, 'recent' => null, 'asked' => ['date' => '2026-12-14', 'closed' => 1]]]);
        expect($a['key'])->toBe('intervene')->and($a['proposal'])->toStartWith('Primero un batch nuevo: lanzar B0201 de la banca.');
    });

    it('revisión de la .233: la iteración que el análisis manda en la misma corrida tampoco entra a la ronda', function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 00:35:00', 'America/Caracas'));
        config(['services.openai.key' => null]);
        urgEnTesteo(5, true, 1);
        foreach (['RODI', 'ESPA', 'CAMI'] as $i => $code) {
            DB::table('ad_angles')->insert(['product_id' => 5, 'code' => $code, 'name' => $code, 'position' => $i + 1]);
        }
        DB::table('meta_analyses')->insert(['date' => '2026-12-14', 'version' => 1]);
        // AnalysisSender cubre el urgente de hoy con la iteración de un creativo (aprobada, sin ronda)
        $sender = new class extends \App\Services\Meta\Analysis\AnalysisSender {
            public function fill(\App\Models\MetaAnalysis $analysis, array $quotas): array
            {
                $id = DB::table('creative_batches')->insertGetId(['product_id' => 5, 'number' => 231, 'status' => 'approved', 'kind' => 'iteration', 'angle_code' => 'RODI',
                    'reference_creative_id' => 410, 'due_date' => $quotas[5][0]]);

                return ['sent' => ['B0231'], 'used' => [5 => [$id => $quotas[5][0]]], 'skipped' => []];
            }
        };
        $md = Mockery::mock(MetaDecisions::class);
        $md->allows('forProducts')->andReturn([5 => urgDecision(5, 'FlexiStep')]);
        (new QueueProposer($md, null, new DecisionSettings(), $sender))->run();

        $id = (int) DB::table('creative_batches')->where('number', 231)->value('id');
        expect(DB::table('creative_batches')->where('id', $id)->value('testing_round'))->toBeNull()
            ->and(urgFila())->toMatchArray(['status' => 'asked', 'creative_batch_id' => $id, 'asked_on' => '2026-12-14']);
    });

    it('revisión de la .233: con la reserva en 0 días, el pedido urgente queda anotado con su batch, no con uno de la ronda', function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 00:35:00', 'America/Caracas'));
        config(['services.openai.key' => null]);
        (new DecisionSettings())->save(['reserve_due_days' => 0]);
        urgEnTesteo(5, true, 1);
        foreach (['RODI', 'ESPA', 'CAMI'] as $i => $code) {
            DB::table('ad_angles')->insert(['product_id' => 5, 'code' => $code, 'name' => $code, 'position' => $i + 1]);
        }
        // U5 (sin stock): los encargos de la ronda (para hoy, por la reserva en 0) salen antes que el urgente
        urgProponer([5 => urgDecision(5, 'FlexiStep', ['level' => 5])]);

        $round = DB::table('creative_batches')->whereNotNull('testing_round')->count();
        $urgent = DB::table('creative_batches')->whereNull('testing_round')->get();
        expect($round)->toBeGreaterThan(0)->and($urgent)->toHaveCount(1)
            ->and(urgFila())->toMatchArray(['status' => 'asked', 'creative_batch_id' => $urgent[0]->id]);
    });

    it('frena la salida del siguiente producto por montar: «Hoy necesitan un batch»', function () {
        $today = now(config('app.timezone'))->toDateString();
        DB::table('products')->insert(['id' => 20, 'title' => 'GLOWMAX']);
        DB::table('product_profiles')->insert(['product_id' => 20, 'what_it_is' => 'a', 'benefits' => 'b', 'mechanism' => 'c', 'phase' => 'queued', 'queue_position' => 1]);
        DB::table('product_personas')->insert(['product_id' => 20, 'name' => 'Ana', 'who' => 'x', 'pain' => 'y']);
        DB::table('ad_angles')->insert(['product_id' => 20, 'code' => 'POSP', 'name' => 'Posparto', 'position' => 1]);
        urgEnTesteo(7);
        $decisions = [7 => urgDecision(7, 'DrainBlast')];

        expect((new ProductQueue())->release($decisions, $today, 1))->toBeNull()
            ->and(Setting::get(ProductQueue::CHECK)['missing'])->toContain('Hoy necesitan un batch: DrainBlast en Carabobo.')
            ->and(DB::table('product_profiles')->where('product_id', 20)->value('phase'))->toBe('queued');

        // la misión del producto nuevo: también el de un producto en testeo y el de uno sin trabajo (U5)
        $conditions = (new ReflectionClass(NewProductMissions::class))->getMethod('conditions');
        $decisions[6] = urgDecision(6, 'Comprimax', ['level' => 5]);
        DB::table('products')->insert(['id' => 6, 'title' => 'COMPRIMAX']);
        expect($conditions->invoke(new NewProductMissions(), $decisions, $today, null)['need_today'])->toBe(['DrainBlast en Carabobo', 'Comprimax en Carabobo']);
    });

    it('revisión de la .233: una ciudad cuyo batch urgente no se pudo pedir no frena la salida del siguiente producto (nadie puede hacer ese batch)', function () {
        $today = now(config('app.timezone'))->toDateString();
        DB::table('products')->insert(['id' => 20, 'title' => 'GLOWMAX']);
        DB::table('product_profiles')->insert(['product_id' => 20, 'what_it_is' => 'a', 'benefits' => 'b', 'mechanism' => 'c', 'phase' => 'queued', 'queue_position' => 1]);
        DB::table('product_personas')->insert(['product_id' => 20, 'name' => 'Ana', 'who' => 'x', 'pain' => 'y']);
        DB::table('ad_angles')->insert(['product_id' => 20, 'code' => 'POSP', 'name' => 'Posparto', 'position' => 1]);
        urgEnTesteo(7);
        $bloqueada = fn (string $reason, string $key = 'hold_prune') => ['action' => ['key' => $key, 'label' => 'x', 'ladder' => ['await' => true, 'days' => 3, 'blocked' => $reason]]];
        // DrainBlast en testeo, sin ficha ni creativo libre; Comprimax (vende) Malo, con su ciudad que entrega bien; Termafit en «Pausa» por el tope
        $decisions = [7 => urgDecision(7, 'DrainBlast', $bloqueada(BatchAsks::PROFILE)), 6 => urgDecision(6, 'Comprimax', $bloqueada(BatchAsks::MALO) + ['malo' => true]),
            9 => urgDecision(9, 'Termafit', $bloqueada(BatchAsks::MALO, 'pause_city'))];
        DB::table('products')->insert(['id' => 6, 'title' => 'COMPRIMAX']);

        $conditions = (new ReflectionClass(NewProductMissions::class))->getMethod('conditions');
        expect($conditions->invoke(new NewProductMissions(), $decisions, $today, null)['need_today'])->toBe([]);
        expect((new ProductQueue())->release($decisions, $today, 1))->toBe(20);
    });
});

describe('.233: «Tu día en Meta Ads» con el pedido real', function () {
    beforeEach(function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 09:00:00', 'America/Caracas'));
        $this->aviso = ['key' => '7:' . URG_CAR . ':hold_prune', 'group' => 'aviso', 'kind' => 'hold_prune',
            'title' => 'Hoy se le pide un batch urgente al líder: los 3 días cerrados empiezan a contar desde que esté en su cola. No toques el presupuesto', 'detail' => ['x'],
            'ask' => URG_CAR, 'ask_days' => 3];
        $this->bajada = ['key' => '7:' . URG_CAR . ':decrease', 'kind' => 'decrease', 'title' => 'Baja el presupuesto a $25,00 por día', 'detail' => ['x'], 'ask' => URG_CAR, 'ask_days' => 3];
    });

    it('pedido hoy: «Espera hasta el 18/12: hoy se le pidió un batch urgente al líder (B0201)…»; en la bajada, la primera línea', function () {
        $id = DB::table('creative_batches')->insertGetId(['product_id' => 7, 'number' => 201, 'status' => 'approved']);
        MetaBatchAsk::create(['product_id' => 7, 'campaign_meta_id' => URG_CAR, 'status' => 'asked', 'creative_batch_id' => $id, 'asked_on' => '2026-12-14']);
        [$a, $b, $otro] = BatchAsks::live([$this->aviso, $this->bajada, ['key' => 'x', 'title' => 'Otro', 'detail' => []]], '2026-12-14');

        expect($a['title'])->toBe('Espera hasta el 18/12: hoy se le pidió un batch urgente al líder (B0201) y se le dan 3 días cerrados para ver si llega. Si no, toca pausar la ciudad')
            ->and($a['key'])->toBe($this->aviso['key'])
            ->and($b['title'])->toBe('Baja el presupuesto a $25,00 por día')->and($b['detail'][0])->toBe('El batch urgente ya está en la cola del líder (B0201).')
            ->and($otro['title'])->toBe('Otro');
        // un análisis de otro día queda como estaba
        expect(BatchAsks::live([$this->aviso], '2026-12-13')[0]['title'])->toBe($this->aviso['title']);
    });

    it('no se pudo pedir: lo dice', function () {
        MetaBatchAsk::create(['product_id' => 7, 'campaign_meta_id' => URG_CAR, 'status' => 'blocked', 'blocked_reason' => BatchAsks::ANGLE, 'blocked_on' => '2026-12-14',
            'blocked_since' => '2026-12-14']);
        [$a, $b] = BatchAsks::live([$this->aviso, $this->bajada], '2026-12-14');

        expect($a['title'])->toStartWith('No se pudo pedir el batch urgente al líder: tienes que elegir el ángulo nuevo del producto')
            ->and($b['detail'][0])->toBe('No se pudo pedir el batch urgente al líder: ' . BatchAsks::ANGLE . '.');
    });

    it('revisión de la .233: el aviso se pone al día también si el análisis ya decía otra cosa (bloqueado, o pedido y después descartado)', function () {
        $id = DB::table('creative_batches')->insertGetId(['product_id' => 7, 'number' => 202, 'status' => 'approved']);
        MetaBatchAsk::create(['product_id' => 7, 'campaign_meta_id' => URG_CAR, 'status' => 'asked', 'creative_batch_id' => $id, 'asked_on' => '2026-12-14']);
        // el análisis de las 00:30 leyó «lo descartaste ayer»; a las 00:35 se volvió a pedir
        $bloq = ['title' => 'No se pudo pedir el batch urgente al líder: lo descartaste el 13/12…', 'ask_was' => 'blocked:' . BatchAsks::discarded('2026-12-13')] + $this->aviso;
        expect(BatchAsks::live([$bloq], '2026-12-14')[0]['title'])
            ->toBe('Espera hasta el 18/12: hoy se le pidió un batch urgente al líder (B0202) y se le dan 3 días cerrados para ver si llega. Si no, toca pausar la ciudad');
        // si sigue igual que lo que leyó el análisis, queda como estaba
        $igual = ['title' => 'Espera hasta el 18/12: …', 'ask_was' => 'asked:2026-12-14'] + $this->aviso;
        expect(BatchAsks::live([$igual], '2026-12-14')[0]['title'])->toBe('Espera hasta el 18/12: …');
        // el análisis decía «se le pidió…» y hoy lo descartaste: lo dice, en el aviso y en la bajada
        DB::table('creative_batches')->where('id', $id)->update(['status' => 'discarded', 'status_at' => now(), 'status_by' => 1]);
        [$a, $b] = BatchAsks::live([$igual, ['ask_was' => 'asked:2026-12-14'] + $this->bajada], '2026-12-14');
        expect($a['title'])->toBe('No se pudo pedir el batch urgente al líder: lo descartaste el 14/12 en «Cola y banca»; al día siguiente se vuelve a pedir. '
            . 'Mientras tanto, la ciudad no se pausa')
            ->and($b['detail'][0])->toBe('No se pudo pedir el batch urgente al líder: lo descartaste el 14/12 en «Cola y banca»; al día siguiente se vuelve a pedir.');
    });

    it('revisión de la .233: el asistente también lee lo que pasó después con el pedido (no solo el texto del análisis)', function () {
        Schema::table('meta_analyses', fn ($t) => [$t->string('status')->nullable(), $t->json('text')->nullable(), $t->json('warnings')->nullable(),
            $t->unsignedBigInteger('requested_by')->nullable()]);
        Schema::create('users', fn ($t) => [$t->id(), $t->string('names')->nullable(), $t->timestamps()]);
        $id = DB::table('creative_batches')->insertGetId(['product_id' => 7, 'number' => 201, 'status' => 'approved']);
        MetaBatchAsk::create(['product_id' => 7, 'campaign_meta_id' => URG_CAR, 'status' => 'asked', 'creative_batch_id' => $id, 'asked_on' => '2026-12-14']);
        \App\Models\MetaAnalysis::create(['date' => '2026-12-14', 'version' => 1, 'status' => 'ok', 'marks' => [],
            'urgent' => [['product' => 'DrainBlast', 'city' => 'Carabobo', 'label' => 'Mantener y podar', 'text' => 'No hay batch en la banca para lanzar: hoy se le pide uno urgente al líder.',
                'urgency' => 2, 'kind' => 'hold_prune', 'ask_was' => 'new'] + $this->aviso]]);

        $res = app(\App\Services\Assistant\Tools\MetaAnalysisTool::class)->run([]);
        expect($res->data['lista_urgente'][0]['despues_del_analisis'])
            ->toBe('Espera hasta el 18/12: hoy se le pidió un batch urgente al líder (B0201) y se le dan 3 días cerrados para ver si llega. Si no, toca pausar la ciudad');
    });

    it('la pantalla lo usa', function () {
        expect(file_get_contents(app_path('Http/Controllers/MetaAnalysisController.php')))->toContain("'urgent' => BatchAsks::live(\$a->urgent ?? [], \$a->date->toDateString())");
    });
});

describe('.233, el tope de «Reglas»: desde cuándo sigue bloqueado', function () {
    it('se conserva mientras siga bloqueado sin interrupción; si se pudo pedir, la cuenta del tope vuelve a empezar', function () {
        $id = DB::table('creative_batches')->insertGetId(['product_id' => 7, 'number' => 201, 'status' => 'approved']);
        $d = [7 => urgDecision(7, 'DrainBlast')];
        $cubre = fn (string $day) => [7 => ['slots' => ['advance' => [], 'covered' => [$id => $day], 'new' => []]]];
        // producto Malo (DemandPlanner no lo toma), dos días seguidos
        BatchAsks::record($d, [], [], [], [], '2026-12-14');
        BatchAsks::record($d, [], [], [], [], '2026-12-15');
        expect(urgFila())->toMatchArray(['status' => 'blocked', 'blocked_on' => '2026-12-15', 'blocked_since' => '2026-12-14']);
        // un día sin la marca (la «Pausa» frenada por las 24 horas) no lo cambia
        BatchAsks::record([7 => urgDecision(7, 'DrainBlast', ['action' => ['key' => 'wait', 'label' => 'Esperar']])], [], [], [], [], '2026-12-16');
        expect(urgFila())->toMatchArray(['blocked_on' => '2026-12-15', 'blocked_since' => '2026-12-14']);
        // se destrabó y se pidió: la cuenta del tope se borra
        BatchAsks::record($d, $cubre('2026-12-17'), [], [], [], '2026-12-17');
        expect(urgFila())->toMatchArray(['status' => 'asked', 'asked_on' => '2026-12-17', 'blocked_since' => null]);
        // si vuelve a bloquearse, cuenta desde ese día
        DB::table('creative_batches')->where('id', $id)->update(['status' => 'discarded']);
        BatchAsks::record($d, $cubre('2026-12-18'), [], [], [], '2026-12-18');
        expect(urgFila())->toMatchArray(['status' => 'blocked', 'blocked_since' => '2026-12-18'])->and(MetaBatchAsk::count())->toBe(1);
    });

    it('«Tu día en Meta Ads» dice cuándo toca pausar (con 0 en «Reglas», que no se pausa)', function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 09:00:00', 'America/Caracas'));
        MetaBatchAsk::create(['product_id' => 7, 'campaign_meta_id' => URG_CAR, 'status' => 'blocked', 'blocked_reason' => BatchAsks::ANGLE, 'blocked_on' => '2026-12-14',
            'blocked_since' => '2026-12-13']);
        $aviso = ['key' => '7:' . URG_CAR . ':hold_prune', 'group' => 'aviso', 'title' => 'x', 'detail' => [], 'ask' => URG_CAR, 'ask_days' => 3];

        expect(BatchAsks::live([$aviso], '2026-12-14')[0]['title'])
            ->toBe('No se pudo pedir el batch urgente al líder: ' . BatchAsks::ANGLE . '. Si el 21/12 sigue así y sin dejar dinero, toca pausar la ciudad');
        (new DecisionSettings())->save(['batch_blocked_max_days' => 0]);
        expect(BatchAsks::live([$aviso], '2026-12-14')[0]['title'])->toEndWith('. Mientras tanto, la ciudad no se pausa');
    });
});

describe('Revisión de la .233: sin consultas de más', function () {
    it('saber si la tabla existe se pregunta una sola vez (no en cada llamada)', function () {
        DB::enableQueryLog();
        BatchAsks::stamp();
        BatchAsks::open([URG_CAR]);
        BatchAsks::reserved();
        $schema = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'sqlite_master') || str_contains($q['query'], 'information_schema'));

        expect($schema)->toHaveCount(1);
    });
});

describe('.233: el caché de las decisiones ve un pedido nuevo', function () {
    it('cambiar una fila de meta_batch_asks cambia la llave del caché', function () {
        $facts = Mockery::mock(AdFacts::class);
        $facts->shouldReceive('load')->times(2)->andReturn([]);
        $ops = Mockery::mock(OpsFacts::class);
        $ops->allows('campaigns')->andReturn(['history_since' => null, 'today' => '2026-12-14', 'yesterday' => '2026-12-13', 'campaigns' => []]);
        $ops->allows('products')->andReturn([]);
        $ops->allows('worth')->andReturn([]);
        $md = new MetaDecisions($facts, new DecisionSettings(), $ops);

        $md->forProducts([7]);
        $md->forProducts([7]);
        $this->travel(1)->seconds();
        MetaBatchAsk::create(['product_id' => 7, 'campaign_meta_id' => URG_CAR, 'status' => 'blocked', 'blocked_reason' => 'x', 'blocked_on' => '2026-12-14']);
        $md->forProducts([7]);
    });
});
