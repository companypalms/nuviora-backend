<?php

namespace App\Services\Meta\Decisions\Rules;

/**
 * Qué hacer con cada campaña (producto × ciudad, CBO), con montos, y lo del producto: el precio, la urgencia y el
 * trabajo siguiente (Etapa 5, paso 2b). PHP puro, con las reglas que decidió el dueño el 2026-10-30:
 * - escalar con CPA 3D ≤ C, 10+ compras en 3D, 7D coherente y sin saturar; como mucho un aumento por día. `.79`
 *   (2026-11-02): cuánto, según qué tan debajo de C está el CPA de 3 días (+10 %, +15 % o +20 %), nunca más del 20 %; el
 *   stock ya no frena la subida ni pide pausar: queda como aviso ("al día siguiente ya tenemos stock"). `.101`
 *   (2026-11-04, 55 pedidos de Termafit esperando stock 6 días): con pedidos esperando stock en la ciudad no se sube ahí.
 *   `.137` (dueño, 2026-11-11): con la campaña prendida y la ciudad sin unidades, tampoco ("no se sube hasta que llegue");
 * - entre C y BE: mantener, podar y meter creativos. `.123` (dueño, 2026-11-09: "prioriza siempre el batch nuevo, si con el
 *   batch nuevo no vuelve a la normalidad entonces sí se le baja el presupuesto. Pero solo un cambio grande a la vez"): un
 *   cambio y 3 días cerrados para ver si vuelve a C; primero el batch, después devolver la última subida, y así;
 * - `.123` (dueño: "la subida de presupuesto siempre va primero"; la frecuencia, "solo aviso"): la frecuencia alta ya no
 *   frena la subida;
 * - en el BE o encima (`.220`, dueño, 11/12/2026, reemplaza «intervenir → −20 % → pausar» de la .125 y los «5 días sin dejar
 *   dinero» de la .186): una escalera, un cambio a la vez: batch nuevo (2 días cerrados) → bajar a $25 por día de una vez (2 días
 *   cerrados) → pausar la ciudad. Lo hecho a mano cuenta; sin batch en la banca, directo al mínimo; con 2 anuncios o menos
 *   corriendo no se pausa mientras haya batches (se lanzan 2). Si en los últimos días cerrados vende debajo del BE, no se toca;
 * - `.117` (dueño, 2026-11-09): una campaña apagada espera a tener 3 batches que nunca se publicaron en esa ciudad y se
 *   prende con esos 3 (reemplaza el "último test"); si vuelve a perder y se apaga, se recomienda dejar el producto ahí;
 * - nunca presupuesto y creativos el mismo día; la IA solo recomienda: el sistema no toca Meta.
 * - `.111` (dueño, 2026-11-06): después de un cambio grande (subir o bajar el presupuesto, un batch nuevo, volver a
 *   prenderla), 24 horas reales sin otro cambio grande en esa campaña (`cooldown`).
 */
class CampaignRules
{
    /** Cuántos días hacia atrás mira la racha (streak). Revisión de la .233: MetaDecisions::ladder lo usa para saber si la racha sigue más atrás. */
    public const STREAK_MAX = 30;

    public const ACTIONS = [
        'no_target' => ['label' => 'Sin objetivo', 'tone' => 'default'],
        'wait' => ['label' => 'Esperar', 'tone' => 'default'],
        'none' => ['label' => 'Nada', 'tone' => 'default'],
        'scale' => ['label' => 'Subir', 'tone' => 'success'],
        'hold' => ['label' => 'Mantener', 'tone' => 'info'],
        'hold_prune' => ['label' => 'Mantener y podar', 'tone' => 'info'],
        'intervene' => ['label' => 'Intervenir', 'tone' => 'warning'],
        'decrease' => ['label' => 'Bajar', 'tone' => 'warning'],
        'step_down' => ['label' => 'Devolver la subida', 'tone' => 'warning'],
        'undo_raise' => ['label' => 'Devolver la subida', 'tone' => 'error'],
        'pause_city' => ['label' => 'Pausar la ciudad', 'tone' => 'error'],
        'relaunch' => ['label' => 'Prender otra vez', 'tone' => 'success'],
        'left_city' => ['label' => 'Dejar el producto aquí', 'tone' => 'warning'],
    ];

    public const URGENCY = [1 => 'U1 · urgente', 2 => 'U2 · atención', 3 => 'U3 · escalando', 4 => 'U4 · sano', 5 => 'U5 · sin trabajo'];

    /** `.79` (dueño, 2026-11-02): "el tope que podemos subir por 24 horas es 20 %, no más". */
    public const SCALE_CAP = 20;

    /** `.79`: de dónde salió la C cuando no es la del sistema (productos nuevos). */
    public const SOURCES = ['manual' => 'tu referencia', 'name' => 'referencia del nombre de la campaña'];

    /** `.79`: qué hacer si una campaña (de un producto nuevo) no tiene C. */
    public const NO_TARGET = 'Escribe "CPA $X | BE $Y" en el nombre de la campaña o ponlo en Meta Ads › Productos y objetivos (si no tiene costo, registra la compra de inventario).';

    /** `.111`: las acciones que son un cambio grande de presupuesto o de estado (esperan entero), y lo que dejan para después. */
    private const BIG_CHANGES = ['scale' => 'subir el presupuesto', 'decrease' => 'bajar el presupuesto', 'step_down' => 'devolver la subida', 'undo_raise' => 'devolver la subida',
        'pause_city' => 'pausar la campaña'];

    /** `.144`: hasta cuántos días después de la revisión se sigue pidiendo devolver una subida que no aguantó. */
    private const UNDO_DAYS = 7;

    /**
     * `.185` (dueño, 2026-11-28: de la semana del 26/10 a la del 16/11 la publicidad
     * subió 73 % y la ganancia bajó 26 %; "siempre tenemos que priorizar la ganancia neta… pero teniendo mucho cuidado con dañar
     * la optimización de las campañas"): devolver una subida baja el presupuesto
     * como mucho un 20 % de una vez; una subida más grande se devuelve en partes (un cambio cada `raise_wait_days` días cerrados).
     */
    public const DOWN_CAP = 20;

    /** `.185`: la escalera se compara con estos días cerrados de cada lado (más que los 3 de una subida: no se deja llevar por el ruido). */
    private const CLIMB_WINDOW = 7;

    /** `.111`: las acciones que meten creativos: en la espera solo se apagan los que pierden. */
    private const FEEDS = ['intervene', 'hold_prune'];

    /** Las acciones de una campaña activa que llevan el aviso de stock. */
    private const WITH_STOCK_ALERT = ['scale', 'hold', 'hold_prune', 'intervene', 'decrease', 'step_down', 'wait'];

    /** `.117`: cuántos días se sigue avisando que se recomienda dejar el producto en una ciudad. */
    private const LEFT_NOTICE_DAYS = 14;

    // .100 (dueño, 2026-11-04: "lanzamos un batch a la vez"): un producto que ya vende pide 1 batch a la vez (antes U1 2–3 y U2 1–2)
    public const BATCHES = [1 => '1', 2 => '1', 3 => '1', 4 => '0–1', 5 => '0'];

    public function __construct(private array $s)
    {
    }

    /**
     * La acción de una campaña activa.
     *
     * @param array $in c, be, mode, budget, spend3, purchases3, cpa3, cpa7, freq3, stock_ok, stock_note,
     *                  increased_24h, budget_changed_today, new_ads_today, streak_days, intervention (fecha o null),
     *                  closed_since_intervention, decreased_since_intervention, history_since, prune (nombres de anuncios
     *                  perdedores), new_batches, bank_ready (los B####
     *                  en banca, listos para lanzar), c_source (manual o name si la C es una referencia), stock_alert (el
     *                  aviso de stock de la ciudad, sin frenar nada), stock_waiting (`.101`: los pedidos esperando stock, si
     *                  pasan el mínimo: no se sube), stock_out (`.137`: la ciudad no tiene unidades: no se sube), recent_change (`.111`: el último cambio grande de las últimas 24 horas,
     *                  de MetaDecisions::recentChange), be_estimated (`.120`: el BE es estimado, la campaña no tiene uno real),
     *                  band (`.123`: lo último que se hizo desde que se pasó de C, de MetaDecisions::band), chronic (`.125`: lo
     *                  gastado, vendido e intentado en los últimos 14 días, de MetaDecisions::chronic), no_batch (`.125`: en el
     *                  BE o encima y sin nada que lanzar: la cuenta corre desde el primer día)
     * @return array{key: string, label: string, tone: string, data: string, reading: string, proposal: ?string, from: ?float, to: ?float}
     */
    public function action(array $in): array
    {
        $out = $this->decide($in);
        // .123: los días de espera entre C y BE ya cubren las 24 horas
        if (($cool = $in['recent_change'] ?? null) && empty($out['ladder']['hold'])) {
            $out = $this->cooldown($out, $cool, $in['prune'] ?? [], $in['mode'] ?? 'normal');
        }
        $alert = $in['stock_alert'] ?? null;
        if ($alert && in_array($out['key'], self::WITH_STOCK_ALERT, true)) {
            $out['proposal'] = trim(($out['proposal'] ?? '') . ' Ojo: ' . $alert . '.');
        }

        return $out;
    }

    private function decide(array $in): array
    {
        $c = $in['c'] ?? null;
        $be = $in['be'] ?? null;
        $mode = $in['mode'] ?? 'normal';
        $budget = $in['budget'] ?? null;
        if (in_array($mode, ['paused', 'abandoned'], true)) {
            return $this->out('none', '', $mode === 'paused' ? 'El producto está en pausa.' : 'El producto está abandonado.', 'No escalar ni pedir creativos.');
        }
        if (!$c) {
            // .79: un producto nuevo: dónde poner su referencia
            return $this->out('no_target', '', 'La campaña no tiene CPA objetivo.', self::NO_TARGET);
        }
        $spend = (float) ($in['spend3'] ?? 0);
        $purchases = (float) ($in['purchases3'] ?? 0);
        $cpa = $purchases > 0 ? $spend / $purchases : null;
        $source = isset(self::SOURCES[$in['c_source'] ?? '']) ? ' (' . self::SOURCES[$in['c_source']] . ')' : '';
        // .120: si el BE es estimado, la referencia es solo de la C
        $data = '3 días: gasto ' . AdRules::money($spend) . ' · ' . AdRules::num($purchases) . ' compras' . ($cpa !== null ? ' · CPA ' . AdRules::money($cpa) : '')
            . ' · C ' . AdRules::money($c)
            . ($be && ($in['be_estimated'] ?? false) ? $source . ' · BE ' . AdRules::money($be) . ' (estimado)' : ($be ? ' · BE ' . AdRules::money($be) : '') . $source)
            . ($budget ? ' · presupuesto ' . AdRules::money($budget) . '/día' : '');
        $prune = $in['prune'] ?? [];
        $pruneText = $prune ? ' Apagar: ' . implode(', ', array_slice($prune, 0, 6)) . (count($prune) > 6 ? '…' : '') . '.' : '';

        if ($spend < $c * $this->s['no_data_cpa']) {
            return $this->out('wait', $data, 'En 3 días gastó menos de ' . AdRules::num($this->s['no_data_cpa']) . '×C: todavía no alcanza para decidir.', null);
        }
        // .145 (dueño, 2026-11-14: "sí, hazla"; ZenPulse quemaba $55 por día, el 64 % de su gasto, y era Malo desde el
        // 10/11): mientras el producto sea Malo no llegan batches nuevos (la .139 los frena), así que no se espera a uno
        if ($bad = $in['worth_bad'] ?? null) {
            return $this->worthBad($in, $bad, $data, $cpa, (float) $c, $be ? (float) $be : null, $budget, $spend);
        }
        // .144 (dueño, 2026-11-14: aprobó "una subida a la vez con 3 días de espera, y 'Devuelve la subida' si la ganancia
        // cayó 10 % o más"; de 11 subidas de la IA con 7 días, 7 bajaron la ganancia por día): la última subida se revisa a
        // los días cerrados; si la ganancia por día cayó, lo primero es devolverla (un cambio grande a la vez)
        if (($raise = $in['raise'] ?? null) && $raise['status'] === 'fell' && $budget) {
            return $this->undoRaise($raise, $data, (float) $budget);
        }

        // En el break-even o encima
        if ($be && (($cpa !== null && $cpa >= $be) || ($cpa === null && $spend >= $c * $this->s['loser_spend_cpa']))) {
            if ($mode === 'liquidation') {
                // .188 (dueño, 2026-11-28: "cuando ya queden pocas, entonces sí se puede permitir que estén en BE"): aquí llegan solo
                // las ciudades con pocas unidades (las que tienen de sobra van con las reglas de siempre). Se acepta el BE, pero no
                // perder: si en los días sin dejar dinero está más de `liquidation_be_margin_pct` % encima del BE, se pausa la ciudad
                $ch = $in['chronic'] ?? null;
                $pct = (float) $this->s['liquidation_be_margin_pct'];
                if ($ch && $ch['spend'] >= $c * $this->s['chronic_min_cpa'] && ($ch['purchases'] <= 0 || $ch['spend'] / $ch['purchases'] > $be * (1 + $pct / 100))) {
                    return $this->out('pause_city', $data, "En liquidación y con pocas unidades: en {$ch['days']} días gastó " . AdRules::money($ch['spend'])
                        . ($ch['purchases'] > 0 ? ' y vendió a ' . AdRules::money($ch['spend'] / $ch['purchases']) . ' por compra' : ' sin compras')
                        . ', más de un ' . AdRules::num($pct) . ' % encima de tu BE (' . AdRules::money($be) . ').',
                        'Pausar la ciudad: con pocas unidades se acepta vender en el BE, pero no perder dinero.', $budget, null) + ['chronic' => $ch];
                }

                return $this->out('hold_prune', $data, 'En liquidación y en el break-even o encima.', 'Dejar solo los anuncios cerca o debajo del BE; sin creativos nuevos.' . $pruneText);
            }
            $relaunch = 'Pausar la ciudad. Se vuelve a prender cuando haya ' . (int) $this->s['relaunch_batches'] . ' batches que nunca se publicaron ahí.';

            // .220: una sola escalera (reemplaza «intervenir → −20 % → pausar» y «5 días sin dejar dinero»)
            return $this->ladder($in, $data, $pruneText, (float) $c, (float) $be, $spend, $purchases, $budget !== null ? (float) $budget : null, $relaunch);
        }

        // Entre C y BE
        if ($cpa === null || $cpa > $c) {
            if ($mode === 'liquidation') {
                return $this->out('hold', $data, 'En liquidación: rentable, pero no se escala.', 'Mantener.' . $pruneText);
            }

            return $this->band($in, $data, $pruneText);
        }

        // Debajo de C: ¿se puede escalar?
        $block = match (true) {
            $mode === 'liquidation' => 'En liquidación: no se escala.',
            (bool) ($in['stock_out'] ?? false) => 'Va bien, pero no hay stock en esta ciudad: no se sube hasta que llegue.',
            ($in['stock_waiting'] ?? 0) > 0 => 'Va bien, pero hay ' . (int) $in['stock_waiting'] . ' pedidos esperando stock en esta ciudad: no se sube hasta que llegue.',
            $purchases < $this->s['scale_min_purchases'] => 'Va bien, pero con poco volumen: ' . AdRules::num($purchases) . ' compras en 3 días (hacen falta ' . (int) $this->s['scale_min_purchases'] . ').',
            // .187 (la revisión del 2026-11-28: con la semana solo debajo del BE, una campaña 10 % encima de C salía "Sube" 4 de cada 10
            // días, por 3 días buenos): la semana también en C o debajo
            ($in['cpa7'] ?? null) !== null && $in['cpa7'] > $c => 'Va bien en 3 días, pero la semana no acompaña: CPA de 7 días ' . AdRules::money($in['cpa7'])
                . ', encima de tu C (' . AdRules::money($c) . ').',
            // .144: una subida a la vez: la siguiente, cuando la anterior ya se revisó
            ($in['raise']['status'] ?? null) === 'waiting' => self::raiseWaiting($in['raise']),
            // .111: con un cambio en las últimas 24 horas, la espera (cooldown) dice hasta cuándo y cuánto subir después
            ($in['recent_change'] ?? null) !== null => null,
            (bool) ($in['increased_24h'] ?? false) => 'Ya se subió el presupuesto en las últimas 24 horas.',
            (bool) ($in['new_ads_today'] ?? false) => 'Hoy entraron creativos nuevos: el presupuesto, mañana.',
            default => null,
        };
        $pct = self::scalePct($cpa, (float) $c, $this->s);
        // .185: una subida que se devolvió deja ese presupuesto como techo: no se repite el mismo error. Dueño (2026-11-28: "si
        // metemos un nuevo batch y logramos el objetivo de bajar el CPA por debajo de C en un buen porcentaje, subimos el
        // presupuesto de nuevo"): se levanta con un batch nuevo después de devolverla y el CPA de 3 días `ceiling_below_pct` % debajo de C
        $ceil = $in['ceiling'] ?? null;
        $below = (float) $this->s['ceiling_below_pct'];
        $lifted = $ceil && ($ceil['batch_after'] ?? false) && $cpa <= $c * (1 - $below / 100);
        if ($block === null && $ceil && !$lifted && $budget && $budget * (1 + $pct / 100) >= $ceil['level'] - 0.005) {
            $block = 'Va bien, pero el ' . date('d/m', strtotime($ceil['date'])) . ' se devolvió la subida a ' . AdRules::money($ceil['level'])
                . ': lo extra no dejó dinero. Para volver a subir hasta ahí: un batch nuevo y el CPA de 3 días un ' . AdRules::num($below) . ' % o más debajo de C'
                . (($ceil['batch_after'] ?? false) ? ' (el batch ya entró; falta el CPA).' : '.');
        }
        if ($block !== null) {
            return $this->out('hold', $data, $block, 'Mantener.');
        }
        $to = $budget ? round($budget * (1 + $pct / 100), 2) : null;
        // .123 (dueño, 2026-11-09: la frecuencia, "solo aviso"): la frecuencia alta ya no frena la subida
        $high = ($in['freq3'] ?? null) !== null && $in['freq3'] >= $this->s['saturation_from'];

        return $this->out('scale', $data, 'CPA ' . AdRules::num(round(($c - $cpa) / $c * 100)) . ' % debajo de C con ' . AdRules::num($purchases) . ' compras en 3 días.',
            'Subir ' . AdRules::num($pct) . ' %' . ($to ? ': ' . AdRules::money($budget) . ' → ' . AdRules::money($to) : '') . '. '
                . ($high ? 'La frecuencia está alta (' . AdRules::num($in['freq3']) . '): es solo un aviso. Vigilar el CPA.' : 'Vigilar CPA y frecuencia.'), $budget, $to);
    }

    /**
     * `.220` (dueño, 11/12/2026: "si no está dando dinero en 3 días, deberíamos lanzar un batch nuevo. Si en los próximos 2 días
     * no se recupera, pues deberíamos bajar el presupuesto a $25 por día y darle 48 horas cerradas. Si todavía sigue sin ser
     * rentable, pues entonces ahí sí pausamos la campaña"): en el BE o encima (los 3 días cerrados sin dejar dinero), una
     * escalera de un cambio grande a la vez:
     *  1. un batch nuevo de la banca, con `chronic_batch_days` días cerrados;
     *  2. si no se recuperó, bajar el presupuesto a `floor_budget` por día, con `floor_days` días cerrados. Es la única bajada de
     *     más de un 20 % de una vez. Sin batch para lanzar se pasa directo aquí (DemandRules lo pide urgente); si ya está en el
     *     mínimo, se salta;
     *  3. si tampoco se recuperó, pausar la ciudad. `.221`: nunca sin haberle dado su batch: en el mínimo y sin nada que lanzar,
     *     se espera el batch urgente `batch_wait_days` días cerrados; si no llega, se pausa.
     * Lo que ya se hizo en esos días cuenta: un batch que entró o una bajada (también a mano). `.233` (meta-ads-7): solo una bajada
     * que dejó el presupuesto en `floor_tested_max` o menos (MetaDecisions::ladder); con otra, toca igual bajar al mínimo. "Se recuperó": en los últimos días
     * cerrados de la espera vendió debajo del BE. Dueño (11/12/2026: "el único que está activo pues está soportando todo el peso
     * del presupuesto… lo correcto sería meter por lo menos 2 batch nuevos"): con `few_running_ads` anuncios corriendo o menos
     * (apagados o rechazados por Meta), no se baja ni se pausa mientras haya batches para lanzar: se lanzan `few_launch`.
     *
     * @param array $in ladder (MetaDecisions::ladder), running (anuncios corriendo, sin los que se apagan hoy: `.233`, también los
     *                  de un creativo que hoy sale en «Apaga … aquí pierde» en esta ciudad, MetaDecisions::running), bank_ready
     */
    private function ladder(array $in, string $data, string $pruneText, float $c, float $be, float $spend, float $purchases, ?float $budget, string $relaunch): array
    {
        $sold = 'en 3 días gastó ' . AdRules::money($spend) . ($purchases > 0 ? ' y vendió a ' . AdRules::money($spend / $purchases) . ' por compra' : ' sin compras');
        // Con poco gasto todavía no se juzga (sin compras alcanza con lo de un perdedor)
        if ($spend < $c * $this->s['ladder_min_cpa'] && !($purchases <= 0 && $spend >= $c * $this->s['loser_spend_cpa'])) {
            return $this->out('wait', $data, 'En el break-even o encima, pero ' . $sold . ': menos de ' . AdRules::num($this->s['ladder_min_cpa']) . '×C. Todavía no alcanza para decidir.',
                'Esperar.' . $pruneText);
        }
        $l = $in['ladder'] ?? [];
        $batch = $l['batch'] ?? null;
        $low = $l['lowered'] ?? null;
        $span = $l['span'] ?? null;
        $offers = $in['bank_ready'] ?? [];
        $running = $in['running'] ?? null;
        $few = $running !== null && (int) $running <= (int) $this->s['few_running_ads'];
        $min = (float) $this->s['floor_budget'];
        $batchWait = (int) $this->s['chronic_batch_days'];
        $floorWait = (int) $this->s['floor_days'];
        // .233 (meta-ads-3): los días de espera del batch urgente, siempre los de «Reglas» (antes quedaban fijos en 3 en dos ramas)
        $waitDays = (int) $this->s['batch_wait_days'];
        $day = fn (string $d) => date('d/m', strtotime($d));
        $check = fn (string $d, int $wait) => date('Y-m-d', strtotime($d . ' +' . ($wait + 1) . ' days'));
        $closed = fn (int $n) => $n === 1 ? '1 día cerrado' : "{$n} días cerrados";
        $base = ucfirst($sold) . ', en tu BE (' . AdRules::money($be) . ') o encima.';
        // Lo que se perdió desde que empezó (para el título y el porqué de pausar y de esperar)
        $lost = $span ? ['chronic' => ['days' => (int) $span['days'], 'spend' => (float) $span['spend'], 'purchases' => (float) $span['purchases']]] : [];
        $recent = $l['recent'] ?? null;
        $recovered = $recent && $recent['purchases'] > 0 && $recent['spend'] / $recent['purchases'] < $be;
        $batchName = $batch ? (($batch['name'] ?? null) ? 'el batch «' . $batch['name'] . '»' : 'un batch nuevo') : null;
        $hold = fn (string $what, string $since, int $wait, string $next, string $text) => $this->out('hold_prune', $data, "{$base} El " . $day($since) . " {$what}.",
            "Esperar: {$text} Si el " . $day($check($since, $wait)) . " sigue sin dejar dinero, toca {$next}. No tocar el presupuesto." . $pruneText)
            + ['ladder' => ['hold' => true, 'what' => $what, 'since' => $since, 'until' => $check($since, $wait), 'days' => $wait, 'next' => $next,
                'check' => 'vuelve a dejar dinero']] + $lost;
        $recovering = fn (string $what, string $since) => $this->out('hold', $data, "{$base} Pero el " . $day($since) . " {$what} y en los últimos días cerrados vende a "
            . AdRules::money($recent['spend'] / $recent['purchases']) . ' por compra, debajo de tu BE: se está recuperando.', 'Mantener: no se toca. Se vuelve a mirar cada día.' . $pruneText);
        // Pocos anuncios corriendo: no se juzga la campaña por uno o dos; primero, creativos nuevos
        $launchFew = function () use ($data, $base, $running, $offers, $pruneText) {
            $n = min((int) $this->s['few_launch'], count($offers));
            $codes = array_slice($offers, 0, $n);
            $list = count($codes) > 1 ? implode(', ', array_slice($codes, 0, -1)) . ' y ' . end($codes) : $codes[0];

            return $this->out('intervene', $data, "{$base} Solo " . ((int) $running === 1 ? 'queda 1 anuncio corriendo' : 'quedan ' . (int) $running . ' anuncios corriendo')
                . ' (los demás están apagados, Meta los rechazó o se apagan hoy): no se juzga la campaña por tan pocos.',
                "Lanzar {$list} de la banca. No tocar el presupuesto hoy." . $pruneText) + ['launch' => $n];
        };
        $pause = function (string $why) use ($data, $base, $relaunch, $budget, $lost) {
            return $this->out('pause_city', $data, "{$base} {$why}", $relaunch, $budget, null) + $lost;
        };

        $atMin = $budget !== null && $budget <= $min + 0.005;
        $lowWhat = $low ? 'bajaste el presupuesto de ' . AdRules::money($low['from']) . ' a ' . AdRules::money($low['to']) : null;

        // 3. Ya se bajó después del batch (también a mano): sus días; si no se recuperó, pausar
        if ($low && $batch && $low['date'] >= $batch['date']) {
            if ($low['closed'] < $floorWait) {
                return $hold($lowWhat, $low['date'], $floorWait, 'pausar la ciudad', 'se le dan ' . $closed($floorWait) . ' con ese presupuesto.');
            }
            if ($recovered) {
                return $recovering($lowWhat, $low['date']);
            }
            if ($few && $offers) {
                return $launchFew();
            }

            return $pause('El ' . $day($low['date']) . " {$lowWhat} y en " . $closed($low['closed']) . " no volvió a dejar dinero (antes entró {$batchName}, el " . $day($batch['date']) . ').');
        }
        // 1. Sin batch nuevo desde que empezó a perder: primero el batch (con pocos anuncios corriendo, dos). `.221`: también si ya
        // se bajó, o si ya está en el mínimo: nunca se pausa sin haberle dado su batch
        if (!$batch) {
            // Una bajada (también a mano) ya es el paso del mínimo
            $floorDone = $atMin || $low !== null;
            if ($offers) {
                if ($few) {
                    return $launchFew();
                }
                $after = $floorDone ? 'se pausa la ciudad' : 'se baja el presupuesto a ' . AdRules::money($min) . ' por día';

                return $this->out('intervene', $data, $base . ' En estos días no entró ningún batch nuevo.',
                    'Primero un batch nuevo: lanzar ' . $offers[0] . ' de la banca. Se le dan ' . $closed($batchWait) . ": si no se recupera, {$after}. No tocar el presupuesto hoy." . $pruneText) + $lost;
            }
            // .221 (dueño, 11/12/2026, DrainBlast Carabobo, en $25 desde el principio y sin nada en la banca: "quiero que al editor se
            // le pida urgente batchs… para que se recupere. y luego después de que esos batchs se muestren por 2 días se analiza qué se
            // hace"; eligió 1 batch y 3 días cerrados de espera): en el mínimo y sin nada que lanzar no se pausa. Se le pide un batch
            // urgente al líder (DemandRules, por la marca `await`) y se esperan `batch_wait_days` días cerrados a que llegue; cuando
            // llega, «Lanza» (arriba) y sus días. Si no llega, se pausa. `.233` (meta-ads-3; dueño, 14/12/2026: "pedir el batch urgente
            // también en testeo/sin stock/sin ficha; si no se puede, la misión dice por qué y no cuenta los 3 días; los días desde que
            // el pedido existe en la cola del líder"): los días cuentan desde el pedido anotado de verdad (asked, de meta_batch_asks);
            // el primer día, «hoy se le pide»; si de verdad no se pudo pedir (blocked), lo dice y no se pausa por eso
            if ($floorDone) {
                $asked = $l['asked'] ?? null;
                $blocked = $asked ? null : ($l['blocked'] ?? null);
                if ($blocked !== null) {
                    return $this->blocked($l, $blocked, $data, $base, $pruneText, $be, $waitDays, $recovered, $relaunch, $budget, $lost);
                }
                if (!$asked) {
                    return $this->out('hold_prune', $data, "{$base} No hay batch en la banca para lanzar: hoy se le pide uno urgente al líder.",
                        'Esperar el batch: ' . self::waitCount($waitDays) . ' desde que el pedido esté en la cola del líder. Cuando llegue a la banca, se lanza y se le dan '
                        . $closed($batchWait) . '. No tocar el presupuesto.' . $pruneText)
                        + ['ladder' => ['await' => true, 'days' => $waitDays]] + $lost;
                }
                if ($asked['closed'] < $waitDays) {
                    $until = $check($asked['date'], $waitDays);

                    return $this->out('hold_prune', $data, "{$base} No hay batch en la banca para lanzar: el " . $day($asked['date']) . ' se le pidió uno urgente al líder.',
                        'Esperar el batch: cuando llegue a la banca, se lanza y se le dan ' . $closed($batchWait) . '. Si el ' . $day($until)
                        . ' todavía no llegó, toca pausar la ciudad. No tocar el presupuesto.' . $pruneText)
                        + ['ladder' => ['hold' => true, 'await' => true, 'what' => 'se le pidió un batch urgente al líder', 'since' => $asked['date'], 'until' => $until,
                            'days' => $waitDays, 'next' => 'pausar la ciudad', 'check' => 'llega', 'asked' => $asked['date']]] + $lost;
                }
                // Una bajada que se hizo después tiene igual sus días (el batch se sigue pidiendo)
                if ($low && $low['closed'] < $floorWait) {
                    $out = $hold($lowWhat, $low['date'], $floorWait, 'pausar la ciudad', 'se le dan ' . $closed($floorWait) . ' con ese presupuesto.');
                    $out['ladder']['await'] = true;
                    $out['ladder']['asked'] = $asked['date']; // revisión de la .233: el día del pedido (BatchAsks::live, ask_was)

                    return $out;
                }
                if ($recovered) {
                    return $low ? $recovering($lowWhat, $low['date'])
                        : $this->out('hold', $data, "{$base} Pero en los últimos días cerrados vende a " . AdRules::money($recent['spend'] / $recent['purchases'])
                            . ' por compra, debajo de tu BE: se está recuperando.', 'Mantener: no se toca. Se vuelve a mirar cada día.' . $pruneText);
                }

                return $pause('El ' . $day($asked['date']) . ' se le pidió un batch urgente al líder y en ' . $closed($asked['closed']) . ' no llegó.'
                    . ($low ? ' El ' . $day($low['date']) . " {$lowWhat} y no volvió a dejar dinero." : ' Ya está en el mínimo (' . AdRules::money($min) . ' por día).'));
            }
        }
        // El batch tiene sus días (lo que sigue: bajar al mínimo, o pausar si ya está ahí)
        if ($batch && $batch['closed'] < $batchWait) {
            return $hold("entró {$batchName}", $batch['date'], $batchWait, $atMin ? 'pausar la ciudad' : 'bajar el presupuesto a ' . AdRules::money($min) . ' por día',
                'se le dan ' . $closed($batchWait) . ' al batch nuevo.');
        }
        if ($batch && $recovered) {
            return $recovering("entró {$batchName}", $batch['date']);
        }
        if ($few && $offers) {
            return $launchFew();
        }
        // 2. Bajar al mínimo (sin batch para lanzar, directo; el batch se le pide urgente al líder: DemandRules, por `await`).
        // Pausar aquí, solo si ya hubo batch. `.233` (meta-ads-3): lo que de verdad pasó con el pedido
        $askedOn = $batch ? null : ($l['asked']['date'] ?? null);
        $blocked = $batch || $askedOn !== null ? null : ($l['blocked'] ?? null);
        $why = match (true) {
            (bool) $batch => 'Pasaron ' . $closed($batch['closed']) . " desde que entró {$batchName} (" . $day($batch['date']) . ') y no se recuperó.',
            $askedOn !== null => 'No hay batch en la banca: el ' . $day($askedOn) . ' se le pidió uno urgente al líder.',
            $blocked !== null => "No hay batch en la banca y no se pudo pedir uno urgente al líder: {$blocked}.",
            default => 'No hay batch en la banca para lanzar: hoy se le pide uno urgente al líder.',
        };
        if ($atMin) {
            return $pause("{$why} Ya está en el mínimo (" . AdRules::money($min) . ' por día).');
        }

        return $this->out('decrease', $data, "{$base} {$why}",
            'Bajar el presupuesto a ' . AdRules::money($min) . ' por día' . ($budget ? ' (' . AdRules::money($budget) . ' → ' . AdRules::money($min) . ')' : '')
            . '. Es la única bajada de más de un 20 % de una vez. Se le dan ' . $closed($floorWait) . ': si sigue sin dejar dinero, se pausa la ciudad.' . $pruneText,
            $budget, $min) + ['floor' => true]
            // .233: sin batch, la bajada también pide el batch urgente (DemandRules) y BatchAsks lo anota
            + ($batch ? [] : ['ladder' => ['await' => true, 'days' => $waitDays] + ($askedOn !== null ? ['asked' => $askedOn] : []) + ($blocked !== null ? ['blocked' => $blocked] : [])])
            + $lost;
    }

    /**
     * `.233` (meta-ads-3): en el mínimo, sin batch en la banca y sin poder pedir uno urgente al líder ($blocked: por qué). Los días
     * de espera del batch no cuentan y la ciudad no se pausa por eso. El tope de «Reglas» (`batch_blocked_max_days`, 0 = nunca):
     * si lleva esos días cerrados bloqueada y en esos días no dejó dinero (compras × BE − gasto ≤ 0, MetaDecisions::gain, la
     * cuenta de la `.126`), y no se está recuperando, «Pausa la campaña». La marca `await` sigue: si se destraba, el pedido sale
     * y la ciudad vuelve a esperar su batch (y la cuenta del tope vuelve a empezar, BatchAsks).
     * La ficha obligatoria (.238; dueño, 15/12/2026: "eso de no tiene ficha no me parece que deba tomarse en cuenta porque la ficha debe
     * ser una tarea que coloque yo"): bloqueada solo porque falta la ficha, el tope no cuenta y la ciudad nunca se pausa por eso;
     * la misión lo dice y remite a la tarea «Completa la ficha de …» de «Tu día» (BatchAsks::PROFILE).
     */
    private function blocked(array $l, string $blocked, string $data, string $base, string $pruneText, float $be, int $waitDays, bool $recovered, string $relaunch,
        ?float $budget, array $lost): array
    {
        $cap = (int) $this->s['batch_blocked_max_days'];
        $for = $l['blocked_for'] ?? null;
        $days = fn (int $n) => $n === 1 ? '1 día cerrado' : "{$n} días cerrados";
        $ladder = ['await' => true, 'days' => $waitDays, 'blocked' => $blocked];
        if (\App\Services\Meta\Queue\BatchAsks::isProfile($blocked)) {
            return $this->out('hold_prune', $data, "{$base} No hay batch en la banca y no se pudo pedir uno urgente al líder: {$blocked}.",
                'La ficha que falta no cuenta para tu tope: los días de espera no cuentan y la ciudad no se pausa por eso. En cuanto completes la ficha, '
                . 'el pedido sale solo con el siguiente análisis. No tocar el presupuesto.' . $pruneText)
                + ['ladder' => $ladder] + $lost;
        }
        if ($cap > 0 && $for !== null) {
            $gain = \App\Services\Meta\Decisions\MetaDecisions::gain((float) $for['spend'], (float) $for['purchases'], $be);
            if ((int) $for['closed'] >= $cap && !$recovered && $gain !== null && $gain <= 0) {
                $sold = 'gastó ' . AdRules::money((float) $for['spend']) . ((float) $for['purchases'] > 0
                    ? ' y vendió a ' . AdRules::money($for['spend'] / $for['purchases']) . ' por compra' : ' sin compras');

                return $this->out('pause_city', $data, "{$base} Lleva " . $days((int) $for['closed']) . " con el batch urgente bloqueado: no se pudo pedir al líder porque {$blocked}. "
                    . "En esos días {$sold}: no dejó dinero" . ($gain < 0 ? ' (perdió unos ' . AdRules::money(abs($gain)) . ')' : '') . '. Tu tope: ' . $days($cap) . '.',
                    $relaunch, $budget, null) + ['blocked_cap' => ['days' => $cap, 'closed' => (int) $for['closed']], 'ladder' => $ladder] + $lost;
            }
            // Revisión de la .233: ya pasado el tope, si no se pausa se dice por qué (no una fecha que ya pasó)
            if ((int) $for['closed'] >= $cap) {
                $over = $gain !== null && $gain > 0 ? 'en esos días dejó dinero' : 'en los últimos días cerrados vende debajo de tu BE (se está recuperando)';

                return $this->out('hold_prune', $data, "{$base} No hay batch en la banca y no se pudo pedir uno urgente al líder: {$blocked}.",
                    'Mientras no se pueda pedir, los días de espera del batch no cuentan. En cuanto se arregle, el pedido sale solo con el siguiente análisis. Ya pasó tu tope ('
                    . $days($cap) . "), pero {$over}: no se pausa por eso. Se vuelve a mirar cada día. No tocar el presupuesto." . $pruneText)
                    + ['ladder' => $ladder + ['blocked_over' => $over]] + $lost;
            }
            $until = date('Y-m-d', strtotime($for['since'] . ' +' . ($cap + 1) . ' days'));

            return $this->out('hold_prune', $data, "{$base} No hay batch en la banca y no se pudo pedir uno urgente al líder: {$blocked}.",
                'Mientras no se pueda pedir, los días de espera del batch no cuentan. En cuanto se arregle, el pedido sale solo con el siguiente análisis. Si el '
                . date('d/m', strtotime($until)) . ' sigue sin poder pedirse y sin dejar dinero, toca pausar la ciudad (tu tope: ' . $days($cap) . '). No tocar el presupuesto.' . $pruneText)
                + ['ladder' => $ladder + ['blocked_until' => $until]] + $lost;
        }

        return $this->out('hold_prune', $data, "{$base} No hay batch en la banca y no se pudo pedir uno urgente al líder: {$blocked}.",
            'Mientras no se pueda pedir, los días de espera no cuentan y la ciudad no se pausa por eso. En cuanto se arregle, el pedido sale solo con el '
            . 'siguiente análisis. No tocar el presupuesto.' . $pruneText)
            + ['ladder' => $ladder] + $lost;
    }

    /** `.233`: «los 3 días cerrados empiezan a contar» (o «el día cerrado de espera empieza a contar», con 1). */
    public static function waitCount(int $days): string
    {
        return $days === 1 ? 'el día cerrado de espera empieza a contar' : "los {$days} días cerrados empiezan a contar";
    }

    /**
     * `.123` (dueño, 2026-11-09: "prioriza siempre el batch nuevo, si con el batch nuevo no vuelve a la normalidad entonces sí
     * se le baja el presupuesto. Pero solo un cambio grande a la vez. Meter un batch y tocar el presupuesto son dos cambios
     * grandes"): entre C y BE, un cambio a la vez y `band_wait_days` días cerrados para ver si la campaña vuelve a C. Primero
     * el batch; si no volvió, devolver la última subida (una de los últimos `band_undo_days` días); si tampoco, o no hay
     * subida que devolver, otro batch. Bajar no es apagar: si vuelve a C, la regla de subir la sube otra vez. Mientras
     * espera se siguen apagando los que pierden (y con menos de 2 batches vivos, UrgentList lanza igual).
     */
    private function band(array $in, string $data, string $pruneText): array
    {
        // .125: sin compras no es "rentable": todavía no gastó lo que hace falta para juzgarla
        $reading = (float) ($in['purchases3'] ?? 0) > 0 ? 'Rentable pero no escalable: CPA entre C y el break-even.'
            : 'Sin compras en 3 días: gastó ' . AdRules::money((float) ($in['spend3'] ?? 0)) . ', menos de ' . AdRules::num($this->s['loser_spend_cpa']) . '×C. Todavía no se puede juzgar.';
        $budget = $in['budget'] ?? null;
        $wait = (int) $this->s['band_wait_days'];
        $days = $wait === 1 ? '1 día cerrado' : "{$wait} días cerrados";
        $batch = $in['band']['batch'] ?? null;
        $low = $in['band']['lowered'] ?? null;
        $undo = $budget ? ($in['band']['undo'] ?? null) : null;
        $day = fn (string $date) => date('d/m', strtotime($date));
        // El día en que se vuelve a mirar: cuando ya pasaron los días cerrados
        $check = fn (string $date) => date('Y-m-d', strtotime($date . ' +' . ($wait + 1) . ' days'));
        $hold = fn (string $what, string $since, string $next) => $this->out('hold_prune', $data, "{$reading} El " . $day($since) . " {$what}.",
            "Esperar: se le dan {$days} para ver si vuelve a C. Si el " . $day($check($since)) . " sigue encima, toca {$next}." . $pruneText)
            + ['ladder' => ['hold' => true, 'what' => $what, 'since' => $since, 'until' => $check($since), 'days' => $wait, 'next' => $next]];

        if ($low && $low['closed'] < $wait) {
            return $hold('bajaste el presupuesto de ' . AdRules::money($low['from']) . ' a ' . AdRules::money($low['to']), $low['date'], 'otro batch');
        }
        // .187 (dueño, 2026-11-28, eligió "Podar y lanzar": "lo de podar y lanzar se debe hacer mucho antes de que el producto toque
        // el BE"): al entrar a la franja, el mismo día se apagan los que pierden y entra un batch nuevo; si en 3 días cerrados no
        // vuelve a C, se devuelve la última subida. Es el orden de la .123 (la .185 devolvía primero la subida)
        if ($batch && !$low) {
            $name = ($batch['name'] ?? null) ? 'el batch «' . $batch['name'] . '»' : 'un batch nuevo';
            $back = $undo ? 'la subida del ' . $day($undo['date']) . ': ' . AdRules::money($budget) . ' → ' . AdRules::money(self::backTo((float) $budget, (float) $undo['from'])) : null;
            if ($batch['closed'] < $wait) {
                return $hold("entró {$name}", $batch['date'], $back ? "devolver {$back}" : 'otro batch');
            }
            // "Pasaron 3 días cerrados desde que entró el batch «B0118» (09/11)": sirve igual si la campaña nunca estuvo en C
            $passed = 'Pasaron ' . ($batch['closed'] === 1 ? '1 día cerrado' : "{$batch['closed']} días cerrados") . " desde que entró {$name} (" . $day($batch['date']) . ')';
            if ($back) {
                return $this->out('step_down', $data, "{$passed} y sigue entre C y el break-even.",
                    'Devolver ' . $back . '. Si vuelve a C, se sube otra vez.', $budget, self::backTo((float) $budget, (float) $undo['from']))
                    + ['ladder' => ['hold' => false, 'what' => "entró {$name}", 'since' => $batch['date'], 'undo' => $undo['date'], 'days' => $wait]];
            }

            return $this->out('hold_prune', $data, "{$reading} {$passed} y no hay una subida reciente que devolver.",
                'Mantener, podar los caros y meter otro batch.' . $pruneText);
        }

        return $this->out('hold_prune', $data, $reading . ($low ? ' El ' . $day($low['date']) . ' bajaste el presupuesto y sigue encima de C.' : ''),
            'Mantener, podar los caros y meter creativos.' . $pruneText);
    }

    /**
     * `.144`: cómo va el último cambio de presupuesto de una campaña (PHP puro).
     * - waiting: todavía no pasaron $wait días cerrados desde que se subió o se bajó: no se sube otra vez;
     * - held: pasaron, y la ganancia por día de los últimos $wait días cerrados (compras de Meta × BE − gasto) no cayó más de
     *   $dropPct % contra la de los 7 días antes de subir: se puede volver a subir;
     * - fell: cayó: devolver la subida. Se mira siempre lo último: si se recupera, deja de pedirse. Se pide hasta UNDO_DAYS días
     *   después de la revisión; después ya mandan las otras reglas.
     * null: no hay cambios, la subida ya no está puesta, o no hay BE para medirla.
     *
     * @param array<string, array{spend: float, purchases: float}> $daily
     * @param list<array{date: string, at?: string, from: float, to: float}> $events los cambios de presupuesto
     * @return array{status: string, raise: bool, date: string, from: float, to: float, days: int, closed: int, until: string, before?: ?float, after?: ?float}|null
     */
    public static function raiseCheck(array $daily, array $events, ?float $budget, ?float $be, string $yesterday, int $wait, float $dropPct, int $climbDays = 0,
        float $climbMinPct = 0): ?array
    {
        if ($events === []) {
            return null;
        }
        usort($events, fn ($a, $b) => strtotime($a['at'] ?? $a['date']) <=> strtotime($b['at'] ?? $b['date']));
        $last = end($events);
        $raise = $last['to'] > $last['from'];
        $closed = max(0, (int) round((strtotime($yesterday) - strtotime($last['date'])) / 86400));
        $base = ['raise' => $raise, 'date' => $last['date'], 'from' => (float) $last['from'], 'to' => (float) $last['to'], 'days' => $wait, 'closed' => $closed,
            'until' => date('Y-m-d', strtotime($last['date'] . ' +' . ($wait + 1) . ' days'))];
        if ($closed < $wait) {
            return ['status' => 'waiting'] + $base;
        }
        if (!$be) {
            return null;
        }
        $gain = function (string $from, string $to) use ($daily, $be): ?float {
            $days = array_filter($daily, fn ($d) => $d >= $from && $d <= $to, ARRAY_FILTER_USE_KEY);

            return $days ? array_sum(array_map(fn ($d) => (float) $d['purchases'] * $be - (float) $d['spend'], $days)) / count($days) : null;
        };
        $last = null;
        if ($raise && !($budget !== null && $base['from'] >= $budget - 0.005)) {
            $before = $gain(date('Y-m-d', strtotime($base['date'] . ' -7 days')), date('Y-m-d', strtotime($base['date'] . ' -1 day')));
            $after = $gain(date('Y-m-d', strtotime($yesterday . ' -' . ($wait - 1) . ' days')), $yesterday);
            $fell = $before !== null && $after !== null && $after < $before - abs($before) * $dropPct / 100;
            // la que cayó se pide hasta UNDO_DAYS días después de la revisión; después ya mandan las otras reglas
            $last = $fell && $closed > $wait + self::UNDO_DAYS ? null
                : ['status' => $fell ? 'fell' : 'held', 'before' => $before !== null ? round($before, 2) : null, 'after' => $after !== null ? round($after, 2) : null] + $base;
        }

        // .185: si toda la escalera deja menos, eso manda (es la misma subida que devolver, con su porqué completo)
        return self::climb($events, $budget, $yesterday, $climbDays, $gain, $wait, $closed, $climbMinPct, $dropPct) ?? $last;
    }

    /**
     * `.185` (dueño, 2026-11-28: de la semana del 26/10 a la del 16/11 la publicidad
     * subió 73 % y la ganancia bajó 26 %; "siempre tenemos que priorizar la ganancia neta… pero teniendo mucho cuidado con dañar
     * la optimización de las campañas"): toda la escalera de subidas de los últimos
     * $climbDays días. Si desde la primera la campaña deja menos por día (sus últimos 7 días cerrados contra los 7 antes de esa
     * primera subida), se devuelve la última que sigue puesta; con la espera de siempre entre un cambio y otro, la siguiente, y
     * así hasta volver a donde dejaba más. null si no hay escalera, todavía no pasaron 7 días o deja igual o más.
     *
     * `.187` (la revisión del 2026-11-28: con una subida sola, la suerte de cada día pesa más que lo que cambió; sin margen se
     * devolvía la mitad de las subidas, buenas o malas): se juzga desde que el presupuesto está $minPct % encima de donde empezó
     * la escalera, y solo si deja $dropPct % menos o más (el mismo margen que una subida sola, `.144`).
     */
    private static function climb(array $events, ?float $budget, string $yesterday, int $climbDays, \Closure $gain, int $wait, int $closed, float $minPct = 0,
        float $dropPct = 0): ?array
    {
        if ($climbDays <= 0 || $budget === null) {
            return null;
        }
        $since = date('Y-m-d', strtotime("{$yesterday} -{$climbDays} days"));
        $raises = array_values(array_filter($events, fn ($e) => $e['to'] > $e['from'] && $e['date'] >= $since));
        $standing = array_values(array_filter($raises, fn ($e) => $e['from'] > 0 && $e['from'] < $budget - 0.005));
        if ($raises === [] || $standing === [] || $budget <= $raises[0]['from'] + 0.005 || $budget < $raises[0]['from'] * (1 + $minPct / 100) - 0.005) {
            return null;
        }
        $first = $raises[0];
        if ((strtotime($yesterday) - strtotime($first['date'])) / 86400 < self::CLIMB_WINDOW) {
            return null;
        }
        $before = $gain(date('Y-m-d', strtotime($first['date'] . ' -' . self::CLIMB_WINDOW . ' days')), date('Y-m-d', strtotime($first['date'] . ' -1 day')));
        $after = $gain(date('Y-m-d', strtotime($yesterday . ' -' . (self::CLIMB_WINDOW - 1) . ' days')), $yesterday);
        if ($before === null || $after === null || $after >= $before - abs($before) * $dropPct / 100) {
            return null;
        }
        $undo = end($standing);

        return ['status' => 'fell', 'raise' => true, 'date' => $undo['date'], 'from' => (float) $undo['from'], 'to' => (float) $undo['to'], 'days' => $wait, 'closed' => $closed,
            'until' => date('Y-m-d', strtotime($undo['date'] . ' +' . ($wait + 1) . ' days')), 'before' => round($before, 2), 'after' => round($after, 2),
            'climb' => ['since' => $first['date'], 'from' => (float) $first['from'], 'top' => (float) max(array_column($raises, 'to')), 'raises' => count($raises),
                'window' => self::CLIMB_WINDOW]];
    }

    /**
     * `.185`: el techo: la subida más baja que se devolvió (o se bajó después), de las que están en el historial de la campaña.
     * No tiene plazo: se levanta con un batch nuevo después de devolverla ($newAds) y el CPA debajo de C (en `decide`). PHP puro.
     *
     * `.187` (la revisión del 2026-11-28: una vez pasado, el techo seguía frenando cada subida): solo cuenta un techo encima del
     * presupuesto de hoy ($budget), el más cercano: el que la próxima subida cruzaría.
     *
     * @param list<string> $newAds los días en que entraron anuncios nuevos
     * @return ?array{level: float, date: string, batch_after: bool}
     */
    public static function ceiling(array $events, array $newAds = [], ?float $budget = null): ?array
    {
        usort($events, fn ($a, $b) => strtotime($a['at'] ?? $a['date']) <=> strtotime($b['at'] ?? $b['date']));
        $best = null;
        foreach ($events as $i => $r) {
            if ($r['to'] <= $r['from']) {
                continue;
            }
            foreach (array_slice($events, $i + 1) as $e) {
                if ($e['to'] < $e['from'] && $e['to'] < $r['to'] - 0.005) {
                    if (($budget === null || $r['to'] > $budget + 0.005) && ($best === null || $r['to'] < $best['level'])) {
                        $best = ['level' => (float) $r['to'], 'date' => $e['date']];
                    }
                    break;
                }
            }
        }

        return $best ? $best + ['batch_after' => (bool) array_filter($newAds, fn ($d) => $d > $best['date'])] : null;
    }

    /** `.185`: a dónde se devuelve una subida: a lo de antes, pero bajando como mucho un DOWN_CAP % de una vez. */
    public static function backTo(float $budget, float $from): float
    {
        return max(round($from, 2), round($budget * (1 - self::DOWN_CAP / 100), 2));
    }

    /**
     * `.145`: un producto Malo frena su gasto en cada ciudad. Entre C y BE, bajar el presupuesto (`decrease_pct`), una vez
     * cada `raise_wait_days` días cerrados (`.144`); debajo de C, mantener: nunca se sube. Con "No estoy de acuerdo" en la
     * misión del producto, vuelve a las reglas de siempre por 14 días (ProductWorth::stops).
     *
     * `.146` (dueño, 2026-11-16: "por qué ahora me está mandando a apagarla antes de bajarle el presupuesto a como estaba
     * antes"; ResistBarPro Aragua, 7 % encima del BE un día, dos días después de la subida que pidió la IA). En el break-even o
     * encima: primero se devuelve la subida reciente (en su espera, o la que no aguantó); después de bajar, se esperan los días
     * cerrados; se pausa de una vez solo si pierde claramente (`loser_be_margin_pct` encima del BE, o `loser_be_margin_purchases`
     * compras, como los creativos de la `.101`); apenas encima, baja como entre C y BE.
     */
    private function worthBad(array $in, array $w, string $data, ?float $cpa, float $c, ?float $be, ?float $budget, float $spend): array
    {
        $why = 'Producto Malo (efectividad ' . AdRules::num($w['effectiveness']) . " % en sus últimos {$w['orders']} pedidos): no van a llegar batches nuevos.";
        $over = $be && (($cpa !== null && $cpa >= $be) || ($cpa === null && $spend >= $c * $this->s['loser_spend_cpa']));
        $raise = $in['raise'] ?? null;
        if ($over) {
            if ($raise && $budget && ($raise['status'] === 'fell' || $raise['status'] === 'waiting' && $raise['raise'])) {
                $day = date('d/m', strtotime($raise['date']));

                return $this->out('undo_raise', $data, "{$why} Aquí está en el break-even o encima, y el {$day} subiste el presupuesto ("
                    . AdRules::money($raise['from']) . ' → ' . AdRules::money($raise['to']) . '): primero se devuelve la subida.',
                    'Devolver la subida: ' . AdRules::money($budget) . ' → ' . AdRules::money(self::backTo((float) $budget, (float) $raise['from'])) . ". Si en {$raise['days']} días cerrados sigue en el break-even o encima, se frena.",
                    $budget, self::backTo((float) $budget, (float) $raise['from'])) + ['worth' => $w];
            }
            if ($raise && $raise['status'] === 'waiting') {
                return $this->out('hold', $data, "{$why} Aquí está en el break-even o encima. El " . date('d/m', strtotime($raise['date'])) . ' bajaste el presupuesto ('
                    . AdRules::money($raise['from']) . ' → ' . AdRules::money($raise['to']) . '): se espera hasta el ' . date('d/m', strtotime($raise['until']))
                    . ", con {$raise['days']} días cerrados, antes del siguiente paso.", 'Mantener.') + ['worth' => $w];
            }
            $clear = $cpa === null || $cpa >= $be * (1 + $this->s['loser_be_margin_pct'] / 100)
                || (float) ($in['purchases3'] ?? 0) >= $this->s['loser_be_margin_purchases'];
            if ($clear) {
                return $this->out('pause_city', $data, "{$why} Aquí está en el break-even o encima.",
                    'Pausar la ciudad. Si decides seguir con el producto, marca «No estoy de acuerdo» en su misión.', $budget, null) + ['worth' => $w];
            }
            $to = $budget ? round($budget * (1 - $this->s['decrease_pct'] / 100), 2) : null;

            return $this->out('decrease', $data, "{$why} Aquí está apenas encima del break-even (menos de " . AdRules::num($this->s['loser_be_margin_pct'])
                . ' % y con menos de ' . AdRules::num($this->s['loser_be_margin_purchases']) . ' compras): baja antes de pausar.',
                'Bajar ' . AdRules::num($this->s['decrease_pct']) . ' %' . ($to ? ': ' . AdRules::money($budget) . ' → ' . AdRules::money($to) : '') . '.', $budget, $to)
                + ['worth' => $w];
        }
        if ($cpa === null || $cpa > $c) {
            if (($in['raise']['status'] ?? null) === 'waiting') {
                return $this->out('hold', $data, "{$why} " . self::raiseWaiting($in['raise']), 'Mantener.') + ['worth' => $w];
            }
            $to = $budget ? round($budget * (1 - $this->s['decrease_pct'] / 100), 2) : null;

            return $this->out('decrease', $data, "{$why} Aquí está entre C y el break-even.",
                'Bajar ' . AdRules::num($this->s['decrease_pct']) . ' %' . ($to ? ': ' . AdRules::money($budget) . ' → ' . AdRules::money($to) : '') . '.', $budget, $to)
                + ['worth' => $w];
        }

        return $this->out('hold', $data, "{$why} Aquí todavía paga (debajo de C), pero no se sube.", 'Mantener.') + ['worth' => $w];
    }

    /** `.144`: "Devolver la subida": la ganancia por día cayó después de subir. `.185`: o desde la primera subida de la escalera. */
    private function undoRaise(array $r, string $data, float $budget): array
    {
        $day = date('d/m', strtotime($r['date']));
        $to = self::backTo($budget, (float) $r['from']);
        $part = $to > (float) $r['from'] + 0.005 ? ' Como mucho un ' . self::DOWN_CAP . ' % de una vez, para no dañar la optimización.' : '';
        if ($cl = $r['climb'] ?? null) {
            $top = (float) ($cl['top'] ?? $budget);

            return $this->out('undo_raise', $data, 'Desde el ' . date('d/m', strtotime($cl['since'])) . ' subiste el presupuesto ' . ($cl['raises'] === 1 ? '1 vez' : "{$cl['raises']} veces")
                . ' (de ' . AdRules::money($cl['from']) . ' a ' . AdRules::money($top) . ($top > $budget + 0.005 ? '; hoy está en ' . AdRules::money($budget) : '') . ') y lo que deja bajó: ' . AdRules::money($r['before']) . ' por día antes de la primera subida, '
                . AdRules::money($r['after']) . " en los últimos {$cl['window']} días cerrados. Lo extra no está dejando dinero.",
                'Devolver la última subida (la del ' . $day . '): ' . AdRules::money($budget) . ' → ' . AdRules::money($to) . '.' . $part
                . " En {$r['days']} días cerrados se vuelve a mirar: si todavía deja menos que antes de subir, la anterior.", $budget, $to) + ['raise' => $r];
        }

        return $this->out('undo_raise', $data, "El {$day} subiste el presupuesto de " . AdRules::money($r['from']) . ' a ' . AdRules::money($r['to'])
            . ' y lo que deja bajó: ' . AdRules::money($r['before']) . ' por día antes de subir, ' . AdRules::money($r['after']) . " en los últimos {$r['days']} días cerrados.",
            'Devolver la subida: ' . AdRules::money($budget) . ' → ' . AdRules::money($to) . '.' . $part . " Si vuelve a ir bien, se puede subir otra vez en {$r['days']} días.",
            $budget, $to) + ['raise' => $r];
    }

    /** `.144`: por qué todavía no se sube: "Subiste el 06/11 ($30 → $36): se revisa el 10/11, con 3 días cerrados". */
    private static function raiseWaiting(array $r): string
    {
        $what = $r['raise'] ? 'subiste el presupuesto' : 'bajaste el presupuesto';

        return 'El ' . date('d/m', strtotime($r['date'])) . " {$what} (" . AdRules::money($r['from']) . ' → ' . AdRules::money($r['to']) . '): una subida a la vez. '
            . ($r['raise'] ? 'Se revisa' : 'Se puede volver a subir') . ' el ' . date('d/m', strtotime($r['until'])) . ", con {$r['days']} días cerrados.";
    }

    /**
     * `.111` (dueño, 2026-11-06: "darle tiempo a los batchs nuevos de recopilar datos, y no hacer muchos cambios que puedan
     * romper la optimización y el aprendizaje"): en las 24 horas después de un cambio grande, ningún otro. Subir, bajar o
     * pausar esperan, y dicen hasta cuándo y qué toca después. Donde se meten creativos solo se apagan los que pierden:
     * frenar pérdidas no es un cambio de presupuesto ni de creativos. (Si quedan menos de 2 batches vivos, UrgentList lanza
     * igual: esa regla va primero.)
     */
    private function cooldown(array $out, array $cool, array $prune, string $mode): array
    {
        $since = self::when($cool['at']) . ' ' . $cool['what'] . ', y tu regla es esperar ' . AdRules::num($cool['hours']) . ' horas para ver cómo resultó';
        $until = self::when($cool['until']) . ' (hora de Venezuela)';
        if (isset(self::BIG_CHANGES[$out['key']])) {
            return $this->out('wait', $out['data'], $out['reading'] . ' Pero ' . $since . '.',
                'Esperar hasta ' . $until . '. Después: ' . lcfirst((string) $out['proposal']))
                + ['cooldown' => $cool + ['held' => self::BIG_CHANGES[$out['key']]]];
        }
        if (in_array($out['key'], self::FEEDS, true) && $mode !== 'liquidation') {
            $names = $prune ? ' Apagar: ' . implode(', ', array_slice($prune, 0, 6)) . (count($prune) > 6 ? '…' : '') . '.' : '';

            // .125: "ningún cambio grande" (antes "nada": confundía cuando otra misión mandaba a apagar un creativo ahí)
            return array_merge($out, ['proposal' => ($prune ? 'Por ahora, solo apagar los que pierden.' : 'Por ahora, ningún cambio grande aquí.')
                . ' Los creativos nuevos, desde ' . $until . ': ' . $since . '.' . $names, 'cooldown' => $cool + ['held' => 'lanzar un batch']]);
        }

        return $out;
    }

    /** `.111`: "el 06/11 a las 20:10". */
    private static function when(string $at): string
    {
        return 'el ' . date('d/m', strtotime($at)) . ' a las ' . date('H:i', strtotime($at));
    }

    /**
     * `.79` (PHP puro): cuánto subir según qué tan debajo de C está el CPA de 3 días: menos de un 10 % → +10 %, del 10 % al
     * 25 % → +15 %, un 25 % o más → +20 %. Nunca más del 20 % (SCALE_CAP), aunque se cambie en Reglas.
     */
    public static function scalePct(float $cpa, float $c, array $s): float
    {
        $below = $c > 0 ? ($c - $cpa) / $c * 100 : 0;
        $pct = match (true) {
            $below >= $s['scale_big_below_pct'] => $s['scale_big_pct'],
            $below >= $s['scale_mid_below_pct'] => $s['scale_mid_pct'],
            default => $s['scale_small_pct'],
        };

        return (float) min(self::SCALE_CAP, $pct);
    }

    /**
     * Días cerrados seguidos (hasta ayer) con el CPA de 3 días en el break-even o encima.
     *
     * @param array<string, array{spend: float, purchases: float}> $daily fecha => gasto y compras de la campaña
     * @return array{days: int, start: ?string}
     */
    public static function streak(array $daily, float $be, string $yesterday, int $max = self::STREAK_MAX): array
    {
        $days = 0;
        $start = null;
        $day = new \DateTimeImmutable($yesterday);
        for ($i = 0; $i < $max; $i++) {
            $spend = 0.0;
            $purchases = 0.0;
            for ($k = 0; $k < 3; $k++) {
                $row = $daily[$day->modify("-{$k} day")->format('Y-m-d')] ?? null;
                $spend += $row['spend'] ?? 0;
                $purchases += $row['purchases'] ?? 0;
            }
            $above = $spend > 0 && ($purchases == 0 || $spend / $purchases >= $be);
            if (!$above) {
                break;
            }
            $days++;
            $start = $day->format('Y-m-d');
            $day = $day->modify('-1 day');
        }

        return ['days' => $days, 'start' => $start];
    }

    /**
     * El precio mínimo: con el CPA de Meta de hoy, el precio con el que todavía queda la utilidad del dueño después de
     * los gastos fijos (PHP puro). Sale de la versión del CPA de finanzas: lo cobrado y los costos por entrega y las
     * entregas por compra de Meta. Bajar el precio baja lo cobrado por entrega en lo mismo.
     *
     * @param array $v revenue, variable_costs, cogs, orders_delivered, purchases, fixed_pct, target_type, target_pct
     */
    public static function minPrice(array $v, float $price, float $cpa): ?float
    {
        $delivered = (float) ($v['orders_delivered'] ?? 0);
        $purchases = (float) ($v['purchases'] ?? 0);
        if ($delivered <= 0 || $purchases <= 0 || $price <= 0) {
            return null;
        }
        $perPurchase = $delivered / $purchases;           // entregas por cada compra de Meta
        $r = (float) $v['revenue'] / $delivered;          // lo cobrado por entrega (con el upsell)
        $var = (float) $v['variable_costs'] / $delivered; // costos variables por entrega
        $fixed = (float) ($v['fixed_pct'] ?? 0) / 100;
        $m = (float) ($v['target_pct'] ?? 0) / 100;
        if (($v['target_type'] ?? 'sales') === 'cost') {
            $rMin = ($cpa / $perPurchase + $var + (float) ($v['cogs'] ?? 0) / $delivered * $m) / (1 - $fixed);
        } else {
            if ($fixed + $m >= 1) {
                return null;
            }
            $rMin = ($cpa / $perPurchase + $var) / (1 - $fixed - $m);
        }

        return round($price - ($r - $rMin), 2);
    }

    /** Después de cambiar el precio: si quedó debajo del mínimo con el CPA de hoy, volver. */
    public function priceWatch(?array $change, ?float $min): ?string
    {
        if (!$change) {
            return null;
        }
        $text = 'El precio cambió hace poco (' . AdRules::money($change['from']) . ' → ' . AdRules::money($change['to']) . '): vigilar 3 días el CPA, la efectividad y el upsell.';
        if ($min !== null && $change['to'] < $change['from'] && $change['to'] < $min) {
            $text .= ' Con el CPA de hoy queda debajo de tu utilidad (mínimo ' . AdRules::money($min) . '): volver al precio anterior.';
        }

        return $text;
    }

    /**
     * Los mínimos de gasto de los ad sets contra el presupuesto de la campaña, y el presupuesto para los batches nuevos.
     * `.124` (dueño, 2026-11-09: el gasto mínimo va solo mientras el batch se prueba): ya no avisa que los mínimos son "bajos"
     * (con los probados sin mínimo, eso es lo normal); avisa de los batches que se prueban sin su mínimo ($noMin).
     *
     * @param list<string> $noMin los batches que todavía se prueban y no tienen gasto mínimo
     * @return string[]
     */
    public function budgetNotes(?float $budget, float $mins, int $newBatches, ?float $c, array $noMin = []): array
    {
        $notes = [];
        if ($budget && $mins > 0) {
            $share = $mins / $budget * 100;
            $notes[] = match (true) {
                $share > $this->s['mins_review_pct'] => 'Los mínimos de los ad sets son el ' . AdRules::num($share) . ' % del presupuesto: demasiado (más del ' . AdRules::num($this->s['mins_review_pct']) . ' %).',
                $share > $this->s['mins_ok_pct'] => 'Los mínimos de los ad sets son el ' . AdRules::num($share) . ' % del presupuesto: revisar.',
                default => null,
            } ?? '';
        }
        if ($budget && $c && $newBatches > 0) {
            $min = $c * $newBatches * $this->s['startup_min_mult'];
            $max = $c * $newBatches * $this->s['startup_max_mult'];
            if ($budget < $min) {
                $notes[] = "Para {$newBatches} " . ($newBatches === 1 ? 'batch nuevo' : 'batches nuevos') . ' el presupuesto debería estar entre ' . AdRules::money($min) . ' y ' . AdRules::money($max)
                    . ' (≈' . AdRules::money($c) . ' de mínimo por batch nuevo).';
            }
        }

        if ($noMin) {
            $notes[] = implode(', ', $noMin) . (count($noMin) === 1 ? ' todavía se prueba y no tiene' : ' todavía se prueban y no tienen')
                . ' gasto mínimo: puede que Meta no ' . (count($noMin) === 1 ? 'lo' : 'los') . ' muestre. Tu regla: el CPA del nombre de la campaña' . ($c ? ' (o tu C, ' . AdRules::money($c) . ')' : '')
                . ' por día, mientras se prueba.';
        }

        return array_values(array_filter($notes));
    }

    /**
     * La urgencia de un producto (U1 a U5) y cuántos batches pedir.
     *
     * @param array $p mode, cities (claves de acción), healthy (creativos ganadores sanos), failing (ganadores que fallan),
     *                 stock_all_out (bool)
     * @return array{level: int, label: string, batches: string, reasons: string[]}
     */
    public function urgency(array $p): array
    {
        $actions = $p['cities'] ?? [];
        $reasons = [];
        // .79: sin C ni BE en ninguna ciudad no se puede juzgar nada: no es "urgente" ni se piden creativos (2026-11-02,
        // Termafit salía "U1 · sin creativos ganadores sanos" solo porque era nuevo)
        $noTarget = $actions !== [] && array_diff($actions, ['no_target']) === [];
        $level = match (true) {
            in_array($p['mode'] ?? 'normal', ['paused', 'abandoned'], true) => 5,
            (bool) ($p['stock_all_out'] ?? false) => 5,
            $noTarget => 5,
            (bool) array_intersect($actions, ['intervene', 'decrease', 'pause_city']) || (int) ($p['healthy'] ?? 0) === 0 && $actions => 1,
            (bool) array_intersect($actions, ['hold_prune', 'step_down', 'undo_raise']) || (int) ($p['failing'] ?? 0) > 0 => 2,
            in_array('scale', $actions, true) => 3,
            default => 4,
        };
        if ($level === 5) {
            $reasons[] = match (true) {
                in_array($p['mode'] ?? 'normal', ['paused', 'abandoned'], true) => 'Producto en pausa o abandonado',
                (bool) ($p['stock_all_out'] ?? false) => 'Sin stock',
                default => 'Sin CPA objetivo ni break-even: no se puede juzgar',
            };
        }
        if (array_intersect($actions, ['intervene', 'decrease', 'pause_city'])) {
            $reasons[] = 'Ciudades en el break-even o encima';
        }
        if ((int) ($p['healthy'] ?? 0) === 0 && $actions && $level < 5) {
            $reasons[] = 'Sin creativos ganadores sanos';
        }
        if ((int) ($p['failing'] ?? 0) > 0) {
            $reasons[] = $p['failing'] . ' ' . ($p['failing'] == 1 ? 'ganador que empieza a fallar' : 'ganadores que empiezan a fallar');
        }
        $batches = ($p['mode'] ?? 'normal') === 'liquidation' ? '0' : self::BATCHES[$level];
        $label = $noTarget && $level === 5 && !in_array($p['mode'] ?? 'normal', ['paused', 'abandoned'], true) && !($p['stock_all_out'] ?? false)
            ? 'U5 · sin CPA de referencia' : self::URGENCY[$level];

        return ['level' => $level, 'label' => $label, 'batches' => $batches, 'reasons' => $reasons];
    }

    /**
     * `.117` (dueño, 2026-11-09: "cuando una campaña se apaga, se debe esperar a tener 3 batch nuevos otra vez para reactivarla
     * con esos 3 batchs, no se tiene que acelerar el proceso únicamente por esa ciudad"): qué hacer con una campaña apagada.
     * Si ya se prendió otra vez con batches nuevos y volvió a perder, se recomienda dejar el producto ahí (lo decide él);
     * si no, sale cuando hay 3 batches nunca publicados en esa ciudad. Mientras tanto, nada: no se piden batches por ella.
     *
     * @param array{mode: string, c: ?float, be: ?float, city_free: bool, available: bool, dismissed: bool, offers: list<array>, status_events: list<array>,
     *     new_ads: list<string>, daily: array<string, array>, today: string} $in city_free: no hay otra campaña prendida de ese producto en la ciudad
     * @return ?array la acción (relaunch o left_city), o null si no hay nada que hacer
     */
    public function relaunch(array $in): ?array
    {
        $c = $in['c'] ?? null;
        if (!$c || ($in['mode'] ?? 'normal') !== 'normal' || !($in['city_free'] ?? true) || !($in['available'] ?? true) || ($in['dismissed'] ?? false)) {
            return null;
        }
        if ($lost = self::lostAfterRelaunch($in['status_events'] ?? [], $in['new_ads'] ?? [], $in['daily'] ?? [], (float) $c, $in['be'] ?? null)) {
            return strtotime($lost['off']) >= strtotime($in['today'] . ' -' . self::LEFT_NOTICE_DAYS . ' days')
                ? $this->out('left_city', '', 'La volviste a prender con batches nuevos el ' . date('d/m', strtotime($lost['on'])) . ' y también perdió.', 'Recomendación: dejar el producto en esta ciudad. Lo decides tú.')
                : null;
        }
        $need = (int) $this->s['relaunch_batches'];
        if (count($in['offers'] ?? []) < $need) {
            return null;
        }
        $min = round($c * $need * $this->s['startup_min_mult'], 2);
        $max = round($c * $need * $this->s['startup_max_mult'], 2);

        return $this->out('relaunch', '', "Hay {$need} batches que nunca se publicaron en esta ciudad.",
            "Prenderla solo con esos {$need} y un presupuesto de arranque entre " . AdRules::money($min) . ' y ' . AdRules::money($max) . ' por día.', $max, $min);
    }

    /** `.117`: se apagó, se prendió otra vez con anuncios nuevos, volvió a apagarse y no vendió debajo del BE. PHP puro. */
    private static function lostAfterRelaunch(array $events, array $newAds, array $daily, float $c, ?float $be): ?array
    {
        $turnsOff = fn ($e) => $e['from'] === 'ACTIVE' && $e['to'] !== 'ACTIVE';
        $off = $on = null;
        $before = false;
        foreach (array_reverse(array_values($events)) as $e) {
            if ($off === null) {
                $off = $turnsOff($e) ? $e : null;
            } elseif ($on === null) {
                $on = $e['to'] === 'ACTIVE' ? $e : null;
            } elseif ($turnsOff($e)) {
                $before = true;
                break;
            }
        }
        if (!$before || !$be || !array_filter($newAds, fn ($d) => abs(strtotime($d) - strtotime($on['date'])) <= 2 * 86400)) {
            return null;
        }
        $between = array_filter($daily, fn ($d) => $d >= $on['date'] && $d <= $off['date'], ARRAY_FILTER_USE_KEY);
        $spend = array_sum(array_column($between, 'spend'));
        $buys = array_sum(array_column($between, 'purchases'));

        return $spend >= $c && ($buys <= 0 || $spend / $buys >= $be) ? ['on' => $on['date'], 'off' => $off['date']] : null;
    }

    /**
     * Qué producir: iteraciones de un ganador, un concepto nuevo o un ángulo nuevo, y creativos de arriba del embudo si
     * las campañas están saturadas.
     *
     * @param array $p mode, winner (['label', 'iterate']|null), saturated (ciudades), main_angle, rested (.116: los ángulos en
     *                 descanso), rest_batches, bank (los B#### aprobados sin testear), needed (lo que se pedía antes de restar la banca)
     * @return string[]
     */
    public function nextWork(array $p, string $batches): array
    {
        $bank = $p['bank'] ?? [];
        if ($batches === '0') {
            return [match (true) {
                ($p['mode'] ?? '') === 'liquidation' => 'En liquidación: sin creativos nuevos.',
                $bank !== [] && ($p['needed'] ?? '0') !== '0' => 'La banca alcanza: ' . implode(', ', $bank) . ' ' . (count($bank) === 1 ? 'está aprobado' : 'están aprobados') . ' sin testear.',
                default => 'Sin trabajo para este producto.',
            }];
        }
        $out = [];
        if ($w = $p['winner'] ?? null) {
            $out[] = 'Iteraciones de ' . $w['label'] . ': el mismo concepto, cambiando ' . ($w['iterate'] ?? 'el hook') . '.';
        } elseif (($p['main_angle'] ?? null) && in_array($p['main_angle'], $p['rested'] ?? [], true)) {
            $out[] = 'Otro ángulo: ' . $p['main_angle'] . ' descansa porque perdieron sus últimos ' . (int) ($p['rest_batches'] ?? 3) . ' batches.';
        } else {
            $out[] = 'Un concepto nuevo' . (($p['main_angle'] ?? null) ? ' dentro de ' . $p['main_angle'] : '') . '.';
        }
        if ($p['saturated'] ?? []) {
            $out[] = 'Creativos de arriba del embudo: frecuencia alta en ' . implode(', ', $p['saturated']) . '.';
        }

        return $out;
    }

    private function out(string $key, string $data, string $reading, ?string $proposal, ?float $from = null, ?float $to = null): array
    {
        $label = self::ACTIONS[$key]['label'];
        if (in_array($key, ['scale', 'decrease', 'step_down', 'undo_raise'], true)) {
            $label .= $from && $to ? ' ' . AdRules::money($from) . ' → ' . AdRules::money($to) : '';
        }

        return ['key' => $key, 'label' => $label, 'tone' => self::ACTIONS[$key]['tone'], 'data' => $data, 'reading' => $reading,
            'proposal' => $proposal, 'from' => $from, 'to' => $to];
    }
}
