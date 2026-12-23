<?php

namespace App\Services\Storefront;

use App\Services\Calendar\CalendarSettings;
use App\Services\Calendar\Rules\Schedule;
use Carbon\CarbonImmutable;

/**
 * El vigilante de la tienda (tienda-11; dueño, 14/12/2026), en PHP puro: qué dirección se abre, cuándo una landing «abre»,
 * cuál es el dominio que se compra, cuándo toca el aviso del vencimiento y qué dicen la campanita y «Tu día». Lo usan
 * StoreWatch (cada 10 minutos) y StoreDomains (cada mañana); los textos de «Tu día» los arma ReminderRules con fillDown y
 * fillDomain.
 *
 * - Una landing abre si responde en menos de TIMEOUT segundos, sin error, sin pedir contraseña y con una página de Shopify.
 * - Shopify frena las visitas automáticas de dos maneras: su filtro contra robots (403 de Cloudflare, «Verificando tu conexión»)
 *   o un 429 («demasiadas visitas»). Ninguna es una caída: es «no se pudo revisar» («blocked»). Si dura BLIND_HOURS, un solo aviso tranquilo (dueño, 23/12/2026: 11 landings «caídas» que abrían bien).
 * - Se da por caída si no abre en dos vueltas seguidas (confirmsDown): un tropiezo de un minuto no avisa.
 * - El dominio que se compra es el de la dirección sin «www.» ni subdominios («tienda.nuviora.shop» → «nuviora.shop»); los
 *   *.myshopify.com son de Shopify y no se miran.
 * - El aviso del dominio sale 30, 7 y 1 día antes. El domingo no se trabaja: el sábado se calcula con un día menos, así el
 *   aviso que caería domingo sale el sábado.
 */
final class StoreWatchRules
{
    /** Cuánto se espera la página (segundos) y cuánto la conexión. */
    public const TIMEOUT = 15;
    public const CONNECT_TIMEOUT = 10;

    /** Una que no abre se pide otra vez después de esto (segundos). */
    public const RETRY_SECONDS = 10;

    /**
     * Una que no abrió se da por caída si en la vuelta siguiente sigue sin abrir; si su primer fallo es más viejo que esto (el
     * vigilante no corrió), se empieza a contar otra vez (minutos). Tres vueltas: deja pasar un 429 en el medio.
     */
    public const CONFIRM_MINUTES = 30;

    /** La misma landing que vuelve a caer antes de esto no hace sonar otra vez la campanita (minutos). */
    public const QUIET_MINUTES = 60;

    /**
     * Shopify frena la revisión: después de estas horas sin poder revisar una landing sale el aviso tranquilo. Es también cuánto
     * se sostiene una caída de verdad que ya no se puede comprobar.
     */
    public const BLIND_HOURS = 3;

    /** El aviso tranquilo no se repite antes de estos días, y solo si en el medio se pudieron revisar todas. */
    public const BLIND_QUIET_DAYS = 7;

    /** Con lo que Cloudflare marca la página de su filtro: «cf-mitigated: challenge». */
    public const CHALLENGE_HEADER = 'cf-mitigated';

    /** Un dominio sin fecha de vencimiento durante estos días sale una vez en «Tu día» para mirarla a mano. */
    public const UNKNOWN_DAYS = 7;

    /** Los dominios de las landings revisadas en estos últimos días son los que se miran cada mañana. */
    public const SEEN_DAYS = 60;

    /** Los días antes del vencimiento en que avisa. */
    public const STAGES = [30, 7, 1];

    /** Si todas fallan por conexión, se mira esta página: si tampoco responde, el problema es del servidor. */
    public const CONTROL_URL = 'https://www.google.com/generate_204';

    /** La lista pública de IANA con el servidor RDAP de cada terminación de dominio (sin claves), guardada 7 días. */
    public const IANA_URL = 'https://data.iana.org/rdap/dns.json';
    public const IANA_CACHE_DAYS = 7;

    /** Cómo se presenta. Cambiarlo no quita el filtro contra robots (23/12/2026): el camino es la firma oficial de Shopify. */
    public const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36 NuvioraVigilante';

    /** Las terminaciones de tres pedazos que se compran enteras («ejemplo.com.ve»). */
    private const SECOND_LEVEL = ['com.ve', 'net.ve', 'org.ve', 'co.ve', 'web.ve', 'gob.ve', 'com.co', 'com.mx', 'com.ar'];

    public const REASONS = [
        'timeout' => 'Tardó más de ' . self::TIMEOUT . ' segundos en responder.',
        'connect' => 'No se pudo conectar con la página (el dominio o el servidor no responden).',
        'password' => 'La tienda está cerrada con contraseña.',
        'missing' => 'La página no existe (error 404): ¿se borró el producto o cambió su dirección?',
        'not_shop' => 'Abre una página que no es tu tienda (puede ser la del dominio vencido).',
        'blocked' => 'No se pudo revisar: Shopify frenó la revisión automática.',
    ];

    /** Lo que quedó escrito, antes de reconocer el filtro, en las landings que se dieron por caídas por su culpa. */
    private const OLD_BLOCKED = 'Respondió con error 403.';

    /**
     * La dirección que se abre: la de Meta tal cual (con «www.» y el puerto, si los trae) sin los parámetros, salvo «view»,
     * que en Shopify elige otra plantilla. No sale de landings.url, que quita el «www.» y el puerto.
     */
    public static function fetchUrl(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }
        if (str_starts_with($raw, '//')) {
            $raw = 'https:' . $raw;
        } elseif (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $raw)) {
            $raw = 'https://' . $raw;
        }
        $p = parse_url($raw);
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        if ($p === false || empty($p['host']) || !in_array($scheme, ['http', 'https'], true)) {
            return null;
        }
        parse_str($p['query'] ?? '', $query);
        $view = is_string($query['view'] ?? null) ? trim($query['view']) : '';

        return $scheme . '://' . strtolower($p['host']) . (isset($p['port']) ? ':' . (int) $p['port'] : '') . ($p['path'] ?? '')
            . ($view !== '' ? '?view=' . rawurlencode($view) : '');
    }

    /**
     * Qué pasó al abrirla. ['ok' => true] o ['ok' => false, 'kind' => …, 'reason' => …]; si Shopify frena la revisión
     * (su filtro contra robots o un 429), ['ok' => null, 'kind' => 'blocked', …]: ni abre ni no abre, no se pudo revisar.
     *
     * @param ?string $error 'timeout' o 'connect' si no llegó ninguna respuesta
     * @param ?string $mitigated la cabecera CHALLENGE_HEADER de la respuesta
     * @return array{ok: ?bool, kind: string, reason: ?string}
     */
    public static function verdict(?int $status, string $body, ?string $finalPath, ?string $error, ?string $mitigated = null): array
    {
        if ($error !== null) {
            $kind = $error === 'timeout' ? 'timeout' : 'connect';

            return ['ok' => false, 'kind' => $kind, 'reason' => self::REASONS[$kind]];
        }
        if ($status === 429 || strtolower(trim((string) $mitigated)) === 'challenge') {
            return ['ok' => null, 'kind' => 'blocked', 'reason' => self::REASONS['blocked']];
        }
        $fail = fn (string $kind, ?string $reason = null) => ['ok' => false, 'kind' => $kind, 'reason' => $reason ?? self::REASONS[$kind]];
        if ($finalPath !== null && preg_match('#/password/?$#i', $finalPath)) {
            return $fail('password');
        }
        if ($status === 404) {
            return $fail('missing');
        }
        if ($status === null || $status >= 400) {
            return $fail('error', 'Respondió con error ' . ($status ?? 'desconocido') . '.');
        }
        if ($status !== 200 || stripos($body, 'shopify') === false) {
            return $fail('not_shop');
        }

        return ['ok' => true, 'kind' => 'ok', 'reason' => null];
    }

    /**
     * Si este fallo confirma la caída: la landing ya había fallado en una vuelta anterior («failing») hace como mucho
     * CONFIRM_MINUTES. Si no, es su primer fallo y todavía no se avisa.
     */
    public static function confirmsDown(?string $state, ?\DateTimeInterface $failingSince, \DateTimeInterface $now): bool
    {
        return $state === 'failing' && $failingSince !== null && $failingSince < $now
            && $now->getTimestamp() - $failingSince->getTimestamp() <= self::CONFIRM_MINUTES * 60;
    }

    /**
     * Si Shopify frena la revisión, si lo que ya se sabía de la landing se sostiene: un primer fallo, mientras la vuelta
     * siguiente todavía lo pueda confirmar; una caída de verdad, hasta BLIND_HOURS desde la última vez que se pudo revisar. La
     * que cayó por el propio freno no se sostiene.
     */
    public static function holds(?string $state, ?string $lastError, ?\DateTimeInterface $failingSince, ?\DateTimeInterface $lastChecked, \DateTimeInterface $now): bool
    {
        $age = fn (?\DateTimeInterface $d) => $d === null ? PHP_INT_MAX : $now->getTimestamp() - $d->getTimestamp();

        return $lastError !== self::OLD_BLOCKED && match ($state) {
            'failing' => $age($failingSince) <= self::CONFIRM_MINUTES * 60,
            'down' => $age($lastChecked) < self::BLIND_HOURS * 3600,
            default => false,
        };
    }

    /** Si no abre ninguna de las que se revisan (con una sola no se puede saber si es la página o la tienda entera). */
    public static function together(int $down, int $watched): bool
    {
        return $down > 1 && $down === $watched;
    }

    /** Lo técnico de una página que no abrió: el código, el título y, si la mandó a otra dirección, a cuál. */
    public static function detail(int $status, string $body, string $url, string $final): string
    {
        $title = preg_match('#<title[^>]*>(.*?)</title>#is', $body, $m) ? trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($m[1])))) : '';

        return implode(' · ', array_filter(["HTTP {$status}", $title !== '' ? '«' . mb_substr($title, 0, 80) . '»' : '',
            $final !== '' && $final !== $url ? 'llegó a ' . preg_replace('/[?#].*$/', '', $final) : '']));
    }

    /** Qué mirar cuando fallan todas: lo mismo en la campanita y en «Tu día». */
    private const TOGETHER = 'Cuando fallan todas, casi siempre es la tienda entera o la conexión, no cada página: abre una en tu teléfono.'
        . ' Si te abre, espera a la próxima revisión (10 minutos) antes de apagar nada.';

    /**
     * La campanita cuando una o varias landings dejan de abrir (en la hora de «Tu hora»), siempre con el motivo.
     *
     * @param list<array{product: string, reason: ?string}> $rows
     * @param int $all cuántas se revisan, si no abre ninguna (0 = alguna abre)
     */
    public static function downBell(array $rows, string $sinceHm, string $zoneLabel, int $all = 0): string
    {
        $when = "desde las {$sinceHm} (hora de {$zoneLabel})";
        if (count($rows) === 1 && $all === 0) {
            return "La landing de {$rows[0]['product']} no abre {$when}: " . trim((string) $rows[0]['reason']) . ' Sus anuncios siguen gastando: revisa la tienda.';
        }

        if ($all > 0) {
            return "No abre ninguna de tus {$all} landings {$when}. " . self::why($rows) . ' ' . self::TOGETHER;
        }

        return 'No abren ' . count($rows) . " landings {$when}. " . self::why($rows) . ' Sus anuncios siguen gastando: revisa la tienda.';
    }

    /**
     * El aviso tranquilo: Shopify frena la revisión. No dice que estén caídas ni manda a apagar nada.
     *
     * @param list<string> $products el producto de cada landing que no se puede revisar
     * @param int $watched cuántas se revisan
     * @param string $when «las 9:20» o «el lunes 21/12 a las 9:20»
     */
    public static function blindBell(array $products, int $watched, string $when, string $zoneLabel): string
    {
        $n = count($products);
        $which = match (true) {
            $n === 1 => "la landing de {$products[0]}",
            $n === $watched => "ninguna de tus {$watched} landings",
            default => "{$n} de tus {$watched} landings (" . self::join(self::counted($products)) . ')',
        };

        return "El sistema no puede revisar {$which} desde {$when} (hora de {$zoneLabel}): Shopify frena las visitas automáticas."
            . ' No quiere decir que ' . ($n === 1 ? 'esté caída' : 'estén caídas') . ': no apagues campañas por esto. Abre '
            . ($n === 1 ? 'la landing' : 'una') . ' en tu teléfono para salir de dudas. Mientras siga así, si se cae de verdad, el sistema no te puede avisar.';
    }

    /** «las 13:40» si es de hoy; si no, «el lunes 14/12 a las 23:40». Las dos horas, ya en la zona en que se dicen. */
    public static function sinceText(CarbonImmutable $at, bool $today): string
    {
        return $today ? 'las ' . $at->format('G:i') : 'el ' . Schedule::dayName($at->toDateString()) . ' a las ' . $at->format('G:i');
    }

    /** «Comprimax y BuniCare: Respondió con error 503. DrainBlast: La página no existe…»: las que fallan por lo mismo, juntas. */
    private static function why(array $rows): string
    {
        $byReason = [];
        foreach ($rows as $r) {
            $byReason[trim((string) $r['reason'])][] = $r['product'];
        }

        return implode(' ', array_map(fn (string $reason, array $products) => self::join(self::counted($products)) . ': ' . ($reason !== '' ? $reason : 'no se supo por qué.'),
            array_map('strval', array_keys($byReason)), $byReason));
    }

    /** Un producto con varias landings sale una vez: «Comprimax (2 landings)». */
    private static function counted(array $products): array
    {
        $times = array_count_values(array_map('strval', $products));

        return array_map(fn (string $name, int $n) => $name . ($n > 1 ? " ({$n} landings)" : ''), array_map('strval', array_keys($times)), $times);
    }

    /** «40 min», «1 h», «1 h 20 min». */
    public static function duration(int $minutes): string
    {
        $minutes = max(0, $minutes);
        if ($minutes < 60) {
            return "{$minutes} min";
        }
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return "{$h} h" . ($m > 0 ? " {$m} min" : '');
    }

    /**
     * «La landing de X no abre» en «Tu día» (ReminderRules::occurrence). $watch es StoreWatch::forCalendar: las que no abren
     * y las que volvieron a abrir hoy, con las horas en la del negocio ($businessZone); se dicen en la del dueño ($zone).
     *
     * Si no hay ninguna caída y Shopify frena la revisión («blind»), el aviso tranquilo, que marca el dueño.
     *
     * @param ?array{down: list<array>, recovered: list<array>, blind?: ?array{text: string, rows: list<array>}} $watch
     */
    public static function fillDown(array &$out, ?array $watch, string $today, string $zone, string $businessZone): void
    {
        $down = $watch['down'] ?? [];
        $recovered = $watch['recovered'] ?? [];
        $blind = $watch['blind'] ?? null;
        if ($down === [] && $blind !== null) {
            $out['title'] = 'El sistema no puede revisar tus landings';
            $out['details'] = $blind['text'];
            $out['link'] = null;
            $out['actions'] = [...(($blind['permit'] ?? false) ? [['label' => 'Ir a «Permiso de Shopify»', 'link' => ShopifyPermitRules::LINK]] : []),
                ['label' => 'Entendido', 'mark' => 'done']];
            $out['lines'] = array_map(fn (array $r) => ['label' => $r['product'], 'value' => 'Sin revisar', 'note' => $r['url']], $blind['rows']);

            return;
        }
        if ($down === [] && $recovered === []) {
            $out['hidden'] = true;

            return;
        }
        $zoneLabel = CalendarSettings::ZONES[$zone] ?? CalendarSettings::ZONES[CalendarSettings::BUSINESS_ZONE];
        $local = fn (string $at) => CarbonImmutable::parse($at, $businessZone)->setTimezone($zone);
        $since = fn (string $at) => self::sinceText($local($at), CarbonImmutable::parse($at, $businessZone)->toDateString() === $today);
        $name = fn (array $r) => $r['product'] . ($r['landing'] !== '' && $r['landing'] !== $r['product'] ? ' · ' . $r['landing'] : '');
        $lines = [
            ...array_map(fn (array $r) => ['label' => $name($r), 'value' => 'No abre',
                'note' => trim((string) $r['reason']) . ' · desde ' . $since($r['since']) . ' · ' . $r['url']], $down),
            ...array_map(fn (array $r) => ['label' => $name($r), 'value' => 'Abre',
                'note' => 'Sin abrir de ' . $local($r['from'])->format('G:i') . ' a ' . $local($r['to'])->format('G:i')
                    . (($r['reason'] ?? null) ? ' · ' . $r['reason'] : '')], $recovered),
        ];
        $out['link'] = '/meta-ads/landings';
        $out['actions'] = [['label' => 'Ir a Landings', 'link' => '/meta-ads/landings']];
        if ($down !== []) {
            $one = count($down) === 1;
            $first = min(array_column($down, 'since'));
            $out['title'] = $one ? "La landing de {$down[0]['product']} no abre" : count($down) . ' landings no abren';
            $out['details'] = ($one ? 'El sistema la abre cada 10 minutos y desde ' : 'El sistema las abre cada 10 minutos y desde ')
                . $since($first) . " (hora de {$zoneLabel}) " . ($one ? 'no carga. Mientras no abra, sus anuncios' : 'no cargan. Mientras no abran, sus anuncios')
                . ' gastan sin traer pedidos: revisa la tienda en Shopify y el dominio; si va a tardar, apaga sus campañas en Meta.';
            if ($watch['together'] ?? false) {
                $out['title'] = 'No abre ninguna de tus ' . count($down) . ' landings';
                $out['details'] = 'El sistema las abre cada 10 minutos y desde ' . $since($first) . " (hora de {$zoneLabel}) no abre ninguna. " . self::TOGETHER
                    . ' Si a ti tampoco te abre, revisa la tienda en Shopify y el dominio; si va a tardar, apaga sus campañas en Meta.';
            }
            $out['lines'] = $lines;

            return;
        }
        $one = count($recovered) === 1;
        $last = $recovered[0];
        foreach ($recovered as $r) {
            $last = $r['to'] > $last['to'] ? $r : $last;
        }
        $out['title'] = $one ? "La landing de {$last['product']} volvió a abrir" : 'Tus landings volvieron a abrir';
        $out['details'] = $one ? 'Ya abre otra vez. El sistema la sigue revisando cada 10 minutos.' : 'Ya abren otra vez. El sistema las sigue revisando cada 10 minutos.';
        $out['auto_done'] = true;
        // «cerca de»: las horas salen de una vuelta a la otra (cada 10 minutos)
        $out['auto_note'] = $one
            ? 'Volvió a abrir a las ' . $local($last['to'])->format('G:i') . ' (estuvo cerca de ' . self::duration((int) $last['minutes']) . ' sin abrir).' . (($last['reason'] ?? null) ? ' Motivo: ' . $last['reason'] : '')
            : 'Volvieron a abrir; la última, a las ' . $local($last['to'])->format('G:i') . '.';
        $out['lines'] = $one ? [] : $lines;
    }

    /**
     * El dominio que se compra de un host: sin «www.» ni subdominios. null: los de Shopify (*.myshopify.com), una IP o
     * localhost, que no se renuevan.
     */
    public static function domainOf(?string $host): ?string
    {
        $host = strtolower(trim((string) $host, " .\t\n\r"));
        if ($host === '' || $host === 'localhost' || filter_var($host, FILTER_VALIDATE_IP) || str_ends_with($host, '.localhost')
            || $host === 'myshopify.com' || str_ends_with($host, '.myshopify.com') || !str_contains($host, '.')) {
            return null;
        }
        $parts = explode('.', $host);
        $take = in_array(implode('.', array_slice($parts, -2)), self::SECOND_LEVEL, true) ? 3 : 2;

        return count($parts) >= $take ? implode('.', array_slice($parts, -$take)) : null;
    }

    /**
     * Qué aviso del dominio toca (30, 7 o 1) con $left días para vencer, o null si ninguno. El sábado cuenta con un día menos:
     * el aviso que caería el domingo sale el sábado. Un aviso que se perdió sale el día siguiente (20 días da el de 30).
     */
    public static function stage(int $left, bool $saturday): ?int
    {
        if ($left < 0) {
            return null;
        }
        $left = max(0, $saturday ? $left - 1 : $left);
        foreach (array_reverse(self::STAGES) as $stage) {
            if ($left <= $stage) {
                return $stage;
            }
        }

        return null;
    }

    /** «vence en 7 días», «vence mañana», «vence hoy». */
    public static function leftText(int $left): string
    {
        return match (true) {
            $left <= 0 => 'vence hoy',
            $left === 1 => 'vence mañana',
            default => "vence en {$left} días",
        };
    }

    /** La campanita del dominio por vencer. */
    public static function domainBell(string $domain, int $left, string $expiresOn): string
    {
        return "Tu dominio {$domain} " . self::leftText($left) . ' (el ' . Schedule::dayName($expiresOn) . ').'
            . ' Renuévalo donde lo compraste para que la tienda no se caiga.';
    }

    /**
     * «Renueva tu dominio X» o «Mira cuándo vence tu dominio X» en «Tu día» (solo el día del aviso). $facts es
     * StoreDomains::forCalendar.
     *
     * @param ?list<array{domain: string, kind: string, expires_on: ?string, left: ?int, last_error: ?string}> $facts
     */
    public static function fillDomain(array &$out, ?array $facts): void
    {
        $facts = $facts ?? [];
        if ($facts === []) {
            $out['hidden'] = true;

            return;
        }
        $out['link'] = null;
        if (count($facts) > 1) {
            $out['title'] = 'Revisa tus dominios (' . count($facts) . ')';
            $out['details'] = 'Si un dominio vence, la tienda deja de abrir y los anuncios gastan sin traer pedidos (pasó el 05/12/2026). '
                . 'Renuévalos o mira su fecha donde los compraste y toca «Hecho».';
            $out['lines'] = array_map(fn (array $d) => $d['kind'] === 'expires'
                ? ['label' => $d['domain'], 'value' => ucfirst(self::leftText((int) $d['left'])), 'note' => 'Vence el ' . Schedule::dayName((string) $d['expires_on'])]
                : ['label' => $d['domain'], 'value' => 'Sin fecha', 'note' => 'Mira cuándo vence donde lo compraste' . ($d['last_error'] ? ' (' . rtrim($d['last_error'], '.') . ')' : '')], $facts);
            $out['actions'] = [['label' => 'Hecho', 'mark' => 'done']];

            return;
        }
        $d = $facts[0];
        if ($d['kind'] === 'expires') {
            $out['title'] = "Renueva tu dominio {$d['domain']}: " . self::leftText((int) $d['left']);
            $out['details'] = 'Vence el ' . Schedule::dayName((string) $d['expires_on']) . '. Si vence, la tienda deja de abrir y los anuncios gastan sin traer pedidos '
                . '(pasó el 05/12/2026). Renuévalo donde lo compraste y toca «Ya lo renové».';
            $out['actions'] = [['label' => 'Ya lo renové', 'mark' => 'done']];

            return;
        }
        $out['title'] = "Mira cuándo vence tu dominio {$d['domain']}";
        $out['details'] = 'Hace ' . self::UNKNOWN_DAYS . ' días que el sistema no logra leer en el registro público cuándo vence'
            . ($d['last_error'] ? ' (' . rtrim($d['last_error'], '.') . ')' : '') . '. Míralo donde lo compraste (por ejemplo, GoDaddy) y renuévalo antes de que venza: '
            . 'si vence, la tienda deja de abrir.';
        $out['actions'] = [['label' => 'Ya lo miré', 'mark' => 'done']];
    }

    /**
     * El servidor RDAP de un dominio en la lista de IANA ({"services": [[["shop"], ["https://…/"]], …]}), con «/» al final; null
     * si su terminación no tiene (por ejemplo, .com.ve).
     */
    public static function rdapBase(array $iana, string $domain): ?string
    {
        $best = null;
        $bestLen = 0;
        foreach ((array) ($iana['services'] ?? []) as $service) {
            [$tlds, $urls] = [(array) ($service[0] ?? []), (array) ($service[1] ?? [])];
            foreach ($tlds as $tld) {
                $tld = strtolower((string) $tld);
                if ($tld !== '' && ($domain === $tld || str_ends_with($domain, '.' . $tld)) && strlen($tld) > $bestLen) {
                    $https = array_values(array_filter($urls, fn ($u) => str_starts_with((string) $u, 'https://')));
                    $url = (string) ($https[0] ?? $urls[0] ?? '');
                    if ($url !== '') {
                        [$best, $bestLen] = [rtrim($url, '/') . '/', strlen($tld)];
                    }
                }
            }
        }

        return $best;
    }

    /** La fecha de vencimiento (eventAction «expiration») de la respuesta del registro, como viene (ISO), o null. */
    public static function expirationOf(array $rdap): ?string
    {
        foreach ((array) ($rdap['events'] ?? []) as $event) {
            if (strtolower((string) ($event['eventAction'] ?? '')) === 'expiration' && !empty($event['eventDate'])) {
                return (string) $event['eventDate'];
            }
        }

        return null;
    }

    private static function join(array $parts): string
    {
        $last = array_pop($parts);

        return $parts ? implode(', ', $parts) . ' y ' . $last : (string) $last;
    }
}
