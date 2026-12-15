<?php

namespace App\Services\Finance;

use App\Models\Currency;
use App\Models\FinancialAuditLog;
use App\Models\Setting;
use App\Models\Status;
use App\Services\Calendar\Calendar;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Las tasas del dólar (BCV en dólares y euros, y Binance): la pantalla "Tasa y pagos › Tasa del dólar" y el asistente
 * guardan con esto (salió de CurrencyController::create, igual que antes).
 * - Las tasas activas pasan a inactivas y se crean 3 filas nuevas en currencies (el historial de tasas).
 * - Se copian a los settings rate_* y rate_updated_at, que leen las órdenes, la caja y las comisiones.
 * - Desde el paso 5 del asistente: todo junto o nada (transacción), queda en el historial de Finanzas y el "Hoy" del
 *   calendario se entera enseguida (la tarea "Revisar la tasa" se tilda sola).
 * - Plan «.236» (dinero-5 = n8n-10, dueño 14/12/2026): ninguna tasa puede ser 0, y si una cambia más de un 5 % contra la
 *   guardada, no se guarda sin confirmar («¿Seguro? Ayer era Bs X…»): la pantalla pregunta y la tarjeta del asistente avisa.
 */
class ExchangeRates
{
    public const KEYS = ['bcv_usd', 'bcv_eur', 'binance_usd'];

    public const LABELS = ['bcv_usd' => 'BCV dólar', 'bcv_eur' => 'BCV euro', 'binance_usd' => 'Binance'];

    /**
     * Plan «.236»: desde cuánto cambio (en %, contra la tasa guardada) se pregunta «¿Seguro?» antes de guardar. El mismo 5 % de
     * la tasa del formulario de la tienda (StorefrontRules::RATE_GAP_MAX_PCT la toma de aquí).
     */
    public const BIG_CHANGE_PCT = 5;

    /** Cómo se nombra cada tasa en la pregunta («Ayer era Bs 360,00 la Binance…»). */
    private const IN_TEXT = ['bcv_usd' => 'el BCV del dólar', 'bcv_eur' => 'el BCV del euro', 'binance_usd' => 'la Binance'];

    /**
     * Plan «.236»: las tasas que cambian más de un 5 % (estricto: justo 5 % no pregunta). PHP puro. Solo compara las que tenían
     * una tasa guardada mayor que 0 (la primera vez no pregunta). $beforeAt: la fecha (Y-m-d) en que se guardó cada una.
     *
     * @return list<array{key: string, label: string, before: float, after: float, pct: float, before_at: ?string}>
     */
    public static function bigChangesBetween(array $before, array $after, array $beforeAt = []): array
    {
        $out = [];
        foreach (self::KEYS as $key) {
            $old = is_numeric($before[$key] ?? null) ? (float) $before[$key] : 0.0;
            $new = is_numeric($after[$key] ?? null) ? (float) $after[$key] : 0.0;
            if ($old <= 0 || $new <= 0) {
                continue;
            }
            $pct = abs($new - $old) / $old * 100;
            // sin el margen, 378 contra 360 puede dar 5,000000000000001 %
            if ($pct > self::BIG_CHANGE_PCT + 1e-9) {
                $out[] = ['key' => $key, 'label' => self::LABELS[$key], 'before' => $old, 'after' => $new, 'pct' => round($pct, 1),
                    'before_at' => $beforeAt[$key] ?? null];
            }
        }

        return $out;
    }

    /**
     * Plan «.236»: la pregunta de un cambio grande, por ejemplo «¿Seguro? Ayer era Bs 360,00 la Binance y ahora pones Bs 36,00
     * (cambia 90 %).». Cuándo era la de antes: el mismo día «Hace un rato», el día anterior «Ayer», otro día «El 10/12» y, si no
     * se sabe, «Antes». El % sin decimales desde el 10 %; por debajo, con uno («5,1 %»). PHP puro.
     */
    public static function confirmText(array $change, CarbonInterface $today): string
    {
        $at = $change['before_at'] ?? null;
        $when = 'Antes';
        if (is_string($at) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $at)) {
            $day = CarbonImmutable::parse($at);
            $when = match (true) {
                $day->isSameDay($today) => 'Hace un rato',
                $day->isSameDay(CarbonImmutable::parse($today->toDateString())->subDay()) => 'Ayer',
                default => 'El ' . $day->format('d/m'),
            };
        }
        $pct = (float) $change['pct'];
        $pctText = $pct >= 10 ? number_format($pct, 0, ',', '.') : number_format($pct, 1, ',', '.');
        $what = self::IN_TEXT[$change['key']] ?? ('la ' . ($change['label'] ?? $change['key']));

        return "¿Seguro? {$when} era " . self::bs((float) $change['before']) . " {$what} y ahora pones " . self::bs((float) $change['after'])
            . " (cambia {$pctText} %).";
    }

    /** Plan «.236»: las tasas de $values que cambian más de un 5 % contra las guardadas. */
    public function bigChanges(array $values): array
    {
        return self::bigChangesBetween($this->current(), $values, $this->savedOn());
    }

    /** Plan «.236»: el día (Y-m-d, en hora de Caracas) en que se guardó cada tasa activa; las que no tienen fila, no están. */
    public function savedOn(): array
    {
        return array_filter(array_map(fn (?Currency $row) => $row?->created_at?->copy()->timezone(config('app.timezone'))->toDateString(), $this->active()));
    }

    private static function bs(float $value): string
    {
        return 'Bs ' . number_format($value, 2, ',', '.');
    }

    /** Las tasas activas (null si no hay). @return array<string, ?Currency> */
    public function active(): array
    {
        $out = [];
        foreach (self::KEYS as $key) {
            $out[$key] = Currency::whereHas('status', fn ($s) => $s->where('description', 'Activo'))->where('description', $key)->first();
        }

        return $out;
    }

    /** Las tasas de ahora, como números (las activas; si falta alguna, la del setting). @return array<string, ?float> */
    public function current(): array
    {
        $out = [];
        foreach ($this->active() as $key => $row) {
            $value = $row?->value ?? Setting::get("rate_{$key}");
            $out[$key] = $value !== null && $value !== '' ? (float) $value : null;
        }

        return $out;
    }

    /**
     * Guarda las 3 tasas. $values: bcv_usd, bcv_eur y binance_usd (como llegaron: texto o número).
     * Plan «.236»: cada una tiene que ser un número mayor que 0 (si no, InvalidArgumentException y no se guarda nada); si una
     * cambia más de un 5 % y no viene $confirmed, RateChangeNeedsConfirmation (con la pregunta) y tampoco se guarda nada.
     * @return array{bcv_usd: Currency, bcv_eur: Currency, binance_usd: Currency} las filas nuevas
     */
    public function set(array $values, ?int $userId = null, bool $confirmed = false): array
    {
        foreach (self::KEYS as $key) {
            if (!is_numeric($values[$key] ?? null) || (float) $values[$key] <= 0) {
                throw new InvalidArgumentException('La tasa ' . self::LABELS[$key] . ' tiene que ser mayor que 0.');
            }
        }
        if (!$confirmed && ($changes = $this->bigChanges($values)) !== []) {
            throw RateChangeNeedsConfirmation::for($changes);
        }

        return DB::transaction(function () use ($values, $userId) {
            $before = $this->current();
            $active = $this->active();
            $statusActive = Status::firstOrCreate(['description' => 'Activo']);
            $statusInactive = Status::firstOrCreate(['description' => 'Inactivo']);
            // Como siempre: las anteriores se desactivan solo si estaban las tres
            if ($active['bcv_usd'] && $active['bcv_eur'] && $active['binance_usd']) {
                foreach ($active as $row) {
                    $row->status()->associate($statusInactive);
                    $row->save();
                }
            }
            $created = [];
            foreach (self::KEYS as $key) {
                $created[$key] = Currency::create(['description' => $key, 'value' => $values[$key]]);
                $created[$key]->status()->associate($statusActive);
                $created[$key]->save();
            }

            // Para que las órdenes, la caja y las comisiones las vean
            foreach (self::KEYS as $key) {
                Setting::set("rate_{$key}", $values[$key]);
            }
            Setting::set('rate_updated_at', now()->toDateTimeString());

            FinancialAuditLog::record('rates_updated', 'rates', null, $before,
                array_map(fn ($v) => (float) $v, array_intersect_key($values, array_flip(self::KEYS))), null, $userId);
            Calendar::forgetToday();

            return $created;
        });
    }
}
