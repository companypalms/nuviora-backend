<?php

use App\Models\BusinessReport;
use App\Services\Metrics\Filters;
use App\Services\Metrics\NumbersCheck;
use App\Services\Metrics\OwnerPanel;
use App\Services\Metrics\Period;
use App\Services\Metrics\Reports\BusinessReporter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// panel-y-reportes-6 (dueño, 14/12/2026): el reporte DIARIO pide además al Panel los días que ya terminaron de entregarse
// («Ya cerrados»: hace «Ignorar los últimos» + 1 a «Ignorar los últimos» + «Analizar los anteriores» días) y los guarda en sus
// números; el semanal y el mensual no. El Panel y la revisión de los números son de mentira; sin IA (plantilla). En una base
// en memoria.

beforeEach(function () {
    Schema::create('settings', fn ($t) => [$t->id(), $t->string('key'), $t->text('value')->nullable(), $t->timestamps()]);
    Schema::create('business_reports', function ($t) {
        $t->id();
        $t->string('type', 10);
        $t->date('period_from');
        $t->date('period_to');
        $t->unsignedSmallInteger('version')->default(1);
        $t->string('status', 12);
        $t->json('facts');
        $t->json('text')->nullable();
        $t->json('warnings')->nullable();
        $t->string('model', 64)->nullable();
        $t->unsignedInteger('tokens_in')->nullable();
        $t->unsignedInteger('tokens_out')->nullable();
        $t->text('error')->nullable();
        $t->unsignedBigInteger('requested_by')->nullable();
        $t->timestamp('viewed_at')->nullable();
        $t->unsignedBigInteger('viewed_by')->nullable();
        $t->timestamps();
    });
    config(['services.openai.key' => null]);
    Carbon::setTestNow('2026-12-14 00:45:00'); // lunes 14/12/2026, la tarea de las 12:45 a. m.
    CarbonImmutable::setTestNow('2026-12-14 00:45:00');
});

afterEach(function () {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

/** Un Panel de mentira que anota qué días le pidieron a Ventas y a Dinero. */
function panelFingido(array &$asked): OwnerPanel
{
    $card = fn (string $key, string $label, string $format, $value) => ['key' => $key, 'label' => $label, 'help' => '', 'detail' => null,
        'format' => $format, 'value' => $value, 'previous' => null, 'change' => null, 'change_unit' => 'percent', 'neutral' => false,
        'better' => 'higher', 'compare' => true, 'note' => null];
    $panel = Mockery::mock(OwnerPanel::class);
    $panel->shouldReceive('sales')->andReturnUsing(function (Period $p) use (&$asked, $card) {
        $asked[] = 'sales ' . $p->fromDate() . ' ' . $p->toDate();

        return ['period' => ['compare_label' => 'los mismos días justo antes'], 'maturing' => false,
            'cards' => [$card('created', 'Pedidos creados', 'count', 10), $card('delivered', 'Entregados', 'count', 6),
                $card('effectiveness', 'Efectividad general', 'percent', 60.0)]];
    });
    $panel->shouldReceive('money')->andReturnUsing(function (Period $p) use (&$asked, $card) {
        $asked[] = 'money ' . $p->fromDate() . ' ' . $p->toDate();

        return ['cards' => [$card('profit', 'Ganancia neta (ya ganado)', 'money', 120.0), $card('cost_per_sale', 'Costo por venta', 'money', 8.0)],
            'waterfall' => [], 'products_full' => ['rows' => []]];
    });
    $panel->shouldReceive('losses')->andReturn(['cards' => [], 'reasons' => ['rows' => []]]);
    $panel->shouldReceive('team')->andReturn(['role' => null]);
    $panel->shouldReceive('alerts')->andReturn(['alerts' => []]);

    return $panel;
}

function revisionFingida(): NumbersCheck
{
    $check = Mockery::mock(NumbersCheck::class);
    $check->shouldReceive('run')->andReturn(['verdict' => ['ok' => true, 'text' => 'Los números cuadran.'], 'problems' => []]);

    return $check;
}

it('el diario del lunes 14/12 guarda «Ya cerrados» del jueves 3/12 al miércoles 9/12, y en gris', function () {
    $asked = [];
    $report = (new BusinessReporter(panelFingido($asked), revisionFingida()))->run('daily');

    expect($asked)->toBe(['sales 2026-12-11 2026-12-13', 'money 2026-12-11 2026-12-13', 'sales 2026-12-03 2026-12-09', 'money 2026-12-03 2026-12-09']);
    $facts = BusinessReport::find($report->id)->facts;
    expect($facts['gray'])->toBeTrue()
        ->and($facts['settled']['period']['label'])->toBe('Del jueves 3/12 al miércoles 9/12')
        ->and(array_column($facts['settled']['cards'], 'key'))->toBe(['created', 'delivered', 'effectiveness', 'profit', 'cost_per_sale'])
        ->and($report->text['resumen'])->toContain('Ya cerrados (del jueves 3/12 al miércoles 9/12)');
});

it('con «Ignorar los últimos» en 2 y «Analizar los anteriores» en 14, mira hace 3 a 16 días', function () {
    DB::table('settings')->insert([['key' => 'finance.maturity_lag_days', 'value' => '2'], ['key' => 'finance.analysis_window_days', 'value' => '14']]);
    $asked = [];
    $report = (new BusinessReporter(panelFingido($asked), revisionFingida()))->run('daily');

    expect($asked[2])->toBe('sales 2026-11-28 2026-12-11')
        ->and($report->facts['settled']['note'])->toContain('hace 3 a 16 días')
        ->and($report->facts['settled']['compare_label'])->toBe('los 14 días anteriores');
});

it('el semanal no pide «Ya cerrados» ni sale en gris', function () {
    $asked = [];
    $report = (new BusinessReporter(panelFingido($asked), revisionFingida()))->run('weekly', null, CarbonImmutable::parse('2026-12-10 00:45:00'));

    expect($asked)->toHaveCount(2)
        ->and($report->facts['gray'])->toBeFalse()
        ->and($report->facts)->not->toHaveKey('settled');
});
