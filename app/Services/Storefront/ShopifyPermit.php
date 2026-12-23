<?php

namespace App\Services\Storefront;

use App\Models\InventoryAuditLog;
use App\Models\Setting;
use App\Services\Business\Holidays;
use App\Services\Calendar\Calendar;
use App\Services\Calendar\CalendarSettings;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Psr\Http\Message\RequestInterface;
use SensitiveParameter;
use Throwable;

/**
 * El «Permiso de Shopify» (dueño, 23/12/2026, «Sí, prográmalo»; ficha guias/trabajo/FICHA-PERMISO-DE-SHOPIFY.md): la firma que el
 * dueño crea en Shopify para cada dominio y que el sistema muestra al abrir sus landings, para que el filtro contra robots lo deje
 * pasar. La usan el vigilante (StoreWatch) y lo que el chat lee de la landing (StoreChat\LandingText). Probada el 23/12/2026 con
 * Shopify frenando: 20 de 20 con ella y 0 de 20 sin ella.
 *
 * - Se guarda cifrada (settings › shopify_permits, por dominio) y nunca sale del servidor: ni a la pantalla, ni a la auditoría, ni a
 *   los errores.
 * - Viaja solo a su dominio exacto y por https. Se pone y se saca en cada salto (middleware), así una página que manda a otra
 *   dirección no se la lleva.
 * - Nunca deja peor que sin ella: si con la firma contestan que no, quien la usa pide la página otra vez sin firma (refused).
 */
class ShopifyPermit
{
    public const SETTING = 'shopify_permits';

    /** Cómo le fue la última vez a cada firma: {dominio: {"at": "…", "ok": bool}}. Aparte, para no pisar las firmas. */
    public const CHECKS = 'shopify_permit_checks';

    /** A qué dominio terminan llegando las landings de otro («nuviora.shop» que manda a «www.nuviora.shop»): la firma va para el de llegada. */
    public const MOVES = 'shopify_permit_moves';

    public const RULE = 'store_permit';

    /** @return array<string, array{input: string, signature: string, expires_at: int}> por dominio exacto, cifradas, también las vencidas */
    private function all(): array
    {
        return array_filter((array) Setting::get(self::SETTING, []), fn ($p) => is_array($p) && isset($p['input'], $p['signature'], $p['expires_at']));
    }

    /** Las firmas que sirven ahora, ya descifradas. Una que no se puede leer (cambió la clave del servidor) no cuenta. */
    private function active(): array
    {
        $out = [];
        foreach ($this->all() as $host => $p) {
            if ((int) $p['expires_at'] > now()->timestamp) {
                try {
                    $out[$host] = ['input' => Crypt::decryptString($p['input']), 'signature' => Crypt::decryptString($p['signature'])];
                } catch (Throwable) {
                }
            }
        }

        return $out;
    }

    /**
     * Lo que pone la firma en cada visita, también después de cada salto: solo si va por https al dominio exacto de esa firma. A
     * cualquier otra dirección va sin ella.
     *
     * @param ?array $permits las firmas a usar (null = las guardadas que sirven)
     */
    public function middleware(?array $permits = null): Closure
    {
        $permits ??= $this->active();

        return fn (callable $next) => function (RequestInterface $request, array $options) use ($next, $permits) {
            foreach (ShopifyPermitRules::HEADERS as $name) {
                $request = $request->withoutHeader($name);
            }
            $permit = $permits[ShopifyPermitRules::host((string) $request->getUri()) ?? ''] ?? null;
            if ($permit !== null) {
                $request = $request->withHeader('Signature-Input', $permit['input'])->withHeader('Signature', $permit['signature'])
                    ->withHeader('Signature-Agent', ShopifyPermitRules::AGENT);
            }

            return $next($request, $options);
        };
    }

    /** Si a esta dirección se le mostró una firma. */
    public function signs(string $url): bool
    {
        return isset($this->active()[ShopifyPermitRules::host($url) ?? '']);
    }

    /** Si la respuesta de esa dirección puede ser por la firma que se le mostró: hay que pedirla otra vez sin ella. */
    public function refused(int $status, string $url): bool
    {
        return in_array($status, ShopifyPermitRules::REFUSED, true) && $this->signs($url);
    }

    /** Cómo está el permiso de un dominio: «none», «expired», «refused», «ok» (la última visita con ella abrió) o «untested». */
    public function state(string $host): string
    {
        $permit = $this->all()[$host] ?? null;
        $check = ((array) Setting::get(self::CHECKS, []))[$host] ?? null;

        return match (true) {
            $permit === null => 'none',
            (int) $permit['expires_at'] <= now()->timestamp => 'expired',
            !is_array($check) => 'untested',
            default => !empty($check['ok']) ? 'ok' : 'refused',
        };
    }

    /**
     * Por qué el permiso no deja ver esas direcciones, para el aviso tranquilo del vigilante. Sin ninguna firma guardada no dice nada:
     * todo sigue como antes de este permiso.
     *
     * @param list<string> $urls
     */
    public function hint(array $urls): string
    {
        $hosts = array_unique(array_filter(array_map(fn (string $url) => $this->hostOf($url), $urls)));

        return $this->all() === [] ? '' : ShopifyPermitRules::blindHint(array_combine($hosts, array_map([$this, 'state'], $hosts)));
    }

    /** El dominio que necesita la firma para esa dirección: a donde llega, si se sabe. */
    private function hostOf(string $url): ?string
    {
        $host = ShopifyPermitRules::host($url);

        return $host === null ? null : (((array) Setting::get(self::MOVES, []))[$host] ?? $host);
    }

    /** Anota a qué dominio llegó cada uno. @param array<string, string> $arrived */
    public function moved(array $arrived): void
    {
        $before = (array) Setting::get(self::MOVES, []);
        $after = array_filter($arrived + $before, fn (string $to, string $from) => $to !== $from, ARRAY_FILTER_USE_BOTH);
        if ($after != $before) {
            Setting::set(self::MOVES, $after);
        }
    }

    /** Cómo le fue a cada firma en una vuelta del vigilante o en «Probar ahora». @param array<string, bool> $seen */
    public function note(array $seen, CarbonImmutable $now): void
    {
        $seen = array_intersect_key($seen, $this->all());
        if ($seen !== []) {
            $at = $now->setTimezone(config('app.timezone'))->toDateTimeString();
            Setting::set(self::CHECKS, array_map(fn (bool $ok) => ['at' => $at, 'ok' => $ok], $seen) + (array) Setting::get(self::CHECKS, []));
        }
    }

    /**
     * La parte «Permiso de Shopify» de la pantalla: cada dominio de tus anuncios encendidos y de «Direcciones de tu tienda» (y los que
     * ya tienen firma), sin la firma. Primero los que tienen más landings.
     *
     * @return list<array{host: string, landings: int, state: string, expires_on: ?string, left: ?int, seen: ?string}>
     */
    public function panel(): array
    {
        $permits = $this->all();
        $checks = (array) Setting::get(self::CHECKS, []);
        $live = $this->liveHosts();
        $hosts = array_values(array_unique([...array_keys($live), ...array_keys($permits), ...$this->ownHosts()]));
        usort($hosts, fn (string $a, string $b) => [-($live[$a] ?? 0), $a] <=> [-($live[$b] ?? 0), $b]);
        $zone = app(CalendarSettings::class)->timezone();

        return array_map(function (string $host) use ($permits, $checks, $live, $zone) {
            $expires = isset($permits[$host]) ? self::date((int) $permits[$host]['expires_at']) : null;
            $state = $this->state($host);
            $at = in_array($state, ['ok', 'refused'], true) ? CarbonImmutable::parse($checks[$host]['at'], config('app.timezone'))->setTimezone($zone) : null;
            $today = $at?->isSameDay(CarbonImmutable::now($zone)) ?? false;

            return ['host' => $host, 'landings' => $live[$host] ?? 0, 'state' => $state, 'expires_on' => $expires,
                'left' => $expires !== null ? $this->left($expires, CarbonImmutable::now()) : null,
                'seen' => $at === null ? null : ($today ? 'hoy a ' : '') . StoreWatchRules::sinceText($at, $today) . ' (hora de ' . CalendarSettings::ZONES[$zone] . ')'];
        }, $hosts);
    }

    /**
     * Guarda la firma de un dominio. Antes la prueba: si Shopify no la acepta, no se guarda. La que ya sirve solo se cambia por una que
     * abrió: si ahora no se puede probar, queda la de antes.
     *
     * @return array{error: ?string, message: string}
     */
    public function save(string $host, #[SensitiveParameter] string $input, #[SensitiveParameter] string $signature): array
    {
        // También con o sin «www.»: la firma es para el dominio al que llega la página
        $bare = fn (string $h) => preg_replace('/^www\./', '', $h);
        if (!in_array($bare($host), array_map($bare, array_column($this->panel(), 'host')), true)) {
            return ['error' => 'Ese dominio no es de tus anuncios ni está en «Direcciones de tu tienda».', 'message' => ''];
        }
        $new = ShopifyPermitRules::parse($input, $signature, now()->timestamp);
        if (isset($new['error'])) {
            return ['error' => $new['error'], 'message' => ''];
        }
        $probe = $this->probe($host, $new);
        $had = $this->state($host);
        $kept = in_array($had, ['none', 'expired'], true) ? '' : ' La que tenías sigue puesta.';
        if ($probe['result'] === 'refused') {
            return ['error' => "Shopify no aceptó esa firma, así que no la guardé. Mira que sea para {$host} (con y sin «www.» son distintas) y que los dos valores sean de la misma firma."
                . $kept, 'message' => ''];
        }
        if ($probe['result'] === 'moved') {
            return ['error' => "No la guardé: {$probe['message']}" . $kept, 'message' => ''];
        }
        if (in_array($had, ['ok', 'untested'], true) && !in_array($probe['result'], ['works', 'open'], true)) {
            return ['error' => "No la guardé todavía. {$probe['message']}{$kept}", 'message' => ''];
        }
        $before = $this->all()[$host] ?? null;
        DB::transaction(function () use ($host, $new) {
            Setting::set(self::SETTING, [$host => ['input' => Crypt::encryptString($new['input']), 'signature' => Crypt::encryptString($new['signature']),
                'expires_at' => $new['expires_at']]] + $this->all());
            Setting::set(self::CHECKS, array_diff_key((array) Setting::get(self::CHECKS, []), [$host => 1]));
        });
        $this->noteProbe($host, $probe);
        $this->changed($host, $before, ['expires_at' => $new['expires_at']]);

        return ['error' => null, 'message' => "Guardado el permiso de {$host}. " . $probe['message']];
    }

    /** Quita la firma de un dominio: el sistema vuelve a abrir sus landings sin ella, como antes. */
    public function remove(string $host): void
    {
        $before = $this->all()[$host] ?? null;
        if ($before === null) {
            return;
        }
        DB::transaction(function () use ($host) {
            Setting::set(self::SETTING, array_diff_key($this->all(), [$host => 1]));
            Setting::set(self::CHECKS, array_diff_key((array) Setting::get(self::CHECKS, []), [$host => 1]));
        });
        $this->changed($host, $before, null);
    }

    /** «Probar ahora», con la firma guardada. @return array{result: string, message: string} */
    public function test(string $host): array
    {
        $permit = $this->active()[$host] ?? null;
        if ($permit === null) {
            return ['result' => 'none', 'message' => "No hay una firma que sirva para {$host}: pega una nueva."];
        }
        $probe = $this->probe($host, $permit);
        $this->noteProbe($host, $probe);

        return $probe;
    }

    /** «Tu día»: las firmas cuyo aviso (7 y 1 día antes) toca hoy. @return list<array{host: string, expires_on: string, left: int}> */
    public function forCalendar(CarbonImmutable $now): array
    {
        $today = $now->setTimezone(config('app.timezone'))->toDateString();
        $holidays = Holidays::dates();
        $out = [];
        foreach ($this->all() as $host => $p) {
            $expires = self::date((int) $p['expires_at']);
            $days = array_map(fn (int $stage) => ShopifyPermitRules::reminderDay($expires, $stage, $holidays), ShopifyPermitRules::STAGES);
            if (in_array($today, $days, true) && (int) $p['expires_at'] > $now->getTimestamp()) {
                $out[] = ['host' => (string) $host, 'expires_on' => $expires, 'left' => $this->left($expires, $now)];
            }
        }
        usort($out, fn ($a, $b) => [$a['left'], $a['host']] <=> [$b['left'], $b['host']]);

        return $out;
    }

    /**
     * Abre una landing de ese dominio dos veces a la vez, con la firma y sin ella: así se sabe si Shopify la acepta y si hoy hace falta.
     *
     * @return array{result: string, message: string} «works», «open», «moved», «refused», «busy» o «failed»
     */
    private function probe(string $host, #[SensitiveParameter] array $permit): array
    {
        $urls = array_column($this->targets(), 'url');
        $url = array_values(array_filter($urls, fn (string $u) => ShopifyPermitRules::host($u) === $host))[0] ?? "https://{$host}/";
        $visit = fn (Pool $pool, string $as, array $permits) => $pool->as($as)->withMiddleware($this->middleware($permits))
            ->withUserAgent(StoreWatchRules::USER_AGENT)->withHeaders(['Accept' => 'text/html,application/xhtml+xml'])
            ->timeout(StoreWatchRules::TIMEOUT)->connectTimeout(StoreWatchRules::CONNECT_TIMEOUT)
            ->withOptions(StoreWatch::REDIRECTS)->get($url);
        $r = Http::pool(fn (Pool $pool) => [$visit($pool, 'with', [$host => $permit]), $visit($pool, 'without', [])]);
        $verdict = fn (mixed $x) => $x instanceof Response
            ? StoreWatchRules::verdict($x->status(), $x->body(), parse_url(StoreWatch::arrived($x, $url), PHP_URL_PATH) ?: null, null, $x->header(StoreWatchRules::CHALLENGE_HEADER))
            : StoreWatchRules::verdict(null, '', null, 'connect');
        [$with, $without] = [$verdict($r['with']), $verdict($r['without'])];
        $status = $r['with'] instanceof Response ? $r['with']->status() : null;
        $to = $r['with'] instanceof Response ? ShopifyPermitRules::host(StoreWatch::arrived($r['with'], $url)) : $host;

        return match (true) {
            $to !== $host => ['result' => 'moved', 'message' => $to === null ? "{$host} manda a una dirección que no es de tu tienda: revísala en Shopify."
                : "{$host} manda a {$to}: en Shopify, crea la firma para {$to}."],
            $with['ok'] === true && $without['ok'] === null => ['result' => 'works', 'message' => 'Funciona: Shopify frena al sistema sin la firma y con ella lo deja pasar.'],
            $with['ok'] === true => ['result' => 'open', 'message' => 'Con la firma abre. Ahora mismo Shopify tampoco frena sin ella, así que todavía no se sabe si la acepta.'],
            $status === 429 => ['result' => 'busy', 'message' => 'Shopify contestó que hay demasiadas visitas seguidas. Prueba otra vez en unos minutos.'],
            in_array($status, ShopifyPermitRules::REFUSED, true) && $without['ok'] !== false => ['result' => 'refused', 'message' => 'Shopify no acepta esta firma. Crea otra y pégala aquí.'],
            default => ['result' => 'failed', 'message' => 'La página no abrió, así que no se pudo probar la firma: ' . $with['reason']],
        };
    }

    private function noteProbe(string $host, array $probe): void
    {
        if (in_array($probe['result'], ['works', 'open', 'refused'], true)) {
            $this->note([$host => $probe['result'] !== 'refused'], CarbonImmutable::now());
        }
    }

    /** La auditoría (sin la firma: solo de qué dominio y hasta cuándo) y «Tu día», que se vuelve a armar. */
    private function changed(string $host, ?array $before, ?array $after): void
    {
        $plain = fn (?array $p) => ['domain' => $host, 'set' => $p !== null, 'expires_on' => $p !== null ? self::date((int) $p['expires_at']) : null];
        InventoryAuditLog::record('storefront_shopify_permit', 'setting', null, $plain($before), $plain($after), 'Cambiado en ' . ShopifyPermitRules::PLACE . '.');
        Calendar::forgetToday();
    }

    /** Cuántas landings con anuncios encendidos tiene cada dominio exacto. @return array<string, int> */
    private function liveHosts(): array
    {
        return array_count_values(array_filter(array_map(fn (array $t) => $this->hostOf($t['url']), $this->targets())));
    }

    /** Los de «Direcciones de tu tienda». @return list<string> */
    private function ownHosts(): array
    {
        return array_values(array_filter(array_map([ShopifyPermitRules::class, 'host'], StorefrontCatalog::settings()['allowed_origins'])));
    }

    /** Las landings que revisa el vigilante (solo lee la base); si falla, ninguna. */
    private function targets(): array
    {
        return rescue(fn () => app(StoreWatch::class)->targets(), []);
    }

    private static function date(int $timestamp): string
    {
        return CarbonImmutable::createFromTimestamp($timestamp, config('app.timezone'))->toDateString();
    }

    private function left(string $expiresOn, CarbonImmutable $now): int
    {
        return (int) CarbonImmutable::parse($now->setTimezone(config('app.timezone'))->toDateString())->diffInDays(CarbonImmutable::parse($expiresOn), false);
    }
}
