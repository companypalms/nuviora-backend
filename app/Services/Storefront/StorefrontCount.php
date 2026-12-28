<?php

namespace App\Services\Storefront;

use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Desde cuándo se cuenta el formulario de cada producto (dueño, 28/12/2026: «Sí, apruebo la ficha», FICHA-CUENTA-Y-RESPALDO-DEL-
 * FORMULARIO). Antes había una sola fecha para todos (el primer pedido, de prueba) y «¿Funciona?» dividía los pedidos de unos días
 * entre las visitas de semanas enteras con Releasit.
 *
 * Cada producto tiene la suya y sale sola: el día siguiente al primer día en que el formulario cargó en al menos la mitad de las
 * visitas de Meta (el día del cambio va mezclado con Releasit y Meta no da las horas). Si deja de estar en la página, la cuenta se
 * detiene el día anterior; si vuelve, empieza otra. Solo cuentan los días terminados con 50 visitas o más: con menos no se sabe. El
 * Admin puede corregir la fecha.
 */
class StorefrontCount
{
    /** Con menos visitas de Meta que esto, ese día no dice si el formulario está en la página. */
    public const MIN_VISITS = 50;

    /** El formulario ya está en la página: cargó en al menos esta parte de las visitas. */
    public const ON = 0.5;

    /** Ya no está: ni cargó ni intentó cargar (Releasit de respaldo) en esta parte de las visitas. */
    public const OFF = 0.1;

    /** Las fechas corregidas por el Admin: {"<id del producto>": "2026-12-27"}, en su propia fila de ajustes (sin migración). */
    public const SETTING = 'storefront_count_from';

    /**
     * La última cuenta del producto (PHP puro). `off` es el último día sin el formulario antes de empezar: ahí termina el «antes»
     * con el que se compara.
     *
     * @param array<string, float> $visits las visitas de Meta de cada día terminado
     * @param array<string, int> $views cuántas veces cargó el formulario cada día
     * @param array<string, int> $fallbacks cuántas veces salió Releasit de respaldo (el formulario está, pero falló)
     * @param ?string $manual la fecha que puso el Admin
     * @return ?array{changed: ?string, from: string, to: ?string, off: ?string, auto: ?string, manual: bool}
     */
    public static function episode(array $visits, array $views, array $fallbacks = [], ?string $manual = null): ?array
    {
        ksort($visits);
        $ep = $off = $last = null;
        foreach ($visits as $day => $n) {
            if ($n < self::MIN_VISITS) {
                continue;
            }
            $loaded = ($views[$day] ?? 0) / $n;
            $tried = (($views[$day] ?? 0) + ($fallbacks[$day] ?? 0)) / $n;
            if ($tried < self::OFF) {
                if ($ep !== null && $ep['to'] === null) {
                    // el día en que se quitó también va mezclado: tampoco cuenta (salvo si nunca llegó a cargar en la mitad)
                    $ep['to'] = $ep['auto'] !== null && $last !== null && $last[1] < self::ON ? self::shift($last[0], -1) : self::shift($day, -1);
                }
                $off = $day;
            } elseif ($loaded >= self::ON && ($ep === null || $ep['to'] !== null)) {
                $ep = ['changed' => $day, 'from' => self::shift($day, 1), 'to' => null, 'off' => $off, 'auto' => self::shift($day, 1), 'manual' => false];
            } elseif ($loaded >= self::ON && $ep['auto'] === null) {
                $ep['auto'] = self::shift($day, 1);
            } elseif ($manual !== null && $day >= $manual && $manual > ($off ?? '') && ($ep === null || $ep['to'] !== null)) {
                // carga en menos de la mitad: solo se cuenta porque el Admin puso la fecha, y si se quita, se detiene igual
                $ep = ['changed' => $manual, 'from' => $manual, 'to' => null, 'off' => $off, 'auto' => null, 'manual' => true];
            }
            $last = [$day, $tried];
        }
        if ($manual === null || ($ep['manual'] ?? false)) {
            return $ep;
        }
        // La fecha del Admin vale para esa cuenta: si después el formulario se quitó y volvió, manda la nueva
        if ($ep !== null && $manual > ($ep['off'] ?? '') && ($ep['to'] === null || $manual <= $ep['to'])) {
            return ['changed' => min($manual, $ep['changed']), 'from' => $manual, 'manual' => true] + $ep; // las fallas del día del cambio se siguen viendo
        }
        if (($ep === null || $ep['to'] !== null) && $manual > ($off ?? '')) {
            return ['changed' => $manual, 'from' => $manual, 'to' => null, 'off' => $off, 'auto' => null, 'manual' => true];
        }

        return $ep;
    }

    /** La cuenta de un producto, con la fecha corregida que tenga guardada (o la que se le pase para probarla). */
    public function for(int $productId, ?string $manual = null): ?array
    {
        // Está en la página aunque no se haya dibujado: salió Releasit, no había stock o no había dónde entregar
        $kinds = DB::table('storefront_events')->where('product_id', $productId)->whereIn('kind', ['view', 'fallback', 'carga:agotado', 'carga:sin_lugar'])
            ->where('date', '<', today()->toDateString())->get(['date', 'kind', 'count']);
        $of = fn (bool $view) => $kinds->filter(fn ($r) => ($r->kind === 'view') === $view)->groupBy(fn ($r) => substr((string) $r->date, 0, 10))
            ->map(fn ($g) => (int) $g->sum('count'))->all();

        return self::episode($this->visits($productId), $of(true), $of(false), $manual ?? (self::saved()[$productId] ?? null));
    }

    /**
     * Las visitas que cuenta Meta en las campañas del producto, por día terminado: un día que se leyó por última vez antes de que
     * acabara (Meta dejó de contestar, también si fue solo una de sus cuentas publicitarias) trae solo una parte y no entra. Sin
     * anuncios ese día, no hay fila.
     *
     * @return array<string, float>
     */
    public function visits(int $productId): array
    {
        return DB::table('meta_insights_daily')->where('level', 'campaign')->whereIn('meta_id', self::campaigns($productId))
            ->where('date', '<', today()->toDateString())->groupBy('date', 'meta_ad_account_id')->selectRaw('date, COALESCE(SUM(landing_page_views), 0) v, MAX(synced_at) s')->get()
            ->groupBy(fn ($r) => substr((string) $r->date, 0, 10))
            ->filter(fn ($g, $day) => $g->every(fn ($r) => $r->s === null || substr((string) $r->s, 0, 10) > $day))->map(fn ($g) => (float) $g->sum('v'))->sortKeys()->all();
    }

    /** @return list<string> nunca vacía, para poder usarla en un whereIn */
    public static function campaigns(int $productId): array
    {
        return DB::table('meta_campaigns')->where('product_id', $productId)->pluck('meta_id')->map(fn ($v) => (string) $v)->all() ?: ['-'];
    }

    /** @return array<int, string> */
    public static function saved(): array
    {
        $raw = Setting::get(self::SETTING);

        return array_filter(is_array($raw) ? $raw : [], fn ($v, $k) => (int) $k > 0 && is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v), ARRAY_FILTER_USE_BOTH);
    }

    /** Guarda (o quita, con null) la fecha de un producto sin tocar la de los demás. */
    public static function save(int $productId, ?string $date): void
    {
        DB::transaction(function () use ($productId, $date) {
            Setting::where('key', self::SETTING)->lockForUpdate()->first();
            $dates = self::saved();
            unset($dates[$productId]);
            Setting::set(self::SETTING, (object) ($dates + ($date !== null ? [$productId => $date] : [])));
        });
    }

    public static function shift(string $day, int $days): string
    {
        return Carbon::parse($day)->addDays($days)->toDateString();
    }
}
