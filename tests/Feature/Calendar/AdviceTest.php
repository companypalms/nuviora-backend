<?php

use App\Models\CalendarAdvice;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Ai\AiHealth;
use App\Services\Calendar\AdviceWriter;
use App\Services\Calendar\Readers\ReminderFacts;
use App\Services\Calendar\Rules\Advice;
use App\Services\Calendar\Rules\ReminderRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// 24/12/2026 «Tu asistente»: los consejos en «Tu día», la IA que escribe una vez al día y pasar varias notas de una vez. Es lunes
// 9/11/2026, 5:00 en Venezuela: las 9:00 en Portugal, la hora del dueño.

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
    (require database_path('migrations/2026_10_29_300000_create_calendar_tables.php'))->up();
    (require database_path('migrations/2026_11_10_100000_add_repeat_days_to_calendar_notes.php'))->up();
    (require database_path('migrations/2026_11_06_100000_create_calendar_item_plans_table.php'))->up();
    (require database_path('migrations/2026_12_24_150000_create_calendar_day_plans_table.php'))->up();
    (require database_path('migrations/2026_12_25_100000_create_calendar_hours_tables.php'))->up();
    (require database_path('migrations/2026_12_26_120000_create_calendar_advices_table.php'))->up();
    (require database_path('migrations/2026_11_06_200000_create_calendar_timers_and_days_tables.php'))->up();

    // Los recordatorios del sistema apagados: aquí solo cuentan las notas y lo que se guarda
    Setting::set('calendar', ['started_on' => '2026-11-01', 'rules' => array_map(fn () => ['on' => false], ReminderRules::RULES)]);
    app()->instance(ReminderFacts::class, new class extends ReminderFacts {
        public function __construct()
        {
        }

        public function forRange(CarbonImmutable $from, CarbonImmutable $to): array
        {
            return [];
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
    $this->travelTo(CarbonImmutable::parse('2026-11-09 05:00:00'));
    Sanctum::actingAs(consejosRol('Admin'));
    config(['services.openai.key' => 'clave-de-prueba']);
    $this->putJson('/api/calendar/timezone', ['timezone' => 'Europe/Lisbon'])->assertOk();
});


function consejosRol(string $name): User
{
    $role = Role::forceCreate(['description' => $name]);

    return User::forceCreate(['names' => $name, 'email' => strtolower($name) . '@test', 'password' => 'x', 'role_id' => $role->id]);
}

/** Una nota de un solo día. */
function consejosNota($test, string $title, array $over = []): string
{
    return 'note:' . $test->postJson('/api/calendar/notes', $over + ['title' => $title, 'date' => '2026-11-09', 'kind' => 'task', 'repeat' => 'none', 'minutes' => 15])->assertCreated()->json('id');
}

function consejos($test): ?array
{
    return $test->getJson('/api/calendar/today?fresh=1')->assertOk()->json('advice');
}

function consejosIa(string $frase = 'Ve con calma: lo que ya venció va primero.', string $porQue = 'Alguien lo está esperando.'): array
{
    return ['output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode(['frase' => $frase, 'por_que' => $porQue])]]]],
        'usage' => ['input_tokens' => 900, 'output_tokens' => 300]];
}

describe('Los consejos, sin la IA', function () {
    it('salen con la IA apagada (como nace) y no se llama a nadie', function () {
        Http::fake();
        consejosNota($this, 'Ordenar las fotos', ['priority' => 'baja']);
        consejosNota($this, 'Mejorar el formulario', ['minutes' => 90]);
        $late = consejosNota($this, 'Alquiler', ['kind' => 'payment', 'date' => '2026-11-05']);
        $a = consejos($this);

        expect($a['first'])->toBe(['id' => "{$late}|2026-11-05", 'title' => 'Alquiler', 'reason' => 'Era del jueves 5/11 y es dinero que alguien espera.'])
            ->and($a['calm']['title'])->toBe('Mejorar el formulario')->and($a['calm']['start'])->toBe(555)
            ->and(array_column($a['wait']['items'], 'title'))->toBe(['Ordenar las fotos'])->and($a['wait']['to'])->toBe('2026-11-10')->and($a['wait']['label'])->toBe('a mañana')
            ->and(Advice::MINDS['day'])->toContain($a['mind'])->and($a['ai'])->toBeFalse()->and($a['ask'])->toBeFalse()->and($a['written'])->toBeFalse();
        $this->postJson('/api/calendar/advice')->assertOk()->assertJsonPath('written', false);
        Http::assertNothingSent();
    });

    it('un sábado, lo que puede esperar pasa al lunes; un domingo dice que descanse', function () {
        $this->travelTo(CarbonImmutable::parse('2026-11-14 05:00:00'));
        consejosNota($this, 'Primera', ['date' => '2026-11-14', 'priority' => 'alta']);
        consejosNota($this, 'Ordenar', ['date' => '2026-11-14', 'priority' => 'baja']);
        expect(consejos($this)['wait'])->toMatchArray(['to' => '2026-11-16', 'label' => 'al lunes']);

        $this->travelTo(CarbonImmutable::parse('2026-11-15 05:00:00'));
        $a = consejos($this);
        expect($a['off'])->toBeTrue()->and($a['first'])->toBeNull()->and(Advice::MINDS['off'])->toContain($a['mind']);
    });

    it('si los consejos fallan o su tabla no existe, «Tu día» sale igual', function () {
        consejosNota($this, 'Algo');
        $this->putJson('/api/calendar/advice-ai', ['on' => true])->assertOk();
        Schema::drop('calendar_advices');
        $a = consejos($this);
        expect($a['first']['title'])->toBe('Algo')->and($a['written'])->toBeFalse();
        $this->postJson('/api/calendar/advice')->assertOk()->assertJsonPath('written', false);
    });

    it('la hora que propone cabe de verdad: ponerla no corre nada ni se junta', function () {
        consejosNota($this, 'Primera', ['priority' => 'alta', 'time' => '09:15']);
        $k = consejosNota($this, 'Larga', ['minutes' => 60]);
        $start = consejos($this)['calm']['start'];
        expect($start)->toBe(570);
        $this->putJson('/api/calendar/hours', ['item_key' => $k, 'due_date' => '2026-11-09', 'date' => '2026-11-09', 'scope' => 'day', 'start' => $start])
            ->assertOk()->assertJsonPath('message', 'A las 9:30.');
        expect(consejos($this)['calm'])->toBeNull();
    });
});

describe('La IA', function () {
    beforeEach(fn () => $this->putJson('/api/calendar/advice-ai', ['on' => true])->assertOk());

    it('escribe una sola vez al día, y su porqué vale solo para la que era lo primero', function () {
        Http::fake(['api.openai.com/*' => Http::response(consejosIa())]);
        $a = consejosNota($this, 'Contestar', ['priority' => 'alta']);
        consejosNota($this, 'Otra');
        expect(consejos($this)['ask'])->toBeTrue();
        $this->postJson('/api/calendar/advice')->assertOk()->assertJsonPath('written', true);
        $this->postJson('/api/calendar/advice')->assertOk()->assertJsonPath('written', true);
        Http::assertSentCount(1);

        $r = consejos($this);
        expect($r['mind'])->toBe('Ve con calma: lo que ya venció va primero.')->and($r['first']['reason'])->toBe('Alguien lo está esperando.')->and($r['ask'])->toBeFalse()->and($r['written'])->toBeTrue();
        expect(CalendarAdvice::sole()->only(['tries', 'tokens_in', 'tokens_out', 'model']))->toBe(['tries' => 1, 'tokens_in' => 900, 'tokens_out' => 300, 'model' => 'gpt-6-luna']);

        $this->postJson('/api/calendar/marks', ['item_key' => $a, 'due_date' => '2026-11-09', 'status' => 'done'])->assertOk();
        $r = consejos($this);
        expect($r['first']['title'])->toBe('Otra')->and($r['first']['reason'])->not->toBe('Alguien lo está esperando.')->and($r['mind'])->toBe('Ve con calma: lo que ya venció va primero.');

        $this->putJson('/api/calendar/advice-ai', ['on' => false])->assertOk();
        expect(Advice::MINDS['day'])->toContain(consejos($this)['mind']);
        $this->travelTo(CarbonImmutable::parse('2026-11-10 05:00:00'));
        $this->putJson('/api/calendar/advice-ai', ['on' => true])->assertOk();
        expect(consejos($this)['ask'])->toBeTrue();
    });

    it('recibe títulos, prioridad, minutos y la frase; sin detalles, montos, teléfonos ni correos, y no se guarda', function () {
        Http::fake(['api.openai.com/*' => Http::response(consejosIa())]);
        consejosNota($this, 'Llamar a Pedro 0414-1234567 por $350,50 y pedro@correo.com', ['details' => 'SECRETO', 'priority' => 'alta']);
        $this->postJson('/api/calendar/advice')->assertOk();
        Http::assertSent(function ($r) {
            $sent = json_encode($r->data(), JSON_UNESCAPED_UNICODE);

            return $r['store'] === false && $r['max_output_tokens'] === 2000 && $r['text']['format']['name'] === AdviceWriter::FORMAT && str_contains($sent, '[LO PRIMERO] Llamar a Pedro')
                && str_contains($sent, 'prioridad alta · 15 min') && str_contains($sent, 'mejores sistemas')
                && !str_contains($sent, '1234567') && !str_contains($sent, '350') && !str_contains($sent, 'pedro@') && !str_contains($sent, 'SECRETO');
        });
        expect(AiHealth::AREAS[AdviceWriter::FORMAT])->toBe('los consejos de tu día');
    });

    it('si falla o contesta mal sale la frase fija, y se intenta como mucho tres veces, cada media hora', function () {
        Http::fakeSequence('api.openai.com/*')->push(['error' => ['message' => 'saldo']], 429)->push(consejosIa('Hoy ganaste 9999 dólares.'))->push(consejosIa(''))->whenEmpty(Http::response(consejosIa()));
        consejosNota($this, 'Algo');
        foreach (['05:00', '05:31', '06:02'] as $at) {
            $this->travelTo(CarbonImmutable::parse("2026-11-09 {$at}:00"));
            expect(consejos($this)['ask'])->toBeTrue();
            $this->postJson('/api/calendar/advice')->assertOk()->assertJsonPath('written', false);
            expect(consejos($this)['ask'])->toBeFalse();
        }
        $this->travelTo(CarbonImmutable::parse('2026-11-09 09:00:00'));
        $a = consejos($this);
        expect($a['ask'])->toBeFalse()->and(Advice::MINDS['day'])->toContain($a['mind']);
        $this->postJson('/api/calendar/advice')->assertOk()->assertJsonPath('written', false);
        Http::assertSentCount(3);
    });

    it('un porqué con un número inventado no se muestra, pero la frase sí', function () {
        Http::fake(['api.openai.com/*' => Http::response(consejosIa('Ve con calma.', 'Le debes 80 a alguien.'))]);
        consejosNota($this, 'Algo');
        $this->postJson('/api/calendar/advice')->assertJsonPath('written', true);
        $a = consejos($this);
        expect($a['mind'])->toBe('Ve con calma.')->and($a['first']['reason'])->not->toContain('80');
    });

    it('sin nada por hacer o un domingo, no se le pide', function () {
        Http::fake();
        expect(consejos($this)['ask'])->toBeFalse();
        $this->travelTo(CarbonImmutable::parse('2026-11-15 05:00:00'));
        consejosNota($this, 'Vieja', ['date' => '2026-11-13']);
        expect(consejos($this)['ask'])->toBeFalse();
        $this->postJson('/api/calendar/advice')->assertJsonPath('written', false);
        Http::assertNothingSent();
    });

    it('en un servidor sin clave no se puede encender, y si se quita después no se llama', function () {
        Http::fake();
        consejosNota($this, 'Algo');
        config(['services.openai.key' => null]);
        expect(consejos($this)['ask'])->toBeFalse();
        $this->postJson('/api/calendar/advice')->assertJsonPath('written', false);
        $this->putJson('/api/calendar/advice-ai', ['on' => true])->assertStatus(422);
        $this->putJson('/api/calendar/advice-ai', ['on' => false])->assertOk();
        Http::assertNothingSent();
    });
});

describe('Pasar varias notas de una vez', function () {
    it('todas al mismo día, y un solo «Deshacer» las devuelve', function () {
        $items = array_map(fn ($t) => ['item_key' => consejosNota($this, $t, ['priority' => 'baja']), 'due_date' => '2026-11-09'], ['AA', 'BB']);
        $titles = fn (string $d) => array_column($this->getJson("/api/calendar?from={$d}&to={$d}")->json("days.{$d}"), 'title');
        $r = $this->putJson('/api/calendar/days', ['items' => $items, 'to' => '2026-11-10'])->assertOk()->assertJsonPath('message', 'Pasé 2 notas al martes 10/11.');
        expect($titles('2026-11-09'))->toBe([])->and($titles('2026-11-10'))->toBe(['AA', 'BB']);
        $this->postJson('/api/calendar/hours/undo', ['undo' => $r->json('undo')])->assertOk();
        expect($titles('2026-11-09'))->toBe(['AA', 'BB'])->and($titles('2026-11-10'))->toBe([]);
    });

    it('si una no se puede, no pasa ninguna', function () {
        $a = consejosNota($this, 'AA');
        $this->putJson('/api/calendar/days', ['items' => [['item_key' => $a, 'due_date' => '2026-11-09'], ['item_key' => 'rule:rate', 'due_date' => '2026-11-09']], 'to' => '2026-11-10'])->assertStatus(422);
        expect(consejos($this)['first']['title'])->toBe('AA');
    });
});

it('solo el Admin', function (string $role) {
    Sanctum::actingAs(consejosRol($role));
    $this->postJson('/api/calendar/advice')->assertForbidden();
    $this->putJson('/api/calendar/advice-ai', ['on' => true])->assertForbidden();
    $this->putJson('/api/calendar/days', ['items' => [], 'to' => '2026-11-10'])->assertForbidden();
})->with(['Gerente', 'Vendedor', 'Repartidor', 'Master', // la agencia pasa antes por su candado del chat, que pide otras tablas
     'Operador logístico', 'Editor líder']);
