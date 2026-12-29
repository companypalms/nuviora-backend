<?php

use App\Services\Meta\Queue\PieceAlertCatalog;
use App\Services\Meta\Queue\PiecePurpose;
use App\Services\Meta\Queue\PieceWinner;

// Manda el ganador (dueño, 24/12/2026). Las reglas, sin base ni IA

$m = fn (array $more = []) => $more + ['sound' => true, 'seconds' => 20.0, 'cuts' => [2, 7, 9, 11, 13, 15, 17, 19], 'black' => [], 'still' => [], 'audio' => ['gaps' => [], 'voice' => true, 'music' => true, 'covered' => false, 'vad' => true]]; // una toma de 5 s, de 2 a 7
$long = fn (array ...$spans) => ['code' => 'toma_larga', 'spans' => array_map(fn ($s) => ['from' => $s[0], 'to' => $s[1]], $spans), 'data' => ['n' => max(array_map(fn ($s) => $s[1] - $s[0], $spans)), 'max' => 3]];
$plain = fn (string $code) => ['code' => $code, 'spans' => [], 'data' => []];

it('la misma toma larga: con una referencia que la tiene no sale; con otra que no, sí', function () use ($m, $long) {
    $same = $long([4, 9]);
    expect(PieceWinner::judge($same, PieceWinner::winner($m(), null, null)))->toBeNull()
        ->and(PieceWinner::judge($same, PieceWinner::winner($m(['cuts' => range(2, 18, 2)]), null, null)))->toBe($same);
});

it('más larga que la del ganador, sale; medio segundo se perdona', function () use ($m, $long) {
    $w = PieceWinner::winner($m(), null, null);
    expect(PieceWinner::judge($long([4, 9.5]), $w))->toBeNull()->and(PieceWinner::judge($long([4, 9.6]), $w))->not->toBeNull();
});

it('cada toma del ganador perdona una sola: queda el aviso con lo que sobra', function () use ($m, $long) {
    $r = PieceWinner::judge($long([1, 6], [8, 12]), PieceWinner::winner($m(), null, null));
    expect($r['spans'])->toBe([['from' => 8.0, 'to' => 12.0]])->and($r['data'])->toMatchArray(['n' => 4.0, 'max' => 3])->and($r['data']['all']['spans'])->toHaveCount(2)
        ->and(PieceAlertCatalog::text('toma_larga', $r['data']))->toBe('La misma toma dura 4 segundos. Lo máximo son 3');
});

it('sin música, sin voz y sin subtítulos: no salen solo si se sabe que el ganador tampoco los tiene', function () use ($m, $plain) {
    $w = PieceWinner::winner($m(['audio' => ['gaps' => [], 'voice' => false, 'music' => false]]), false, null);
    foreach (['sin_voz', 'sin_musica', 'sin_subtitulos'] as $code) {
        expect(PieceWinner::judge($plain($code), $w))->toBeNull()
            ->and(PieceWinner::judge($plain($code), PieceWinner::winner($m(['audio' => ['gaps' => [], 'voice' => null, 'music' => null]]), null, null)))->not->toBeNull(); // no se sabe
    }
    expect(PieceWinner::judge($plain('sin_musica'), PieceWinner::winner($m(['sound' => false, 'audio' => null]), null, null)))->toBeNull()
        ->and(PieceWinner::judge($plain('sin_subtitulos'), PieceWinner::winner(null, false, null)))->toBeNull(); // sin medir, alcanza lo que vio la IA
});

it('una pantalla quieta como la del ganador no sale; una en negro, siempre', function () use ($m) {
    $f = ['code' => 'pantalla_parada', 'spans' => [['from' => 5.0, 'to' => 8.0]], 'data' => ['n' => 3.0]];
    $w = $m(['still' => [[1.0, 5.0]]]);
    expect(PieceWinner::judge($f, PieceWinner::winner($w, null, null)))->toBeNull()
        ->and(PieceWinner::judge($f, PieceWinner::winner($w, null, null, ['black' => [[5.0, 8.0]]])))->toBe($f);
});

it('en una variación vale solo lo que tenía que quedar igual', function () use ($m, $long, $plain) {
    $silent = $m(['audio' => ['gaps' => [], 'voice' => true, 'music' => false]]);
    $hook = PieceWinner::winner($silent, null, ['rest'], ['seconds' => 20.0]);
    // El original tiene su toma larga de 2 a 7: empieza en el hook
    $late = $m(['cuts' => [2, 4, 9, 11, 13, 15, 17, 19], 'audio' => ['gaps' => [], 'voice' => true, 'music' => false]]);
    expect(PieceWinner::judge($long([4, 9]), $hook))->not->toBeNull()
        ->and(PieceWinner::judge($long([4, 9]), PieceWinner::winner($late, null, ['rest'], ['seconds' => 20.0])))->toBeNull()
        ->and(PieceWinner::judge($plain('sin_musica'), $hook))->toBeNull()
        // Cambiar el medio: en el medio no se perdona nada; en el cierre, contado desde el final, sí
        ->and(PieceWinner::judge($long([4, 9]), $middle = PieceWinner::winner($m(['cuts' => [2, 4, 9, 11, 13, 15]]), null, ['hook', 'close'], ['seconds' => 26.0], 14.0)))->not->toBeNull()
        ->and(PieceWinner::judge($long([21, 26]), $middle))->toBeNull()
        ->and(PieceWinner::judge($plain('sin_musica'), PieceWinner::winner($silent, null, ['hook', 'close'])))->not->toBeNull();
});

it('lo de otro, los montos, «lo que NO es» y un archivo dañado se avisan siempre', function () {
    foreach (['producto_distinto', 'logo_ajeno', 'texto_ajeno', 'voz_ajena', 'monto', 'lo_que_no_es', 'archivo_mal', 'no_cumple'] as $code) {
        expect(PieceWinner::RULES)->not->toContain($code);
    }
});

it('cada aviso va en su grupo, con su nombre corto', function () {
    foreach (array_keys(PieceAlertCatalog::ALL) as $code) {
        expect(PieceAlertCatalog::GROUPS)->toHaveKey(PieceAlertCatalog::group($code))->and(PieceAlertCatalog::SHORT)->toHaveKey($code);
    }
    expect(PieceAlertCatalog::group('toma_larga'))->toBe('edicion')->and(PieceAlertCatalog::group('sin_subtitulos'))->toBe('edicion')
        ->and(PieceAlertCatalog::group('logo_ajeno'))->toBe('objetivo')->and(PieceAlertCatalog::group('otro_orden'))->toBe('objetivo');
});

it('qué más se mira al comparar, según lo que se pidió', function (string $key, array $facts, array $expected) {
    $details = PiecePurpose::details($key, $facts + ['image' => false]);
    expect(array_keys($details))->toBe($expected);
    foreach ($expected as $code) {
        expect(PieceAlertCatalog::ALL[$code])->toMatchArray(['by' => 'compare', 'level' => 'amber']);
    }
})->with([
    'cambiar el hook' => ['hook', ['iterates' => true], ['hook_no_conecta']],
    'mejorar el medio' => ['middle', ['iterates' => true], ['sin_emocion', 'sin_logica']],
    'cambiar el cierre' => ['close', ['iterates' => true], []],
    'otro formato' => ['format', ['iterates' => true], ['sin_elementos']],
    'un video nuevo de un ganador' => ['new_concept', ['iterates' => false, 'reference' => true], ['otro_orden', 'dice_otra_cosa']],
    'una idea distinta' => ['new_concept', ['iterates' => false, 'idea' => 'x', 'reference' => true], []],
    'para quien no conoce el problema' => ['top_funnel', ['iterates' => false, 'reference' => true], ['tarda_problema']],
    'para quien no conoce el problema, sin referencia' => ['top_funnel', ['iterates' => false], ['tarda_problema']],
    'para quien no conoce el problema, una idea distinta' => ['top_funnel', ['iterates' => false, 'idea' => 'x'], ['tarda_problema']],
    'para quien no conoce el problema, una imagen' => ['top_funnel', ['iterates' => false, 'image' => true], []],
    'una imagen' => ['new_concept', ['iterates' => false, 'reference' => true, 'image' => true], []],
]);

it('la duración: solo si cambia más de 5 segundos y más de un tercio', function () {
    expect(PiecePurpose::length(45, 30))->toBe(['n' => 45.0, 'ref' => 30.0])->and(PiecePurpose::length(20, 30))->not->toBeNull()
        ->and(PiecePurpose::length(34, 30))->toBeNull()->and(PiecePurpose::length(14, 10))->toBeNull()->and(PiecePurpose::length(38, 30))->toBeNull()->and(PiecePurpose::length(20, 0))->toBeNull()
        ->and(PieceAlertCatalog::text('dura_distinto', ['n' => 45, 'ref' => 30]))->toBe('Dura 45 segundos, y la referencia, 30');
});
