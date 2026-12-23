<?php

namespace App\Services\Storefront;

use App\Services\Calendar\Rules\Schedule;
use Carbon\CarbonImmutable;

/**
 * El «Permiso de Shopify» en PHP puro (dueño, 23/12/2026): qué se acepta como firma, a qué dirección viaja, cuándo toca el
 * recordatorio y qué dicen los avisos. Lo que guarda, visita y avisa está en ShopifyPermit.
 *
 * La firma la crea el dueño en Shopify («Tienda online» › «Preferencias» › «Acceso de rastreadores») para UN dominio exacto (con y sin
 * «www.» son distintos) y vence en 15, 30, 60 o 90 días. Son dos valores: Signature-Input (trae la fecha) y Signature.
 */
final class ShopifyPermitRules
{
    /** Las cabeceras de la firma, y el valor fijo de la tercera (con sus comillas). */
    public const HEADERS = ['Signature-Input', 'Signature', 'Signature-Agent'];

    public const AGENT = '"https://shopify.com"';

    /** Los días antes del vencimiento en que sale el recordatorio. */
    public const STAGES = [7, 1];

    /** Lo que puede contestar Shopify si no acepta la firma (o frena igual): entonces se pide otra vez sin ella. */
    public const REFUSED = [400, 401, 403, 429];

    public const MAX = 2000;

    /** Dónde se pone, para los avisos y «Tu día». */
    public const PLACE = '«Formulario de la tienda» › «Ajustes» › «Permiso de Shopify»';

    public const LINK = '/formulario-tienda#permiso-de-shopify';

    /** El dominio exacto de una dirección, si la firma puede ir ahí: solo https y sin otro puerto. Los *.myshopify.com no llevan. */
    public static function host(?string $url): ?string
    {
        $p = parse_url(trim((string) $url));
        $host = strtolower((string) ($p['host'] ?? ''));

        return $p !== false && strtolower((string) ($p['scheme'] ?? '')) === 'https' && in_array($p['port'] ?? 443, [443], true)
            && StoreWatchRules::domainOf($host) !== null ? $host : null;
    }

    /**
     * Lo que se pegó, listo para guardar, o qué está mal. Se perdona pegarlos al revés, con el nombre delante o con saltos de línea.
     * El mensaje nunca repite lo pegado.
     *
     * @return array{input?: string, signature?: string, expires_at?: int, error?: string}
     */
    public static function parse(string $input, string $signature, int $now): array
    {
        [$input, $signature] = [self::clean($input), self::clean($signature)];
        if ($input === '' || $signature === '') {
            return ['error' => 'Faltan los dos valores: «Signature-Input» y «Signature».'];
        }
        if (self::isInput($signature) && !self::isInput($input)) {
            [$input, $signature] = [$signature, $input];
        }
        if (!self::isInput($input)) {
            return ['error' => 'El valor de «Signature-Input» no está completo. Cópialo otra vez en Shopify, con su botón de copiar.'];
        }
        if (!preg_match('/^([a-z*][a-z0-9_.*-]*)=:[A-Za-z0-9+\/]+={0,2}:$/', $signature, $s) || !str_starts_with($input, $s[1] . '=(')) {
            return ['error' => 'El valor de «Signature» no está completo o es de otra firma. Copia los dos de la misma firma, con su botón de copiar.'];
        }
        if (!preg_match('/;\s*expires="?(\d{10})"?(?:;|$)/', $input, $m)) {
            return ['error' => 'Esa firma no dice hasta cuándo sirve. Copia otra vez «Signature-Input» en Shopify.'];
        }
        if ((int) $m[1] <= $now) {
            return ['error' => 'Esa firma ya venció. Crea otra en Shopify y pega la nueva.'];
        }

        return ['input' => $input, 'signature' => $signature, 'expires_at' => (int) $m[1]];
    }

    private static function clean(string $value): string
    {
        $value = trim((string) preg_replace('/[\r\n\t]+/', '', $value));

        return trim((string) preg_replace('/^signature(?:-input)?\s*:\s*/i', '', $value));
    }

    /** Signature-Input: «nombre=("@authority" …);created=…». Solo letras y signos de siempre: nada que rompa una cabecera. */
    private static function isInput(string $value): bool
    {
        return strlen($value) <= self::MAX && preg_match('/^[a-z*][a-z0-9_.*-]*=\([\x20-\x7E]*\);[\x20-\x7E]+$/', $value) === 1;
    }

    /** El día en que sale un aviso: si cae domingo o feriado, el día de trabajo anterior. */
    public static function reminderDay(string $expiresOn, int $stage, array $holidays = []): string
    {
        $day = CarbonImmutable::parse($expiresOn)->subDays($stage);
        while (!Schedule::isWorkday($day, $holidays)) {
            $day = $day->subDay();
        }

        return $day->toDateString();
    }

    /**
     * Por qué el permiso no deja ver, para el aviso tranquilo del vigilante: a qué dominio le falta, le venció o Shopify no se lo acepta.
     *
     * @param array<string, string> $states el dominio exacto => «none», «expired» o «refused» (otro estado no dice nada)
     */
    public static function blindHint(array $states): string
    {
        $of = fn (string $state) => array_map('strval', array_keys($states, $state, true));
        $out = [];
        if (($d = $of('expired')) !== []) {
            $out[] = 'Venció el permiso de Shopify de ' . self::join($d) . ': crea otro y pégalo en ' . self::PLACE . '.';
        }
        if (($d = $of('refused')) !== []) {
            $out[] = 'Shopify no acepta el permiso de ' . self::join($d) . ': crea otro y pégalo en ' . self::PLACE . '.';
        }
        if (($d = $of('none')) !== []) {
            $out[] = 'Para que Shopify lo deje pasar, pon el permiso de ' . self::join($d) . ' en ' . self::PLACE . '.';
        }

        return implode(' ', $out);
    }

    /**
     * «Renueva el permiso de Shopify» en «Tu día», solo el día del aviso. $facts es ShopifyPermit::forCalendar.
     *
     * @param ?list<array{host: string, expires_on: string, left: int}> $facts
     */
    public static function fill(array &$out, ?array $facts): void
    {
        $facts = $facts ?? [];
        if ($facts === []) {
            $out['hidden'] = true;

            return;
        }
        $one = count($facts) === 1;
        $out['title'] = $one ? "Renueva el permiso de Shopify de {$facts[0]['host']}: " . StoreWatchRules::leftText($facts[0]['left'])
            : 'Renueva el permiso de Shopify (' . count($facts) . ' dominios)';
        $out['details'] = 'Sin él, Shopify puede frenar al sistema: no te avisaría si una landing se cae y el chat no podría leerla. En Shopify, entra a'
            . ' «Tienda online» › «Preferencias» › «Acceso de rastreadores», toca «Crear firma», elige ' . ($one ? $facts[0]['host'] : 'cada dominio')
            . ' y 90 días, y pega sus dos valores en ' . self::PLACE . '. La de antes sigue sirviendo hasta su fecha.';
        $out['link'] = self::LINK;
        $out['actions'] = [['label' => 'Ir a «Permiso de Shopify»', 'link' => self::LINK]];
        $out['lines'] = $one ? [] : array_map(fn (array $p) => ['label' => $p['host'], 'value' => ucfirst(StoreWatchRules::leftText($p['left'])),
            'note' => 'Vence el ' . Schedule::dayName($p['expires_on'])], $facts);
    }

    /** «a, b y c». */
    private static function join(array $items): string
    {
        $last = array_pop($items);

        return $items === [] ? (string) $last : implode(', ', $items) . ' y ' . $last;
    }
}
