<?php

use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Calendar\BusyHours;
use App\Services\Calendar\Readers\ReminderFacts;
use App\Services\Calendar\Rules\ReminderRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// 02/01/2027, las horas ocupadas del dueño: su app personal le dice a «Tu día» a qué horas ya está ocupado, sin decir con qué. Es
// lunes 9/11/2026, 3:00 en Venezuela: las 7:00 en Portugal, la hora del dueño.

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
        '2026_12_24_150000_create_calendar_day_plans_table', '2026_12_25_100000_create_calendar_hours_tables', '2026_12_26_120000_create_calendar_advices_table',
        '2026_12_27_100000_create_calendar_interviews_table', '2026_11_06_200000_create_calendar_timers_and_days_tables'] as $file) {
        (require database_path("migrations/{$file}.php"))->up();
    }
    Setting::set('calendar', ['started_on' => '2026-11-01', 'timezone' => 'Europe/Lisbon', 'rules' => array_map(fn () => ['on' => false], ReminderRules::RULES)]);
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
    $this->travelTo(CarbonImmutable::parse('2026-11-09 03:00:00'));
    Sanctum::actingAs(ocupadoRol('Admin'));
});

function ocupadoRol(string $name): User
{
    return User::forceCreate(['names' => $name, 'email' => strtolower($name) . '@test', 'password' => 'x', 'role_id' => Role::forceCreate(['description' => $name])->id]);
}

function ocupadoNota($test, string $title, int $minutes, array $over = []): string
{
    return 'note:' . $test->postJson('/api/calendar/notes', $over + ['title' => $title, 'kind' => 'task', 'repeat' => 'none', 'minutes' => $minutes, 'date' => '2026-11-09'])->assertCreated()->json('id');
}

/** Su día: libre de 9:50 a 11:30 y de 14:30 a 17:45. */
function ocupadoDia(string $date = '2026-11-09'): array
{
    return array_map(fn ($h) => ['start' => "{$date}T{$h[0]}:00+00:00", 'end' => "{$date}T{$h[1]}:00+00:00"],
        [['05:30', '07:15'], ['07:15', '09:50'], ['11:30', '14:30'], ['17:45', '22:00']]);
}

function ocupadoEnviar($test, string $key, array $hours)
{
    return $test->putJson('/api/external/horario', ['hours' => $hours], ['X-HORARIO-KEY' => $key]);
}

/** Las horas de hoy: título => inicio. */
function ocupadoHoras($test): array
{
    return collect($test->getJson('/api/calendar/today?fresh=1')->assertOk()->json('items'))->pluck('start', 'title')->all();
}

describe('La conexión', function () {
    it('sin código, la puerta está cerrada', function () {
        ocupadoEnviar($this, '', ocupadoDia())->assertUnauthorized();
        ocupadoEnviar($this, 'horario_inventado', ocupadoDia())->assertUnauthorized();
        expect(Setting::get(BusyHours::SETTING))->toBeNull();
    });

    it('el código se ve una vez y guardado solo queda su huella; uno nuevo anula el de antes', function () {
        $first = $this->postJson('/api/calendar/busy')->assertOk()->json('key');
        expect(json_encode(Setting::get(BusyHours::SETTING)))->not->toContain($first)
            ->and($this->getJson('/api/calendar/busy')->json())->toBe(['linked' => true, 'seen_at' => null, 'sending' => false]);
        $second = $this->postJson('/api/calendar/busy')->json('key');
        ocupadoEnviar($this, $first, [])->assertUnauthorized();
        ocupadoEnviar($this, $second, ocupadoDia())->assertOk()->assertExactJson(['saved' => 3]);
        expect($this->getJson('/api/calendar/busy')->json('sending'))->toBeTrue();
    });

    it('solo el Admin la crea, la ve o la quita', function () {
        Sanctum::actingAs(ocupadoRol('Vendedor'));
        $this->getJson('/api/calendar/busy')->assertForbidden();
        $this->postJson('/api/calendar/busy')->assertForbidden();
        $this->deleteJson('/api/calendar/busy')->assertForbidden();
    });

    it('no acepta horas mal escritas, y guarda solo de qué hora a qué hora', function () {
        $key = $this->postJson('/api/calendar/busy')->json('key');
        ocupadoEnviar($this, $key, [['start' => 'ayer', 'end' => 'hoy']])->assertStatus(422);
        $this->putJson('/api/external/horario', [], ['X-HORARIO-KEY' => $key])->assertStatus(422);
        ocupadoEnviar($this, $key, [['start' => '2026-11-09T10:00:00+00:00', 'end' => '2026-11-09T11:00:00+00:00', 'title' => 'secreto']])->assertOk();
        expect(json_encode(Setting::get(BusyHours::SETTING)))->not->toContain('secreto');
        // Al revés, o de hace meses: no se guardan
        ocupadoEnviar($this, $key, [['start' => '2026-11-09T11:00:00+00:00', 'end' => '2026-11-09T10:00:00+00:00'], ['start' => '2026-01-01T10:00:00+00:00', 'end' => '2026-01-01T11:00:00+00:00']])
            ->assertExactJson(['saved' => 0]);
    });
});

describe('«Tu día» reparte en las horas libres', function () {
    it('«Acomodar mi día» no pone nada en lo ocupado, y dice lo que no cabe', function () {
        ocupadoNota($this, 'Uno', 60);
        ocupadoNota($this, 'Dos', 60);
        ocupadoNota($this, 'Larga', 240);
        ocupadoEnviar($this, $this->postJson('/api/calendar/busy')->json('key'), ocupadoDia());

        expect($this->getJson('/api/calendar/today?fresh=1')->json('taken'))->toBe([[420, 590], [690, 870], [1065, 1140]]);
        $said = $this->postJson('/api/calendar/hours/arrange', ['date' => '2026-11-09'])->assertOk()->json('message');
        $hours = ocupadoHoras($this);
        expect($said)->toBe('Acomodado. 1 no cabe en tus horas libres: quedó sin hora.')
            ->and($hours['Larga'])->toBeNull()
            ->and(collect([$hours['Uno'], $hours['Dos']])->sort()->values()->all())->toBe([600, 870]);
    });

    it('la hora que él puso a mano se respeta, también en lo ocupado; lo que se corre busca sitio libre', function () {
        $a = ocupadoNota($this, 'Uno', 60, ['time' => '12:00']);
        ocupadoNota($this, 'Dos', 60, ['time' => '10:00']);
        $c = ocupadoNota($this, 'Tres', 30);
        ocupadoEnviar($this, $this->postJson('/api/calendar/busy')->json('key'), ocupadoDia());
        $this->postJson('/api/calendar/hours/arrange', ['date' => '2026-11-09'])->assertOk();
        expect(ocupadoHoras($this))->toMatchArray(['Uno' => 720, 'Dos' => 600, 'Tres' => 660]);

        // «Tres» pasa a las 10:00 sin juntarse: «Dos» ya no cabe antes de las 11:30 y va a las 14:30
        $this->putJson('/api/calendar/hours', ['item_key' => $c, 'due_date' => '2026-11-09', 'date' => '2026-11-09', 'scope' => 'day', 'start' => 600, 'minutes' => 60, 'join' => false])->assertOk();
        expect(ocupadoHoras($this))->toMatchArray(['Tres' => 600, 'Dos' => 870, 'Uno' => 720]);
    });

    it('«Acomodar mi semana» usa las horas de cada día', function () {
        ocupadoNota($this, 'Martes', 60, ['date' => '2026-11-10']);
        ocupadoNota($this, 'Miércoles', 60, ['date' => '2026-11-11']);
        ocupadoEnviar($this, $this->postJson('/api/calendar/busy')->json('key'), ocupadoDia('2026-11-10'));
        $this->postJson('/api/calendar/hours/arrange', ['date' => '2026-11-09', 'to' => '2026-11-14'])->assertOk();
        $week = $this->getJson('/api/calendar?from=2026-11-09&to=2026-11-14')->assertOk();
        expect($week->json('days.2026-11-10.0.start'))->toBe(600)->and($week->json('days.2026-11-11.0.start'))->toBe(420)
            ->and(array_keys($week->json('taken')))->toBe(['2026-11-10']);
    });

    it('«Tu asistente» cuenta solo el tiempo libre', function () {
        ocupadoNota($this, 'Uno', 240);
        ocupadoNota($this, 'Dos', 120);
        expect($this->getJson('/api/calendar/today?fresh=1')->json('advice.full'))->toBeNull();
        ocupadoEnviar($this, $this->postJson('/api/calendar/busy')->json('key'), ocupadoDia());
        expect($this->getJson('/api/calendar/today?fresh=1')->json('advice.full'))->toBe(['work' => 360, 'left' => 295]);
    });

    it('en verano y en otra zona, las horas siguen siendo las suyas', function () {
        $this->travelTo(CarbonImmutable::parse('2027-07-05 03:00:00'));
        ocupadoEnviar($this, $this->postJson('/api/calendar/busy')->json('key'), [['start' => '2027-07-05T08:00:00+01:00', 'end' => '2027-07-05T09:00:00+01:00']])->assertOk();
        expect(app(BusyHours::class)->on('2027-07-05'))->toBe([[480, 540]]);
        $this->putJson('/api/calendar/timezone', ['timezone' => 'Europe/Madrid'])->assertOk();
        expect(app(BusyHours::class)->on('2027-07-05'))->toBe([[540, 600]]);
    });
});

describe('Desconectar', function () {
    it('desde Nuviora: se borra todo, el código deja de valer y «Tu día» reparte como siempre', function () {
        ocupadoNota($this, 'Uno', 60);
        $key = $this->postJson('/api/calendar/busy')->json('key');
        ocupadoEnviar($this, $key, ocupadoDia())->assertOk();
        $this->deleteJson('/api/calendar/busy')->assertOk()->assertJson(['linked' => false, 'sending' => false]);
        ocupadoEnviar($this, $key, ocupadoDia())->assertUnauthorized();
        $this->postJson('/api/calendar/hours/arrange', ['date' => '2026-11-09'])->assertOk();
        expect(Setting::get(BusyHours::SETTING))->toBeNull()->and(ocupadoHoras($this)['Uno'])->toBe(420)
            ->and($this->getJson('/api/calendar/today?fresh=1')->json('taken'))->toBe([]);
    });

    it('desde su app: una lista vacía libera las horas y se puede volver a encender con el mismo código', function () {
        $key = $this->postJson('/api/calendar/busy')->json('key');
        ocupadoEnviar($this, $key, ocupadoDia())->assertOk();
        ocupadoEnviar($this, $key, [])->assertOk();
        expect(app(BusyHours::class)->on('2026-11-09'))->toBe([])->and($this->getJson('/api/calendar/busy')->json('linked'))->toBeTrue();
        ocupadoEnviar($this, $key, ocupadoDia())->assertOk();
        expect(app(BusyHours::class)->on('2026-11-09'))->toHaveCount(3);
    });
});
