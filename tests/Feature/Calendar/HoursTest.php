<?php

use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Calendar\Readers\ReminderFacts;
use App\Services\Calendar\Rules\ReminderRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// 24/12/2026 «Tu día» por horas: la hora de cada cosa solo hoy, todos los lunes o siempre; los bloques; acomodar; pasar de día y
// deshacer. Es lunes 9/11/2026, 5:00 en Venezuela: las 9:00 en Portugal, la hora del dueño.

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
    Sanctum::actingAs(horasRol('Admin'));
    $this->putJson('/api/calendar/timezone', ['timezone' => 'Europe/Lisbon'])->assertOk();
});


function horasRol(string $name): User
{
    $role = Role::forceCreate(['description' => $name]);

    return User::forceCreate(['names' => $name, 'email' => strtolower($name) . '@test', 'password' => 'x', 'role_id' => $role->id]);
}

/** Una nota; por defecto, de lunes a sábado. */
function horasNota($test, string $title, array $over = []): string
{
    return 'note:' . $test->postJson('/api/calendar/notes', $over + ['title' => $title, 'date' => '2026-11-09', 'kind' => 'task', 'repeat' => 'daily', 'minutes' => 30])
        ->assertCreated()->json('id');
}

function horasPon($test, string $key, array $over): \Illuminate\Testing\TestResponse
{
    return $test->putJson('/api/calendar/hours', $over + ['item_key' => $key, 'due_date' => $over['date'] ?? '2026-11-09', 'date' => '2026-11-09', 'scope' => 'day']);
}

/** Las horas de un día: título => "10:00" (null: sin hora). */
function horasDe($test, string $date = '2026-11-09'): array
{
    $items = $date === '2026-11-09' ? array_merge(($t = $test->getJson('/api/calendar/today?fresh=1')->assertOk()->json())['overdue'], $t['items'])
        : $test->getJson("/api/calendar?from={$date}&to={$date}")->assertOk()->json("days.{$date}");

    return collect($items)->mapWithKeys(fn ($i) => [$i['title'] => $i['start'] === null ? null : \App\Services\Calendar\Rules\DayHours::label($i['start'])])->sortKeys()->all();
}

describe('El alcance de una hora', function () {
    it('solo hoy: los demás días quedan igual, y se deshace', function () {
        $a = horasNota($this, 'AA');
        $r = horasPon($this, $a, ['start' => 600])->assertOk()->assertJsonPath('message', 'A las 10:00, solo hoy.');

        expect(horasDe($this))->toBe(['AA' => '10:00'])->and(horasDe($this, '2026-11-10'))->toBe(['AA' => null]);
        $this->postJson('/api/calendar/hours/undo', ['undo' => $r->json('undo')])->assertOk();
        expect(horasDe($this))->toBe(['AA' => null]);
        $this->postJson('/api/calendar/hours/undo', ['undo' => $r->json('undo')])->assertStatus(422);
    });

    it('todos los lunes: solo los lunes; siempre: todos, y gana sobre lo de antes', function () {
        $a = horasNota($this, 'AA');
        horasPon($this, $a, ['start' => 600, 'scope' => 'weekday'])->assertOk()->assertJsonPath('message', 'A las 10:00, todos los lunes.');
        expect(horasDe($this))->toBe(['AA' => '10:00'])->and(horasDe($this, '2026-11-10'))->toBe(['AA' => null])->and(horasDe($this, '2026-11-16'))->toBe(['AA' => '10:00']);

        horasPon($this, $a, ['start' => 900, 'scope' => 'always'])->assertOk()->assertJsonPath('message', 'A las 15:00, siempre.');
        expect(horasDe($this))->toBe(['AA' => '15:00'])->and(horasDe($this, '2026-11-10'))->toBe(['AA' => '15:00'])->and(horasDe($this, '2026-11-16'))->toBe(['AA' => '15:00'])
            // la hora de siempre de una nota es la que se ve al editarla
            ->and(substr(DB::table('calendar_notes')->value('time'), 0, 5))->toBe('15:00');
    });

    it('sin hora solo hoy, aunque tenga una de siempre', function () {
        $a = horasNota($this, 'AA', ['time' => '10:00']);
        expect(horasDe($this))->toBe(['AA' => '10:00']);
        horasPon($this, $a, ['start' => null])->assertOk()->assertJsonPath('message', 'Sin hora, solo hoy.');
        expect(horasDe($this))->toBe(['AA' => null])->and(horasDe($this, '2026-11-10'))->toBe(['AA' => '10:00']);
    });

    it('un recordatorio del sistema también tiene su hora de siempre, y la conciliación no va antes de las 10:00', function () {
        Setting::set('calendar', ['timezone' => 'Europe/Lisbon', 'started_on' => '2026-11-01',
            'rules' => array_replace(array_map(fn () => ['on' => false], ReminderRules::RULES), ['reconciliation' => ['on' => true]])]);
        horasPon($this, 'rule:reconciliation', ['start' => 540, 'scope' => 'always'])->assertOk()->assertJsonPath('message', 'A las 10:00, siempre. Está lista desde esa hora.');

        $today = $this->getJson('/api/calendar/today?fresh=1')->json();
        expect($today['items'][0]['start'])->toBe(600)->and($today['items'][0]['earliest'])->toBe(600)->and($today['items'][0]['hour_scope'])->toBe('always')
            ->and(collect($today['agent'])->firstWhere('start', 600)['title'])->toBe('Hace la conciliación cuando entras al banco');
    });

    it('los minutos, la prioridad y la alarma valen solo hoy, todos los lunes o siempre', function () {
        $a = horasNota($this, 'AA', ['time' => '10:00']);
        $b = horasNota($this, 'BB', ['time' => '10:30']);
        horasPon($this, $a, ['minutes' => 60, 'scope' => 'day'])->assertOk()->assertJsonPath('message', '1 h, solo hoy. Corrí «BB».');
        horasPon($this, $b, ['priority' => 'alta', 'scope' => 'weekday'])->assertOk()->assertJsonPath('message', 'Alta, todos los lunes.');
        horasPon($this, $b, ['alarm' => 'none', 'scope' => 'always'])->assertOk()->assertJsonPath('message', 'Alarma guardada, siempre.');

        $of = fn (string $d, string $k) => collect($this->getJson("/api/calendar?from={$d}&to={$d}")->json("days.{$d}"))->firstWhere('item_key', $k);
        expect(horasDe($this))->toBe(['AA' => '10:00', 'BB' => '11:00'])->and($of('2026-11-09', $a)['minutes'])->toBe(60)->and($of('2026-11-10', $a)['minutes'])->toBe(30)
            ->and($of('2026-11-16', $b)['priority'])->toBe('alta')->and($of('2026-11-10', $b)['priority'])->toBe('normal')
            ->and($of('2026-11-10', $b)['alarm'])->toBe('none');

        // La prioridad de siempre gana sobre la de los lunes; la de hoy, sobre las dos
        horasPon($this, $b, ['priority' => 'baja', 'scope' => 'always'])->assertOk();
        expect($of('2026-11-16', $b)['priority'])->toBe('baja');
        horasPon($this, $b, ['priority' => 'urgente', 'scope' => 'day'])->assertOk();
        expect($of('2026-11-09', $b)['day_priority'])->toBe('urgente')->and($of('2026-11-16', $b)['day_priority'])->toBeNull();
    });

    it('avisa en palabras simples y no toca un día que pasó ni algo hecho', function () {
        $a = horasNota($this, 'AA');
        horasPon($this, $a, ['start' => 300])->assertStatus(422)->assertJsonPath('errors.start.0', 'Elige una hora entre las 7:00 y las 19:00.');
        horasPon($this, $a, ['start' => 600, 'date' => '2026-11-07'])->assertStatus(422)->assertJsonPath('errors.date.0', 'Ese día ya pasó.');
        horasPon($this, $a, [])->assertStatus(422);
        $this->postJson('/api/calendar/marks', ['item_key' => $a, 'due_date' => '2026-11-09', 'status' => 'done'])->assertOk();
        horasPon($this, $a, ['start' => 600])->assertStatus(422)->assertJsonPath('errors.item_key.0', 'Esa ya está hecha. Si quieres moverla, primero toca «Deshacer».');
    });
});

describe('Bloques', function () {
    it('dos juntas en una hora; con «una u otra», al hacer una la otra queda libre, y deshacer la devuelve', function () {
        [$a, $b] = [horasNota($this, 'AA', ['time' => '15:00']), horasNota($this, 'BB', ['minutes' => 45])];
        horasPon($this, $b, ['start' => 915, 'scope' => 'always'])->assertOk()->assertJsonPath('message', 'Junto con «AA», a las 15:00, siempre.');
        expect(horasDe($this))->toBe(['AA' => '15:00', 'BB' => '15:00']);
        $this->putJson('/api/calendar/blocks', ['item_keys' => [$b, $a], 'either' => true])->assertOk();

        $this->postJson('/api/calendar/marks', ['item_key' => $a, 'due_date' => '2026-11-09', 'status' => 'done'])->assertOk();
        $today = $this->getJson('/api/calendar/today?fresh=1')->json();
        $free = collect($today['items'])->firstWhere('item_key', $b);
        expect($free['start'])->toBeNull()->and($free['freed_by'])->toBe('AA')->and($today['choices'])->toBe(["{$a},{$b}"]);

        $this->deleteJson('/api/calendar/marks', ['item_key' => $a, 'due_date' => '2026-11-09'])->assertOk();
        expect(horasDe($this))->toBe(['AA' => '15:00', 'BB' => '15:00']);
        $this->putJson('/api/calendar/blocks', ['item_keys' => [$a, $b], 'either' => false])->assertOk();
        expect(DB::table('calendar_blocks')->count())->toBe(0);
    });

    it('separar una: con otra hora sale del bloque de tres', function () {
        [$a, $b, $c] = [horasNota($this, 'AA', ['time' => '15:00']), horasNota($this, 'BB', ['time' => '15:00']), horasNota($this, 'CC', ['time' => '15:00'])];
        horasPon($this, $b, ['start' => 960])->assertOk();
        expect(horasDe($this))->toBe(['AA' => '15:00', 'BB' => '16:00', 'CC' => '15:00']);
    });

    it('la alarma corre el bloque entero 15 minutos, y lo que sigue también', function () {
        [$a, $b, $c] = [horasNota($this, 'AA', ['time' => '09:00']), horasNota($this, 'BB', ['time' => '09:00']), horasNota($this, 'CC', ['time' => '09:30'])];
        horasPon($this, $a, ['start' => 555, 'whole' => true, 'join' => false])->assertOk();
        expect(horasDe($this))->toBe(['AA' => '9:15', 'BB' => '9:15', 'CC' => '9:45'])
            ->and(horasDe($this, '2026-11-10'))->toBe(['AA' => '9:00', 'BB' => '9:00', 'CC' => '9:30']);
    });

    it('«15 min más» también cuenta en el reloj que ya corre', function () {
        $a = horasNota($this, 'AA', ['time' => '09:00']);
        $this->postJson('/api/calendar/timer/start', ['item_key' => $a, 'due_date' => '2026-11-09'])->assertOk();
        horasPon($this, $a, ['minutes' => 45])->assertOk();
        expect($this->getJson('/api/calendar/today?fresh=1')->json("timers.{$a}|2026-11-09.extra_minutes"))->toBe(15);
    });
});

describe('Acomodar, quitar y pasar de día', function () {
    it('acomoda desde la hora en que empieza, en orden de prioridad, y se deshace', function () {
        horasNota($this, 'Normal');
        horasNota($this, 'Alta', ['priority' => 'alta', 'minutes' => 60]);
        horasNota($this, 'Fija', ['time' => '12:00', 'minutes' => 60]);
        $this->putJson('/api/calendar/day-start', ['start' => 660])->assertOk()->assertJsonPath('message', 'Tu día empieza a las 11:00.');
        $r = $this->postJson('/api/calendar/hours/arrange', ['date' => '2026-11-09'])->assertOk()->assertJsonPath('message', 'Listo: llené los huecos y respeté las horas que ya pusiste.');
        expect(horasDe($this))->toBe(['Alta' => '11:00', 'Fija' => '12:00', 'Normal' => '13:00']);
        $this->postJson('/api/calendar/hours/undo', ['undo' => $r->json('undo')])->assertOk();
        expect(horasDe($this)['Alta'])->toBeNull();
        $this->putJson('/api/calendar/day-start', ['start' => 300])->assertStatus(422);
    });

    it('hoy no acomoda en una hora que ya pasó', function () {
        horasNota($this, 'AA');
        $this->travelTo(CarbonImmutable::parse('2026-11-09 08:40:00'));
        $this->postJson('/api/calendar/hours/arrange', ['date' => '2026-11-09'])->assertOk();
        expect(horasDe($this))->toBe(['AA' => '12:45']);
    });

    it('dice cuántas no caben', function () {
        foreach (['AA', 'BB', 'CC'] as $t) {
            horasNota($this, $t, ['minutes' => 240]);
        }
        $this->travelTo(CarbonImmutable::parse('2026-11-09 10:00:00'));
        $this->postJson('/api/calendar/hours/arrange', ['date' => '2026-11-09'])->assertOk()->assertJsonPath('message', 'Acomodado. 2 no caben antes de las 19:00: quedaron sin hora.');
    });

    it('quitar las horas es solo por ese día', function () {
        horasNota($this, 'AA', ['time' => '10:00']);
        $this->deleteJson('/api/calendar/hours', ['date' => '2026-11-09'])->assertOk();
        expect(horasDe($this))->toBe(['AA' => null])->and(horasDe($this, '2026-11-10'))->toBe(['AA' => '10:00']);
    });

    it('una nota de un solo día pasa a mañana; una repetida, solo esa vez', function () {
        $once = horasNota($this, 'Una vez', ['repeat' => 'none', 'time' => '10:00']);
        $weekly = horasNota($this, 'Los lunes', ['repeat' => 'weekly', 'repeat_days' => [1], 'time' => '11:00']);
        $r = $this->putJson('/api/calendar/day', ['item_key' => $once, 'due_date' => '2026-11-09', 'to' => '2026-11-10'])->assertOk()->assertJsonPath('message', 'Pasó al martes 10/11.');
        $this->putJson('/api/calendar/day', ['item_key' => $weekly, 'due_date' => '2026-11-09', 'to' => '2026-11-11'])->assertOk();
        expect(horasDe($this))->toBe([])->and(horasDe($this, '2026-11-10'))->toBe(['Una vez' => null])
            ->and(horasDe($this, '2026-11-11'))->toBe(['Los lunes' => null])->and(horasDe($this, '2026-11-16'))->toBe(['Los lunes' => '11:00']);
        $moved = $this->getJson('/api/calendar?from=2026-11-11&to=2026-11-11')->json('days.2026-11-11.0');
        expect($moved['text'])->toEndWith('La pasaste del lunes 9/11.')->and($moved['moved_by_owner'])->toBeTrue();

        // Se hace en su día nuevo, y se le puede poner hora
        horasPon($this, $weekly, ['due_date' => '2026-11-09', 'date' => '2026-11-11', 'start' => 540])->assertOk();
        expect(horasDe($this, '2026-11-11'))->toBe(['Los lunes' => '9:00']);
        $this->postJson('/api/calendar/hours/undo', ['undo' => $r->json('undo')])->assertOk();
        expect(horasDe($this))->toBe(['Una vez' => '10:00']);

        // Si no se hizo, al día siguiente sale atrasada, desde el día al que se pasó
        $this->travelTo(CarbonImmutable::parse('2026-11-12 05:00:00'));
        expect(collect($this->getJson('/api/calendar/today?fresh=1')->json('overdue'))->firstWhere('item_key', $weekly)['date'])->toBe('2026-11-11');
    });

    it('no pasa a un día en que ya sale la misma, ni pasa un recordatorio fijo', function () {
        $daily = horasNota($this, 'Diaria');
        $this->putJson('/api/calendar/day', ['item_key' => $daily, 'due_date' => '2026-11-09', 'to' => '2026-11-10'])->assertStatus(422);
        $this->putJson('/api/calendar/day', ['item_key' => 'rule:rate', 'due_date' => '2026-11-09', 'to' => '2026-11-10'])->assertStatus(422);
    });

    it('una atrasada recibe hora solo para hoy', function () {
        $old = horasNota($this, 'Vieja', ['repeat' => 'none', 'date' => '2026-11-07', 'time' => '08:00']);
        expect(horasDe($this))->toBe(['Vieja' => null]);
        horasPon($this, $old, ['due_date' => '2026-11-07', 'date' => '2026-11-09', 'start' => 660, 'scope' => 'always'])->assertOk()->assertJsonPath('message', 'A las 11:00.');
        expect(horasDe($this))->toBe(['Vieja' => '11:00']);
        $this->travelTo(CarbonImmutable::parse('2026-11-10 05:00:00'));
        expect($this->getJson('/api/calendar/today?fresh=1')->json('overdue.0.start'))->toBeNull();
    });
});

// 24/12/2026, la semana y el mes por horas: pasar una nota de día con su hora y acomodar la semana entera, con un solo «Deshacer»
describe('La semana', function () {
    $pasa = fn ($test, string $key, string $to, array $over = []) => $test->putJson('/api/calendar/day', $over + ['item_key' => $key, 'due_date' => '2026-11-09', 'to' => $to]);

    it('una nota pasa a otro día y hora, corre lo que choca y se deshace de una vez', function () use ($pasa) {
        $a = horasNota($this, 'Mía', ['repeat' => 'none', 'time' => '09:30', 'minutes' => 60]);
        horasNota($this, 'Empezó antes', ['repeat' => 'none', 'date' => '2026-11-11', 'time' => '10:30']);
        horasNota($this, 'Después', ['repeat' => 'none', 'date' => '2026-11-11', 'time' => '11:00']);
        horasNota($this, 'Lejos', ['repeat' => 'none', 'date' => '2026-11-11', 'time' => '15:00']);

        $r = $pasa($this, $a, '2026-11-11', ['start' => 645, 'room' => true])->assertOk()->assertJsonPath('message', 'Pasó al miércoles 11/11. A las 10:45. Corrí 2 que chocaban.');
        expect(horasDe($this))->toBe([])
            ->and(horasDe($this, '2026-11-11'))->toBe(['Después' => '12:15', 'Empezó antes' => '11:45', 'Lejos' => '15:00', 'Mía' => '10:45']);

        $this->postJson('/api/calendar/hours/undo', ['undo' => $r->json('undo')])->assertOk();
        expect(horasDe($this))->toBe(['Mía' => '9:30'])->and(horasDe($this, '2026-11-11'))->toBe(['Después' => '11:00', 'Empezó antes' => '10:30', 'Lejos' => '15:00']);
    });

    it('una que se repite pasa solo esa vez; de vuelta en su día, ya no está pasada', function () use ($pasa) {
        $a = horasNota($this, 'Los lunes', ['repeat' => 'weekly', 'repeat_days' => [1], 'time' => '11:00']);
        $pasa($this, $a, '2026-11-11', ['start' => 600, 'priority' => 'alta', 'minutes' => 45, 'room' => true])->assertOk()->assertJsonPath('message', 'Pasó al miércoles 11/11. A las 10:00, solo ese día. Va en Alta.');
        $item = $this->getJson('/api/calendar?from=2026-11-11&to=2026-11-11')->json('days.2026-11-11.0');
        expect($item['minutes'])->toBe(45)->and($item['stage'] ?? $item['day_priority'])->toBe('alta')->and(horasDe($this, '2026-11-16'))->toBe(['Los lunes' => '11:00']);

        $pasa($this, $a, '2026-11-09', ['start' => 660, 'room' => true])->assertOk();
        $item = $this->getJson('/api/calendar/today?fresh=1')->json('items.0');
        expect($item['moved_by_owner'])->toBeFalse()->and($item['text'])->not->toContain('La pasaste')->and($item['start'])->toBe(660)->and(horasDe($this, '2026-11-11'))->toBe([]);
    });

    it('ni a un día que pasó, ni a un domingo, ni a un feriado, ni a una hora que no existe: nada cambia', function () use ($pasa) {
        Setting::set(\App\Services\Business\Holidays::SETTING, ['2026-11-12']);
        \App\Services\Business\Holidays::forget();
        $a = horasNota($this, 'Mía', ['repeat' => 'none', 'time' => '10:00']);
        $pasa($this, $a, '2026-11-07')->assertStatus(422)->assertJsonValidationErrors(['to' => 'Ese día ya pasó.']);
        $pasa($this, $a, '2026-11-15')->assertStatus(422)->assertJsonValidationErrors(['to' => 'El domingo no se trabaja.']);
        $pasa($this, $a, '2026-11-12')->assertStatus(422)->assertJsonValidationErrors(['to' => 'Ese día es feriado']);
        $pasa($this, $a, '2026-11-11', ['start' => 1200])->assertStatus(422);
        expect(horasDe($this))->toBe(['Mía' => '10:00'])->and(horasDe($this, '2026-11-11'))->toBe([]);
        \App\Services\Business\Holidays::forget();
    });

    it('hacer sitio en el mismo día no la junta con otra', function () {
        $a = horasNota($this, 'AA', ['repeat' => 'none']);
        horasNota($this, 'BB', ['repeat' => 'none', 'time' => '10:00']);
        horasPon($this, $a, ['start' => 600, 'room' => true])->assertOk()->assertJsonPath('message', 'A las 10:00. Corrí «BB».');
        expect(horasDe($this))->toBe(['AA' => '10:00', 'BB' => '10:30']);
    });

    it('acomodar la semana: de hoy al sábado, sin feriados, respeta lo puesto y se deshace todo junto', function () {
        Setting::set(\App\Services\Business\Holidays::SETTING, ['2026-11-12']);
        \App\Services\Business\Holidays::forget();
        horasNota($this, 'Diaria');
        horasNota($this, 'Puesta', ['repeat' => 'none', 'date' => '2026-11-10', 'time' => '09:00', 'minutes' => 60]);
        horasNota($this, 'Del feriado', ['repeat' => 'none', 'date' => '2026-11-12']);
        $this->putJson('/api/calendar/day-start', ['start' => 540])->assertOk();

        $r = $this->postJson('/api/calendar/hours/arrange', ['date' => '2026-11-09', 'to' => '2026-11-14'])->assertOk()
            ->assertJsonPath('message', 'Listo: le puse hora a 5. Las que ya tenían quedaron igual.');
        expect(horasDe($this))->toBe(['Diaria' => '9:00'])->and(horasDe($this, '2026-11-10'))->toBe(['Diaria' => '10:00', 'Puesta' => '9:00'])
            ->and(horasDe($this, '2026-11-12'))->toBe(['Del feriado' => null])->and(horasDe($this, '2026-11-14'))->toBe(['Diaria' => '9:00'])->and(horasDe($this, '2026-11-16'))->toBe(['Diaria' => null]);
        $this->postJson('/api/calendar/hours/arrange', ['date' => '2026-11-09', 'to' => '2026-11-14'])->assertJsonPath('message', 'Todo tiene su hora.');

        $this->postJson('/api/calendar/hours/undo', ['undo' => $r->json('undo')])->assertOk();
        expect(horasDe($this))->toBe(['Diaria' => null])->and(horasDe($this, '2026-11-14'))->toBe(['Diaria' => null])->and(horasDe($this, '2026-11-10'))->toBe(['Diaria' => null, 'Puesta' => '9:00']);
        \App\Services\Business\Holidays::forget();
    });

    it('un día lleno: lo que no cabe queda sin hora y no salta a otro; hoy corre lo que ya se pasó', function () {
        foreach (['A', 'B', 'C', 'D'] as $n) {
            horasNota($this, "Larga {$n}", ['repeat' => 'none', 'date' => '2026-11-10', 'minutes' => 240]);
        }
        $this->postJson('/api/calendar/hours/arrange', ['date' => '2026-11-09', 'to' => '2026-11-14'])->assertOk()
            ->assertJsonPath('message', 'Le puse hora a 3. 1 no cabe en su día: quedó sin hora.');
        expect(collect(horasDe($this, '2026-11-10'))->filter(fn ($h) => $h === null))->toHaveCount(1)->and(horasDe($this, '2026-11-11'))->toBe([]);

        horasNota($this, 'Se pasó', ['repeat' => 'none', 'time' => '07:30']);
        $this->postJson('/api/calendar/hours/arrange', ['date' => '2026-11-09', 'to' => '2026-11-09'])->assertJsonPath('message', 'Listo: le puse hora a 1. Hoy corrí lo que ya se había pasado de hora.');
        expect(horasDe($this))->toBe(['Se pasó' => '9:00']);
    });

    it('como mucho siete días, y no una semana que ya pasó', function () {
        $this->postJson('/api/calendar/hours/arrange', ['date' => '2026-11-09', 'to' => '2026-11-16'])->assertStatus(422);
        $this->postJson('/api/calendar/hours/arrange', ['date' => '2026-11-09', 'to' => '2026-11-08'])->assertStatus(422);
        $this->postJson('/api/calendar/hours/arrange', ['date' => '2026-11-02', 'to' => '2026-11-07'])->assertStatus(422)->assertJsonValidationErrors(['to' => 'Esa semana ya pasó.']);
    });
});

it('lo de ahora: el bloque de esta hora antes que lo primero del plan; el asistente dice lo mismo', function () {
    horasNota($this, 'Alta sin hora', ['priority' => 'alta']);
    $b = horasNota($this, 'La de las nueve', ['time' => '09:00', 'priority' => 'baja']);
    expect($this->getJson('/api/calendar/today?fresh=1')->json('focus'))->toBe("{$b}|2026-11-09");

    $said = app(\App\Services\Assistant\Tools\CalendarTool::class)->run(['cuando' => 'hoy', 'desde' => null, 'hasta' => null])->data;
    expect($said['lo_primero'])->toStartWith('La de las nueve')->and(implode(' ', $said['lo_de_hoy']))->toContain('de 9:00 a 9:30')
        ->and($said['hora_del_dueno'])->toBe('Portugal');
});

it('pasada la medianoche de Portugal, el día sigue siendo el del negocio y lo de las 10:00 ya pasó', function () {
    horasNota($this, 'AA', ['time' => '10:00']);
    $this->travelTo(CarbonImmutable::parse('2026-11-09 21:00:00'));
    expect($this->getJson('/api/calendar/today?fresh=1')->json('plan.0.key'))->toBe('urgent');
});

it('solo el Admin', function () {
    // El repartidor pasa antes por su propio candado, que mira las órdenes; el de la agencia pide medio sistema: se prueba en pantalla
    Schema::create('statuses', fn ($t) => [$t->id(), $t->string('description')]);
    foreach (['Gerente', 'Vendedor', 'Repartidor', 'Master', 'Operador logístico'] as $role) {
        Sanctum::actingAs(horasRol($role));
        horasPon($this, 'rule:rate', ['start' => 600])->assertForbidden();
        $this->postJson('/api/calendar/hours/arrange', ['date' => '2026-11-09'])->assertForbidden();
        $this->deleteJson('/api/calendar/hours', ['date' => '2026-11-09'])->assertForbidden();
        $this->putJson('/api/calendar/day-start', ['start' => 600])->assertForbidden();
        $this->putJson('/api/calendar/day', [])->assertForbidden();
        $this->putJson('/api/calendar/blocks', [])->assertForbidden();
        $this->postJson('/api/calendar/hours/undo', [])->assertForbidden();
    }
});
