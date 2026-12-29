<?php

use App\Services\Meta\Queue\PieceAlertCatalog;
use App\Services\Meta\Queue\PiecePurpose;
use App\Services\Meta\Queue\PieceReading;

// ¿Cumple lo que pedía su batch? (dueño, 24/12/2026). Las reglas, sin base ni IA

$it = fn (array $f = []) => $f + ['iterates' => true, 'image' => false];
$new = fn (array $f = []) => $f + ['iterates' => false, 'image' => false, 'angle' => 'Posparto'];
$say = fn (array $points, array $values) => PiecePurpose::clean(array_map(fn ($k) => ['key' => $k, 'value' => $values[$k] ?? 'yes', 'sure' => 0.9, 'from' => 2, 'to' => 4, 'evidence' => 'Se ve'], array_keys($points)), $points, 20);

it('comprueba lo que se pidió, y no otra cosa', function (string $key, array $facts, array $expected) {
    expect(array_keys(PiecePurpose::points($key, $facts)))->toBe($expected);
})->with([
    'cambiar el hook' => ['hook', $it(['hook' => true]), ['hook_otro', 'hook_validado', 'resto_igual']],
    'cambiar el hook de un ganador' => ['winner_hook', $it(['hook' => true]), ['hook_otro', 'hook_validado', 'resto_igual']],
    'mejorar el medio' => ['middle', $it(), ['medio_otro', 'medio_dinamico', 'medio_explica', 'resto_igual']],
    'lo que va después del hook' => ['after_hook', $it(), ['medio_otro', 'medio_dinamico', 'medio_explica', 'resto_igual']],
    'cambiar el cierre' => ['close', $it(), ['cierre_otro', 'cierre_claro', 'resto_igual']],
    'cambiar el llamado' => ['click', $it(), ['cierre_otro', 'cierre_claro', 'resto_igual']],
    'otro formato' => ['format', $it(['format' => 'testimonio']), ['formato', 'esencia']],
    'videos nuevos de un ángulo' => ['new_concept', $new(['reference' => true]), ['parecido', 'angulo', 'se_entiende']],
    'para quien no conoce el problema' => ['top_funnel', $new(['reference' => true]), ['muestra_problema', 'sin_conocer']],
    'una idea distinta' => ['new_concept', $new(['idea' => 'Que lo cuente la abuela']), ['idea', 'angulo']],
    'sin referencia' => ['new_concept', $new(), ['angulo', 'se_entiende']],
    'con algo escrito en el encargo' => ['format', $it(['note' => 'Que salga la caja']), ['esencia', 'nota']],
]);

it('en otro formato no se comparan escenas, segundos ni duración', function () use ($it) {
    expect(PiecePurpose::points('format', $it(['format' => 'testimonio']))['esencia']['ask'])->toContain('NO compares las escenas, los segundos, la duración');
});

it('se pidió cambiar el hook y solo cambió el cierre: no cumple, y dice qué falta', function () use ($it, $say) {
    $points = PiecePurpose::points('hook', $it(['hook' => true]));
    $r = PiecePurpose::decide($points, $say($points, ['hook_otro' => 'no', 'hook_validado' => 'no', 'resto_igual' => 'no']));
    expect($r['value'])->toBe('no')->and(array_column($r['points'], 'text'))->toContain('El hook es el mismo del original');
    $a = PiecePurpose::alert($r)[0];
    expect($a['code'])->toBe('no_cumple')->and($a['spans'])->toHaveCount(3)
        ->and(PieceAlertCatalog::text('no_cumple', $a['data']))->toStartWith('No cumple lo que se pidió: el hook es el mismo del original. El hook no sale del video validado que eligió');
});

it('una referencia de otro ángulo hay que llevarla al nuestro: parecido, pero de otro ángulo, no cumple', function () use ($new, $say) {
    $points = PiecePurpose::points('new_concept', $new(['reference' => true]));
    expect($points['parecido']['ask'])->toContain('llevarla a nuestro ángulo es lo correcto')->and($points['angulo']['ask'])->toContain('de pasada')
        ->and(PiecePurpose::decide($points, $say($points, ['angulo' => 'no']))['value'])->toBe('no')
        ->and(PiecePurpose::decide($points, $say($points, []))['value'])->toBe('yes');
});

it('para quien no conoce el problema: mostrarlo tarde cumple; no mostrarlo nunca, no (dueño, 29/12/2026)', function () use ($new, $say) {
    $points = PiecePurpose::points('top_funnel', $new());
    expect($points['muestra_problema']['ask'])->toContain('si sale tarde, también cumple')->toContain('para regalar')
        ->and(PiecePurpose::points('top_funnel', $new(['image' => true]))['muestra_problema']['ask'])->not->toContain('tarde')
        ->and(PiecePurpose::details('top_funnel', $new())['tarda_problema']['ask'])->toContain('Si no sale nunca, contesta null')
        ->and(PiecePurpose::decide($points, $say($points, []))['value'])->toBe('yes')
        ->and(PiecePurpose::decide($points, $say($points, ['sin_conocer' => 'no']))['value'])->toBe('no');
    $r = PiecePurpose::decide($points, $say($points, ['muestra_problema' => 'no']));
    expect($r['value'])->toBe('no')->and(PieceAlertCatalog::text('no_cumple', PiecePurpose::alert($r)[0]['data']))->toBe('No cumple lo que se pidió: no muestra el problema');
});

it('sin el original no se sabe; pero si algo de lo que sí se ve está mal, no cumple', function () use ($it, $say) {
    $points = PiecePurpose::points('close', $it());
    $r = PiecePurpose::decide($points, $say($points, []), ['original']);
    expect($r['value'])->toBe('unknown')->and($r['why'])->toBe(['El original no está en el sistema.'])->and(PiecePurpose::alert($r))->toBe([])
        ->and(PiecePurpose::decide($points, $say($points, ['cierre_claro' => 'no']), ['original'])['value'])->toBe('no');
});

it('sin seguridad no se sabe, y no pasa ni un punto ni un segundo inventado', function () use ($it) {
    $points = PiecePurpose::points('format', $it(['format' => 'testimonio']));
    $row = ['key' => 'formato', 'value' => 'no', 'sure' => 0.5, 'from' => 99, 'to' => 120, 'evidence' => 'Cuesta $25.'];
    $a = PiecePurpose::clean([$row, ['key' => 'inventado'] + $row, ['value' => 'yes', 'sure' => 0.9, 'key' => 'esencia'] + $row], $points, 20);
    expect(array_keys($a))->toBe(['formato', 'esencia'])->and($a['formato'])->toMatchArray(['ok' => null, 'from' => null])->and($a['formato']['evidence'])->not->toContain('25')
        ->and(PiecePurpose::decide($points, $a))->toMatchArray(['value' => 'unknown', 'why' => ['La IA no está segura.']]);
});

it('lo que se guarda de un video no lleva montos ni escenas que no existen', function () {
    $r = PieceReading::clean(['about' => 'Una faja', 'format' => 'UGC', 'close' => 'Pide la tuya', 'scenes' => [['from' => 0, 'to' => 3, 'seen' => 'Una mamá', 'text' => 'Hoy $25.'], ['from' => 90, 'to' => 95, 'seen' => 'x', 'text' => '']]], 20);
    expect($r['scenes'])->toHaveCount(1)->and(json_encode($r))->not->toContain('$25')->and(PieceReading::text($r, 'Hola'))->toContain('0 a 3 s: Una mamá')->toContain('Lo que dice la voz: Hola');
});
