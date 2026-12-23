<?php

use App\Services\Storefront\ShopifyPermitRules;

// El «Permiso de Shopify» (dueño, 23/12/2026), en PHP puro. Todas las firmas de aquí son inventadas. Diciembre de 2026: lunes 14.

$now = strtotime('2026-12-23 12:00:00 UTC');
$until = strtotime('2027-03-23 12:00:00 UTC');
$input = fn (int $expires, string $name = 'sig1') => $name . '=("@authority" "signature-agent");created=1766500000;keyid="abc-123";expires=' . $expires . ';tag="web-bot-auth"';
$signature = 'sig1=:' . base64_encode('una firma inventada') . ':';

describe('Lo que se pega', function () use ($now, $until, $input, $signature) {
    it('acepta los dos valores y lee hasta cuándo sirve', function () use ($now, $until, $input, $signature) {
        expect(ShopifyPermitRules::parse($input($until), $signature, $now))->toBe(['input' => $input($until), 'signature' => $signature, 'expires_at' => $until]);
    });

    it('perdona pegarlos al revés, con el nombre delante, con espacios o partidos en dos renglones', function () use ($now, $until, $input, $signature) {
        $ok = ShopifyPermitRules::parse($input($until), $signature, $now);
        expect(ShopifyPermitRules::parse($signature, $input($until), $now))->toBe($ok)
            ->and(ShopifyPermitRules::parse('Signature-Input: ' . $input($until), " signature:  {$signature}\n", $now))->toBe($ok)
            ->and(ShopifyPermitRules::parse(substr($input($until), 0, 20) . "\r\n" . substr($input($until), 20), $signature, $now))->toBe($ok)
            ->and(ShopifyPermitRules::parse(str_replace("expires={$until}", "expires=\"{$until}\"", $input($until)), $signature, $now)['expires_at'])->toBe($until);
    });

    it('dice qué está mal, sin repetir nunca lo pegado', function () use ($now, $until, $input, $signature) {
        $cases = [
            ['', $signature, 'Faltan los dos valores'],
            [$input($until), '', 'Faltan los dos valores'],
            ['"https://shopify.com"', $signature, '«Signature-Input» no está completo'],
            [$input($until), 'sig1=:cortad', '«Signature» no está completo'],
            [$input($until), 'sig2=:' . base64_encode('otra') . ':', 'es de otra firma'],
            [preg_replace('/;expires=\d+/', '', $input($until)), $signature, 'no dice hasta cuándo sirve'],
            [$input($now - 60), $signature, 'ya venció'],
            [$input($until) . 'é', $signature, '«Signature-Input» no está completo'],
            [$input($until) . str_repeat('x', 2000), $signature, '«Signature-Input» no está completo'],
        ];
        foreach ($cases as [$a, $b, $error]) {
            $r = ShopifyPermitRules::parse($a, $b, $now);
            expect(array_keys($r))->toBe(['error'])->and($r['error'])->toContain($error)->not->toContain('sig1=')->not->toContain('abc-123');
        }
    });
});

describe('A dónde viaja', function () {
    it('solo por https y a un dominio propio, con «www.» distinto de sin «www.»', function () {
        expect(ShopifyPermitRules::host('https://nuviora.shop/products/x?view=a'))->toBe('nuviora.shop')
            ->and(ShopifyPermitRules::host('HTTPS://WWW.Nuviora.shop:443/'))->toBe('www.nuviora.shop');
        foreach (['http://nuviora.shop/', 'https://nuviora.shop:8443/', 'https://nuviora.myshopify.com/', 'https://127.0.0.1/', 'https://localhost/', 'nuviora.shop', '', null] as $url) {
            expect(ShopifyPermitRules::host($url))->toBeNull();
        }
    });
});

describe('Los avisos', function () {
    it('el recordatorio sale 7 y 1 día antes; si cae domingo o feriado, el día de trabajo anterior', function () {
        expect(ShopifyPermitRules::reminderDay('2026-12-23', 7))->toBe('2026-12-16')
            ->and(ShopifyPermitRules::reminderDay('2026-12-23', 1))->toBe('2026-12-22')
            ->and(ShopifyPermitRules::reminderDay('2026-12-21', 1))->toBe('2026-12-19')
            // el 01/01 y el 31/12 son feriados
            ->and(ShopifyPermitRules::reminderDay('2027-01-02', 1, ['2026-12-31', '2027-01-01']))->toBe('2026-12-30');
    });

    it('dice qué dominio, cuándo vence y dónde se pega; sin nada que avisar, no sale', function () {
        $out = [];
        ShopifyPermitRules::fill($out, [['host' => 'nuviora.shop', 'expires_on' => '2027-03-23', 'left' => 7]]);
        expect($out['title'])->toBe('Renueva el permiso de Shopify de nuviora.shop: vence en 7 días')
            ->and($out['details'])->toContain('«Acceso de rastreadores»')->toContain('elige nuviora.shop y 90 días')
            ->and($out['actions'])->toBe([['label' => 'Ir a «Permiso de Shopify»', 'link' => '/formulario-tienda#permiso-de-shopify']])
            ->and($out['lines'])->toBe([]);
        $out = [];
        ShopifyPermitRules::fill($out, [['host' => 'meloon.store', 'expires_on' => '2027-03-17', 'left' => 1], ['host' => 'nuviora.shop', 'expires_on' => '2027-03-23', 'left' => 7]]);
        expect($out['title'])->toBe('Renueva el permiso de Shopify (2 dominios)')->and(array_column($out['lines'], 'value'))->toBe(['Vence mañana', 'Vence en 7 días']);
        foreach ([null, []] as $facts) {
            $out = [];
            ShopifyPermitRules::fill($out, $facts);
            expect($out)->toBe(['hidden' => true]);
        }
    });

    it('si es por el permiso, el aviso tranquilo dice qué hacer', function () {
        expect(ShopifyPermitRules::blindHint(['a.shop' => 'ok', 'b.shop' => 'untested']))->toBe('')
            ->and(ShopifyPermitRules::blindHint(['a.shop' => 'expired', 'b.shop' => 'expired', 'c.shop' => 'none']))
            ->toBe('Venció el permiso de Shopify de a.shop y b.shop: crea otro y pégalo en «Formulario de la tienda» › «Ajustes» › «Permiso de Shopify».'
                . ' Para que Shopify lo deje pasar, pon el permiso de c.shop en «Formulario de la tienda» › «Ajustes» › «Permiso de Shopify».')
            ->and(ShopifyPermitRules::blindHint(['a.shop' => 'refused']))->toStartWith('Shopify no acepta el permiso de a.shop: crea otro');
    });
});
