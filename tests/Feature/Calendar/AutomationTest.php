<?php

use App\Models\CalendarAutomation;
use App\Models\CalendarTaskDay;
use App\Models\CalendarTimer;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Calendar\Automation\TaskLog;
use App\Services\Calendar\Readers\ReminderFacts;
use App\Services\Calendar\Rules\Automation;
use App\Services\Calendar\Rules\DayGroups;
use App\Services\Calendar\Rules\ReminderRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// «Qué automatizar» (dueño, 24/12/2026): contar qué hace de verdad, decirle qué le quita más tiempo y cómo dejaría de hacerlo.

beforeEach(function () {
    Schema::create('roles', function ($t) {
        $t->id();
        $t->string('description');
        $t->timestamps();
    });
    Schema::create('users', function ($t) {
        $t->id();
        $t->string('names');
        $t->string('surnames')->default('');
        $t->string('phone')->default('');
        $t->string('address')->default('');
        $t->string('email')->unique();
        $t->string('password');
        $t->unsignedBigInteger('role_id')->nullable();
        $t->timestamps();
    });
    Schema::create('settings', function ($t) {
        $t->id();
        $t->string('key')->unique();
        $t->text('value')->nullable();
        $t->timestamps();
    });
    Schema::create('recurring_expenses', function ($t) {
        $t->id();
        $t->boolean('is_active')->default(true);
        $t->timestamps();
    });
    foreach (['2026_10_29_300000_create_calendar_tables', '2026_11_10_100000_add_repeat_days_to_calendar_notes', '2026_11_06_100000_create_calendar_item_plans_table',
        '2026_12_24_150000_create_calendar_day_plans_table', '2026_12_25_100000_create_calendar_hours_tables', '2026_11_06_200000_create_calendar_timers_and_days_tables',
        '2026_12_25_110000_create_calendar_automation_tables'] as $m) {
        (require database_path("migrations/{$m}.php"))->up();
    }
    // Encendidas solo la tasa y la conciliación
    Setting::set('calendar', ['started_on' => '2026-10-01', 'rules' => array_map(fn ($k) => ['on' => in_array($k, ['rate', 'reconciliation'], true)], array_combine(array_keys(ReminderRules::RULES), array_keys(ReminderRules::RULES)))]);
    app()->instance(ReminderFacts::class, new class extends ReminderFacts {
        public function __construct()
        {
        }

        public function forRange(CarbonImmutable $from, CarbonImmutable $to): array
        {
            return ['rate_days' => []];
        }

        public function now(CarbonImmutable $now): array
        {
            return [];
        }

        public function expenses(CarbonImmutable $until): array
        {
            return [];
        }
    });
    $this->travelTo(CarbonImmutable::parse('2026-11-09 05:00:00')); // lunes
    Sanctum::actingAs(autoRol('Admin'));
});

function autoRol(string $name): User
{
    $role = Role::forceCreate(['description' => $name]);

    return User::forceCreate(['names' => $name, 'email' => strtolower($name) . '@test', 'password' => 'x', 'role_id' => $role->id]);
}

function autoNota($test, string $title, string $repeat = 'daily'): string
{
    return 'note:' . $test->postJson('/api/calendar/notes', ['title' => $title, 'date' => '2026-11-09', 'kind' => 'task', 'repeat' => $repeat, 'minutes' => 30])->assertCreated()->json('id');
}

/** $times días resueltos de una tarea, contando hacia atrás desde $last, y el primer día contado hace $days días. */
function autoHechas(string $key, int $times, int $days = 30, string $last = '2026-11-09'): void
{
    CalendarTaskDay::firstOrCreate(['item_key' => 'rule:store_down', 'date' => CarbonImmutable::parse('2026-11-09')->subDays($days - 1)->toDateString()]); // sin resolver: solo marca desde cuándo
    for ($i = 0; $i < $times; $i++) {
        $d = CarbonImmutable::parse($last)->subDays($i);
        CalendarTaskDay::create(['item_key' => $key, 'date' => $d->toDateString(), 'closed_at' => $d]);
    }
}

function autoIa(array $over = []): array
{
    return ['output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($over + ['conviene' => 'persona', 'por_que' => 'Porque sí.', 'ia' => 'I.', 'sistema' => 'S.', 'persona' => 'P.',
        'primero' => 'Primero.', 'cuidado' => 'Cuidado.', 'te_queda' => 'Nada.'])]]]], 'usage' => ['input_tokens' => 700, 'output_tokens' => 200]];
}

$abre = fn ($test) => $test->getJson('/api/calendar/today?fresh=1')->assertOk();
$ver = fn ($test) => $test->getJson('/api/calendar/automation')->assertOk()->json();
$cerradas = fn () => CalendarTaskDay::whereNotNull('closed_at')->orderBy('item_key')->pluck('item_key')->all();

describe('Contar lo que hace', function () use ($abre, $cerradas) {
    it('una vez por día aunque se abra muchas veces; hecha cuenta y deshacer la descuenta', function () use ($abre, $cerradas) {
        $abre($this);
        $abre($this);
        expect(CalendarTaskDay::pluck('item_key')->sort()->values()->all())->toBe(['rule:rate', 'rule:reconciliation'])->and($cerradas())->toBe([]);
        $body = ['item_key' => 'rule:rate', 'due_date' => '2026-11-09'];
        $this->postJson('/api/calendar/marks', $body + ['status' => 'done'])->assertOk();
        $abre($this);
        expect($cerradas())->toBe(['rule:rate']);
        $this->deleteJson('/api/calendar/marks', $body)->assertOk();
        $abre($this);
        expect($cerradas())->toBe([]);
    });

    it('descartada no cuenta', function () use ($abre, $cerradas) {
        $abre($this);
        $this->postJson('/api/calendar/marks', ['item_key' => 'rule:rate', 'due_date' => '2026-11-09', 'status' => 'dismissed'])->assertOk();
        $abre($this);
        expect($cerradas())->toBe([]);
    });

    it('una nota de una sola vez no se anota; la que se repite, sí', function () use ($abre) {
        $once = autoNota($this, 'Llamar al contador', 'none');
        $daily = autoNota($this, 'Hacer las guías');
        $abre($this);
        expect(CalendarTaskDay::where('item_key', $once)->exists())->toBeFalse()->and(CalendarTaskDay::where('item_key', $daily)->exists())->toBeTrue();
    });

    it('un aviso que se va solo cuenta como resuelto; un recordatorio apagado, no', function () {
        $now = CarbonImmutable::now();
        $item = fn (string $key) => ['item_key' => $key, 'status' => 'pending'];
        $rules = ['ai_failures' => ['on' => true], 'approvals' => ['on' => false]];
        app(TaskLog::class)->record([$item('rule:ai_failures'), $item('rule:approvals')], $rules, $now);
        app(TaskLog::class)->record([], $rules, $now);
        expect(CalendarTaskDay::whereNotNull('closed_at')->pluck('item_key')->all())->toBe(['rule:ai_failures']);
    });

    it('lo que va dentro de una línea se anota por separado, y manda lo que falta', function () {
        $i = fn (string $key, string $status, array $more = []) => ['item_key' => $key, 'status' => $status] + $more;
        expect(TaskLog::states([
            $i(DayGroups::DECISIONS, 'pending', ['children' => [$i('rule:approvals', 'pending'), $i('rule:meta_deliveries', 'dismissed')]]),
            $i('rule:meta_analysis', 'pending', ['own_done' => true, 'children' => [$i('rule:meta_bank', 'pending')]]),
            $i('rule:reconciliation', 'done'), $i('rule:reconciliation', 'overdue'),
        ]))->toBe(['rule:approvals' => 'open', 'rule:meta_deliveries' => 'dismissed', 'rule:meta_bank' => 'open', 'rule:meta_analysis' => 'done', 'rule:reconciliation' => 'open']);
    });

    it('si falta la tabla, «Tu día» abre igual', function () use ($abre) {
        Schema::drop('calendar_task_days');
        $abre($this);
    });
});

describe('Las horas', function () use ($ver) {
    it('con menos de 14 días no da ninguna', function () use ($ver) {
        autoHechas('rule:reconciliation', 10, 13);
        expect($ver($this))->toMatchArray(['ready' => false, 'days' => 13, 'recs' => [], 'time' => null, 'mine' => []]);
    });

    it('veces por minutos, lo que devuelve y lo que queda; primero lo que más devuelve', function () use ($ver) {
        autoHechas('rule:reconciliation', 26);
        autoHechas('rule:rate', 26);
        autoHechas('rule:meta_analysis', 20);
        $d = $ver($this);
        expect(array_column($d['recs'], 'id'))->toBe(['cat:conciliacion', 'cat:tasa'])
            ->and($d['recs'][0])->toMatchArray(['times' => 26, 'minutes' => 20, 'total' => 520, 'back' => 390, 'clock' => false, 'best' => 'ia'])
            ->and($d['recs'][1])->toMatchArray(['total' => 130, 'back' => null, 'best' => null])
            ->and($d['time'])->toBe(['total' => 950, 'free' => 390, 'previous' => null, 'estimated' => true])
            ->and($d['mine'])->toBe([['id' => null, 'title' => 'Analizar las campañas', 'total' => 300]]);
    });

    it('con 15 días lo lleva al mes; con el reloj usado 3 veces usa el reloj', function () use ($ver) {
        autoHechas('rule:reconciliation', 10, 15);
        foreach (['2026-11-05', '2026-11-06', '2026-11-07'] as $d) {
            CalendarTimer::create(['item_key' => 'rule:reconciliation', 'occurs_on' => $d, 'minutes' => 20, 'spent_seconds' => 1800, 'finished_at' => $d]);
        }
        expect($ver($this)['recs'][0])->toMatchArray(['times' => 20, 'minutes' => 30, 'clock' => true, 'total' => 600]);
    });

    it('el mes de antes sale solo cuando se contó entero', function () use ($ver) {
        autoHechas('rule:reconciliation', 10, 60);
        autoHechas('rule:reconciliation', 20, 60, '2026-10-10');
        expect($ver($this)['time'])->toMatchArray(['total' => 200, 'previous' => 400]);
    });

    it('cada recordatorio del catálogo existe y está en un solo grupo', function () {
        $all = array_merge(...array_column(Automation::CATALOG, 'rules'), ...array_column(Automation::MINE, 'rules'));
        expect(array_diff($all, array_keys(ReminderRules::RULES)))->toBe([])->and(count($all))->toBe(count(array_unique($all)));
    });
});

describe('Lo que contesta', function () use ($ver) {
    it('«Me interesa», «Esta la hago yo» y deshacer', function () use ($ver) {
        autoHechas('rule:reconciliation', 26);
        $say = fn (?string $a) => $this->postJson('/api/calendar/automation/answer', ['id' => 'cat:conciliacion', 'answer' => $a])->assertOk();
        $say('yes');
        $d = $ver($this);
        expect($d['recs'])->toBe([])->and($d['chosen'][0]['id'])->toBe('cat:conciliacion')->and($d['time']['free'])->toBe(390);
        $say('mine');
        $d = $ver($this);
        expect($d['chosen'])->toBe([])->and($d['time']['free'])->toBe(0)->and($d['mine'])->toBe([['id' => 'cat:conciliacion', 'title' => 'Conciliar los bancos', 'total' => 520]]);
        $say(null);
        expect($ver($this)['recs'])->toHaveCount(1);
    });

    it('«Todavía no» vuelve al mes', function () {
        $at = CarbonImmutable::parse('2026-11-09');
        expect(Automation::answerNow('later', $at, $at->addDays(29)))->toBe('later')->and(Automation::answerNow('later', $at, $at->addDays(30)))->toBeNull()
            ->and(Automation::answerNow('mine', $at, $at->addYear()))->toBe('mine');
    });

    it('algo que no está en la lista no se contesta', function () {
        $this->postJson('/api/calendar/automation/answer', ['id' => 'cat:otra', 'answer' => 'yes'])->assertStatus(422);
        $this->postJson('/api/calendar/automation/answer', ['id' => 'note:99', 'answer' => 'yes'])->assertStatus(422);
    });
});

describe('La IA', function () use ($ver) {
    beforeEach(fn () => config(['services.openai.key' => 'prueba']));
    $pide = fn ($test, string $text) => $test->postJson('/api/calendar/automation/ideas', ['text' => $text])->assertCreated()->json('id');

    it('le busca la manera a lo que anotó, sin teléfonos ni guardar nada, desde el primer día', function () use ($ver, $pide) {
        Http::fake(['api.openai.com/*' => Http::response(autoIa())]);
        $id = $pide($this, 'Llamar a Pedro al 0414-1234567');
        expect($ver($this)['waiting'][0]['id'])->toBe($id);
        $this->postJson('/api/calendar/automation/ideas/advise', ['id' => $id])->assertOk()->assertJsonPath('ok', true);
        $d = $ver($this);
        expect($d['waiting'])->toBe([])->and($d['recs'][0])->toMatchArray(['id' => $id, 'best' => 'persona', 'total' => null, 'source' => 'idea', 'you' => 'Nada.']);
        Http::assertSent(fn ($r) => $r['store'] === false && !str_contains(json_encode($r['input']), '1234567') && str_contains(json_encode($r['input']), 'Llamar a Pedro'));
        $this->postJson('/api/calendar/automation/ideas/advise', ['id' => $id])->assertOk();
        Http::assertSentCount(1); // ya la tenía: no se paga dos veces
        $this->deleteJson('/api/calendar/automation/ideas', ['id' => $id])->assertOk();
        expect($ver($this)['recs'])->toBe([]);
    });

    it('la tasa nunca sale con una manera ya elegida, diga lo que diga la IA', function () use ($ver, $pide) {
        Http::fake(['api.openai.com/*' => Http::response(autoIa(['conviene' => 'sistema']))]);
        $id = $pide($this, 'Revisar la tasa del BCV');
        $this->postJson('/api/calendar/automation/ideas/advise', ['id' => $id])->assertOk();
        expect($ver($this)['recs'][0]['best'])->toBeNull();
    });

    it('si falla o contesta mal, queda anotado y el lunes se intenta otra vez', function () use ($ver, $pide) {
        Http::fakeSequence('api.openai.com/*')->push(['error' => ['message' => 'saldo']], 429)->push(autoIa(['ia' => '']))->push(autoIa());
        $id = $pide($this, 'Hacer las guías');
        $this->postJson('/api/calendar/automation/ideas/advise', ['id' => $id])->assertOk()->assertJsonPath('ok', false);
        $this->postJson('/api/calendar/automation/ideas/advise', ['id' => $id])->assertOk()->assertJsonPath('ok', false);
        expect($ver($this)['waiting'])->toHaveCount(1);
        $this->artisan('calendar:automatizar')->expectsOutput('Escritas: 1. Sin respuesta: 0.')->assertSuccessful();
        expect($ver($this)['waiting'])->toBe([]);
    });

    it('en un servidor sin clave no llama a nadie y queda anotado', function () use ($pide) {
        config(['services.openai.key' => null]);
        Http::fake();
        $id = $pide($this, 'Hacer las guías');
        $this->postJson('/api/calendar/automation/ideas/advise', ['id' => $id])->assertOk()->assertJsonPath('ok', false);
        Http::assertNothingSent();
    });

    it('cada lunes lee una vez las notas que le quitan tiempo, y otra vez si les cambia el título', function () use ($ver) {
        Http::fake(['api.openai.com/*' => Http::response(autoIa())]);
        $key = autoNota($this, 'Hacer las guías');
        autoHechas($key, 20);
        expect($ver($this)['mine'])->toBe([['id' => null, 'title' => Automation::OTHERS, 'total' => 600]]);
        $this->artisan('calendar:automatizar');
        $this->artisan('calendar:automatizar');
        Http::assertSentCount(1);
        expect($ver($this)['recs'][0])->toMatchArray(['id' => $key, 'title' => 'Hacer las guías', 'total' => 600, 'back' => null, 'source' => 'note'])->and($ver($this)['mine'])->toBe([]);
        CalendarAutomation::where('key', $key)->update(['title' => 'Otro']);
        $this->artisan('calendar:automatizar');
        Http::assertSentCount(2);
    });

    it('vacío, muy largo o más de 10 al día: no', function () use ($pide) {
        $this->postJson('/api/calendar/automation/ideas', ['text' => '   '])->assertStatus(422);
        $this->postJson('/api/calendar/automation/ideas', ['text' => str_repeat('a', 101)])->assertStatus(422);
        for ($i = 0; $i < 10; $i++) {
            $pide($this, "Cosa {$i}");
        }
        $this->postJson('/api/calendar/automation/ideas', ['text' => 'Una más'])->assertStatus(422);
    });
});

it('solo el Admin', function (string $role) {
    Sanctum::actingAs(autoRol($role));
    $this->getJson('/api/calendar/automation')->assertForbidden();
    $this->postJson('/api/calendar/automation/ideas', ['text' => 'x'])->assertForbidden();
})->with(['Gerente', 'Vendedor', 'Master', 'Repartidor']);
