<?php

use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Assistant\Actions\ActionContext;
use App\Services\Assistant\Actions\Tools\CalendarMarkTool;
use App\Services\Assistant\Tools\ToolProblem;
use App\Services\Calendar\Calendar;
use App\Services\Calendar\Readers\ReminderFacts;
use App\Services\Calendar\Rules\ReminderRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// `.109` (dueño, 2026-11-06: "arregla lo del asistente con los domingos"): lo que cae domingo se muestra el sábado (un
// pago) o el lunes (una tarea). El asistente lo encuentra por el día que le tocaba o por el que se ve, y lo marca en el que
// le tocaba (como la pantalla). En una base en memoria; los recordatorios del sistema apagados.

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

        // .250: los pagos de la semana, vacíos (solo se piden si «Pagar a las vendedoras» está encendido)
        public function weeks(array $sellerWeeks, array $closureWeeks): array
        {
            return ['sellers' => [], 'closures' => [], 'seller_payments' => []];
        }
    });
    $this->travelTo(CarbonImmutable::parse('2026-11-06 09:00:00'));
    $role = Role::forceCreate(['description' => 'Admin']);
    $this->admin = User::forceCreate(['names' => 'Admin', 'email' => 'admin@test', 'password' => 'x', 'role_id' => $role->id]);
    $calendar = app(Calendar::class);
    // Cada semana desde un domingo: el pago se adelanta al sábado; la tarea pasa al lunes
    $this->pago = 'note:' . $calendar->createNote(['title' => 'Pagar a los editores', 'date' => '2026-11-15', 'kind' => 'payment', 'repeat' => 'weekly'], $this->admin)->id;
    $this->tarea = 'note:' . $calendar->createNote(['title' => 'Revisar el depósito', 'date' => '2026-11-08', 'kind' => 'task', 'repeat' => 'weekly'], $this->admin)->id;
    $this->tool = app(CalendarMarkTool::class);
    $this->ctx = new ActionContext($this->admin, null, [], CarbonImmutable::now());
});

$args = fn (array $over) => $over + ['clave' => null, 'texto' => null, 'estado' => 'hecho', 'nota' => null];

describe('El asistente marca lo que se corrió por un domingo', function () use ($args) {
    it('un pago del domingo 15: lo encuentra por su día y por el sábado 14 en que se muestra', function () use ($args) {
        foreach (['2026-11-15', '2026-11-14'] as $fecha) {
            $p = $this->tool->propose($args(['clave' => $this->pago, 'fecha' => $fecha]), $this->ctx);
            expect($p->payload)->toMatchArray(['item_key' => $this->pago, 'due' => '2026-11-15', 'status' => 'done', 'title' => 'Pagar a los editores']);
        }
    });

    it('una tarea del domingo 8: la encuentra por su día y por el lunes 9 en que se muestra, también por sus palabras', function () use ($args) {
        foreach (['2026-11-08', '2026-11-09'] as $fecha) {
            expect($this->tool->propose($args(['clave' => $this->tarea, 'fecha' => $fecha]), $this->ctx)->payload)->toMatchArray(['item_key' => $this->tarea, 'due' => '2026-11-08']);
        }
        expect($this->tool->propose($args(['texto' => 'deposito', 'fecha' => '2026-11-08']), $this->ctx)->payload['item_key'])->toBe($this->tarea);
    });

    it('lo marca en el día que le tocaba, como la pantalla', function () use ($args) {
        $p = $this->tool->propose($args(['clave' => $this->pago, 'fecha' => '2026-11-14', 'nota' => 'pagado por Zelle']), $this->ctx);
        $this->tool->execute($p->payload, $this->ctx);

        $mark = DB::table('calendar_marks')->first();
        expect((array) $mark)->toMatchArray(['item_key' => $this->pago, 'status' => 'done', 'note' => 'pagado por Zelle', 'source' => 'assistant']);
        expect(substr($mark->occurs_on, 0, 10))->toBe('2026-11-15');
        expect(fn () => $this->tool->propose($args(['clave' => $this->pago, 'fecha' => '2026-11-15']), $this->ctx))->toThrow(ToolProblem::class, 'Eso ya está hecho.');
    });

    it('lo de los días de al lado no se confunde: el lunes 16 no tiene el pago del domingo 15', function () use ($args) {
        expect(fn () => $this->tool->propose($args(['clave' => $this->pago, 'fecha' => '2026-11-16']), $this->ctx))
            ->toThrow(ToolProblem::class, 'Esa clave no está ese día.');
        expect(fn () => $this->tool->propose($args(['clave' => $this->pago, 'fecha' => '2026-11-20']), $this->ctx))
            ->toThrow(ToolProblem::class, 'Ese día no hay nada en el calendario.');
    });
});

// Revisión del ajuste del dueño (15/12/2026, «Tu día» no sale los feriados): un feriado corre las cosas hasta 3 días (el pago
// del 25/12 sale el 23/12, el del 1/1 el 30/12, la tarea del jueves 24 el sábado 26). El asistente las encuentra igual, por el
// día que les tocaba o por el que se muestran, y las marca en el que les tocaba.
describe('El asistente marca lo que se corrió por un feriado', function () use ($args) {
    beforeEach(function () {
        Setting::set(\App\Services\Business\Holidays::SETTING, ['2026-12-24', '2026-12-25', '2026-12-31', '2027-01-01']);
        \App\Services\Business\Holidays::forget();
        $calendar = app(Calendar::class);
        $this->alquiler = 'note:' . $calendar->createNote(['title' => 'Pagar el alquiler', 'date' => '2026-11-25', 'kind' => 'payment', 'repeat' => 'monthly'], $this->admin)->id;
        $this->luz = 'note:' . $calendar->createNote(['title' => 'Pagar la luz', 'date' => '2026-12-01', 'kind' => 'payment', 'repeat' => 'monthly'], $this->admin)->id;
        $this->jueves = 'note:' . $calendar->createNote(['title' => 'Contar la caja', 'date' => '2026-12-03', 'kind' => 'task', 'repeat' => 'weekly'], $this->admin)->id;
        $this->travelTo(CarbonImmutable::parse('2026-12-21 09:00:00'));
        Calendar::forgetToday();
        $this->ctx = new ActionContext($this->admin, null, [], CarbonImmutable::now());
    });

    afterEach(fn () => \App\Services\Business\Holidays::forget());

    it('el pago del 25/12 (sale el 23/12) y el del 1/1 (sale el 30/12): por su día y por el día en que se muestran', function () use ($args) {
        foreach (['2026-12-25', '2026-12-23'] as $fecha) {
            expect($this->tool->propose($args(['clave' => $this->alquiler, 'fecha' => $fecha]), $this->ctx)->payload)->toMatchArray(['item_key' => $this->alquiler, 'due' => '2026-12-25']);
        }
        foreach (['2027-01-01', '2026-12-30'] as $fecha) {
            expect($this->tool->propose($args(['clave' => $this->luz, 'fecha' => $fecha]), $this->ctx)->payload)->toMatchArray(['item_key' => $this->luz, 'due' => '2027-01-01']);
        }
    });

    it('la tarea del jueves 24 (pasa al sábado 26): la encuentra y la marca en el día que le tocaba', function () use ($args) {
        foreach (['2026-12-24', '2026-12-26'] as $fecha) {
            expect($this->tool->propose($args(['clave' => $this->jueves, 'fecha' => $fecha]), $this->ctx)->payload)->toMatchArray(['item_key' => $this->jueves, 'due' => '2026-12-24']);
        }
        $p = $this->tool->propose($args(['texto' => 'contar caja', 'fecha' => '2026-12-26']), $this->ctx);
        $this->tool->execute($p->payload, $this->ctx);
        expect(substr(DB::table('calendar_marks')->where('item_key', $this->jueves)->value('occurs_on'), 0, 10))->toBe('2026-12-24');
    });
});

describe('Lo que se tilda solo con los pagos (.250)', function () use ($args) {
    beforeEach(function () {
        Setting::set('calendar', ['started_on' => '2026-11-01', 'rules' => ['sellers_pay' => ['on' => true]] + array_map(fn () => ['on' => false], ReminderRules::RULES)]);
    });

    it('«Pagar a las vendedoras» no lo marca como hecho: se tilda solo con «Registrar pago»; descartarla sí', function () use ($args) {
        expect(fn () => $this->tool->propose($args(['clave' => 'rule:sellers_pay', 'fecha' => '2026-11-09']), $this->ctx))
            ->toThrow(ToolProblem::class, '«Pagar a las vendedoras» se tilda solo cuando registras los pagos con «Registrar pago» en «Tu día». Puedo descartarla si quieres.');
        expect(fn () => $this->tool->propose($args(['texto' => 'pagar a las vendedoras', 'fecha' => '2026-11-09']), $this->ctx))
            ->toThrow(ToolProblem::class, 'se tilda solo cuando registras los pagos');

        $p = $this->tool->propose($args(['clave' => 'rule:sellers_pay', 'fecha' => '2026-11-09', 'estado' => 'descartado']), $this->ctx);
        expect($p->payload)->toMatchArray(['item_key' => 'rule:sellers_pay', 'due' => '2026-11-09', 'status' => 'dismissed']);
    });
});
