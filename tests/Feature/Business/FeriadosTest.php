<?php

use App\Models\Setting;
use App\Models\User;
use App\Services\Business\Holidays;
use App\Services\Clients\DeliveryQuestion;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\HoldRelease;
use App\Services\Inventory\StockCounts;
use App\Services\Inventory\Watch\TheftAlarms;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// n8n-6 · Los feriados (dueño, 15/12/2026, por el chat: «No voy a trabajar ninguno de los 4 días de los feriados que tocan, es
// decir, ni 24, ni 25, ni 31, ni primero»): una sola lista en el sistema (el ajuste «business.holidays», que siembra la
// migración) y nada de lo que depende de «hoy se trabaja» castiga a nadie esos días. En una base en memoria.
// Diciembre 2026: mié 23, jue 24, vie 25, sáb 26, dom 27, lun 28; jue 31; enero 2027: vie 1, sáb 2.

const FERIADOS_DIC = ['2026-12-24', '2026-12-25', '2026-12-31', '2027-01-01'];
const MIGRACION_FERIADOS = 'migrations/2026_12_15_140000_seed_business_holidays.php';

beforeEach(function () {
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('inventory_audit_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('action'), $t->string('entity_type'),
        $t->unsignedBigInteger('entity_id')->nullable(), $t->json('before')->nullable(), $t->json('after')->nullable(), $t->text('reason')->nullable(), $t->timestamp('created_at')->nullable()]);
    Schema::create('users', fn ($t) => [$t->id(), $t->string('names'), $t->string('surnames')->default(''), $t->string('phone')->default(''),
        $t->string('address')->default(''), $t->string('email')->nullable(), $t->string('password')->default('x'),
        $t->unsignedBigInteger('role_id')->nullable(), $t->timestamp('deactivated_at')->nullable(), $t->boolean('agency_is_working')->nullable(),
        $t->time('agency_works_from')->nullable(), $t->time('agency_works_until')->nullable(), $t->json('agency_schedule')->nullable(), $t->timestamps()]);
});

afterEach(fn () => Carbon::setTestNow());

function feriadosSembrados(): void
{
    (require database_path(MIGRACION_FERIADOS))->up();
    Holidays::forget();
}

/** Una agencia de lunes a sábado de 9:00 a 19:00 (el domingo no trabaja), o sin horario. */
function agenciaFeriados(bool $conHorario = true): User
{
    return User::forceCreate(['names' => 'PYP', 'email' => 'pyp' . random_int(1, 99999) . '@x',
        'agency_schedule' => $conHorario ? array_fill_keys(range(1, 6), ['09:00', '19:00']) + [7 => null] : null]);
}

describe('la lista de feriados', function () {
    it('la migración siembra los 4 días que el dueño no trabaja, con su auditoría', function () {
        feriadosSembrados();

        expect(Holidays::dates())->toBe(FERIADOS_DIC)
            ->and(Setting::get(Holidays::SETTING))->toBe(FERIADOS_DIC);
        $log = DB::table('inventory_audit_logs')->sole();
        expect($log->action)->toBe('holidays_set')->and($log->entity_type)->toBe('setting')->and($log->user_id)->toBeNull()
            ->and(json_decode($log->before, true))->toBe(['dates' => []])
            ->and(json_decode($log->after, true))->toBe(['dates' => FERIADOS_DIC])
            ->and($log->reason)->toContain('ni 24, ni 25, ni 31, ni primero');
    });

    it('correrla otra vez no cambia nada; una lista que ya existe (puesta a mano) no se toca', function () {
        feriadosSembrados();
        feriadosSembrados();
        expect(DB::table('inventory_audit_logs')->count())->toBe(1)->and(Holidays::dates())->toBe(FERIADOS_DIC);

        DB::table('settings')->where('key', Holidays::SETTING)->update(['value' => json_encode(['2026-12-24'])]);
        feriadosSembrados();
        expect(Holidays::dates())->toBe(['2026-12-24'])->and(DB::table('inventory_audit_logs')->count())->toBe(1);
    });

    it('volver atrás la quita solo si sigue siendo la que puso la migración', function () {
        feriadosSembrados();
        (require database_path(MIGRACION_FERIADOS))->down();
        Holidays::forget();
        expect(Holidays::dates())->toBe([])->and(DB::table('settings')->where('key', Holidays::SETTING)->exists())->toBeFalse();

        feriadosSembrados();
        Setting::set(Holidays::SETTING, ['2026-12-24', '2026-12-25']); // alguien la cambió a mano
        (require database_path(MIGRACION_FERIADOS))->down();
        Holidays::forget();
        expect(Holidays::dates())->toBe(['2026-12-24', '2026-12-25']);
    });

    it('el día es el de Venezuela; lo que no es una fecha no cuenta; sin la tabla o sin el ajuste, no hay feriados', function () {
        expect(Holidays::dates())->toBe([])->and(Holidays::isHoliday('2026-12-24'))->toBeFalse();

        Setting::set(Holidays::SETTING, ['2027-01-01', 'navidad', '2026-12-24', '2026-12-24', '2026-02-30', 7, '2026-12-25 00:00']);
        Holidays::forget();
        expect(Holidays::dates())->toBe(['2026-12-24', '2027-01-01'])
            ->and(Holidays::isHoliday(Carbon::parse('2026-12-24 00:00')))->toBeTrue()
            ->and(Holidays::isHoliday(Carbon::parse('2026-12-23 23:59')))->toBeFalse()
            ->and(Holidays::isHoliday(Carbon::parse('2026-12-24 03:30', 'UTC')))->toBeFalse() // 23:30 del 23 en Venezuela
            ->and(Holidays::isHoliday('2027-01-01'))->toBeTrue();

        Schema::drop('settings');
        Holidays::forget();
        app()->forgetInstance('schema-check:settings');
        expect(Holidays::dates())->toBe([]);
    });
});

describe('lo que depende de «hoy se trabaja» no castiga a nadie un feriado', function () {
    beforeEach(fn () => feriadosSembrados());

    it('«¿Te lo entregaron?» no sale un feriado (como n8n): espera al siguiente día de trabajo', function () {
        expect(DeliveryQuestion::windowToday(null, Carbon::parse('2026-12-23 10:00')))->toBe([8.0, 19.0]);
        foreach (FERIADOS_DIC as $d) {
            expect(DeliveryQuestion::windowToday(null, Carbon::parse("{$d} 10:00")))->toBeNull()
                ->and(DeliveryQuestion::windowToday(agenciaFeriados(), Carbon::parse("{$d} 10:00")))->toBeNull();
        }
        expect(DeliveryQuestion::windowToday(agenciaFeriados(), Carbon::parse('2026-12-26 10:00')))->toBe([9.0, 19.0]);
    });

    it('«Por devolver»: el plazo salta el feriado (lo que salió el 23 de noche vence el sábado 26 al cierre)', function () {
        $pyp = agenciaFeriados();
        expect(CustodyCases::dueAt($pyp, Carbon::parse('2026-12-23 10:00'))->format('Y-m-d H:i'))->toBe('2026-12-23 19:00')
            ->and(CustodyCases::dueAt($pyp, Carbon::parse('2026-12-23 20:00'))->format('Y-m-d H:i'))->toBe('2026-12-26 19:00')
            ->and(CustodyCases::dueAt($pyp, Carbon::parse('2026-12-30 19:30'))->format('Y-m-d H:i'))->toBe('2027-01-02 19:00');
        // La última hora: 2 horas después de abrir el siguiente día de trabajo (no el 24)
        expect(CustodyCases::returnDue($pyp, Carbon::parse('2026-12-23 10:00'), Carbon::parse('2026-12-23 17:30'))->format('Y-m-d H:i'))->toBe('2026-12-26 11:00');
        // Sin horario: el feriado tampoco cuenta (nadie trabaja)
        $sinHorario = agenciaFeriados(false);
        expect(CustodyCases::dueAt($sinHorario, Carbon::parse('2026-12-24 10:00'))->format('Y-m-d H:i'))->toBe('2026-12-26 23:59')
            ->and(CustodyCases::dueAt($sinHorario, Carbon::parse('2026-12-23 10:00'))->format('Y-m-d H:i'))->toBe('2026-12-23 23:59');
    });

    it('los recordatorios de cada hora a la agencia (por devolver y conteos) no salen un feriado', function () {
        $pyp = agenciaFeriados();
        $sinHorario = agenciaFeriados(false);
        $custodia = fn (User $a, string $at) => (fn () => $this->worksNow($a, Carbon::parse($at)))->call(app(CustodyCases::class));
        $conteos = fn (User $a, string $at) => (fn () => $this->worksNow($a, Carbon::parse($at)))->call(app(StockCounts::class));
        foreach ([$custodia, $conteos] as $trabaja) {
            expect($trabaja($pyp, '2026-12-23 10:00'))->toBeTrue()
                ->and($trabaja($pyp, '2026-12-24 10:00'))->toBeFalse()
                ->and($trabaja($pyp, '2027-01-01 10:00'))->toBeFalse()
                ->and($trabaja($sinHorario, '2026-12-25 10:00'))->toBeFalse()
                ->and($trabaja($sinHorario, '2026-12-26 10:00'))->toBeTrue();
        }
    });

    it('«N pedidos siguen en la calle» de «Tu día»: un feriado es día libre de todas las agencias', function () {
        Carbon::setTestNow('2026-12-24 10:00');
        expect(HoldRelease::restToday(agenciaFeriados()))->toBeTrue()
            ->and(HoldRelease::restToday(agenciaFeriados(false)))->toBeTrue()
            ->and(HoldRelease::restToday(null))->toBeTrue();
        Carbon::setTestNow('2026-12-26 10:00');
        expect(HoldRelease::restToday(agenciaFeriados()))->toBeFalse()
            ->and(HoldRelease::restToday(agenciaFeriados(false)))->toBeFalse();
    });

    it('la alarma de «Asignar a agencia» no cuenta las horas de los feriados', function () {
        $horas = new ReflectionMethod(TheftAlarms::class, 'hoursWithoutRestDays');
        Carbon::setTestNow('2026-12-26 10:00');
        // 23/12 de 10:00 a 24:00 (14 h) + 26/12 de 00:00 a 10:00 (10 h); el 24 y el 25 no cuentan
        expect($horas->invoke(null, Carbon::parse('2026-12-23 10:00'), null))->toBe(24.0)
            ->and($horas->invoke(null, Carbon::parse('2026-12-23 10:00'), array_fill_keys(range(1, 6), ['09:00', '19:00']) + [7 => null]))->toBe(24.0);
        Setting::set(Holidays::SETTING, []);
        Holidays::forget();
        expect($horas->invoke(null, Carbon::parse('2026-12-23 10:00'), null))->toBe(72.0); // sin feriados, como antes
    });

    it('el conteo del sábado vence al abrir el siguiente día de trabajo, sin contar un feriado', function () {
        Setting::set(Holidays::SETTING, array_merge(FERIADOS_DIC, ['2026-12-28'])); // un lunes feriado, para probarlo
        Holidays::forget();
        [$abre, $vence] = StockCounts::weeklyWindow(agenciaFeriados(), Carbon::parse('2026-12-26 12:00'));
        expect($abre->format('Y-m-d H:i'))->toBe('2026-12-26 19:00')->and($vence->format('Y-m-d H:i'))->toBe('2026-12-29 09:00');
    });
});
