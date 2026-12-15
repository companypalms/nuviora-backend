<?php

use App\Models\MetaSyncLog;
use App\Models\Setting;
use App\Services\Meta\RecheckWatch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// .233 (meta-ads-1; dueño, 14/12/2026: "relectura a las 4:10 (domingos 4:40), espera su turno y avisa en «Tu día» si no
// corrió"). Qué relecturas tocaban y cuáles no terminaron bien, en hora de Venezuela. Diciembre de 2026: martes 15,
// domingo 20, lunes 21.

beforeEach(function () {
    Schema::create('settings', function ($t) {
        $t->id();
        $t->string('key')->unique();
        $t->text('value')->nullable();
        $t->timestamps();
    });
    Schema::create('meta_connections', function ($t) {
        $t->id();
        $t->string('name');
        $t->timestamps();
    });
    Schema::create('meta_ad_accounts', function ($t) {
        $t->id();
        $t->unsignedBigInteger('meta_connection_id');
        $t->string('meta_id');
        $t->boolean('is_active')->default(false);
        $t->timestamps();
    });
    Schema::create('meta_sync_logs', function ($t) {
        $t->id();
        $t->unsignedBigInteger('meta_connection_id');
        $t->string('kind', 16);
        $t->unsignedBigInteger('requested_by')->nullable();
        $t->timestamp('started_at')->nullable();
        $t->timestamp('finished_at')->nullable();
        $t->string('status', 16)->default('running');
        $t->string('error_kind', 24)->nullable();
        $t->text('error')->nullable();
        $t->unsignedInteger('records')->default(0);
        $t->unsignedInteger('calls')->default(0);
        $t->json('details')->nullable();
        $t->timestamps();
    });
    DB::table('meta_connections')->insert(['id' => 1, 'name' => 'BM 1', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('meta_ad_accounts')->insert(['meta_connection_id' => 1, 'meta_id' => '111', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    Setting::set(RecheckWatch::SETTING, '2026-12-15');
});

/** Una relectura de la conexión 1 ("2026-12-15 04:10", en hora de Venezuela). */
function watchRow(string $startedAt, int $days, string $status, ?string $error = null, string $kind = 'recheck', int $connection = 1): void
{
    MetaSyncLog::create(['meta_connection_id' => $connection, 'kind' => $kind, 'status' => $status, 'error' => $error,
        'started_at' => CarbonImmutable::parse($startedAt, 'America/Caracas'), 'details' => ['options' => ['days' => $days]]]);
}

function watchAt(string $now): array
{
    return app(RecheckWatch::class)->missing(CarbonImmutable::parse($now, 'America/Caracas'));
}

it('sin la relectura de hoy, ya pasadas las 5:00, avisa que no corrió', function () {
    expect(watchAt('2026-12-15 09:00'))->toBe([
        ['connection' => 'BM 1', 'date' => '2026-12-15', 'days' => 7, 'state' => 'missing', 'error' => null],
    ]);
});

it('con una relectura «ok» de hoy no avisa nada; una lectura normal o la de otra conexión no cuentan', function () {
    watchRow('2026-12-15 04:10', 7, 'ok', null, 'scheduled');
    watchRow('2026-12-15 04:10', 7, 'ok', null, 'recheck', 2);
    expect(watchAt('2026-12-15 09:00'))->toHaveCount(1);

    watchRow('2026-12-15 04:10', 7, 'ok');
    expect(watchAt('2026-12-15 09:00'))->toBe([]);
});

it('si quedó a medias o falló, lo dice con su error', function () {
    watchRow('2026-12-15 04:10', 7, 'partial', 'Se frenó al 80 % del límite de Meta; sigue en la próxima vuelta.');
    expect(watchAt('2026-12-15 09:00'))->toBe([
        ['connection' => 'BM 1', 'date' => '2026-12-15', 'days' => 7, 'state' => 'partial', 'error' => 'Se frenó al 80 % del límite de Meta; sigue en la próxima vuelta.'],
    ]);

    MetaSyncLog::query()->update(['status' => 'error', 'error' => 'El token venció.']);
    expect(watchAt('2026-12-15 09:00')[0])->toMatchArray(['state' => 'error', 'error' => 'El token venció.']);
});

it('antes de las 5:00 mira la de ayer', function () {
    expect(watchAt('2026-12-16 03:00'))->toBe([
        ['connection' => 'BM 1', 'date' => '2026-12-15', 'days' => 7, 'state' => 'missing', 'error' => null],
    ]);
    watchRow('2026-12-15 04:12', 7, 'ok');
    expect(watchAt('2026-12-16 03:00'))->toBe([]);
});

it('una que todavía corre no avisa; una «corriendo» de 20 minutos o más se interrumpió', function () {
    watchRow('2026-12-15 04:50', 7, 'running');
    expect(watchAt('2026-12-15 05:05'))->toBe([]);

    MetaSyncLog::query()->update(['started_at' => CarbonImmutable::parse('2026-12-15 04:10', 'America/Caracas')]);
    expect(watchAt('2026-12-15 05:05'))->toBe([
        ['connection' => 'BM 1', 'date' => '2026-12-15', 'days' => 7, 'state' => 'error', 'error' => 'Se interrumpió.'],
    ]);
});

it('una relectura de antes de las 4:00 no es la de la madrugada', function () {
    watchRow('2026-12-15 03:30', 7, 'ok');
    expect(watchAt('2026-12-15 09:00'))->toHaveCount(1);
});

it('el lunes mira también todo el día lo del domingo: la de 30 días', function () {
    watchRow('2026-12-21 04:10', 7, 'ok');
    watchRow('2026-12-20 04:10', 7, 'ok');
    expect(watchAt('2026-12-21 08:00'))->toBe([
        ['connection' => 'BM 1', 'date' => '2026-12-20', 'days' => 30, 'state' => 'missing', 'error' => null],
    ]);
});

it('el lunes mira también todo el día lo del domingo: la de 7 días (antes se perdía)', function () {
    watchRow('2026-12-21 04:10', 7, 'ok');
    watchRow('2026-12-20 04:40', 30, 'ok');
    expect(watchAt('2026-12-21 08:00'))->toBe([
        ['connection' => 'BM 1', 'date' => '2026-12-20', 'days' => 7, 'state' => 'missing', 'error' => null],
    ]);
    // Antes de las 5:00 del lunes, la de ayer es la del domingo: no se repite
    expect(watchAt('2026-12-21 03:00'))->toBe([
        ['connection' => 'BM 1', 'date' => '2026-12-20', 'days' => 7, 'state' => 'missing', 'error' => null],
    ]);
});

it('revisión del 15/12/2026: el día después de uno o varios feriados mira también, todo el día, la de cada feriado (como el lunes la del domingo)', function () {
    $feriados = ['2026-12-24', '2026-12-25', '2026-12-31', '2027-01-01'];
    Setting::set(\App\Services\Business\Holidays::SETTING, $feriados);
    \App\Services\Business\Holidays::forget();
    watchRow('2026-12-26 04:10', 7, 'ok');
    watchRow('2026-12-25 04:10', 7, 'ok');
    // la del 24 falló: «Tu día» no sale el 24 ni el 25, así que lo dice el sábado 26 (antes no salía nunca)
    watchRow('2026-12-24 04:10', 7, 'error', 'El token venció.');
    expect(watchAt('2026-12-26 08:00'))->toBe([
        ['connection' => 'BM 1', 'date' => '2026-12-24', 'days' => 7, 'state' => 'error', 'error' => 'El token venció.'],
    ]);
    // el sábado 2/1 mira la del 31/12 y la del 1/1 (y la suya)
    expect(array_column(watchAt('2027-01-02 08:00'), 'date'))->toBe(['2026-12-31', '2027-01-01', '2027-01-02'])
        // el lunes 28, como siempre: la del domingo 27 (de 7 y de 30), no la del sábado 26 (se trabaja)
        ->and(RecheckWatch::due(CarbonImmutable::parse('2026-12-28 08:00', 'America/Caracas'), $feriados))->toBe([
            ['date' => '2026-12-27', 'days' => 7], ['date' => '2026-12-27', 'days' => 30], ['date' => '2026-12-28', 'days' => 7],
        ])
        // sin feriados, el sábado 26 solo mira la suya
        ->and(RecheckWatch::due(CarbonImmutable::parse('2026-12-26 08:00', 'America/Caracas')))->toBe([['date' => '2026-12-26', 'days' => 7]]);
    \App\Services\Business\Holidays::forget();
});

it('no mira los días antes de publicar ni las conexiones sin cuentas activas', function () {
    Setting::set(RecheckWatch::SETTING, '2026-12-16');
    expect(watchAt('2026-12-15 09:00'))->toBe([]);

    Setting::set(RecheckWatch::SETTING, '2026-12-15');
    DB::table('meta_ad_accounts')->update(['is_active' => false]);
    expect(watchAt('2026-12-15 09:00'))->toBe([]);
});

it('la primera vez (el día de publicar) guarda mañana y no avisa nada', function () {
    Setting::where('key', RecheckWatch::SETTING)->delete();
    expect(watchAt('2026-12-15 09:00'))->toBe([])
        ->and(Setting::get(RecheckWatch::SETTING))->toBe('2026-12-16');
    // Al día siguiente ya avisa
    expect(watchAt('2026-12-16 09:00'))->toHaveCount(1);
});

it('con dos conexiones, cada una con lo suyo', function () {
    DB::table('meta_connections')->insert(['id' => 2, 'name' => 'BM 2', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('meta_ad_accounts')->insert(['meta_connection_id' => 2, 'meta_id' => '222', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    watchRow('2026-12-15 04:10', 7, 'ok');
    expect(watchAt('2026-12-15 09:00'))->toBe([
        ['connection' => 'BM 2', 'date' => '2026-12-15', 'days' => 7, 'state' => 'missing', 'error' => null],
    ]);
});
