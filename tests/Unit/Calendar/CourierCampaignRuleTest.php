<?php

use App\Notifications\MetaWorkNotification;
use App\Models\User;
use App\Services\Calendar\Rules\DayPlan;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\Calendar\Rules\Schedule;
use App\Services\Storefront\CourierCampaignRules;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Events\BroadcastNotificationCreated;

// Nunca «Agotado» (dueño, 22/12/2026: «me debe aparecer una alerta y una tarea en mi calendario en el sistema para apagar la
// campaña que va al resto de venezuela»), en PHP puro. Diciembre de 2026: martes 22, domingo 27.

$occ = fn (?array $facts, string $zone = 'America/Caracas', string $due = '2026-12-22') => ReminderRules::occurrence('courier_campaign', $due, '2026-12-22',
    ['courier_campaigns' => $facts, 'zone' => $zone, 'business_zone' => 'America/Caracas']);
$open = fn (array $x = []) => $x + ['product' => 'Comprimax', 'campaigns' => ['COMPRIMAX | RDV'], 'since' => '2026-12-22 09:40:00', 'read_at' => '2026-12-22 09:30:00'];
$at = fn (string $t) => CarbonImmutable::parse("2026-12-22 {$t}:00", 'America/Caracas');
$short = [7 => ['product' => 'Comprimax']];

it('viene encendida aunque los ajustes guardados no la conozcan (sin migración), y se puede apagar', function () {
    expect(ReminderRules::normalizeSettings(['store_down' => ['on' => true]])['courier_campaign'])->toBe(['on' => true])
        ->and(ReminderRules::normalizeSettings(['courier_campaign' => ['on' => false]])['courier_campaign'])->toBe(['on' => false])
        ->and(ReminderRules::settingsProblems(['courier_campaign' => ['on' => false]]))->toBe([]);
});

it('como «La landing no abre»: todos los días, también el domingo, sin contar para la racha; alta y 5 minutos', function () {
    $dates = array_column(Schedule::dates(ReminderRules::pattern('courier_campaign', ReminderRules::normalizeSettings(null)),
        CarbonImmutable::parse('2026-12-26'), CarbonImmutable::parse('2026-12-28')), 'date');
    expect($dates)->toBe(['2026-12-26', '2026-12-27', '2026-12-28'])
        ->and(ReminderRules::countsForStreak('rule:courier_campaign'))->toBeFalse()
        ->and(DayPlan::defaults('rule:courier_campaign'))->toBe(['priority' => 'alta', 'minutes' => 5]);
});

it('una: qué apagar, por qué, cuándo se leyó Meta y el enlace', function () use ($occ, $open) {
    $o = $occ(['open' => [$open()], 'closed' => []]);
    expect($o['title'])->toBe('Apaga la campaña del Resto de Venezuela de Comprimax: no hay para mandar por encomienda')
        ->and($o['details'])->toBe('Ninguna ciudad que manda encomiendas tiene este producto, ni para el pedido más chico: el resto del país no puede pedir y los anuncios '
            . 'siguen gastando. Apágala en Meta (el sistema no apaga nada solo). El sistema lee Meta cada 30 minutos (la última vez, el 22/12, 9:30, hora de Venezuela): '
            . 'cuando la vea apagada o vuelva a haber, esto se tilda solo.')
        ->and($o['lines'])->toBe([['label' => 'Comprimax', 'value' => 'Prendida', 'note' => 'COMPRIMAX | RDV · desde el 22/12, 9:40']])
        ->and($o['actions'])->toBe([['label' => 'Ver mis campañas', 'link' => '/meta-ads']])
        ->and($o['auto_done'])->toBeFalse();
    // en «Tu hora» de Portugal, y recién vista (sin «desde»)
    $o = $occ(['open' => [$open(['since' => null])], 'closed' => []], 'Europe/Lisbon');
    expect($o['details'])->toContain('el 22/12, 13:30, hora de Portugal')->and($o['lines'][0]['note'])->toBe('COMPRIMAX | RDV');
});

it('varias campañas o varios productos: en plural', function () use ($occ, $open) {
    expect($occ(['open' => [$open(['campaigns' => ['A', 'B']])], 'closed' => []])['title'])
        ->toBe('Apaga las campañas del Resto de Venezuela de Comprimax: no hay para mandar por encomienda')
        ->and($occ(['open' => [$open(), $open(['product' => 'BuniCare'])], 'closed' => []])['title'])
        ->toBe('Apaga las campañas del Resto de Venezuela de Comprimax y BuniCare: no hay para mandar por encomienda')
        ->and($occ(['open' => [$open(), $open(), $open()], 'closed' => []])['title'])
        ->toBe('Apaga las campañas del Resto de Venezuela de 3 productos: no hay para mandar por encomienda');
});

it('resuelta hoy: tildada sola, con el porqué; con otra todavía abierta, sigue pendiente', function () use ($occ, $open) {
    $campaign = ['product' => 'Comprimax', 'why' => 'campaign', 'at' => '2026-12-22 10:00:00'];
    $o = $occ(['open' => [], 'closed' => [$campaign]]);
    expect($o['auto_done'])->toBeTrue()->and($o['auto_note'])->toBe('La campaña ya está apagada.');
    expect($occ(['open' => [], 'closed' => [['why' => 'stock'] + $campaign]])['auto_note'])->toBe('Ya hay otra vez para mandar por encomienda.');
    $o = $occ(['open' => [$open(['product' => 'BuniCare'])], 'closed' => [$campaign]]);
    expect($o['auto_done'])->toBeFalse()->and(array_column($o['lines'], 'value'))->toBe(['Prendida', 'Listo']);
});

it('sin nada, sin datos u otro día, no sale', function () use ($occ, $open) {
    expect($occ(['open' => [], 'closed' => []])['hidden'])->toBeTrue()
        ->and($occ(null)['hidden'])->toBeTrue()
        ->and($occ(['open' => [$open()], 'closed' => []], 'America/Caracas', '2026-12-23')['hidden'])->toBeTrue();
});

it('la campanita: una por caso; si vuelve antes de 12 horas, la tarea sale y no suena', function () use ($at, $short) {
    $a = CourierCampaignRules::next([], $short, [], $at('09:00'));
    expect($a['ring'])->toBe([7])->and($a['started'])->toBe([7]);
    $b = CourierCampaignRules::next($a['state'], $short, [], $at('09:10'));
    expect($b['ring'])->toBe([])->and($b['started'])->toBe([])->and($b['state'])->toBe($a['state']);
    // vuelve a haber, y se acaba otra vez al rato
    $c = CourierCampaignRules::next($b['state'], [], [7 => 'stock'], $at('10:00'));
    expect($c['state'][7])->toMatchArray(['ended_at' => '2026-12-22 10:00:00', 'why' => 'stock']);
    $d = CourierCampaignRules::next($c['state'], $short, [], $at('11:00'));
    expect($d['started'])->toBe([7])->and($d['ring'])->toBe([])->and($d['state'][7])->toMatchArray(['since' => '2026-12-22 11:00:00', 'ended_at' => null]);
    // después de 12 horas, es un caso nuevo con su campanita
    expect(CourierCampaignRules::next($c['state'], $short, [], $at('21:00'))['ring'])->toBe([7]);
});

it('un caso terminado se olvida a los 2 días; el que ya no va en el formulario, enseguida', function () use ($at, $short) {
    $a = CourierCampaignRules::next([], $short, [], $at('09:00'))['state'];
    $b = CourierCampaignRules::next($a, [], [7 => 'campaign'], $at('10:00'))['state'];
    expect(CourierCampaignRules::next($b, [], [7 => 'campaign'], $at('10:00')->addDay())['state'])->toBe($b)
        ->and(CourierCampaignRules::next($b, [], [], $at('10:01')->addDays(2))['state'])->toBe([])
        ->and(CourierCampaignRules::next($a, [], [], $at('10:00'))['state'])->toBe([]);
});

it('la campanita dice qué apagar y llega en vivo con su tipo (su color en el panel)', function () {
    expect(CourierCampaignRules::bell(['Comprimax']))->toBe('Apaga la campaña del Resto de Venezuela de Comprimax: no hay para mandar por encomienda y sus anuncios siguen gastando.')
        ->and(CourierCampaignRules::bell(['A', 'B', 'C']))->toContain('de A, B y C:');
    $n = new MetaWorkNotification('courier_campaign', 'x', '/calendario');
    expect((new BroadcastNotificationCreated($u = new User(), $n, $n->toBroadcast($u)->data))->broadcastWith()['type'])->toBe('courier_campaign');
});
