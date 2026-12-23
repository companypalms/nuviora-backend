<?php

use App\Services\Meta\Queue\ReferenceLibrary;
use App\Services\Meta\Queue\ReferenceProof;

// Paso 11 de PLAN-CALIDAD-DE-CREATIVOS (dueño, 22/12/2026): el color de la prueba de una referencia.

$limits = ['days' => 30, 'copies' => 5, 'views' => 500000];
$see = fn (?string $from, ?int $copies = null, ?int $views = null, bool $won = false) => ReferenceProof::assess(['started_on' => $from, 'copies' => $copies, 'views' => $views], $limits, '2026-12-22', $won);

it('verde con los días y las copias, o si ya ganó en Nuviora', function () use ($see) {
    expect($see('2026-11-22', 5)['level'])->toBe('green')->and($see('2026-11-22', 5)['facts'])->toBe('30 días activo y 5 copias')
        ->and($see(null, null, null, true))->toMatchArray(['level' => 'green', 'title' => 'Probado']);
});

it('ámbar con una sola señal, y dice qué falta', function () use ($see) {
    expect($see('2026-11-07'))->toMatchArray(['level' => 'amber', 'hint' => 'Lleva 45 días. ¿Cuántas copias tiene?'])
        ->and($see('2026-11-07', 2)['hint'])->toBe('Lleva 45 días y tiene 2 copias. Con 5 queda probado.')
        ->and($see(null, 8)['hint'])->toBe('Tiene 8 copias. ¿Desde qué fecha está activo?')
        ->and($see('2026-12-10', 8)['level'])->toBe('amber')
        ->and($see(null, null, 620000))->toMatchArray(['level' => 'amber', 'facts' => '620.000 vistas'])
        ->and($see('2026-11-07', null, 620000)['level'])->toBe('amber'); // días y vistas sin copias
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
