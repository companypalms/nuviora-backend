<?php

namespace App\Services\Meta\Apply;

use App\Services\Meta\Decisions\Rules\AdRules;
use App\Services\Meta\Upload\MetaWriter;
use Illuminate\Support\Carbon;

/**
 * `.190` (dueño, 2026-11-29: "que los análisis de meta me den un botón para aprobar, y si apruebo, entonces directamente
 * modifica en meta"): lo que se revisa justo antes de cambiar un presupuesto, con lo que hay en Meta en ese momento, y
 * cada "no" en palabras (PHP puro). El análisis ya aplicó las reglas a las 12:30 a. m.; aquí se comprueba que nada cambió
 * desde entonces y se vuelven a cuidar las del dueño: un cambio grande a la vez, la espera de «Reglas» y nunca más de 20 %.
 *
 * meta-ads-4 (la versión del botón Aprobar, .238): la espera es la de «Reglas» («Después de un cambio grande, esperar»,
 * change_wait_hours) y solo cuentan los cambios grandes, como en el análisis (regla 26): apagar anuncios o quitar un gasto
 * mínimo no frenan el presupuesto. Antes eran 24 horas fijas contando cualquier cosa que el sistema hizo en la campaña.
 */
class ApplyRules
{
    /** Las misiones de presupuesto que se pueden aprobar. */
    public const KINDS = ['scale', 'decrease', 'step_down', 'undo_raise'];

    /** El interruptor «Cambiar en Meta» (.190 presupuestos; .191 también apagar y quitar el gasto mínimo). Viene apagado. */
    public const ENABLED = 'meta.budget_enabled';

    /**
     * meta-ads-4: lo que el sistema hizo en meta_actions que es un cambio grande (regla 26), en palabras. Apagar anuncios
     * (ads_off), pausar la campaña (campaign_off) o quitar el gasto mínimo (min_off) no están: no frenan el presupuesto.
     * Subir un batch (meta_uploads) y prender la campaña otra vez también cuentan (MetaApply::recentBig).
     */
    public const BIG_KINDS = [
        'scale' => 'el sistema subió el presupuesto',
        'decrease' => 'el sistema bajó el presupuesto',
        'step_down' => 'el sistema bajó el presupuesto',
        'undo_raise' => 'el sistema bajó el presupuesto',
        'revive' => 'el sistema revivió un anuncio',
        'duplicate' => 'el sistema duplicó un batch',
    ];

    /**
     * Lo que se revisa, para mostrarlo antes de aprobar. meta-ads-4: con las horas de «Reglas»; meta-ads-5: con los gastos
     * mínimos que la misión quita antes de bajar al mínimo.
     *
     * @return list<string>
     */
    public static function checks(float $hours, bool $mins = false): array
    {
        return array_values(array_filter([
            'Que el presupuesto en Meta siga siendo el mismo que vio el análisis.',
            'Que no entraron anuncios nuevos en la campaña desde el análisis (un cambio grande a la vez).',
            $hours > 0
                ? 'Que el sistema no le hizo otro cambio grande (presupuesto, revivir, duplicar, subir un batch o prenderla otra vez) en las últimas '
                    . AdRules::num($hours) . ' horas (tu número en «Reglas»). Apagar anuncios o quitar un gasto mínimo no cuentan.'
                : 'Tu espera entre cambios grandes está en 0 horas («Reglas»): no se espera.',
            'Que el cambio no pase del 20 % (salvo bajar al mínimo antes de pausar, .220).',
            $mins ? 'Que, quitando los gastos mínimos de la misión, los que quedan quepan en el presupuesto nuevo.' : null,
        ]));
    }

    /**
     * Los "no", en palabras. [] = se puede.
     *
     * @param array{on: bool, can_write: ?bool, today: bool, latest: bool, marked: ?string, kind: string, from: float, to: float,
     *              currency: ?string, live: ?array, live_error: ?string, new_ads: int, recent: array{what: string, at: mixed, until: mixed}|bool|null,
     *              wait_hours?: float, min_spend: float, floor?: bool, mins?: list<array{id: string, name: ?string, error: ?string}>} $c
     *        live: la campaña en Meta ahora (status, daily_budget y lifetime_budget en centavos)
     *        recent: el último cambio grande del sistema en las horas de «Reglas» (wait_hours; 24 si no viene), o null/false
     *        mins: meta-ads-5, los gastos mínimos que la misión quita antes de bajar al mínimo, leídos en Meta ahora; entonces
     *              min_spend suma solo los de sus otros conjuntos prendidos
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
        // meta-ads-5: los gastos mínimos que la misión quita antes de bajar se tienen que poder leer en Meta
        $mins = $c['mins'] ?? [];
        if ($unread = array_values(array_filter($mins, fn ($m) => ($m['error'] ?? null) !== null))) {
            $out[] = 'No se pudo leer en Meta «' . ($unread[0]['name'] ?? $unread[0]['id']) . '»: ' . rtrim((string) $unread[0]['error'], '.') . '. Vuelve a intentarlo en unos minutos.';
        }
        if (!$up && !self::minsFit($c['to'], $c['min_spend'])) {
            $out[] = $mins
                ? 'Aun quitando los gastos mínimos de la misión, los de sus otros conjuntos suman ' . AdRules::money($c['min_spend']) . ': con '
                    . AdRules::money($c['to']) . ' no caben. Vuelve a analizar.'
                : 'Con ' . AdRules::money($c['to']) . ' quedaría menos que los gastos mínimos de sus conjuntos (' . AdRules::money($c['min_spend'])
                    . '): quita algún gasto mínimo primero.';
        }
        if ($c['new_ads'] > 0) {
            $out[] = 'Desde el análisis entraron anuncios nuevos en esta campaña: un cambio grande a la vez. Vuelve mañana.';
        }
        if (!empty($c['recent'])) {
            $out[] = self::waitLine($c['recent'], (float) ($c['wait_hours'] ?? 24));
        }

        return $out;
    }

    /**
     * meta-ads-4: el "no" de la espera entre cambios grandes: qué hizo el sistema, cuándo y desde cuándo se puede (en hora
     * de Venezuela). @param array{what: string, at: mixed, until: mixed}|true $recent
     */
    private static function waitLine(array|bool $recent, float $hours): string
    {
        $wait = 'tu regla es esperar ' . AdRules::num($hours) . ' horas entre cambios grandes';
        if (!is_array($recent)) {
            return 'El sistema ya le hizo un cambio grande a esta campaña, y ' . $wait . '.';
        }
        $tz = config('app.timezone');
        $at = Carbon::parse($recent['at'])->timezone($tz);
        $until = Carbon::parse($recent['until'])->timezone($tz);

        return 'El ' . $at->format('d/m') . ' a las ' . $at->format('H:i') . " {$recent['what']}, y {$wait}: se puede desde el "
            . $until->format('d/m') . ' a las ' . $until->format('H:i') . ' (hora de Venezuela).';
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

    /**
     * Los gastos mínimos que quedan ($minSpend) caben en el presupuesto nuevo: Meta no deja que sumen más. Revisión del botón
     * Aprobar: lo usan el "no" de arriba y la ventana de «Aprobar» (MetaApply::plan, mins_fit), para que nunca digan lo contrario.
     * Con medio centavo de margen, como MetaDecisions::floorMins: $0,01 + $16,03 + $8,96 sumados con decimales dan un poco más de $25.
     */
    public static function minsFit(float $to, float $minSpend): bool
    {
        return $minSpend <= 0 || $minSpend <= $to + 0.005;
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
