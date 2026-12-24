<?php

use App\Models\CalendarHour;
use App\Models\CalendarInterview;
use App\Models\CalendarNote;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Ai\AiHealth;
use App\Services\Calendar\CalendarSettings;
use App\Services\Calendar\Interview\Interviewer;
use App\Services\Calendar\Interview\InterviewGoals;
use App\Services\Calendar\Interview\InterviewVoice;
use App\Services\Calendar\Readers\ReminderFacts;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\Metrics\OwnerPanel;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// 24/12/2026 «Tu entrevista de la mañana»: los cinco pasos, la IA que separa y opina, «Ponerlo en mi día» y «Deshacer». Es lunes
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
    (require database_path('migrations/2026_12_27_100000_create_calendar_interviews_table.php'))->up();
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
    // Las metas del mes, sin calcular el Panel
    app()->bind(InterviewGoals::class, fn ($app) => new class($app->make(CalendarSettings::class), $app->make(OwnerPanel::class)) extends InterviewGoals {
        protected function month(): array
        {
            return [['name' => 'Ventas del mes', 'pace' => 'va atrasada']];
        }
    });
    $this->travelTo(CarbonImmutable::parse('2026-11-09 05:00:00'));
    Sanctum::actingAs(entrevistaRol('Admin'));
    config(['services.openai.key' => 'clave-de-prueba']);
    $this->putJson('/api/calendar/timezone', ['timezone' => 'Europe/Lisbon'])->assertOk();
});

function entrevistaRol(string $name): User
{
    $role = Role::forceCreate(['description' => $name]);

    return User::forceCreate(['names' => $name, 'email' => strtolower($name) . '@test', 'password' => 'x', 'role_id' => $role->id]);
}

/** Una nota de un solo día; devuelve su «clave|día». */
function entrevistaNota($test, string $title, array $over = []): string
{
    $over += ['date' => '2026-11-09'];

    return 'note:' . $test->postJson('/api/calendar/notes', $over + ['title' => $title, 'kind' => 'task', 'repeat' => 'none', 'minutes' => 15])->assertCreated()->json('id') . '|' . $over['date'];
}

function entrevistaIaTexto(array $tareas, int $in = 1000, int $out = 200): array
{
    return ['output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode(['tareas' => $tareas])]]]], 'usage' => ['input_tokens' => $in, 'output_tokens' => $out]];
}

function entrevistaTarea(string $titulo, int $minutos = 30, string $duda = 'nada', bool $venezuela = false, string $repite = ''): array
{
    return ['titulo' => $titulo, 'minutos' => $minutos, 'duda' => $duda, 'espera_venezuela' => $venezuela, 'repite' => $repite];
}

function entrevistaJuicio(int $n, string $grupo, int $meta = 0, string $por = 'Porque sí.'): array
{
    return ['tarea' => "T{$n}", 'grupo' => $grupo, 'meta' => $meta, 'por_que' => $por];
}

/** Empieza con las metas puestas. */
function entrevistaEmpezar($test, array $metas = ['Vender más este mes', 'Hacer mejores sistemas']): array
{
    $test->postJson('/api/calendar/interview')->assertOk();

    return $test->putJson('/api/calendar/interview/goals', ['goals' => $metas])->assertOk()->json();
}

function entrevistaDe(array $state, string $title): array
{
    return collect($state['tasks'])->firstWhere('title', $title) ?? throw new RuntimeException("No está «{$title}»: " . implode(', ', array_column($state['tasks'], 'title')));
}

/** Hasta el último paso, sin la IA: todo escrito, lo primero elegido y las preguntas contestadas. */
function entrevistaHasta($test, string $said, string $top, int $minutos = 60): array
{
    entrevistaEmpezar($test);
    $state = $test->putJson('/api/calendar/interview/said', ['said' => $said])->assertOk()->json();
    $state = $test->putJson('/api/calendar/interview/top', ['id' => entrevistaDe($state, $top)['id']])->assertOk()->json();
    if ($state['step'] === 'falta') {
        $state = $test->putJson('/api/calendar/interview/answers', ['answers' => array_fill_keys(array_column($state['questions'], 'id'), $minutos)])->assertOk()->json();
    }

    return $test->putJson('/api/calendar/interview/step', ['step' => 'dia'])->assertOk()->json();
}

function entrevistaHoy($test): array
{
    return $test->getJson('/api/calendar/today?fresh=1')->assertOk()->json();
}

function entrevistaCosa(array $today, string $title): ?array
{
    return collect(array_merge($today['overdue'], $today['items']))->firstWhere('title', $title);
}

describe('Cuándo sale', function () {
    it('un día de trabajo sale para empezar, y «Hoy no» la quita sin tocar el día', function () {
        Http::fake();
        entrevistaNota($this, 'Pensar en los precios');
        $antes = entrevistaHoy($this);
        expect($antes['interview']['status'])->toBe('new')->and($antes['interview']['ai'])->toBeFalse();
        $this->postJson('/api/calendar/interview/skip')->assertOk();
        $hoy = entrevistaHoy($this);
        expect($hoy['interview']['status'])->toBe('skipped')->and($hoy['items'])->toEqual($antes['items']);
        Http::assertNothingSent();
    });

    it('un domingo, un feriado o al final del día no sale', function () {
        $this->travelTo(CarbonImmutable::parse('2026-11-08 05:00:00'));
        expect(entrevistaHoy($this)['interview'])->toBeNull();
        $this->travelTo(CarbonImmutable::parse('2026-11-09 14:30:00')); // 18:30 en Portugal
        expect(entrevistaHoy($this)['interview'])->toBeNull();
        $this->travelTo(CarbonImmutable::parse('2026-11-10 05:00:00'));
        expect(entrevistaHoy($this)['interview']['status'])->toBe('new');
        Setting::set('business.holidays', ['2026-11-10']);
        $this->travel(1)->hours(); // los feriados se recuerdan unos minutos
        expect(entrevistaHoy($this)['interview'])->toBeNull();
    });

    it('pregunta las metas la primera vez y al empezar cada mes', function () {
        expect($this->postJson('/api/calendar/interview')->assertOk()->json('step'))->toBe('metas');
        $state = $this->putJson('/api/calendar/interview/goals', ['goals' => ['  Vender   más ', '', 'Vender más']])->assertOk()->json();
        expect($state['step'])->toBe('todo')->and($state['goals']['own'])->toBe(['Vender más'])->and($state['goals']['month'][0]['pace'])->toBe('va atrasada');
        $this->travelTo(CarbonImmutable::parse('2026-11-10 05:00:00'));
        expect($this->postJson('/api/calendar/interview')->json('step'))->toBe('todo');
        $this->travelTo(CarbonImmutable::parse('2026-12-01 05:00:00'));
        expect($this->postJson('/api/calendar/interview')->json('step'))->toBe('metas');
    });

    it('a medias, sigue donde iba, también en otro equipo', function () {
        entrevistaEmpezar($this);
        $this->putJson('/api/calendar/interview/said', ['said' => "Montar el producto nuevo\nCambiar el logo"])->assertOk();
        expect(entrevistaHoy($this)['interview'])->toMatchArray(['status' => 'open', 'step' => 'top']);
        $otra = $this->postJson('/api/calendar/interview')->assertOk()->json();
        expect($otra['step'])->toBe('top')->and($otra['said'])->toContain('Cambiar el logo')->and($otra['tasks'])->toHaveCount(2);
    });

    it('otro rol no entra', function () {
        foreach (['Gerente', 'Vendedor', 'Repartidor', 'Master', 'Operador logístico', 'Editor'] as $rol) {
            Sanctum::actingAs(entrevistaRol($rol));
            $this->getJson('/api/calendar/interview')->assertForbidden();
            $this->postJson('/api/calendar/interview/save')->assertForbidden();
            $this->putJson('/api/calendar/venezuela', ['item_key' => 'note:1', 'on' => true])->assertForbidden();
        }
    });
});

describe('Sin la IA', function () {
    it('separa por renglones y comas, no repite lo que ya está y él marca qué suma', function () {
        Http::fake();
        $nota = entrevistaNota($this, 'Revisar los precios');
        entrevistaEmpezar($this);
        $state = $this->putJson('/api/calendar/interview/said', ['said' => 'montar el producto nuevo, hablar con el editor, y revisar los precios. Cambiar el logo'])->assertOk()->json();
        expect(array_column($state['tasks'], 'title'))->toBe(['Montar el producto nuevo', 'Hablar con el editor', 'Cambiar el logo', 'Revisar los precios'])
            ->and(entrevistaDe($state, 'Hablar con el editor')['venezuela'])->toBeTrue()
            ->and(entrevistaDe($state, 'Montar el producto nuevo')['venezuela'])->toBeFalse()
            ->and(entrevistaDe($state, 'Revisar los precios'))->toMatchArray(['id' => $nota, 'said' => true]);
        // Lo más importante es nuevo: pregunta cuánto toma
        $state = $this->putJson('/api/calendar/interview/top', ['id' => entrevistaDe($state, 'Montar el producto nuevo')['id']])->assertOk()->json();
        expect($state['step'])->toBe('falta')->and($state['questions'])->toHaveCount(1)->and($state['questions'][0]['kind'])->toBe('tiempo');
        $state = $this->putJson('/api/calendar/interview/answers', ['answers' => [$state['questions'][0]['id'] => 90]])->assertOk()->json();
        expect($state['step'])->toBe('suma')->and($state['judged'])->toBeFalse()->and(entrevistaDe($state, 'Montar el producto nuevo')['minutes'])->toBe(90);
        $state = $this->putJson('/api/calendar/interview/task', ['id' => entrevistaDe($state, 'Montar el producto nuevo')['id'], 'adds' => true])->assertOk()->json();
        expect(entrevistaDe($state, 'Montar el producto nuevo')['group'])->toBe('suma');
        Http::assertNothingSent();
    });

    it('con el día vacío y nada escrito, lo dice; con algo en el día, se puede hacer sin escribir', function () {
        entrevistaEmpezar($this);
        $this->putJson('/api/calendar/interview/said', ['said' => ''])->assertStatus(422)->assertJsonValidationErrors('said');
        $this->putJson('/api/calendar/interview/said', ['said' => '., ,'])->assertStatus(422);
        $nota = entrevistaNota($this, 'Pensar en los precios');
        $state = $this->putJson('/api/calendar/interview/said', ['said' => ''])->assertOk()->json();
        expect($state['step'])->toBe('top');
        // Ya estaba en su día: no hay nada que preguntar
        expect($this->putJson('/api/calendar/interview/top', ['id' => $nota])->assertOk()->json('step'))->toBe('suma');
    });

    it('lo que se repite y tiene varias fechas atrasadas sale una sola vez; los pagos, todos', function () {
        Setting::set('calendar', ['started_on' => '2026-10-01'] + app(CalendarSettings::class)->get());
        $this->travelTo(CarbonImmutable::parse('2026-10-20 05:00:00'));
        entrevistaNota($this, 'Revisar la caja', ['repeat' => 'weekly', 'date' => '2026-10-20']);
        entrevistaNota($this, 'Pagar el alquiler', ['repeat' => 'weekly', 'date' => '2026-10-20', 'kind' => 'payment']);
        $this->travelTo(CarbonImmutable::parse('2026-11-09 05:00:00'));
        $hoy = entrevistaHoy($this);
        $veces = fn (string $title) => collect($hoy['overdue'])->merge($hoy['items'])->where('title', $title)->count();
        expect($veces('Revisar la caja'))->toBeGreaterThan(1)->and($veces('Pagar el alquiler'))->toBeGreaterThan(1);
        entrevistaEmpezar($this);
        $titles = array_count_values(array_column($this->putJson('/api/calendar/interview/said', ['said' => 'cambiar el logo'])->assertOk()->json('tasks'), 'title'));
        expect($titles['Revisar la caja'])->toBe(1)->and($titles['Pagar el alquiler'])->toBe($veces('Pagar el alquiler'));
    });

    it('no se salta pasos ni acepta una tarea que no está', function () {
        entrevistaEmpezar($this);
        $this->putJson('/api/calendar/interview/step', ['step' => 'dia'])->assertStatus(422);
        $this->postJson('/api/calendar/interview/save')->assertStatus(422);
        $this->putJson('/api/calendar/interview/said', ['said' => 'Cambiar el logo'])->assertOk();
        $this->putJson('/api/calendar/interview/top', ['id' => 'note:99|2026-11-09'])->assertStatus(422);
    });
});

describe('Las horas', function () {
    it('lo que eligió va primero y lo que espera a Venezuela va desde las 12:00 de Portugal', function () {
        $state = entrevistaHasta($this, "Cambiar el logo\nHablar con el editor\nMontar el producto nuevo", 'Montar el producto nuevo');
        expect($state['from'])->toBe(540)->and($state['opens'])->toBe(720)
            ->and(entrevistaDe($state, 'Montar el producto nuevo')['start'])->toBe(540)
            ->and(entrevistaDe($state, 'Cambiar el logo')['start'])->toBe(600)
            ->and(entrevistaDe($state, 'Hablar con el editor')['start'])->toBe(720);
    });

    it('en verano son las 13:00 de Portugal, y con «Tu hora» en Venezuela, las 8:00', function () {
        $this->travelTo(CarbonImmutable::parse('2027-07-12 05:00:00'));
        expect(entrevistaHasta($this, 'Hablar con el editor', 'Hablar con el editor')['opens'])->toBe(780);
        $this->putJson('/api/calendar/timezone', ['timezone' => 'America/Caracas'])->assertOk();
        $state = $this->getJson('/api/calendar/interview')->json();
        expect($state['opens'])->toBe(480)->and(entrevistaDe($state, 'Hablar con el editor')['start'])->toBe(480);
    });

    it('si él pone antes lo de Venezuela, se respeta', function () {
        $state = entrevistaHasta($this, "Hablar con el editor\nMontar el producto nuevo", 'Montar el producto nuevo');
        $id = entrevistaDe($state, 'Hablar con el editor')['id'];
        $state = $this->putJson('/api/calendar/interview/task', ['id' => $id, 'start' => 630])->assertOk()->json();
        expect(entrevistaDe($state, 'Hablar con el editor'))->toMatchArray(['start' => 630, 'held' => true]);
        // Y si dice que no espera a nadie, va a la primera hora libre
        $state = $this->putJson('/api/calendar/interview/task', ['id' => $id, 'venezuela' => false])->assertOk()->json();
        expect(entrevistaDe($state, 'Hablar con el editor'))->toMatchArray(['start' => 600, 'held' => false]);
    });

    it('una hora que ya tenía no se mueve, y lo demás se acomoda alrededor', function () {
        entrevistaNota($this, 'Reunión del banco', ['time' => '09:30', 'minutes' => 30]);
        $state = entrevistaHasta($this, 'Montar el producto nuevo', 'Montar el producto nuevo');
        expect(entrevistaDe($state, 'Reunión del banco'))->toMatchArray(['start' => 570, 'held' => true])->and(entrevistaDe($state, 'Montar el producto nuevo')['start'])->toBe(600);
    });

    it('un pago no se quita ni se pasa de día, y lo que se repite no se pasa a otro día', function () {
        entrevistaNota($this, 'Pagar a la agencia', ['kind' => 'payment']);
        entrevistaNota($this, 'Leer los mensajes', ['repeat' => 'daily']);
        $state = entrevistaHasta($this, 'Cambiar el logo', 'Cambiar el logo');
        $pago = entrevistaDe($state, 'Pagar a la agencia');
        expect($pago)->toMatchArray(['fixed' => true, 'when' => 'today']);
        $this->putJson('/api/calendar/interview/task', ['id' => $pago['id'], 'when' => 'drop'])->assertStatus(422);
        $this->putJson('/api/calendar/interview/task', ['id' => entrevistaDe($state, 'Leer los mensajes')['id'], 'when' => 'other'])->assertStatus(422);
    });

    it('lo que no cabe antes de las 19:00 queda sin hora', function () {
        $state = entrevistaHasta($this, "Tarea uno\nTarea dos\nTarea tres", 'Tarea uno', 240);
        foreach (['Tarea dos', 'Tarea tres'] as $t) {
            $state = $this->putJson('/api/calendar/interview/task', ['id' => entrevistaDe($state, $t)['id'], 'minutes' => 240])->assertOk()->json();
        }
        expect(array_column($state['tasks'], 'start'))->toBe([540, 780, null]);
    });
});

describe('Ponerlo en mi día', function () {
    it('anota lo nuevo con su hora, deja lo más importante primero, pasa lo de otro día y se deshace todo', function () {
        $nota = entrevistaNota($this, 'Ordenar las fotos');
        $borrar = entrevistaNota($this, 'Mirar ideas');
        entrevistaNota($this, 'Contestar al banco', ['priority' => 'alta']);
        $antes = entrevistaHoy($this);
        $state = entrevistaHasta($this, "Montar el producto nuevo\nHablar con el editor\nCambiar el logo", 'Montar el producto nuevo');
        foreach ([[entrevistaDe($state, 'Cambiar el logo')['id'], ['when' => 'other']], [$nota, ['when' => 'other']], [$borrar, ['when' => 'drop']],
            [entrevistaDe($state, 'Montar el producto nuevo')['id'], ['adds' => true]]] as [$id, $patch]) {
            $this->putJson('/api/calendar/interview/task', ['id' => $id] + $patch)->assertOk();
        }
        // Nada cambia todavía en su día
        expect(entrevistaHoy($this)['items'])->toEqual($antes['items']);

        $undo = $this->postJson('/api/calendar/interview/save')->assertOk()->json('undo');
        $hoy = entrevistaHoy($this);
        $lista = collect($hoy['items'])->where('status', 'pending')->pluck('time', 'title')->all();
        expect($lista)->toEqual(['Contestar al banco' => '10:00', 'Hablar con el editor' => '12:00', 'Montar el producto nuevo' => '09:00'])
            ->and($hoy['interview'])->toMatchArray(['status' => 'done'])
            ->and($hoy['interview']['day'])->toMatchArray(['adds' => 60, 'done' => 0, 'undo' => $undo])
            ->and($hoy['interview']['day']['top'])->toMatchArray(['title' => 'Montar el producto nuevo', 'done' => false])
            ->and($hoy['focus'])->toBe($hoy['interview']['day']['top']['id'])
            ->and(entrevistaCosa($hoy, 'Hablar con el editor')['venezuela'])->toBeTrue()
            ->and(entrevistaCosa($hoy, 'Mirar ideas')['status'])->toBe('dismissed');
        $manana = $this->getJson('/api/calendar?from=2026-11-10&to=2026-11-10')->json('days.2026-11-10');
        expect(collect($manana)->pluck('title')->sort()->values()->all())->toBe(['Cambiar el logo', 'Ordenar las fotos']);
        // Dos veces no
        $this->postJson('/api/calendar/interview/save')->assertStatus(422);

        $this->postJson('/api/calendar/interview/undo', ['undo' => $undo])->assertOk();
        $vuelta = entrevistaHoy($this);
        $lo = fn (array $t) => collect($t['items'])->map(fn ($i) => [$i['title'], $i['start'], $i['status'], $i['date']])->sort()->values()->all();
        expect($lo($vuelta))->toEqual($lo($antes))->and($vuelta['interview'])->toMatchArray(['status' => 'open', 'step' => 'dia'])
            ->and(CalendarNote::active()->count())->toBe(3);
        $this->postJson('/api/calendar/interview/undo', ['undo' => $undo])->assertStatus(422);
        // Y se puede volver a poner
        $this->postJson('/api/calendar/interview/save')->assertOk();
        expect(CalendarNote::active()->count())->toBe(6);
    });

    it('al deshacer, una tarea nueva que ya hizo no se borra', function () {
        entrevistaHasta($this, "Montar el producto nuevo\nCambiar el logo", 'Montar el producto nuevo');
        $undo = $this->postJson('/api/calendar/interview/save')->json('undo');
        $hecha = entrevistaCosa(entrevistaHoy($this), 'Montar el producto nuevo');
        $this->postJson('/api/calendar/marks', ['item_key' => $hecha['item_key'], 'due_date' => $hecha['due_date'], 'status' => 'done'])->assertOk();
        expect(entrevistaHoy($this)['interview']['day']['top']['done'])->toBeTrue();
        $this->postJson('/api/calendar/interview/undo', ['undo' => $undo])->assertOk();
        expect(CalendarNote::active()->pluck('title')->all())->toBe(['Montar el producto nuevo']);
    });

    it('pasados 15 minutos ya no se deshace', function () {
        entrevistaHasta($this, 'Cambiar el logo', 'Cambiar el logo');
        $undo = $this->postJson('/api/calendar/interview/save')->json('undo');
        $this->travel(16)->minutes();
        expect(entrevistaHoy($this)['interview']['day']['undo'])->toBeNull();
        $this->postJson('/api/calendar/interview/undo', ['undo' => $undo])->assertStatus(422);
    });

    it('«Tu asistente» respeta lo que eligió, después de lo urgente', function () {
        entrevistaNota($this, 'Contestar al banco', ['priority' => 'alta']);
        entrevistaHasta($this, 'Montar el producto nuevo', 'Montar el producto nuevo');
        $this->postJson('/api/calendar/interview/save')->assertOk();
        expect(entrevistaHoy($this)['advice']['first'])->toMatchArray(['title' => 'Montar el producto nuevo', 'reason' => 'La elegiste en tu entrevista: si hoy solo terminas una, que sea esta.']);
        entrevistaNota($this, 'Llamar al contador', ['priority' => 'urgente']);
        expect(entrevistaHoy($this)['advice']['first']['title'])->toBe('Llamar al contador');
    });

    it('volver a hacerla no repite lo que ya anotó', function () {
        entrevistaHasta($this, 'Montar el producto nuevo', 'Montar el producto nuevo');
        $this->postJson('/api/calendar/interview/save')->assertOk();
        $this->postJson('/api/calendar/interview')->assertOk();
        $state = $this->putJson('/api/calendar/interview/said', ['said' => 'Montar el producto nuevo, cambiar el logo'])->assertOk()->json();
        expect(array_column($state['tasks'], 'title'))->toBe(['Cambiar el logo', 'Montar el producto nuevo'])->and($state['tasks'][1]['said'])->toBeTrue();
    });
});

describe('Espera a Venezuela', function () {
    it('se recuerda: «Acomodar mi día» no la pone antes de las 12:00, y a mano sí, con su aviso', function () {
        $nota = entrevistaNota($this, 'Hablar con el editor');
        [$key, $due] = explode('|', $nota);
        $this->putJson('/api/calendar/venezuela', ['item_key' => $key, 'on' => true])->assertOk();
        $this->postJson('/api/calendar/hours/arrange', ['date' => '2026-11-09'])->assertOk();
        expect(entrevistaCosa(entrevistaHoy($this), 'Hablar con el editor')['start'])->toBe(720);
        $r = $this->putJson('/api/calendar/hours', ['item_key' => $key, 'due_date' => $due, 'date' => $due, 'scope' => 'day', 'start' => 600])->assertOk();
        expect($r->json('message'))->toContain('En Venezuela abren a las 12:00')->and(entrevistaCosa(entrevistaHoy($this), 'Hablar con el editor')['start'])->toBe(600);
        // «Deshacer» una hora no borra que espera a Venezuela
        $this->postJson('/api/calendar/hours/undo', ['undo' => $r->json('undo')])->assertOk();
        expect(CalendarHour::where('item_key', $key)->value('venezuela'))->toBeTrue();
        $this->putJson('/api/calendar/venezuela', ['item_key' => $key, 'on' => false])->assertOk();
        expect(entrevistaCosa(entrevistaHoy($this), 'Hablar con el editor')['venezuela'])->toBeFalse();
        $this->putJson('/api/calendar/venezuela', ['item_key' => 'note:1; drop', 'on' => true])->assertStatus(422);
    });
});

describe('Con la IA', function () {
    beforeEach(fn () => $this->putJson('/api/calendar/interview/ai', ['on' => true])->assertOk());

    it('separa, pregunta lo que no quedó claro y dice qué suma; no manda montos ni teléfonos', function () {
        entrevistaNota($this, 'Pagar a la agencia $450', ['kind' => 'payment']);
        Http::fake(['*' => Http::sequence()
            ->push(entrevistaIaTexto([entrevistaTarea('Montar el producto nuevo', 90, 'tiempo'), entrevistaTarea('Llamar a Juan al [dato 1]', 10, 'persona'), entrevistaTarea('Cambiar el logo', 60), entrevistaTarea('Pagarle a la agencia', 5, 'nada', false, 'E1')]))
            ->push(entrevistaIaTexto([entrevistaJuicio(1, 'suma', 1, 'Es lo único de hoy que trae ventas nuevas.'), entrevistaJuicio(2, 'debe', 0, 'Juan espera tu llamada.'), entrevistaJuicio(3, 'no', 0, 'Sube 40 % tus ventas.'), entrevistaJuicio(4, 'no', 0, 'x')], 3000, 900))]);
        entrevistaEmpezar($this);
        $state = $this->putJson('/api/calendar/interview/said', ['said' => 'Quiero montar el producto, llamar a Juan al 0412 555 12 34, cambiar el logo y pagar la agencia'])->assertOk()->json();
        expect(array_column($state['tasks'], 'title'))->toBe(['Montar el producto nuevo', 'Llamar a Juan al 0412 555 12 34', 'Cambiar el logo', 'Pagar a la agencia $450'])
            ->and($state['tasks'][3]['said'])->toBeTrue();
        $state = $this->putJson('/api/calendar/interview/top', ['id' => $state['tasks'][0]['id']])->assertOk()->json();
        expect(array_column($state['questions'], 'kind'))->toBe(['tiempo', 'persona']);
        $this->putJson('/api/calendar/interview/answers', ['answers' => [$state['questions'][0]['id'] => 0]])->assertStatus(422);
        $state = $this->putJson('/api/calendar/interview/answers', ['answers' => [$state['questions'][0]['id'] => 0, $state['questions'][1]['id'] => true]])->assertOk()->json();
        expect($state['judged'])->toBeTrue()->and($state['tasks'][0])->toMatchArray(['group' => 'suma', 'goal' => 'Vender más este mes', 'minutes' => 90, 'when' => 'today', 'why' => 'Es lo único de hoy que trae ventas nuevas.'])
            ->and($state['tasks'][1])->toMatchArray(['group' => 'debe', 'venezuela' => true])
            // Un número inventado no se muestra
            ->and($state['tasks'][2])->toMatchArray(['group' => 'no', 'when' => 'other', 'why' => 'No acerca ninguna de tus metas este mes.'])
            // Un pago nunca es «hoy no suma»
            ->and($state['tasks'][3])->toMatchArray(['group' => 'debe', 'when' => 'today']);
        Http::assertSent(fn ($r) => !str_contains($r->body(), '555') && !str_contains($r->body(), '450') && $r['store'] === false);
        Http::assertSent(fn ($r) => str_contains($r['input'][0]['content'][0]['text'], 'Ventas del mes (va atrasada)'));
        $row = CalendarInterview::first();
        expect($row->asks)->toBe(2)->and($row->usage)->toBe(['gpt-6-luna' => [1000, 200], 'gpt-6.1-sol' => [3000, 900]]);

        // Volver y seguir sin cambiar nada no gasta otra consulta; él puede no estar de acuerdo
        $this->putJson('/api/calendar/interview/step', ['step' => 'todo'])->assertOk();
        $this->putJson('/api/calendar/interview/said', ['said' => $state['said']])->assertOk();
        $this->putJson('/api/calendar/interview/top', ['id' => $state['tasks'][0]['id']])->assertOk();
        expect(CalendarInterview::first()->asks)->toBe(2);
        $state = $this->putJson('/api/calendar/interview/task', ['id' => $state['tasks'][0]['id'], 'adds' => false])->assertOk()->json();
        expect($state['tasks'][0]['group'])->toBe('debe');
    });

    it('si falla, sigue con las reglas fijas, lo dice, y al volver a tocar «Seguir» pregunta otra vez', function () {
        Http::fake(['*' => Http::sequence()->push('caído', 500)->push(entrevistaIaTexto([entrevistaTarea('Cambiar el logo')]))->push(['output' => []])]);
        entrevistaEmpezar($this);
        $state = $this->putJson('/api/calendar/interview/said', ['said' => 'cambiar el logo, ordenar fotos'])->assertOk()->json();
        expect($state['notice'])->toContain('no contestó')->and($state['tasks'])->toHaveCount(2);
        $state = $this->putJson('/api/calendar/interview/said', ['said' => 'cambiar el logo, ordenar fotos'])->assertOk()->json();
        expect($state['notice'])->toBeNull()->and($state['tasks'])->toHaveCount(1);
        $state = $this->putJson('/api/calendar/interview/top', ['id' => $state['tasks'][0]['id']])->json();
        $state = $this->putJson('/api/calendar/interview/answers', ['answers' => [$state['tasks'][0]['id'] => 60]])->assertOk()->json();
        expect($state['step'])->toBe('suma')->and($state['judged'])->toBeFalse()->and($state['notice'])->toContain('Marca tú');
    });

    it('sin metas, no opina y lo dice', function () {
        app()->bind(InterviewGoals::class, fn ($app) => new class($app->make(CalendarSettings::class), $app->make(OwnerPanel::class)) extends InterviewGoals {
            protected function month(): array
            {
                return [];
            }
        });
        Http::fake(['*' => Http::response(entrevistaIaTexto([entrevistaTarea('Cambiar el logo')]))]);
        $nota = entrevistaNota($this, 'Pensar en los precios');
        entrevistaEmpezar($this, []);
        $this->putJson('/api/calendar/interview/said', ['said' => 'cambiar el logo'])->assertOk();
        expect($this->putJson('/api/calendar/interview/top', ['id' => $nota])->assertOk()->json('notice'))->toContain('Todavía no has puesto tus metas');
        Http::assertSentCount(1);
    });

    it('con las consultas del día gastadas no llama más', function () {
        Http::fake();
        entrevistaEmpezar($this);
        CalendarInterview::query()->update(['asks' => Interviewer::MAX_ASKS]);
        expect($this->putJson('/api/calendar/interview/said', ['said' => 'cambiar el logo'])->assertOk()->json('notice'))->toContain('todas las consultas');
        Http::assertNothingSent();
    });

    it('sin clave en el servidor no se puede encender, y la entrevista sigue', function () {
        config(['services.openai.key' => null]);
        $this->putJson('/api/calendar/interview/ai', ['on' => true])->assertStatus(422);
        entrevistaEmpezar($this);
        expect($this->putJson('/api/calendar/interview/said', ['said' => 'cambiar el logo'])->assertOk()->json('step'))->toBe('top');
    });

    it('si la IA falla, el aviso de la IA la nombra', function () {
        expect(AiHealth::AREAS['entrevista_tareas'] ?? null)->toBe('tu entrevista de la mañana');
    });
});

/** Lo que manda el micrófono. */
function entrevistaVoz(int $segundos = 60, string $para = 'todo', string $tipo = 'audio/webm'): array
{
    return ['audio' => UploadedFile::fake()->create('nota.webm', 40, $tipo), 'seconds' => $segundos, 'for' => $para];
}

describe('Contestar hablando', function () {
    beforeEach(fn () => $this->withHeader('Accept', 'application/json'));

    it('lo que dice vuelve escrito, con las palabras de su día, y cuenta los segundos; también con la IA apagada', function () {
        Http::fake(['*' => Http::response(['text' => ' Llamar al editor, montar la página. '])]);
        entrevistaEmpezar($this);
        expect($this->post('/api/calendar/interview/voice', entrevistaVoz(70))->assertOk()->json())->toBe(['text' => 'Llamar al editor, montar la página.', 'example' => false]);
        $this->post('/api/calendar/interview/voice', entrevistaVoz(20))->assertOk();
        Http::assertSent(fn ($r) => str_contains($r->url(), '/audio/transcriptions') && str_contains(collect($r->data())->firstWhere('name', 'prompt')['contents'], 'qué quiere hacer hoy') && in_array('Bancamiga', array_column($r->data(), 'contents'), true));
        // Solo escribe: no separa ni cambia de pregunta hasta que él toque «Seguir»
        $row = CalendarInterview::first();
        expect($row->usage)->toBe([InterviewVoice::USAGE => 90])->and($row->step)->toBe('todo')->and($row->data['said'] ?? null)->toBeNull()->and($row->asks)->toBe(0);
    });

    it('una meta hablada queda corta y sin punto', function () {
        Http::fake(['*' => Http::response(['text' => 'Vender más este mes.'])]);
        entrevistaEmpezar($this);
        expect($this->post('/api/calendar/interview/voice', entrevistaVoz(5, 'meta'))->assertOk()->json('text'))->toBe('Vender más este mes');
    });

    it('a los 10 minutos del día ya no convierte más, y se puede seguir escribiendo', function () {
        Http::fake(['*' => Http::response(['text' => 'Hola'])]);
        entrevistaEmpezar($this);
        $this->post('/api/calendar/interview/voice', entrevistaVoz(9999))->assertOk();
        expect(CalendarInterview::first()->usage[InterviewVoice::USAGE])->toBe(300);
        $this->post('/api/calendar/interview/voice', entrevistaVoz(300))->assertOk();
        $this->post('/api/calendar/interview/voice', entrevistaVoz(5))->assertStatus(422)->assertJsonFragment(['message' => 'Hoy ya hablaste 10 minutos, que es el tope del día. Puedes seguir escribiendo.']);
        Http::assertSentCount(2);
        $this->putJson('/api/calendar/interview/said', ['said' => 'cambiar el logo'])->assertOk();
        // Los tokens de la IA y la voz se guardan juntos, y volver a empezar no borra lo gastado
        $this->postJson('/api/calendar/interview/skip')->assertOk();
        $this->postJson('/api/calendar/interview')->assertOk();
        expect(CalendarInterview::first()->usage[InterviewVoice::USAGE])->toBe(600);
    });

    it('si la IA falla o no se oye nada, lo dice; lo que falló no gasta su tope', function () {
        Http::fake(['*' => Http::sequence()->push('caído', 500)->push(['text' => '  '])]);
        entrevistaEmpezar($this);
        $this->post('/api/calendar/interview/voice', entrevistaVoz(30))->assertStatus(502);
        expect(CalendarInterview::first()->usage)->toBeNull();
        $this->post('/api/calendar/interview/voice', entrevistaVoz(30))->assertStatus(422);
    });

    it('sin empezar, sin audio, con otro archivo o sin clave no entra; otro rol tampoco', function () {
        Http::fake();
        $this->post('/api/calendar/interview/voice', entrevistaVoz())->assertStatus(422);
        entrevistaEmpezar($this);
        $this->post('/api/calendar/interview/voice', ['seconds' => 3, 'for' => 'todo'])->assertStatus(422);
        $this->post('/api/calendar/interview/voice', ['for' => 'otra'] + entrevistaVoz())->assertStatus(422);
        $this->post('/api/calendar/interview/voice', entrevistaVoz(5, 'todo', 'text/plain'))->assertStatus(422);
        config(['services.openai.key' => null]);
        expect($this->getJson('/api/calendar/interview')->json('voice'))->toBeFalse();
        $this->post('/api/calendar/interview/voice', entrevistaVoz())->assertStatus(503);
        Http::assertNothingSent();
        Sanctum::actingAs(entrevistaRol('Gerente'));
        $this->post('/api/calendar/interview/voice', entrevistaVoz())->assertStatus(403);
    });

    it('si dice muchas cosas, toma 15 y avisa', function () {
        entrevistaEmpezar($this);
        $state = $this->putJson('/api/calendar/interview/said', ['said' => implode("\n", array_map(fn ($n) => "Revisar el producto {$n}", range(1, 17)))])->assertOk()->json();
        expect($state['tasks'])->toHaveCount(15)->and($state['notice'])->toContain('tomé las primeras 15');
    });
});
