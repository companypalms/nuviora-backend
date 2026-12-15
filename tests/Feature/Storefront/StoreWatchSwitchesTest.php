<?php

use App\Models\Setting;
use App\Services\Calendar\CalendarSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// tienda-11 y tienda-12. Dueño, 15/12/2026: «dame la versión ya con los interruptores encendidos». Los tres recordatorios del
// vigilante quedan escritos encendidos al publicar, con su línea en la auditoría; lo que el dueño ya decidió no se toca.

beforeEach(function () {
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key')->unique(), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('inventory_audit_logs', fn ($t) => [$t->id(), $t->unsignedBigInteger('user_id')->nullable(), $t->string('action'),
        $t->string('entity_type')->nullable(), $t->unsignedBigInteger('entity_id')->nullable(), $t->json('before')->nullable(), $t->json('after')->nullable(),
        $t->text('reason')->nullable(), $t->timestamps()]);
});

$migrate = fn () => (require database_path('migrations/2026_12_15_180010_store_watch_switches_on_at_publish.php'))->up();

it('los enciende, cada uno con su línea en la auditoría, y conserva lo demás del calendario', function () use ($migrate) {
    Setting::set('calendar', ['started_on' => '2026-11-01', 'timezone' => 'Europe/Lisbon', 'rules' => ['rate' => ['on' => false]]]);
    $migrate();
    $config = Setting::get('calendar');
    expect($config['started_on'])->toBe('2026-11-01')
        ->and($config['timezone'])->toBe('Europe/Lisbon')
        ->and($config['rules']['rate'])->toBe(['on' => false])
        ->and($config['rules']['store_down'])->toBe(['on' => true])
        ->and($config['rules']['store_domain'])->toBe(['on' => true])
        ->and($config['rules']['landing_revert'])->toBe(['on' => true]);
    $logs = DB::table('inventory_audit_logs')->get();
    expect($logs)->toHaveCount(3)
        ->and($logs->pluck('action')->unique()->all())->toBe(['calendar_rule_on'])
        ->and(json_decode($logs[0]->after, true))->toBe(['rule' => 'store_down', 'on' => true])
        ->and($logs[0]->reason)->toStartWith('Encendido al publicar el vigilante de la tienda');
    expect(app(CalendarSettings::class)->rules()['store_down']['on'])->toBeTrue();
});

it('lo que el dueño ya apagó no se toca; correrla otra vez no cambia nada', function () use ($migrate) {
    Setting::set('calendar', ['rules' => ['store_down' => ['on' => false]]]);
    $migrate();
    $migrate();
    expect(Setting::get('calendar')['rules']['store_down'])->toBe(['on' => false])
        ->and(DB::table('inventory_audit_logs')->count())->toBe(2);
});

it('sin el calendario guardado todavía, lo crea con los tres encendidos', function () use ($migrate) {
    $migrate();
    expect(Setting::get('calendar'))->toBe(['rules' => ['store_down' => ['on' => true], 'store_domain' => ['on' => true], 'landing_revert' => ['on' => true]]]);
});
