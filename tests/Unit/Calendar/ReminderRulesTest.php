<?php

use App\Services\Calendar\Rules\ReminderRules;
use App\Services\Calendar\Rules\Schedule;
use Carbon\CarbonImmutable;

// Calendario del dueño (Etapa 3, paso 2): los recordatorios que pone el sistema (entrevista del 2026-10-29).
// Noviembre de 2026: lunes 2, jueves 5, domingo 8 (la revisión del mes pasa al lunes 9). Octubre termina el sábado 31.

$on = ReminderRules::normalizeSettings(null);
$dates = fn (string $key, array $settings, string $from, string $to) => array_column(
    Schedule::dates(ReminderRules::pattern($key, $settings), CarbonImmutable::parse($from), CarbonImmutable::parse($to)), 'date');

describe('Cuándo tocan', function () use ($on, $dates) {
    it('la rutina va de lunes a sábado; el domingo no aparece', function () use ($on, $dates) {
        expect($dates('rate', $on, '2026-11-01', '2026-11-08'))
            ->toBe(['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06', '2026-11-07']);
    });

    it('la semana pasada se revisa los jueves (o el día que elija el dueño)', function () use ($on, $dates) {
        expect($dates('review_week', $on, '2026-11-01', '2026-11-30'))->toBe(['2026-11-05', '2026-11-12', '2026-11-19', '2026-11-26']);
        $friday = ReminderRules::normalizeSettings(['review_week' => ['weekday' => 5]]);
        expect($dates('review_week', $friday, '2026-11-01', '2026-11-14'))->toBe(['2026-11-06', '2026-11-13']);
    });

    it('el mes pasado se revisa el día 8; en noviembre de 2026 es domingo y pasa al lunes 9', function () use ($on, $dates) {
        expect($dates('review_month', $on, '2026-10-01', '2026-12-31'))->toBe(['2026-10-08', '2026-11-09', '2026-12-08']);
    });

    it('las metas del mes siguiente, el último día hábil del mes (el sábado 31 de octubre)', function () use ($on, $dates) {
        expect($dates('goals_month', $on, '2026-10-01', '2026-11-30'))->toBe(['2026-10-31', '2026-11-30']);
    });
});

describe('Qué dicen', function () {
    it('los últimos 3 días: el lunes, de viernes a domingo, con su reporte y el panel en esas fechas', function () {
        $o = ReminderRules::occurrence('review_3days', '2026-11-02', '2026-11-02', []);
        expect($o['details'])->toBe('Del viernes 30/10 al domingo 1/11.');
        expect($o['link'])->toBe('/reportes-negocio?tipo=daily&desde=2026-10-30&hasta=2026-11-01');
        expect($o['actions'])->toBe([
            ['label' => 'Abrir el reporte', 'link' => '/reportes-negocio?tipo=daily&desde=2026-10-30&hasta=2026-11-01'],
            ['label' => 'Abrir panel', 'link' => '/panel-dueno?desde=2026-10-30&hasta=2026-11-01'],
        ]);
        expect($o['auto_done'])->toBeFalse();
    });

    it('.48b-2: se tilda sola cuando el dueño abrió el reporte de esas mismas fechas', function () {
        $facts = ['report_views' => ['weekly|2026-10-26|2026-11-01' => '8:05', 'daily|2026-10-29|2026-10-31' => '7:20']];
        $o = ReminderRules::occurrence('review_week', '2026-11-05', '2026-11-05', $facts);
        expect($o['auto_done'])->toBeTrue();
        expect($o['auto_note'])->toBe('Abriste el reporte a las 8:05.');
        // El reporte diario de otros días no cuenta para el lunes 2/11 (mira del 30/10 al 1/11)
        expect(ReminderRules::occurrence('review_3days', '2026-11-02', '2026-11-02', $facts)['auto_done'])->toBeFalse();
    });

    it('la semana pasada: el jueves 5 de noviembre mira del lunes 26/10 al domingo 1/11', function () {
        $o = ReminderRules::occurrence('review_week', '2026-11-05', '2026-11-05', []);
        expect($o['details'])->toBe('Del lunes 26/10 al domingo 1/11: cuánto se ganó, cuánto se perdió y por producto.');
        expect($o['link'])->toBe('/reportes-negocio?tipo=weekly&desde=2026-10-26&hasta=2026-11-01');
    });

    it('el mes pasado: octubre completo (aunque se mire el lunes 9)', function () {
        $o = ReminderRules::occurrence('review_month', '2026-11-08', '2026-11-09', []);
        expect($o['title'])->toBe('Revisar el mes pasado (octubre)');
        expect($o['details'])->toBe('Del 1/10 al 31/10: el mes completo.');
        expect($o['link'])->toBe('/reportes-negocio?tipo=monthly&desde=2026-10-01&hasta=2026-10-31');
    });

    it('las metas: se tilda sola cuando están puestas las del mes siguiente', function () {
        $o = ReminderRules::occurrence('goals_month', '2026-10-31', '2026-10-29', ['goal_months' => ['2026-10']]);
        expect($o['title'])->toBe('Poner las metas de noviembre');
        expect($o['auto_done'])->toBeFalse();
        $done = ReminderRules::occurrence('goals_month', '2026-10-31', '2026-10-29', ['goal_months' => ['2026-10', '2026-11']]);
        expect($done['auto_done'])->toBeTrue();
        expect($done['auto_note'])->toBe('Ya pusiste las metas de noviembre.');
    });

    it('la tasa: muestra las de hoy y se tilda sola si se guardó una ese día', function () {
        $facts = ['rate_days' => ['2026-10-29' => '9:12'], 'rates' => ['bcv_usd' => 36.5, 'bcv_eur' => 39.8, 'binance_usd' => 40.1, 'updated_at' => '2026-10-29 09:12:00']];
        $o = ReminderRules::occurrence('rate', '2026-10-29', '2026-10-29', $facts);
        expect($o['auto_done'])->toBeTrue();
        expect($o['auto_note'])->toBe('Se guardó una tasa ese día, a las 9:12.');
        expect($o['details'])->toBe('BCV: $ 36,50 y € 39,80 · Binance: $ 40,10. Guardadas el 29/10 a las 9:12.');
        expect(array_column($o['actions'], 'label'))->toBe(['Están bien', 'Cambiar']);
        expect(ReminderRules::occurrence('rate', '2026-10-30', '2026-10-29', $facts)['auto_done'])->toBeFalse();
    });

    it('la conciliación: los días que faltan y por qué; sin nada pendiente, se tilda sola', function () {
        $pending = [['date' => '2026-10-26', 'missing_statements' => 1, 'incidents' => 0], ['date' => '2026-10-27', 'missing_statements' => 0, 'incidents' => 3]];
        $o = ReminderRules::occurrence('reconciliation', '2026-10-29', '2026-10-29', ['reconciliation' => $pending]);
        expect($o['details'])->toBe('Faltan 2 días: lunes 26/10 (falta 1 extracto), martes 27/10 (3 pagos por revisar).');
        expect($o['auto_done'])->toBeFalse();
        expect(ReminderRules::occurrence('reconciliation', '2026-10-29', '2026-10-29', ['reconciliation' => []])['auto_done'])->toBeTrue();
        // Otro día no se sabe: se muestra lo general y no se tilda sola
        expect(ReminderRules::occurrence('reconciliation', '2026-10-30', '2026-10-29', ['reconciliation' => []])['auto_done'])->toBeFalse();
    });

    it('por aprobar y el inventario, en palabras', function () {
        expect(ReminderRules::approvalsText(['receipts' => 1, 'to_validate' => 0, 'to_pay' => 2]))->toBe('1 comprobante por revisar y 2 vueltos por pagar.');
        expect(ReminderRules::approvalsText(['receipts' => 3, 'to_validate' => 1, 'to_pay' => 1]))->toBe('3 comprobantes por revisar, 1 vuelto por validar y 1 vuelto por pagar.');
        expect(ReminderRules::approvalsText(['receipts' => 0, 'to_validate' => 0, 'to_pay' => 0]))->toBeNull();
        expect(ReminderRules::inventoryText(['red' => 2, 'orange' => 1]))->toBe('2 productos en rojo y 1 en naranja.');
        expect(ReminderRules::inventoryText(['red' => 0, 'orange' => 1]))->toBe('1 producto en naranja.');
        expect(ReminderRules::inventoryText(['red' => 0, 'orange' => 0]))->toBeNull();
        $o = ReminderRules::occurrence('approvals', '2026-10-29', '2026-10-29', ['approvals' => ['receipts' => 0, 'to_validate' => 0, 'to_pay' => 0]]);
        expect($o['auto_done'])->toBeTrue();
    });
});

describe('Pagos de la semana', function () use ($on, $dates) {
    it('a las vendedoras los lunes y a las agencias los miércoles (o el día que elija el dueño)', function () use ($on, $dates) {
        expect($dates('sellers_pay', $on, '2026-11-01', '2026-11-15'))->toBe(['2026-11-02', '2026-11-09']);
        expect($dates('agencies_pay', $on, '2026-11-01', '2026-11-15'))->toBe(['2026-11-04', '2026-11-11']);
        $tuesday = ReminderRules::normalizeSettings(['sellers_pay' => ['weekday' => 2]]);
        expect($dates('sellers_pay', $tuesday, '2026-11-01', '2026-11-08'))->toBe(['2026-11-03']);
    });

    it('la semana que se paga es la de lunes a domingo anterior', function () {
        expect(array_map(fn ($d) => $d->toDateString(), ReminderRules::lastWeek(CarbonImmutable::parse('2026-11-02'))))->toBe(['2026-10-26', '2026-11-01']);
        expect(array_map(fn ($d) => $d->toDateString(), ReminderRules::lastWeek(CarbonImmutable::parse('2026-11-04'))))->toBe(['2026-10-26', '2026-11-01']);
    });

    it('vendedoras: cada una con lo que ganó (comisiones, upsells y parte de líder) y el total', function () {
        $facts = ['sellers' => ['2026-10-26' => [
            ['id' => 8, 'name' => 'Carla', 'orders' => 15.0, 'upsells' => 2.0, 'leadership' => 3.5, 'total' => 20.5],
            ['id' => 9, 'name' => 'Gigi', 'orders' => 10.0, 'upsells' => 0.0, 'leadership' => 0.0, 'total' => 10.0],
        ]]];
        $o = ReminderRules::occurrence('sellers_pay', '2026-11-02', '2026-11-02', $facts);
        // .250: la semana ya terminó, así que cada una trae «Registrar pago» (nadie tiene su pago registrado)
        $period = 'Del lunes 26/10 al domingo 1/11';
        $carla = ['kind' => 'seller_week', 'user_id' => 8, 'name' => 'Carla', 'start' => '2026-10-26', 'end' => '2026-11-01', 'earned' => 20.5, 'period' => $period];
        expect($o['details'])->toBe('Del lunes 26/10 al domingo 1/11: 2 personas, total $30,50. Pagadas: 0 de 2.');
        expect($o['lines'])->toBe([
            ['label' => 'Carla', 'value' => '$20,50', 'note' => 'comisiones $15,00 · upsells $2,00 · líder $3,50', 'pay' => $carla],
            ['label' => 'Gigi', 'value' => '$10,00', 'note' => 'comisiones $10,00',
                'pay' => ['kind' => 'seller_week', 'user_id' => 9, 'name' => 'Gigi', 'start' => '2026-10-26', 'end' => '2026-11-01', 'earned' => 10.0, 'period' => $period]],
        ]);
        expect($o['actions'])->toBe([['label' => 'Registrar pago', 'team' => $carla]]);
        expect($o['auto_done'])->toBeFalse();
        // El lunes de la semana que viene: la semana todavía no terminó
        $next = ReminderRules::occurrence('sellers_pay', '2026-11-02', '2026-10-29', $facts);
        expect($next['details'])->toEndWith('La semana todavía no termina: es lo de hasta ahora.');
        expect(ReminderRules::occurrence('sellers_pay', '2026-11-02', '2026-11-02', [])['details'])
            ->toBe('Del lunes 26/10 al domingo 1/11: nadie ganó comisiones esa semana.');
        expect(ReminderRules::occurrence('sellers_pay', '2026-11-16', '2026-10-29', [])['details'])
            ->toBe('Del lunes 9/11 al domingo 15/11: lo que gane cada vendedora esa semana (todavía no empieza).');
        // La semana que todavía no termina no trae «Registrar pago» ni se tilda
        expect(array_column($next['lines'], 'pay'))->toBe([])
            ->and($next['actions'])->toBe([])
            ->and($next['auto_done'])->toBeFalse();
    });

    // .250 (dinero-13 = calendario-6): «Registrar pago» por vendedora; se tilda sola cuando todas tienen su pago
    describe('«Registrar pago» a las vendedoras (.250)', function () {
        $week = ['2026-12-07' => [
            ['id' => 8, 'name' => 'Carla', 'orders' => 15.0, 'upsells' => 2.0, 'leadership' => 3.5, 'total' => 20.5],
            ['id' => 9, 'name' => 'Gigi', 'orders' => 10.0, 'upsells' => 0.0, 'leadership' => 0.0, 'total' => 10.0],
        ]];
        $paid = fn (int $id, float $amount, string $currency = 'USD', ?float $usd = null, string $account = 'Caja USD') => [$id => ['id' => $id + 100,
            'amount' => $amount, 'currency' => $currency, 'amount_usd' => $usd ?? $amount, 'paid_at' => '2026-12-14', 'account' => $account]];

        it('una pagada y otra no: la que falta trae «Registrar pago» (también arriba) y la pagada dice cuánto, cuándo y de dónde', function () use ($week, $paid) {
            $o = ReminderRules::occurrence('sellers_pay', '2026-12-14', '2026-12-14', ['sellers' => $week, 'seller_payments' => ['2026-12-07' => $paid(9, 10.0)]]);
            $carla = ['kind' => 'seller_week', 'user_id' => 8, 'name' => 'Carla', 'start' => '2026-12-07', 'end' => '2026-12-13', 'earned' => 20.5,
                'period' => 'Del lunes 7/12 al domingo 13/12'];
            expect($o['lines'][0]['pay'])->toBe($carla)
                ->and($o['lines'][0])->not->toHaveKey('paid')
                ->and($o['lines'][1]['paid'])->toBe(['id' => 109, 'text' => 'Pagado $10,00 el 14/12 desde Caja USD'])
                ->and($o['lines'][1])->not->toHaveKey('pay')
                ->and($o['details'])->toEndWith('Pagadas: 1 de 2.')
                ->and($o['actions'])->toBe([['label' => 'Registrar pago', 'team' => $carla]])
                ->and($o['auto_done'])->toBeFalse();
        });

        it('en bolívares dice los Bs y su equivalente', function () use ($week, $paid) {
            $o = ReminderRules::occurrence('sellers_pay', '2026-12-14', '2026-12-14', ['sellers' => $week,
                'seller_payments' => ['2026-12-07' => $paid(9, 4000.0, 'VES', 10.0, 'Banesco')]]);
            expect($o['lines'][1]['paid']['text'])->toBe('Pagado Bs 4.000,00 (≈ $10,00) el 14/12 desde Banesco');
        });

        it('las dos pagadas: se tilda sola', function () use ($week, $paid) {
            $o = ReminderRules::occurrence('sellers_pay', '2026-12-14', '2026-12-14', ['sellers' => $week,
                'seller_payments' => ['2026-12-07' => $paid(8, 20.5) + $paid(9, 10.0)]]);
            expect($o['auto_done'])->toBeTrue()
                ->and($o['auto_note'])->toBe('Todas las vendedoras de esa semana tienen su pago registrado.')
                ->and($o['actions'])->toBe([])
                ->and($o['details'])->toEndWith('Pagadas: 2 de 2.');
        });

        it('nadie ganó comisiones y la semana terminó: se tilda sola', function () {
            $o = ReminderRules::occurrence('sellers_pay', '2026-12-14', '2026-12-14', []);
            expect($o['auto_done'])->toBeTrue()
                ->and($o['auto_note'])->toBe('Nadie ganó comisiones esa semana.');
        });

        it('el 10/12 la semana del 7 todavía no termina: nadie trae «Registrar pago» y no se tilda', function () use ($week) {
            $o = ReminderRules::occurrence('sellers_pay', '2026-12-14', '2026-12-10', ['sellers' => $week]);
            expect(array_filter(array_column($o['lines'], 'pay')))->toBe([])
                ->and($o['auto_done'])->toBeFalse()
                ->and($o['details'])->toEndWith('La semana todavía no termina: es lo de hasta ahora.');
        });

        it('las dos tareas de pago al equipo se tildan solas («Recordatorios fijos» dice «se tilda solo»)', function () {
            expect(ReminderRules::RULES['sellers_pay']['auto'])->toBeTrue()
                ->and(ReminderRules::RULES['editor_leader_pay']['auto'])->toBeTrue();
        });
    });

    // .250 (dinero-9 y dinero-13): lo que no dice de qué cuenta salió, para que el dueño lo vea en «Tu día»
    describe('«Caja: … sin cuenta» (.250)', function () {
        $facts = ['cash_without_account' => [
            'changes' => [
                ['order_id' => 1, 'order' => '#P9001', 'amount_usd' => 5.0, 'method' => 'Dólares efectivo', 'delivered_on' => '2026-11-20', 'paid' => true],
                ['order_id' => 2, 'order' => '#P9002', 'amount_usd' => 3.0, 'method' => 'sin decir por dónde', 'delivered_on' => '2026-12-02', 'paid' => false],
            ],
            'changes_count' => 2,
            'payouts' => [['id' => 7, 'rider' => 'Pedro', 'center' => 'Centro', 'amount_usd' => 12.0, 'method_label' => 'Efectivo en dólares', 'pay_date' => '2026-12-10']],
            'payouts_count' => 1,
        ]];

        it('cada vuelto y cada pago en una línea, con «Ir a Caja»; nunca se tilda: se va cuando no queda ninguno', function () use ($facts) {
            $o = ReminderRules::occurrence('cash_without_account', '2026-12-14', '2026-12-14', $facts);
            expect($o['title'])->toBe('Caja: 2 vueltos sin cuenta · 1 pago a repartidores sin cuenta')
                ->and($o['details'])->toBe('No salen de la caja hasta que digas de qué cuenta salió el dinero.')
                ->and($o['lines'])->toBe([
                    ['label' => '#P9001 · vuelto', 'value' => '$5,00', 'note' => 'Dólares efectivo · entregado el 20/11 · ya pagado'],
                    ['label' => '#P9002 · vuelto', 'value' => '$3,00', 'note' => 'sin decir por dónde · entregado el 2/12 · todavía por pagar'],
                    ['label' => 'Pago a Pedro', 'value' => '$12,00', 'note' => 'Efectivo en dólares · el 10/12 (Centro)'],
                ])
                ->and($o['actions'])->toBe([['label' => 'Ir a Caja', 'link' => '/finanzas?tab=cash']])
                ->and($o['auto_done'])->toBeFalse()
                ->and($o['hidden'] ?? false)->toBeFalse();
        });

        it('con uno solo, en singular', function () use ($facts) {
            $one = ['cash_without_account' => ['changes' => [$facts['cash_without_account']['changes'][0]], 'changes_count' => 1, 'payouts' => [], 'payouts_count' => 0]];
            expect(ReminderRules::occurrence('cash_without_account', '2026-12-14', '2026-12-14', $one)['title'])->toBe('Caja: 1 vuelto sin cuenta');
        });

        // Plan «.237», bloque 5: el efectivo que entregó la caja del centro y todavía no dice a qué cuenta entró (received_by: quien
        // marcó «Me lo entregaron», que puede ser el Master)
        $center = [
            ['id' => 4, 'center' => 'Centro Caracas', 'usd' => 50.0, 'ves' => 2000.0, 'usd_missing' => true, 'ves_missing' => true, 'method' => 'efectivo', 'delivered_on' => '2026-12-12',
                'received_by' => 'Ana Pérez', 'note' => 'Lo guardo en la oficina'],
            ['id' => 5, 'center' => null, 'usd' => 20.0, 'ves' => 800.0, 'usd_missing' => false, 'ves_missing' => true, 'method' => null, 'delivered_on' => '2026-12-13',
                'received_by' => null, 'note' => null],
            ['id' => 6, 'center' => 'Centro Caracas', 'usd' => 0.0, 'ves' => 1500.5, 'usd_missing' => false, 'ves_missing' => true, 'method' => 'depósito', 'delivered_on' => '2026-12-13',
                'received_by' => 'Dueño', 'note' => null],
        ];

        it('las entregas de la caja del centro sin cuenta: cada una en una línea, después de los vueltos y los pagos', function () use ($facts, $center) {
            $all = ['cash_without_account' => $facts['cash_without_account'] + ['center' => $center, 'center_count' => 3]];
            $o = ReminderRules::occurrence('cash_without_account', '2026-12-14', '2026-12-14', $all);
            expect($o['title'])->toBe('Caja: 2 vueltos sin cuenta · 1 pago a repartidores sin cuenta · 3 entregas del centro sin cuenta')
                ->and($o['details'])->toBe('Los vueltos y los pagos no salen de la caja hasta que digas de qué cuenta salió el dinero, y las entregas del centro no entran hasta que digas a qué cuenta entraron.')
                ->and(array_slice($o['lines'], 3))->toBe([
                    ['label' => 'Entrega de Centro Caracas', 'value' => '$50,00 y Bs 2.000,00', 'note' => 'efectivo · el 12/12 · lo recibió Ana Pérez'],
                    ['label' => 'Entrega del centro', 'value' => '$20,00 y Bs 800,00', 'note' => 'el 13/12 · falta la cuenta de los bolívares'],
                    ['label' => 'Entrega de Centro Caracas', 'value' => 'Bs 1.500,50', 'note' => 'depósito · el 13/12 · lo recibió Dueño'],
                ])
                ->and($o['actions'])->toBe([['label' => 'Ir a Caja', 'link' => '/finanzas?tab=cash']])
                ->and($o['auto_done'])->toBeFalse();
        });

        it('solo con entregas del centro, en singular y diciendo que no entran', function () use ($center) {
            $one = ['cash_without_account' => ['changes' => [], 'changes_count' => 0, 'payouts' => [], 'payouts_count' => 0, 'center' => [$center[0]], 'center_count' => 1]];
            $o = ReminderRules::occurrence('cash_without_account', '2026-12-14', '2026-12-14', $one);
            expect($o['title'])->toBe('Caja: 1 entrega del centro sin cuenta')
                ->and($o['details'])->toBe('No entran a la caja hasta que digas a qué cuenta entró el dinero.')
                ->and($o['hidden'] ?? false)->toBeFalse();
        });

        it('sin nada, u otro día que no es hoy, no sale', function () use ($facts) {
            $empty = ['cash_without_account' => ['changes' => [], 'changes_count' => 0, 'payouts' => [], 'payouts_count' => 0, 'center' => [], 'center_count' => 0]];
            expect(ReminderRules::occurrence('cash_without_account', '2026-12-14', '2026-12-14', $empty)['hidden'] ?? false)->toBeTrue()
                ->and(ReminderRules::occurrence('cash_without_account', '2026-12-15', '2026-12-14', $facts)['hidden'] ?? false)->toBeTrue()
                ->and(ReminderRules::occurrence('cash_without_account', '2026-12-14', '2026-12-14', [])['hidden'] ?? false)->toBeTrue();
        });
    });

    it('agencias: el cierre de cada una y se tilda solo cuando todas quedan pagadas', function () {
        $closure = fn (string $agency, string $label, ?float $amount, bool $paid) => ['agency' => $agency, 'status' => '', 'status_label' => $label, 'amount' => $amount, 'paid' => $paid];
        $facts = ['closures' => ['2026-10-26' => [$closure('Centro', 'Pagado', 120.0, true), $closure('Este', 'Listo para pago', 80.5, false), $closure('Norte', 'Pendiente de archivo', null, false)]]];
        $o = ReminderRules::occurrence('agencies_pay', '2026-11-04', '2026-11-04', $facts);
        expect($o['details'])->toBe('Del lunes 26/10 al domingo 1/11: 3 agencias: 1 pagada y 2 por pagar ($80,50).');
        expect($o['lines'][2])->toBe(['label' => 'Norte', 'value' => '—', 'note' => 'Pendiente de archivo']);
        expect($o['auto_done'])->toBeFalse();
        // .135: sin archivo, lo que calcula el sistema por sus carreras, dicho así, y entra en el total
        $facts['closures']['2026-10-26'][2] = ['amount' => 45.0, 'estimated' => true] + $facts['closures']['2026-10-26'][2];
        $o = ReminderRules::occurrence('agencies_pay', '2026-11-04', '2026-11-04', $facts);
        expect($o['details'])->toBe('Del lunes 26/10 al domingo 1/11: 3 agencias: 1 pagada y 2 por pagar ($125,50).');
        expect($o['lines'][2])->toBe(['label' => 'Norte', 'value' => '$45,00', 'note' => 'Pendiente de archivo · calculado por el sistema']);
        $allPaid = ['closures' => ['2026-10-26' => [$closure('Centro', 'Pagado', 120.0, true)]]];
        $done = ReminderRules::occurrence('agencies_pay', '2026-11-04', '2026-11-05', $allPaid);
        expect($done['auto_done'])->toBeTrue();
        expect($done['auto_note'])->toBe('Todas las agencias de esa semana están pagadas.');
        // Sin cierres: si el miércoles ya llegó, no hay nada que pagar; si todavía no llega, no se da por hecho
        expect(ReminderRules::occurrence('agencies_pay', '2026-11-04', '2026-11-04', [])['auto_note'])->toBe('No hubo cierres de agencias esa semana.');
        $future = ReminderRules::occurrence('agencies_pay', '2026-11-04', '2026-10-29', []);
        expect($future['auto_done'])->toBeFalse();
        expect($future['details'])->toBe('Del lunes 26/10 al domingo 1/11: los cierres de esa semana todavía no llegan.');
    });
});

describe('Ajustes', function () {
    it('por defecto todos encendidos y la revisión semanal el jueves', function () {
        $s = ReminderRules::normalizeSettings(null);
        expect(array_keys($s))->toBe(array_keys(ReminderRules::RULES));
        expect(array_unique(array_column($s, 'on')))->toBe([true]);
        expect($s['review_week']['weekday'])->toBe(4);
        expect($s['sellers_pay']['weekday'])->toBe(1);
        expect($s['agencies_pay']['weekday'])->toBe(3);
        expect(ReminderRules::normalizeSettings(['review_week' => ['weekday' => 7], 'inventory' => ['on' => false]]))
            ->toMatchArray(['review_week' => ['on' => true, 'weekday' => 4], 'inventory' => ['on' => false]]);
    });

    it('avisa si el día no es de lunes a sábado o el recordatorio no existe', function () {
        expect(ReminderRules::settingsProblems(['review_week' => ['weekday' => 7]]))->toBe(['rules.review_week.weekday' => 'Elige un día de lunes a sábado.']);
        expect(ReminderRules::settingsProblems(['otro' => ['on' => false]]))->toBe(['rules.otro' => 'Ese recordatorio no existe.']);
        expect(ReminderRules::settingsProblems(['rate' => ['on' => false], 'review_week' => ['weekday' => 5]]))->toBe([]);
    });
});

// .234 (dueño, 14/12/2026): «Comprobantes y vueltos por aprobar» cuenta aparte lo que frena y lo que solo avisa
// (dinero-16), y dos avisos nuevos que solo salen si algo anda mal: «La IA falló N veces hoy» (dinero-3, nunca se tilda solo)
// y «El lector de comprobantes no está corriendo» (dinero-2, se va solo).
describe('.234: los comprobantes en «Tu día»', function () {
    it('lo que frena y lo que solo avisa, por separado (en «observe», lo que frenaría); las cuentas viejas siguen igual', function () {
        $c = ['receipts' => 5, 'receipts_blocking' => 2, 'receipts_notice' => 3, 'to_validate' => 1, 'to_pay' => 0, 'mode' => 'enforce'];
        expect(ReminderRules::approvalsText($c))->toBe('2 comprobantes frenan una entrega, 3 comprobantes solo avisan y 1 vuelto por validar.')
            ->and(ReminderRules::approvalsText(['receipts_blocking' => 1, 'receipts_notice' => 1, 'mode' => 'enforce']))->toBe('1 comprobante frena una entrega y 1 comprobante solo avisa.')
            ->and(ReminderRules::approvalsText(['mode' => 'observe'] + $c))->toStartWith('2 comprobantes frenarían una entrega (hoy la revisión solo avisa)')
            ->and(ReminderRules::approvalsText(['receipts' => 3, 'to_validate' => 1, 'to_pay' => 1]))->toBe('3 comprobantes por revisar, 1 vuelto por validar y 1 vuelto por pagar.')
            ->and(ReminderRules::approvalsText(['receipts_blocking' => 0, 'receipts_notice' => 0, 'rate_holds' => 2, 'mode' => 'off']))
            ->toBe('2 pagos del formulario con la tasa rara esperan tu aprobación.');
    });

    it('«La IA falló N veces hoy»: cada parte, lo último y «Revisar otra vez todos» si hay «Sin revisar»; nunca se tilda solo', function () {
        $facts = ['ai_failures' => ['total' => 7, 'by_area' => ['comprobantes' => 5, 'análisis de campañas' => 1, 'reportes' => 1], 'last_at' => '10:42',
            'last_message' => 'OpenAI respondió 429: Rate limit', 'receipts_unreviewed' => 3], 'approvals' => ['receipts_retryable' => 3]];
        $o = ReminderRules::occurrence('ai_failures', '2026-12-15', '2026-12-15', $facts);
        expect($o['title'])->toBe('La IA falló 7 veces hoy')
            ->and($o['lines'])->toHaveCount(4)
            ->and($o['lines'][0])->toBe(['label' => 'Comprobantes', 'value' => '5 veces', 'note' => '3 quedaron «Sin revisar»'])
            ->and($o['lines'][1]['label'])->toBe('Análisis de campañas')
            ->and($o['lines'][3])->toBe(['label' => 'Lo último', 'value' => '10:42', 'note' => 'OpenAI respondió 429: Rate limit'])
            ->and($o['actions'])->toBe([['label' => 'Revisar otra vez todos', 'retry' => 'receipts'], ['label' => 'Ir a Por aprobar', 'link' => '/por-aprobar']])
            ->and($o['auto_done'])->toBeFalse();

        $one = ['ai_failures' => ['total' => 1] + $facts['ai_failures'], 'approvals' => ['receipts_retryable' => 0]];
        $o = ReminderRules::occurrence('ai_failures', '2026-12-15', '2026-12-15', $one);
        expect($o['title'])->toBe('La IA falló 1 vez hoy')
            ->and(array_column($o['actions'], 'label'))->toBe(['Ir a Por aprobar']);
        expect(ReminderRules::occurrence('ai_failures', '2026-12-15', '2026-12-15', ['ai_failures' => ['total' => 0]])['hidden'] ?? false)->toBeTrue()
            ->and(ReminderRules::occurrence('ai_failures', '2026-12-16', '2026-12-15', $facts)['hidden'] ?? false)->toBeTrue();
    });

    it('«El lector de comprobantes no está corriendo»: cada pedido y desde qué hora; sin atascados, no sale', function () {
        $o = ReminderRules::occurrence('receipts_reader', '2026-12-15', '2026-12-15', ['receipts_reader' => [['order' => '#1001', 'since' => '10:05'], ['order' => '#1002', 'since' => '10:20']]]);
        expect($o['title'])->toBe('El lector de comprobantes no está corriendo')
            ->and($o['details'])->toBe('2 comprobantes llevan más de 10 minutos en «Revisando».')
            ->and($o['lines'])->toHaveCount(2)
            ->and($o['lines'][0]['note'])->toBe('desde las 10:05');
        expect(ReminderRules::occurrence('receipts_reader', '2026-12-15', '2026-12-15', ['receipts_reader' => []])['hidden'] ?? false)->toBeTrue();
    });

    it('«La IA falló» nunca dice «se tilda solo»; «El lector…» sí', function () {
        expect(ReminderRules::RULES['ai_failures']['auto'])->toBeFalse()
            ->and(ReminderRules::RULES['receipts_reader']['auto'])->toBeTrue();
    });

    // Revisión de la .234 (15/12/2026)
    it('con la revisión apagada no dice «solo avisa»; «Por qué importa» habla de «Frena la entrega», no de «enforce»', function () {
        expect(ReminderRules::approvalsText(['receipts_blocking' => 2, 'receipts_notice' => 0, 'mode' => 'off']))
            ->toBe('2 comprobantes frenarían una entrega (hoy la revisión está apagada).')
            ->and(ReminderRules::approvalsText(['receipts_blocking' => 1, 'receipts_notice' => 0, 'mode' => 'observe']))
            ->toBe('1 comprobante frenaría una entrega (hoy la revisión solo avisa).');
        foreach (['ai_failures', 'receipts_reader'] as $key) {
            expect(ReminderRules::RULES[$key]['help'])->not->toContain('enforce')->toContain('«Frena la entrega»');
        }
    });

    it('los pedidos con la tasa rara salen con su número (en «Pedidos del formulario» solo están los últimos 30)', function () {
        $facts = ['approvals' => ['receipts_blocking' => 0, 'receipts_notice' => 0, 'rate_holds' => 2, 'rate_hold_orders' => ['#1001', '#1002'], 'mode' => 'enforce']];
        $o = ReminderRules::occurrence('approvals', '2026-12-15', '2026-12-15', $facts);
        expect(array_column($o['lines'], 'label'))->toBe(['#1001', '#1002'])
            ->and($o['lines'][0]['note'])->toBe('pagó con la tasa rara: no se entrega hasta que apruebes el pago')
            ->and(array_column($o['actions'], 'link'))->toBe(['/por-aprobar', '/formulario-tienda']);
        expect(ReminderRules::occurrence('approvals', '2026-12-15', '2026-12-15', ['approvals' => ['receipts' => 1]])['lines'])->toBe([]);
    });
});

// .244 (dinero-17, dueño 14/12/2026): mientras alguna orden abierta siga con una cuenta de pago móvil desactivada, el Admin
// lo ve en «Tu día» (también si la desactivó el Gerente), con cada cuenta y cuántas tiene. Se va sola cuando no queda ninguna.
describe('Órdenes con una cuenta desactivada (.244)', function () {
    it('dice cuántas órdenes, cada cuenta y adónde ir', function () {
        $facts = ['payment_accounts_off' => [['id' => 1, 'name' => 'Banesco Juan', 'open' => 3], ['id' => 2, 'name' => 'Mercantil', 'open' => 1]]];
        $o = ReminderRules::occurrence('payment_accounts_off', '2026-12-14', '2026-12-14', $facts);
        expect($o['title'])->toBe('4 órdenes siguen con una cuenta desactivada')
            ->and($o['details'])->toBe('La agencia les dice «pide la cuenta a la vendedora» hasta que las pases a otra cuenta.')
            ->and($o['lines'])->toBe([['label' => 'Banesco Juan', 'value' => '3 órdenes', 'note' => null], ['label' => 'Mercantil', 'value' => '1 orden', 'note' => null]])
            ->and($o['actions'])->toBe([['label' => 'Ir a Cuentas de la empresa', 'link' => '/admin/tasa-y-pagos?seccion=cuentas']])
            ->and($o['hidden'] ?? false)->toBeFalse();
    });

    it('con una sola orden, en singular', function () {
        $o = ReminderRules::occurrence('payment_accounts_off', '2026-12-14', '2026-12-14', ['payment_accounts_off' => [['id' => 1, 'name' => 'A', 'open' => 1]]]);
        expect($o['title'])->toBe('1 orden sigue con una cuenta desactivada');
    });

    it('sin ninguna, u otro día, no sale', function () {
        expect(ReminderRules::occurrence('payment_accounts_off', '2026-12-14', '2026-12-14', ['payment_accounts_off' => []])['hidden'] ?? false)->toBeTrue()
            ->and(ReminderRules::occurrence('payment_accounts_off', '2026-12-14', '2026-12-14', [])['hidden'] ?? false)->toBeTrue()
            ->and(ReminderRules::occurrence('payment_accounts_off', '2026-12-13', '2026-12-14',
                ['payment_accounts_off' => [['id' => 1, 'name' => 'A', 'open' => 1]]])['hidden'] ?? false)->toBeTrue();
    });

    it('va en la rutina diaria y se tilda sola', function () {
        expect(ReminderRules::RULES['payment_accounts_off'])->toMatchArray(['type' => 'task', 'group' => 'daily', 'repeat' => 'daily',
            'accumulates' => false, 'auto' => true, 'link' => '/admin/tasa-y-pagos?seccion=cuentas']);
    });
});
