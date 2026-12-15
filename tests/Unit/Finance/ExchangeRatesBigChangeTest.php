<?php

use App\Services\Finance\ExchangeRates;
use Carbon\CarbonImmutable;

// Plan .236 (dinero-5 = n8n-10, dueño 14/12/2026): una tasa que cambia más de un 5 % pregunta «¿Seguro?» antes de guardarse.
// Lo puro, sin base ni Laravel: qué cambio es grande y qué dice la pregunta.

$antes = ['bcv_usd' => 300.0, 'bcv_eur' => 320.0, 'binance_usd' => 360.0];

describe('bigChangesBetween: qué tasa salta más de un 5 %', function () use ($antes) {
    it('justo 5 % no pregunta; un poco más sí; un cero de menos, 90 %', function () use ($antes) {
        expect(ExchangeRates::bigChangesBetween($antes, ['binance_usd' => 378] + $antes))->toBe([]);

        $cambios = ExchangeRates::bigChangesBetween($antes, ['binance_usd' => 378.01] + $antes);
        expect($cambios)->toHaveCount(1)
            ->and($cambios[0])->toMatchArray(['key' => 'binance_usd', 'label' => 'Binance', 'before' => 360.0, 'after' => 378.01, 'pct' => 5.0, 'before_at' => null]);

        expect(ExchangeRates::bigChangesBetween($antes, ['binance_usd' => 36] + $antes, ['binance_usd' => '2026-12-13'])[0])
            ->toMatchArray(['pct' => 90.0, 'before_at' => '2026-12-13']);
    });

    it('para abajo también, y cada tasa por separado', function () use ($antes) {
        $cambios = ExchangeRates::bigChangesBetween($antes, ['bcv_usd' => 280, 'bcv_eur' => 400, 'binance_usd' => 361]);
        expect(array_column($cambios, 'key'))->toBe(['bcv_usd', 'bcv_eur'])
            ->and(array_column($cambios, 'pct'))->toBe([6.7, 25.0]);
    });

    it('sin tasa guardada (o en 0) no compara', function () use ($antes) {
        expect(ExchangeRates::bigChangesBetween(['binance_usd' => null] + $antes, ['binance_usd' => 36] + $antes))->toBe([])
            ->and(ExchangeRates::bigChangesBetween(['binance_usd' => 0.0] + $antes, ['binance_usd' => 36] + $antes))->toBe([])
            ->and(ExchangeRates::bigChangesBetween([], ['binance_usd' => 36, 'bcv_usd' => 1, 'bcv_eur' => 1]))->toBe([]);
    });
});

describe('confirmText: la pregunta', function () use ($antes) {
    $hoy = CarbonImmutable::parse('2026-12-14 10:00');
    $cambio = fn (?string $at) => ExchangeRates::bigChangesBetween($antes, ['binance_usd' => 36] + $antes, ['binance_usd' => $at])[0];

    it('dice cuándo era la de antes: ayer, hace un rato, otro día o no se sabe', function () use ($hoy, $cambio) {
        expect(ExchangeRates::confirmText($cambio('2026-12-13'), $hoy))->toStartWith('¿Seguro? Ayer era Bs 360,00 la Binance y ahora pones Bs 36,00')
            ->and(ExchangeRates::confirmText($cambio('2026-12-13'), $hoy))->toBe('¿Seguro? Ayer era Bs 360,00 la Binance y ahora pones Bs 36,00 (cambia 90 %).')
            ->and(ExchangeRates::confirmText($cambio('2026-12-14'), $hoy))->toStartWith('¿Seguro? Hace un rato era Bs 360,00')
            ->and(ExchangeRates::confirmText($cambio('2026-12-10'), $hoy))->toStartWith('¿Seguro? El 10/12 era Bs 360,00')
            ->and(ExchangeRates::confirmText($cambio(null), $hoy))->toStartWith('¿Seguro? Antes era Bs 360,00');
    });

    it('el % sin decimales desde el 10 %; por debajo, con uno; los miles con punto', function () use ($hoy, $antes) {
        $chico = ExchangeRates::bigChangesBetween($antes, ['binance_usd' => 378.4] + $antes)[0];
        expect(ExchangeRates::confirmText($chico, $hoy))->toEndWith('(cambia 5,1 %).');

        $grande = ExchangeRates::bigChangesBetween(['bcv_usd' => 300.0] + $antes, ['bcv_usd' => 3000] + $antes)[0];
        expect(ExchangeRates::confirmText($grande, $hoy))->toBe('¿Seguro? Antes era Bs 300,00 el BCV del dólar y ahora pones Bs 3.000,00 (cambia 900 %).');
    });
});
