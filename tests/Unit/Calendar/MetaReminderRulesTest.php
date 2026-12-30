<?php

use App\Services\Calendar\Rules\MetaReminderRules;
use App\Services\Calendar\Rules\ReminderRules;
use App\Services\Calendar\Rules\Schedule;
use Carbon\CarbonImmutable;

// .67 (dueño, 2026-11-01): "que en el calendario se vea todo lo que tengo que revisar en sus respectivos tiempos, por
// ejemplo, revisar lo que tenga que ver con el flujo correcto de trabajo del editor de contenido".
// Noviembre de 2026: lunes 2, sábado 7. Hoy, en estas pruebas: lunes 2/11 a las 10:00.

$on = ReminderRules::normalizeSettings(null);
$dates = fn (string $key, array $settings, string $from, string $to) => array_column(
    Schedule::dates(ReminderRules::pattern($key, $settings), CarbonImmutable::parse($from), CarbonImmutable::parse($to)), 'date');

// Un encargo abierto, como lo lee MetaReminderFacts
$open = fn (array $o) => $o + ['code' => 'B0100', 'product' => 'Comprimax', 'landing' => false, 'status' => 'approved', 'editor_id' => null, 'editor' => null,
    'due_date' => null, 'approved_at' => null, 'status_at' => null, 'last_review' => null, 'last_reviewed_at' => null, 'pending_by' => null,
    'pending_editor' => null, 'pending_at' => null];
$leaders = [7 => 'Leo Líder'];
$work = fn (array $w) => $w + ['now' => '2026-11-02 10:00:00', 'proposed' => ['videos' => [], 'landings' => []], 'testing' => [], 'no_profile' => [],
    'open' => [], 'leaders' => [7 => 'Leo Líder'], 'landing_editor' => false, 'bank' => []];
$occ = fn (string $key, array $facts, string $due = '2026-11-02') => ReminderRules::occurrence($key, $due, '2026-11-02', $facts);

describe('Cuándo tocan', function () use ($on, $dates) {
    it('lo de Meta Ads va de lunes a sábado, en su propio bloque (con el análisis de campañas)', function () use ($on, $dates) {
        expect($dates('meta_flow', $on, '2026-11-01', '2026-11-08'))
            ->toBe(['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06', '2026-11-07']);
        foreach (['meta_analysis', 'meta_queue', 'meta_deliveries', 'meta_flow', 'meta_bank'] as $key) {
            expect(ReminderRules::RULES[$key]['group'])->toBe('meta')->and(ReminderRules::RULES[$key]['accumulates'])->toBeFalse();
        }
    });

    it('el trabajo de los editores, los lunes; lo que aprendimos, los sábados (los dos se pueden mover)', function () use ($on, $dates) {
        // 24/12/2026: van dentro de «Revisar la semana pasada» y salen su día (el jueves)…
        expect($dates('editors_week', $on, '2026-11-01', '2026-11-14'))->toBe(['2026-11-05', '2026-11-12'])
            ->and($dates('learnings_week', $on, '2026-11-01', '2026-11-14'))->toBe(['2026-11-05', '2026-11-12']);
        // …y sacados aparte, o con esa revisión apagada, el suyo
        $apart = ReminderRules::normalizeSettings(['editors_week' => ['apart' => true], 'learnings_week' => ['apart' => true]]);
        expect($dates('editors_week', $apart, '2026-11-01', '2026-11-14'))->toBe(['2026-11-02', '2026-11-09'])
            ->and($dates('learnings_week', $apart, '2026-11-01', '2026-11-14'))->toBe(['2026-11-07', '2026-11-14'])
            ->and($dates('editors_week', ReminderRules::normalizeSettings(['review_week' => ['on' => false]]), '2026-11-01', '2026-11-07'))->toBe(['2026-11-02']);
        $moved = ReminderRules::normalizeSettings(['editors_week' => ['weekday' => 2, 'apart' => true]]);
        expect($moved['editors_week'])->toBe(['on' => true, 'apart' => true, 'weekday' => 2])
            ->and($dates('editors_week', $moved, '2026-11-01', '2026-11-07'))->toBe(['2026-11-03']);
    });
});

describe('Las entregas que esperan por el dueño', function () use ($open, $leaders, $work, $occ) {
    it('las del líder, las de los editores si no hay otro líder, las de landings y las landings para publicar', function () use ($open, $leaders) {
        $list = [
            $open(['code' => 'B0101', 'status' => 'review', 'pending_by' => 7, 'pending_editor' => 'Leo Líder', 'pending_at' => '2026-11-01 09:00:00']),
            $open(['code' => 'B0102', 'status' => 'review', 'pending_by' => 8, 'pending_editor' => 'Eva Editora', 'pending_at' => '2026-10-31 09:00:00']),
            $open(['code' => 'L0100', 'landing' => true, 'status' => 'review', 'pending_by' => 9, 'pending_editor' => 'Lia', 'pending_at' => '2026-11-02 08:00:00']),
            $open(['code' => 'L0101', 'landing' => true, 'status' => 'ready', 'status_at' => '2026-10-30 12:00:00']),
        ];
        expect(array_column(MetaReminderRules::toReview($list, $leaders), 'code'))->toBe(['B0101', 'L0100', 'L0101']);
        // Sin líder, también la del editor
        expect(array_column(MetaReminderRules::toReview($list, []), 'code'))->toBe(['B0102', 'B0101', 'L0100', 'L0101']);
        // Con dos líderes, uno revisa al otro
        expect(array_column(MetaReminderRules::toReview($list, $leaders + [6 => 'Otro Líder']), 'code'))->toBe(['L0100', 'L0101']);
    });

    it('lo dice con el código, quién entregó y cuándo; sin nada, se tilda solo', function () use ($open, $work, $occ) {
        $o = $occ('meta_deliveries', ['meta_work' => $work(['open' => [
            $open(['code' => 'B0101', 'status' => 'review', 'pending_by' => 7, 'pending_editor' => 'Leo Líder', 'pending_at' => '2026-11-01 09:30:00']),
            $open(['code' => 'L0101', 'landing' => true, 'status' => 'ready', 'status_at' => '2026-10-30 12:00:00']),
        ]])]);
        expect($o['details'])->toBe('1 entrega de video por revisar, y 1 landing para publicar.')
            ->and($o['lines'][0])->toBe(['label' => 'B0101 · Comprimax', 'value' => 'Por revisar', 'note' => 'de Leo Líder (el líder: no puede aprobarse solo), entregó el domingo 1/11 a las 9:30'])
            ->and($o['lines'][1]['note'])->toBe('aprobada el viernes 30/10 a las 12:00: publícala en Shopify y toca "Publicada"')
            ->and($o['auto_done'])->toBeFalse();
        $none = $occ('meta_deliveries', ['meta_work' => $work([])]);
        expect($none['auto_done'])->toBeTrue()->and($none['details'])->toBe('No hay entregas esperando por ti.');
    });

    it('.108: las horas van en la del dueño ("Tu hora"), con su día', function () use ($open, $work, $occ) {
        $facts = ['zone' => 'Europe/Lisbon', 'business_zone' => 'America/Caracas', 'meta_work' => $work(['open' => [
            $open(['code' => 'B0101', 'status' => 'review', 'pending_by' => 7, 'pending_editor' => 'Leo Líder', 'pending_at' => '2026-11-01 09:30:00']),
            $open(['code' => 'L0101', 'landing' => true, 'status' => 'ready', 'status_at' => '2026-10-30 22:15:00']),
        ]])];
        $o = $occ('meta_deliveries', $facts);
        expect($o['lines'][0]['note'])->toEndWith('entregó el domingo 1/11 a las 13:30')
            ->and($o['lines'][1]['note'])->toStartWith('aprobada el sábado 31/10 a las 2:15');
        // sin zona, como vienen
        expect($occ('meta_deliveries', ['meta_work' => $facts['meta_work']])['lines'][0]['note'])->toEndWith('a las 9:30');
    });
});

describe('Que los editores vayan al día', function () use ($open, $leaders, $work, $occ) {
    $list = fn () => [
        $open(['code' => 'B0101', 'status' => 'production', 'editor_id' => 8, 'editor' => 'Eva Editora', 'due_date' => '2026-10-31']),
        $open(['code' => 'B0102', 'status' => 'approved', 'approved_at' => '2026-10-31 15:00:00']),
        $open(['code' => 'B0103', 'status' => 'approved', 'approved_at' => '2026-11-02 08:00:00']),               // hoy: todavía no
        $open(['code' => 'B0104', 'status' => 'review', 'editor_id' => 8, 'editor' => 'Eva Editora', 'pending_by' => 8, 'pending_editor' => 'Eva Editora', 'pending_at' => '2026-10-31 18:00:00']),
        $open(['code' => 'B0105', 'status' => 'review', 'pending_by' => 8, 'pending_at' => '2026-11-02 07:00:00']), // entregó hoy: todavía no
        $open(['code' => 'B0106', 'status' => 'production', 'editor_id' => 8, 'editor' => 'Eva Editora', 'last_review' => 'returned', 'last_reviewed_at' => '2026-10-30 11:00:00']),
        $open(['code' => 'B0107', 'status' => 'production', 'editor_id' => 8, 'last_review' => 'returned', 'last_reviewed_at' => '2026-11-01 11:00:00']), // hace 1 día: todavía no
        $open(['code' => 'L0100', 'landing' => true, 'status' => 'approved', 'approved_at' => '2026-10-29 10:00:00']),
    ];

    it('avisa lo atrasado, lo que lleva más de 1 día sin editor o esperando al líder y lo devuelto hace 2 días', function () use ($list, $leaders, $open) {
        $stuck = MetaReminderRules::stuck($list(), $leaders, false, '2026-11-02 10:00:00');
        expect(array_map(fn ($r) => $r['code'] . ' ' . $r['kind'], $stuck))->toBe(['B0101 late', 'B0102 unassigned', 'B0104 waiting', 'B0106 returned']);
        // La landing sin editor solo avisa si hay un editor de landings (si no, la hace el dueño)
        expect(array_column(MetaReminderRules::stuck($list(), $leaders, true, '2026-11-02 10:00:00'), 'code'))->toContain('L0100');
        // Lo atrasado gana: un devuelto que además pasó su fecha sale una vez, como atrasado
        $both = MetaReminderRules::stuck([$open(['code' => 'B0108', 'status' => 'production', 'due_date' => '2026-11-01', 'last_review' => 'returned', 'last_reviewed_at' => '2026-10-29 10:00:00'])], $leaders, false, '2026-11-02 10:00:00');
        expect(array_column($both, 'kind'))->toBe(['late']);
    });

    it('la frase dice cuántos y de qué, y cada encargo con quién y desde cuándo', function () use ($list, $work, $occ) {
        $o = $occ('meta_flow', ['meta_work' => $work(['open' => $list()])]);
        expect($o['details'])->toBe('4 encargos para mirar: 1 atrasado, 1 sin editor, 1 esperando al líder y 1 devuelto sin volver a entregarse.')
            ->and(array_column($o['lines'], 'note'))->toBe([
                'Eva Editora: se tenía que entregar el sábado 31/10',
                'aprobado el sábado 31/10: el líder todavía no se lo asigna a nadie',
                'Eva Editora entregó el sábado 31/10; lo revisa Leo Líder',
                'se le devolvió a Eva Editora el viernes 30/10 y todavía no lo vuelve a entregar',
            ]);
        $fine = $occ('meta_flow', ['meta_work' => $work([])]);
        expect($fine['auto_done'])->toBeTrue()->and($fine['details'])->toBe('Todo va al día: nada atrasado, nada sin editor y nada esperando.');
    });
});

describe('Los encargos por aprobar y la banca', function () use ($work, $occ) {
    it('lo propuesto y los testeos por decidir', function () use ($work, $occ) {
        $o = $occ('meta_queue', ['meta_work' => $work([
            'proposed' => ['videos' => ['Comprimax' => 2, 'FlexiStep' => 1], 'landings' => ['Comprimax' => 1]],
            'testing' => [['product' => 'Cervimax', 'round' => 1, 'can_next' => true, 'no_angles' => false]],
        ])]);
        expect($o['details'])->toBe('3 encargos de video y 1 de landing por aprobar. 1 testeo por decidir.')
            ->and(array_column($o['lines'], 'value', 'label'))->toBe(['Comprimax' => '1 encargo', 'FlexiStep' => '1 encargo', 'Cervimax' => 'Decidir'])
            ->and($o['lines'][3]['note'])->toBe('la ronda 1 del testeo terminó sin ganador: prueba los siguientes ángulos o revisa la oferta o la landing')
            ->and($o['auto_done'])->toBeFalse()
            ->and(array_column($o['actions'], 'link'))->toBe(['/meta-ads/cola', '/meta-ads/landings?tab=encargos']);
        $none = $occ('meta_queue', ['meta_work' => $work([])]);
        expect($none['auto_done'])->toBeTrue()->and($none['details'])->toBe('No hay encargos por aprobar ni testeos por decidir.');
    });

    it('la ficha obligatoria (dueño, 15/12/2026): los productos sin ficha ya no van aquí (tienen su tarea, «Completa la ficha de …»), y no frenan que se tilde', function () use ($work, $occ) {
        // lo que leía antes (no_profile) ya no se mira: no repite la tarea de la ficha
        $o = $occ('meta_queue', ['meta_work' => $work(['no_profile' => ['Solo Brillo']])]);
        expect(array_column($o['lines'], 'label'))->not->toContain('Solo Brillo')
            ->and($o['details'])->toBe('No hay encargos por aprobar ni testeos por decidir.')
            ->and($o['auto_done'])->toBeTrue()
            ->and(ReminderRules::RULES['meta_queue']['help'])->not->toContain('le falta la ficha');
    });

    it('.79: los productos nuevos sin CPA de referencia, con dónde ponerlo', function () use ($work, $occ) {
        $o = $occ('meta_queue', ['meta_work' => $work(['no_reference' => [['product' => 'Termafit', 'no_cost' => false], ['product' => 'Nuevo', 'no_cost' => true]]])]);
        expect($o['details'])->toBe('2 productos sin CPA de referencia: el análisis no los puede juzgar.')
            ->and(array_column($o['lines'], 'value', 'label'))->toBe(['Termafit' => 'Sin CPA', 'Nuevo' => 'Sin CPA'])
            ->and($o['lines'][0]['note'])->toBe('escribe "CPA $X | BE $Y" en el nombre de su campaña o ponlo en Meta Ads › Productos y objetivos')
            ->and($o['lines'][1]['note'])->toContain('registra la compra de inventario')
            ->and($o['auto_done'])->toBeFalse()
            ->and(array_column($o['actions'], 'link'))->toBe(['/meta-ads/cola', '/admin/meta-ads?tab=targets']);
    });

    it('otro día dice lo general (lo de ahora solo sirve para hoy)', function () use ($work) {
        $o = ReminderRules::occurrence('meta_queue', '2026-11-03', '2026-11-02', ['meta_work' => $work(['no_profile' => ['Solo Brillo']])]);
        expect($o['details'])->toStartWith('Después de las 12:30 a. m. la IA propone')->and($o['lines'])->toBe([])->and($o['auto_done'])->toBeFalse();
    });

    it('la banca: primero lo del testeo, después lo que más espera', function () use ($work, $occ) {
        $o = $occ('meta_bank', ['meta_work' => $work(['bank' => [
            ['code' => 'B0100', 'product' => 'Comprimax', 'since' => '2026-10-28', 'round' => null],
            ['code' => 'B0102', 'product' => 'Cervimax', 'since' => '2026-11-02', 'round' => 1],
        ]])]);
        expect(array_column($o['lines'], 'label'))->toBe(['B0102 · Cervimax', 'B0100 · Comprimax'])
            ->and(array_column($o['lines'], 'value'))->toBe(['Testeo · ronda 1', 'En banca'])
            ->and(array_column($o['lines'], 'note'))->toBe(['desde el lunes 2/11 (hoy)', 'desde el miércoles 28/10 (5 días)'])
            ->and($o['details'])->toStartWith('2 batches listos para lanzar (1 del testeo). El que más espera, desde el miércoles 28/10.');
        expect($occ('meta_bank', ['meta_work' => $work([])])['auto_done'])->toBeTrue();
    });
});

describe('.116: el ángulo que propone la IA', function () use ($work, $occ) {
    $p = ['id' => 4, 'product' => 'FlexiStep', 'name' => 'Dolor en la oficina', 'about' => 'Le habla al que pasa sentado.', 'why' => 'No se ha probado.'];

    it('sin nada por decidir no sale (ni otro día)', function () use ($work, $occ, $p) {
        expect($occ('meta_angles', ['meta_work' => $work([])])['hidden'])->toBeTrue()
            ->and($occ('meta_angles', ['meta_work' => $work(['angle_proposals' => [$p]])], '2026-11-03')['hidden'])->toBeTrue();
    });

    it('con una propuesta: qué propone, por qué y el botón para decidir', function () use ($work, $occ, $p) {
        $o = $occ('meta_angles', ['meta_work' => $work(['angle_proposals' => [$p]])]);
        expect($o['title'])->toBe('Decide el ángulo nuevo de FlexiStep')
            ->and($o['details'])->toBe('La IA propone: Dolor en la oficina. Le habla al que pasa sentado. Por qué: No se ha probado.')
            ->and($o['actions'])->toBe([['label' => 'Decidir', 'angle' => 4]])
            ->and($o['hidden'] ?? false)->toBeFalse()->and($o['auto_done'])->toBeFalse();
    });

    it('si la IA no pudo, igual pide decidir', function () use ($work, $occ, $p) {
        $o = $occ('meta_angles', ['meta_work' => $work(['angle_proposals' => [['name' => null, 'about' => null, 'why' => null] + $p]])]);
        expect($o['details'])->toContain('la IA no pudo proponer uno hoy');
    });

    it('con varias: un botón por producto', function () use ($work, $occ, $p) {
        $o = $occ('meta_angles', ['meta_work' => $work(['angle_proposals' => [$p, ['id' => 5, 'product' => 'Comprimax'] + $p]])]);
        expect($o['title'])->toBe('Decide los ángulos nuevos de 2 productos')
            ->and(array_column($o['actions'], 'label'))->toBe(['Decidir FlexiStep', 'Decidir Comprimax'])->and($o['lines'])->toHaveCount(2);
    });
});

describe('Cada semana', function () use ($occ) {
    it('el trabajo de cada editor la semana pasada, con el Panel en Equipo y esas fechas', function () use ($occ) {
        $rows = [
            ['name' => 'Eva Editora', 'landing' => false, 'delivered' => 3, 'on_time' => 2, 'reviewed' => 4, 'returned' => 1, 'won' => 1, 'lost' => 1, 'tie' => 0],
            ['name' => 'Lia', 'landing' => true, 'delivered' => 1, 'on_time' => 1, 'reviewed' => 1, 'returned' => 0, 'won' => 0, 'lost' => 0, 'tie' => 0],
        ];
        $o = $occ('editors_week', ['editor_weeks' => ['2026-10-26' => $rows]]);
        expect($o['details'])->toBe('Del lunes 26/10 al domingo 1/11: 4 encargos entregados (3 a tiempo), 1 devuelto de 5 revisados; de lo que terminó su test, ganó 1 y perdió 1.')
            ->and($o['lines'])->toBe([
                ['label' => 'Eva Editora', 'value' => '3 entregados', 'note' => '2 a tiempo · 1 devuelto de 4 revisados · ganó 1 y perdió 1'],
                ['label' => 'Lia (landings)', 'value' => '1 entregado', 'note' => '1 a tiempo · nada devuelto'],
            ])
            ->and($o['link'])->toBe('/panel-dueno?desde=2026-10-26&hasta=2026-11-01&equipo=editors')
            ->and($o['auto_done'])->toBeFalse();
        $empty = $occ('editors_week', ['editor_weeks' => ['2026-10-26' => []]]);
        expect($empty['auto_done'])->toBeTrue()->and($empty['details'])->toBe('Del lunes 26/10 al domingo 1/11: ningún editor entregó ni terminó nada esa semana.');
    });

    it('lo que aprendimos: los batches que terminaron su test en los 7 días anteriores', function () {
        $o = ReminderRules::occurrence('learnings_week', '2026-11-07', '2026-11-07', ['learnings' => ['2026-11-07' => [
            ['code' => 'B0105', 'product' => 'Comprimax', 'result' => 'Ganó', 'learning' => 'El testimonio de un hombre real engancha.'],
            ['code' => 'B0104', 'product' => 'Comprimax', 'result' => 'Perdió', 'learning' => null],
        ]]]);
        expect($o['details'])->toBe('Del sábado 31/10 al viernes 6/11: 2 batches terminaron su test (ganó 1 y perdió 1). Revisa lo que aprendimos de cada uno ("Corregir" si está mal): la IA lo usa en los encargos siguientes.')
            ->and(array_column($o['lines'], 'note'))->toBe(['El testimonio de un hombre real engancha.', 'todavía sin aprendizaje: lo escribe la IA a la mañana siguiente'])
            ->and($o['link'])->toBe('/meta-ads/lo-que-sabemos');
        $none = ReminderRules::occurrence('learnings_week', '2026-11-07', '2026-11-07', ['learnings' => ['2026-11-07' => []]]);
        expect($none['auto_done'])->toBeTrue();
    });
});

// .233 (meta-ads-1; dueño, 14/12/2026: "relectura a las 4:10 (domingos 4:40), espera su turno y avisa en «Tu día» si no
// corrió"). Diciembre de 2026: lunes 14, martes 15, domingo 20. Lo que falta lo lee Meta\RecheckWatch.
describe('La relectura de Meta que no corrió', function () use ($on, $dates) {
    $miss = fn (array $over = []) => $over + ['connection' => 'BM 1', 'date' => '2026-12-15', 'days' => 7, 'state' => 'missing', 'error' => null];
    $recheck = fn (array $list, string $due = '2026-12-15') => ReminderRules::occurrence('meta_recheck', $due, '2026-12-15', ['meta_recheck' => $list]);

    it('con una falta, dice el día, la línea y adónde ir', function () use ($miss, $recheck) {
        $o = $recheck([$miss()]);
        expect($o['title'])->toBe('La relectura de Meta del 15/12 no corrió')
            ->and($o['details'])->toBe('Meta suma compras tarde a días que ya pasaron, y esta relectura las trae. Sin ella, el costo por compra de 3 y 7 días puede verse peor de lo que es: antes de aprobar que se apague o se baje algo que iba bien, míralo con cuidado. Esta noche se vuelve a intentar sola.')
            ->and($o['lines'])->toBe([['label' => 'Relectura de 7 días · 15/12', 'value' => 'No corrió', 'note' => 'No quedó ningún registro de que haya corrido.']])
            ->and($o['actions'])->toBe([['label' => 'Ver las sincronizaciones', 'link' => '/admin/meta-ads']])
            ->and($o['auto_done'])->toBeFalse()
            ->and($o['hidden'] ?? false)->toBeFalse();
    });

    it('si falló o quedó a medias lo dice, con su error', function () use ($miss, $recheck) {
        $error = $recheck([$miss(['state' => 'error', 'error' => 'Se interrumpió.'])]);
        expect($error['title'])->toBe('La relectura de Meta del 15/12 falló')
            ->and($error['lines'][0])->toBe(['label' => 'Relectura de 7 días · 15/12', 'value' => 'Falló', 'note' => 'Se interrumpió.']);
        $partial = $recheck([$miss(['state' => 'partial', 'error' => 'Se frenó al 80 % del límite de Meta; sigue en la próxima vuelta.'])]);
        expect($partial['title'])->toBe('La relectura de Meta del 15/12 quedó a medias')
            ->and($partial['lines'][0]['value'])->toBe('A medias');
    });

    it('con varias, las cuenta; con dos conexiones, dice de cuál es cada una', function () use ($miss, $recheck) {
        $o = $recheck([$miss(['date' => '2026-12-13', 'days' => 30]), $miss(['date' => '2026-12-13'])]);
        expect($o['title'])->toBe('La relectura de Meta no corrió bien (2)')
            ->and(array_column($o['lines'], 'label'))->toBe(['Relectura de 30 días · 13/12', 'Relectura de 7 días · 13/12'])
            // la de 30 días no corre esta noche: el domingo
            ->and($o['details'])->toEndWith('Esta noche se vuelve a intentar sola la de 7 días, y la de 30 días el domingo.');
        $two = $recheck([$miss(), $miss(['connection' => 'BM 2'])]);
        expect(array_column($two['lines'], 'label'))->toBe(['Relectura de 7 días · 15/12 · BM 1', 'Relectura de 7 días · 15/12 · BM 2']);
        expect($recheck([$miss(['date' => '2026-12-13', 'days' => 30])])['details'])->toEndWith('La de 30 días se vuelve a intentar sola el domingo.');
    });

    it('sin faltas no sale; otro día tampoco (solo sale hoy)', function () use ($miss, $recheck) {
        expect($recheck([])['hidden'])->toBeTrue()
            ->and(ReminderRules::occurrence('meta_recheck', '2026-12-15', '2026-12-15', [])['hidden'])->toBeTrue()
            ->and($recheck([$miss()], '2026-12-14')['hidden'])->toBeTrue();
    });

    it('va en el bloque de Meta, después del análisis; no se acumula y lo marca el dueño (de lunes a sábado)', function () use ($on, $dates) {
        $rule = ReminderRules::RULES['meta_recheck'];
        expect($rule['group'])->toBe('meta')
            ->and($rule['type'])->toBe('task')
            ->and($rule['accumulates'])->toBeFalse()
            ->and($rule['auto'])->toBeFalse()
            ->and($rule['link'])->toBeNull()
            ->and(array_slice(array_keys(array_filter(ReminderRules::RULES, fn ($r) => $r['group'] === 'meta')), 0, 2))->toBe(['meta_analysis', 'meta_recheck'])
            ->and($on['meta_recheck'])->toBe(['on' => true]);
        expect($dates('meta_recheck', $on, '2026-12-14', '2026-12-20'))
            ->toBe(['2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18', '2026-12-19']);
        expect(\App\Services\Calendar\Rules\DayPlan::RULE_DEFAULTS['meta_recheck'])->toBe(['priority' => 'alta', 'minutes' => 5]);
    });
});

// La ficha obligatoria (.238; dueño, 15/12/2026: "Cada producto que se esté anunciando debe tener la ficha. Eso de salir no esperar a
// los 7 días, sino que apenas veamos que ese producto se está anunciando, se debe validar si tiene ficha y si no tiene ficha. Yo
// debo poder colocar la ficha, me debe salir como tarea."). Lo que falta lo lee MetaReminderFacts::profiles.
describe('La ficha obligatoria: «Completa la ficha de …»', function () use ($on, $dates) {
    $falta = fn (array $over = []) => $over + ['id' => 7, 'product' => 'DrainBlast', 'lack' => ['Qué es', 'Cómo funciona', 'al menos un buyer persona'],
        'campaigns' => 2, 'testing' => false, 'blocked' => []];
    $ficha = fn (array $missing, array $done = [], string $due = '2026-12-15') => ReminderRules::occurrence('meta_profile', $due, '2026-12-15',
        ['meta_profiles' => ['missing' => $missing, 'done' => $done]]);

    it('una sola tarea: con un producto, su nombre, lo que le falta y un botón a su ficha', function () use ($falta, $ficha) {
        $o = $ficha([$falta()]);
        expect($o['title'])->toBe('Completa la ficha de DrainBlast')
            ->and($o['details'])->toBe('DrainBlast se está anunciando y su ficha no está completa. Sin ficha, la IA no le escribe encargos ni landings.')
            ->and($o['lines'])->toBe([['label' => 'DrainBlast', 'value' => '2 campañas activas', 'note' => 'Le falta: qué es, cómo funciona y al menos un buyer persona.']])
            ->and($o['actions'])->toBe([['label' => 'Completar la ficha', 'link' => '/admin/integraciones?seccion=meta&tab=profile&producto=7']])
            ->and($o['auto_done'])->toBeFalse()
            ->and($o['hidden'] ?? false)->toBeFalse();
    });

    it('con varios, los cuenta en el título y trae un botón por producto; el de testeo dice «En testeo»', function () use ($falta, $ficha) {
        $o = $ficha([$falta(['id' => 8, 'product' => 'Comprimax', 'campaigns' => 1, 'lack' => ['Para qué sirve']]), $falta(),
            $falta(['id' => 9, 'product' => 'Termafit', 'campaigns' => 0, 'testing' => true])]);
        expect($o['title'])->toBe('Completa la ficha de 3 productos')
            ->and($o['details'])->toBe('3 productos se están anunciando o están en testeo y su ficha no está completa. Sin ficha, la IA no les escribe encargos ni landings.')
            ->and(array_column($o['lines'], 'value', 'label'))->toBe(['Comprimax' => '1 campaña activa', 'DrainBlast' => '2 campañas activas', 'Termafit' => 'En testeo'])
            ->and($o['lines'][0]['note'])->toBe('Le falta: para qué sirve.')
            ->and($o['actions'])->toBe([
                ['label' => 'Ficha de Comprimax', 'link' => '/admin/integraciones?seccion=meta&tab=profile&producto=8'],
                ['label' => 'Ficha de DrainBlast', 'link' => '/admin/integraciones?seccion=meta&tab=profile&producto=7'],
                ['label' => 'Ficha de Termafit', 'link' => '/admin/integraciones?seccion=meta&tab=profile&producto=9'],
            ]);
    });

    it('el que está en testeo sin campañas prendidas no «se está anunciando»: el texto dice que está en testeo', function () use ($falta, $ficha) {
        $termafit = $falta(['id' => 9, 'product' => 'Termafit', 'lack' => ['Para qué sirve'], 'campaigns' => 0, 'testing' => true]);
        $o = $ficha([$termafit]);
        expect($o['details'])->toBe('Termafit está en testeo y su ficha no está completa. Sin ficha, la IA no le escribe encargos ni landings.')
            ->and($o['lines'][0]['value'])->toBe('En testeo');
        $dos = $ficha([$termafit, $falta(['id' => 10, 'product' => 'Wake Easy', 'campaigns' => 0, 'testing' => true])]);
        expect($dos['details'])->toStartWith('2 productos están en testeo y su ficha no está completa.');
        // En testeo y ya con una campaña prendida: sí se está anunciando
        expect($ficha([$falta(['campaigns' => 1, 'testing' => true])])['details'])->toStartWith('DrainBlast se está anunciando y su ficha no está completa.');
    });

    it('la ciudad que no puede pedir su batch urgente por la ficha: lo dice, y que no se pausa por eso (no cuenta para el tope)', function () use ($falta, $ficha) {
        $o = $ficha([$falta(['blocked' => ['Carabobo']])]);
        expect($o['lines'][0]['note'])->toBe('Le falta: qué es, cómo funciona y al menos un buyer persona. Carabobo no puede pedir su batch urgente hasta que la completes.')
            ->and($o['details'])->toEndWith(' Mientras falte, esa ciudad no se pausa por eso: la ficha no cuenta para tu tope de «Reglas».');
        $dos = $ficha([$falta(['blocked' => ['Carabobo', null]])]);
        expect($dos['lines'][0]['note'])->toEndWith('Carabobo y una ciudad sin nombre no pueden pedir su batch urgente hasta que la completes.')
            ->and($dos['details'])->toEndWith(' Mientras falte, esas ciudades no se pausan por eso: la ficha no cuenta para tu tope de «Reglas».');
    });

    it('se tilda sola cuando ya no falta ninguna (el día que completaste la última); lo completado hoy sale como «Lista»', function () use ($falta, $ficha) {
        $lista = ['id' => 5, 'product' => 'FlexiStep'];
        // todavía falta una: no se tilda, y la que completaste hoy queda abajo
        $o = $ficha([$falta()], [$lista]);
        expect($o['auto_done'])->toBeFalse()->and($o['title'])->toBe('Completa la ficha de DrainBlast')
            ->and(array_column($o['lines'], 'value', 'label'))->toBe(['DrainBlast' => '2 campañas activas', 'FlexiStep' => 'Lista'])
            ->and($o['lines'][1]['note'])->toBe('La completaste hoy.')
            ->and(array_column($o['actions'], 'label'))->toBe(['Completar la ficha']);
        // ya no falta ninguna: tildada
        $done = $ficha([], [$lista]);
        expect($done['auto_done'])->toBeTrue()
            ->and($done['title'])->toBe('Completa la ficha de FlexiStep')
            ->and($done['auto_note'])->toBe('Completaste la ficha de FlexiStep hoy.')
            ->and($done['details'])->toBe('Ya está completa: la IA ya le puede escribir encargos.')
            ->and($done['lines'])->toBe([['label' => 'FlexiStep', 'value' => 'Lista', 'note' => 'La completaste hoy.']])
            ->and($done['actions'])->toBe([]);
        $dos = $ficha([], [$lista, ['id' => 7, 'product' => 'DrainBlast']]);
        expect($dos['title'])->toBe('Completa la ficha de 2 productos')
            ->and($dos['auto_note'])->toBe('Completaste la ficha de FlexiStep y DrainBlast hoy.')
            ->and($dos['details'])->toBe('Ya están completas: la IA ya les puede escribir encargos.');
    });

    it('si no falta ninguna y hoy no completaste ninguna, no sale; otro día tampoco (solo sale hoy)', function () use ($falta, $ficha) {
        expect($ficha([])['hidden'])->toBeTrue()
            ->and(ReminderRules::occurrence('meta_profile', '2026-12-15', '2026-12-15', [])['hidden'])->toBeTrue()
            ->and($ficha([$falta()], [], '2026-12-16')['hidden'])->toBeTrue();
    });

    it('va en el bloque de Meta, justo después de la relectura; no se acumula, se tilda sola y es de prioridad alta (de lunes a sábado)', function () use ($on, $dates) {
        $rule = ReminderRules::RULES['meta_profile'];
        expect($rule['group'])->toBe('meta')
            ->and($rule['type'])->toBe('task')
            ->and($rule['accumulates'])->toBeFalse()
            ->and($rule['auto'])->toBeTrue()
            ->and($rule['help'])->toContain('cualquier modo')->toContain('no cuenta para el tope')
            ->and(array_slice(array_keys(array_filter(ReminderRules::RULES, fn ($r) => $r['group'] === 'meta')), 0, 4))
            ->toBe(['meta_analysis', 'meta_recheck', 'meta_profile', 'meta_queue'])
            ->and($on['meta_profile'])->toBe(['on' => true]);
        expect($dates('meta_profile', $on, '2026-12-14', '2026-12-20'))
            ->toBe(['2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18', '2026-12-19']);
        expect(\App\Services\Calendar\Rules\DayPlan::RULE_DEFAULTS['meta_profile'])->toBe(['priority' => 'alta', 'minutes' => 15]);
        // calendario › regla 14: un recordatorio fijo más (main ya traía 35 con los dos de la .234: «La IA falló hoy» y «El lector de comprobantes no está corriendo»)
        // .243 (vigilante de la tienda, tienda-11 y tienda-12): 3 más, «La landing no abre», «Renovar el dominio» y «Volver a la
        // landing anterior»: 36 de main + 3 = 39
        // .244 (dinero-17): 1 más, «N órdenes siguen con una cuenta desactivada» (payment_accounts_off): 39 + 1 = 40
        // .249 (inventario-12): 1 más, «N traslados olvidados» (inventory_transfers): 40 + 1 = 41
        // .250 (dinero-9): 1 más, «Caja: … sin cuenta» (cash_without_account): 41 + 1 = 42
        // .258 (5B, el formulario sin terminar): 1 más, «Mensajes del formulario sin terminar» (abandoned_messages): 42 + 1 = 43
        // .263 (la IA en WhatsApp, etapa E): 1 más, «La IA dejó de atender un tema» (ai_topic_brake, el freno por tema): 43 + 1 = 44
        // nunca «Agotado» (dueño, 22/12/2026): 1 más, «Apagar la campaña del Resto de Venezuela» (courier_campaign): 44 + 1 = 45
        // el permiso de Shopify (dueño, 23/12/2026): 1 más, «Renovar el permiso de Shopify» (store_permit): 45 + 1 = 46
        // devolver lo pagado, versión 2 (dueño, 23/12/2026): 1 más, «Dinero por devolver» (refund_due): 46 + 1 = 47
        // pedir la mercancía el día antes del viaje (dueño, 24/12/2026): 1 más, «Pedir la mercancía del viaje» (trip_order): 47 + 1 = 48
        // el fondo de envíos (dueño, 30/12/2026): 1 más, «Carga el fondo de envíos de…» (shipping_fund): 48 + 1 = 49
        expect(ReminderRules::RULES)->toHaveCount(49);
    });
});
