<?php

namespace App\Services\Meta\Queue;

/**
 * Qué encargos proponer cada mañana (Etapa 5, paso 4b), en PHP puro y con las reglas del dueño. La IA solo los redacta.
 * - Cuántos: lo que pide la urgencia (ya con la banca restada), menos lo que ya se propuso hoy, hasta la capacidad de los
 *   editores. Primero el mínimo de cada producto y después, si sobra, hasta el máximo.
 * - En qué orden, como decidió el dueño: lo que está en el break-even o encima y todavía se puede salvar (U1, U2), los
 *   ganadores para escalar (U3) y el resto (U4); dentro, más dinero en riesgo primero. Nunca un producto sin stock, en
 *   pausa, abandonado ni en liquidación.
 * - Qué: con un ganador con volumen, iteraciones de ese ganador; si no, un concepto nuevo dentro del ángulo principal, o
 *   un ángulo nuevo si ese ángulo descansa (`.116`, Products\AngleRest: perdieron sus últimos 3 batches); si la campaña se
 *   satura, creativos de arriba del embudo.
 * - El creativo de referencia: consistencia entre ciudades > volumen > distancia al CPA objetivo. La ciudad de
 *   aprendizaje: la que más vendió en 7 días y tiene stock.
 * - `.65`: los batches del testeo (Products\TestingPhase::candidates) van después de U1 y U2 y antes de lo demás. Los
 *   ángulos que perdieron en un testeo no reciben más encargos, y un ángulo nuevo es primero uno de la ficha sin probar.
 * - `.116` (dueño, 2026-11-09): la IA ya no inventa ángulos que le lleguen al líder. Si no queda ninguno disponible, el
 *   encargo sale con needs_angle: no se pide, y la IA se lo propone solo al dueño en su calendario. Lo que él elija (chosen)
 *   es el ángulo del siguiente encargo.
 */
final class ProposalRules
{
    /** Las ciudades que no sirven para aprender: se pausan, se dejan o no venden el producto. */
    private const NO_CITY = ['pause_city'];

    private const CROSS_ORDER = ['transversal' => 0, 'city_sensitive' => 1];

    /** `.99`: qué prueba cada pieza de una iteración, según lo que hay que cambiar del video del ganador (PieceRules::TESTS). */
    private const PIECE_TEST = ['hook' => 'hook', 'after_hook' => 'after_hook', 'middle' => 'middle', 'close' => 'close', 'click' => 'click', 'format' => 'format'];

    /**
     * `.88` (dueño, 2026-11-03: "que le aparezca todo lo que tengamos que hacer… sin contar cuántos editores tenemos"): un
     * encargo por cada fecha que le falta a cada producto (DemandPlanner), sin tope de editores, del producto más urgente al
     * menos. `.65`: el testeo va después de lo que pierde dinero (U1 y U2) y antes de lo demás.
     *
     * @param array<int, array> $decisions MetaDecisions::compute
     * @param array<int, list<string>> $quotas producto => las fechas (Y-m-d) de los encargos que le faltan
     * @param list<list<array>> $testing .65: los batches que faltan de los productos en testeo, por producto (ya armados)
     * @param array<int, int> $done los que ya se pidieron hoy de ese producto (para variar el tipo: el primero, el segundo…)
     * @param array{skip?: list<int>, prev?: array<int, list<string>>} $iterations `.133`: los creativos que hoy no se iteran
     *        (su variación anterior no tiene resultado o ya se le probó todo) y los tipos de la última variación de cada uno
     * @param bool $anyStock `.175`: "Adelantar" del líder no mira el stock (el dueño: "nosotros testeamos sin stock, y dependiendo
     *        de los resultados de las campañas decidimos si compramos stock o no")
     * @param array<int, array{iterate_only: bool}> $urgent `.224` (meta-ads-3): los productos con una ciudad que espera el batch
     *        urgente de la escalera: se piden sin mirar el stock; sin ficha (iterate_only), como variación de un creativo que
     *        funciona y está libre (IterationRules), o needs_reference si no queda ninguno
     * @return list<array{product_id: int, product: string, kind: string, angle_code: ?string, reference_id: ?int, reference: ?string,
     *     reference_type: ?string, city_id: ?int, city: ?string, format: string, iterate: ?string, urgency: ?int, reason: string, due: string}>
     */
    public static function plan(array $decisions, array $quotas, array $testing = [], array $done = [], array $iterations = [], bool $anyStock = false,
        array $urgent = []): array
    {
        $products = [];
        foreach ($decisions as $pid => $d) {
            $dates = array_values($quotas[$pid] ?? []);
            // .224: el urgente de la escalera se pide aunque la ciudad no tenga stock (se testea sin stock, como «Adelantar»)
            $u = $urgent[$pid] ?? null;
            $city = self::city($d['campaigns'] ?? [], $anyStock || $u !== null);
            // .224: si la única que espera ya salió en «Pausa» por el tope de «Reglas» (y se destrabó), el pedido es para ella
            if ($city === null && $u !== null) {
                $waits = array_filter($d['campaigns'] ?? [], fn ($c) => ($c['active'] ?? false) && !empty($c['action']['ladder']['await']));
                $city = $waits ? ['city_id' => reset($waits)['city_id'] ?? null, 'city' => reset($waits)['city'] ?? null] : null;
            }
            // .188: en liquidación, lo que pide DemandPlanner (solo con alguna ciudad con unidades de sobra)
            if ($dates === [] || $city === null || \App\Services\Meta\Products\ProductModes::stopped($d['product']['mode'] ?? 'normal')) {
                continue;
            }
            $products[] = ['d' => $d, 'level' => (int) ($d['plan']['urgency']['level'] ?? 9), 'risk' => (float) ($d['plan']['money_at_risk'] ?? 0),
                'dates' => $dates, 'done' => (int) ($done[$pid] ?? 0), 'city' => $city, 'iterate_only' => (bool) ($u['iterate_only'] ?? false)];
        }
        usort($products, fn ($a, $b) => [$a['level'], -$a['risk'], $a['d']['product']['name']] <=> [$b['level'], -$b['risk'], $b['d']['product']['name']]);

        $out = [];
        $add = function (array $p) use (&$out, $iterations) {
            foreach ($p['dates'] as $n => $date) {
                $out[] = ($p['iterate_only'] ? self::variation($p['d'], $p['city'], $iterations) : self::one($p['d'], $p['done'] + $n, $p['city'], $iterations)) + ['due' => $date];
            }
        };
        array_map($add, array_filter($products, fn ($p) => $p['level'] <= 2));
        foreach ($testing as $items) {
            array_push($out, ...$items);
        }
        array_map($add, array_filter($products, fn ($p) => $p['level'] > 2));

        return $out;
    }

    /** "2–3" → [2, 3]; "1" → [1, 1]; "0–1" → [0, 1]. */
    public static function range(string $batches): array
    {
        $parts = array_map('intval', preg_split('/[–-]/u', $batches));

        return [min($parts), max($parts)];
    }

    /** El tipo del encargo número $n de un producto (0 = el primero). */
    public static function kind(array $work, int $n): string
    {
        $winner = $work['winner'] ?? null;
        $rested = ($work['main_angle'] ?? null) !== null && in_array($work['main_angle'], $work['rested'] ?? [], true);
        $primary = ($work['chosen'] ?? null) !== null ? 'new_angle' : ($winner ? 'iteration' : ($rested ? 'new_angle' : 'new_concept'));
        $sequence = [$primary];
        if ($work['saturated'] ?? []) {
            $sequence[] = 'top_funnel';
        }
        $sequence[] = $primary === 'iteration' ? 'new_concept' : ($winner ? 'iteration' : 'new_concept');

        return $sequence[min($n, count($sequence) - 1)];
    }

    private static function one(array $d, int $n, array $city, array $iterations = []): array
    {
        $work = $d['plan']['work'] ?? [];
        // .133 (dueño: "me parece raro que el sistema pida dos veces que haga iteraciones de hook de un mismo creativo"): un
        // creativo con una variación sin resultado no se itera; la siguiente no repite el tipo de la anterior
        $test = null;
        if ($w = $work['winner'] ?? null) {
            $natural = ($w['type'] ?? null) === 'image' ? 'format'
                : (($w['iterate_key'] ?? null) === null ? 'winner_hook' : (self::PIECE_TEST[$w['iterate_key']] ?? 'iteration'));
            $test = in_array((int) $w['id'], $iterations['skip'] ?? [], true) ? null : IterationRules::nextTest($natural, $iterations['prev'][(int) $w['id']] ?? []);
            if ($test === null) {
                $work['winner'] = null;
            } elseif ($test !== $natural) {
                $work['winner']['iterate'] = $test === 'format' ? 'el formato: el mismo mensaje en otro formato' : 'el hook (los primeros segundos)';
            }
        }
        // .65: un ángulo que perdió en un testeo no recibe más encargos; un ángulo nuevo es primero uno de la ficha sin probar
        // .116: tampoco uno en descanso; y lo que eligió el dueño va primero
        $pa = ($d['profile_angles'] ?? []) + ['order' => [], 'lost' => [], 'used' => [], 'chosen' => null];
        $chosen = $pa['chosen'];
        $blocked = array_values(array_diff(array_merge($pa['lost'], $work['rested'] ?? []), [$chosen]));
        $kind = self::kind(['chosen' => $chosen] + $work, $n);
        $winner = $work['winner'] ?? null;
        $failedAngle = $work['main_angle'] ?? null;
        $available = array_values(array_diff($pa['order'], $blocked));
        $mainAngle = $failedAngle !== null && in_array($failedAngle, $blocked, true) ? ($available[0] ?? null) : $failedAngle;
        // .99 (dueño: "tengo que desarrollar tres piezas del ángulo nervio vago"): un concepto nuevo siempre dice de qué
        // ángulo; si no se sabe el principal, el primero de la ficha que no perdió
        $conceptAngle = $chosen ?? $mainAngle ?? ($available[0] ?? null);
        $tried = array_merge($pa['used'], array_filter(array_column($d['creatives'] ?? [], 'angle_code')));
        $untried = array_values(array_diff($available, $tried))[0] ?? null;
        $fresh = $kind === 'new_angle' ? ($chosen ?? $untried ?? $available[0] ?? null) : null;
        $ref = match ($kind) {
            'iteration' => $winner ? ['id' => $winner['id'], 'label' => $winner['label'], 'type' => $winner['type'] ?? null, 'angle' => $winner['angle'] ?? null] : null,
            'new_angle' => null,
            default => self::reference($d['creatives'] ?? [], $conceptAngle),
        };
        $iterate = match ($kind) {
            'iteration' => ($ref['type'] ?? null) === 'image' ? 'el formato: la imagen ganadora pasa a video' : ($winner['iterate'] ?? 'el hook (los primeros segundos)'),
            'top_funnel' => 'creativos de arriba del embudo: para gente que todavía no conoce el problema ni el producto',
            'new_angle' => $chosen !== null ? "el ángulo que eligió el dueño ({$chosen})" : 'otro ángulo' . ($fresh ? ($fresh === $untried ? " de tu ficha que todavía no se probó ({$fresh})" : " de tu ficha ({$fresh})") : '') . ': '
                . ($failedAngle ? "{$failedAngle} descansa porque perdieron sus últimos " . (int) ($work['rest_batches'] ?? 3) . ' batches' : 'sin un ángulo que funcione'),
            default => 'un concepto nuevo' . ($conceptAngle ? " dentro de {$conceptAngle}" : ''),
        };
        $u = $d['plan']['urgency'];
        $angle = $kind === 'new_angle' ? $fresh : ($kind === 'iteration' ? ($ref['angle'] ?? $mainAngle) : $conceptAngle);

        return [
            'product_id' => (int) $d['product']['id'], 'product' => $d['product']['name'], 'kind' => $kind,
            'angle_code' => $angle,
            // .116: no queda ningún ángulo disponible: este encargo no se pide, y la IA se lo propone al dueño
            'needs_angle' => $kind !== 'iteration' && $angle === null,
            'reference_id' => $ref['id'] ?? null, 'reference' => $ref['label'] ?? null, 'reference_type' => $ref['type'] ?? null,
            'city_id' => $city['city_id'], 'city' => $city['city'], 'format' => 'video', 'iterate' => $iterate, 'urgency' => (int) $u['level'],
            // .99: qué prueba cada pieza (una iteración: el hook, un tramo o el formato; lo demás, el tipo del encargo)
            // .128: sin nada flojo es un ganador sano (la hipótesis no dice que el hook rate fue bajo); .133: sin repetir el tipo
            'piece_test' => $kind !== 'iteration' ? $kind : $test,
            'reason' => $u['label'] . ($u['reasons'] ? ': ' . implode('; ', $u['reasons']) : '') . '.',
        ];
    }

    /**
     * `.224` (meta-ads-3; dueño, 14/12/2026, sin ficha: "una variación de un creativo que funciona, con la plantilla y sin la
     * IA"): el batch urgente de la escalera de un producto sin ficha. Una variación (sin ideas nuevas) del ganador o, si está
     * ocupado, del primero libre de references(), con la regla de una variación a la vez y sin repetir el tipo (`.133`,
     * IterationRules: los de $iterations['skip'] tienen una variación sin resultado), y nunca de uno que descansa (`.116`). Si no queda ninguno libre, needs_reference:
     * no se pide y la misión dice por qué. Lo redacta la plantilla (QueueWriter::example), nunca la IA.
     */
    private static function variation(array $d, array $city, array $iterations = []): array
    {
        $work = $d['plan']['work'] ?? [];
        $w = $work['winner'] ?? null;
        $pool = $w ? [['id' => $w['id'], 'label' => $w['label'], 'type' => $w['type'] ?? null, 'angle' => $w['angle'] ?? null, 'iterate_key' => $w['iterate_key'] ?? null]] : [];
        foreach (self::references($d['creatives'] ?? [], null) as $r) {
            if (!$w || (int) $r['id'] !== (int) $w['id']) {
                $pool[] = $r + ['iterate_key' => null];
            }
        }
        $ref = null;
        $test = null;
        // Revisión de la .224: tampoco uno que descansa (`.116`, «No pidas más versiones»: su ángulo descansa o perdieron sus
        // últimas iteraciones). El ganador ya viene sin esos (MetaDecisions)
        $rested = array_map('intval', array_column(array_filter($d['creatives'] ?? [], fn ($c) => !empty($c['rest'])), 'id'));
        foreach ($pool as $r) {
            if (in_array((int) $r['id'], $iterations['skip'] ?? [], true) || in_array((int) $r['id'], $rested, true)) {
                continue;
            }
            $natural = ($r['type'] ?? null) === 'image' ? 'format' : ($r['iterate_key'] === null ? 'winner_hook' : (self::PIECE_TEST[$r['iterate_key']] ?? 'iteration'));
            if (($test = IterationRules::nextTest($natural, $iterations['prev'][(int) $r['id']] ?? [])) !== null) {
                $ref = $r;
                break;
            }
        }
        $u = $d['plan']['urgency'];
        // Revisión de la .224: la hipótesis dice lo mismo que prueban las piezas ($test, no el tipo de la referencia): el ganador,
        // lo que pide arreglar su video (como one()); después, el formato o hooks nuevos
        $iterate = match (true) {
            $ref === null => null,
            $test === 'format' => ($ref['type'] ?? null) === 'image' ? 'el formato: la imagen ganadora pasa a video' : 'el formato: el mismo mensaje en otro formato',
            $w !== null && (int) $ref['id'] === (int) $w['id'] && $test === $natural && ($w['iterate'] ?? null) !== null => (string) $w['iterate'],
            default => 'el hook (los primeros segundos)',
        };

        return [
            'product_id' => (int) $d['product']['id'], 'product' => $d['product']['name'], 'kind' => 'iteration', 'angle_code' => $ref['angle'] ?? null,
            'needs_angle' => false, 'needs_reference' => $ref === null, 'iterate_only' => true,
            'reference_id' => $ref['id'] ?? null, 'reference' => $ref['label'] ?? null, 'reference_type' => $ref['type'] ?? null,
            'city_id' => $city['city_id'], 'city' => $city['city'], 'format' => 'video', 'iterate' => $iterate, 'urgency' => (int) $u['level'],
            'piece_test' => $ref === null ? null : $test,
            'reason' => $u['label'] . ($u['reasons'] ? ': ' . implode('; ', $u['reasons']) : '') . '.',
        ];
    }

    /** La mejor referencia de un ángulo (o de todo el producto): consistencia entre ciudades > volumen > distancia a C. */
    private static function reference(array $creatives, ?string $angle): ?array
    {
        return self::references($creatives, $angle)[0] ?? null;
    }

    /**
     * `.224`: las referencias posibles en orden (la de reference() es la primera): los creativos activos que funcionan o casi
     * (proven, promising, intermediate, failing), de ese ángulo si los hay; consistencia entre ciudades > volumen > CPA.
     *
     * @return list<array{id: int, label: string, type: ?string, angle: ?string}>
     */
    private static function references(array $creatives, ?string $angle): array
    {
        $pool = array_filter($creatives, fn ($c) => ($c['active'] ?? false) && in_array($c['verdict']['key'] ?? null, ['proven', 'promising', 'intermediate', 'failing'], true));
        if ($angle !== null && array_filter($pool, fn ($c) => ($c['angle_code'] ?? null) === $angle)) {
            $pool = array_filter($pool, fn ($c) => ($c['angle_code'] ?? null) === $angle);
        }
        usort($pool, fn ($a, $b) => [self::CROSS_ORDER[$a['cross']['key'] ?? ''] ?? 2, -($a['week']['purchases'] ?? 0), $a['week']['cpa'] ?? INF]
            <=> [self::CROSS_ORDER[$b['cross']['key'] ?? ''] ?? 2, -($b['week']['purchases'] ?? 0), $b['week']['cpa'] ?? INF]);

        return array_map(fn ($c) => ['id' => $c['id'], 'label' => $c['label'], 'type' => $c['type'] ?? null, 'angle' => $c['angle_code'] ?? null], $pool);
    }

    /**
     * La ciudad de aprendizaje: activa, con stock (o sin dato de stock) y la que más vendió en 7 días. `.175`: con $anyStock
     * (lo que adelanta el líder), aunque no haya stock: se testea sin mercancía.
     */
    public static function city(array $campaigns, bool $anyStock = false): ?array
    {
        $ok = array_filter($campaigns, fn ($c) => ($c['active'] ?? false) && ($anyStock || ($c['stock'] ?? 1) > 0)
            && !in_array($c['action']['key'] ?? null, self::NO_CITY, true) && ($c['action']['label'] ?? null) !== 'No se vende aquí');
        if (!$ok) {
            return null;
        }
        uasort($ok, fn ($a, $b) => ($b['purchases7'] ?? 0) <=> ($a['purchases7'] ?? 0));
        $c = reset($ok);

        return ['city_id' => $c['city_id'] ?? null, 'city' => $c['city'] ?? null];
    }
}
