<?php

use App\Services\Calendar\Rules\AgentDay;
use App\Services\Calendar\Rules\DayHours;
use App\Services\Calendar\Rules\NoteRules;
use App\Services\Calendar\Rules\Schedule;
use Carbon\CarbonImmutable;

// 24/12/2026 «Tu día» por horas: las cuentas (sin base de datos). Las horas, en minutos: 540 = 9:00.

$card = fn (string $id, ?int $start, int $minutes = 30, array $more = []) => $more + ['id' => $id, 'key' => $id, 'title' => strtoupper($id),
    'start' => $start, 'minutes' => $minutes, 'open' => true, 'done' => false, 'earliest' => null];

describe('Poner una cosa a una hora', function () use ($card) {
    it('lo que choca se corre, y lo que no choca se queda', function () use ($card) {
        $r = DayHours::place([$card('a', null, 60), $card('b', 570, 30), $card('c', 600, 30), $card('d', 780, 30)], ['a'], 540);

        expect($r['start'])->toBe(540)->and($r['joined'])->toBeNull()
            ->and($r['changes'])->toBe(['b' => 600, 'c' => 630])->and($r['pushed'])->toBe(['B', 'C'])->and($r['out'])->toBe([]);
    });

    it('soltarla encima de otra las junta, aunque caiga a la mitad; el bloque dura lo que la más larga', function () use ($card) {
        $r = DayHours::place([$card('a', null, 60), $card('b', 540, 30), $card('c', 570, 30)], ['a'], 555);

        expect($r['start'])->toBe(540)->and($r['joined'])->toBe('B')->and($r['changes'])->toBe(['c' => 600]);
    });

    it('con «sin juntar», la otra se corre (la alarma: «En 15 minutos»)', function () use ($card) {
        $r = DayHours::place([$card('a', 540), $card('b', 540, 15), $card('c', 555 + 15, 30)], ['a', 'b'], 555, false);

        expect($r['start'])->toBe(555)->and($r['joined'])->toBeNull()->and($r['changes'])->toBe(['c' => 585]);
    });

    it('lo que ya no cabe antes de las 19:00 queda sin hora', function () use ($card) {
        $r = DayHours::place([$card('a', null, 60), $card('b', 1080, 45), $card('c', 1125, 15)], ['a'], 1035);

        // a: 17:15 a 18:15; b no entra hasta las 19:00 → 18:15 a 19:00; c queda afuera
        expect($r['changes'])->toBe(['b' => 1095, 'c' => null])->and($r['out'])->toBe(['C']);
    });

    it('no empieza antes de las 7:00 ni termina después de las 19:00', function () use ($card) {
        expect(DayHours::place([$card('a', null, 60)], ['a'], 300)['start'])->toBe(420)
            ->and(DayHours::place([$card('a', null, 60)], ['a'], 1130)['start'])->toBe(1080)
            ->and(DayHours::place([$card('a', null, 60)], ['a'], 550)['start'])->toBe(540);
    });

    it('lo hecho no se corre ni junta', function () use ($card) {
        $r = DayHours::place([$card('a', null), $card('b', 540, 30, ['open' => false, 'done' => true])], ['a'], 540);

        expect($r['joined'])->toBeNull()->and($r['changes'])->toBe([]);
    });

    it('la conciliación no va antes de estar lista, ni se junta con algo de antes', function () use ($card) {
        $r = DayHours::place([$card('a', null, 30, ['earliest' => 600]), $card('b', 540, 90)], ['a'], 555);

        expect($r['start'])->toBe(600)->and($r['waited'])->toBeTrue()->and($r['joined'])->toBeNull();
    });
});

describe('Acomodar mi día', function () use ($card) {
    it('llena los huecos en orden y respeta lo que ya tiene hora', function () use ($card) {
        $r = DayHours::arrange([$card('a', null, 60), $card('b', null, 30), $card('fija', 600, 60)], 540);

        expect($r)->toBe(['changes' => ['a' => 540, 'b' => 660], 'out' => []]);
    });

    it('empieza a la hora que diga: a las 7, a las 11 o a las 16', function (int $from, array $expected) use ($card) {
        expect(DayHours::arrange([$card('a', null, 60), $card('b', null, 60), $card('c', null, 60), $card('d', null, 15)], $from)['changes'])->toBe($expected);
    })->with([
        [420, ['a' => 420, 'b' => 480, 'c' => 540, 'd' => 600]],
        [660, ['a' => 660, 'b' => 720, 'c' => 780, 'd' => 840]],
        [960, ['a' => 960, 'b' => 1020, 'c' => 1080]],
    ]);

    it('lo que quedó antes de esa hora sin hacerse busca otro lugar, y su bloque no se separa', function () use ($card) {
        $r = DayHours::arrange([$card('a', 540, 30), $card('b', 540, 15), $card('corre', 645, 30)], 660);

        expect($r['changes'])->toBe(['a' => 675, 'b' => 675]);
    });

    it('dice lo que no cabe', function () use ($card) {
        $r = DayHours::arrange([$card('a', null, 120), $card('b', null, 60)], 1050);

        expect($r)->toBe(['changes' => ['b' => 1050], 'out' => ['A']]);
    });
});

describe('De dónde sale la hora', function () {
    it('gana el día, después el día de la semana y después siempre; cada dato por su lado', function () {
        $r = DayHours::resolve(['minutes' => 45], ['start' => 600, 'minutes' => 30], ['start' => 540, 'alarm' => 'end']);

        expect($r)->toBe(['start' => 600, 'minutes' => 45, 'priority' => null, 'alarm' => 'end', 'scope' => 'weekday']);
    });

    it('«sin hora» solo hoy gana sobre la de siempre; sin nada guardado, las dos alarmas', function () {
        $r = DayHours::resolve(['start' => DayHours::NONE], [], ['start' => 540]);

        expect($r['start'])->toBeNull()->and($r['scope'])->toBe('day')->and($r['alarm'])->toBe('both');
    });

    it('la conciliación está lista a las 10:00 de Portugal en invierno y a las 11:00 en verano', function () {
        expect(DayHours::earliest('rule:reconciliation', '2027-01-11', 'Europe/Lisbon'))->toBe(600)
            ->and(DayHours::earliest('rule:reconciliation', '2027-07-12', 'Europe/Lisbon'))->toBe(660)
            ->and(DayHours::earliest('rule:reconciliation', '2027-07-12', 'America/Caracas'))->toBe(360)
            ->and(DayHours::earliest('rule:rate', '2027-07-12', 'Europe/Lisbon'))->toBeNull()
            ->and(DayHours::resolve([], [], ['start' => 600], 660)['start'])->toBe(660);
    });
});

it('una u otra: hecha una, la otra queda libre; con las dos a la vez, no', function () use ($card) {
    $items = [$card('a', 900, 60, ['open' => false, 'done' => true]), $card('b', 900, 60), $card('c', 960)];

    expect(DayHours::freed($items, ['a,b' => true]))->toBe(['b' => 'A'])
        ->and(DayHours::freed($items, []))->toBe([])
        // descartar una no es hacerla: la otra sigue en pie
        ->and(DayHours::freed([$card('a', 900, 60, ['open' => false]), $card('b', 900)], ['a,b' => true]))->toBe([]);
});

it('lo programado de la IA sale en la hora del dueño, y la conciliación al lado de la suya', function () {
    $lunes = array_map(fn ($a) => DayHours::label($a['start']) . ' ' . $a['title'], AgentDay::on('2027-01-11', 'Europe/Lisbon', 615));

    expect($lunes)->toBe(['9:00 Lee las tendencias de China y Temu', '10:15 Hace la conciliación cuando entras al banco', '11:00 Monta los productos elegidos',
        '13:00 Pide los catálogos a los proveedores', '17:00 Recoge los catálogos'])
        ->and(array_column(AgentDay::on('2027-07-14', 'Europe/Lisbon'), 'start'))->toBe([600, 720]);
});

describe('El primer jueves, el último viernes y la rutina', function () {
    $dates = fn (array $p, string $from, string $to, array $holidays = []) => array_column(
        Schedule::dates($p + ['start' => '2026-12-01', 'type' => 'task'], CarbonImmutable::parse($from), CarbonImmutable::parse($to), $holidays), 'date');

    it('el primer jueves y el último viernes de cada mes', function () use ($dates) {
        expect($dates(['repeat' => 'monthly_weekday', 'days' => [4], 'every' => 1], '2027-01-01', '2027-04-30'))->toBe(['2027-01-07', '2027-02-04', '2027-03-04', '2027-04-01'])
            ->and($dates(['repeat' => 'monthly_weekday', 'days' => [5], 'every' => 5], '2027-01-01', '2027-04-30'))->toBe(['2027-01-29', '2027-02-26', '2027-03-26', '2027-04-30'])
            ->and(Schedule::label(['repeat' => 'monthly_weekday', 'days' => [5], 'every' => 5, 'start' => '2026-12-01']))->toBe('Cada mes, el último viernes');
    });

    it('si cae feriado se corre, y el domingo elegido se queda', function () use ($dates) {
        expect($dates(['repeat' => 'monthly_weekday', 'days' => [5], 'every' => 1], '2027-01-01', '2027-01-31', ['2027-01-01']))->toBe(['2027-01-02'])
            ->and($dates(['repeat' => 'monthly_weekday', 'days' => [7], 'every' => 1], '2027-01-01', '2027-01-31'))->toBe(['2027-01-03']);
    });

    it('el día 31 en un mes de 30 es el último', function () use ($dates) {
        expect($dates(['repeat' => 'monthly', 'day' => 31], '2027-04-01', '2027-04-30'))->toBe(['2027-04-30']);
    });

    it('de lunes a viernes es rutina: el feriado no sale ni se junta con el sábado', function () use ($dates) {
        $p = ['repeat' => 'weekly', 'days' => [1, 2, 3, 4, 5]];
        expect($dates($p, '2026-12-21', '2026-12-28', ['2026-12-24', '2026-12-25']))->toBe(['2026-12-21', '2026-12-22', '2026-12-23', '2026-12-28'])
            ->and(Schedule::label($p + ['start' => '2026-12-01']))->toBe('De lunes a viernes')
            ->and(Schedule::isRoutine($p))->toBeTrue()
            ->and(Schedule::isRoutine(['repeat' => 'weekly', 'days' => [1, 3, 5]]))->toBeFalse()
            ->and(Schedule::isRoutine(['every' => 2] + $p))->toBeFalse();
    });

    it('avisa qué falta', function () {
        $note = NoteRules::normalize(['title' => 'Reunión', 'date' => '2027-01-07', 'repeat' => 'monthly_weekday', 'repeat_days' => [], 'repeat_every' => 6]);
        expect(NoteRules::problems($note))->toHaveKeys(['repeat_days', 'repeat_every']);
    });
});
