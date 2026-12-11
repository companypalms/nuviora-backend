<?php

namespace App\Services\Meta\Apply;

use App\Services\Meta\Decisions\Rules\AdRules;
use App\Services\Meta\Upload\MetaWriter;

/**
 * `.190` (dueño, 2026-11-29: "que los análisis de meta me den un botón para aprobar, y si apruebo, entonces directamente
 * modifica en meta"): lo que se revisa justo antes de cambiar un presupuesto, con lo que hay en Meta en ese momento, y
 * cada "no" en palabras (PHP puro). El análisis ya aplicó las reglas a las 12:30 a. m.; aquí se comprueba que nada cambió
 * desde entonces y se vuelven a cuidar las del dueño: un cambio grande a la vez, 24 horas y nunca más de 20 %.
 */
class ApplyRules
{
    /** Las misiones de presupuesto que se pueden aprobar. */
    public const KINDS = ['scale', 'decrease', 'step_down', 'undo_raise'];

    /** El interruptor «Cambiar en Meta» (.190 presupuestos; .191 también apagar y quitar el gasto mínimo). Viene apagado. */
    public const ENABLED = 'meta.budget_enabled';

    /** Horas que el sistema espera para volver a cambiar la misma campaña (la regla de las 24 horas, .111). */
    public const WAIT_HOURS = 24;

    /** Lo que se revisa, para mostrarlo antes de aprobar. */
    public const CHECKS = [
        'Que el presupuesto en Meta siga siendo el mismo que vio el análisis.',
        'Que no entraron anuncios nuevos en la campaña desde el análisis (un cambio grande a la vez).',
        'Que el sistema no la cambió en las últimas 24 horas.',
        'Que el cambio no pase del 20 % (salvo bajar al mínimo antes de pausar, .220).',
    ];

    /**
     * Los "no", en palabras. [] = se puede.
     *
     * @param array{on: bool, can_write: ?bool, today: bool, latest: bool, marked: ?string, kind: string, from: float, to: float,
     *              currency: ?string, live: ?array, live_error: ?string, new_ads: int, recent: bool, min_spend: float, floor?: bool} $c
     *        live: la campaña en Meta ahora (status, daily_budget y lifetime_budget en centavos)
     * @return list<string>
     */
    public static function refusals(array $c): array
    {
        if ($basic = self::basic($c)) {
            return $basic;
        }
        if (!in_array($c['kind'], self::KINDS, true) || $c['from'] <= 0 || $c['to'] <= 0) {
            return ['Esta misión no cambia un presupuesto.'];
        }
        $up = $c['to'] > $c['from'];
        if ($up !== ($c['kind'] === 'scale')) {
            return ['La misión y el cambio no van en la misma dirección.'];
        }
        // .220: bajar al mínimo antes de pausar es la única bajada de más de un 20 % de una vez
        $floor = !empty($c['floor']) && $c['kind'] === 'decrease' && $c['to'] < $c['from'];
        if (!$floor && self::pct($c['from'], $c['to']) > MetaWriter::BUDGET_MAX_PCT + 0.5) {
            return ['El cambio es de más de ' . MetaWriter::BUDGET_MAX_PCT . ' %: tu regla es nunca más de ' . MetaWriter::BUDGET_MAX_PCT . ' % de una vez.'];
        }
        $live = $c['live'];
        if ($live === null || $live === []) {
            return ['No se pudo leer la campaña en Meta' . ($c['live_error'] ? ": {$c['live_error']}" : '.') . ' Vuelve a intentarlo en unos minutos.'];
        }

        $out = [];
        if ($c['currency'] !== null && strtoupper($c['currency']) !== 'USD') {
            $out[] = "La cuenta está en {$c['currency']}, no en dólares: este cambio se hace a mano.";
        }
        if (($live['status'] ?? null) !== 'ACTIVE') {
            $out[] = 'La campaña no está prendida en Meta.';
        }
        $daily = self::dollars($live['daily_budget'] ?? null);
        if ($daily === null || self::dollars($live['lifetime_budget'] ?? null) !== null) {
            $out[] = 'La campaña no tiene presupuesto diario de campaña (CBO): este cambio se hace a mano.';
        } elseif (abs($daily - $c['to']) < 0.005) {
            $out[] = 'En Meta ya está en ' . AdRules::money($c['to']) . ': ya está hecho. Márcala como hecha.';
        } elseif (abs($daily - $c['from']) >= 0.005) {
            $out[] = 'Desde el análisis el presupuesto cambió: en Meta está en ' . AdRules::money($daily) . ' y la misión pide pasar de '
                . AdRules::money($c['from']) . ' a ' . AdRules::money($c['to']) . '. Vuelve a analizar.';
        }
        if (!$up && $c['min_spend'] > 0 && $c['to'] < $c['min_spend']) {
            $out[] = 'Con ' . AdRules::money($c['to']) . ' quedaría menos que los gastos mínimos de sus conjuntos (' . AdRules::money($c['min_spend'])
                . '): quita algún gasto mínimo primero.';
        }
        if ($c['new_ads'] > 0) {
            $out[] = 'Desde el análisis entraron anuncios nuevos en esta campaña: un cambio grande a la vez. Vuelve mañana.';
        }
        if ($c['recent']) {
            $out[] = 'El sistema ya cambió esta campaña hace menos de ' . self::WAIT_HOURS . ' horas: un cambio grande a la vez.';
        }

        return $out;
    }

    /**
     * Lo que vale para cualquier «Aprobar» (presupuesto, `.191` apagar): el interruptor, el permiso, el análisis de hoy y
     * el más nuevo, y que la misión no esté marcada. @param array{on: bool, can_write: ?bool, today: bool, latest: bool, marked: ?string} $c
     */
    public static function basic(array $c): array
    {
        if (!$c['on']) {
            return ['El interruptor «Cambiar en Meta» está apagado (Integraciones › Meta Ads › Conexiones).'];
        }
        if ($c['can_write'] === false) {
            return ['La conexión de esta cuenta solo lee: le falta el permiso ads_management (GUIA-PERMISO-META.md).'];
        }
        if (!$c['today'] || !$c['latest']) {
            return [$c['today'] ? 'Hay un análisis más nuevo: apruébalo desde ese.' : 'Solo se aprueba con el análisis de hoy.'];
        }
        if ($c['marked']) {
            return ['Esta misión ya está marcada' . ($c['marked'] === 'disagree' ? ' con «No estoy de acuerdo».' : ' como hecha.')];
        }

        return [];
    }

    /** Cuánto cambia, en %. */
    public static function pct(float $from, float $to): float
    {
        return $from > 0 ? abs($to / $from - 1) * 100 : 0.0;
    }

    /** Un monto de Meta (en centavos) en dólares; 0 o vacío es "sin presupuesto". */
    public static function dollars(mixed $cents): ?float
    {
        return is_numeric($cents) && (float) $cents > 0 ? round((float) $cents / 100, 2) : null;
    }

    /** Dólares a los centavos que pide Meta. */
    public static function cents(float $dollars): int
    {
        return (int) round($dollars * 100);
    }
}
