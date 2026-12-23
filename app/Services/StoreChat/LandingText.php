<?php

namespace App\Services\StoreChat;

use App\Models\Landing;
use App\Models\MetaAd;
use App\Models\MetaAdLandingChange;
use App\Models\Product;
use App\Services\Meta\Landings\LandingRules;
use App\Services\Meta\Landings\LandingUrl;
use App\Services\Storefront\ShopifyPermit;
use App\Services\Storefront\StorefrontCatalog;
use App\Services\Storefront\StorefrontRules;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Lo que dice la landing de un producto, para el chat de la tienda (dueño, 15/12/2026, pregunta 3 del proyecto del chat en
 * las landings, la (A): «el sistema la lee una vez al día, sin sus precios; si dice algo distinto de la ficha, manda la
 * ficha»). Solo lee la página pública; nunca cambia Shopify.
 *
 * - Solo lee direcciones de «Direcciones de tu tienda» (Formulario de la tienda › Ajustes), nunca otra; una página que
 *   manda a otra dirección que no está ahí tampoco se lee.
 * - Saca los scripts, los estilos, el menú, el pie, los botones y las reseñas (nombres de clientes y testimonios: el chat
 *   nunca los da); junta los espacios; quita todo monto (en dólares y en
 *   bolívares) y los % de descuento (si no, la revisión los tomaría por números permitidos y el chat podría dar el precio de
 *   la página en vez del del formulario); tapa teléfonos y correos; corta en 6.000 letras.
 * - Se guarda 24 horas por dirección («Volver a leer» la borra). Si falla, el chat sigue sin ese texto y «Lo que sabe el
 *   chat» lo dice; la falla se recuerda 1 hora, para no hacer esperar 8 segundos a cada pregunta.
 */
class LandingText
{
    public const MAX = 6000;

    public const HOURS = 24;

    private const FAIL_MINUTES = 60;

    private const TIMEOUT_SECONDS = 8;

    private const MAX_BYTES = 3_000_000;

    private const REDIRECTS = 2;

    private const VISIT_DAYS = 30;

    private const OPTIONS_MINUTES = 10;

    /**
     * Un bloque de reseñas o testimonios, por su class o su id (Judge.me, Loox, Shopify Product Reviews, Stamped, Yotpo,
     * Okendo, Rivyo o los del tema). "preview" no cuenta (la vista previa de las fotos del producto).
     */
    private const REVIEWS = '/(?<!p)review|testimon|rese(?:ñ|n)a|opinion|jdgm|judge-?me|loox|\bspr-|stamped|yotpo|okendo|rivyo/iu';

    /**
     * Lo que dice la página (de la caché si se leyó en las últimas 24 horas). null: sin dirección.
     *
     * @return ?array{url: string, ok: bool, text: string, at: string, error: ?string}
     */
    public function read(?string $url, bool $fresh = false): ?array
    {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }
        $origins = StorefrontCatalog::settings()['allowed_origins'];
        $target = self::target($url, $origins);
        if ($target === null) {
            return self::fail($url, 'Esa dirección no está en «Direcciones de tu tienda» (Formulario de la tienda › Ajustes): el chat no la lee.');
        }
        $key = self::key($target);
        if (!$fresh && is_array($hit = Cache::get($key))) {
            return $hit;
        }
        $result = $this->fetch($url, $target['fetch'], $origins);
        Cache::put($key, $result, $result['ok'] ? now()->addHours(self::HOURS) : now()->addMinutes(self::FAIL_MINUTES));

        return $result;
    }

    /** «Volver a leer»: la próxima pregunta la lee otra vez. */
    public function forget(string $url): void
    {
        $target = self::target($url, StorefrontCatalog::settings()['allowed_origins']);
        if ($target !== null) {
            Cache::forget(self::key($target));
        }
    }

    /**
     * Las landings del producto (tabla landings), la de más visitas de los últimos 30 días primero (10 minutos).
     *
     * @return list<array{url: string, label: string, visits: int, readable: bool}>
     */
    public function options(Product $product): array
    {
        $list = Cache::remember("store-chat:landings:{$product->id}", now()->addMinutes(self::OPTIONS_MINUTES), function () use ($product) {
            $landings = Landing::where('product_id', $product->id)->orderBy('id')->get(['id', 'url', 'name']);
            $visits = $landings->isEmpty() ? [] : $this->visits($landings->pluck('id')->map(fn ($v) => (int) $v)->all());

            return $landings->map(fn (Landing $l) => ['url' => (string) $l->url, 'label' => $l->label(), 'visits' => (int) ($visits[$l->id] ?? 0)])
                ->sortBy([['visits', 'desc']])->values()->all();
        });
        $origins = StorefrontCatalog::settings()['allowed_origins'];

        return array_map(fn ($l) => $l + ['readable' => self::target($l['url'], $origins) !== null], $list);
    }

    /** La de entrada: la de más visitas que se puede leer (o, si ninguna, la de más visitas). */
    public function defaultUrl(Product $product): ?string
    {
        $options = $this->options($product);
        foreach ($options as $o) {
            if ($o['readable']) {
                return $o['url'];
            }
        }

        return $options[0]['url'] ?? null;
    }

    /**
     * Qué se lee de una dirección: su origen tiene que estar en «Direcciones de tu tienda» (con o sin "www."). Se lee en el
     * origen que escribió el dueño, con la ruta y solo el `view` de Shopify (sin UTM ni nada más). PHP puro.
     *
     * @param list<string> $origins
     * @return ?array{key: string, fetch: string}
     */
    public static function target(string $url, array $origins): ?array
    {
        $p = parse_url(trim($url));
        $origin = StorefrontRules::origin(trim($url));
        if ($p === false || $origin === null) {
            return null;
        }
        $bare = fn (string $o) => preg_replace('#^(https?://)www\.#i', '$1', strtolower(rtrim($o, '/')));
        $match = null;
        foreach ($origins as $o) {
            if ($bare((string) $o) === $bare($origin)) {
                $match = rtrim((string) $o, '/');
                break;
            }
        }
        if ($match === null) {
            return null;
        }
        $path = '/' . ltrim((string) ($p['path'] ?? '/'), '/');
        parse_str((string) ($p['query'] ?? ''), $query);
        $view = is_string($query['view'] ?? null) ? trim($query['view']) : '';
        $fetch = $match . $path . ($view !== '' ? '?view=' . rawurlencode($view) : '');

        return ['key' => LandingUrl::normalize($fetch) ?? $fetch, 'fetch' => $fetch];
    }

    /**
     * El texto de la página como lo lee el chat (PHP puro): sin scripts, estilos, menú, pie, formularios ni botones; una
     * línea por bloque, sin repetidas, sin montos ni % de descuento, con teléfonos y correos tapados, hasta 6.000 letras.
     */
    public static function clean(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $dom = new \DOMDocument();
            $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
            $xp = new \DOMXPath($dom);
            $drop = $xp->query('//head|//script|//style|//noscript|//template|//svg|//iframe|//nav|//header|//footer|//form|//button|//select|//input|//textarea'
                . '|//cart-drawer|//cart-notification|//menu-drawer|//header-drawer|//predictive-search|//details-modal'
                . '|//*[contains(@class, "shopify-section-group-header-group") or contains(@class, "shopify-section-group-footer-group")]'
                . '|//*[starts-with(@id, "shopify-section-") and (contains(@id, "header") or contains(@id, "footer") or contains(@id, "announcement"))]');
            $nodes = $drop ? iterator_to_array($drop) : [];
            // las reseñas y los testimonios: traen nombres de clientes y lo que cuentan; el chat nunca da testimonios y eso no se
            // le manda a la IA
            foreach ($xp->query('//body//*[(@class or @id) and not(self::main)]') ?: [] as $node) {
                if ($node instanceof \DOMElement && preg_match(self::REVIEWS, $node->getAttribute('class') . ' ' . $node->getAttribute('id'))) {
                    $nodes[] = $node;
                }
            }
            foreach ($nodes as $node) {
                $node->parentNode?->removeChild($node);
            }
            $body = $dom->getElementsByTagName('body')->item(0) ?? $dom->documentElement;
            $out = $body ? (string) $dom->saveHTML($body) : '';
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $out = (string) preg_replace('#<(?:br|hr|/p|/div|/li|/h[1-6]|/tr|/td|/th|/section|/article|/dd|/dt|/blockquote|/summary|/details)\b[^>]*>#i', "\n", $out);
        // los montos se quitan también de una línea a la otra ("8.394" en un bloque y "Bs" en el siguiente)
        $text = self::withoutAmounts(html_entity_decode(strip_tags($out), ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);

        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = (string) preg_replace(['/[\s\x{00A0}\x{200B}]+/u', '/^[\s\-–—:·|\/•]+|[\s\-–—:·|\/•]+$/u'], [' ', ''], self::withoutAmounts($line));
            // una línea sin letras (un número suelto, un signo) o repetida no dice nada
            if ($line === '' || !preg_match('/\p{L}{2,}/u', $line) || isset($lines[$line])) {
                continue;
            }
            $lines[$line] = true;
        }
        $text = StoreChatRules::mask(implode("\n", array_keys($lines)));
        if (mb_strlen($text) <= self::MAX) {
            return $text;
        }
        $cut = mb_substr($text, 0, self::MAX);
        $space = max((int) mb_strrpos($cut, "\n"), (int) mb_strrpos($cut, ' '));

        return rtrim($space > self::MAX * 0.8 ? mb_substr($cut, 0, $space) : $cut);
    }

    /**
     * Sin montos ni % de descuento (PHP puro): "$29,99", "29.99$", "USD 30", "30 dólares", "Bs 8.394", "8.394,00 Bs.",
     * "Bs.D 8.394", "VED 8.394", "50% OFF" y "-50 %" se quitan; también el número que va después de "Precio", "Antes",
     * "Ahora", "Oferta", "Total" o "Solo por" ("Precio 45.000", "Antes 59.900 Ahora 39.900", "Oferta 2x 15.000"). Los demás
     * números (tallas, gramos, días) quedan.
     */
    public static function withoutAmounts(string $text, bool $keepLines = false): string
    {
        $bs = 'Bs\.?(?:\s?[SFD]\b\.?)?';
        $currency = '(?:US\$|U\$S|USD|\$|€|EUR|VES|VED|VEF|REF\.?|' . $bs . ')';
        $text = (string) preg_replace([
            '/(?<![\p{L}\d])' . $currency . '\s*\d[\d.,]*/iu',
            '/\d[\d.,]*\s*(?:US\$|USD|\$|€|EUR|euros?|d[oó]lares?|bol[ií]vares?|' . $bs . '|VES|VED|VEF|REF)(?![\p{L}])/iu',
            '/[-−–]?\s*\d+(?:[.,]\d+)?\s*%\s*(?:OFF\b|de\s+descuento\b|dcto\b\.?|desc\b\.?)?/iu',
            // un precio sin moneda, después de su palabra (de 2 cifras o más: "Ahora 3 veces más rápido" queda)
            '/(?<![\p{L}])(?:precio(?:\s+(?:de\s+)?(?:hoy|especial|normal|regular|final|oferta))?|antes|ahora|oferta|total|valor|pvp|por\s+s[oó]lo|s[oó]lo\s+por|a\s+s[oó]lo)'
                . '\s*:?\s*(?:\d+\s*[x×]\s*)?\d[\d.,]*\d/iu',
        ], ' ', $text);

        $text = (string) preg_replace(['/\(\s*\)/u', '/ {2,}/u'], ['', ' '], $text);

        return $keepLines ? $text : trim($text);
    }

    private function fetch(string $url, string $fetch, array $origins): array
    {
        try {
            $response = null;
            $permit = app(ShopifyPermit::class);
            for ($hop = 0; $hop <= self::REDIRECTS; $hop++) {
                // Con el permiso de Shopify de ese dominio, si tiene; si no se lo aceptan, otra vez sin él
                $get = fn (?array $permits) => Http::withMiddleware($permit->middleware($permits))->timeout(self::TIMEOUT_SECONDS)->connectTimeout(5)
                    ->withoutRedirecting()->withHeaders(['Accept' => 'text/html', 'User-Agent' => 'Mozilla/5.0 (compatible; NuvioraTienda/1.0)'])->get($fetch);
                $response = $get(null);
                if ($permit->refused($response->status(), $fetch)) {
                    $response = $get([]);
                }
                if (!$response->redirect()) {
                    break;
                }
                $next = self::target(self::absolute($fetch, (string) $response->header('Location')), $origins);
                if ($next === null) {
                    return self::fail($url, 'La página manda a otra dirección que no está en «Direcciones de tu tienda».');
                }
                $fetch = $next['fetch'];
            }
            if ($response === null || $response->redirect()) {
                return self::fail($url, 'La página manda a otra dirección una y otra vez.');
            }
            if (!$response->successful()) {
                return self::fail($url, 'La página respondió ' . $response->status() . '.');
            }
            $text = self::clean(substr($response->body(), 0, self::MAX_BYTES));
            if ($text === '') {
                return self::fail($url, 'La página no tiene texto que leer.');
            }

            return ['url' => $url, 'ok' => true, 'text' => $text, 'at' => now()->toIso8601String(), 'error' => null];
        } catch (Throwable $e) {
            return self::fail($url, 'La página no respondió (se esperó ' . self::TIMEOUT_SECONDS . ' segundos).');
        }
    }

    /** Las visitas de Meta de los últimos 30 días de cada landing, con la landing que tenía cada anuncio ese día. @return array<int, int> */
    private function visits(array $landingIds): array
    {
        $adIds = MetaAdLandingChange::whereIn('landing_id', $landingIds)->distinct()->pluck('meta_ad_id')->all();
        if ($adIds === []) {
            return [];
        }
        $changes = MetaAdLandingChange::whereIn('meta_ad_id', $adIds)->orderBy('changed_at')->orderBy('id')->get(['meta_ad_id', 'landing_id', 'changed_at'])
            ->groupBy('meta_ad_id')->map(fn ($rows) => $rows->map(fn ($r) => [(int) $r->landing_id, $r->changed_at->format('Y-m-d H:i:s')])->values()->all())->all();
        $metaIds = MetaAd::whereIn('id', $adIds)->pluck('id', 'meta_id')->all();
        $out = [];
        $mine = array_flip($landingIds);
        foreach (DB::table('meta_insights_daily')->where('level', 'ad')->whereIn('ad_meta_id', array_keys($metaIds))
            ->where('date', '>=', now()->subDays(self::VISIT_DAYS)->toDateString())->get(['date', 'ad_meta_id', 'landing_page_views']) as $r) {
            $lid = LandingRules::at($changes[$metaIds[$r->ad_meta_id]] ?? [], substr((string) $r->date, 0, 10));
            if ($lid !== null && isset($mine[$lid])) {
                $out[$lid] = ($out[$lid] ?? 0) + (int) $r->landing_page_views;
            }
        }

        return $out;
    }

    private static function key(array $target): string
    {
        return 'store-chat:landing:' . sha1($target['key']);
    }

    /** "/products/x" en "https://tienda.com/a" → "https://tienda.com/products/x". */
    private static function absolute(string $base, string $location): string
    {
        if ($location === '' || preg_match('#^https?://#i', $location)) {
            return $location;
        }
        $origin = (string) StorefrontRules::origin($base);

        return str_starts_with($location, '//') ? (parse_url($base, PHP_URL_SCHEME) ?: 'https') . ':' . $location : $origin . '/' . ltrim($location, '/');
    }

    private static function fail(string $url, string $error): array
    {
        return ['url' => $url, 'ok' => false, 'text' => '', 'at' => now()->toIso8601String(), 'error' => $error];
    }
}
