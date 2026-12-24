<?php

use App\Models\CalendarDay;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Business\Holidays;
use App\Services\Calendar\Readers\ReminderFacts;
use App\Services\Calendar\Rules\ReminderRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// Ajuste del dueño (15/12/2026, por el chat): «Tu día» NO sale los feriados (24/12, 25/12, 31/12 y 01/01, la lista
// «business.holidays» de la n8n-6): ni la rutina, ni el bloque de Meta Ads, ni los pagos; y la racha no se corta. Un feriado
// es como un domingo: lo de todos los días no sale, un pago se adelanta al día de trabajo anterior y una tarea o una revisión
// pasa al siguiente. En una base en memoria; encendidos solo «Revisar la tasa» (rutina), «Revisar el análisis de campañas»
// (Meta Ads) y «Poner las metas» (el último día hábil del mes), más un gasto fijo y las notas del dueño.

const FTD_FERIADOS = ['2026-12-24', '2026-12-25', '2026-12-31', '2027-01-01'];

beforeEach(function () {
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
    Schema::create('users', fn ($t) => [$t->id(), $t->string('names'), $t->string('surnames')->default(''), $t->string('phone')->default(''), $t->string('address')->default(''), $t->string('email')->unique(),
        $t->string('password'), $t->unsignedBigInteger('role_id')->nullable(), $t->timestamps()]);
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('recurring_expenses', fn ($t) => [$t->id(), $t->boolean('is_active')->default(true), $t->timestamps()]);
    (require database_path('migrations/2026_10_29_300000_create_calendar_tables.php'))->up();
    (require database_path('migrations/2026_11_10_100000_add_repeat_days_to_calendar_notes.php'))->up();
    (require database_path('migrations/2026_11_06_100000_create_calendar_item_plans_table.php'))->up();
    (require database_path('migrations/2026_12_24_150000_create_calendar_day_plans_table.php'))->up();
    (require database_path('migrations/2026_12_25_100000_create_calendar_hours_tables.php'))->up();
    (require database_path('migrations/2026_11_06_200000_create_calendar_timers_and_days_tables.php'))->up();

    $rules = array_map(fn () => ['on' => false], ReminderRules::RULES);
    foreach (['rate', 'meta_analysis', 'goals_month'] as $k) {
        $rules[$k] = ['on' => true];
    }
    Setting::set('calendar', ['started_on' => '2026-12-01', 'rules' => $rules]);
    Setting::set(Holidays::SETTING, FTD_FERIADOS);
    Holidays::forget();

    // Un gasto fijo cada mes: el alquiler el 25 y el internet el 1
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
            $due = fn (string $d) => ['due_date' => $d, 'amount' => 100.0, 'currency' => 'USD', 'amount_usd' => 100.0, 'paid' => false];

            return [
                ['id' => 1, 'name' => 'Alquiler', 'category' => null, 'frequency' => 'monthly', 'schedule' => 'Cada mes, el día 25',
                    'dues' => array_values(array_filter([$due('2026-12-25')], fn ($d) => $d['due_date'] <= $until->toDateString()))],
                ['id' => 2, 'name' => 'Internet', 'category' => null, 'frequency' => 'monthly', 'schedule' => 'Cada mes, el día 1',
                    'dues' => array_values(array_filter([$due('2027-01-01')], fn ($d) => $d['due_date'] <= $until->toDateString()))],
            ];
        }
    });
    $this->travelTo(CarbonImmutable::parse('2026-12-15 09:00:00'));
    $role = Role::forceCreate(['description' => 'Admin']);
    Sanctum::actingAs(User::forceCreate(['names' => 'Admin', 'email' => 'admin@test', 'password' => 'x', 'role_id' => $role->id]));

    // Las notas del dueño: todos los días, un pago los jueves, una tarea cada mes el 25 y una de un solo día el 24
    $nota = fn (array $f) => $this->postJson('/api/calendar/notes', $f + ['minutes' => 10])->assertCreated()->json('id');
    $this->diaria = $nota(['title' => 'Mirar los pedidos', 'date' => '2026-12-15', 'kind' => 'task', 'repeat' => 'daily']);
    $this->jueves = $nota(['title' => 'Pagar al motorizado fijo', 'date' => '2026-12-17', 'kind' => 'payment', 'repeat' => 'weekly', 'repeat_days' => [4]]);
    $this->mensual = $nota(['title' => 'Revisar los proveedores', 'date' => '2026-11-25', 'kind' => 'task', 'repeat' => 'monthly']);
    $this->unDia = $nota(['title' => 'Llamar a la familia', 'date' => '2026-12-24', 'kind' => 'task', 'repeat' => 'none']);
});

afterEach(fn () => Holidays::forget());

/** «Tu día» de ese día a las 9 de la mañana: [lo de hoy por item_key => fecha que le tocaba, si es feriado, la racha]. */
function ftdDia($test, string $day): array
{
    $test->travelTo(CarbonImmutable::parse("{$day} 09:00:00"));
    $r = $test->getJson('/api/calendar/today?fresh=1')->assertOk()->json();
    $items = [];
    foreach ($r['items'] as $i) {
        $items[$i['item_key']] = $i['due_date'];
    }
    ksort($items);

    return ['items' => $items, 'holiday' => $r['holiday'], 'streak' => $r['score']['streak'], 'raw' => $r];
}

describe('«Tu día» los feriados', function () {
    it('un día normal sale todo: la rutina, Meta Ads, las notas y lo que se corrió del feriado de mañana', function () {
        $d = ftdDia($this, '2026-12-23'); // miércoles
        expect($d['holiday'])->toBeFalse()
            ->and($d['items'])->toBe([
                'expense:1' => '2026-12-25',                 // el alquiler del viernes 25 (feriado) se adelanta al miércoles 23 (el 24 también es feriado)
                "note:{$this->diaria}" => '2026-12-23',
                "note:{$this->jueves}" => '2026-12-24',      // el pago del jueves 24 (feriado) se adelanta al miércoles 23
                'rule:meta_analysis' => '2026-12-23',
                'rule:rate' => '2026-12-23',
            ]);
        $pago = collect($d['raw']['items'])->firstWhere('item_key', "note:{$this->jueves}");
        expect($pago['text'])->toContain('El 24/12 es feriado: se adelantó al miércoles 23/12.');
    });

    it('el feriado no sale nada: ni la rutina, ni Meta Ads, ni los pagos (solo la nota que el dueño puso él para ese día)', function () {
        foreach (['2026-12-24', '2026-12-25'] as $day) {
            $d = ftdDia($this, $day);
            expect($d['holiday'])->toBeTrue()
                ->and($d['items'])->toBe($day === '2026-12-24' ? ["note:{$this->unDia}" => '2026-12-24'] : []);
        }
        // lo que quedó sin hacer antes se ve como atrasado (como un domingo): el pago del jueves 17, lo que se adelantó al 23 y la nota del 24
        $atrasado = array_map(fn ($i) => "{$i['item_key']} {$i['due_date']} → {$i['date']}", ftdDia($this, '2026-12-25')['raw']['overdue']);
        expect($atrasado)->toBe(["note:{$this->jueves} 2026-12-17 → 2026-12-17", "expense:1 2026-12-25 → 2026-12-23",
            "note:{$this->jueves} 2026-12-24 → 2026-12-23", "note:{$this->unDia} 2026-12-24 → 2026-12-24"]);
    });

    it('la tarea del feriado pasa al siguiente día de trabajo; el 31 y el 1 los pagos y las metas se adelantan al 30', function () {
        $sab = ftdDia($this, '2026-12-26'); // sábado
        expect($sab['holiday'])->toBeFalse()
            ->and($sab['items'])->toBe([
                "note:{$this->diaria}" => '2026-12-26',
                "note:{$this->mensual}" => '2026-12-25',     // la tarea del 25 (feriado) pasa al sábado 26
                'rule:meta_analysis' => '2026-12-26',
                'rule:rate' => '2026-12-26',
            ]);
        $tarea = collect($sab['raw']['items'])->firstWhere('item_key', "note:{$this->mensual}");
        expect($tarea['text'])->toContain('El 25/12 es feriado: pasó al sábado 26/12.');

        $d30 = ftdDia($this, '2026-12-30'); // miércoles
        expect($d30['items'])->toBe([
            'expense:2' => '2027-01-01',                     // el internet del 1/1 (feriado; el 31 también) se adelanta al 30
            "note:{$this->diaria}" => '2026-12-30',
            "note:{$this->jueves}" => '2026-12-31',          // el pago del jueves 31 (feriado) se adelanta al miércoles 30
            'rule:goals_month' => '2026-12-30',              // el último día hábil de diciembre es el 30
            'rule:meta_analysis' => '2026-12-30',
            'rule:rate' => '2026-12-30',
        ]);
        expect(ftdDia($this, '2026-12-31')['items'])->toBe([])
            ->and(ftdDia($this, '2027-01-01')['items'])->toBe([])
            ->and(ftdDia($this, '2027-01-02')['items'])->toHaveKeys(['rule:rate', 'rule:meta_analysis', "note:{$this->diaria}"]);
    });

    it('el domingo sigue como siempre (no es feriado: «Es domingo»)', function () {
        $d = ftdDia($this, '2026-12-27');
        expect($d['holiday'])->toBeFalse()->and($d['items'])->toBe([]);
        // y el jueves 17 (sin feriado) el pago sale su día
        expect(ftdDia($this, '2026-12-17')['items'])->toHaveKey("note:{$this->jueves}", '2026-12-17');
    });

    it('la racha no se corta con los feriados', function () {
        foreach (['2026-12-22', '2026-12-23'] as $day) {
            CalendarDay::create(['date' => $day, 'total' => 3, 'done' => 3, 'timed' => 0, 'on_time' => 0, 'all_done_at' => "{$day} 18:00:00"]);
        }
        expect(ftdDia($this, '2026-12-24')['streak'])->toBe(2)
            ->and(ftdDia($this, '2026-12-26')['streak'])->toBe(2);
    });

    it('el mes que pide la pantalla dice cuáles días son feriados', function () {
        $r = $this->getJson('/api/calendar?from=2026-12-21&to=2027-01-03')->assertOk()->json();
        expect($r['holidays'])->toBe(FTD_FERIADOS)
            ->and($r['days']['2026-12-24'])->toHaveCount(1)  // solo la nota de un solo día
            ->and($r['days']['2026-12-31'])->toBe([]);
    });
});
