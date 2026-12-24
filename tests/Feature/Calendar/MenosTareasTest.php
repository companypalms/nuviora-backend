<?php

use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Assistant\Actions\ActionContext;
use App\Services\Assistant\Actions\Tools\CalendarMarkTool;
use App\Services\Assistant\Tools\CalendarTool;
use App\Services\Calendar\CalendarSettings;
use App\Services\Calendar\Readers\ReminderFacts;
use App\Services\Calendar\Rules\DayGroups;
use App\Services\Calendar\Rules\ReminderRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// «Tu día», la primera entrega del 24/12/2026: menos tareas («Decisiones de hoy»), la frase en grande y la prioridad libre
// (de Urgente a Normal, solo hoy o siempre, con «Deshacer»).

beforeEach(function () {
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('users', fn ($t) => [$t->id(), $t->string('names'), $t->string('surnames')->default(''), $t->string('phone')->default(''), $t->string('address')->default(''),
        $t->string('email')->unique(), $t->string('password'), $t->unsignedBigInteger('role_id')->nullable(), $t->timestamps()]);
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('recurring_expenses', fn ($t) => [$t->id(), $t->boolean('is_active')->default(true), $t->timestamps()]);
    foreach (['2026_10_29_300000_create_calendar_tables', '2026_11_10_100000_add_repeat_days_to_calendar_notes', '2026_11_06_100000_create_calendar_item_plans_table',
        '2026_12_24_150000_create_calendar_day_plans_table', '2026_12_25_100000_create_calendar_hours_tables', '2026_11_06_200000_create_calendar_timers_and_days_tables'] as $m) {
        (require database_path("migrations/{$m}.php"))->up();
    }
    encender(['approvals', 'inventory']);
    // Lo de ahora: 2 comprobantes por revisar y un producto en rojo
    $facts = new class extends ReminderFacts {
        public array $today = [];

        public function __construct()
        {
        }

        public function forRange(CarbonImmutable $from, CarbonImmutable $to): array
        {
            return [];
        }

        public function now(CarbonImmutable $now): array
        {
            return $this->today;
        }

        public function expenses(CarbonImmutable $until): array
        {
            return [];
        }
    };
    $facts->today = ['approvals' => ['receipts' => 2], 'inventory' => ['red' => 1, 'orange' => 3]];
    $this->facts = $facts;
    app()->instance(ReminderFacts::class, $facts);
    $this->travelTo(CarbonImmutable::parse('2026-11-06 09:00:00'));
    $role = Role::forceCreate(['description' => 'Admin']);
    $this->admin = User::forceCreate(['names' => 'Admin', 'email' => 'admin@test', 'password' => 'x', 'role_id' => $role->id]);
    Sanctum::actingAs($this->admin);
});

function encender(array $on, array $over = []): void
{
    Setting::set('calendar', ['started_on' => '2026-11-01', 'rules' => $over + array_combine(array_keys(ReminderRules::RULES),
        array_map(fn (string $key) => ['on' => in_array($key, $on, true)], array_keys(ReminderRules::RULES)))]);
}

function hoyDe($test): array
{
    return $test->getJson('/api/calendar/today?fresh=1')->assertOk()->json();
}

function etapaDe(array $today, string $key): ?string
{
    foreach ($today['plan'] as $stage) {
        if (in_array($key, array_column($stage['items'], 'item_key'), true)) {
            return $stage['key'];
        }
    }

    return null;
}

function notaDe($test, array $over = []): string
{
    return 'note:' . $test->postJson('/api/calendar/notes', $over + ['title' => 'Llamar al banco', 'date' => '2026-11-06', 'kind' => 'task', 'repeat' => 'none'])
        ->assertCreated()->json('id');
}

describe('Decisiones de hoy', function () {
    it('las que esperan un sí o un no salen en una sola línea, y cuentan como una', function () {
        $today = hoyDe($this);
        expect(array_column($today['items'], 'item_key'))->toBe([DayGroups::DECISIONS]);
        $d = $today['items'][0];
        expect($d)->toMatchArray(['title' => 'Decisiones de hoy (2)', 'status' => 'pending', 'priority' => 'alta', 'minutes' => 20, 'stage' => 'alta']);
        expect(array_column($d['children'], 'item_key'))->toEqualCanonicalizing(['rule:approvals', 'rule:inventory']);
        expect($today['counts'])->toBe(['pending' => 1, 'overdue' => 0, 'done' => 0])->and($today['minutes_left'])->toBe(20);
        expect(etapaDe($today, DayGroups::DECISIONS))->toBe('alta');
    });

    it('cada una se resuelve con lo suyo y la línea se termina sola con la última; se puede deshacer', function () {
        $mark = fn (string $key) => ['item_key' => $key, 'due_date' => '2026-11-06', 'status' => 'done'];
        $this->postJson('/api/calendar/marks', $mark('rule:approvals'))->assertOk();
        expect(hoyDe($this)['items'][0])->toMatchArray(['title' => 'Decisiones de hoy (1)', 'status' => 'pending', 'minutes' => 10]);
        $this->postJson('/api/calendar/marks', $mark('rule:inventory'))->assertOk();
        $today = hoyDe($this);
        expect($today['items'][0])->toMatchArray(['title' => 'Decisiones de hoy', 'status' => 'done'])->and($today['plan'])->toBe([]);
        expect(DB::table('calendar_days')->value('all_done_at'))->not->toBeNull();

        $this->deleteJson('/api/calendar/marks', ['item_key' => 'rule:inventory', 'due_date' => '2026-11-06'])->assertOk();
        expect(hoyDe($this)['items'][0]['status'])->toBe('pending');
    });

    it('la línea no se marca hecha a mano; descartarla descarta las que quedan, y la que llega después sale igual', function () {
        $this->facts->today = ['approvals' => ['receipts' => 2], 'inventory' => ['red' => 0, 'orange' => 3]];
        $body = ['item_key' => DayGroups::DECISIONS, 'due_date' => '2026-11-06'];
        $this->postJson('/api/calendar/marks', $body + ['status' => 'done'])->assertStatus(422)->assertJsonValidationErrors('status');
        $this->postJson('/api/calendar/marks', $body + ['status' => 'dismissed'])->assertOk();
        expect(DB::table('calendar_marks')->pluck('item_key')->all())->toBe(['rule:approvals']);
        expect(hoyDe($this)['plan'])->toBe([]);

        $this->facts->today['inventory']['red'] = 1;
        expect(hoyDe($this)['items'][0])->toMatchArray(['title' => 'Decisiones de hoy (1)', 'status' => 'pending']);

        $this->deleteJson('/api/calendar/marks', $body)->assertOk();
        expect(hoyDe($this)['items'][0]['title'])->toBe('Decisiones de hoy (2)');
    });

    it('el inventario solo pide algo si hay productos en rojo; los naranja se dicen', function () {
        $this->facts->today = ['inventory' => ['red' => 0, 'orange' => 3]];
        $child = collect(hoyDe($this)['items'][0]['children'])->firstWhere('item_key', 'rule:inventory');
        expect($child['status'])->toBe('done')->and($child['mark']['note'])->toBe('Ningún producto en rojo. 3 productos en naranja.');
    });

    it('en «Recordatorios fijos» se saca a su propia línea y se vuelve a meter', function () {
        $rule = fn () => collect($this->getJson('/api/calendar/settings')->json('rules'))->keyBy('key');
        expect($rule()['approvals'])->toMatchArray(['inside' => 'Decisiones de hoy', 'apart' => false])->and($rule()['rate']['inside'])->toBeNull();
        $this->putJson('/api/calendar/settings', ['rules' => ['approvals' => ['on' => true, 'apart' => true]]])->assertOk();
        expect(array_column(hoyDe($this)['items'], 'item_key'))->toEqualCanonicalizing(['rule:approvals', DayGroups::DECISIONS]);
        $this->putJson('/api/calendar/settings', ['rules' => ['approvals' => ['on' => true, 'apart' => false]]])->assertOk();
        expect(array_column(hoyDe($this)['items'], 'item_key'))->toBe([DayGroups::DECISIONS]);
    });

    it('su reloj toma la suma de los minutos y para solo con la última', function () {
        $this->postJson('/api/calendar/timer/start', ['item_key' => DayGroups::DECISIONS, 'due_date' => '2026-11-06'])->assertOk();
        expect(DB::table('calendar_timers')->value('minutes'))->toBe(20);
        $this->travel(5)->minutes();
        foreach (['rule:approvals', 'rule:inventory'] as $key) {
            $this->postJson('/api/calendar/marks', ['item_key' => $key, 'due_date' => '2026-11-06', 'status' => 'done'])->assertOk();
        }
        hoyDe($this);
        expect((array) DB::table('calendar_timers')->first(['spent_seconds', 'started_at', 'on_time']))->toBe(['spent_seconds' => 300, 'started_at' => null, 'on_time' => 1]);
    });

    it('el conteo sorpresa y la radiografía ya no rompen el día, tampoco en su propia línea', function () {
        encender(['surprise_count', 'inventory_radiography'], ['surprise_count' => ['on' => true, 'apart' => true], 'inventory_radiography' => ['on' => true, 'apart' => true]]);
        $this->facts->today = ['surprise_count' => [['agency' => 'A', 'products' => [['product' => 'X']]]],
            'inventory_radiography' => [['agency' => 'A', 'source' => 'ai', 'this_week' => true, 'content' => ['que_pasa' => 'Todo bien.']]]];
        expect(hoyDe($this)['plan'][0]['key'])->toBe('normal');
    });

    it('el asistente las dice una por una y marca cada una por su clave', function () {
        $tool = app(CalendarTool::class)->run(['cuando' => 'hoy'])->data;
        expect($tool['lo_de_hoy'])->toHaveCount(1)->and($tool['lo_de_hoy'][0])->toContain('Decisiones de hoy (2)')->toContain('clave rule:approvals')->not->toContain('clave group:');
        $ctx = new ActionContext($this->admin, null, [], CarbonImmutable::now());
        $p = app(CalendarMarkTool::class)->propose(['clave' => 'rule:approvals', 'texto' => null, 'fecha' => '2026-11-06', 'estado' => 'hecho', 'nota' => null], $ctx);
        expect($p->payload['item_key'])->toBe('rule:approvals');
    });
});

describe('La frase', function () {
    it('empieza con la que pidió el dueño; se cambia, se limpia y se puede quitar', function () {
        expect(hoyDe($this)['phrase'])->toBe(CalendarSettings::PHRASE);
        $this->putJson('/api/calendar/phrase', ['phrase' => "  Un paso\n a la vez "])->assertOk()->assertJsonPath('phrase', 'Un paso a la vez');
        expect(hoyDe($this)['phrase'])->toBe('Un paso a la vez');
        $this->putJson('/api/calendar/phrase', ['phrase' => str_repeat('a', 141)])->assertStatus(422)->assertJsonValidationErrors('phrase');
        $this->putJson('/api/calendar/phrase', ['phrase' => ''])->assertOk();
        expect(hoyDe($this)['phrase'])->toBe('');
    });
});

describe('La prioridad libre', function () {
    beforeEach(function () {
        encender([]);
        $this->vieja = notaDe($this, ['title' => 'Lo del martes', 'date' => '2026-11-03']);
        $this->mover = fn (string $key, string $due, string $priority, string $scope, array $order = []) => $this->putJson('/api/calendar/move',
            ['item_key' => $key, 'due_date' => $due, 'priority' => $priority, 'scope' => $scope] + ($order ? ['order' => $order] : []));
    });

    it('una urgente pasa a normal solo hoy; mañana vuelve a urgente', function () {
        expect(etapaDe(hoyDe($this), $this->vieja))->toBe('urgent');
        ($this->mover)($this->vieja, '2026-11-03', 'normal', 'today')->assertOk()->assertJsonPath('message', 'Normal, solo hoy.');
        $today = hoyDe($this);
        expect(etapaDe($today, $this->vieja))->toBe('normal')->and($today['overdue'][0])->toMatchArray(['stage' => 'normal', 'day_priority' => 'normal', 'priority' => 'normal']);
        $this->travelTo(CarbonImmutable::parse('2026-11-07 09:00:00'));
        expect(etapaDe(hoyDe($this), $this->vieja))->toBe('urgent');
    });

    it('siempre: también atrasada se queda donde la puso; «Volver al orden automático» la devuelve', function () {
        ($this->mover)($this->vieja, '2026-11-03', 'baja', 'always')->assertOk()->assertJsonPath('message', 'Baja, siempre.');
        $this->travelTo(CarbonImmutable::parse('2026-11-07 09:00:00'));
        expect(etapaDe(hoyDe($this), $this->vieja))->toBe('baja');
        $this->deleteJson('/api/calendar/order')->assertOk();
        expect(etapaDe(hoyDe($this), $this->vieja))->toBe('urgent');
    });

    it('algo de alta que se atrasa sigue pasando solo a urgente si nadie lo movió desde ahí', function () {
        $nota = notaDe($this, ['title' => 'Otra']);
        ($this->mover)($nota, '2026-11-06', 'alta', 'always')->assertOk();
        expect(etapaDe(hoyDe($this), $nota))->toBe('alta');
        $this->travelTo(CarbonImmutable::parse('2026-11-07 09:00:00'));
        expect(etapaDe(hoyDe($this), $nota))->toBe('urgent');
    });

    it('soltarla en un lugar del grupo solo por hoy no cambia lo de siempre; deshacer lo deja como estaba', function () {
        $a = notaDe($this, ['title' => 'Tarea A', 'minutes' => 5]);
        $b = notaDe($this, ['title' => 'Tarea B', 'minutes' => 10]);
        $antes = hoyDe($this)['plan'];
        $undo = ($this->mover)($this->vieja, '2026-11-03', 'normal', 'today', ["{$a}|2026-11-06", "{$this->vieja}|2026-11-03", "{$b}|2026-11-06"])->assertOk()->json('undo');
        expect(array_column(hoyDe($this)['plan'][0]['items'], 'item_key'))->toBe([$a, $this->vieja, $b]);
        expect(DB::table('calendar_item_plans')->whereNotNull('rank')->count())->toBe(0);

        // subir o bajar dentro del grupo, después, también es solo por hoy
        $this->putJson('/api/calendar/order', ['priority' => 'normal', 'item_keys' => [$b, $a, $this->vieja]])->assertOk()->assertJsonPath('message', 'Orden guardado solo por hoy.');
        expect(array_column(hoyDe($this)['plan'][0]['items'], 'item_key'))->toBe([$b, $a, $this->vieja]);

        $this->postJson('/api/calendar/move/undo', ['undo' => $undo])->assertOk();
        expect(hoyDe($this)['plan'])->toBe($antes);
        $this->postJson('/api/calendar/move/undo', ['undo' => $undo])->assertStatus(422);
    });

    it('siempre, con lugar: las demás del grupo que están ahí solo por hoy no cambian su prioridad', function () {
        $a = notaDe($this, ['title' => 'Tarea A', 'priority' => 'alta']);
        $b = notaDe($this, ['title' => 'Tarea B']);
        ($this->mover)($a, '2026-11-06', 'normal', 'today')->assertOk();
        ($this->mover)($this->vieja, '2026-11-03', 'normal', 'always', ["{$b}|2026-11-06", "{$a}|2026-11-06", "{$this->vieja}|2026-11-03"])->assertOk();
        expect(array_column(hoyDe($this)['plan'][0]['items'], 'item_key'))->toBe([$b, $a, $this->vieja]);
        $plans = DB::table('calendar_item_plans')->get()->keyBy('item_key');
        expect($plans[$a]->priority)->toBe('alta')->and((bool) $plans[$this->vieja]->keep_late)->toBeTrue()->and((bool) $plans[$b]->keep_late)->toBeFalse();
    });

    it('algo se puede poner en urgente, y «Decisiones de hoy» también se mueve', function () {
        encender(['approvals']);
        ($this->mover)(DayGroups::DECISIONS, '2026-11-06', 'urgente', 'today')->assertOk();
        $today = hoyDe($this);
        expect(etapaDe($today, DayGroups::DECISIONS))->toBe('urgent');
        ($this->mover)(DayGroups::DECISIONS, '2026-11-06', 'baja', 'always')->assertOk();
        expect(etapaDe(hoyDe($this), DayGroups::DECISIONS))->toBe('baja');
    });

    it('avisa si algo está mal y solo entra el Admin', function () {
        ($this->mover)($this->vieja, '2026-11-03', 'media', 'today')->assertStatus(422)->assertJsonValidationErrors('priority');
        ($this->mover)('note:999', '2026-11-03', 'alta', 'today')->assertStatus(422)->assertJsonValidationErrors('item_key');
        ($this->mover)($this->vieja, '2026-11-03', 'alta', 'nunca')->assertStatus(422);
        ($this->mover)($this->vieja, '2026-11-03', 'alta', 'today', ['note:1|2026-11-01'])->assertStatus(422);
        expect(DB::table('calendar_day_plans')->count())->toBe(0);
        $gerente = User::forceCreate(['names' => 'G', 'email' => 'g@test', 'password' => 'x', 'role_id' => Role::forceCreate(['description' => 'Gerente'])->id]);
        Sanctum::actingAs($gerente);
        ($this->mover)($this->vieja, '2026-11-03', 'alta', 'today')->assertStatus(403);
        $this->putJson('/api/calendar/phrase', ['phrase' => 'x'])->assertStatus(403);
        $this->postJson('/api/calendar/move/undo', ['undo' => 'x'])->assertStatus(403);
    });
});
