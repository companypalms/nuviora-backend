<?php

use App\Models\CalendarMark;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Calendar\Rules\ReminderRules;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

// .250 (dinero-13 = calendario-6, dueño 14/12/2026): «Pagar a las vendedoras» y «Pagar la comisión del líder de
// editores» se tildan solas cuando cada persona tiene su pago registrado. A mano ya no se tildan (ni con la casilla, ni por
// la API, ni con el asistente): «Descartar hoy» sí. Las demás tareas siguen igual. En la base en memoria.

beforeEach(function () {
    Schema::create('roles', fn ($t) => [$t->id(), $t->string('description'), $t->timestamps()]);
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
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    (require database_path('migrations/2026_10_29_300000_create_calendar_tables.php'))->up();
    (require database_path('migrations/2026_11_06_100000_create_calendar_item_plans_table.php'))->up();
    (require database_path('migrations/2026_12_24_150000_create_calendar_day_plans_table.php'))->up();
    (require database_path('migrations/2026_12_25_100000_create_calendar_hours_tables.php'))->up();
    (require database_path('migrations/2026_11_06_200000_create_calendar_timers_and_days_tables.php'))->up();

    Setting::set('calendar', ['started_on' => '2026-11-01', 'rules' => array_map(fn () => ['on' => true], ReminderRules::RULES)]);
    $this->travelTo(CarbonImmutable::parse('2026-12-14 09:00:00'));
    $role = Role::forceCreate(['description' => 'Admin']);
    Sanctum::actingAs(User::forceCreate(['names' => 'Dueño', 'email' => 'admin@test', 'password' => 'x', 'role_id' => $role->id]));
    $this->marcar = fn (string $key, string $due, string $status) => $this->postJson('/api/calendar/marks', ['item_key' => $key, 'due_date' => $due, 'status' => $status]);
});

describe('Las tareas de pago al equipo se tildan solas', function () {
    it('«Pagar a las vendedoras» no se marca como hecha a mano', function () {
        ($this->marcar)('rule:sellers_pay', '2026-12-14', 'done')->assertStatus(422)
            ->assertJson(['message' => 'Esto se tilda solo cuando registras los pagos: usa «Registrar pago».']);
        expect(CalendarMark::count())->toBe(0);
    });

    it('«Pagar la comisión del líder de editores» tampoco', function () {
        ($this->marcar)('rule:editor_leader_pay', '2026-12-15', 'done')->assertStatus(422)
            ->assertJson(['message' => 'Esto se tilda solo cuando registras los pagos: usa «Registrar pago».']);
        expect(CalendarMark::count())->toBe(0);
    });

    it('«Descartar hoy» sí, y la marca queda', function () {
        ($this->marcar)('rule:sellers_pay', '2026-12-14', 'dismissed')->assertOk();
        expect(CalendarMark::sole()->only(['item_key', 'status']))->toBe(['item_key' => 'rule:sellers_pay', 'status' => 'dismissed']);
    });

    it('las demás tareas se siguen tildando a mano', function () {
        ($this->marcar)('rule:rate', '2026-12-14', 'done')->assertOk();
        expect(CalendarMark::sole()->status)->toBe('done');
    });
});
