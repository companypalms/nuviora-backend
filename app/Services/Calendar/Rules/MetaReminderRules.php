<?php

namespace App\Services\Calendar\Rules;

use Carbon\CarbonImmutable;

/**
 * `.67` (dueño, 2026-11-01): "que en el calendario se vea todo lo que tengo que revisar en sus respectivos tiempos, por
 * ejemplo, revisar lo que tenga que ver con el flujo correcto de trabajo del editor de contenido". Los recordatorios de
 * Meta Ads y de los editores, en PHP puro (los datos los lee Readers\MetaReminderFacts):
 *
 * - todos los días (de lunes a sábado), en su propio bloque: los encargos por aprobar (con los testeos por decidir), las
 *   entregas que solo revisa el dueño, que ningún encargo se quede quieto y los batches que esperan en la banca para lanzarse;
 *   y, solo si falta alguna, la ficha de los productos que se anuncian (la ficha obligatoria, dueño, 15/12/2026);
 * - cada semana: el trabajo de cada editor (los lunes, la semana pasada) y lo que aprendimos de los batches que
 *   terminaron su test (los sábados, los 7 días anteriores).
 * Se tildan solos cuando no queda nada. Lo de "ahora" solo sirve para hoy: otro día se muestra lo general.
 *
 * El camino de un encargo de video: aprobado → asignado (el líder) → en producción → entregado → revisado (el líder; las
 * entregas del líder las revisa el dueño, y todas si no hay otro líder). Las landings las revisa siempre el dueño.
 */
final class MetaReminderRules
{
    /** Cuánto puede quedarse quieto un encargo antes de avisar (en días). */
    public const UNASSIGNED_DAYS = 1;
    public const WAITING_DAYS = 1;
    public const RETURNED_DAYS = 2;

    /** Lo que se quedó quieto, en el orden en que se muestra. */
    public const STUCK = ['late' => 'Atrasado', 'unassigned' => 'Sin editor', 'waiting' => 'Esperando', 'returned' => 'Devuelto'];

    /** Cómo se cuentan en la frase ("2 atrasados y 1 sin editor"). */
    private const STUCK_COUNT = ['late' => ['atrasado', 'atrasados'], 'unassigned' => ['sin editor', 'sin editor'],
        'waiting' => ['esperando al líder', 'esperando al líder'], 'returned' => ['devuelto sin volver a entregarse', 'devueltos sin volver a entregarse']];

    private const QUEUE_LINK = '/meta-ads/cola';
    private const LANDINGS_LINK = '/meta-ads/landings?tab=encargos';
    private const TARGETS_LINK = '/admin/meta-ads?tab=targets';

    /** La ficha de un producto (Integraciones › Meta Ads › Ficha del producto), con ese producto elegido. */
    private const PROFILE_LINK = '/admin/integraciones?seccion=meta&tab=profile&producto=';

    /**
     * Completa lo que dice un recordatorio de Meta Ads en una fecha ($out viene armado por ReminderRules::occurrence).
     * $facts['meta_work'] es lo de ahora (MetaReminderFacts::now); 'editor_weeks' y 'learnings', lo de cada semana.
     */
    public static function fill(string $key, array &$out, string $due, string $today, array $facts): void
    {
        // .108: las horas se dicen en la del dueño ($facts['zone']); las fechas de los datos vienen en la del negocio
        self::$zones = isset($facts['zone'], $facts['business_zone']) ? [$facts['business_zone'], $facts['zone']] : null;
        $work = $due === $today ? ($facts['meta_work'] ?? null) : null;
        match ($key) {
            // .233: lo de la relectura de Meta solo sirve para hoy (Meta\RecheckWatch, leído en ReminderFacts::now)
            'meta_recheck' => self::recheck($out, $due === $today ? ($facts['meta_recheck'] ?? []) : []),
            // la ficha obligatoria: lo que falta solo sirve para hoy (MetaReminderFacts::profiles, leído en ReminderFacts::now)
            'meta_profile' => self::profile($out, $due === $today ? ($facts['meta_profiles'] ?? null) : null),
            'meta_queue' => self::queue($out, $work),
            'meta_angles' => self::angles($out, $work),
            'meta_deliveries' => self::deliveries($out, $work),
            // tienda-12: los tests de landing perdidos sin confirmar (Meta\Landings\LandingReverts, leído en ReminderFacts::now)
            'landing_revert' => self::landingRevert($out, $due === $today ? ($facts['landing_reverts'] ?? null) : null),
            'meta_owner_review' => self::ownerReview($out, $work),
            'meta_flow' => self::flow($out, $work),
            'meta_bank' => self::bank($out, $work, $today),
            'editors_week' => self::editorsWeek($out, $due, $today, $facts),
            'learnings_week' => self::learningsWeek($out, $due, $today, $facts),
        };
    }

    /**
     * Lo que espera la revisión del dueño: las entregas de video que no puede revisar ningún líder (las del líder, o todas
     * si no hay otro), las entregas de landings y las landings aprobadas para publicar.
     *
     * @param list<array> $open los encargos abiertos (MetaReminderFacts: code, product, landing, status, editor, pending_by, pending_at…)
     * @param array<int, string> $leaders los editores líderes activos (id => nombre)
     * @return list<array{code: string, product: ?string, landing: bool, kind: string, editor: ?string, leader: bool, at: ?string}>
     */
    public static function toReview(array $open, array $leaders): array
    {
        $out = [];
        foreach ($open as $o) {
            $byLeader = $o['pending_by'] !== null && isset($leaders[$o['pending_by']]);
            $owner = $o['landing'] || array_diff_key($leaders, [(int) $o['pending_by'] => true]) === [];
            if ($o['status'] === 'review' && $o['pending_by'] !== null && $owner) {
                $out[] = ['code' => $o['code'], 'product' => $o['product'], 'landing' => $o['landing'], 'kind' => 'review',
                    'editor' => $o['pending_editor'] ?? $o['editor'], 'leader' => $byLeader, 'at' => $o['pending_at']];
            } elseif ($o['landing'] && $o['status'] === 'ready') {
                $out[] = ['code' => $o['code'], 'product' => $o['product'], 'landing' => true, 'kind' => 'publish',
                    'editor' => $o['editor'], 'leader' => false, 'at' => $o['status_at']];
            }
        }
        usort($out, fn ($a, $b) => [$a['kind'] === 'publish', $a['at'] ?? ''] <=> [$b['kind'] === 'publish', $b['at'] ?? '']);

        return $out;
    }

    /**
     * Lo que se quedó quieto: atrasado (pasó su fecha y no se entregó), sin editor más de 1 día, una entrega esperando al
     * líder más de 1 día o un devuelto que no se volvió a entregar en 2 días. Cada encargo sale una sola vez, por lo más
     * grave. Las landings sin editor solo avisan si hay un editor de landings (si no, las hace el dueño).
     *
     * @param list<array> $open
     * @param array<int, string> $leaders
     * @param string $now "Y-m-d H:i:s"
     * @return list<array{code: string, product: ?string, landing: bool, kind: string, editor: ?string, since: string, leaders: list<string>}>
     */
    public static function stuck(array $open, array $leaders, bool $landingEditor, string $now): array
    {
        $today = substr($now, 0, 10);
        $before = fn (?string $at, int $days) => $at !== null && $at < CarbonImmutable::parse($now)->subDays($days)->format('Y-m-d H:i:s');
        $out = [];
        foreach ($open as $o) {
            $working = in_array($o['status'], ['approved', 'production'], true);
            $row = ['code' => $o['code'], 'product' => $o['product'], 'landing' => $o['landing'], 'editor' => $o['editor'], 'leaders' => []];
            if ($working && $o['due_date'] !== null && $o['due_date'] < $today) {
                $out[] = $row + ['kind' => 'late', 'since' => $o['due_date']];
            } elseif ($o['status'] === 'approved' && $o['editor_id'] === null && (!$o['landing'] || $landingEditor) && $before($o['approved_at'], self::UNASSIGNED_DAYS)) {
                $out[] = $row + ['kind' => 'unassigned', 'since' => substr($o['approved_at'], 0, 10)];
            } elseif ($o['status'] === 'production' && $o['last_review'] === 'returned' && $before($o['last_reviewed_at'], self::RETURNED_DAYS)) {
                $out[] = $row + ['kind' => 'returned', 'since' => substr($o['last_reviewed_at'], 0, 10)];
            } elseif (!$o['landing'] && $o['status'] === 'review' && $o['pending_by'] !== null && $before($o['pending_at'], self::WAITING_DAYS)) {
                $others = array_values(array_diff_key($leaders, [(int) $o['pending_by'] => true]));
                if ($others !== []) {
                    $out[] = ['editor' => $o['pending_editor'] ?? $o['editor'], 'leaders' => $others] + $row + ['kind' => 'waiting', 'since' => substr($o['pending_at'], 0, 10)];
                }
            }
        }
        $order = array_flip(array_keys(self::STUCK));
        usort($out, fn ($a, $b) => [$order[$a['kind']], $a['since'], $a['code']] <=> [$order[$b['kind']], $b['since'], $b['code']]);

        return $out;
    }

    /**
     * Cómo le fue a cada editor en una semana: entregados (la primera entrega) y a tiempo, revisados y devueltos, y el
     * resultado de lo que terminó su test.
     */
    public static function editorLine(array $r): array
    {
        $note = [$r['on_time'] . ' a tiempo'];
        if ($r['reviewed'] > 0) {
            $note[] = $r['returned'] > 0 ? self::count($r['returned'], 'devuelto', 'devueltos') . ' de ' . self::count($r['reviewed'], 'revisado', 'revisados') : 'nada devuelto';
        }
        $results = self::results($r);
        if ($results !== null) {
            $note[] = $results;
        }

        return ['label' => $r['name'] . ($r['landing'] ? ' (landings)' : ''), 'value' => self::count($r['delivered'], 'entregado', 'entregados'),
            'note' => implode(' · ', $note)];
    }

    /** "3 encargos", "1 encargo". */
    public static function count(int $n, string $one, string $many): string
    {
        return $n === 1 ? "1 {$one}" : "{$n} {$many}";
    }

    /**
     * `.219`: lo nuevo de la banca que el dueño no revisó, en una sola tarea (eligió esa, no una por batch). «Revisar» abre la
     * fila ahí mismo. Solo sale hoy y si hay algo; no frena nada.
     */
    private static function ownerReview(array &$out, ?array $work): void
    {
        $list = $work['owner_review'] ?? [];
        if ($list === []) {
            $out['hidden'] = true;

            return;
        }
        $n = count($list);
        $pieces = array_sum(array_column($list, 'pieces'));
        $out['title'] = "Revisa los batches nuevos ({$n})";
        $out['details'] = ($n === 1 ? 'Llegó 1 batch' : "Llegaron {$n} batches") . ' a la banca (' . ($pieces === 1 ? '1 pieza' : "{$pieces} piezas") . '). '
            . 'Míralos antes de publicarlos; si no los revisas, no pasa nada: se lanzan igual.';
        $out['lines'] = array_map(fn ($b) => ['label' => trim($b['code'] . ' · ' . ($b['product'] ?? '')), 'value' => $b['pieces'] === 1 ? '1 pieza' : "{$b['pieces']} piezas",
            'note' => ($b['mark'] ?? null) ?: $b['kind']], $list);
        $out['actions'] = [['label' => $n === 1 ? 'Revisar' : "Revisar los {$n}", 'review' => true]];
    }

    /**
     * tienda-12 (dueño, 14/12/2026: un test de landing perdido crea la tarea): «Vuelve a la landing anterior de X (L0105)», con
     * los números del test y cómo volver. Con varios, una sola tarea con una línea por test. Lo confirmado hoy sigue en la
     * lista (la marca de hoy la muestra hecha); un test que perdió después de que el dueño marcó la tarea lo dice: hoy la
     * marca gana y ese test sale mañana.
     *
     * @param ?array{pending: list<array>, confirmed_today: list<array>} $reverts
     */
    private static function landingRevert(array &$out, ?array $reverts): void
    {
        $pending = $reverts['pending'] ?? [];
        $confirmed = $reverts['confirmed_today'] ?? [];
        if ($pending === [] && $confirmed === []) {
            $out['hidden'] = true;

            return;
        }
        $all = [...array_map(fn ($t) => $t + ['state' => 'pending'], $pending), ...array_map(fn ($t) => $t + ['state' => 'confirmed', 'after_mark' => false], $confirmed)];
        usort($all, fn ($a, $b) => [$a['tested_at'], $a['code']] <=> [$b['tested_at'], $b['code']]);
        $afterMark = fn (array $t) => 'Perdió a las ' . self::hour($t['tested_at']) . ', después de que marcaste la tarea: sale otra vez mañana.';
        $out['link'] = self::LANDINGS_LINK;
        $many = count($all) > 1;
        $out['actions'] = [['label' => $many ? 'Ya las cambié' : 'Ya la cambié', 'mark' => 'done'], ['label' => 'Ir a encargos de landing', 'link' => self::LANDINGS_LINK]];
        if (!$many) {
            $t = $all[0];
            $out['title'] = "Vuelve a la landing anterior de {$t['product']} ({$t['code']})";
            $out['details'] = trim('El test perdió: ' . trim((string) $t['numbers']) . ' La nueva vende menos con los mismos anuncios. ' . trim((string) $t['how'])
                . ' Cuando la hayas cambiado, toca «Ya la cambié».' . (!empty($t['after_mark']) ? ' ' . $afterMark($t) : ''));

            return;
        }
        $n = count($all);
        $out['title'] = "Vuelve a las landings anteriores ({$n})";
        $out['details'] = "{$n} tests de landing perdieron: la nueva vende menos. Cuando las hayas cambiado todas, toca «Ya las cambié».";
        $out['lines'] = array_map(fn (array $t) => [
            'label' => $t['code'] . ' · ' . $t['product'],
            'value' => $t['state'] === 'confirmed' ? 'Ya volviste' : 'Perdió',
            'note' => !empty($t['after_mark']) ? $afterMark($t) : $t['how'],
        ], $all);
    }

    /** .233: cómo se dice cada estado de una relectura en el título y en su línea. */
    private const RECHECK_STATES = [
        'missing' => ['no corrió', 'No corrió'],
        'error' => ['falló', 'Falló'],
        'partial' => ['quedó a medias', 'A medias'],
    ];

    /**
     * `.233` (meta-ads-1; dueño, 14/12/2026: "relectura a las 4:10 (domingos 4:40), espera su turno y avisa en «Tu día» si
     * no corrió"): las relecturas de Meta que tocaban y no terminaron bien (Meta\RecheckWatch::missing). Solo sale hoy y si
     * hay alguna; lo marca el dueño. Con más de una conexión, cada línea dice de cuál es.
     *
     * @param list<array{connection: string, date: string, days: int, state: string, error: ?string}> $list
     */
    private static function recheck(array &$out, array $list): void
    {
        if ($list === []) {
            $out['hidden'] = true;

            return;
        }
        $day = fn (string $date) => CarbonImmutable::parse($date)->format('d/m');
        $n = count($list);
        $out['title'] = $n === 1
            ? 'La relectura de Meta del ' . $day($list[0]['date']) . ' ' . self::RECHECK_STATES[$list[0]['state']][0]
            : "La relectura de Meta no corrió bien ({$n})";
        // La de 7 días vuelve a correr esta madrugada; la de 30, recién el domingo
        $thirty = array_filter($list, fn ($r) => $r['days'] === 30) !== [];
        $seven = array_filter($list, fn ($r) => $r['days'] !== 30) !== [];
        $again = match (true) {
            $thirty && $seven => 'Esta noche se vuelve a intentar sola la de 7 días, y la de 30 días el domingo.',
            $thirty => 'La de 30 días se vuelve a intentar sola el domingo.',
            default => 'Esta noche se vuelve a intentar sola.',
        };
        $out['details'] = 'Meta suma compras tarde a días que ya pasaron, y esta relectura las trae. Sin ella, el costo por compra de 3 y 7 '
            . 'días puede verse peor de lo que es: antes de aprobar que se apague o se baje algo que iba bien, míralo con cuidado. ' . $again;
        $many = count(array_unique(array_column($list, 'connection'))) > 1;
        $out['lines'] = array_map(fn ($r) => [
            'label' => "Relectura de {$r['days']} días · " . $day($r['date']) . ($many ? " · {$r['connection']}" : ''),
            'value' => self::RECHECK_STATES[$r['state']][1],
            'note' => $r['error'] ?? ($r['state'] === 'missing' ? 'No quedó ningún registro de que haya corrido.' : null),
        ], $list);
        $out['actions'] = [['label' => 'Ver las sincronizaciones', 'link' => '/admin/meta-ads']];
    }

    /**
     * La ficha obligatoria (.238; dueño, 15/12/2026: "Cada producto que se esté anunciando debe tener la ficha. Eso de salir no esperar a
     * los 7 días, sino que apenas veamos que ese producto se está anunciando, se debe validar si tiene ficha y si no tiene ficha. Yo
     * debo poder colocar la ficha, me debe salir como tarea."): una sola tarea con los productos que se anuncian (o están en
     * testeo) sin la ficha completa: lo que le falta a cada uno y un botón a su ficha. Dice qué ciudad no puede pedir su batch
     * urgente por eso, y que no se pausa (la ficha no cuenta para el tope de «Reglas»). Solo sale hoy y si falta alguna; el día que
     * completas la última sale tildada (lo completado hoy, como «Lista»). Reemplaza la línea «Sin ficha» de «Encargos por aprobar».
     *
     * @param ?array{missing: list<array{id: int, product: string, lack: list<string>, campaigns: int, testing: bool, blocked: list<?string>}>,
     *               done: list<array{id: int, product: string}>} $p
     */
    private static function profile(array &$out, ?array $p): void
    {
        $missing = $p['missing'] ?? [];
        $done = $p['done'] ?? [];
        if ($missing === [] && $done === []) {
            $out['hidden'] = true;

            return;
        }
        $doneLines = array_map(fn ($d) => ['label' => $d['product'], 'value' => 'Lista', 'note' => 'La completaste hoy.'], $done);
        if ($missing === []) {
            $one = count($done) === 1;
            $out['title'] = 'Completa la ficha de ' . ($one ? $done[0]['product'] : count($done) . ' productos');
            $out['details'] = $one ? 'Ya está completa: la IA ya le puede escribir encargos.' : 'Ya están completas: la IA ya les puede escribir encargos.';
            $out['lines'] = $doneLines;
            $out['auto_done'] = true;
            $out['auto_note'] = 'Completaste la ficha de ' . self::join(array_column($done, 'product')) . ' hoy.';

            return;
        }
        $n = count($missing);
        $one = $n === 1;
        $cities = array_merge(...array_column($missing, 'blocked'));
        $out['title'] = 'Completa la ficha de ' . ($one ? $missing[0]['product'] : "{$n} productos");
        // Revisión: el que está en testeo sin campañas prendidas todavía no se anuncia; el texto no lo dice como si ya estuviera en Meta
        $advertised = count(array_filter($missing, fn ($m) => ($m['campaigns'] ?? 0) > 0));
        $who = match (true) {
            $advertised === $n => $one ? "{$missing[0]['product']} se está anunciando" : "{$n} productos se están anunciando",
            $advertised === 0 => $one ? "{$missing[0]['product']} está en testeo" : "{$n} productos están en testeo",
            default => "{$n} productos se están anunciando o están en testeo",
        };
        $out['details'] = $who . ' y su ficha no está completa. Sin ficha, la IA no '
            . ($one ? 'le' : 'les') . ' escribe encargos ni landings.'
            . ($cities === [] ? '' : (count($cities) === 1 ? ' Mientras falte, esa ciudad no se pausa por eso' : ' Mientras falte, esas ciudades no se pausan por eso')
                . ': la ficha no cuenta para tu tope de «Reglas».');
        $out['lines'] = array_merge(array_map(function ($m) {
            $cities = array_map(fn ($c) => $c ?? 'una ciudad sin nombre', $m['blocked']);
            $note = 'Le falta: ' . self::join(array_map('mb_strtolower', $m['lack'])) . '.';
            if ($cities !== []) {
                $note .= ' ' . self::join($cities) . (count($cities) === 1 ? ' no puede' : ' no pueden') . ' pedir su batch urgente hasta que la completes.';
            }

            return ['label' => $m['product'], 'value' => $m['testing'] ? 'En testeo' : self::count($m['campaigns'], 'campaña activa', 'campañas activas'), 'note' => $note];
        }, $missing), $doneLines);
        $out['actions'] = array_map(fn ($m) => ['label' => $one ? 'Completar la ficha' : "Ficha de {$m['product']}", 'link' => self::PROFILE_LINK . $m['id']], $missing);
    }

    /** `.116`: lo que propone la IA para los productos sin ángulos disponibles. Solo sale hoy y si hay algo por decidir. */
    private static function angles(array &$out, ?array $work): void
    {
        $list = $work['angle_proposals'] ?? [];
        if ($list === []) {
            $out['hidden'] = true;

            return;
        }
        $one = count($list) === 1;
        $out['title'] = $one ? "Decide el ángulo nuevo de {$list[0]['product']}" : 'Decide los ángulos nuevos de ' . count($list) . ' productos';
        $out['details'] = $one ? self::angleText($list[0]) : 'A estos productos ya no les quedan ángulos disponibles. Mientras no decidas, no se piden batches nuevos de ellos.';
        if (!$one) {
            $out['lines'] = array_map(fn ($p) => ['label' => $p['product'], 'value' => $p['name'] ?? 'Sin propuesta', 'note' => $p['about']], $list);
        }
        $out['actions'] = array_map(fn ($p) => ['label' => $one ? 'Decidir' : "Decidir {$p['product']}", 'angle' => $p['id']], $list);
    }

    private static function angleText(array $p): string
    {
        return $p['name'] === null ? 'A este producto ya no le quedan ángulos disponibles y la IA no pudo proponer uno hoy: elige tú.'
            : trim("La IA propone: {$p['name']}. " . ($p['about'] ? rtrim($p['about'], '.') . '. ' : '') . ($p['why'] ? 'Por qué: ' . rtrim($p['why'], '.') . '.' : ''));
    }

    private static function queue(array &$out, ?array $work): void
    {
        $out['actions'] = [['label' => 'Ir a Cola y banca', 'link' => self::QUEUE_LINK]];
        if ($work === null) {
            $out['details'] = 'Después de las 12:30 a. m. la IA propone los encargos del día: apruébalos o descártalos para que los editores tengan trabajo.';

            return;
        }
        $videos = array_sum($work['proposed']['videos']);
        $landings = array_sum($work['proposed']['landings']);
        foreach ($work['proposed']['videos'] as $product => $n) {
            $out['lines'][] = ['label' => (string) $product, 'value' => self::count($n, 'encargo', 'encargos'), 'note' => 'de video, por aprobar'];
        }
        foreach ($work['proposed']['landings'] as $product => $n) {
            $out['lines'][] = ['label' => (string) $product, 'value' => self::count($n, 'encargo', 'encargos'), 'note' => 'de landing, por aprobar'];
        }
        foreach ($work['testing'] as $t) {
            $out['lines'][] = ['label' => $t['product'], 'value' => 'Decidir', 'note' => match (true) {
                $t['no_angles'] => 'está en testeo, pero su ficha no tiene ángulos: agrégalos para que se pidan los batches',
                $t['can_next'] => "la ronda {$t['round']} del testeo terminó sin ganador: prueba los siguientes ángulos o revisa la oferta o la landing",
                default => "la ronda {$t['round']} del testeo terminó sin ganador y no quedan ángulos: agrega ángulos a la ficha o revisa la oferta o la landing",
            }];
        }
        // .79: un producto nuevo sin CPA de referencia no se puede juzgar
        foreach ($work['no_reference'] ?? [] as $r) {
            $out['lines'][] = ['label' => $r['product'], 'value' => 'Sin CPA', 'note' => $r['no_cost']
                ? 'registra la compra de inventario con su costo: sin eso no hay CPA ni break-even'
                : 'escribe "CPA $X | BE $Y" en el nombre de su campaña o ponlo en Meta Ads › Productos y objetivos'];
        }

        $parts = [];
        if ($videos + $landings > 0) {
            $parts[] = ($videos > 0 ? self::count($videos, 'encargo de video', 'encargos de video') . ($landings > 0 ? ' y ' . $landings . ' de landing' : '')
                : self::count($landings, 'encargo de landing', 'encargos de landing')) . ' por aprobar.';
        }
        if ($work['testing'] !== []) {
            $parts[] = self::count(count($work['testing']), 'testeo', 'testeos') . ' por decidir.';
        }
        if (($work['no_reference'] ?? []) !== []) {
            $n = count($work['no_reference']);
            $parts[] = self::count($n, 'producto sin CPA de referencia', 'productos sin CPA de referencia') . ($n === 1 ? ': el análisis no lo puede juzgar.' : ': el análisis no los puede juzgar.');
            if (array_filter($work['no_reference'], fn ($r) => !$r['no_cost'])) {
                $out['actions'][] = ['label' => 'Poner el CPA de referencia', 'link' => self::TARGETS_LINK];
            }
        }
        $out['details'] = $parts ? implode(' ', $parts) : 'No hay encargos por aprobar ni testeos por decidir.';
        $out['auto_done'] = $parts === [];
        $out['auto_note'] = $parts === [] ? 'No hay nada por aprobar ni por decidir.' : null;
        if ($videos === 0 && $landings > 0) {
            $out['link'] = self::LANDINGS_LINK;
        }
        if ($landings > 0) {
            $out['actions'][] = ['label' => 'Ir a encargos de landing', 'link' => self::LANDINGS_LINK];
        }
    }

    private static function deliveries(array &$out, ?array $work): void
    {
        $out['actions'] = [['label' => 'Ir a Cola y banca', 'link' => self::QUEUE_LINK]];
        if ($work === null) {
            $out['details'] = 'Las entregas que revisas tú (las del editor líder, las de los editores si no hay otro líder y las de landings) y las landings aprobadas para publicar.';

            return;
        }
        $list = self::toReview($work['open'], $work['leaders']);
        $videos = count(array_filter($list, fn ($r) => !$r['landing']));
        $landings = count(array_filter($list, fn ($r) => $r['landing'] && $r['kind'] === 'review'));
        $publish = count($list) - $videos - $landings;
        foreach ($list as $r) {
            $when = $r['at'] ? ' el ' . self::when($r['at']) : '';
            $out['lines'][] = [
                'label' => $r['code'] . ($r['product'] ? ' · ' . $r['product'] : ''),
                'value' => $r['kind'] === 'publish' ? 'Para publicar' : 'Por revisar',
                'note' => $r['kind'] === 'publish'
                    ? 'aprobada' . $when . ': publícala en Shopify y toca "Publicada"'
                    : ($r['landing'] ? 'landing de ' : 'de ') . ($r['editor'] ?? 'un editor') . ($r['leader'] ? ' (el líder: no puede aprobarse solo)' : '') . ', entregó' . $when,
            ];
        }
        $parts = [];
        if ($videos + $landings > 0) {
            $parts[] = $videos > 0
                ? self::count($videos, 'entrega de video', 'entregas de video') . ($landings > 0 ? ' y ' . $landings . ' de landing' : '')
                : self::count($landings, 'entrega de landing', 'entregas de landing');
        }
        $text = $parts ? $parts[0] . ' por revisar' : '';
        if ($publish > 0) {
            $text .= ($text ? ', y ' : '') . self::count($publish, 'landing para publicar', 'landings para publicar');
        }
        $out['details'] = $text !== '' ? $text . '.' : 'No hay entregas esperando por ti.';
        $out['auto_done'] = $list === [];
        $out['auto_note'] = $list === [] ? 'No hay entregas esperando por ti.' : null;
        if ($videos === 0 && $list !== []) {
            $out['link'] = self::LANDINGS_LINK;
        }
        if ($landings + $publish > 0) {
            $out['actions'][] = ['label' => 'Ir a encargos de landing', 'link' => self::LANDINGS_LINK];
        }
    }

    private static function flow(array &$out, ?array $work): void
    {
        $out['actions'] = [['label' => 'Ir a Cola y banca', 'link' => self::QUEUE_LINK]];
        if ($work === null) {
            $out['details'] = 'Que ningún encargo se quede quieto: sin editor, atrasado, esperando al líder o devuelto sin volver a entregarse.';

            return;
        }
        $list = self::stuck($work['open'], $work['leaders'], $work['landing_editor'], $work['now']);
        foreach ($list as $r) {
            $who = $r['editor'] ?? null;
            $out['lines'][] = [
                'label' => $r['code'] . ($r['product'] ? ' · ' . $r['product'] : ''),
                'value' => self::STUCK[$r['kind']],
                'note' => match ($r['kind']) {
                    'late' => ($who ?? 'sin editor') . ': se tenía que entregar el ' . Schedule::dayName($r['since']),
                    'unassigned' => 'aprobado el ' . Schedule::dayName($r['since']) . ($r['landing'] ? ': asígnalo en "Quién lo hace"' : ': el líder todavía no se lo asigna a nadie'),
                    'waiting' => ($who ?? 'el editor') . ' entregó el ' . Schedule::dayName($r['since']) . '; lo revisa ' . self::join($r['leaders'], ' o '),
                    'returned' => 'se le devolvió a ' . ($who ?? 'el editor') . ' el ' . Schedule::dayName($r['since']) . ' y todavía no lo vuelve a entregar',
                },
            ];
        }
        if ($list === []) {
            $out['details'] = 'Todo va al día: nada atrasado, nada sin editor y nada esperando.';
            $out['auto_done'] = true;
            $out['auto_note'] = 'Todos los encargos van al día.';

            return;
        }
        $counts = array_count_values(array_column($list, 'kind'));
        $parts = [];
        foreach (self::STUCK_COUNT as $kind => [$one, $many]) {
            if (isset($counts[$kind])) {
                $parts[] = self::count($counts[$kind], $one, $many);
            }
        }
        $out['details'] = self::count(count($list), 'encargo para mirar', 'encargos para mirar') . ': ' . self::join($parts) . '.';
        if (array_filter($list, fn ($r) => $r['landing'])) {
            $out['actions'][] = ['label' => 'Ir a encargos de landing', 'link' => self::LANDINGS_LINK];
        }
    }

    private static function bank(array &$out, ?array $work, string $today): void
    {
        $out['actions'] = [['label' => 'Ir a Cola y banca', 'link' => self::QUEUE_LINK]];
        if ($work === null) {
            $out['details'] = 'Los batches aprobados que esperan en la banca: lánzalos cuando el análisis de campañas lo pida (primero los del testeo).';

            return;
        }
        $list = $work['bank'];
        usort($list, fn ($a, $b) => [$a['round'] === null, $a['since'] ?? '', $a['code']] <=> [$b['round'] === null, $b['since'] ?? '', $b['code']]);
        foreach ($list as $b) {
            $days = $b['since'] ? (int) CarbonImmutable::parse($b['since'])->diffInDays(CarbonImmutable::parse($today)) : 0;
            $out['lines'][] = [
                'label' => $b['code'] . ($b['product'] ? ' · ' . $b['product'] : ''),
                'value' => $b['round'] !== null ? "Testeo · ronda {$b['round']}" : 'En banca',
                'note' => $b['since'] ? 'desde el ' . Schedule::dayName($b['since']) . ($days > 0 ? ' (' . self::count($days, 'día', 'días') . ')' : ' (hoy)') : null,
            ];
        }
        if ($list === []) {
            $out['details'] = 'No hay batches esperando en la banca.';
            $out['auto_done'] = true;
            $out['auto_note'] = 'La banca está vacía.';

            return;
        }
        $testing = count(array_filter($list, fn ($b) => $b['round'] !== null));
        $oldest = min(array_map(fn ($b) => $b['since'] ?? $today, $list));
        $out['details'] = self::count(count($list), 'batch listo para lanzar', 'batches listos para lanzar') . ($testing > 0 ? " ({$testing} del testeo)" : '') . '.'
            . ($oldest < $today ? ' El que más espera, desde el ' . Schedule::dayName($oldest) . '.' : '')
            . ' El análisis de campañas te dice cuál lanzar en cada producto; si hoy no lanzas más, tíldalo.';
    }

    private static function editorsWeek(array &$out, string $due, string $today, array $facts): void
    {
        [$from, $to] = ReminderRules::lastWeek(CarbonImmutable::parse($due));
        $label = 'Del ' . Schedule::dayName($from->toDateString()) . ' al ' . Schedule::dayName($to->toDateString());
        $out['link'] = '/panel-dueno?desde=' . $from->toDateString() . '&hasta=' . $to->toDateString() . '&equipo=editors';
        $out['actions'] = [['label' => 'Abrir Equipo', 'link' => $out['link']]];
        $rows = $facts['editor_weeks'][$from->toDateString()] ?? null;
        if ($from->toDateString() > $today || $rows === null) {
            $out['details'] = $label . ': lo que entregue cada editor esa semana, si fue a tiempo, lo devuelto y cómo les fue en Meta.';

            return;
        }
        $out['lines'] = array_map([self::class, 'editorLine'], $rows);
        $open = $to->toDateString() >= $today ? ' La semana todavía no termina: es lo de hasta ahora.' : '';
        if ($rows === []) {
            $out['details'] = $label . ': ningún editor entregó ni terminó nada esa semana.' . $open;
            $out['auto_done'] = $open === '';
            $out['auto_note'] = $open === '' ? 'Ningún editor tuvo trabajo esa semana.' : null;

            return;
        }
        $sum = fn (string $k) => array_sum(array_column($rows, $k));
        $text = $label . ': ' . self::count($sum('delivered'), 'encargo entregado', 'encargos entregados') . ' (' . $sum('on_time') . ' a tiempo)';
        if ($sum('reviewed') > 0) {
            $text .= ', ' . self::count($sum('returned'), 'devuelto', 'devueltos') . ' de ' . self::count($sum('reviewed'), 'revisado', 'revisados');
        }
        $results = self::results(['won' => $sum('won'), 'lost' => $sum('lost'), 'tie' => $sum('tie')]);
        $out['details'] = $text . ($results ? '; de lo que terminó su test, ' . $results : '') . '.' . $open;
    }

    private static function learningsWeek(array &$out, string $due, string $today, array $facts): void
    {
        $d = CarbonImmutable::parse($due);
        $label = 'Del ' . Schedule::dayName($d->subDays(7)->toDateString()) . ' al ' . Schedule::dayName($d->subDay()->toDateString());
        $out['actions'] = [['label' => 'Abrir Lo que sabemos', 'link' => $out['link']]];
        $rows = $facts['learnings'][$due] ?? null;
        if ($due > $today || $rows === null) {
            $out['details'] = $label . ': los batches que terminen su test, qué ganó, qué perdió y lo que aprendimos de cada uno.';

            return;
        }
        if ($rows === []) {
            $out['details'] = $label . ': ningún batch terminó su test.';
            $out['auto_done'] = true;
            $out['auto_note'] = 'Ningún batch terminó su test esa semana.';

            return;
        }
        $out['lines'] = array_map(fn ($r) => [
            'label' => $r['code'] . ($r['product'] ? ' · ' . $r['product'] : ''),
            'value' => $r['result'],
            'note' => $r['learning'] ? mb_strimwidth($r['learning'], 0, 160, '…') : 'todavía sin aprendizaje: lo escribe la IA a la mañana siguiente',
        ], $rows);
        $counts = array_count_values(array_column($rows, 'result'));
        $results = self::results(['won' => $counts['Ganó'] ?? 0, 'lost' => $counts['Perdió'] ?? 0, 'tie' => $counts['Empate'] ?? 0]);
        $out['details'] = $label . ': ' . self::count(count($rows), 'batch terminó su test', 'batches terminaron su test') . ($results ? " ({$results})" : '')
            . '. Revisa lo que aprendimos de cada uno ("Corregir" si está mal): la IA lo usa en los encargos siguientes.';
    }

    /** "ganó 2, perdió 1 y empate 1" (null si no hay ninguno). */
    private static function results(array $r): ?string
    {
        $parts = [];
        foreach (['won' => 'ganó', 'lost' => 'perdió', 'tie' => 'empate'] as $k => $label) {
            if (($r[$k] ?? 0) > 0) {
                $parts[] = "{$label} {$r[$k]}";
            }
        }

        return $parts ? self::join($parts) : null;
    }

    /** .108: [la zona de los datos, la del dueño], o null para dejarlas como vienen. */
    private static ?array $zones = null;

    /** "el lunes 26/10 a las 15:20" (.108: en la hora del dueño). */
    private static function when(string $at): string
    {
        $d = self::$zones ? CarbonImmutable::parse($at, self::$zones[0])->setTimezone(self::$zones[1]) : CarbonImmutable::parse($at);

        return Schedule::dayName($d->toDateString()) . ' a las ' . $d->format('G:i');
    }

    /** "10:00" (en la hora del dueño, como when()). */
    private static function hour(string $at): string
    {
        return (self::$zones ? CarbonImmutable::parse($at, self::$zones[0])->setTimezone(self::$zones[1]) : CarbonImmutable::parse($at))->format('G:i');
    }

    private static function join(array $parts, string $and = ' y '): string
    {
        $last = array_pop($parts);

        return $parts ? implode(', ', $parts) . $and . $last : (string) $last;
    }
}
