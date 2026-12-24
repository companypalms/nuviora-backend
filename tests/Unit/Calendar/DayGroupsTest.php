<?php

use App\Services\Calendar\Rules\DayGroups;
use App\Services\Calendar\Rules\ReminderRules;

// «Tu día» con menos tareas (dueño, 24/12/2026: «que exclusivamente aparezca lo más esencial e importante»): qué se junta en
// una sola línea y cómo queda. Nada se esconde.

$hoy = '2026-11-06';
$rules = ReminderRules::normalizeSettings(null);
$item = fn (string $key, array $over = []) => $over + ['item_key' => $key, 'date' => '2026-11-06', 'due_date' => '2026-11-06', 'title' => $key,
    'text' => "{$key}.", 'type' => 'task', 'source' => 'system', 'status' => 'pending', 'mark' => null, 'minutes' => 10, 'optional' => false, 'streak' => true];
$mark = fn (string $status = 'done', string $at = '2026-11-06 10:00') => ['status' => $status, 'note' => null, 'source' => 'owner', 'by' => 'Fran', 'at' => $at, 'at_zone' => $at];
$auto = ['status' => 'done', 'mark' => ['status' => 'done', 'note' => 'Nada por aprobar.', 'source' => 'auto', 'by' => null, 'at' => null, 'at_zone' => null]];

it('todo lo que se junta existe, y ninguna decisión se acumula (una de ayer no aparece dos veces)', function () {
    foreach (DayGroups::PARENTS as $key => $parent) {
        expect(ReminderRules::RULES)->toHaveKey($key);
        expect(DayGroups::LABELS)->toHaveKey($parent);
        if ($parent === 'decisions') {
            expect(ReminderRules::RULES[$key]['accumulates'])->toBeFalse();
        }
    }
    // en su propia línea: lo que hace el dueño y las alarmas del día en que pasan
    expect(array_values(array_diff(array_keys(ReminderRules::RULES), array_keys(DayGroups::PARENTS))))->toEqualCanonicalizing([
        'rate', 'meta_analysis', 'reconciliation', 'sellers_pay', 'agencies_pay', 'editor_leader_pay', 'review_week', 'review_month', 'goals_month',
        'store_down', 'courier_campaign', 'abandoned_messages', 'ai_topic_brake', 'store_domain', 'store_permit',
        'trip_order', // la mercancía del viaje se pide hoy, antes de que cierre el proveedor (dueño, 24/12/2026)
    ]);
});

it('las decisiones van en una línea con su número, sus minutos y todas adentro (primero las que faltan)', function () use ($item, $rules, $hoy, $auto) {
    $out = DayGroups::fold([$item('note:1'), $item('rule:approvals', $auto), $item('rule:rate'), $item('rule:refund_due'), $item('rule:meta_queue', ['minutes' => 5])], $rules, $hoy);

    expect(array_column($out, 'item_key'))->toBe(['note:1', DayGroups::DECISIONS, 'rule:rate']);
    expect($out[1])->toMatchArray(['title' => 'Decisiones de hoy (2)', 'status' => 'pending', 'minutes' => 15, 'due_date' => $hoy, 'mark' => null]);
    expect(array_column($out[1]['children'], 'item_key'))->toBe(['rule:refund_due', 'rule:meta_queue', 'rule:approvals']);
    expect($out[1]['text'])->toBe('Decisiones de hoy (2): rule:refund_due; rule:meta_queue.');
});

it('adentro, primero lo de más prioridad y, a igual prioridad, el dinero y los clientes', function () use ($item, $rules, $hoy) {
    $out = DayGroups::fold([$item('rule:meta_profile', ['priority' => 'alta']), $item('rule:inventory', ['priority' => 'normal']), $item('rule:refund_due', ['priority' => 'alta']),
        $item('rule:meta_bank', ['priority' => 'urgente']), $item('rule:approvals', ['priority' => 'alta'])], ['meta_analysis' => ['on' => false]] + $rules, $hoy);
    $dentro = collect($out)->firstWhere('item_key', DayGroups::DECISIONS)['children'];
    expect(array_values(array_diff(array_column($dentro, 'item_key'), ['rule:meta_bank'])))->toBe(['rule:approvals', 'rule:refund_due', 'rule:meta_profile', 'rule:inventory']);
});

it('se termina sola con la última; si no había nada, lo dice; descartadas todas, queda descartada', function () use ($item, $rules, $hoy, $auto, $mark) {
    $sola = DayGroups::fold([$item('rule:approvals', $auto)], $rules, $hoy)[0];
    expect($sola)->toMatchArray(['title' => 'Decisiones de hoy', 'status' => 'done'])->and($sola['mark'])->toMatchArray(['source' => 'auto', 'note' => 'No había nada por decidir.']);

    $hecha = DayGroups::fold([$item('rule:approvals', $auto), $item('rule:refund_due', ['status' => 'done', 'mark' => $mark()]),
        $item('rule:meta_queue', ['status' => 'dismissed', 'mark' => $mark('dismissed', '2026-11-06 11:00')])], $rules, $hoy)[0];
    expect($hecha['status'])->toBe('done')->and($hecha['mark'])->toMatchArray(['source' => 'owner', 'at' => '2026-11-06 11:00', 'status' => 'done']);

    $fuera = DayGroups::fold([$item('rule:refund_due', ['status' => 'dismissed', 'mark' => $mark('dismissed')])], $rules, $hoy)[0];
    expect($fuera['status'])->toBe('dismissed');
});

it('lo que no frena nada no la hace pendiente, pero sigue adentro', function () use ($item, $rules, $hoy) {
    $out = DayGroups::fold([$item('rule:meta_owner_review', ['optional' => true])], $rules, $hoy)[0];
    expect($out['optional'])->toBeTrue()->and($out['title'])->toBe('Decisiones de hoy (1)');
    expect(DayGroups::fold([$item('rule:meta_owner_review', ['optional' => true]), $item('rule:approvals')], $rules, $hoy)[0]['optional'])->toBeFalse();
});

it('la que el dueño saca aparte sale en su línea; otro día dice «Decisiones del día», sin número', function () use ($item, $hoy) {
    $apart = ReminderRules::normalizeSettings(['approvals' => ['apart' => true]]);
    expect(array_column(DayGroups::fold([$item('rule:approvals'), $item('rule:refund_due')], $apart, $hoy), 'item_key'))->toBe(['rule:approvals', DayGroups::DECISIONS]);
    expect(DayGroups::fold([$item('rule:approvals', ['date' => '2026-11-07'])], ReminderRules::normalizeSettings(null), $hoy)[0]['title'])->toBe('Decisiones del día');
});

it('una revisión con partes se termina con la última; a mano, cierra las que quedan', function () use ($item, $rules, $hoy, $auto, $mark) {
    $abierta = DayGroups::fold([$item('rule:meta_analysis', $auto), $item('rule:review_3days'), $item('rule:meta_bank', $auto)], $rules, $hoy);
    expect($abierta)->toHaveCount(1);
    expect($abierta[0])->toMatchArray(['item_key' => 'rule:meta_analysis', 'status' => 'pending', 'mark' => null, 'own_done' => true, 'minutes' => 10]);
    expect($abierta[0]['text'])->toBe('rule:meta_analysis. Falta también: rule:review_3days.');

    $aMano = DayGroups::fold([$item('rule:meta_analysis', ['status' => 'done', 'mark' => $mark()]), $item('rule:review_3days')], $rules, $hoy)[0];
    expect($aMano['status'])->toBe('done')->and($aMano['children'][0])->toMatchArray(['status' => 'done', 'closed_with_parent' => true]);

    $todo = DayGroups::fold([$item('rule:meta_analysis', $auto), $item('rule:review_3days', ['status' => 'done', 'mark' => $mark()])], $rules, $hoy)[0];
    expect($todo['status'])->toBe('done');
    expect(DayGroups::fold([$item('rule:meta_analysis'), $item('rule:review_3days')], $rules, $hoy)[0]['minutes'])->toBe(20);
});

it('si la que la contiene está apagada o no sale ese día, sale sola: nunca se esconde', function () use ($item, $rules, $hoy) {
    $off = ReminderRules::normalizeSettings(['meta_analysis' => ['on' => false]]);
    expect(array_column(DayGroups::fold([$item('rule:review_3days')], $off, $hoy), 'item_key'))->toBe(['rule:review_3days']);
    expect(array_column(DayGroups::fold([$item('rule:review_3days'), $item('rule:meta_analysis', ['date' => '2026-11-05'])], $rules, $hoy), 'item_key'))
        ->toBe(['rule:review_3days', 'rule:meta_analysis']);
});

it('de una revisión o unas metas atrasadas queda solo la última vez; los pagos y las notas, todos', function () use ($item) {
    $r = fn (string $key, string $due, array $o = []) => $item($key, $o + ['date' => $due, 'due_date' => $due, 'status' => 'overdue', 'type' => 'review']);
    $list = [$r('rule:review_week', '2026-10-22'), $r('rule:review_week', '2026-10-29'), $r('rule:review_month', '2026-10-08'), $r('rule:goals_month', '2026-09-30', ['type' => 'task']), $r('rule:goals_month', '2026-10-31', ['type' => 'task']),
        $r('rule:sellers_pay', '2026-10-26', ['type' => 'payment']), $r('rule:sellers_pay', '2026-11-02', ['type' => 'payment']),
        $r('note:1', '2026-10-20', ['source' => 'owner', 'type' => 'task']), $r('note:1', '2026-10-27', ['source' => 'owner', 'type' => 'task'])];

    expect(array_map(fn ($i) => $i['item_key'] . ' ' . $i['due_date'], DayGroups::onlyLatest($list, $list)))->toBe([
        'rule:review_week 2026-10-29', 'rule:review_month 2026-10-08', 'rule:goals_month 2026-10-31', 'rule:sellers_pay 2026-10-26', 'rule:sellers_pay 2026-11-02', 'note:1 2026-10-20', 'note:1 2026-10-27']);
    // con la de hoy ya en la lista (hecha o no), las de antes no salen
    expect(DayGroups::onlyLatest([$r('rule:review_week', '2026-10-29')], [$r('rule:review_week', '2026-10-29'), $item('rule:review_week', ['due_date' => '2026-11-05', 'status' => 'done'])]))->toBe([]);
});
