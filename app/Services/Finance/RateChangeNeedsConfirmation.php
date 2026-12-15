<?php

namespace App\Services\Finance;

use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Plan «.236» (dinero-5 = n8n-10, dueño 14/12/2026): una tasa cambia más de un 5 % contra la guardada y no se confirmó. La
 * pantalla «Tasa del dólar» lo recibe como 422 (code big_change) y pregunta «¿Seguro?» antes de guardar. $changes: lo de
 * ExchangeRates::bigChangesBetween, cada uno con su pregunta (message).
 */
class RateChangeNeedsConfirmation extends RuntimeException
{
    /** @param list<array{key: string, label: string, before: float, after: float, pct: float, before_at: ?string, message: string}> $changes */
    public function __construct(public readonly array $changes)
    {
        parent::__construct(implode(' ', array_column($changes, 'message')));
    }

    /** Los cambios grandes con su pregunta, para hoy. */
    public static function for(array $changes, ?CarbonImmutable $today = null): self
    {
        $today ??= CarbonImmutable::now();

        return new self(array_map(fn (array $c) => $c + ['message' => ExchangeRates::confirmText($c, $today)], $changes));
    }
}
