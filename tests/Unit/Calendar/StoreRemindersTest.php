<?php

use App\Services\Calendar\Rules\DayPlan;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\Calendar\Rules\Schedule;
use App\Services\Calendar\Rules\TimerRules;
use Carbon\CarbonImmutable;

// tienda-11 y tienda-12 (dueño, 14/12/2026): «La landing de X no abre», «Renueva tu dominio X» y «Vuelve a la landing
// anterior» en «Tu día». Dueño, 15/12/2026 (los avisos del sistema el domingo, opción a): «La landing no abre» sale también el
// domingo y no cuenta para la racha; los demás, de lunes a sábado. Diciembre de 2026: lunes 14, sábado 19, domingo 20.

$on = ReminderRules::normalizeSettings(null);
$dates = fn (string $key, string $from, string $to) => array_column(
    Schedule::dates(ReminderRules::pattern($key, $on), CarbonImmutable::parse($from), CarbonImmutable::parse($to)), 'date');
$occ = fn (string $key, array $facts, string $due = '2026-12-14') => ReminderRules::occurrence($key, $due, '2026-12-14', $facts);
$down = fn (array $r = []) => $r + ['product' => 'Comprimax', 'landing' => 'comprimax', 'url' => 'https://www.nuviora.shop/products/comprimax',
    'reason' => 'Respondió con error 503.', 'since' => '2026-12-14 09:40:00'];
$back = fn (array $r = []) => $r + ['product' => 'Comprimax', 'landing' => 'comprimax', 'url' => 'https://www.nuviora.shop/products/comprimax',
    'from' => '2026-12-14 09:40:00', 'to' => '2026-12-14 10:10:00', 'minutes' => 30];
$watch = fn (array $down = [], array $recovered = [], string $zone = 'America/Caracas') => ['store_watch' => ['down' => $down, 'recovered' => $recovered],
    'zone' => $zone, 'business_zone' => 'America/Caracas'];

describe('Cuándo salen', function () use ($on, $dates) {
    it('«La landing no abre» sale todos los días, también el domingo; el dominio y volver a la anterior, de lunes a sábado', function () use ($dates) {
        expect($dates('store_down', '2026-12-13', '2026-12-20'))
            ->toBe(['2026-12-13', '2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18', '2026-12-19', '2026-12-20'])
            ->and($dates('store_domain', '2026-12-13', '2026-12-20'))->toBe(['2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18', '2026-12-19'])
            ->and($dates('landing_revert', '2026-12-13', '2026-12-20'))->toBe(['2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18', '2026-12-19']);
        // el domingo no se corre a ningún lado: se queda el domingo
        expect(Schedule::isDue(ReminderRules::pattern('store_down', ReminderRules::normalizeSettings(null)), '2026-12-20'))->toBeTrue()
            ->and(Schedule::label(ReminderRules::pattern('store_down', ReminderRules::normalizeSettings(null))))->toBe('Todos los días, también el domingo');
    });

    it('vienen encendidos; la landing y el dominio en la rutina, volver a la anterior en Meta después de las entregas', function () use ($on) {
        expect($on['store_down'])->toBe(['on' => true])->and($on['store_domain'])->toBe(['on' => true])->and($on['landing_revert'])->toBe(['on' => true]);
        expect(ReminderRules::RULES['store_down'])->toMatchArray(['group' => 'daily', 'type' => 'task', 'accumulates' => false, 'auto' => true, 'streak' => false])
            ->and(ReminderRules::RULES['store_domain'])->toMatchArray(['group' => 'daily', 'type' => 'task', 'repeat' => 'daily', 'accumulates' => false, 'auto' => false])
            ->and(ReminderRules::RULES['landing_revert'])->toMatchArray(['group' => 'meta', 'type' => 'task', 'repeat' => 'daily', 'accumulates' => false, 'auto' => false,
                'link' => '/meta-ads/landings?tab=encargos', 'title' => 'Volver a la landing anterior']);
        $meta = array_keys(array_filter(ReminderRules::RULES, fn ($r) => $r['group'] === 'meta'));
        expect(array_search('landing_revert', $meta, true))->toBe(array_search('meta_deliveries', $meta, true) + 1);
        // ninguno de los tres es «opcional» (no se esconde de la lista ni deja de sumar en el número del ícono)
        foreach (['store_down', 'store_domain', 'landing_revert'] as $key) {
            expect(ReminderRules::RULES[$key]['optional'] ?? false)->toBeFalse();
        }
        expect(ReminderRules::countsForStreak('rule:store_down'))->toBeFalse()
            ->and(ReminderRules::countsForStreak('rule:store_domain'))->toBeTrue()
            ->and(ReminderRules::countsForStreak('rule:rate'))->toBeTrue()
            ->and(ReminderRules::countsForStreak('note:7'))->toBeTrue();
    });

    it('prioridad alta: 5 minutos la landing y el dominio, 10 volver a la anterior', function () {
        expect(DayPlan::defaults('rule:store_down'))->toBe(['priority' => 'alta', 'minutes' => 5])
            ->and(DayPlan::defaults('rule:store_domain'))->toBe(['priority' => 'alta', 'minutes' => 5])
            ->and(DayPlan::defaults('rule:landing_revert'))->toBe(['priority' => 'alta', 'minutes' => 10]);
    });

    it('un domingo con solo «La landing no abre» no suma a la racha (la racha sigue contando del sábado)', function () {
        // el sábado 19 quedó completo; el domingo 20 no cuenta como día de trabajo
        expect(TimerRules::streak(['2026-12-18' => true, '2026-12-19' => true, '2026-12-20' => false], '2026-12-20'))->toBe(2);
    });

    it('ajuste del dueño (15/12/2026): un feriado es como el domingo: «La landing no abre» sale, el dominio y volver a la anterior no', function () use ($on) {
        // los feriados de «business.holidays»: miércoles 23 se trabaja, jueves 24 y viernes 25 son feriado, sábado 26 se trabaja
        $holidays = ['2026-12-24', '2026-12-25', '2026-12-31', '2027-01-01'];
        $conFeriados = fn (string $key) => array_column(Schedule::dates(ReminderRules::pattern($key, $on), CarbonImmutable::parse('2026-12-23'),
            CarbonImmutable::parse('2026-12-27'), $holidays), 'date');
        expect($conFeriados('store_down'))->toBe(['2026-12-23', '2026-12-24', '2026-12-25', '2026-12-26', '2026-12-27'])
            ->and($conFeriados('store_domain'))->toBe(['2026-12-23', '2026-12-26'])
            ->and($conFeriados('landing_revert'))->toBe(['2026-12-23', '2026-12-26'])
            ->and(Schedule::isDue(ReminderRules::pattern('store_down', $on), '2026-12-25', $holidays))->toBeTrue();
        // un feriado con solo «La landing no abre» no corta la racha: el sábado 26 completo sigue la del miércoles 23
        expect(TimerRules::streak(['2026-12-22' => true, '2026-12-23' => true, '2026-12-24' => false, '2026-12-25' => false, '2026-12-26' => true], '2026-12-26', $holidays))
            ->toBe(3);
    });
});

describe('«La landing de X no abre»', function () use ($occ, $down, $back, $watch) {
    it('con una caída: el motivo, desde qué hora (hora de Venezuela), la línea y «Ir a Landings»; no se tilda sola', function () use ($occ, $down, $watch) {
        $o = $occ('store_down', $watch([$down()]));
        expect($o['title'])->toBe('La landing de Comprimax no abre')
            ->and($o['details'])->toBe('El sistema la abre cada 10 minutos y desde las 9:40 (hora de Venezuela) no carga. Mientras no abra, sus anuncios gastan sin traer pedidos: '
                . 'revisa la tienda en Shopify y el dominio; si va a tardar, apaga sus campañas en Meta.')
            ->and($o['lines'])->toBe([['label' => 'Comprimax · comprimax', 'value' => 'No abre',
                'note' => 'Respondió con error 503. · desde las 9:40 · https://www.nuviora.shop/products/comprimax']])
            ->and($o['actions'])->toBe([['label' => 'Ir a Landings', 'link' => '/meta-ads/landings']])
            ->and($o['link'])->toBe('/meta-ads/landings')
            ->and($o['auto_done'])->toBeFalse();
    });

    it('con varias: «N landings no abren», desde la primera', function () use ($occ, $down, $watch) {
        $o = $occ('store_down', $watch([$down(), $down(['product' => 'BuniCare', 'landing' => 'bunicare', 'since' => '2026-12-14 08:00:00']), $down(['product' => 'DrainBlast', 'landing' => 'drainblast'])]));
        expect($o['title'])->toBe('3 landings no abren')
            ->and($o['details'])->toStartWith('El sistema las abre cada 10 minutos y desde las 8:00 (hora de Venezuela) no cargan. Mientras no abran')
            ->and($o['lines'])->toHaveCount(3);
    });

    it('caída desde otro día: dice el día', function () use ($occ, $down, $watch) {
        $o = $occ('store_down', $watch([$down(['since' => '2026-12-12 23:40:00'])]));
        expect($o['details'])->toContain('desde el sábado 12/12 a las 23:40 (hora de Venezuela)');
    });

    it('sin caídas y con una que volvió hoy: tildada sola, con cuánto estuvo sin abrir', function () use ($occ, $back, $watch) {
        $o = $occ('store_down', $watch([], [$back()]));
        expect($o['title'])->toBe('La landing de Comprimax volvió a abrir')
            ->and($o['auto_done'])->toBeTrue()
            ->and($o['auto_note'])->toBe('Volvió a abrir a las 10:10 (estuvo cerca de 30 min sin abrir).');
        $two = $occ('store_down', $watch([], [$back(), $back(['product' => 'BuniCare', 'to' => '2026-12-14 11:00:00', 'minutes' => 80])]));
        expect($two['title'])->toBe('Tus landings volvieron a abrir')
            ->and($two['auto_note'])->toBe('Volvieron a abrir; la última, a las 11:00.')
            ->and($two['lines'][0])->toBe(['label' => 'Comprimax · comprimax', 'value' => 'Abre', 'note' => 'Sin abrir de 9:40 a 10:10']);
    });

    it('en «Tu hora» de Portugal: las horas y el nombre de la zona', function () use ($occ, $down, $back, $watch) {
        expect($occ('store_down', $watch([$down()], [], 'Europe/Lisbon'))['details'])->toContain('desde las 13:40 (hora de Portugal)');
        expect($occ('store_down', $watch([], [$back()], 'Europe/Lisbon'))['auto_note'])->toBe('Volvió a abrir a las 14:10 (estuvo cerca de 30 min sin abrir).');
    });

    it('sin nada, u otro día, no sale', function () use ($occ, $down, $watch) {
        expect($occ('store_down', $watch())['hidden'])->toBeTrue()
            ->and($occ('store_down', [])['hidden'])->toBeTrue()
            ->and($occ('store_down', $watch([$down()]), '2026-12-15')['hidden'])->toBeTrue();
    });
});

describe('«Renueva tu dominio X»', function () use ($occ) {
    $dom = fn (array $d = []) => $d + ['domain' => 'nuviora.shop', 'kind' => 'expires', 'expires_on' => '2027-01-13', 'left' => 30, 'last_error' => null];

    it('el día del aviso: cuántos días faltan, la fecha y «Ya lo renové»', function () use ($occ, $dom) {
        $o = $occ('store_domain', ['store_domains' => [$dom()]]);
        expect($o['title'])->toBe('Renueva tu dominio nuviora.shop: vence en 30 días')
            ->and($o['details'])->toBe('Vence el miércoles 13/1. Si vence, la tienda deja de abrir y los anuncios gastan sin traer pedidos (pasó el 05/12/2026). '
                . 'Renuévalo donde lo compraste y toca «Ya lo renové».')
            ->and($o['actions'])->toBe([['label' => 'Ya lo renové', 'mark' => 'done']])
            ->and($o['auto_done'])->toBeFalse();
        expect($occ('store_domain', ['store_domains' => [$dom(['left' => 1])]])['title'])->toBe('Renueva tu dominio nuviora.shop: vence mañana')
            ->and($occ('store_domain', ['store_domains' => [$dom(['left' => 0])]])['title'])->toBe('Renueva tu dominio nuviora.shop: vence hoy');
    });

    it('sin fecha: «Mira cuándo vence tu dominio X» y «Ya lo miré»', function () use ($occ, $dom) {
        $o = $occ('store_domain', ['store_domains' => [$dom(['domain' => 'tienda.com.ve', 'kind' => 'unknown', 'expires_on' => null, 'left' => null,
            'last_error' => 'Ese dominio no tiene registro público.'])]]);
        expect($o['title'])->toBe('Mira cuándo vence tu dominio tienda.com.ve')
            ->and($o['details'])->toContain('(Ese dominio no tiene registro público)')
            ->and($o['details'])->toContain('GoDaddy')
            ->and($o['actions'])->toBe([['label' => 'Ya lo miré', 'mark' => 'done']]);
    });

    it('con dos dominios: una sola tarea con una línea cada uno y «Hecho»', function () use ($occ, $dom) {
        $o = $occ('store_domain', ['store_domains' => [$dom(['left' => 7]), $dom(['domain' => 'otra.com.ve', 'kind' => 'unknown', 'expires_on' => null, 'left' => null])]]);
        expect($o['title'])->toBe('Revisa tus dominios (2)')
            ->and(array_column($o['lines'], 'value'))->toBe(['Vence en 7 días', 'Sin fecha'])
            ->and($o['actions'])->toBe([['label' => 'Hecho', 'mark' => 'done']]);
    });

    it('sin aviso hoy, u otro día, no sale', function () use ($occ, $dom) {
        expect($occ('store_domain', ['store_domains' => []])['hidden'])->toBeTrue()
            ->and($occ('store_domain', [])['hidden'])->toBeTrue()
            ->and($occ('store_domain', ['store_domains' => [$dom()]], '2026-12-15')['hidden'])->toBeTrue();
    });
});
