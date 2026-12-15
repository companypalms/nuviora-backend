<?php

use App\Models\MetaBatchAsk;
use App\Services\Assistant\Instructions;
use App\Services\Calendar\Readers\MetaReminderFacts;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\Meta\Decisions\DecisionSettings;
use App\Services\Meta\Decisions\MetaDecisions;
use App\Services\Meta\Products\ProductProfileRules;
use App\Services\Meta\Products\ProductProfiles;
use App\Services\Meta\Queue\BatchAsks;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// La ficha obligatoria (.238; dueño, 15/12/2026): "Cada producto que se esté anunciando debe tener la ficha. Eso de salir no esperar a
// los 7 días, sino que apenas veamos que ese producto se está anunciando, se debe validar si tiene ficha y si no tiene ficha. Yo
// debo poder colocar la ficha, me debe salir como tarea." Y antes, sobre el tope de 7 días de la ciudad que no puede pedir su
// batch urgente: "eso de no tiene ficha no me parece que deba tomarse en cuenta porque la ficha debe ser una tarea que coloque
// yo". En una base en memoria; Meta no se toca.

const FICHA_CAR = '120000000000000800';

beforeEach(function () {
    Schema::create('products', fn ($t) => [$t->id(), $t->string('title'), $t->string('showable_name')->nullable(), $t->timestamps()]);
    Schema::create('product_profiles', function ($t) {
        $t->id();
        $t->unsignedBigInteger('product_id');
        foreach (['what_it_is', 'benefits', 'mechanism', 'not_this', 'key_info', 'chat_details', 'photos_url'] as $c) {
            $t->text($c)->nullable();
        }
        $t->string('source')->nullable();
        $t->unsignedBigInteger('updated_by')->nullable();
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
        $t->string('name')->nullable();
        foreach (['who', 'pain', 'wants', 'objections'] as $c) {
            $t->text($c)->nullable();
        }
        $t->unsignedInteger('position')->default(0);
        $t->timestamp('archived_at')->nullable();
        $t->timestamps();
    });
    Schema::create('product_ad_settings', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id')->unique(), $t->string('mode')->default('normal'), $t->timestamps()]);
    Schema::create('meta_campaigns', fn ($t) => [$t->id(), $t->string('meta_id')->nullable(), $t->unsignedBigInteger('product_id')->nullable(),
        $t->string('effective_status')->nullable(), $t->timestamp('missing_since')->nullable(), $t->timestamps()]);
    Schema::create('creative_batches', fn ($t) => [$t->id(), $t->unsignedBigInteger('product_id'), $t->unsignedInteger('number')->nullable(), $t->string('status'),
        $t->timestamp('status_at')->nullable(), $t->timestamps()]);
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->json('value')->nullable(), $t->timestamps()]);
    (require database_path('migrations/2026_12_14_153244_create_meta_batch_asks_table.php'))->up();

    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00:00', 'America/Caracas'));
    DB::table('products')->insert([['id' => 5, 'title' => 'FLEXISTEP', 'showable_name' => 'FlexiStep'], ['id' => 6, 'title' => 'SOLO BRILLO', 'showable_name' => 'Solo Brillo'],
        ['id' => 7, 'title' => 'DRAINBLAST DESTAPADOR', 'showable_name' => 'DrainBlast'], ['id' => 8, 'title' => 'COMPRIMAX', 'showable_name' => 'Comprimax'],
        ['id' => 9, 'title' => 'TERMAFIT', 'showable_name' => 'Termafit'], ['id' => 10, 'title' => 'BOXBEAT', 'showable_name' => 'BoxBeat'],
        ['id' => 11, 'title' => 'CERVIMAX', 'showable_name' => 'Cervimax'], ['id' => 12, 'title' => 'GLOWMAX', 'showable_name' => 'GlowMax']]);
});

/** Una campaña del producto en Meta (prendida, salvo que se diga otra cosa). */
function fichaCampana(int $pid, string $status = 'ACTIVE', ?string $missing = null): void
{
    static $n = 0;
    DB::table('meta_campaigns')->insert(['meta_id' => (string) (120000000000000900 + ++$n), 'product_id' => $pid, 'effective_status' => $status, 'missing_since' => $missing]);
}

/** La ficha completa de un producto, guardada como la guarda la pantalla (o el asistente). */
function fichaCompleta(int $pid, string $source = 'owner'): void
{
    ProductProfiles::save($pid, ProductProfileRules::normalize(['what_it_is' => 'Un destapador', 'benefits' => 'Destapa', 'mechanism' => 'Con presión']),
        [ProductProfileRules::normalizePersona(['name' => 'Ana', 'who' => 'Ama de casa', 'pain' => 'El fregadero tapado'])], 1, $source);
}

/** Lo que lee hoy la tarea. */
function fichaHechos(): array
{
    return app(MetaReminderFacts::class)->profiles(CarbonImmutable::now(config('app.timezone')));
}

/** La tarea «Completa la ficha de …» de hoy, como la arma el calendario. */
function fichaTarea(): array
{
    $today = CarbonImmutable::now(config('app.timezone'))->toDateString();

    return ReminderRules::occurrence('meta_profile', $today, $today, ['meta_profiles' => fichaHechos()]);
}

describe('La tarea sale apenas el producto se anuncia', function () {
    it('en modo normal, en otro modo y en testeo; no la de un producto con ficha completa ni la de uno que no se anuncia', function () {
        // DrainBlast: 2 campañas prendidas, en modo normal, sin ficha
        fichaCampana(7);
        fichaCampana(7);
        // Comprimax en liquidación y Solo Brillo en pausa, con su campaña todavía prendida
        fichaCampana(8);
        DB::table('product_ad_settings')->insert([['product_id' => 8, 'mode' => 'liquidation'], ['product_id' => 6, 'mode' => 'paused']]);
        fichaCampana(6);
        // Termafit en testeo, sin campañas todavía y con la ficha a medias
        DB::table('product_profiles')->insert(['product_id' => 9, 'what_it_is' => 'Una faja', 'phase' => 'testing', 'phase_at' => now()->subDay()]);
        // FlexiStep, prendido y con la ficha completa (de antes)
        fichaCampana(5);
        DB::table('product_profiles')->insert(['product_id' => 5, 'what_it_is' => 'a', 'benefits' => 'b', 'mechanism' => 'c']);
        DB::table('product_personas')->insert(['product_id' => 5, 'name' => 'Ana', 'who' => 'x', 'pain' => 'y']);
        // BoxBeat con la campaña apagada, Cervimax con una que ya no está en Meta y GlowMax en la cola de productos por montar
        fichaCampana(10, 'PAUSED');
        fichaCampana(11, 'ACTIVE', now()->subDay()->toDateTimeString());
        DB::table('product_profiles')->insert(['product_id' => 12, 'phase' => 'queued', 'queue_position' => 1]);

        $f = fichaHechos();
        expect(array_column($f['missing'], 'product'))->toBe(['Comprimax', 'DrainBlast', 'Solo Brillo', 'Termafit'])
            ->and($f['missing'][1])->toBe(['id' => 7, 'product' => 'DrainBlast', 'lack' => ['Qué es', 'Para qué sirve', 'Cómo funciona', 'al menos un buyer persona'],
                'campaigns' => 2, 'testing' => false, 'blocked' => []])
            ->and($f['missing'][3])->toMatchArray(['id' => 9, 'lack' => ['Para qué sirve', 'Cómo funciona', 'al menos un buyer persona'], 'campaigns' => 0, 'testing' => true])
            ->and($f['done'])->toBe([]);

        $o = fichaTarea();
        expect($o['title'])->toBe('Completa la ficha de 4 productos')
            ->and(array_column($o['lines'], 'value', 'label'))
            ->toBe(['Comprimax' => '1 campaña activa', 'DrainBlast' => '2 campañas activas', 'Solo Brillo' => '1 campaña activa', 'Termafit' => 'En testeo'])
            ->and(array_column($o['actions'], 'link'))->toBe(['/admin/integraciones?seccion=meta&tab=profile&producto=8', '/admin/integraciones?seccion=meta&tab=profile&producto=7',
                '/admin/integraciones?seccion=meta&tab=profile&producto=6', '/admin/integraciones?seccion=meta&tab=profile&producto=9'])
            ->and($o['auto_done'])->toBeFalse();
    });

    it('sale en cuanto se prende la campaña: no espera el análisis de la mañana ni los 7 días', function () {
        expect(fichaTarea()['hidden'])->toBeTrue();
        fichaCampana(7);
        expect(fichaTarea()['title'])->toBe('Completa la ficha de DrainBlast');
    });

    it('dice qué ciudad no puede pedir su batch urgente por la ficha (solo las que siguen así)', function () {
        fichaCampana(7);
        MetaBatchAsk::create(['product_id' => 7, 'campaign_meta_id' => FICHA_CAR, 'city' => 'Carabobo', 'status' => 'blocked', 'blocked_reason' => BatchAsks::PROFILE,
            'blocked_on' => '2026-12-15']);
        // otra por un producto Malo y una ya cerrada: no son por la ficha
        MetaBatchAsk::create(['product_id' => 7, 'campaign_meta_id' => '1', 'city' => 'Aragua', 'status' => 'blocked', 'blocked_reason' => BatchAsks::MALO, 'blocked_on' => '2026-12-15']);
        MetaBatchAsk::create(['product_id' => 7, 'campaign_meta_id' => '2', 'city' => 'Lara', 'status' => 'blocked', 'blocked_reason' => BatchAsks::PROFILE, 'blocked_on' => '2026-12-10',
            'closed_on' => '2026-12-11']);

        expect(fichaHechos()['missing'][0]['blocked'])->toBe(['Carabobo'])
            ->and(fichaTarea()['lines'][0]['note'])->toEndWith('Carabobo no puede pedir su batch urgente hasta que la completes.');
    });
});

describe('Se tilda sola cuando ya no falta ninguna', function () {
    it('completar una deja la otra; completar la última la tilda; al día siguiente ya no sale', function () {
        fichaCampana(7);
        fichaCampana(8);

        fichaCompleta(7);
        $f = fichaHechos();
        expect(array_column($f['missing'], 'product'))->toBe(['Comprimax'])->and($f['done'])->toBe([['id' => 7, 'product' => 'DrainBlast']]);
        $o = fichaTarea();
        expect($o['auto_done'])->toBeFalse()->and($o['title'])->toBe('Completa la ficha de Comprimax')
            ->and(array_column($o['lines'], 'value', 'label'))->toBe(['Comprimax' => '1 campaña activa', 'DrainBlast' => 'Lista']);

        // el asistente también la completa (con la misma ficha)
        fichaCompleta(8, 'assistant');
        $o = fichaTarea();
        expect($o['auto_done'])->toBeTrue()
            ->and($o['title'])->toBe('Completa la ficha de 2 productos')
            ->and($o['auto_note'])->toBe('Completaste la ficha de Comprimax y DrainBlast hoy.');

        $this->travelTo(CarbonImmutable::parse('2026-12-16 08:00:00', 'America/Caracas'));
        expect(fichaHechos())->toBe(['missing' => [], 'done' => []])->and(fichaTarea()['hidden'])->toBeTrue();
    });

    it('guardar una ficha que ya estaba completa, o una que sigue incompleta, no la tilda', function () {
        fichaCampana(5);
        fichaCampana(7);
        DB::table('product_profiles')->insert(['product_id' => 5, 'what_it_is' => 'a', 'benefits' => 'b', 'mechanism' => 'c']);
        DB::table('product_personas')->insert(['product_id' => 5, 'name' => 'Ana', 'who' => 'x', 'pain' => 'y']);
        fichaCompleta(5);
        ProductProfiles::save(7, ProductProfileRules::normalize(['what_it_is' => 'Un destapador']), [], 1, 'owner');

        $f = fichaHechos();
        expect($f['done'])->toBe([])->and(array_column($f['missing'], 'product'))->toBe(['DrainBlast'])
            ->and($f['missing'][0]['lack'])->toBe(['Para qué sirve', 'Cómo funciona', 'al menos un buyer persona']);
        // la de un producto que no se anuncia tampoco
        fichaCompleta(12);
        expect(fichaHechos()['done'])->toBe([]);
    });

    it('«Tu día» se pone al día al momento (no espera el minuto del caché)', function () {
        fichaCampana(7);
        Cache::put('calendar.today.2026-12-15', ['viejo'], 60);
        fichaCompleta(7);

        expect(Cache::has('calendar.today.2026-12-15'))->toBeFalse();
    });
});

describe('«Sin ficha» no cuenta para el tope de 7 días', function () {
    $decision = fn () => [7 => ['product' => ['id' => 7, 'name' => 'DrainBlast', 'mode' => 'normal'], 'campaigns' => [FICHA_CAR => ['city' => 'Carabobo', 'active' => true,
        'action' => ['key' => 'hold_prune', 'label' => 'Mantener y podar', 'ladder' => ['await' => true, 'days' => 3]], 'ladder_facts' => ['since' => '2026-12-12', 'batch' => null]]]]];
    // sin ficha ni un creativo libre para variar (QueueProposer: «reference»), o el producto Malo (DemandPlanner no lo toma)
    $sinFicha = fn (string $day) => [[7 => ['slots' => ['covered' => [], 'advance' => [], 'new' => [$day]]]], [['product_id' => 7, 'due' => $day, 'code' => 'reference']]];
    $fila = fn () => MetaBatchAsk::where('campaign_meta_id', FICHA_CAR)->orderByDesc('id')->first();

    it('la ciudad bloqueada por la ficha queda anotada sin día de inicio del tope; si después se bloquea por otra cosa, la cuenta empieza ese día', function () use ($decision, $sinFicha, $fila) {
        [$demand, $unfilled] = $sinFicha('2026-12-14');
        BatchAsks::record($decision(), $demand, [], [], $unfilled, '2026-12-14');
        expect($fila()->only(['status', 'blocked_reason']))->toBe(['status' => 'blocked', 'blocked_reason' => BatchAsks::PROFILE])
            ->and($fila()->blocked_since)->toBeNull();
        [$demand, $unfilled] = $sinFicha('2026-12-15');
        BatchAsks::record($decision(), $demand, [], [], $unfilled, '2026-12-15');
        expect($fila()->blocked_on->toDateString())->toBe('2026-12-15')->and($fila()->blocked_since)->toBeNull();

        // ya tiene ficha, pero el producto salió Malo: el tope cuenta desde ese día (no desde el 14, cuando faltaba la ficha)
        BatchAsks::record($decision(), [], [], [], [], '2026-12-16');
        expect($fila()->blocked_reason)->toBe(BatchAsks::MALO)->and($fila()->blocked_since->toDateString())->toBe('2026-12-16');
        BatchAsks::record($decision(), [], [], [], [], '2026-12-17');
        expect($fila()->blocked_since->toDateString())->toBe('2026-12-16');
        // vuelve a faltar la ficha: deja de contar; y si vuelve a ser Malo, empieza de nuevo
        [$demand, $unfilled] = $sinFicha('2026-12-18');
        BatchAsks::record($decision(), $demand, [], [], $unfilled, '2026-12-18');
        expect($fila()->blocked_since)->toBeNull();
        BatchAsks::record($decision(), [], [], [], [], '2026-12-19');
        expect($fila()->blocked_since->toDateString())->toBe('2026-12-19')->and(MetaBatchAsk::count())->toBe(1);
    });

    it('una fila de la .233 (con el texto viejo y su día de inicio): al pasar a otro motivo, la cuenta empieza ese día', function () use ($decision, $fila) {
        MetaBatchAsk::create(['product_id' => 7, 'campaign_meta_id' => FICHA_CAR, 'city' => 'Carabobo', 'status' => 'blocked',
            'blocked_reason' => 'falta la ficha del producto y no hay un creativo libre para variar: complétala en «Ficha del producto»', 'blocked_on' => '2026-12-14',
            'blocked_since' => '2026-12-08']);
        BatchAsks::record($decision(), [], [], [], [], '2026-12-15');

        expect($fila()->blocked_reason)->toBe(BatchAsks::MALO)->and($fila()->blocked_since->toDateString())->toBe('2026-12-15');
    });

    it('la escalera no le cuenta los días (blocked_for vacío); por otro motivo, sí', function () {
        $h = ['daily' => ['2026-12-12' => ['spend' => 25.0, 'purchases' => 1], '2026-12-13' => ['spend' => 25.0, 'purchases' => 1], '2026-12-14' => ['spend' => 25.0, 'purchases' => 2]]];
        $con = fn (string $why) => MetaDecisions::ladder($h, ['adsets' => []], FICHA_CAR, '2026-12-12', '2026-12-14', 2, INF,
            ['status' => 'blocked', 'blocked_reason' => $why, 'blocked_on' => '2026-12-14', 'blocked_since' => '2026-12-10']);

        expect($con(BatchAsks::PROFILE)['blocked'])->toBe(BatchAsks::PROFILE)
            ->and($con(BatchAsks::PROFILE)['blocked_for'])->toBeNull()
            ->and($con(BatchAsks::ANGLE)['blocked_for'])->toBe(['since' => '2026-12-10', 'closed' => 4, 'spend' => 75.0, 'purchases' => 4.0]);
    });

    it('«Tu día en Meta Ads»: la ciudad sin ficha no dice cuándo se pausa, dice que la ficha no cuenta para tu tope; sin ángulo, sí lo dice', function () {
        $aviso = ['key' => '7:' . FICHA_CAR . ':hold_prune', 'group' => 'aviso', 'title' => 'x', 'detail' => [], 'ask' => FICHA_CAR, 'ask_days' => 3];
        MetaBatchAsk::create(['product_id' => 7, 'campaign_meta_id' => FICHA_CAR, 'status' => 'blocked', 'blocked_reason' => BatchAsks::PROFILE, 'blocked_on' => '2026-12-15',
            'blocked_since' => '2026-12-13']);

        expect(BatchAsks::live([$aviso], '2026-12-15')[0]['title'])
            ->toBe('No se pudo pedir el batch urgente al líder: ' . BatchAsks::PROFILE . '. La ficha no cuenta para tu tope: la ciudad no se pausa por eso');
        MetaBatchAsk::query()->update(['blocked_reason' => BatchAsks::ANGLE]);
        expect(BatchAsks::live([$aviso], '2026-12-15')[0]['title'])
            ->toBe('No se pudo pedir el batch urgente al líder: ' . BatchAsks::ANGLE . '. Si el 21/12 sigue así y sin dejar dinero, toca pausar la ciudad');
        expect((new DecisionSettings())->get()['batch_blocked_max_days'])->toBe(7.0);
    });

    it('la misión remite a la tarea de «Tu día»', function () {
        expect(BatchAsks::PROFILE)->toBe('falta la ficha del producto y no hay un creativo libre para variar: complétala con la tarea «Completa la ficha de …» de «Tu día»')
            ->and(BatchAsks::isProfile(BatchAsks::PROFILE))->toBeTrue()
            ->and(BatchAsks::isProfile('falta la ficha del producto y no hay un creativo libre para variar: complétala en «Ficha del producto»'))->toBeTrue()
            ->and(BatchAsks::isProfile(BatchAsks::MALO))->toBeFalse()
            ->and(BatchAsks::isProfile(null))->toBeFalse();
    });
});

describe('Dónde se lee', function () {
    it('«Tu día» lo lee aparte: si falla otra parte de Meta, la tarea de la ficha igual sale', function () {
        $src = file_get_contents(app_path('Services/Calendar/Readers/ReminderFacts.php'));
        expect($src)->toContain("\$facts['meta_profiles'] = \$this->meta->profiles(\$now);")
            ->and(file_get_contents(app_path('Services/Calendar/Readers/MetaReminderFacts.php')))->not->toContain("'no_profile'");
    });

    it('el asistente explica la regla igual', function () {
        $text = Instructions::build('Francisco', CarbonImmutable::parse('2026-12-15 10:00'));
        expect($text)->toContain('«Completa la ficha de …»')
            ->toContain('en cualquier modo')
            ->toContain('no cuenta para el tope');
    });
});
