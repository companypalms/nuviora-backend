<?php

use App\Services\Meta\Queue\ReferenceLibrary;
use App\Services\Meta\Queue\ReferenceProof;

// Paso 11 de PLAN-CALIDAD-DE-CREATIVOS (dueño, 22/12/2026): el color de la prueba de una referencia.

$limits = ['days' => 20, 'copies' => 3, 'views' => 100000]; // dueño, 24/12/2026
$see = fn (?string $from, ?int $copies = null, ?int $views = null, bool $won = false) => ReferenceProof::assess(['started_on' => $from, 'copies' => $copies, 'views' => $views], $limits, '2026-12-22', $won);

it('con 20 días ya es un ganador; con 3 copias además, un súper ganador; y lo que ganó en Nuviora está probado', function () use ($see) {
    expect($see('2026-12-02', 3))->toMatchArray(['level' => 'green', 'title' => 'Súper ganador', 'hint' => null, 'facts' => '20 días activo y 3 copias'])
        ->and($see('2026-12-02', 2))->toMatchArray(['level' => 'green', 'title' => 'Ganador', 'hint' => null])
        ->and($see('2026-12-02'))->toMatchArray(['level' => 'green', 'title' => 'Ganador', 'hint' => '¿Cuántas copias tiene? Con 3 es un súper ganador.'])
        ->and($see(null, null, null, true))->toMatchArray(['level' => 'green', 'title' => 'Probado']);
});

it('con 100.000 vistas vale la pena probarlo, aunque sea nuevo', function () use ($see) {
    expect($see(null, null, 100000))->toMatchArray(['level' => 'amber', 'title' => 'Vale la pena probarlo', 'facts' => '100.000 vistas'])
        ->and($see('2026-12-10', 8, 100000)['level'])->toBe('amber')
        ->and($see(null, null, 99999)['level'])->toBe('red')
        ->and($see('2026-12-02', null, 620000)['title'])->toBe('Ganador');
});

it('con 3 copias o más pero 19 días, o sin la fecha, pide el porqué', function () use ($see) {
    expect($see('2026-12-03', 3))->toMatchArray(['level' => 'red', 'title' => 'Falta prueba', 'hint' => 'Con 19 días activo y 3 copias no se sabe si vende. Busca otro, o di por qué usas este.'])
        ->and($see(null, 8))->toMatchArray(['level' => 'red', 'hint' => 'Tiene 8 copias. ¿Desde qué fecha está activo? Si no lo sabes, di por qué usas este.']);
});

it('rojo si ninguna llega: pide otro o el motivo', function () use ($see, $limits) {
    expect($see('2026-12-10'))->toMatchArray(['level' => 'red', 'hint' => 'Con 12 días activo no se sabe si vende. Busca otro, o di por qué usas este.']);
    $p = ['origin' => 'library', 'started_on' => '2026-12-10'];
    expect(ReferenceProof::errors($p, $limits, '2026-12-22', true))->toHaveKey('reason')
        ->and(ReferenceProof::errors($p + ['reason' => 'Es del líder del mercado'], $limits, '2026-12-22', true))->toBe([]);
});

it('no acepta una fecha que no ha llegado, ni quedarse sin ningún número, ni sin link', function () use ($limits) {
    expect(ReferenceProof::errors(['origin' => 'tiktok', 'started_on' => '2026-12-23'], $limits, '2026-12-22', true))->toHaveKey('started_on')
        ->and(ReferenceProof::errors(['origin' => 'tiktok'], $limits, '2026-12-22', true))->toHaveKey('proof')
        ->and(ReferenceProof::errors(['copies' => 9], $limits, '2026-12-22', false))->toHaveKeys(['origin', 'link']);
});

it('el mismo anuncio de la Biblioteca es el mismo link, aunque cambien los filtros', function () {
    $k = fn (string $l) => ReferenceLibrary::linkKey($l);
    expect($k('https://www.facebook.com/ads/library/?id=123&country=VE'))->toBe($k('https://facebook.com/ads/library?active_status=all&id=123'))
        ->not->toBe($k('https://www.facebook.com/ads/library/?id=124'))
        ->and($k('https://www.tiktok.com/@a/video/1?utm_source=x'))->toBe($k('https://tiktok.com/@a/video/1'));
});
