<?php

namespace App\Services\Meta\Analysis;

use App\Services\Meta\Apply\ApplyRules;
use App\Services\Meta\CampaignNameTargets;
use App\Services\Meta\Decisions\Rules\AdRules;
use App\Services\Meta\Products\AngleRest;
use App\Services\Meta\Decisions\Rules\CampaignRules;
use App\Services\Meta\Decisions\Rules\ProductWorth;
use App\Services\Meta\Queue\ForecastRules;
use App\Services\Meta\Upload\UploadRules;

/**
 * La lista de lo más urgente a lo menos urgente del análisis de la mañana (Etapa 5, paso 3a), en PHP puro. La arman las
 * reglas, no la IA: así el orden y los montos son siempre los del dueño. Como decidió él (2026-10-30), primero lo que está
 * en el break-even o encima y todavía se puede salvar, después los ganadores que se pueden escalar y después el resto;
 * dentro de cada grupo, la urgencia del producto (U1 a U5) y el dinero en riesgo. "Mantener" y "Esperar" no van: quedan
 * en el detalle de cada producto.
 *
 * `.82` (dueño, 2026-11-02: "mucho más intuitivo… que cada cosa tenga una lógica y un porqué"): cada punto es una sola
 * cosa que hacer en Ads Manager, en una frase con los montos exactos (`title`), su porqué en una línea (`why`), el detalle
 * para "¿Por qué?" (`detail`) y su grupo en la pantalla (`group`: frenar pérdidas, arreglar, crecer o un aviso, que no es
 * de Ads Manager). Suma los creativos que hay que apagar: los perdedores (en todas las ciudades) y los que pierden en una
 * ciudad (ahí). Como un juego (dueño: "que todo tenga la lógica y la usabilidad de un juego"): cada punto es una misión,
 * "hecho" o "no estoy de acuerdo" la resuelven (`tally`) y `money` dice cuánto presupuesto por día mueve (lo que se baja o
 * se pausa y lo que se sube; apagar creativos no cuenta: con CBO, Meta pasa esa plata a los otros anuncios).
 *
 * `.83` (dueño: "debo poder saber en 3 segundos qué es lo que debo hacer"): cada misión dice dónde (`where`: el nombre corto
 * del producto y la ciudad), qué (`title`: una frase corta que empieza con el verbo) y cómo (`steps`: 2 a 4 pasos en Ads
 * Manager con el nombre exacto de la campaña, los anuncios, el batch y el monto; los nombres van entre « »).
 *
 * `.87` (dueño, 2026-11-03): una misión siempre se puede hacer hoy: si depende de algo que no llegó ("cuando llegue un
 * batch"), es un aviso y no cuenta para la racha. Una campaña prendida nunca con menos de 2 batches vivos, y lo que se
 * lanza sale de la banca de esa ciudad: también un batch que ya salió en otra ciudad (se duplica su ad set).
 *
 * `.89` (dueño, 2026-11-03): lo que llega a la banca durante el día y una ciudad necesita ya, se agrega como misión al
 * análisis de hoy (`launchReady`); un encargo atrasado es una misión para presionar al editor líder (`late`).
 *
 * `.123` (dueño, 2026-11-09: "solo un cambio grande a la vez"): entre C y BE, mientras se espera a ver si el último cambio
 * devolvió la campaña a C, no se lanza otro batch (solo si quedan menos de 2 vivos); y devolver la última subida
 * (`step_down`) es una misión de "Arreglar".
 *
 * `.124` (dueño, 2026-11-09: "todos los batches nuevos los colocamos con un gasto mínimo… cuando ese batch ya se probó… se
 * procede a eliminar ese gasto mínimo"): cada misión que lanza un batch dice qué gasto mínimo ponerle a su ad set y pide
 * pegar los parámetros de URL en los anuncios nuevos (`copy`: el texto para copiar); y una misión de "Arreglar" por campaña
 * pide quitar el mínimo de los batches que ya se probaron (`min_spend`). No es un cambio grande: no espera las 24 horas.
 * `.130`: no del mejor (el de CPA más bajo en 7 días) ni de los que venden en la C o debajo.
 *
 * `.125` (dueño, 2026-11-09: "sí debemos establecer un límite para soltar producto"; "nunca podemos permitirnos perder dinero
 * sin una razón buena justificada"): un producto en pausa con una campaña prendida es una misión de apagarla (`product_off`);
 * el producto entero 14 días sin dejar dinero es una misión para decidir (`drop_product`), nunca automática; y si los datos
 * de Meta son viejos, se avisa (`stale`).
 *
 * `.126` (dueño, 2026-11-09: "pesa más ganar en dólares, la ganancia siempre va a pesar más"): cada misión de una ciudad dice
 * lo que dejó en 3 días (compras de Meta × BE − gasto), y las de subir salen ordenadas: primero la que más deja.
 *
 * `.137` (dueño, 2026-11-11: "que el sistema me avise cuando una campaña en una ciudad está activa pero la ciudad no tiene
 * stock. Debe salir en mis análisis de Meta todos los días hasta que lo solucione"): una misión de frenar pérdidas por cada
 * una (`stock_out`), con las dos salidas: mandar stock o pausar la campaña.
 */
final class UrgentList
{
    /** Qué tan urgente es cada cosa (menos es más urgente). */
    public const SEVERITY = [
        'pause_city' => 1, 'not_sold' => 1, 'product_off' => 1, 'stock_out' => 1, 'stock_waiting' => 1, 'stop_creatives' => 1,
        'decrease' => 2, 'undo_raise' => 2, 'intervene' => 2, 'tracking' => 2, 'late_urgent' => 2, 'drop_product' => 2, 'worth_bad' => 2,
        'hold_prune' => 3, 'step_down' => 3, 'few_batches' => 3, 'min_spend' => 3, 'rename' => 3, 'late_batch' => 3, 'launch_ready' => 3, 'no_city' => 3, 'no_be' => 3,
        'scale' => 4, 'launch_test' => 4, 'relaunch' => 4, 'new_product_late' => 4, 'price_down' => 4, 'revive' => 4,
        'revive_score' => 5, 'alarm' => 5, 'names' => 5, 'cooldown' => 5, 'angle_rest' => 5, 'left_city' => 5, 'stale' => 5, 'lesson' => 5, 'watch' => 5,
        'price' => 6,
    ];

    /** `.82`: en qué grupo de la pantalla va cada cosa. */
    public const GROUP = [
        'pause_city' => 'frenar', 'not_sold' => 'frenar', 'product_off' => 'frenar', 'drop_product' => 'frenar', 'worth_bad' => 'frenar', 'stop_creatives' => 'frenar', 'decrease' => 'frenar', 'undo_raise' => 'frenar',
        'intervene' => 'arreglar', 'tracking' => 'arreglar', 'hold_prune' => 'arreglar', 'step_down' => 'arreglar', 'few_batches' => 'arreglar', 'min_spend' => 'arreglar', 'rename' => 'arreglar',
        'late_urgent' => 'arreglar', 'late_batch' => 'arreglar', 'launch_ready' => 'arreglar', 'no_city' => 'arreglar', 'no_be' => 'arreglar',
        'scale' => 'crecer', 'launch_test' => 'crecer', 'relaunch' => 'crecer', 'new_product_late' => 'crecer', 'price_down' => 'crecer', 'revive' => 'crecer',
        'stock_out' => 'frenar', 'stock_waiting' => 'aviso', 'alarm' => 'aviso', 'price' => 'aviso', 'names' => 'aviso', 'cooldown' => 'aviso', 'angle_rest' => 'aviso', 'left_city' => 'aviso', 'stale' => 'aviso', 'lesson' => 'aviso',
        'watch' => 'aviso', 'revive_score' => 'aviso',
    ];

    /** Cuántos nombres de creativos caben en la línea del porqué. */
    private const LABELS_IN_WHY = 4;

    /** `.83`: cuántos nombres de anuncios caben en un paso (los demás, en "¿Por qué?"). */
    private const NAMES_IN_STEP = 8;

    /** `.87`: las ciudades que piden creativos: su misión ya lanza los batches que hagan falta. */
    private const FEEDS = ['hold_prune', 'intervene'];

    /** `.87`: las ciudades que se pausan o se prenden con sus propios batches (`.117`): ahí no se lanzan aparte. */
    private const NO_BATCHES = ['pause_city', 'not_sold', 'product_off', 'relaunch', 'left_city'];

    /** `.87`: el mínimo de batches vivos en una campaña prendida (dueño: "por lo menos montar dos batch"). */
    public const MIN_LIVE = 2;

    /**
     * @param list<array> $facts AnalysisFacts::build
     * @return list<array{key: string, product_id: int, product: string, city: ?string, kind: string, label: string, text: string, tone: string, urgency: ?string, severity: int, group: string, title: string, why: ?string, detail: list<string>, money: ?array{cut: ?float, add: ?float}}>
     */
    public static function build(array $facts, array $late = [], ?string $leader = null, array $tests = [], array $names = [], array $wrong = []): array
    {
        // .89: los encargos atrasados, para presionar al editor líder
        $items = self::late($late, $leader);
        foreach ($facts as $p) {
            $base = ['product_id' => $p['product_id'], 'product' => $p['product'], 'urgency' => $p['urgency']['label'] ?? null,
                '_level' => $p['urgency']['level'] ?? 9, '_risk' => (float) ($p['money_at_risk'] ?? 0)];
            $name = $p['product'];
            $short = self::short($name);
            $kinds = [];
            $campaigns = [];
            $ids = []; // .191: las campañas de cada ciudad, para apagar desde la misión con «Aprobar»
            foreach ($p['cities'] as $c) {
                $kinds[(string) $c['city']] = self::kind($c['action']);
                $campaigns[(string) $c['city']] ??= $c['campaign'] ?? null;
                $ids[(string) $c['city']][] = (string) $c['campaign_meta_id'];
            }

            // .82: qué creativos apagar. Los perdedores, en todas las ciudades; los que pierden en una ciudad, ahí (salvo
            // que esa ciudad se pause entera)
            $stopAll = $p['stop_all'] ?? [];
            $stopCity = [];
            foreach ($p['stop_by_city'] ?? [] as $city => $labels) {
                $labels = array_values(array_diff($labels, $stopAll));
                if ($labels && !in_array($kinds[(string) $city] ?? null, ['pause_city', 'not_sold'], true)) {
                    $stopCity[(string) $city] = $labels;
                }
            }
            if ($stopAll) {
                $items[] = $base + self::stop($p, null, $stopAll, null, array_merge(...array_values($ids ?: [[]])));
            }
            foreach ($stopCity as $city => $labels) {
                $items[] = $base + self::stop($p, $city, $labels, $campaigns[$city] ?? null, $ids[$city] ?? []);
            }
            // .152: 3 días malos, pero su semana deja plata: no se apagan, se vigilan (salvo que la ciudad se pause entera)
            foreach ($p['watch_by_city'] ?? [] as $city => $list) {
                if (!in_array($kinds[(string) $city] ?? null, ['pause_city', 'not_sold'], true)) {
                    $items[] = $base + self::watch((int) $p['product_id'], $short, (string) $city, $list);
                }
            }

            foreach ($p['cities'] as $c) {
                $a = $c['action'];
                $kind = self::kind($a);
                $n = $c['numbers'] ?? null;
                // .188: en liquidación, cada ciudad va con sus reglas (con unidades de sobra, las de siempre)
                $mode = ($n['mode'] ?? null) ?: ($p['mode'] ?? 'normal');
                // .87: los batches que hay que lanzar aquí (mínimo 2 vivos) y cuáles, de la banca de esta ciudad
                // .123: tampoco mientras se espera a ver si el último cambio la devolvió a C
                $need = self::need($kind, $n, $mode, self::holds($a));
                $launch = array_slice(self::offers($n), 0, $need);
                if ($need > 0 && !in_array($kind, self::FEEDS, true)) {
                    $items[] = $base + self::few($p['product_id'], $c, $n, $launch, $short);
                }
                // .111: lo que espera las 24 horas de tu regla (subir, bajar o pausar) es un aviso con la hora
                if ($kind === 'wait' && ($cool = $a['cooldown'] ?? null)) {
                    $items[] = $base + ['key' => "{$p['product_id']}:{$c['campaign_meta_id']}:cooldown", 'city' => $c['city'], 'kind' => 'cooldown',
                        'label' => $a['label'], 'text' => trim($a['reading'] . ' ' . ($a['proposal'] ?? '')), 'tone' => 'default',
                        'where' => $short . ($c['city'] ? " · {$c['city']}" : ''), 'title' => self::cooling($cool), 'steps' => [], 'batches' => [],
                        'why' => self::cooledBy($cool), 'detail' => array_values(array_filter([...self::numbers($n), $a['reading'], $a['proposal']]))];
                }
                // .124: los batches que ya se probaron y siguen con gasto mínimo (no donde la campaña se pausa ni en un producto en pausa).
                // meta-ads-5 (la versión del botón Aprobar, .238): tampoco el día que se baja al mínimo con mínimos que no caben: van dentro
                // de esa misión («Primero quita el gasto mínimo de…»)
                if (($n['mins']['off'] ?? []) && !in_array($kind, ['pause_city', 'not_sold', 'product_off'], true) && !in_array($mode, ['paused', 'abandoned'], true)
                    && empty($n['floor_mins']['off'])) {
                    $items[] = $base + self::minSpend((int) $p['product_id'], $c, $n, $short);
                }
                // .166: revivir un ganador que descansa, solo si la ciudad no tiene otro cambio grande hoy (mantener o podar, sin lanzar)
                if (($n['revive'] ?? null) && in_array($kind, ['hold', 'hold_prune'], true) && $need === 0) {
                    $items[] = $base + self::revive((int) $p['product_id'], $c, $n['revive'], $short);
                }
                if (!isset(self::SEVERITY[$kind])) {
                    continue; // mantener, esperar, nada: van en el detalle
                }
                $mission = self::mission($kind, $a, $n, $c['campaign'] ?? null, $c['city'], $short, isset($stopCity[(string) $c['city']]), $mode, $kind === 'relaunch' ? self::offers($n) : $launch);
                // .87: nada que hacer hoy en Ads Manager (no hay qué podar ni qué lanzar): un aviso, no una misión
                $wait = $mission['title'] === null;
                if ($wait && $mode === 'liquidation') {
                    continue; // en liquidación no entran creativos: si no hay qué podar, es mantener
                }
                $prune = $n['prune'] ?? [];
                // .233 (meta-ads-3): la ciudad que espera su batch urgente: «Tu día en Meta Ads» le pone al día el aviso con el pedido
                // real (BatchAsks::live). Revisión de la .233: todas las que esperan (no solo el pedido de hoy), con lo que leyó el
                // análisis (ask_was), para que también se vea si se volvió a pedir o si lo descartaste. La «Pausa» del tope, no
                $ld = $a['ladder'] ?? [];
                $ask = !empty($ld['await']) && $kind !== 'pause_city';
                $was = match (true) {
                    ($ld['blocked'] ?? null) !== null => 'blocked:' . $ld['blocked'],
                    ($ld['asked'] ?? null) !== null => 'asked:' . $ld['asked'],
                    default => 'new',
                };
                // .126: las de subir, primero la que más deja
                $items[] = ['_gain' => $kind === 'scale' ? (float) ($n['gain3'] ?? 0) : 0.0] + $base + ['key' => "{$p['product_id']}:{$c['campaign_meta_id']}:{$kind}", 'city' => $c['city'], 'kind' => $kind,
                    'label' => $a['label'], 'text' => trim($a['reading'] . ' ' . ($a['proposal'] ?? '')), 'tone' => $a['tone'],
                    'where' => $short . ($c['city'] ? " · {$c['city']}" : ''), 'title' => $wait ? self::waiting($kind, $n, $a['cooldown'] ?? null, $a['ladder'] ?? null) : $mission['title'],
                    'steps' => $wait ? [] : $mission['steps'], 'batches' => $wait ? [] : $mission['batches'],
                    'copy' => $wait ? null : $mission['copy'],
                    // .155: los de la banca que el sistema puede subir solo a esta campaña (prender una campaña, no)
                    'upload' => $wait || $kind === 'relaunch' ? [] : self::uploads($mission['batches'], (string) $c['campaign_meta_id'], self::newMin($c['campaign'] ?? null, $n)),
                    // .190: lo que el sistema cambia solo en Meta si el dueño lo aprueba (subir, bajar o devolver la subida)
                    'budget' => self::budget($kind, $a, (string) $c['campaign_meta_id'], $wait, $n),
                    // .191: lo que «Aprobar y apagar en Meta» apaga solo (la campaña, o los anuncios que se podan)
                    'turn_off' => self::turnOff($kind, (string) $c['campaign_meta_id'], $n, $wait || isset($stopCity[(string) $c['city']])),
                    // .192: los batches de otra ciudad que el sistema duplica solo aquí (prender una campaña, no)
                    'duplicate' => $wait || $kind === 'relaunch' ? [] : self::duplicates($launch, (string) $c['campaign_meta_id'], self::newMin($c['campaign'] ?? null, $n)),
                    'why' => self::why($kind, $a, $n),
                    'detail' => array_values(array_filter([...($wait ? [] : $mission['lines']), ...self::numbers($n), $a['reading'], $a['proposal'], ...$c['notes'], ...$c['budget_notes'],
                        count($prune) > self::NAMES_IN_STEP ? 'Todos los anuncios a apagar: ' . CreativeCalls::join($prune) . '.' : null, self::liveLine($n), self::creativesLine($n)])),
                    'money' => self::money($kind, $a, $n)] + ($wait ? ['group' => 'aviso'] : [])
                    + ($ask ? ['ask' => (string) $c['campaign_meta_id'], 'ask_days' => (int) ($ld['days'] ?? 0), 'ask_was' => $was] : []);
            }
            foreach ($p['alarms'] as $t) {
                if (str_contains($t, 'sigue activa')) {
                    continue; // .137: ya es su misión (stock_out)
                }
                $kind = match (true) {
                    str_starts_with($t, 'Tracking') => 'tracking',
                    str_contains($t, 'esperando stock') => 'stock_waiting',
                    default => 'alarm',
                };
                // .101: "55 pedidos esperando stock en Distrito Capital" de título; lo gastado y qué hacer, en el porqué
                $waiting = $kind === 'stock_waiting' ? explode(': ', $t, 2) : null;
                $items[] = $base + ['key' => "{$p['product_id']}:alarm:" . substr(md5($t), 0, 10), 'city' => null, 'kind' => $kind,
                    'label' => $kind === 'tracking' ? 'Tracking' : 'Stock', 'text' => $t, 'tone' => $kind === 'alarm' ? 'warning' : 'error',
                    'where' => $short, 'title' => match ($kind) { 'tracking' => 'Revisa el píxel', 'stock_waiting' => $waiting[0], default => $t },
                    'steps' => $kind === 'tracking' ? ['Abre el Administrador de eventos de Meta.', 'Revisa que el píxel y la API de conversiones estén recibiendo las compras.'] : [],
                    'why' => match ($kind) { 'tracking' => self::firstSentence(preg_replace('/^Tracking:\s*/u', '', $t)), 'stock_waiting' => $waiting[1] ?? null, default => null },
                    'detail' => in_array($kind, ['tracking', 'stock_waiting'], true) ? [$t] : []];
            }
            // .137: campañas prendidas en una ciudad sin unidades
            foreach ($p['stock_out'] ?? [] as $o) {
                $items[] = $base + self::stockOut((int) $p['product_id'], $o, array_column($p['cities'], 'campaign', 'campaign_meta_id')[$o['campaign_meta_id']] ?? null, $short);
            }
            // .139: el producto salió Malo por su efectividad: sus encargos nuevos esperan a que el dueño decida
            if ($p['worth_bad'] ?? null) {
                $items[] = $base + self::worthBad((int) $p['product_id'], $short, $p['worth_bad']);
            }
            // .140: un producto Bueno con mucho espacio debajo de su C: bajar el precio un escalón
            if ($p['price_down'] ?? null) {
                $items[] = $base + self::priceDown((int) $p['product_id'], $p['product'], $short, $p['price_down']);
            }
            // .125: el producto entero lleva 14 días sin dejar dinero: lo decide el dueño
            if ($p['drop'] ?? null) {
                $items[] = $base + self::drop((int) $p['product_id'], $short, $p['drop']);
            }
            // .117: se quedó sin ninguna ciudad prendida
            if ($p['no_city'] ?? null) {
                $items[] = $base + self::noCity((int) $p['product_id'], $short, $p['no_city']);
            }
            // .120: campañas con C y sin BE: deciden con uno estimado hasta que ponga el real
            if ($noBe = array_values(array_filter($p['cities'], fn ($c) => !empty($c['numbers']['be_estimated'])))) {
                $items[] = $base + self::noBe((int) $p['product_id'], $short, $noBe);
            }
            // .116: un ángulo que descansa: qué perdió y qué sigue
            foreach ($p['rests'] ?? [] as $r) {
                $next = ($p['next_angle'] ?? null) ? "El próximo encargo será de {$p['next_angle']}." : 'Ya no quedan ángulos en la ficha: te llegará una propuesta a tu calendario.';
                $text = "El ángulo {$r['angle']} descansa " . AngleRest::untilText($r['until']) . ': perdieron sus últimos ' . count($r['codes']) . ' batches (' . AngleRest::codesText($r['codes']) . "). {$next}";
                $items[] = $base + ['key' => "{$p['product_id']}:rest:{$r['angle']}", 'city' => null, 'kind' => 'angle_rest', 'label' => 'Ángulo en descanso', 'text' => $text, 'tone' => 'warning',
                    'where' => $short, 'title' => $text, 'steps' => [], 'why' => null, 'detail' => []];
            }
            if ($p['price_watch']) {
                $items[] = $base + ['key' => "{$p['product_id']}:price_watch", 'city' => null, 'kind' => 'price', 'label' => 'Precio',
                    'text' => $p['price_watch'], 'tone' => str_contains($p['price_watch'], 'volver') ? 'warning' : 'info',
                    'where' => $short, 'title' => $p['price_watch'], 'steps' => [], 'why' => null, 'detail' => []];
            }
        }
        // .166: cómo van los ganadores revividos, contra los creativos nuevos (un aviso; a los 10 juzgados, si conviene)
        if ($score = self::reviveScore($facts)) {
            $items[] = $score;
        }
        foreach ($items as &$i) {
            // .87: una misión que hoy no se puede hacer es un aviso, y va con los avisos (no entre lo más urgente)
            $i['severity'] = isset($i['group']) && self::GROUP[$i['kind']] !== 'aviso' ? self::SEVERITY['alarm'] : self::SEVERITY[$i['kind']];
            $i['group'] ??= self::GROUP[$i['kind']];
            $i['money'] ??= null;
        }
        unset($i);
        usort($items, fn ($a, $b) => [$a['severity'], -($a['_gain'] ?? 0), $a['_level'], -$a['_risk'], $a['product'], (string) $a['city']]
            <=> [$b['severity'], -($b['_gain'] ?? 0), $b['_level'], -$b['_risk'], $b['product'], (string) $b['city']]);

        // .89: los testeos listos para lanzar (TestingLaunch), al final: van en "Crecer"
        return [...array_map(fn ($i) => array_diff_key($i, ['_level' => 1, '_risk' => 1, '_gain' => 1]), $items), ...array_map(fn ($t) => self::testLaunch($t), $tests),
            ...array_map(fn ($n) => self::names($n), $names), ...array_map(fn ($w) => self::rename($w), $wrong)];
    }

    /**
     * `.166` (dueño, 2026-11-20: "en dos semanas les hacemos una copia y los volvemos a activar a ver si vuelven a ser buenos"):
     * revivir un ganador que descansa en esta ciudad. En su mismo conjunto si ahí ya no queda nada prendido; si no, en un
     * conjunto nuevo (dueño: "Mixto"). Se juzga como un creativo nuevo; si vuelve a perder, ahí no se revive más.
     *
     * @param array $r Revival::candidate
     */
    private static function revive(int $productId, array $c, array $r, string $short): array
    {
        $same = $r['where'] === 'same';
        $title = "Revive {$r['label']}: lleva {$r['rest_days']} días descansando";
        $why = 'Fue ganador aquí: ' . AdRules::num($r['purchases']) . ' compras a ' . AdRules::money($r['cpa']) . ', debajo de ' . AdRules::money($r['limit'])
            . ' (la mitad entre tu C de ' . AdRules::money($r['c']) . ' y tu BE de ' . AdRules::money($r['be']) . ')';

        return ['key' => "{$productId}:{$c['campaign_meta_id']}:c{$r['creative_id']}:revive", 'city' => $c['city'], 'kind' => 'revive', 'label' => 'Revivir', 'tone' => 'success',
            // .192: lo que «Aprobar y revivir en Meta» usa: el anuncio que se duplica (con su mismo post) y dónde
            'revive_ad' => !empty($r['ad_id']) ? ['campaign' => (string) $c['campaign_meta_id'], 'ad' => (string) $r['ad_id'], 'adset' => (string) ($r['adset_id'] ?? ''),
                'where' => $r['where'], 'label' => $r['label']] : null,
            'text' => "{$title}. {$why}.", 'where' => $short . ($c['city'] ? " · {$c['city']}" : ''), 'title' => $title,
            'steps' => [
                self::open($c['campaign'] ?? null, $short, $c['city']),
                'En «Anuncios», busca ' . self::q($r['ad']) . ($r['adset'] ? ' del conjunto ' . self::q($r['adset']) : '') . ': está apagado.',
                $same ? 'Duplícalo en su mismo conjunto («Duplicar» › «Conjunto de anuncios original»): ahí ya no queda nada prendido.'
                    : 'Duplícalo en un conjunto nuevo («Duplicar» › «Nuevo conjunto de anuncios»): en su conjunto hay otros anuncios prendidos y no conviene moverles el aprendizaje.',
                'En la copia, en «Configuración del anuncio», elige «Usar publicación existente» y escoge la del anuncio original: así conserva sus comentarios y sus «me gusta».',
                $same ? 'Prende la copia' . ($r['adset_active'] ? '' : ' y el conjunto, que está apagado') . ', y publica.' : 'Prende el conjunto nuevo y la copia, y publica.',
                'No toques el presupuesto: se juzga como un creativo nuevo, con las reglas de siempre.',
            ],
            'why' => $why,
            'detail' => [
                'En su vida aquí gastó ' . AdRules::money($r['spend']) . ' y dejó ' . AdRules::money($r['gain']) . '. Su último gasto fue el ' . date('d/m', strtotime($r['last_spend'])) . '.',
                'Si vuelve a perder, aquí no se revive más. Con «No estoy de acuerdo», este creativo no se vuelve a proponer en esta ciudad.',
            ]];
    }

    /**
     * `.166`: cómo van los ganadores revividos de todos los productos, contra los creativos nuevos de los últimos 60 días. Sale
     * cuando ya hay uno juzgado; con los juzgados que pide la regla (10), dice si conviene seguir.
     */
    private static function reviveScore(array $facts): ?array
    {
        $t = ['won' => 0, 'lost' => 0, 'testing' => 0, 'new_won' => 0, 'new_lost' => 0];
        $measure = 10;
        $lines = [];
        foreach ($facts as $p) {
            foreach (array_keys($t) as $k) {
                $t[$k] += (int) ($p['revival_score'][$k] ?? 0);
            }
            $measure = (int) ($p['revival_score']['measure'] ?? $measure);
            foreach ($p['revivals'] ?? [] as $r) {
                $lines[] = self::short($p['product']) . ' · ' . $r['label'] . ($r['city'] ? " en {$r['city']}" : '') . ', revivido el ' . date('d/m', strtotime($r['since'])) . ': '
                    . ['won' => 'volvió a ganar', 'lost' => 'no volvió a ganar', 'testing' => 'todavía en test'][$r['result']] . '.';
            }
        }
        $done = $t['won'] + $t['lost'];
        if ($done === 0) {
            return null;
        }
        $rate = (int) round($t['won'] * 100 / $done);
        $newDone = $t['new_won'] + $t['new_lost'];
        $newRate = $newDone > 0 ? (int) round($t['new_won'] * 100 / $newDone) : null;
        $title = "Revividos: {$t['won']} de {$done} volvieron a ganar ({$rate} %)";
        $verdict = null;
        if ($done >= $measure && $newRate !== null) {
            $verdict = $rate >= $newRate ? 'conviene seguir reviviendo' : 'los creativos nuevos ganan más: revivir no conviene, dime si lo quitamos';
            $title .= ": {$verdict}";
        }

        return ['key' => 'revive_score', 'product_id' => 0, 'product' => 'Meta', 'urgency' => null, '_level' => 9, '_risk' => 0.0, 'city' => null,
            'kind' => 'revive_score', 'label' => 'Revividos', 'tone' => $verdict === null ? 'info' : ($rate >= $newRate ? 'success' : 'warning'),
            'text' => "{$title}.", 'where' => 'Meta', 'title' => $title, 'steps' => [],
            'why' => $newRate !== null ? "Creativos nuevos de los últimos 60 días: {$t['new_won']} de {$newDone} ganaron ({$newRate} %)" : null,
            'detail' => [...$lines, $done < $measure ? "Se decide con {$measure} revividos juzgados (van {$done})." : "Ya van {$done} juzgados."]];
    }

    /**
     * `.163` (dueño, 2026-11-19: en LegUp Caracas, el anuncio "C0181 CERV" del ad set B0128 ROD era el C0186 ROD y el sistema
     * sumaba sus resultados al C0181; eligió una misión "Corrige el nombre", con los pasos exactos): por campaña, los anuncios
     * prendidos con el código C de otro batch (NameCheck::mismatches) y qué nombre ponerles. Cambiar el nombre no toca nada
     * más del anuncio. Cuando se corrige, el próximo análisis ya no lo trae.
     *
     * @param array{campaign_meta_id: string, campaign: string, product_id: ?int, product: ?string, city: ?string, ads: list<array>, repeats: list<array>} $w
     */
    public static function rename(array $w): array
    {
        $short = self::short((string) ($w['product'] ?? $w['campaign']));
        $ads = $w['ads'];
        $repeats = $w['repeats'];
        $count = count($ads) + count($repeats);
        $code = fn (string $c) => preg_replace('/^(C\d+).*$/u', '$1', $c);
        $one = $count === 1 && $ads ? $ads[0] : null;
        $or = fn (array $xs) => count($xs) > 1 ? implode(', ', array_slice($xs, 0, -1)) . ' o ' . end($xs) : (string) ($xs[0] ?? '');
        $steps = [self::open($w['campaign'], $short, $w['city'] ?? null)];
        foreach ($ads as $a) {
            $find = 'En «Anuncios», busca ' . self::q($a['name']) . ' y elige el del ad set ' . self::q($a['adset']);
            $steps[] = match (true) {
                $a['suggest'] !== null => "{$find}. Toca «Editar», cámbiale el nombre a " . self::q($a['suggest']) . ' y publica.',
                $a['options'] !== [] => "{$find}. Mira su video y ponle el nombre que le toca: " . $or(array_map(fn ($x) => self::q($x), $a['options'])) . '. Publica.',
                default => "{$find}. Mira su video y ponle el código C de su pieza (está en Cola y banca). Publica.",
            };
        }
        foreach ($repeats as $r) {
            $steps[] = 'Busca ' . self::q($r['name']) . ': está prendido en los ad sets ' . CreativeCalls::join(array_map(fn ($x) => self::q($x), $r['adsets']))
                . '. Mira sus videos: deja ese nombre solo en el que es y ponle al otro el código C de su pieza (está en Cola y banca).';
        }
        $steps[] = 'Cambiar solo el nombre no toca el video, el presupuesto ni lo que Meta ya aprendió del anuncio.';

        return ['key' => "rename:{$w['campaign_meta_id']}:" . substr(md5(implode(',', [...array_column($ads, 'meta_id'), ...array_column($repeats, 'name')])), 0, 10),
            'product_id' => (int) ($w['product_id'] ?? 0), 'product' => (string) ($w['product'] ?? $w['campaign']), 'urgency' => null, 'city' => $w['city'] ?? null,
            'kind' => 'rename', 'label' => 'Nombre', 'tone' => 'warning',
            'text' => $one ? "{$one['name']} está en {$one['adset']}, pero {$code($one['code'])} es del batch {$one['belongs']}." : "{$count} anuncios con un nombre que no cuadra.",
            'where' => $short . (($w['city'] ?? null) ? " · {$w['city']}" : ''),
            'title' => match (true) {
                $one !== null && $one['suggest'] !== null => "Corrige el nombre: {$one['name']} de {$one['adset']} es {$one['suggest']}",
                $one !== null => "Corrige el nombre de {$one['name']} en {$one['adset']}",
                $count === 1 => "Corrige el nombre: {$repeats[0]['name']} está repetido",
                default => "Corrige el nombre de {$count} anuncios",
            },
            'steps' => $steps, 'batches' => [], 'copy' => null,
            'why' => $one ? "{$code($one['code'])} es del batch {$one['belongs']}: con ese nombre, sus resultados se suman a otro creativo"
                : 'Con esos nombres, sus resultados se suman a otro creativo',
            'detail' => [...array_map(fn ($a) => self::q($a['name']) . ' está en el ad set ' . self::q($a['adset']) . ', pero ' . $code($a['code']) . ' es una pieza del batch ' . self::q($a['belongs'])
                . '.' . ($a['options'] !== [] ? ' En ' . self::q($a['adset']) . (count($a['options']) === 1 ? ' falta ' : ' faltan ') . CreativeCalls::join(array_map(fn ($x) => self::q($x), $a['options'])) . '.' : ''), $ads),
                ...array_map(fn ($r) => self::q($r['name']) . ' está prendido en ' . count($r['adsets']) . ' ad sets de batches distintos: ' . CreativeCalls::join(array_map(fn ($x) => self::q($x), $r['adsets'])) . '.', $repeats),
                'El sistema reconoce cada creativo por su nombre: mientras no se corrija, mezcla sus números, su ángulo y lo que sabemos de él con los de otro creativo.',
                'Si al ver el video no es ese, ponle el código C de su pieza (está en Cola y banca). Cuando lo corrijas, en la próxima lectura de Meta sus resultados pasan a su creativo y esta misión ya no sale.'],
            'money' => null, 'severity' => self::SEVERITY['rename'], 'group' => self::GROUP['rename']];
    }

    /**
     * `.89` (dueño: "que el sistema siempre pueda saber de qué creativo, de qué batch y de qué campaña estamos hablando"):
     * un aviso por campaña con lo que el sistema no puede reconocer y qué nombre ponerle (NameCheck).
     *
     * @param array{campaign_meta_id: string, campaign: string, product_id: ?int, product: ?string, unclassified: bool, sets: list<string>, ads: list<string>} $n
     */
    public static function names(array $n): array
    {
        $list = fn (array $names) => CreativeCalls::join(array_map(fn ($x) => self::q($x), array_slice($names, 0, 3))) . (count($names) > 3 ? ' y ' . (count($names) - 3) . ' más' : '');
        $parts = array_values(array_filter([
            $n['unclassified'] ? 'no se reconoce la campaña: nómbrala «PRODUCTO | CIUDAD | CBO | fecha» (como «TERMAFIT | CCS | CBO | 03/11/2026») o clasifícala en Meta Ads › Configuración' : null,
            $n['sets'] ? (count($n['sets']) === 1 ? 'un ad set sin su número B (' : count($n['sets']) . ' ad sets sin su número B (') . $list($n['sets'])
                . '): ponle el nombre de su batch, «B#### ÁNGULO» (está en Cola y banca)' : null,
            $n['ads'] ? (count($n['ads']) === 1 ? 'un anuncio sin su código C (' : count($n['ads']) . ' anuncios sin su código C (') . $list($n['ads'])
                . '): ponle a cada uno el nombre de su pieza, «C#### ÁNGULO» (está en Cola y banca)' : null,
        ]));

        return ['key' => "names:{$n['campaign_meta_id']}", 'product_id' => (int) ($n['product_id'] ?? 0), 'product' => (string) ($n['product'] ?? $n['campaign']),
            'urgency' => null, 'city' => null, 'kind' => 'names', 'label' => 'Nombres', 'tone' => 'warning',
            'text' => ucfirst(implode('; ', $parts)) . '.', 'where' => self::q($n['campaign']), 'title' => 'Renombra en Meta: ' . implode('; ', $parts) . '.',
            'steps' => [], 'why' => 'Sin su nombre, el sistema no sabe de qué creativo, batch o campaña se trata', 'detail' => [], 'money' => null,
            'severity' => self::SEVERITY['names'], 'group' => self::GROUP['names']];
    }

    /**
     * `.89` (dueño, 2026-11-03: un producto nuevo, "3 juntos, en todas las ciudades"; uno que ya vende, "en todas sus
     * campañas activas"; "siempre se testea sin ni siquiera pedir la mercancía"): el testeo listo para lanzar, cuando sus
     * batches están todos en la banca. Antes, lo que falta para lanzarlo bien: el link de Shopify y su C.
     *
     * @param array $t TestingLaunch::ready
     */
    public static function testLaunch(array $t): array
    {
        $short = self::short($t['product']);
        $n = count($t['batches']);
        $codes = CreativeCalls::join(array_column($t['batches'], 'code'));
        // .89: con los nombres exactos de cada ad set y sus anuncios
        $upload = "crea los {$n} ad sets: " . implode('; ', array_map(fn ($b) => self::adsetWithAds((string) ($b['adset'] ?? $b['code']), $b['ads'] ?? []), $t['batches']))
            . ' (sus videos, aquí abajo).';
        // .124: el gasto mínimo de cada ad set nuevo y los parámetros de URL de sus anuncios
        $c = $t['target'] ?? null;
        $uploads = [];
        $create = null;
        if ($t['campaigns'] !== []) {
            // .155: cada batch del testeo en cada campaña del producto, con el gasto mínimo del CPA de su nombre (o tu C)
            foreach ($t['campaigns'] as $camp) {
                $cpa = CampaignNameTargets::parse($camp['name'] ?? null)['target_cpa'] ?? $c;
                array_push($uploads, ...self::uploads(array_map('strval', array_column($t['batches'], 'code')), $camp['meta_id'] ?? null, $cpa !== null ? [(float) $cpa, ''] : null));
            }
            $title = "Lanza los ángulos nuevos de {$short}: {$codes}";
            $why = "Ronda {$t['round']} del testeo: sus {$n} batches están listos en la banca";
            $mins = array_values(array_unique(array_filter(array_map(fn ($x) => CampaignNameTargets::parse($x['name'] ?? null)['target_cpa'] ?? null, $t['campaigns']))));
            $steps = ['En cada campaña de ' . $short . ' (' . CreativeCalls::join(array_map(fn ($c) => self::q($c['name']), $t['campaigns'])) . '), ' . $upload,
                'No toques los anuncios que ya están: los batches del testeo van en sus propios ad sets.',
                ...self::newAdSteps($n, count($mins) === 1 ? [(float) $mins[0], 'el CPA del nombre de la campaña'] : ($mins === [] && $c ? [(float) $c, 'tu C'] : null))];
        } else {
            $title = "Lanza el testeo de {$short}: {$codes}";
            $why = "Producto nuevo: sus {$n} batches del testeo están listos en la banca";
            $steps = array_values(array_filter([
                $t['linked'] ? null : "Antes: pásale a tu asistente el link de {$short} en Shopify (así sus pedidos se suman a {$short}).",
                $c ? null : "Antes: pon el CPA de referencia de {$short} en Meta Ads › Productos y objetivos (sin él no se puede juzgar el testeo).",
                // .118: primero la landing
                ($t['landing_pending'] ?? false) ? "Antes: termina la landing de {$short} y márcala en la misión de producto nuevo." : null,
                $t['cities'] ? 'Crea una campaña CBO en cada ciudad, con estos nombres: '
                    . CreativeCalls::join(array_map(fn ($city) => self::q(\App\Services\Meta\Naming::campaign($t['product'], $city, $t['date'] ?? 'today')), $t['cities'])) . '.'
                    : 'Crea una campaña CBO en cada ciudad donde vendes, con el nombre ' . self::q(\App\Services\Meta\Naming::product($t['product']) . ' | CIUDAD | CBO | '
                        . date('d/m/Y', strtotime($t['date'] ?? 'today'))) . ' (CIUDAD: CCS, CBOBO, MCAY, RDV…).',
                'En cada una, ' . $upload,
                $c ? 'Presupuesto de arranque por campaña: entre ' . AdRules::money($c * $n * $t['min']) . ' y ' . AdRules::money($c * $n * $t['max'])
                    . " por día (tu regla: C × {$n} batches × " . AdRules::num($t['min']) . ' a ' . AdRules::num($t['max']) . ').' : null,
                ...self::newAdSteps($n, $c ? [(float) $c, 'tu CPA de referencia'] : null),
            ]));
            // .193: lo que necesita «Aprobar» para montar las campañas solo (MetaNewCampaigns)
            $create = $t['cities'] ? ['product_id' => $t['product_id'], 'product' => $t['product'], 'cities' => array_values($t['cities']),
                'date' => $t['date'] ?? null, 'min' => $c !== null ? (float) $c : null, 'mult' => (float) $t['min'],
                'budget' => $c !== null ? round($c * $n * $t['min'], 2) : null, 'batches' => array_values(array_map('strval', array_column($t['batches'], 'code'))),
                'linked' => (bool) $t['linked'], 'landing_pending' => (bool) ($t['landing_pending'] ?? false)] : null;
        }

        return ['key' => "{$t['product_id']}:test:{$t['round']}", 'product_id' => $t['product_id'], 'product' => $t['product'], 'urgency' => null,
            'city' => null, 'kind' => 'launch_test', 'label' => 'Testeo', 'tone' => 'success', 'text' => "{$why}.", 'where' => $short,
            'title' => $title, 'steps' => $steps, 'batches' => array_values(array_map('strval', array_column($t['batches'], 'code'))), 'copy' => self::urlTags(), 'why' => $why,
            'upload' => $uploads, 'new_campaigns' => $create,
            'detail' => [], 'money' => null, 'severity' => self::SEVERITY['launch_test'], 'group' => self::GROUP['launch_test']];
    }

    /**
     * `.82`: las misiones de un análisis (lo que no es un aviso) y cuántas están resueltas: "hecho" o "no estoy de acuerdo"
     * (el dueño decidió no hacerlo: nunca se traba). Sirve para la racha y para el calendario.
     *
     * @return array{tasks: int, resolved: int}
     */
    public static function tally(array $urgent, array $marks): array
    {
        $tasks = array_filter($urgent, fn ($u) => ($u['group'] ?? self::GROUP[$u['kind']] ?? 'aviso') !== 'aviso');

        return ['tasks' => count($tasks), 'resolved' => count(array_filter($tasks, fn ($u) => in_array($marks[$u['key']]['status'] ?? null, ['done', 'disagree'], true)))];
    }

    /** `.82`: cuánto presupuesto por día mueve la tarea: lo que se baja o se pausa (cut) y lo que se sube (add). */
    /**
     * `.191`: lo que se apaga solo en Meta si el dueño lo aprueba: la campaña entera (pausar la ciudad, no se vende ahí, el
     * producto en pausa) o los anuncios que se podan al intervenir o mantener y podar (con sus números de Meta). Si no, null.
     */
    private static function turnOff(string $kind, string $campaign, ?array $n, bool $skipPrune): ?array
    {
        if ($campaign === '') {
            return null;
        }
        if (in_array($kind, ['pause_city', 'not_sold', 'product_off'], true)) {
            return ['type' => 'campaign', 'campaign' => $campaign];
        }
        $ads = array_values(array_filter(array_map(fn ($a) => $a['id'] ?? null, $n['prune_ads'] ?? [])));

        return !$skipPrune && in_array($kind, ['intervene', 'hold_prune'], true) && $ads ? ['type' => 'ads', 'campaign' => $campaign, 'ads' => $ads] : null;
    }

    /**
     * `.190`: la campaña y de cuánto a cuánto, en las misiones de presupuesto que se pueden aprobar; si no, null. meta-ads-5 (la
     * versión del botón Aprobar, .238): al bajar al mínimo, los gastos mínimos que «Aprobar» quita antes (MetaDecisions::floorMins).
     */
    private static function budget(string $kind, array $a, string $campaign, bool $wait, ?array $n = null): ?array
    {
        $from = (float) ($a['from'] ?? 0);
        $to = (float) ($a['to'] ?? 0);
        if ($wait || $campaign === '' || !in_array($kind, ApplyRules::KINDS, true) || $from <= 0 || $to <= 0) {
            return null;
        }
        // .220: bajar al mínimo antes de pausar (la única bajada de más de un 20 % de una vez)
        $floor = !empty($a['floor']) && $to < $from;
        $mins = $floor ? array_map(fn ($o) => ['id' => (string) $o['id'], 'adset' => (string) $o['adset'], 'min' => (float) $o['min']], $n['floor_mins']['off'] ?? []) : [];

        return ['campaign' => $campaign, 'from' => round($from, 2), 'to' => round($to, 2)] + ($floor ? ['floor' => true] : []) + ($mins ? ['mins' => $mins] : []);
    }

    private static function money(string $kind, array $a, ?array $n): ?array
    {
        $from = $a['from'] ?? null;
        $to = $a['to'] ?? null;
        $budget = $from ?? ($n['budget'] ?? null);

        return match (true) {
            $kind === 'scale' && $from && $to => ['cut' => null, 'add' => round($to - $from, 2)],
            in_array($kind, ['decrease', 'step_down', 'undo_raise'], true) && $from && $to => ['cut' => round($from - $to, 2), 'add' => null],
            in_array($kind, ['pause_city', 'product_off'], true) && $budget => ['cut' => round((float) $budget, 2), 'add' => null],
            $kind === 'relaunch' && $to => ['cut' => null, 'add' => round((float) $to, 2)],
            default => null,
        };
    }

    /** La clase de cosa que pide la regla de una ciudad ("No se vende aquí" es pausarla; `.125`: "Producto en pausa", también). */
    private static function kind(array $a): string
    {
        return $a['key'] !== 'none' ? $a['key'] : (['No se vende aquí' => 'not_sold', 'Producto en pausa' => 'product_off'][$a['label']] ?? 'none');
    }

    /**
     * `.152` (dueño, 2026-11-17): los creativos que la regla habría apagado en una ciudad, pero que no se tocan: un aviso para
     * vigilarlos. `.187` (dueño, 2026-11-28: "si el creativo está en BE pero la campaña está saludable… no se debe tocar"): están
     * en el BE, pero la campaña va bien. Si la campaña deja de estar sana, al día siguiente salen en "Apagar creativos".
     *
     * @param list<array{label: string, text: string}> $list
     */
    private static function watch(int $productId, string $short, string $city, array $list): array
    {
        $labels = array_column($list, 'label');
        $names = CreativeCalls::join($labels);
        // En la lista de avisos se ve solo esta línea (con el producto y la ciudad delante): que diga el porqué
        $title = count($labels) === 1 ? "Vigila {$labels[0]}: está en el BE, pero la campaña va bien (no lo apagues)"
            : 'Vigila ' . count($labels) . ' creativos: están en el BE, pero la campaña va bien (no los apagues)';

        return ['key' => "{$productId}:watch:" . substr(md5($city . '|' . implode(',', $labels)), 0, 10), 'city' => $city, 'kind' => 'watch', 'label' => 'Vigilar',
            'text' => "{$names}: en el BE en {$city}, pero la campaña va bien.", 'tone' => 'info', 'where' => $short . ' · ' . $city, 'title' => $title,
            'steps' => [], 'why' => count($labels) === 1 ? 'Está en el BE, pero la campaña va bien' : 'Están en el BE, pero la campaña va bien',
            'detail' => array_map(fn ($w) => "{$w['label']}: {$w['text']}", $list)];
    }

    /** `.82`: apagar creativos: los perdedores en todas las ciudades ($city null) o los que pierden en una ciudad. */
    private static function stop(array $p, ?string $city, array $labels, ?string $campaign, array $campaignIds = []): array
    {
        $count = count($labels);
        $where = $city ? " en {$city}" : ' en todas las ciudades';
        $short = self::short($p['product']);
        $names = CreativeCalls::join(array_map(fn ($l) => self::q($l), $labels));
        $shown = array_slice($labels, 0, self::LABELS_IN_WHY);
        $more = $count - count($shown);
        // .156: por qué se apaga cada uno, con sus números y tu regla en palabras (los análisis de antes no lo traen)
        $whys = $city ? ($p['stop_why'][$city] ?? []) : ($p['stop_all_why'] ?? []);
        $one = $count === 1 ? ($whys[$labels[0]] ?? null) : null;
        // Sus números: en esa ciudad o, si pierde en todas, su lectura (solo los 12 que más gastaron están en el análisis)
        $lines = [];
        foreach ($labels as $label) {
            if (isset($whys[$label])) {
                array_push($lines, ...$whys[$label]['lines']);
                continue;
            }
            $cr = collect($p['creatives'] ?? [])->first(fn ($x) => (string) $x['label'] === $label);
            $there = $cr && $city ? collect($cr['cities'] ?? [])->first(fn ($x) => ($x['city'] ?? null) === $city) : null;
            $lines[] = match (true) {
                $there !== null && ($there['data'] ?? '') !== '' => "{$label} en {$city}: {$there['data']}",
                $cr !== null && !$city => "{$label}: {$cr['reading']}",
                default => $label,
            };
        }

        return ['key' => "{$p['product_id']}:stop:" . substr(md5(($city ?? '*') . '|' . implode(',', $labels)), 0, 10), 'city' => $city,
            'kind' => 'stop_creatives', 'label' => 'Apagar creativos', 'tone' => 'error',
            // .191: lo que «Aprobar y apagar en Meta» apaga: los anuncios prendidos de estos creativos en estas campañas
            'turn_off' => $campaignIds ? ['type' => 'creatives', 'product_id' => (int) $p['product_id'], 'campaigns' => array_values(array_unique($campaignIds)), 'labels' => $labels] : null,
            'text' => 'Apagar' . $where . ': ' . CreativeCalls::join($labels) . ($city ? ' (ahí pierden).' : ' (pierden con tus reglas).'),
            'where' => $short . ' · ' . ($city ?? 'todas las ciudades'),
            'title' => $city ? ($count === 1 ? "Apaga {$labels[0]}: aquí pierde" : "Apaga {$count} creativos que aquí pierden")
                : ($count === 1 ? "Apaga {$labels[0]} en todas las campañas" : "Apaga {$count} creativos perdedores en todas las campañas"),
            'steps' => $city ? [self::open($campaign, $short, $city), "Apaga los anuncios de {$names} (búscalos por nombre).", 'En las otras ciudades no los toques.']
                : [$count === 1 ? 'En el buscador de Ads Manager, escribe ' . self::q($labels[0]) . '.' : "En el buscador de Ads Manager, busca cada uno: {$names}.",
                    "Apaga todos sus anuncios activos, en todas las campañas de {$short}."],
            'why' => $one !== null ? $one['short'] : ($count === 1 ? '' : implode(', ', $shown) . ($more > 0 ? " y {$more} más" : '') . ' · ')
                . ($city ? ($count === 1 ? 'ahí pierde' : 'ahí pierden') : ($count === 1 ? 'es perdedor con tus reglas' : 'son perdedores con tus reglas')),
            // .156: con un solo creativo, lo de las otras ciudades dice dónde sigue prendido (o que queda apagado del todo)
            'detail' => [...$lines, $city && $one !== null && ($one['others'] ?? null) !== null ? $one['others']
                : ($city ? ($count === 1 ? 'Apágalo' : 'Apágalos') . " solo en {$city}: en las otras ciudades no " . ($count === 1 ? 'lo' : 'los') . ' toques.'
                    : ($count === 1 ? 'Apágalo' : 'Apágalos') . ' en todas las ciudades donde ' . ($count === 1 ? 'esté activo.' : 'estén activos.'))]];
    }

    /**
     * `.83`: qué hacer en una frase corta que empieza con el verbo (sin el producto ni la ciudad: van en `where`) y cómo, en
     * pasos de Ads Manager con los nombres exactos.
     *
     * @return array{title: string, steps: list<string>, batches: list<string>, copy: ?array{label: string, text: string}}
     */
    private static function mission(string $kind, array $a, ?array $n, ?string $campaign, ?string $city, string $short, bool $stopHere, string $mode, array $launch = []): array
    {
        $from = $a['from'] ?? null;
        $to = $a['to'] ?? null;
        $open = self::open($campaign, $short, $city);
        $prune = $stopHere ? [] : ($n['prune'] ?? []);
        $count = count($prune);
        $losing = $count === 1 ? '1 anuncio que pierde' : "{$count} anuncios que pierden";
        $costly = $count === 1 ? '1 anuncio caro' : "{$count} anuncios caros";
        // .163: cada anuncio con lo suyo (los análisis de antes solo traen los nombres); si otro prendido se llama igual, cuál
        $ads = in_array($kind, ['intervene', 'hold_prune'], true) && count($n['prune_ads'] ?? []) === $count ? array_slice($n['prune_ads'] ?? [], 0, self::NAMES_IN_STEP) : [];
        $keep = self::keep($ads);
        $shown = $ads ? array_map(fn ($a) => self::q($a['name']) . ($a['twins'] ? ' del ad set ' . self::q((string) $a['adset']) . ' (gastó ' . AdRules::money($a['spend3']) . ' en 3 días)' : ''), $ads)
            : array_map(fn ($x) => self::q($x), array_slice($prune, 0, self::NAMES_IN_STEP));
        $off = $count ? 'Apaga ' . CreativeCalls::join($shown)
            . ($count > self::NAMES_IN_STEP ? ' y ' . ($count - self::NAMES_IN_STEP) . ' más (todos en «¿Por qué?»)' : '') . '.' : null;
        $leave = array_values(array_unique(array_filter(array_map(fn ($a, $k) => match (count($k)) {
            0 => null,
            1 => 'No apagues el otro ' . self::q($a['name']) . ', el del ad set ' . self::q($k[0]) . ': ese se queda prendido.',
            default => 'No apagues los otros ' . self::q($a['name']) . ', los de los ad sets ' . CreativeCalls::join(array_map(fn ($x) => self::q($x), $k)) . ': esos se quedan prendidos.',
        }, $ads, $keep))));
        $lines = $ads ? array_merge(...array_map(fn ($a, $k) => StopWhy::ad($a, $city, $k), $ads, $keep)) : [];
        // .87: qué lanzar (de la banca o duplicado de otra ciudad); si no hay nada, la misión no lo pide ("cuando llegue")
        $go = $launch ? CreativeCalls::join(array_column($launch, 'code')) : null;
        $launchSteps = self::launchSteps($launch, self::newMin($campaign, $n));
        $pct = $from && $to ? ' (' . ($to > $from ? '+' : '−') . AdRules::num(abs(round(($to / $from - 1) * 100))) . ' %)' : '';
        $switchOff = ['Apágala con el interruptor de la izquierda.'];

        [$title, $steps] = match ($kind) {
            'scale' => [$to ? 'Sube el presupuesto a ' . AdRules::money($to) . ' por día' : 'Sube el presupuesto',
                [$open, $from && $to ? 'Cambia el presupuesto diario de ' . AdRules::money($from) . ' a ' . AdRules::money($to) . "{$pct}." : (string) $a['proposal']]],
            'decrease' => [$to ? 'Baja el presupuesto a ' . AdRules::money($to) . ' por día' : 'Baja el presupuesto',
                [$open, $from && $to ? 'Cambia el presupuesto diario de ' . AdRules::money($from) . ' a ' . AdRules::money($to) . "{$pct}." : (string) $a['proposal']]],
            // .123: entre C y BE, con el batch nuevo no volvió a C: se devuelve la última subida
            'step_down' => [$to ? 'Devuelve la última subida: baja el presupuesto a ' . AdRules::money($to) . ' por día' : 'Devuelve la última subida',
                [$open, $from && $to ? 'Cambia el presupuesto diario de ' . AdRules::money($from) . ' a ' . AdRules::money($to) . "{$pct}." : (string) $a['proposal'],
                    'No lances batches hoy: un cambio grande a la vez.']],
            // .144: la subida no aguantó: se devuelve
            'undo_raise' => [$to ? 'Devuelve la subida: baja el presupuesto a ' . AdRules::money($to) . ' por día' : 'Devuelve la subida',
                [$open, $from && $to ? 'Cambia el presupuesto diario de ' . AdRules::money($from) . ' a ' . AdRules::money($to) . "{$pct}." : (string) $a['proposal'],
                    'No lances batches hoy: un cambio grande a la vez.']],
            // .125: si es por los 14 días sin dejar dinero, lo dice
            'pause_city' => [match (true) {
                // .233, el tope de «Reglas»: el batch urgente no se pudo pedir en esos días y no dejó dinero (revisión de la .233: los
                // días cerrados de verdad, que pasan del tope si la pausa no se aplicó)
                ($a['blocked_cap'] ?? null) !== null => 'Pausa la campaña: ' . (int) ($a['blocked_cap']['closed'] ?? $a['blocked_cap']['days']) . ' días sin poder pedir su batch y sin dejar dinero',
                ($a['chronic'] ?? null) !== null => "Pausa la campaña: {$a['chronic']['days']} días sin dejar dinero",
                // .145: el producto es Malo y aquí pierde
                ($a['worth'] ?? null) !== null => 'Pausa la campaña: el producto es Malo y aquí pierde',
                default => 'Pausa la campaña',
            }, [$open, ...$switchOff]],
            'not_sold' => ['Pausa la campaña: ahí no se vende', [$open, ...$switchOff]],
            // .125: el producto está en pausa o abandonado y la campaña sigue gastando
            'product_off' => ['Pausa la campaña: el producto está en pausa', [$open, ...$switchOff]],
            // .117: se prende solo con los batches nuevos
            'relaunch' => ["Prende esta campaña con {$go}", [$open, 'Deja apagados los ad sets y los anuncios que ya estaban: esta vez solo van estos ' . count($launch) . '.', ...$launchSteps,
                'Pon el presupuesto de arranque entre ' . AdRules::money((float) $to) . ' y ' . AdRules::money((float) $from) . ' por día (tu regla: C × ' . count($launch) . ' batches × 2,5 a 3).', 'Prende la campaña.']],
            'left_city' => ['Te recomiendo dejar el producto aquí: volvió a perder con batches nuevos. Lo decides tú', []],
            'intervene' => [match (true) {
                $count && $go => "Apaga {$losing} y lanza {$go}",
                $count > 0 => "Apaga {$losing}",
                $go !== null => "Lanza {$go}",
                default => null,
            }, array_values(array_filter([$open, $off, ...$leave, ...$launchSteps, 'No toques el presupuesto hoy.']))],
            'hold_prune' => $mode === 'liquidation'
                ? [$count ? 'Deja solo los anuncios que no pierden' : null, array_values(array_filter([$open, $off, ...$leave]))]
                : [match (true) {
                    $count && $go => "Apaga {$costly} y lanza {$go}",
                    $count > 0 => "Apaga {$costly}",
                    $go !== null => "Lanza {$go}",
                    default => null,
                }, array_values(array_filter([$open, $off, ...$leave, ...$launchSteps]))],
            default => [(string) $a['label'], array_values(array_filter([$open, $a['proposal'] ?? null]))],
        };

        // meta-ads-5 (la versión del botón Aprobar, .238): al bajar al mínimo con gastos mínimos que no caben en $25, primero se quitan
        if ($kind === 'decrease' && !empty($a['floor']) && ($fm = $n['floor_mins'] ?? null) && ($fm['off'] ?? [])) {
            array_splice($steps, 1, 0, [self::floorStep($fm)]);
            $lines = [...self::floorLines($fm), ...$lines];
        }

        // .102: los de la banca que lanza (podar e intervenir; en liquidación no entran creativos)
        $batches = (in_array($kind, self::FEEDS, true) || $kind === 'relaunch') && $mode !== 'liquidation' ? self::bankCodes($launch) : [];

        // .124: los parámetros de URL para copiar, si la misión lanza algo
        $launches = $launch !== [] && (in_array($kind, self::FEEDS, true) && $mode !== 'liquidation' || $kind === 'relaunch');

        return ['title' => $title, 'steps' => array_values(array_filter($steps, fn ($s) => $s !== '')), 'batches' => $batches, 'copy' => $launches ? self::urlTags() : null,
            'lines' => $lines];
    }

    /**
     * `.163`: de cada anuncio que se apaga, los ad sets de los que se llaman igual y siguen prendidos sin apagarse (los que
     * también se apagan no cuentan).
     *
     * @param list<array> $ads MetaDecisions::pruneAd
     * @return list<list<string>>
     */
    private static function keep(array $ads): array
    {
        return array_map(function ($a) use ($ads) {
            $same = array_column(array_filter($ads, fn ($b) => mb_strtolower(trim($b['name'])) === mb_strtolower(trim($a['name']))), 'adset');

            return array_values(array_diff($a['twins'] ?? [], array_filter($same)));
        }, $ads);
    }

    /**
     * `.87`: cuántos batches lanzar en una ciudad. Una campaña prendida nunca con menos de 2 batches vivos (dueño: "para
     * darle un poco más de chance al algoritmo y que el presupuesto… no le pegue tan fuerte a ese batch nuevo"); si la
     * ciudad pide creativos (podar o intervenir), por lo menos 1. Nada en liquidación ni donde se pausa. Los análisis de
     * antes de la .87 no traen los vivos: solo el de la banca, como antes.
     */
    public static function need(string $kind, ?array $n, string $mode, bool $cooling = false): int
    {
        if ($n === null || $mode === 'liquidation' || in_array($kind, self::NO_BATCHES, true)) {
            return 0;
        }
        $live = $n['live'] ?? null;
        // .111: en las 24 horas después de un cambio grande, un batch solo si quedan menos de 2 vivos
        if (in_array($kind, self::FEEDS, true) && !$cooling) {
            // .220: con pocos anuncios corriendo, la escalera pide más de uno
            return max(1, (int) ($n['launch_min'] ?? 0), self::MIN_LIVE - (int) ($live ?? self::MIN_LIVE));
        }
        // .188: también si a la ciudad le quedan menos creativos prendidos que tu mínimo (variedad para Meta), cuando se mantiene sin
        // otro cambio grande: no mientras se espera a ver cómo resultó uno, ni con una subida que todavía se mide, sin stock o si
        // hoy se revive un ganador (eso ya le suma un creativo)
        $few = !$cooling && $kind === 'hold' && empty($n['raise_waiting']) && empty($n['stock_issue']) && empty($n['revive']) && self::fewCreatives($n) ? 1 : 0;

        return max($few, $live === null ? 0 : max(0, self::MIN_LIVE - (int) $live));
    }

    /** `.188`: a la ciudad le quedan menos creativos prendidos que tu mínimo (`min_live_creatives`), sin contar lo que se apaga hoy. */
    public static function fewCreatives(?array $n): bool
    {
        return isset($n['live_creatives'], $n['min_creatives']) && (int) $n['min_creatives'] > 0 && (int) $n['live_creatives'] < (int) $n['min_creatives'];
    }

    /** `.188`: "Quedan solo 2 creativos prendidos". */
    private static function creatives(int $n): string
    {
        return $n === 0 ? 'No queda ningún creativo prendido' : ($n === 1 ? 'Queda 1 solo creativo prendido' : "Quedan solo {$n} creativos prendidos");
    }

    /** `.188`: los creativos prendidos de la ciudad, para "¿Por qué?" (solo si son menos que tu mínimo). */
    private static function creativesLine(?array $n): ?string
    {
        return self::fewCreatives($n) ? self::creatives((int) $n['live_creatives']) . ' aquí (sin contar lo que apagas hoy). Tu regla: nunca menos de '
            . (int) $n['min_creatives'] . ', para que Meta tenga variedad.' : null;
    }

    /**
     * `.123`: la ciudad espera a ver cómo resultó su último cambio grande: las 24 horas de la `.111` o, entre C y BE, los días
     * cerrados después de un batch o de devolver una subida. Mientras tanto no se lanza otro batch (salvo menos de 2 vivos).
     */
    public static function holds(array $action): bool
    {
        return isset($action['cooldown']) || !empty($action['ladder']['hold']);
    }

    /** `.87`: lo que puede lanzar la ciudad, en orden; los análisis de antes solo traían el primero de la banca. */
    private static function offers(?array $n): array
    {
        return $n['offers'] ?? (($n['bank'] ?? null) ? [['code' => (string) $n['bank'], 'how' => 'bank']] : []);
    }

    /**
     * `.87`: cómo lanzar cada batch: el de la banca, o duplicar el ad set de la ciudad donde ya salió. `.124`: y dos pasos
     * más: el gasto mínimo de cada ad set nuevo ($min: [monto, de dónde sale]) y los parámetros de URL de sus anuncios.
     *
     * @return list<string>
     */
    private static function launchSteps(array $launch, ?array $min = null): array
    {
        if ($launch === []) {
            return [];
        }
        // .89: con los nombres exactos (el ad set y sus anuncios), para que todos hablen de lo mismo
        return [...array_map(fn ($o) => match (true) {
            ($o['how'] ?? 'bank') === 'copy' => 'Duplica el ad set ' . self::q((string) $o['adset']) . ' de '
                . (($o['campaign'] ?? null) ? 'la campaña ' . self::q($o['campaign']) : ($o['city'] ?? 'la otra ciudad'))
                . ' en esta campaña, con el mismo nombre (sin « - Copia»)' . (($o['city'] ?? null) && ($o['verdict'] ?? null) ? " (en {$o['city']}: " . mb_strtolower($o['verdict']) . ')' : '') . '.',
            !empty($o['adset']) => 'Crea el ad set ' . self::adsetWithAds($o['adset'], $o['ads'] ?? []) . ' (sus videos, aquí abajo).',
            default => 'Lanza el batch ' . self::q((string) $o['code']) . ' de la banca (sus videos, aquí abajo).',
        }, $launch), ...self::newAdSteps(count($launch), $min)];
    }

    /**
     * `.124` (dueño, 2026-11-09: "todos los batches nuevos los colocamos con un gasto mínimo de 4 o de 5 dólares, dependiendo de
     * cuál es el CPA con el que nosotros estamos creando esta campaña. Es decir, el CPA, el nombre de la campaña"; y los
     * parámetros de URL, "sí, en los anuncios nuevos"): los dos pasos que cierran cada lanzamiento.
     *
     * @param ?array{0: float, 1: string} $min el monto y de dónde sale
     * @return list<string>
     */
    private static function newAdSteps(int $sets, ?array $min): array
    {
        $each = $sets === 1 ? 'al ad set nuevo' : 'a cada ad set nuevo';

        return [
            $min ? "Ponle {$each} un gasto mínimo diario de " . AdRules::money($min[0]) . " ({$min[1]}). Va solo mientras se prueba."
                : "Ponle {$each} un gasto mínimo diario igual al CPA del nombre de su campaña (o a tu C, si no lo trae). Va solo mientras se prueba.",
            'En cada anuncio nuevo, abre «Seguimiento» y pega los parámetros de URL (botón «Copiar parámetros», aquí abajo).',
        ];
    }

    /** `.124`: el gasto mínimo de un batch nuevo: el CPA del nombre de la campaña o, si no lo trae, la C de esa ciudad. @return ?array{0: float, 1: string} */
    private static function newMin(?string $campaign, ?array $n): ?array
    {
        if (($name = CampaignNameTargets::parse($campaign)['target_cpa'] ?? null) !== null) {
            return [(float) $name, 'el CPA del nombre de la campaña'];
        }

        return ($n['c'] ?? null) ? [(float) $n['c'], 'tu C aquí'] : null;
    }

    /**
     * meta-ads-5 (la versión del botón Aprobar, .238): el paso de quitar los gastos mínimos que no caben al bajar al mínimo, con
     * sus nombres y montos (MetaDecisions::floorMins). @param array{to: float, off: list<array{adset: string, min: float}>} $fm
     */
    private static function floorStep(array $fm): string
    {
        $off = $fm['off'];
        $same = count(array_unique(array_map(fn ($o) => (string) $o['min'], $off))) === 1;
        $names = CreativeCalls::join(array_map(fn ($o) => self::q($o['adset']) . ($same && count($off) > 1 ? '' : ' (' . AdRules::money($o['min']) . ')'), $off));

        return "Primero quita el gasto mínimo de {$names}" . ($same && count($off) > 1 ? ' (' . AdRules::money($off[0]['min']) . ' cada uno)' : '')
            . ': en ' . (count($off) === 1 ? 'ese conjunto' : 'cada conjunto') . ', «Presupuesto y calendario» › «Límites de gasto del conjunto de anuncios», borra '
            . 'el mínimo diario y publica. Sin eso, Meta no deja bajar a ' . AdRules::money($fm['to']) . '.';
    }

    /** meta-ads-5: por qué se quitan esos gastos mínimos, cada uno con su porqué, y cuáles se quedan (para «¿Por qué?»). */
    private static function floorLines(array $fm): array
    {
        $gone = round(array_sum(array_column($fm['off'], 'min')), 2);
        $stay = $fm['stay'] ?? [];

        return array_values(array_filter([
            'Los gastos mínimos de sus conjuntos prendidos suman ' . AdRules::money($fm['total']) . ' por día: con ' . AdRules::money($fm['to']) . ' no caben. Se quitan '
                . AdRules::money($gone) . ' y quedan ' . AdRules::money($fm['left']) . '.',
            ...array_map(fn ($o) => self::q($o['adset']) . ': mínimo ' . AdRules::money($o['min']) . " · {$o['why']}.", $fm['off']),
            $stay ? (count($stay) === 1 ? 'Se queda con su mínimo: ' : 'Se quedan con su mínimo: ') . CreativeCalls::join(array_map(fn ($o) => self::q($o['adset']), $stay)) . '.' : null,
            'Quitar un gasto mínimo no es un cambio grande: no frena la bajada.',
        ]));
    }

    /** `.124`: los parámetros de URL de un anuncio nuevo (los de la `.53`: dicen de qué anuncio viene cada pedido). */
    public static function urlTags(): array
    {
        return ['label' => 'Copiar parámetros', 'text' => UploadRules::urlTags(null)];
    }

    /**
     * `.124` (dueño, 2026-11-09: "cuando un batch ya deja de estar en estatus de testeo, debe quitarse el gasto mínimo del
     * batch… para darle más libertad a Meta"): los batches vivos de una campaña que ya se probaron y siguen con gasto mínimo.
     * `.130` (dueño, 2026-11-10: "para asegurarnos de no empeorar el rendimiento"): solo los que no son el mejor y no venden en
     * la C; el mejor y los que venden en la C se quedan con su mínimo, y la misión lo dice.
     */
    private static function minSpend(int $productId, array $c, array $n, string $short): array
    {
        $off = $n['mins']['off'];
        $keep = $n['mins']['keep'] ?? [];
        $stays = $n['mins']['stays'] ?? [];
        $cpaOf = fn (array $o) => ($o['cpa'] ?? null) !== null ? AdRules::money($o['cpa']) . ' por compra en 7 días' . (($n['c'] ?? null) ? ', encima de tu C (' . AdRules::money($n['c']) . ')' : '')
            : 'sin compras en 7 días';
        $count = count($off);
        $total = array_sum(array_column($off, 'min'));
        $same = count(array_unique(array_map(fn ($o) => (string) $o['min'], $off))) === 1;
        $names = CreativeCalls::join(array_map(fn ($o) => self::q($o['adset']) . ($same ? '' : ' (' . AdRules::money($o['min']) . ')'), $off));
        $budget = ($n['budget'] ?? null) ? ' de ' . AdRules::money($n['budget']) : '';

        $setIds = array_values(array_filter(array_map(fn ($o) => $o['id'] ?? null, $off)));

        return ['key' => "{$productId}:{$c['campaign_meta_id']}:min_spend", 'city' => $c['city'], 'kind' => 'min_spend', 'label' => 'Gasto mínimo', 'tone' => 'info',
            // .191: «Aprobar y quitar en Meta» pone en 0 el mínimo de estos ad sets (así lo quita Meta)
            'turn_off' => count($setIds) === count($off) && $setIds ? ['type' => 'min_spend', 'campaign' => (string) $c['campaign_meta_id'], 'adsets' => $setIds] : null,
            'text' => 'Quitar el gasto mínimo de ' . CreativeCalls::join(array_column($off, 'adset')) . ': ya se ' . ($count === 1 ? 'probó y no vende en tu C.' : 'probaron y no venden en tu C.'),
            'where' => $short . ($c['city'] ? " · {$c['city']}" : ''),
            'title' => $count === 1 ? "Quita el gasto mínimo de {$off[0]['adset']}: ya se probó y no vende en tu C" : "Quita el gasto mínimo de {$count} batches que ya se probaron y no venden en tu C",
            'steps' => array_values(array_filter([
                self::open($c['campaign'] ?? null, $short, $c['city']),
                ($count === 1 ? 'Edita el conjunto de anuncios ' : 'Edita cada uno de estos conjuntos de anuncios: ') . $names . '.',
                'En «Presupuesto y calendario» › «Límites de gasto del conjunto de anuncios», borra el mínimo diario' . ($same ? ' (' . AdRules::money($off[0]['min']) . ')' : '') . ' y publica.',
                $stays ? 'Deja el mínimo de ' . CreativeCalls::join(array_map(fn ($o) => self::q($o['adset']), $stays)) . ': '
                    . (count($stays) === 1 ? ($stays[0]['best'] ? 'es el mejor de la ciudad.' : 'vende en tu C.') : 'el mejor y los que venden en tu C no se tocan.') : null,
                $keep ? 'No toques el de ' . CreativeCalls::join(array_map(fn ($o) => self::q($o['adset']), $keep)) . ': todavía se ' . (count($keep) === 1 ? 'prueba.' : 'prueban.') : null,
            ])),
            'batches' => [],
            'why' => AdRules::money($total) . "{$budget} por día " . ($count === 1 ? 'está amarrado a un batch que ya se probó y no vende en tu C' : 'están amarrados a batches que ya se probaron y no venden en tu C'),
            'detail' => [...array_map(fn ($o) => "{$o['adset']}: mínimo " . AdRules::money($o['min']) . " por día · {$o['why']} · " . $cpaOf($o) . '.', $off),
                ...array_map(fn ($o) => "Se queda: {$o['adset']} · {$o['why']}.", $stays),
                'Tu regla: el gasto mínimo es solo mientras el batch se prueba, y no se quita del mejor (el de CPA más bajo en 7 días) ni de los que venden en tu C o debajo, para no empeorar el rendimiento. Sin él, Meta pasa esa plata a los que más venden.',
                'No es un cambio grande: no hace falta esperar 24 horas.'],
            'money' => null];
    }

    /**
     * `.102` (dueño, 2026-11-04: "cuando me diga para lanzar un batch, me debería dejar descargar los creativos desde esa
     * misma ventana"): los batches de la banca que lanza una misión, para bajar sus videos ahí mismo. Duplicar el ad set
     * de otra ciudad no se baja: ya está en Meta.
     *
     * @return list<string>
     */
    private static function bankCodes(array $launch): array
    {
        return array_values(array_unique(array_map(fn ($o) => (string) $o['code'], array_filter($launch, fn ($o) => ($o['how'] ?? 'bank') !== 'copy'))));
    }

    /**
     * `.155` (dueño, 2026-11-17: "yo le doy un botón de aprobar y él los suba automáticamente en meta ads… los batch se suben
     * obviamente en las cuentas publicitarias y en las campañas que ya están rodando ese producto en la ciudad
     * correspondiente"): lo que "Aprobar y subir" sube de una misión: cada batch de la banca en la campaña de la misión, con el
     * gasto mínimo de la `.124`. Duplicar el ad set de otra ciudad sigue a mano (`.156`).
     *
     * @param list<string> $codes los batches de la banca (bankCodes)
     * @param ?array{0: float, 1: string} $min
     * @return list<array{code: string, campaign: string, min: ?float}>
     */
    /**
     * `.192`: los batches que se duplican de otra ciudad que el sistema puede montar solo: el ad set de allá (sus anuncios, con
     * sus mismos posts) en un ad set nuevo de esta campaña, copiado de uno de aquí para que conserve su ubicación.
     *
     * @return list<array{code: string, adset: string, name: string, from: string, campaign: string, min: ?float}>
     */
    public static function duplicates(array $launch, ?string $campaignMetaId, ?array $min): array
    {
        if ($campaignMetaId === null || $campaignMetaId === '') {
            return [];
        }

        return array_values(array_map(fn ($o) => ['code' => (string) $o['code'], 'adset' => (string) $o['adset_id'], 'name' => (string) ($o['adset'] ?? ''),
            'from' => (string) ($o['from_campaign'] ?? ''), 'campaign' => $campaignMetaId, 'min' => isset($min[0]) ? round((float) $min[0], 2) : null],
            array_filter($launch, fn ($o) => ($o['how'] ?? 'bank') === 'copy' && !empty($o['adset_id']))));
    }

    public static function uploads(array $codes, ?string $campaignMetaId, ?array $min): array
    {
        if ($campaignMetaId === null || $campaignMetaId === '') {
            return [];
        }

        return array_values(array_map(fn ($code) => ['code' => (string) $code, 'campaign' => $campaignMetaId, 'min' => isset($min[0]) ? round((float) $min[0], 2) : null], $codes));
    }

    /** `.89`: "«B0110 POSP» con los anuncios «C0457 POSP», «C0458 POSP» y «C0459 POSP»". */
    private static function adsetWithAds(string $adset, array $ads): string
    {
        return self::q($adset) . ($ads ? ' con ' . (count($ads) === 1 ? 'el anuncio ' : 'los anuncios ') . CreativeCalls::join(array_map(fn ($a) => self::q($a), $ads)) : '');
    }

    /**
     * `.87`: una ciudad que no pide creativos (subir, mantener, esperar o bajar) pero con menos de 2 batches vivos: lanzar
     * los que falten de su banca o, si no hay, un aviso.
     */
    private static function few(int $productId, array $c, array $n, array $launch, string $short): array
    {
        $live = (int) $n['live'];
        $go = CreativeCalls::join(array_column($launch, 'code'));
        $budget = ($n['budget'] ?? null) ? AdRules::money($n['budget']) . ' por día' : 'el presupuesto';
        // .188: con 2 batches vivos o más, lo que falta son creativos
        $state = $live >= self::MIN_LIVE && self::fewCreatives($n) ? self::creatives((int) $n['live_creatives']) : self::alive($live);

        return ['key' => "{$productId}:{$c['campaign_meta_id']}:few_batches", 'city' => $c['city'], 'kind' => 'few_batches', 'label' => 'Batches vivos',
            'text' => $state . ' en esta campaña.', 'tone' => 'warning', 'where' => $short . ($c['city'] ? " · {$c['city']}" : ''),
            'title' => match (true) {
                $launch === [] => $state . ' y no hay más en la banca',
                $live === 1 && count($launch) === 1 => "Lanza 1 batch más: {$go}",
                default => "Lanza {$go}",
            },
            'steps' => $launch ? [self::open($c['campaign'] ?? null, $short, $c['city']), ...self::launchSteps($launch, self::newMin($c['campaign'] ?? null, $n))] : [],
            'batches' => self::bankCodes($launch), 'copy' => $launch ? self::urlTags() : null,
            'upload' => self::uploads(self::bankCodes($launch), (string) $c['campaign_meta_id'], self::newMin($c['campaign'] ?? null, $n)), // .155
            'duplicate' => self::duplicates($launch, (string) $c['campaign_meta_id'], self::newMin($c['campaign'] ?? null, $n)), // .192
            'why' => match (true) {
                $live === 0 => 'No queda ningún batch vivo: la campaña no tiene anuncios que mostrar',
                $live < self::MIN_LIVE => "Solo queda 1 batch vivo: {$budget} cae todo en él; con 2, Meta reparte",
                default => "{$state}: con tan pocos, Meta no tiene variedad para elegir",
            },
            'detail' => array_values(array_filter([self::liveLine($n), self::creativesLine($n), $launch === [] ? 'Cuando haya un batch en la banca, te sale como misión.' : null])),
            'money' => null] + ($launch === [] ? ['group' => 'aviso'] : []);
    }

    /**
     * `.125` (dueño, 2026-11-09: "sí debemos establecer un límite para soltar producto, dependiendo de su CPA y si hicimos
     * cambios y no mejoró"): el producto entero lleva 14 días sin dejar dinero, con batches nuevos en ese tiempo. Es una
     * decisión suya: el sistema no pausa nada solo, y con "No estoy de acuerdo" no se le vuelve a preguntar en esos días.
     *
     * @param array{days: int, spend: float, purchases: float, profit: float, batches: int, cities: list<array>} $d
     */
    private static function drop(int $productId, string $short, array $d): array
    {
        $left = $d['profit'] < 0 ? 'dejó −' . AdRules::money(abs($d['profit'])) : 'no dejó nada';
        $why = "En {$d['days']} días gastó " . AdRules::money($d['spend']) . " y {$left}, con " . ($d['batches'] === 1 ? '1 batch nuevo' : "{$d['batches']} batches nuevos");

        return ['key' => "{$productId}:drop_product", 'city' => null, 'kind' => 'drop_product', 'label' => 'Soltar el producto', 'tone' => 'error', 'text' => "{$why}.", 'where' => $short,
            'title' => "Decide si sueltas {$short}: {$d['days']} días sin dejar dinero",
            'steps' => ["Si lo sueltas: dile a tu asistente «pausa {$short}». Después te sale la misión de apagar sus campañas.",
                "Si le das otra oportunidad: dile a tu asistente «pon {$short} en testeo»: se piden batches de ángulos nuevos.",
                "Si prefieres esperar: toca «No estoy de acuerdo» y no te lo vuelvo a preguntar en {$d['days']} días."],
            'why' => $why,
            'detail' => [...array_map(fn ($c) => ($c['city'] ?? 'Sin ciudad') . ': gastó ' . AdRules::money($c['spend']) . ' · ' . AdRules::num($c['purchases']) . ' compras'
                . ($c['purchases'] > 0 ? ' · ' . AdRules::money($c['spend'] / $c['purchases']) . ' por compra' : '') . ' · BE ' . AdRules::money($c['be']) . '.', $d['cities']),
                'Lo que dejó = compras de Meta × tu BE − gasto. El sistema no pausa nada solo: lo decides tú.'],
            'money' => null];
    }

    /**
     * `.139` (dueño, 2026-11-12: "si un producto tiene una efectividad muy baja, pues probablemente valga la pena ponerlo en
     * liquidación si tiene stock para terminar de venderlo, pero ya no vale la pena seguir ofreciéndolo y seguir lanzándole
     * creativos"): el producto salió Malo. Mientras decide no se piden encargos nuevos de él; con "No estoy de acuerdo", siguen
     * normal 14 días.
     */
    private static function worthBad(int $productId, string $short, array $w): array
    {
        $testing = ($w['phase'] ?? null) === 'testing';
        $why = $w['why'] . ' Tu línea: ' . AdRules::num($w['line']) . ' %' . ($w['early'] ? ' (con pocos pedidos, solo cuando está claramente mal)' : '') . '.';
        $steps = $w['stock'] > 0
            ? ["Si quieres terminar de vender lo que queda ({$w['stock']} unidades en sus ciudades): dile a tu asistente «pon {$short} en liquidación».",
                "Si no vale la pena ni eso: dile a tu asistente «abandona {$short}». Después te sale la misión de apagar sus campañas."]
            : ["No le quedan unidades en sus ciudades: dile a tu asistente «abandona {$short}». Después te sale la misión de apagar sus campañas."];
        $steps[] = 'Si quieres darle otra oportunidad: toca «No estoy de acuerdo» y sus encargos siguen normal ' . ProductWorth::DISMISS_DAYS . ' días.';

        return ['key' => "{$productId}:worth_bad", 'city' => null, 'kind' => 'worth_bad', 'label' => 'No vale la pena', 'tone' => 'error', 'text' => $why, 'where' => $short,
            'title' => "{$short}" . ($testing ? ' (en testeo)' : '') . ' no vale la pena: efectividad ' . AdRules::num($w['effectiveness']) . " % en sus últimos {$w['orders']} pedidos",
            'steps' => $steps,
            'why' => $why,
            'detail' => [...array_map(fn ($c) => ($c['city'] ?? 'Sin ciudad') . ': ' . $c['delivered'] . ' de ' . $c['orders'] . ' entregados ('
                . AdRules::num($c['orders'] > 0 ? round(100 * $c['delivered'] / $c['orders'], 1) : 0) . ' %).', $w['cities'] ?? []),
                'Efectividad = pedidos entregados ÷ pedidos que entraron' . (($w['since'] ?? null) ? ' desde el ' . date('d/m', strtotime($w['since'])) : '')
                . ', ya con tiempo de entregarse' . ($w['left_out'] > 0 ? "; no cuentan {$w['left_out']} que esperaron stock." : '.'),
                'Mientras decides, no se piden batches nuevos de este producto (lo que los editores ya están haciendo sigue) y sus ciudades frenan el gasto: si subiste hace poco, primero se devuelve la subida; la que pierde claramente se pausa; la que está entre C y BE, o apenas encima, baja 20 %; y ninguna sube.',
                'La ciudad con ' . (int) ($w['city_orders'] ?? 30) . ' pedidos o más que entrega el ' . AdRules::num($w['city_line'] ?? 45) . ' % o más sigue las reglas de siempre.'],
            'money' => null];
    }

    /**
     * `.140` (dueño, 2026-11-12: "si vemos que el CPA de Facebook objetivo es muy alto debido a que el porcentaje de efectividad
     * de ese producto es bueno… podemos bajarle un poco el precio al producto para tratar de ganar más volumen sin sacrificar
     * ni CPA ni rentabilidad"): un escalón, y el Historial de cambios dice en 7 días (ya entregados) si se gana más dinero.
     */
    private static function priceDown(int $productId, string $name, string $short, array $p): array
    {
        $to = AdRules::money($p['to']);
        $why = 'Tu CPA real de 14 días es ' . AdRules::money($p['cpa']) . ' y tu C es ' . AdRules::money($p['c']) . ": sobra {$p['room']} %. Con {$to} el C queda en ~"
            . AdRules::money($p['c_new']) . ", todavía {$p['room_new']} % encima de tu CPA.";

        return ['key' => "{$productId}:price_down", 'city' => null, 'kind' => 'price_down', 'label' => 'Bajar el precio', 'tone' => 'success', 'text' => $why, 'where' => $short,
            'title' => "Baja el precio de {$short} de " . AdRules::money($p['from']) . " a {$to}: se entrega bien y te sobra espacio en Meta",
            'steps' => ["En Shopify, cambia el precio de «{$name}» a {$to}.", "Si la landing o algún anuncio muestran el precio, cámbialo también ahí a {$to}.",
                'Nada más: el sistema lo anota solo en el Historial de cambios y te dice si con el precio nuevo ganas más dólares por día.',
                'Si no quieres bajarlo: toca «No estoy de acuerdo» y no te lo vuelvo a proponer en ' . ProductWorth::DISMISS_DAYS . ' días.'],
            'why' => $why,
            'detail' => array_values(array_filter([($p['effectiveness'] ?? null) !== null ? 'Efectividad ' . AdRules::num($p['effectiveness']) . " % en sus últimos {$p['orders']} pedidos: es un producto Bueno." : null,
                'Cada venta deja un poco menos, pero la idea es vender más y ganar más en total.',
                'Se compara 7 días antes con 7 días después, cuando esos pedidos ya se entregaron: si no ganas más dólares por día, el Historial te dice que vuelvas a '
                . AdRules::money($p['from']) . '.'])),
            'money' => null];
    }

    /**
     * `.125`: los datos de Meta son viejos (la última lectura fue hace más de $hours horas): un aviso, arriba de los demás,
     * para no decidir con números de ayer. PHP puro.
     */
    public static function stale(?string $last, string $now, float $hours): ?array
    {
        $ago = $last !== null ? (strtotime($now) - strtotime($last)) / 3600 : null;
        if ($ago !== null && $ago < $hours) {
            return null;
        }
        $text = $last === null ? 'Meta todavía no se ha leído nunca'
            : 'La última lectura de Meta fue hace ' . (int) floor($ago) . ' horas (el ' . date('d/m', strtotime($last)) . ' a las ' . date('H:i', strtotime($last)) . ', hora de Venezuela)';

        return ['key' => 'stale:' . date('Y-m-d', strtotime($now)), 'product_id' => 0, 'product' => 'Meta', 'urgency' => null, 'city' => null, 'kind' => 'stale', 'label' => 'Datos viejos',
            'tone' => 'warning', 'text' => "{$text}.", 'where' => 'Meta',
            'title' => "{$text}: estas misiones pueden estar hechas con números viejos. Revisa la conexión en Meta Ads › Configuración y vuelve a analizar",
            'steps' => [], 'why' => null, 'detail' => [], 'money' => null, 'severity' => self::SEVERITY['stale'], 'group' => self::GROUP['stale']];
    }

    /**
     * `.137`: la campaña sigue prendida y su ciudad no tiene unidades: mandar stock o pausarla (en liquidación no se repone:
     * solo pausarla). Cada análisis lo vuelve a mirar, así que sale cada día hasta que la ciudad tenga stock o la campaña esté
     * apagada. No dice cuánto presupuesto mueve: se resuelve igual mandando stock.
     *
     * @param array{campaign_meta_id: string, city: ?string, budget: ?float, spend3: float, liquidation: bool,
     *     waiting: ?array{orders: int, since: string, spent: float}, incoming: ?array{transit: int, purchase: int, at: ?string}} $o
     */
    public static function stockOut(int $productId, array $o, ?string $campaign, string $short): array
    {
        // el Resto de Venezuela no tiene agencia: sus encomiendas salen de las ciudades que las mandan
        $zone = $o['city'] === \App\Services\Orders\CourierZone::NAME;
        $pause = 'en Ads Manager, pausa la campaña' . ($campaign ? ' ' . self::q($campaign) : '') . '.';
        $title = $o['liquidation'] ? 'Se acabó el stock y la campaña sigue prendida: pausa la campaña' : 'Sin stock y la campaña sigue prendida: manda stock o pausa la campaña';
        $steps = $o['liquidation'] ? [ucfirst($pause)]
            : ['Si el stock llega pronto: mándalo a ' . ($zone ? 'una ciudad que manda encomiendas' : 'la agencia de ' . ($o['city'] ?? 'esa ciudad')) . ' y regístralo en Inventario.', "Si no: {$pause}"];
        $w = $o['waiting'];
        $in = $o['incoming'];
        $coming = $in ? array_filter([$in['transit'] > 0 ? "{$in['transit']} en traslado" : null, $in['purchase'] > 0 ? "{$in['purchase']} por recibir del proveedor"
            . ($in['at'] ? ' (llegan el ' . date('d/m', strtotime($in['at'])) . ')' : '') : null]) : [];
        $why = implode('; ', array_filter([
            $o['budget'] ? 'Gasta ' . AdRules::money($o['budget']) . ' por día' : ($o['spend3'] > 0 ? 'Gastó ' . AdRules::money($o['spend3']) . ' en 3 días' : 'Sigue prendida'),
            match (true) {
                $o['liquidation'] => 'en liquidación no se repone',
                $w !== null => ($w['orders'] === 1 ? '1 pedido espera' : "{$w['orders']} pedidos esperan") . ' stock desde el ' . date('d/m', strtotime($w['since'])),
                $zone => 'hoy no se le puede mandar a nadie del resto del país',
                default => 'los pedidos que entren se quedan esperando stock',
            },
            $coming && !$o['liquidation'] ? 'vienen ' . ($in['transit'] + $in['purchase']) . ' unidades' : null,
        ]));

        return ['key' => "{$productId}:{$o['campaign_meta_id']}:stock_out", 'city' => $o['city'], 'kind' => 'stock_out', 'label' => 'Sin stock', 'tone' => 'error',
            'text' => "{$title}.", 'where' => $short . ($o['city'] ? " · {$o['city']}" : ''), 'title' => $title, 'steps' => $steps, 'batches' => [], 'copy' => null,
            'why' => $why, 'detail' => array_values(array_filter([
                $w ? ($w['orders'] === 1 ? '1 pedido espera' : "{$w['orders']} pedidos esperan") . ' stock aquí desde el ' . date('d/m', strtotime($w['since']))
                    . ': la campaña gastó ' . AdRules::money($w['spent']) . ' desde entonces.' : null,
                $coming ? 'Viene en camino: ' . CreativeCalls::join(array_values($coming)) . '.' : null,
                'Sale cada día hasta que la ciudad tenga stock o la campaña esté apagada.',
            ])), 'money' => null];
    }

    /**
     * `.117`: el producto se quedó sin ninguna ciudad prendida y no alcanzan los batches para prender una. `.184`: o sí alcanzan,
     * pero no se prende solo (el dueño lo pudo haber dejado por malo): dejarlo, o "No estoy de acuerdo" y se prende una ciudad.
     */
    private static function noCity(int $productId, string $short, array $n): array
    {
        if ($n['have'] >= $n['need']) {
            $codes = $n['codes'] ?? [];
            $why = "Tiene {$n['need']} batches listos que nunca se publicaron" . ($codes ? ' (' . CreativeCalls::join($codes) . ')' : '') . ', pero no está prendido en ninguna ciudad';

            return ['key' => "{$productId}:no_city", 'city' => null, 'kind' => 'no_city', 'label' => 'Sin ciudades', 'tone' => 'warning', 'text' => "{$why}.", 'where' => $short,
                'title' => "{$short} no está prendido en ninguna ciudad: ¿lo dejas o lo vuelves a lanzar?",
                'steps' => ["Si ya no lo vas a vender: dile a tu asistente «pausa {$short}», o márcalo «Abandonado» en Meta Ads › Pausar o activar productos. No se le pide nada más.",
                    "Si lo quieres volver a lanzar: toca «No estoy de acuerdo». Desde el análisis de mañana te sale la misión de prender una ciudad con esos {$n['need']} batches."],
                'why' => $why, 'detail' => [], 'money' => null];
        }
        $why = "Tiene {$n['have']} de los {$n['need']} batches sin publicar que hacen falta para volver a prender una ciudad, y sin ciudades prendidas no se piden más";

        return ['key' => "{$productId}:no_city", 'city' => null, 'kind' => 'no_city', 'label' => 'Sin ciudades', 'tone' => 'warning', 'text' => "{$why}.", 'where' => $short,
            'title' => 'Se quedó sin ninguna ciudad prendida: decide qué hacer',
            'steps' => ["Si ya no lo vas a vender: dile a tu asistente «pausa {$short}».", "Si quieres volver a lanzarlo: dile a tu asistente «pon {$short} en testeo»: se piden los batches que faltan, contando los que ya están hechos."],
            'why' => $why, 'detail' => [], 'money' => null];
    }

    /**
     * `.120` (dueño, 2026-11-09: "nunca podemos permitirnos perder dinero sin una razón buena justificada"): sus campañas con C
     * y sin BE deciden con uno estimado (C × be_estimate_mult); la misión es poner el real, donde ya puso la C.
     *
     * @param list<array> $cities las ciudades del análisis con numbers.be_estimated (el multiplicador)
     */
    private static function noBe(int $productId, string $short, array $cities): array
    {
        $n = $cities[0]['numbers'];
        $mult = rtrim(rtrim(number_format((float) $n['be_estimated'], 2, ',', '.'), '0'), ',');
        $names = array_values(array_filter(array_map(fn ($c) => $c['campaign'] ?? null, $cities)));
        $why = 'Sin BE no hay límite para frenar; mientras tanto se usa ' . AdRules::money($n['be']) . " ({$mult} × tu C de " . AdRules::money($n['c']) . ')';
        $steps = ($n['source'] ?? null) === 'name'
            ? ['En Ads Manager, agrega «| BE $X» con tu BE real al nombre de ' . ($names ? CreativeCalls::join(array_map(fn ($x) => self::q($x), $names)) : "las campañas de {$short}") . '.',
                "O ponlo una sola vez en Meta Ads › Productos y objetivos: el Target CPA y el Break-even CPA de {$short}."]
            : ['Abre Meta Ads › Productos y objetivos.', "Ponle a {$short} su Break-even CPA (ya tiene el Target CPA) y guarda."];

        return ['key' => "{$productId}:no_be", 'city' => null, 'kind' => 'no_be', 'label' => 'Sin break-even', 'tone' => 'warning', 'text' => "{$why}.", 'where' => $short,
            'title' => 'Pon el BE real: hoy se decide con uno estimado', 'steps' => $steps, 'why' => $why,
            'detail' => array_map(fn ($c) => ($c['city'] ?? 'Sin ciudad') . ': C ' . AdRules::money($c['numbers']['c']) . ' · BE estimado ' . AdRules::money($c['numbers']['be']) . '.', $cities),
            'money' => null];
    }

    /**
     * `.87`: el aviso de una ciudad que pide creativos y hoy no tiene qué podar ni qué lanzar. `.233` (meta-ads-3): el del batch
     * urgente de la escalera, primero: si de verdad no se pudo pedir, por qué; si hoy se pide, desde cuándo cuentan los días
     * (BatchAsks::live lo pone al día con el pedido real, y le pasa `when` = «hoy»).
     */
    public static function waiting(string $kind, ?array $n, ?array $cool = null, ?array $ladder = null): string
    {
        $live = $n['live'] ?? null;
        if (!empty($ladder['await']) && empty($ladder['hold']) && ($ladder['blocked'] ?? null) !== null) {
            // .233, el tope de «Reglas»: cuándo toca pausar si sigue así (con 0, nunca)
            // Revisión de la .233: ya pasado el tope, por qué no se pausa (blocked_over)
            // La ficha obligatoria (.238; dueño, 15/12/2026): la ficha que falta no cuenta para el tope
            return 'No se pudo pedir el batch urgente al líder: ' . $ladder['blocked'] . '. ' . match (true) {
                \App\Services\Meta\Queue\BatchAsks::isProfile($ladder['blocked']) => 'La ficha no cuenta para tu tope: la ciudad no se pausa por eso',
                ($ladder['blocked_until'] ?? null) !== null => 'Si el ' . date('d/m', strtotime($ladder['blocked_until'])) . ' sigue así y sin dejar dinero, toca pausar la ciudad',
                ($ladder['blocked_over'] ?? null) !== null => "Ya pasó tu tope, pero {$ladder['blocked_over']}: por ahora no se pausa",
                default => 'Mientras tanto, la ciudad no se pausa',
            };
        }
        if (!empty($ladder['await']) && empty($ladder['hold']) && ($ladder['asked'] ?? null) === null) {
            return 'Hoy se le pide un batch urgente al líder: ' . CampaignRules::waitCount((int) ($ladder['days'] ?? 0)) . ' desde que esté en su cola. No toques el presupuesto';
        }
        // .123: entre C y BE, un cambio a la vez: "Espera hasta el 13/11: el 09/11 entró el batch «B0118»…"
        if (($ladder['hold'] ?? false) && ($live === null || $live >= self::MIN_LIVE)) {
            return 'Espera hasta el ' . date('d/m', strtotime($ladder['until'])) . ': ' . (($ladder['when'] ?? null) ?: 'el ' . date('d/m', strtotime($ladder['since'])))
                . " {$ladder['what']} y se le dan "
                . ((int) $ladder['days'] === 1 ? '1 día cerrado' : (int) $ladder['days'] . ' días cerrados') . ' para ver si ' . ($ladder['check'] ?? 'vuelve a tu objetivo')
                . ". Si no, toca {$ladder['next']}";
        }
        if ($cool && ($live === null || $live >= self::MIN_LIVE)) {
            return self::cooling($cool) . ': ' . lcfirst(self::cooledBy($cool));
        }
        $state = $live !== null && $live < self::MIN_LIVE ? self::alive((int) $live) . '. ' : '';

        return $state . ($kind === 'intervene' ? 'No toques el presupuesto y espera un batch nuevo' : 'Espera un batch nuevo para meter creativos')
            . ': no hay en la banca. Cuando haya uno, te sale como misión.';
    }

    /** `.111`: "Espera hasta el 07/11 a las 20:10 para subir el presupuesto". */
    private static function cooling(array $cool): string
    {
        return 'Espera hasta el ' . date('d/m', strtotime($cool['until'])) . ' a las ' . date('H:i', strtotime($cool['until'])) . ' para ' . $cool['held'];
    }

    /** `.111`: "El 06/11 a las 20:10 entró el batch «B0110 POSP»; tu regla: 24 horas para ver cómo resultó". */
    private static function cooledBy(array $cool): string
    {
        return 'El ' . date('d/m', strtotime($cool['at'])) . ' a las ' . date('H:i', strtotime($cool['at'])) . ' ' . $cool['what']
            . '; tu regla: ' . AdRules::num($cool['hours']) . ' horas para ver cómo resultó (hora de Venezuela)';
    }

    private static function alive(int $live): string
    {
        return $live === 0 ? 'No queda ningún batch vivo' : ($live === 1 ? 'Solo queda 1 batch vivo' : "Quedan {$live} batches vivos");
    }

    /** `.87`: los batches vivos de la ciudad, para "¿Por qué?" (solo si son menos de 2). */
    private static function liveLine(?array $n): ?string
    {
        $live = $n['live'] ?? null;

        return $live === null || $live >= self::MIN_LIVE ? null
            : self::alive((int) $live) . ' aquí (ad sets prendidos con algún anuncio prendido, sin contar lo que apagas hoy). Tu regla: nunca menos de ' . self::MIN_LIVE . '.';
    }

    /**
     * `.89` (dueño: "si se le pidió al editor en líder pero está atrasado, debería decirme algo tipo, métele presión al
     * editor en líder para que entregue este batch que se necesita con urgencia"): un encargo que pasó su fecha sin
     * entregarse. Urgente si su producto necesita un batch hoy.
     *
     * @param list<array{id: int, product_id: int, product: string, code: string, due: string, days: int, editor: ?string, urgent: bool, cities: list<string>}> $late
     */
    public static function late(array $late, ?string $leader): array
    {
        $to = $leader ? "a {$leader}" : 'al editor líder';

        return array_map(function ($b) use ($to) {
            $short = self::short($b['product']);
            $due = ForecastRules::days([$b['due']]);
            // .89: el editor no entregó, o entregó y las correcciones del líder pasaron de la fecha "lista"
            $fixing = ($b['stage'] ?? 'delivery') === 'corrections';
            $what = $fixing ? 'ya se entregó, pero sus correcciones tenían que terminar ' . ForecastRules::days([$b['ready'] ?? $b['due']]) : "era para {$due}";
            $need = match (true) {
                $b['urgent'] && $b['cities'] !== [] => ' y ' . CreativeCalls::join($b['cities']) . (count($b['cities']) > 1 ? ' lo necesitan' : ' lo necesita')
                    . ' hoy para volver a bajar el costo por compra.',
                (bool) ($b['testing'] ?? false) => "; es del testeo de {$short}.",
                default => '; es la reserva para seguir escalando.',
            };

            return ['key' => "late:{$b['id']}", 'product_id' => $b['product_id'], 'product' => $b['product'], 'urgency' => null,
                '_level' => $b['urgent'] ? 0 : 9, '_risk' => 0.0, 'city' => null, 'kind' => $b['urgent'] ? 'late_urgent' : 'late_batch',
                'label' => 'Atrasado', 'tone' => 'warning', 'text' => "{$b['code']} de {$short} {$what}.",
                'where' => "{$short} · {$b['code']}",
                'title' => $b['urgent'] ? "Presiona al editor líder: {$b['code']} se necesita con urgencia" : "Pregúntale al editor líder por {$b['code']}: está atrasado",
                'steps' => [
                    "Escríbele {$to}: " . self::q($b['code']) . " de {$short} {$what}{$need}",
                    $fixing ? (($b['returned'] ?? false) ? 'Lo devolvió para corregir: que ' . ($b['editor'] ?? 'el editor') . ' entregue la corrección hoy.'
                        : 'Que lo apruebe o lo devuelva hoy' . ($b['editor'] ? " (lo hizo {$b['editor']})." : '.'))
                        : ($b['editor'] ? "Lo tiene {$b['editor']}." : 'Todavía no tiene editor: que lo asigne hoy.'),
                    'El sistema también se lo recordó en su campanita. Si mañana sigue sin entregarse, vuelve a salir aquí.',
                ],
                'why' => ($b['days'] === 1 ? '1 día' : "{$b['days']} días") . ($fixing ? ' atrasado en correcciones · ' : ' atrasado · ')
                    . ($b['editor'] ? ($fixing ? "lo hizo {$b['editor']}" : "lo tiene {$b['editor']}") : 'sin editor'),
                'detail' => [], 'money' => null];
        }, $late);
    }

    /**
     * `.89` (dueño: "en el análisis de campaña del día me debe decir que debo lanzar"): un batch que llegó a la banca durante
     * el día y que una o más ciudades necesitan ya. Se agrega al análisis de hoy (BankArrival), con su grupo y su urgencia.
     *
     * @param list<array{city: ?string, campaign: ?string, offer: array, why: ?string, c?: ?float}> $cities
     */
    public static function launchReady(int $productId, string $product, string $code, array $cities, string $at): array
    {
        $short = self::short($product);
        $names = CreativeCalls::join(array_values(array_filter(array_column($cities, 'city'))));
        $steps = [];
        foreach ($cities as $c) {
            $steps[] = self::open($c['campaign'], $short, $c['city']);
            array_push($steps, ...self::launchSteps([$c['offer']], self::newMin($c['campaign'], ['c' => $c['c'] ?? null])));
        }
        $whys = array_values(array_filter(array_map(fn ($c) => $c['city'] && $c['why'] ? "{$c['city']} {$c['why']}" : null, $cities)));

        return ['key' => "{$productId}:ready:{$code}", 'product_id' => $productId, 'product' => $product, 'urgency' => null,
            'city' => count($cities) === 1 ? $cities[0]['city'] : null, 'kind' => 'launch_ready', 'label' => 'Lanzar', 'tone' => 'success',
            'text' => "{$code} llegó a la banca a las {$at} (hora de Venezuela).", 'where' => $short . ($names !== '' ? " · {$names}" : ''),
            'title' => "Lanza {$code}: ya llegó a la banca", 'steps' => $steps, 'batches' => self::bankCodes(array_column($cities, 'offer')), 'copy' => self::urlTags(),
            // .155: en cada ciudad, a su campaña
            'upload' => array_merge(...array_map(fn ($c) => self::uploads(self::bankCodes([$c['offer']]), $c['campaign_meta_id'] ?? null,
                self::newMin($c['campaign'], ['c' => $c['c'] ?? null])), $cities)),
            'why' => "Llegó a la banca a las {$at}" . ($whys ? ' · ' . implode('; ', $whys) : ''),
            'detail' => [], 'money' => null, 'severity' => self::SEVERITY['launch_ready'], 'group' => self::GROUP['launch_ready']];
    }

    /** `.83`: el primer paso: abrir la campaña por su nombre exacto. */
    private static function open(?string $campaign, string $short, ?string $city): string
    {
        return $campaign ? 'Abre la campaña ' . self::q($campaign) . '.' : "Abre la campaña de {$short}" . ($city ? " en {$city}" : '') . '.';
    }

    /** `.83`: un nombre exacto, entre « » (la pantalla lo muestra como una etiqueta). */
    private static function q(string $name): string
    {
        return '«' . trim($name) . '»';
    }

    /** `.83`: el nombre corto del producto: lo que va antes de ®, ™ o un guion ("FlexiStep® Tobillera de…" → "FlexiStep"). */
    public static function short(string $name): string
    {
        $cut = trim(preg_split('/[®™©]|\s[-–|]\s/u', $name)[0] ?? '');

        return $cut !== '' ? $cut : trim($name);
    }

    /** `.82`: el porqué en una línea ("+20 % · $3,54 por compra; tu objetivo es $5,39"). */
    private static function why(string $kind, array $a, ?array $n): ?string
    {
        if (in_array($kind, ['not_sold', 'product_off', 'relaunch', 'left_city'], true) || $n === null) {
            return match ($kind) {
                'not_sold' => 'Está marcado como no disponible en esa ciudad',
                'product_off' => 'Gastó ' . AdRules::money((float) ($n['spend3'] ?? 0)) . ' en 3 días con el producto en pausa',
                'relaunch' => 'Hay ' . count($n['offers'] ?? []) . ' batches que nunca se publicaron aquí',
                default => self::firstSentence($a['reading']),
            };
        }
        $cpa = $n['purchases3'] > 0 ? AdRules::money($n['spend3'] / $n['purchases3']) . ' por compra' : AdRules::money($n['spend3']) . ' gastados sin compras';
        $c = AdRules::money($n['c']);
        $be = $n['be'] ? AdRules::money($n['be']) : null;
        // .120: si el BE es estimado, se dice
        $limit = !empty($n['be_estimated']) ? 'límite estimado' : 'límite';
        $streak = (int) ($n['streak'] ?? 0);
        $days = $streak > 0 ? " · {$streak} " . ($streak === 1 ? 'día' : 'días') . ' encima' : '';
        // .163: si la misión nombra anuncios, que se sepa que estos números son de la campaña
        $camp = in_array($kind, ['intervene', 'hold_prune'], true) ? 'La campaña: ' : '';
        // .125: "En 14 días gastó $290,10 a $8,53 por compra; tu límite es $7,49". .187: también mientras se espera al batch nuevo
        if (in_array($kind, ['pause_city', 'hold_prune'], true) && ($ch = $a['chronic'] ?? null) && $be) {
            return "En {$ch['days']} días gastó " . AdRules::money($ch['spend']) . ($ch['purchases'] > 0 ? ' a ' . AdRules::money($ch['spend'] / $ch['purchases']) . ' por compra' : ' sin compras')
                . "; tu {$limit} es {$be}";
        }

        return match ($kind) {
            // .126: "… · deja unos $350,00 por día"
            'scale' => (($a['from'] ?? null) && ($a['to'] ?? null) ? '+' . AdRules::num(round(($a['to'] / $a['from'] - 1) * 100)) . ' % · ' : '')
                . "{$cpa}; tu objetivo es {$c}" . (($n['gain3'] ?? 0) > 0 ? ' · deja unos ' . AdRules::money($n['gain3'] / 3) . ' por día' : ''),
            'hold_prune' => $camp . ($be ? "{$cpa}: entre tu objetivo ({$c}) y tu {$limit} ({$be})" : "{$cpa}; tu objetivo es {$c}"),
            // .144: "−17 % · después de subir, deja $8,60 por día (antes $31,50)"
            'undo_raise' => (($a['from'] ?? null) && ($a['to'] ?? null) ? '−' . AdRules::num(abs(round(($a['to'] / $a['from'] - 1) * 100))) . ' % · ' : '')
                . (($r = $a['raise'] ?? null) ? 'después de subir, deja ' . AdRules::money($r['after']) . ' por día (antes ' . AdRules::money($r['before']) . ')'
                    // .146: producto Malo en el BE o encima, poco después de subir
                    : (($a['worth'] ?? null) && $be ? "{$cpa}; tu {$limit} es {$be} · producto Malo" : "{$cpa}; tu objetivo es {$c}")),
            // .123: "−17 % · $6,55 por compra: entre tu objetivo ($4,44) y tu límite ($7,61)"
            'step_down' => (($a['from'] ?? null) && ($a['to'] ?? null) ? '−' . AdRules::num(abs(round(($a['to'] / $a['from'] - 1) * 100))) . ' % · ' : '')
                . ($be ? "{$cpa}: entre tu objetivo ({$c}) y tu {$limit} ({$be})" : "{$cpa}; tu objetivo es {$c}"),
            default => $camp . ($be ? "{$cpa}; tu {$limit} es {$be}" : "{$cpa}; tu objetivo es {$c}") . $days,
        };
    }

    /** `.82`: los números de la ciudad en palabras, para "¿Por qué?". @return list<string> */
    private static function numbers(?array $n): array
    {
        if ($n === null || !$n['c']) {
            return [];
        }
        $source = CampaignRules::SOURCES[$n['source'] ?? ''] ?? null;

        // .163 (dueño, 2026-11-19: "está diciendo unos gastos… que no estoy viendo en Meta Ads"): son de toda la campaña, y de qué días
        $days = self::days($n['dates3'] ?? null);

        return array_values(array_filter([
            'La campaña completa (todos sus anuncios), ' . ($days ?? 'en 3 días') . ': gastó ' . AdRules::money($n['spend3']) . ($n['purchases3'] > 0
                ? ' y Meta vio ' . AdRules::num($n['purchases3']) . ' ' . ($n['purchases3'] == 1 ? 'compra' : 'compras') . ' = ' . AdRules::money($n['spend3'] / $n['purchases3']) . ' por compra.'
                : ' y Meta no vio compras.'),
            // .120: si el BE es estimado, la referencia es solo de la C
            !empty($n['be_estimated'])
                ? 'Tu objetivo (C) aquí es ' . AdRules::money($n['c']) . ($source ? " ({$source})" : '') . '. Todavía no tiene BE: se usa ' . AdRules::money($n['be']) . ', estimado.'
                : 'Tu objetivo (C) aquí es ' . AdRules::money($n['c']) . ($n['be'] ? ' y tu límite para no perder (BE) es ' . AdRules::money($n['be']) : '')
                    . ($source ? " ({$source})" : '') . '.',
            $n['budget'] ? 'Presupuesto: ' . AdRules::money($n['budget']) . ' por día.' : null,
            // .126: lo que dejó, en dólares (con el BE estimado, se dice)
            ($n['gain3'] ?? null) !== null ? 'En esos 3 días la campaña ' . ($n['gain3'] >= 0 ? 'dejó unos ' : 'perdió unos ') . AdRules::money(abs($n['gain3'])) . ' (compras × tu BE'
                . (!empty($n['be_estimated']) ? ' estimado' : '') . ' − gasto): unos ' . AdRules::money(abs($n['gain3']) / 3) . ' por día.' : null,
        ]));
    }

    /** `.163`: "del 16 al 18/11" (o "del 30/11 al 02/12"); null si el análisis no trae los días. @param ?array{0: string, 1: string} $dates */
    private static function days(?array $dates): ?string
    {
        if (!isset($dates[0], $dates[1])) {
            return null;
        }
        $from = strtotime((string) $dates[0]);
        $to = strtotime((string) $dates[1]);

        return 'del ' . date(date('m', $from) === date('m', $to) ? 'd' : 'd/m', $from) . ' al ' . date('d/m', $to);
    }

    private static function firstSentence(string $t): string
    {
        return rtrim(preg_split('/(?<=\.)\s/u', trim($t))[0] ?? $t, '.');
    }
}
