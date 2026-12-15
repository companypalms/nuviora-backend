<?php

namespace App\Services\Storefront;

use App\Models\StoreDomain;
use App\Notifications\MetaWorkNotification;
use App\Services\Calendar\Calendar;
use App\Services\Calendar\CalendarSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * El aviso antes de que venza el dominio de la tienda (tienda-11; dueño, 14/12/2026: el de nuviora.shop venció el 05/12/2026).
 * Cada mañana a las 6:10 (tienda:dominios) lee en el registro público del dominio (RDAP: el servidor sale de la lista de IANA,
 * sin claves ni datos personales) cuándo vence cada dominio de la tienda: los de las landings con campañas prendidas (las de
 * ahora y las de los últimos 60 días) y los de «Direcciones de tu tienda» (los *.myshopify.com no, son de Shopify). No depende
 * del vigilante: con «La landing no abre» apagado, saca las landings de los anuncios prendidos sin abrir ninguna página.
 *
 * - 30, 7 y 1 día antes (StoreWatchRules::stage; el sábado, el que caería domingo) suena en ámbar la campanita de los Admin
 *   activos y sale ese día en «Tu día» «Renueva tu dominio X». Una vez por aviso; el domingo lee pero no avisa.
 * - Si el registro no contesta, se queda la última fecha. Si en 7 días nunca dio una fecha, sale una vez en «Tu día» «Mira
 *   cuándo vence tu dominio X» (sin campanita). Si la fecha cambia (se renovó), los avisos empiezan de cero.
 * - El interruptor es el recordatorio fijo «Renovar el dominio»: apagado, no lee nada ni avisa.
 * Si el dominio vence igual y la página deja de abrir, avisa el vigilante (StoreWatch).
 */
class StoreDomains
{
    public const RULE = 'store_domain';

    private const IANA_CACHE = 'storefront.rdap.iana';

    private const TIMEOUT = 20;

    public function enabled(): bool
    {
        return (bool) (app(CalendarSettings::class)->rules()[self::RULE]['on'] ?? true);
    }

    /**
     * Los dominios que se miran hoy. Los de las landings con campañas prendidas ahora quedan vistos hoy (last_seen_at) y los de
     * «Direcciones de tu tienda» que todavía no estaban se anotan (con $dry, no se guarda nada).
     *
     * @return list<StoreDomain>
     */
    public function domains(CarbonImmutable $now, bool $dry = false): array
    {
        // Los de los anuncios prendidos de ahora (StoreWatch::targets solo lee la base): así no depende de que el vigilante corra
        $live = [];
        try {
            $live = array_values(array_unique(array_filter(array_column(app(StoreWatch::class)->targets(), 'domain'))));
        } catch (Throwable $e) {
            report($e);
        }
        if (!$dry) {
            foreach ($live as $domain) {
                StoreDomain::updateOrCreate(['domain' => $domain], ['last_seen_at' => $now]);
            }
        }
        $names = StoreDomain::where('last_seen_at', '>=', $now->subDays(StoreWatchRules::SEEN_DAYS))->orderBy('domain')->pluck('domain')->all();
        array_push($names, ...$live);
        foreach (StorefrontCatalog::settings()['allowed_origins'] as $origin) {
            $domain = StoreWatchRules::domainOf(parse_url((string) $origin, PHP_URL_HOST));
            if ($domain !== null) {
                $names[] = $domain;
            }
        }
        $out = [];
        foreach (array_values(array_unique($names)) as $name) {
            $row = StoreDomain::firstOrNew(['domain' => $name]);
            if (!$row->exists && !$dry) {
                $row->save();
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * La fecha de vencimiento en el registro ("Y-m-d", en hora de Venezuela) o, si no se pudo, por qué.
     *
     * @return array{expires_on: ?string, error: ?string}
     */
    public function lookup(string $domain): array
    {
        $iana = $this->iana();
        if ($iana === null) {
            return ['expires_on' => null, 'error' => 'El registro no contestó.'];
        }
        $base = StoreWatchRules::rdapBase($iana, $domain);
        if ($base === null) {
            return ['expires_on' => null, 'error' => 'Ese dominio no tiene registro público.'];
        }
        try {
            $r = Http::timeout(self::TIMEOUT)->accept('application/rdap+json, application/json')->get($base . 'domain/' . rawurlencode($domain));
        } catch (Throwable) {
            return ['expires_on' => null, 'error' => 'El registro no contestó.'];
        }
        if (!$r->successful()) {
            return ['expires_on' => null, 'error' => "El registro no contestó (error {$r->status()})."];
        }
        $date = StoreWatchRules::expirationOf((array) $r->json());
        if ($date === null) {
            return ['expires_on' => null, 'error' => 'El registro no dio la fecha de vencimiento.'];
        }
        try {
            return ['expires_on' => CarbonImmutable::parse($date)->setTimezone(config('app.timezone'))->toDateString(), 'error' => null];
        } catch (Throwable) {
            return ['expires_on' => null, 'error' => 'El registro no dio la fecha de vencimiento.'];
        }
    }

    /**
     * Una corrida: lee cada dominio, avisa lo que toca hoy y lo anota. Con $dry lee pero no guarda ni avisa.
     *
     * @return array{enabled: bool, lines: list<string>}
     */
    public function run(CarbonImmutable $now, bool $dry = false): array
    {
        if (!$this->enabled()) {
            return ['enabled' => false, 'lines' => []];
        }
        $now = $now->setTimezone(config('app.timezone'));
        $today = $now->toDateString();
        $lines = [];
        foreach ($this->domains($now, $dry) as $row) {
            $found = $this->lookup($row->domain);
            $reminded = (array) ($row->reminded ?? []);
            $row->checked_at = $now;
            if ($found['expires_on'] !== null) {
                if ($row->expires_on?->toDateString() !== $found['expires_on']) {
                    $reminded = []; // se renovó, o es la primera fecha: los avisos empiezan de cero
                }
                $row->fill(['expires_on' => $found['expires_on'], 'last_error' => null]);
            } else {
                $row->last_error = $found['error'];
            }
            $expires = $row->expires_on?->toDateString();
            $left = $expires !== null ? (int) CarbonImmutable::parse($today)->diffInDays(CarbonImmutable::parse($expires), false) : null;
            if ($expires !== null) {
                $stage = StoreWatchRules::stage($left, $now->isSaturday());
                if (!$now->isSunday() && $stage !== null && !isset($reminded[$expires][$stage])) {
                    if (!$dry) {
                        $this->ring(StoreWatchRules::domainBell($row->domain, $left, $expires));
                    }
                    $reminded[$expires][$stage] = $today;
                }
            } elseif (!$now->isSunday() && !isset($reminded['unknown']) && $row->created_at !== null
                && $row->created_at->lte($now->subDays(StoreWatchRules::UNKNOWN_DAYS))) {
                $reminded['unknown'] = $today; // sale una sola vez en «Tu día», sin campanita
            }
            $row->reminded = $reminded;
            if (!$dry) {
                $row->save();
            }
            $lines[] = $expires !== null
                ? "{$row->domain} · vence el " . CarbonImmutable::parse($expires)->format('d/m/Y') . ' (' . ($left === 1 ? '1 día' : "{$left} días") . ')'
                : "{$row->domain} · sin fecha: {$row->last_error}";
        }
        if (!$dry) {
            Calendar::forgetToday();
        }

        return ['enabled' => true, 'lines' => $lines];
    }

    /**
     * «Tu día»: los dominios con un aviso de hoy, o con «sin fecha» de hoy.
     *
     * @return list<array{domain: string, kind: string, expires_on: ?string, left: ?int, last_error: ?string}>
     */
    public function forCalendar(CarbonImmutable $now): array
    {
        $today = $now->setTimezone(config('app.timezone'))->toDateString();
        $out = [];
        foreach (StoreDomain::orderBy('domain')->get() as $row) {
            $reminded = (array) ($row->reminded ?? []);
            $expires = $row->expires_on?->toDateString();
            if ($expires !== null && in_array($today, array_map('strval', (array) ($reminded[$expires] ?? [])), true)) {
                $out[] = ['domain' => $row->domain, 'kind' => 'expires', 'expires_on' => $expires,
                    'left' => (int) CarbonImmutable::parse($today)->diffInDays(CarbonImmutable::parse($expires), false), 'last_error' => $row->last_error];
            } elseif (($reminded['unknown'] ?? null) === $today) {
                $out[] = ['domain' => $row->domain, 'kind' => 'unknown', 'expires_on' => null, 'left' => null, 'last_error' => $row->last_error];
            }
        }

        return $out;
    }

    /** La lista de IANA (guardada 7 días); null si no se pudo leer. */
    private function iana(): ?array
    {
        $cached = Cache::get(self::IANA_CACHE);
        if (is_array($cached)) {
            return $cached;
        }
        try {
            $r = Http::timeout(self::TIMEOUT)->acceptJson()->get(StoreWatchRules::IANA_URL);
        } catch (Throwable) {
            return null;
        }
        $json = $r->successful() ? $r->json() : null;
        if (!is_array($json) || !is_array($json['services'] ?? null)) {
            return null;
        }
        Cache::put(self::IANA_CACHE, $json, now()->addDays(StoreWatchRules::IANA_CACHE_DAYS));

        return $json;
    }

    /** La campanita en ámbar a cada Admin activo. */
    private function ring(string $text): void
    {
        try {
            foreach (StoreWatch::owners() as $owner) {
                $owner->notify(new MetaWorkNotification('store_domain', $text, '/calendario'));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
