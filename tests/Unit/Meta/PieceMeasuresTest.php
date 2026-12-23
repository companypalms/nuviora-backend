<?php

use App\Services\Meta\Queue\PieceAlertCatalog;
use App\Services\Meta\Queue\PieceMeasures as M;

// PLAN-CALIDAD-DE-CREATIVOS, paso 17: lo que se mide de un video, sin los programas (con cuadros y volúmenes hechos a mano)

/** Un cuadro con su propio dibujo; $n lo mueve un poco, como una toma con movimiento. */
function cuadro(int $scene, int $n = 0): string
{
    $out = '';
    for ($y = 0; $y < M::HEIGHT; $y++) {
        for ($x = 0; $x < M::WIDTH; $x++) {
            $out .= chr(60 + (int) (90 * abs(sin(($x + $scene * 7) / (3 + $scene) + $y / (4 + $scene * 2)))) + $n % 2 * 2);
        }
    }

    return $out;
}

$video = function (array $scenes): string { // [[escena, cuadros], …]
    $raw = '';
    foreach ($scenes as [$scene, $n]) {
        for ($i = 0; $i < $n; $i++) {
            $raw .= $scene === null ? str_repeat("\0", M::WIDTH * M::HEIGHT) : cuadro($scene, $scene === 9 ? 0 : $i);
        }
    }

    return $raw;
};
$base = fn (array $picture, array $more = []) => $more + $picture + ['width' => 1080, 'height' => 1920, 'sound' => true, 'audio' => ['gaps' => [], 'voice' => true, 'music' => true, 'covered' => false, 'vad' => true]];
$limits = ['shot' => 3.0, 'gap' => 0.5];
$codes = fn (array $alerts) => array_column($alerts, 'code');

it('encuentra cada cambio de toma, en su segundo', function () use ($video) {
    $p = M::picture($video([[1, 20], [2, 25], [3, 10], [1, 30]]));
    expect($p['seconds'])->toBe(8.5)->and($p['cuts'])->toBe([2.0, 4.5, 5.5])->and($p['black'])->toBe([])->and($p['still'])->toBe([])->and($p['prints'])->toHaveCount(17);
});

it('una toma larga sale una vez, con todos sus segundos; tres segundos justos no', function () use ($video, $base, $limits) {
    $a = M::alerts($base(M::picture($video([[1, 52], [2, 30], [3, 41]]))), $limits);
    expect($a)->toBe([['code' => 'toma_larga', 'spans' => [['from' => 0.0, 'to' => 5.2], ['from' => 8.2, 'to' => 12.3]], 'data' => ['n' => 5.2]]])
        ->and(PieceAlertCatalog::text('toma_larga', ['n' => 5.2, 'max' => 3]))->toBe('La misma toma dura 5,2 segundos. Lo máximo son 3')
        ->and(M::alerts($base(M::picture($video([[1, 30], [2, 31]]))), $limits))->toBe([]);
});

it('la pantalla negra y la quieta', function () use ($video, $base, $limits) {
    $p = M::picture($video([[1, 20], [null, 8], [2, 20], [9, 25]]));
    expect($p['black'])->toBe([[2.0, 2.8]])->and($p['still'][0][1] - $p['still'][0][0])->toBeGreaterThan(2.0);
    $a = M::alerts($base($p), $limits);
    expect($a[0]['code'])->toBe('pantalla_parada')->and($a[0]['spans'])->toHaveCount(2);
});

it('un archivo acostado, borroso o sin sonido', function () use ($video, $base, $limits) {
    $p = M::picture($video([[1, 20]]));
    $a = M::alerts($base($p, ['width' => 640, 'height' => 360, 'sound' => false, 'audio' => null]), $limits);
    expect($a[0])->toMatchArray(['code' => 'archivo_mal', 'data' => ['what' => ['acostado', 'borroso', 'mudo']]])
        ->and(PieceAlertCatalog::text('archivo_mal', $a[0]['data']))->toBe('No está en vertical. Tiene muy poca calidad: se va a ver borroso. No tiene sonido');
});

it('los tramos con voz, en segundos o en centésimas', function () {
    $a = "Detected 2 speech segments:\nSpeech segment 0: start = 0.29, end = 2.21\nSpeech segment 1: start = 3.30, end = 9.50\n";
    $b = "Speech segment 0: start = 29.00, end = 221.00\nSpeech segment 1: start = 330.00, end = 950.00\n";
    expect(M::speech($a))->toBe([[0.29, 2.21], [3.3, 9.5]])->and(M::speech($b))->toBe(M::speech($a))->and(M::speech('nada'))->toBe([])
        // alguien habla solo el primer segundo de un video largo: sigue siendo un segundo, no cien
        ->and(M::speech('Speech segment 0: start = 0.00, end = 100.00'))->toBe([[0.0, 1.0]]);
});

it('los espacios sin voz se ven aunque suene música, si está el programa que reconoce la voz', function () use ($video, $base, $limits, $codes) {
    $levels = array_merge(array_fill(0, 40, -18.0), array_fill(0, 20, -34.0), array_fill(0, 40, -18.0)); // voz, solo música, voz
    $s = M::sound($levels, [[0.0, 2.0], [3.0, 5.0]]);
    expect($s)->toBe(['gaps' => [[2.0, 3.0]], 'voice' => true, 'music' => true, 'covered' => false, 'vad' => true]);
    $p = M::picture($video([[1, 20], [2, 30]]));
    $a = M::alerts($base($p, ['audio' => $s]), $limits);
    expect($codes($a))->toBe(['hueco_voz'])->and($a[0]['spans'])->toBe([['from' => 2.0, 'to' => 3.0]])
        ->and(PieceAlertCatalog::text('hueco_voz', ['n' => 1, 'max' => 0.5]))->toBe('1 segundo sin voz. Lo máximo es medio segundo');
    // Medio segundo justo, o casi, no
    expect(M::alerts($base($p, ['audio' => ['gaps' => [[2.0, 2.55]]] + $s]), $limits))->toBe([]);
});

it('la música que tapa la voz, la que falta y el video sin voz', function () use ($video, $base, $limits, $codes) {
    $p = M::picture($video([[1, 20], [2, 30]]));
    $go = fn (array $levels, ?array $speech) => $codes(M::alerts($base($p, ['audio' => M::sound($levels, $speech)]), ['shot' => 3.0, 'gap' => 2.0]));
    $mix = fn (float $between) => array_merge(array_fill(0, 40, -18.0), array_fill(0, 20, $between), array_fill(0, 40, -18.0));
    expect($go($mix(-20.0), [[0.0, 2.0], [3.0, 5.0]]))->toBe(['voz_tapada'])->and($go($mix(-80.0), [[0.0, 2.0], [3.0, 5.0]]))->toBe(['sin_musica'])->and($go($mix(-34.0), []))->toBe(['sin_voz']);
});

it('sin ese programa solo dice lo seguro: un silencio de verdad', function () use ($video, $base, $limits, $codes) {
    $p = M::picture($video([[1, 20], [2, 30]]));
    $go = fn (float $between) => $codes(M::alerts($base($p, ['audio' => M::sound(array_merge(array_fill(0, 40, -18.0), array_fill(0, 20, $between), array_fill(0, 40, -18.0)), null)]), $limits));
    expect($go(-34.0))->toBe([])->and($go(-90.0))->toBe(['hueco_voz', 'sin_musica']);
});

it('contra el original: el hook que no cambió, y lo que cambió de más', function () use ($video, $base, $codes) {
    $old = M::picture($video([[1, 30], [2, 30], [3, 30], [4, 30]]))['prints'];
    $go = fn (array $scenes, string $part) => $codes(M::alerts($base(M::picture($video($scenes))), ['shot' => 30.0, 'gap' => 0.5], ['part' => $part, 'prints' => $old, 'close' => 9.0]));
    expect($go([[5, 30], [2, 30], [3, 30], [4, 30]], 'hook'))->toBe([])
        ->and($go([[1, 30], [2, 30], [3, 30], [4, 30]], 'hook'))->toBe(['hook_sin_cambio'])
        ->and($go([[5, 30], [6, 30], [7, 30], [8, 30]], 'hook'))->toBe(['cambio_de_mas'])
        ->and($go([[1, 30], [6, 30], [7, 30], [8, 30]], 'after_hook'))->toBe([])
        ->and($go([[5, 30], [2, 30], [3, 30], [4, 30]], 'after_hook'))->toBe(['cambio_de_mas'])
        ->and($go([[1, 30], [2, 30], [3, 30], [8, 30]], 'close'))->toBe([])
        ->and($go([[5, 30], [6, 30], [7, 30], [4, 30]], 'close'))->toBe(['cambio_de_mas']);
});

it('cada aviso tiene su punto, su nombre y qué hacer; ninguno dice qué poner ni usa palabras duras', function () {
    foreach (PieceAlertCatalog::ALL as $code => $a) {
        expect(PieceAlertCatalog::SHORT)->toHaveKey($code)->and($a['do'])->not->toBeEmpty()->and(App\Services\Meta\Queue\PieceCatalog::NAMES)->toHaveKey($a['point'])
            ->and(PieceAlertCatalog::text($code, ['n' => 1, 'part' => 'deseo', 'what' => ['mudo'], 'format' => 'testimonio']))->not->toContain('{')->not->toMatch('/obligatorio|error tuyo|incumpl/iu');
    }
});

it('los tres modelos que miran los creativos tienen su precio escrito, con su fecha y de dónde salió (sin eso no se encienden)', function () {
    $config = require dirname(__DIR__, 3) . '/config/services.php';
    $prices = $config['openai']['prices'];
    foreach (['gpt-6-luna', 'gpt-6-sol', 'gpt-transcribe'] as $model) {
        expect($prices)->toHaveKey($model)->and($prices[$model])->toHaveKeys(['date', 'source']);
    }
    expect($prices['gpt-transcribe']['minute'])->toBeGreaterThan(0)->and($prices['gpt-6-luna']['input'])->toBeLessThan($prices['gpt-6-sol']['input']);
});
