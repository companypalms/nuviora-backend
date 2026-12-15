<?php

namespace App\Services\Replenishment;

/**
 * El cálculo del plan de inventario (Módulo 5 de Fran, entrega 3). Es puro: recibe todos los datos ya armados (PlanData)
 * y devuelve el plan, sin leer ni escribir la base. Así cada caso del §129 se prueba con datos exactos.
 *
 * Orden interno (§54): demanda → stock e incoming → exceso y déficit → traslados → déficit nacional → compra → reparto de
 * la compra → paradas de la ruta. Todo por producto + variante + almacén (§7–§9).
 *
 * Demanda (§22–§35), por producto + variante + almacén:
 * - D7, D14 y D30 = unidades entregadas por día en cada ventana (§30). Los pedidos Sin Stock de la ciudad suman según su %
 *   (§24, §25) y se reparten entre los almacenes de la ciudad según lo que entrega cada uno. Se combinan tasas, no conteos
 *   (§31). Con poco histórico, las ventanas que no existen no cuentan como cero: se re-normalizan los pesos (§29).
 * - Tendencia por producto + ciudad (§32–§35): el ritmo reciente (D7 y, si hay, los pedidos de los últimos días todavía sin
 *   madurar × la efectividad madura) contra la ventana más larga. Si el cambio pasa el umbral de "estable", el forecast se
 *   mueve la mitad del camino hacia el ritmo reciente; todo el camino si Meta lo confirma (§36–§39, §41, §77). Decisión
 *   nuestra (confirmar con Fran).
 * - Campañas todas pausadas (§39) o producto Pausado (§13): el forecast se multiplica por el % de demanda de un producto
 *   pausado (no llega a cero: puede haber demanda orgánica).
 * - Producto nuevo (§26): sin histórico suficiente usa los pedidos de prueba × efectividad y las compras de Meta, con
 *   confianza baja.
 *
 * Forecast vs compra (§44–§46): el forecast es lo que se cree que se consumirá; la compra ideal llega a la cobertura
 * objetivo + seguridad; la recomendada se ajusta por rentabilidad: CPA sobre el Break-even = sin seguridad y sin tendencia
 * al alza (§43); CPA entre Target y Break-even = sin seguridad (§42); Liquidación, Descontinuado o producto muriendo
 * (tendencia a la baja con campañas pausadas o CPA negativo) = no comprar (§13, §75).
 *
 * Traslados antes que compras (§50–§54): cada almacén apunta a cubrir los mismos días (§51, §52), nunca se deja el origen
 * por debajo de su objetivo (§53), no se usa lo reservado (§123), no se manda a una ciudad donde el producto no se vende
 * (§122), primero dentro de la misma ciudad (§11) y luego dentro de la ruta (§62). Mínimo de traslado (§68–§71): una parada
 * se visita si entre lo que entra y lo que sale suma el mínimo; un traslado se mantiene solo si su origen y su destino se
 * visitan. La compra llega al almacén de recepción del proveedor (§20) y de ahí se reparte con traslados que dependen de
 * la recepción (§57–§59).
 *
 * .210 (dueño, 05/12/2026, «apruebo»): los días sin stock (de la foto diaria) no cuentan como "no se vendió": lo entregado
 * se divide solo entre los días con mercancía. La primera compra de un producto (en testeo o nunca comprado) la decide el
 * dueño: desde la .216 (07/12/2026) ya viene con su ideal y una nota para que la revise; en liquidación sigue en 0, con el
 * ideal en la nota.
 *
 * .211 (dueño, 05/12/2026, «apruebo»), las cuentas con el tiempo:
 * - la compra dura los días que elige el dueño (la cobertura) contados desde que llega: lo que se vende mientras viene en
 *   camino (el proveedor + el traslado desde donde recibe) también se compra, con la seguridad; lo que ya viene cuenta el
 *   día que llega, y lo que llega después de ese plazo no cuenta;
 * - lo de "Sin Stock" son clientes que esperan: piezas que se deben, no ritmo de venta (el ritmo ya sale de los días con
 *   stock; solo en una ventana sin ningún día con stock sirven de ritmo). Cuentan completos si el producto tuvo stock en esa
 *   ciudad hace 14 días o menos (el interés del cliente sigue intacto); si no, por su %. Los que pidan en los días sin stock
 *   antes de que llegue la compra también esperan;
 * - un almacén solo presta lo que le sobra hoy: lo que tiene menos lo que vende hasta que le llega lo suyo, con la seguridad;
 * - la compra se calcula una vez por ciudad y se reparte entre sus almacenes; si no alcanza (traslados o compra), cada pieza
 *   va al que le faltan más días, así todos quedan parejos;
 * - la tendencia también usa solo los días con stock: un producto agotado no parece que "se muere".
 *
 * .212 (dueño, 05/12/2026, «apruebo»): proveedores y bultos. Si el producto tiene bulto, la compra se redondea al bulto más
 * cercano (la nota da la otra opción con sus días); con tallas libres se reparte para quedar con los mismos días, con tallas
 * fijas se piden los bultos que pide la talla que más necesita. Lo que sobra por redondear se queda donde llega la compra.
 * Si lo de un proveedor no llega a su mínimo (piezas o $), se completa con lo que se acaba primero.
 *
 * .213 (dueño, 05/12/2026, «apruebo»): tú corriges, el plan se adapta. $in['constraints'] trae lo que cambió el dueño: la
 * cantidad de una compra ("p|v" => piezas; se reparte parejo en días entre sus almacenes), topes de dinero (total y por
 * producto: se recorta parejo en días, primero lo que queda con más días; lo fijado a mano no se toca), traslados fijados
 * ("de|a|p|v" => piezas, van tal cual) y prohibidos (solo en este plan: "de|a|p|v" el del stock, "c|de|a|p|v" el que reparte
 * la compra), y dónde llega y cuánto cuesta cada producto.
 *
 * .214 (dueño, 05/12/2026, «apruebo»): cada línea trae el rango probable de lo que se venderá en 7 días (range7, P10–P90):
 * el pronóstico ± lo que varía la venta de un día a otro en los días con stock. Lo que acierta cada línea (lo mide cada
 * noche PlanMeasure) y si su stock es cierto los agrega PlanService.
 *
 * .235, «Plan de compras más exacto» (plan-227.md; dueño, 14/12/2026, decisiones de los hallazgos; 15/12/2026, respuestas):
 * - inventario-1: los días sin stock van talla por talla ('stockout_by_size', stockoutOf): si se agotó la 3XL y quedan otras
 *   tallas, para la 3XL esos días no cuentan como «no se vendió».
 * - inventario-10: el traslado que reparte una compra que todavía no llegó viene en 'incoming' (PlanData): en el origen, en
 *   negativo, y en el destino con 'from_warehouse_id', el día que llega la compra más lo que tarda la ruta.
 * - inventario-11: el proveedor que elige el dueño (constraints.supplier) rehace las cuentas con su bulto, su mínimo, lo que
 *   tarda, dónde llega y su costo (supplierFor, con 'supplier_catalog', 'supplier_options', 'took_days' y 'last_warehouse'
 *   de PlanData); «Llega a» vale también sin proveedor (receiving_override): la compra llega ahí y de ahí se reparte. Al
 *   aprobar, sin proveedor sigue quedando «Por conseguir» y esos traslados no se crean (.217; dueño, 15/12/2026: se
 *   programa con la (A) de la pregunta 1 mientras contesta). Los arma un plan cuando la compra ya llegó: un almacén solo
 *   presta lo que tiene hoy (.211), así que mientras esa compra esté por recibir el plan vuelve a pedir lo de los otros
 *   almacenes (revisión del 15/12/2026; la pantalla y «Por conseguir» lo avisan).
 *   Ajuste del dueño 1 (15/12/2026: eligió la (B)): con el interruptor encendido ('to_get_transfers' en el input, de
 *   ToGetTransfers::on()), esos traslados quedan «por armar» al aprobar y se crean solos cuando el dueño registra la compra
 *   (Replenishment\ToGetTransfers); el aviso lo dice. Las cuentas del plan no cambian.
 */
class PlanEngine
{
    public const VERSION = 'm5-plan-9'; // 2: azul contra la cobertura pedida, sin seguridad (R8 aprobado); 3: .210 días sin stock y primera compra; 4: .211 el tiempo; 5: .212 bultos y mínimo; 6: .213 los cambios del dueño; 7: .214 el rango; 8: .216 la primera compra con el ideal; 9: .235 los días sin stock por talla, lo que viene de un traslado que espera una compra y el proveedor elegido

    /** .211: "se quedó sin stock recientemente" = tuvo stock en esa ciudad hace estos días o menos */
    public const RECENT_STOCK_DAYS = 14;

    private array $in;
    private array $s;

    public function compute(array $in): array
    {
        // .213: lo que cambió el dueño en cada producto: dónde llega la compra y cuánto cuesta.
        // .235 (inventario-11; dueño, 14/12/2026: «cambiar el proveedor rehace el plan con bulto, mínimo y plazo del
        // nuevo; respeta «Llega a» sin proveedor»): primero el proveedor que eligió (con su costo), después el costo que
        // escribió (manda) y por último «Llega a», que vale también sin proveedor. Revisión del 15/12/2026: si no se sabe lo
        // que cobra el proveedor elegido, la compra queda sin costo (lo escribe el dueño en «Costo por unidad»), en vez de
        // quedarse con el del proveedor de antes, que no es lo que cobra este.
        $cons = (array) ($in['constraints'] ?? []);
        foreach ((array) ($cons['supplier'] ?? []) as $cp => $sid) {
            $opt = isset($in['products'][$cp]) ? $this->supplierFor($in, (int) $cp, (int) $sid) : null;
            if ($opt !== null) {
                $cost = $opt['expected_unit_cost_usd'];
                unset($opt['expected_unit_cost_usd']);
                $in['products'][$cp]['supplier'] = $opt;
                $in['products'][$cp]['unit_cost'] = $cost !== null && $cost > 0 ? $cost : null;
            }
        }
        foreach ((array) ($cons['cost'] ?? []) as $cp => $usd) {
            if (isset($in['products'][$cp]) && (float) $usd > 0) {
                $in['products'][$cp]['unit_cost'] = (float) $usd;
            }
        }
        foreach ((array) ($cons['receiving'] ?? []) as $cp => $cw) {
            if (!isset($in['products'][$cp], $in['warehouses'][(int) $cw])) {
                continue;
            }
            if (!empty($in['products'][$cp]['supplier'])) {
                $in['products'][$cp]['supplier']['receiving_warehouse_id'] = (int) $cw;
            } else {
                $in['products'][$cp]['receiving_override'] = (int) $cw; // .235: sin proveedor, la compra llega ahí y de ahí se reparte
            }
        }
        $forbidden = array_flip(array_map('strval', (array) ($cons['forbidden_transfers'] ?? [])));
        $this->in = $in;
        $this->s = $s = $in['settings'];
        $coverage = (float) $in['coverage_days'];
        $stable = (float) $s['trend_stable_pct'] / 100;
        $pausedFactor = (float) $s['paused_demand_pct'] / 100;
        $excessMult = (float) $s['excess_multiplier'];
        $lag = max(1, (int) ($in['maturity_lag_days'] ?? 4));
        $warehouses = $in['warehouses'];
        $products = $in['products'];

        // ---- 1. Las líneas: producto + variante + almacén con stock, entregas o Sin Stock en su ciudad ----
        $keys = [];
        foreach (array_merge(array_keys($in['stock']), array_keys($in['delivered'])) as $k) {
            $keys[$k] = true;
        }
        foreach (array_keys($in['sin_stock']) as $ck) {
            [$c, $p, $v] = explode('|', $ck);
            foreach ($this->cityWarehouses((int) $c) as $w) {
                $keys["{$w}|{$p}|{$v}"] = true;
            }
        }
        foreach (array_keys($in['recent_created']) as $ck) { // producto nuevo: pedidos de prueba sin entregas todavía
            [$p, $c] = explode('|', $ck);
            if (empty($products[(int) $p]['has_variants'])) {
                foreach ($this->cityWarehouses((int) $c) as $w) {
                    $keys["{$w}|{$p}|0"] = true;
                }
            }
        }
        $lines = [];
        foreach (array_keys($keys) as $k) {
            [$w, $p, $v] = array_map('intval', explode('|', $k));
            if (!isset($warehouses[$w], $products[$p])) {
                continue;
            }
            $prod = $products[$p];
            $city = $warehouses[$w]['city_id'];
            $lines[$k] = [
                'key' => $k, 'warehouse_id' => $w, 'product_id' => $p, 'variant_id' => $v ?: null, 'city_id' => $city,
                'allowed' => $city === null || ($prod['cities'][$city] ?? true),
                'stock' => ($in['stock'][$k] ?? []) + ['available' => 0, 'reserved' => 0, 'physical' => 0, 'review' => 0, 'in_transit' => 0, 'incoming' => []],
                'days' => $in['delivered'][$k] ?? [],
                'waiting' => 0.0, 'waiting_orders' => 0.0, 'waiting_recent' => null, // .211: los clientes en "Sin Stock"
            ];
        }

        // ---- 2. Demanda base por línea (§22–§31) ----
        $weights = $s['window_weights'];
        $windowWeight = [7 => (float) $weights['d7'], 14 => (float) $weights['d14'], 30 => (float) $weights['d30']];
        foreach ($lines as $k => &$l) {
            $hist = (int) ($products[$l['product_id']]['history_days'] ?? 0);
            $l['windows'] = [];
            foreach ([7, 14, 30] as $win) {
                if ($win === 7 || $hist >= $win) {
                    $span = $win === 7 ? max(1, min(7, $hist ?: 7)) : $win;
                    // .210: los días sin stock no cuentan para lo entregado (.235: los de su talla)
                    $out = count(array_filter(array_keys($this->stockoutOf($l)), fn ($ago) => $ago >= 1 && $ago <= $span));
                    $l['windows'][$win] = ['span' => $span, 'in_stock' => max(0, $span - $out), 'delivered' => $this->sumDays($l['days'], $span), 'sin_stock' => 0.0];
                }
            }
            $l['delivered30'] = $this->sumDays($l['days'], 30);
            $l['stockout30'] = count($this->stockoutOf($l));
        }
        unset($l);
        // Sin Stock: por ciudad, repartido entre sus almacenes según lo que entrega cada uno (o en partes iguales).
        // .211: son clientes que esperan (piezas que se deben); completos si el producto tuvo stock en la ciudad hace 14 días
        // o menos, si no por su %. Solo en una ventana sin ningún día con stock sirven de ritmo de venta.
        foreach ($in['sin_stock'] as $ck => $days) {
            [$c, $p, $v] = array_map('intval', explode('|', $ck));
            $recentStock = $this->recentStock($c, $p, $lines);
            $pct = $recentStock ? 1.0 : (float) ($products[$p]['sin_stock_pct'] ?? $s['sin_stock_pct']) / 100;
            $targets = array_filter($lines, fn ($l) => $l['city_id'] === $c && $l['product_id'] === $p && (int) $l['variant_id'] === $v && $l['allowed']);
            if (!$targets || $pct <= 0) {
                continue;
            }
            $total = array_sum(array_column($targets, 'delivered30'));
            foreach ($targets as $tk => $t) {
                $share = $total > 0 ? $t['delivered30'] / $total : 1 / count($targets);
                $lines[$tk]['waiting'] += array_sum($days) * $pct * $share;
                $lines[$tk]['waiting_orders'] += array_sum($days) * $share;
                $lines[$tk]['waiting_recent'] = $recentStock;
                foreach ($lines[$tk]['windows'] as $win => $w) {
                    $lines[$tk]['windows'][$win]['sin_stock'] += $this->sumDays($days, $w['span']) * $pct * $share;
                }
            }
        }
        foreach ($lines as &$l) {
            $sumW = 0.0;
            $base = 0.0;
            foreach ($l['windows'] as $win => $w) {
                $rate = $w['in_stock'] > 0 ? $w['delivered'] / $w['in_stock'] : $w['sin_stock'] / $w['span']; // .211
                $l['rates'][$win] = round($rate, 4);
                $base += $rate * $windowWeight[$win];
                $sumW += $windowWeight[$win];
            }
            $l['base'] = $l['allowed'] && $sumW > 0 ? $base / $sumW : 0.0;
        }
        unset($l);

        // ---- 3. Tendencia y Meta por producto + ciudad (§32–§43) ----
        $groups = [];
        foreach ($lines as $l) {
            $gk = "{$l['product_id']}|{$l['city_id']}";
            $groups[$gk] ??= ['d7' => 0.0, 'ref' => 0.0, 'refWindow' => 7, 'base' => 0.0, 'lines' => 0];
            $longest = max(array_keys($l['windows']));
            // .211: también con los días con stock (sin ningún día con stock en la semana no hay señal: cuenta neutra)
            $ref = $this->stockRate($l['windows'][$longest]);
            $groups[$gk]['d7'] += $l['windows'][7]['in_stock'] > 0 ? $this->stockRate($l['windows'][7]) : $ref;
            $groups[$gk]['ref'] += $ref;
            $groups[$gk]['refWindow'] = max($groups[$gk]['refWindow'], $longest);
            $groups[$gk]['base'] += $l['base'];
            $groups[$gk]['lines']++;
        }
        foreach ($groups as $gk => &$g) {
            [$p, $c] = explode('|', $gk);
            $p = (int) $p;
            $eff = (float) ($products[$p]['effectiveness'] ?? $in['global_effectiveness'] ?? 0.5);
            $recent = isset($in['recent_created'][$gk]) ? $in['recent_created'][$gk] / $lag * $eff : null;
            $g['recent_orders'] = $recent;
            $g['recent'] = $recent !== null ? ($g['d7'] + $recent) / 2 : $g['d7'];
            $hist = (int) ($products[$p]['history_days'] ?? 0);
            $g['trend'] = $hist < 7 || $g['refWindow'] === 7 ? null : ($g['ref'] > 0 ? $g['recent'] / $g['ref'] - 1 : ($g['recent'] > 0 ? 1.0 : 0.0));
            $meta = $in['meta'][$gk] ?? null;
            $g['meta'] = $meta;
            $g['spend_change'] = $meta && ($meta['spend_prev'] ?? 0) > 0 ? $meta['spend_recent'] / $meta['spend_prev'] - 1 : null;
            $g['all_paused'] = $meta && ($meta['campaigns'] ?? 0) > 0 && ($meta['active'] ?? 0) === 0;
            $g['cpa'] = $this->cpaHealth($in['cpa'][$gk] ?? null);
            $up = $g['trend'] !== null && $g['trend'] > $stable;
            $down = $g['trend'] !== null && $g['trend'] < -$stable;
            $g['meta_confirms'] = ($up && $g['spend_change'] !== null && $g['spend_change'] > $stable && $g['cpa']['health'] === 'healthy')
                || ($down && (($g['spend_change'] !== null && $g['spend_change'] < -$stable) || $g['all_paused']));
            $g['dying'] = $down && ($g['all_paused'] || $g['cpa']['health'] === 'negative');
        }
        unset($g);

        // ---- 4. Forecast, objetivo y cobertura por línea (§44–§49) ----
        $safetyGlobal = (float) $s['safety_days'];
        foreach ($lines as &$l) {
            $p = $l['product_id'];
            $prod = $products[$p];
            $g = $groups["{$p}|{$l['city_id']}"];
            $reasons = [];
            $f = $l['base'];
            $alpha = 0.0;
            if ($l['allowed'] && $g['trend'] !== null && abs($g['trend']) > $stable) {
                $alpha = $g['meta_confirms'] ? 1.0 : 0.5;
                $f = max(0.0, $l['base'] * (1 + $alpha * $g['trend']));
                $reasons[] = ($g['trend'] > 0 ? 'Demanda creciendo ' : 'Demanda bajando ') . $this->pct($g['trend'])
                    . ($g['meta_confirms'] ? ' y Meta lo confirma' : ': el forecast se mueve la mitad');
            }
            $limited = (int) ($prod['history_days'] ?? 0) < 14 || $l['delivered30'] < 5;
            if ($l['allowed'] && ((int) ($prod['history_days'] ?? 0) < 7 || $l['base'] == 0.0) && ($g['recent_orders'] || ($g['meta']['purchases_recent'] ?? 0) > 0)) {
                // §26: producto nuevo o sin entregas todavía: pedidos de prueba × efectividad, o compras de Meta
                $share = $g['lines'] > 0 ? 1 / $g['lines'] : 1;
                $eff = (float) ($prod['effectiveness'] ?? $in['global_effectiveness'] ?? 0.5);
                $signal = max((float) $g['recent_orders'], ((float) ($g['meta']['purchases_recent'] ?? 0)) / 7 * $eff) * $share;
                if ($signal > $f) {
                    $f = $signal;
                    $reasons[] = 'Forecast con histórico limitado: sale de los pedidos de prueba y de Meta';
                }
                $limited = true;
            }
            if ($l['stockout30'] > 0) {
                $reasons[] = "{$l['stockout30']} días sin stock en 30: no cuentan como «no se vendió»";
            }
            $paused = $prod['status'] === 'paused';
            if ($l['allowed'] && ($paused || $g['all_paused'])) {
                $f *= $pausedFactor;
                $reasons[] = ($paused ? 'Producto pausado' : 'Todas las campañas pausadas') . ': demanda al ' . round($pausedFactor * 100) . ' %';
            }
            if ($l['waiting_recent'] === false && $l['waiting_orders'] > 0) {
                $reasons[] = 'Lleva más de ' . self::RECENT_STOCK_DAYS . ' días sin stock: lo de «Sin Stock» cuenta al '
                    . round((float) ($prod['sin_stock_pct'] ?? $s['sin_stock_pct'])) . ' %';
            }
            $cover = (float) ($prod['coverage_days'] ?? $coverage);
            $safety = (float) ($prod['safety_days'] ?? $safetyGlobal);
            $target = $cover + $safety;
            // .211: lo que tarda en llegar la compra a este almacén; lo que ya viene cuenta el día que llega, hasta que se acaba
            // lo que tiene que cubrir esta compra (llega + cobertura)
            $lead = $this->leadFor($l);
            $arrivals = [];
            $incomingUseful = 0;
            $incomingLater = 0;
            foreach ($l['stock']['incoming'] as $inc) {
                $day = $inc['expected_at'] === null ? 0 : max(0, (int) round((strtotime($inc['expected_at']) - strtotime($in['today'])) / 86400));
                // .235 (inventario-10): lo que llega por un traslado que reparte una compra sale del origen el día que
                // llega la compra y tarda además lo de la ruta
                if (!empty($inc['from_warehouse_id']) && (int) $inc['from_warehouse_id'] !== $l['warehouse_id']) {
                    $day += (int) ceil($this->routeLead((int) $inc['from_warehouse_id'], $l['warehouse_id']));
                }
                if ($day <= ($lead ?? 1.0) + $cover) {
                    $arrivals[] = [$day, (int) $inc['qty']];
                    $incomingUseful += (int) $inc['qty'];
                } else {
                    $incomingLater += (int) $inc['qty'];
                }
            }
            if ($incomingLater > 0) {
                $reasons[] = "{$incomingLater} por llegar después del plazo: no cuentan para esta compra";
            }
            $available = (int) $l['stock']['available'];
            $proj = $available + (int) $l['stock']['in_transit'] + $incomingUseful;
            $l += [
                'forecast' => $f, 'alpha' => $alpha, 'reasons' => $reasons, 'limited' => $limited, 'target_days' => $target,
                'goal' => $f * $target, 'incoming_useful' => $incomingUseful, 'incoming_later' => $incomingLater, 'projected' => $proj,
                'coverage' => $f > 0 ? $proj / $f : null, 'days_left' => $f > 0 ? $available / $f : null,
                'lead_days' => $lead, 'cover' => $cover, 'safety' => $safety, 'arrivals' => $arrivals,
            ];
            // .211: lo que le falta (la compra llega el día L y dura hasta L + cobertura, con la seguridad) y lo que puede
            // prestar hoy (sin quedarse corto antes de que le llegue lo suyo; nunca lo que le va a llegar)
            $l['need'] = $l['allowed'] ? max(0.0, $this->gap($l, $f, $safety, $lead ?? 1.0)) : 0.0;
            $l['spare'] = (int) max(0, min($available, floor(-$this->gap($l, $f, $safety, 0.0))));
        }
        unset($l);

        // ---- 5. Traslados con el stock que ya hay (§50–§54, §11, §122, §123) ----
        // .211: cada origen presta solo lo que le sobra hoy; si no alcanza, cada pieza va al destino al que le faltan más días
        // (quedan parejos), primero desde un almacén de la misma ciudad y luego desde el que tiene más.
        $transfers = [];
        $bySku = [];
        foreach ($lines as $k => $l) {
            $bySku["{$l['product_id']}|" . (int) $l['variant_id']][] = $k;
        }
        foreach ($bySku as $skuKey => $keysOfSku) {
            $surplus = [];
            $got = [];
            foreach ($keysOfSku as $k) {
                $surplus[$k] = $lines[$k]['spare'];
                $got[$k] = 0;
            }
            $moved = [];
            // .213: los traslados que fijó el dueño van primero, tal cual; esa pareja ya no recibe más
            $fixedPairs = [];
            foreach ((array) ($cons['fixed_transfers'] ?? []) as $fk => $fq) {
                [$fw, $tw, $fp, $fv] = array_pad(explode('|', (string) $fk), 4, '0');
                $sk = "{$fw}|{$fp}|{$fv}";
                $dk = "{$tw}|{$fp}|{$fv}";
                if ("{$fp}|{$fv}" !== $skuKey || !isset($lines[$sk], $lines[$dk]) || (int) $fq <= 0) {
                    continue;
                }
                $surplus[$sk] = max(0, $surplus[$sk] - (int) $fq);
                $got[$dk] += (int) $fq;
                $moved["{$sk}>{$dk}"] = (int) $fq;
                $fixedPairs["{$sk}>{$dk}"] = true;
            }
            $open = array_values(array_filter($keysOfSku, fn ($k) => $lines[$k]['need'] - $got[$k] >= 0.5));
            while ($open) {
                $pick = 0;
                foreach ($open as $i => $k) {
                    if ($this->daysShort($lines[$k], $got[$k], 'need') > $this->daysShort($lines[$open[$pick]], $got[$open[$pick]], 'need') + 1e-9) {
                        $pick = $i;
                    }
                }
                $dk = $open[$pick];
                $to = $lines[$dk];
                $sources = array_values(array_filter($keysOfSku, fn ($sk) => $surplus[$sk] > 0 && $sk !== $dk
                    && $this->connected($lines[$sk]['warehouse_id'], $to['warehouse_id'])
                    && !isset($forbidden["{$lines[$sk]['warehouse_id']}|{$to['warehouse_id']}|{$skuKey}"]) && !isset($fixedPairs["{$sk}>{$dk}"])));
                if (!$sources) {
                    array_splice($open, $pick, 1);
                    continue;
                }
                usort($sources, fn ($a, $b) => [$lines[$a]['city_id'] === $to['city_id'] ? 0 : 1, -$lines[$a]['spare']]
                    <=> [$lines[$b]['city_id'] === $to['city_id'] ? 0 : 1, -$lines[$b]['spare']]);
                $sk = $sources[0];
                $surplus[$sk]--;
                $got[$dk]++;
                $moved["{$sk}>{$dk}"] = ($moved["{$sk}>{$dk}"] ?? 0) + 1;
                if ($lines[$dk]['need'] - $got[$dk] < 0.5) {
                    array_splice($open, $pick, 1);
                }
            }
            foreach ($moved as $pair => $q) {
                [$sk, $dk] = explode('>', $pair);
                $transfers[] = ['from' => $lines[$sk]['warehouse_id'], 'to' => $lines[$dk]['warehouse_id'], 'product_id' => $lines[$dk]['product_id'],
                    'variant_id' => $lines[$dk]['variant_id'], 'quantity' => $q, 'depends_on_purchase' => false, 'kept' => true,
                    'from_key' => $sk, 'to_key' => $dk, 'fixed' => isset($fixedPairs[$pair]),
                    'reason' => $lines[$sk]['city_id'] === $lines[$dk]['city_id'] ? 'Exceso en la misma ciudad (§11)' : 'Exceso en otro almacén de la ruta (§50)'];
            }
            foreach ($keysOfSku as $k) {
                $lines[$k]['surplus_left'] = $surplus[$k];
                $lines[$k]['got'] = $got[$k];
                $lines[$k]['need_left'] = max(0.0, $lines[$k]['need'] - $got[$k]);
                $lines[$k]['deficit_after_transfers'] = (int) round($lines[$k]['need_left']);
            }
        }

        // ---- 6. Compra: ideal y recomendada por ciudad, y a dónde llega (§45, §46, §56–§59, §75, §85–§88) ----
        // .211: lo que le falta a cada ciudad, redondeado una sola vez, y repartido entre sus almacenes para que queden con
        // los mismos días (también cuando la recomendada es menos que la ideal)
        $purchases = [];
        foreach ($bySku as $skuKey => $keysOfSku) {
            [$p, $v] = array_map('intval', explode('|', $skuKey));
            $prod = $products[$p];
            $ideal = 0;
            $recommended = 0;
            $perLine = [];
            $notes = [];
            $byCity = [];
            foreach ($keysOfSku as $k) {
                if ($lines[$k]['need_left'] > 0) {
                    $byCity[$lines[$k]['city_id'] ?? 'w' . $lines[$k]['warehouse_id']][] = $k;
                }
            }
            foreach ($byCity as $cityKeys) {
                $g = $groups["{$p}|{$lines[$cityKeys[0]]['city_id']}"];
                $cityIdeal = (int) round(array_sum(array_map(fn ($k) => $lines[$k]['need_left'], $cityKeys)));
                if ($cityIdeal <= 0) {
                    continue;
                }
                $cityRec = $cityIdeal;
                // lo que faltaría con otro ritmo o sin la seguridad, menos lo que ya le llega en traslados
                $without = fn (bool $prudent) => (int) round(array_sum(array_map(fn ($k) => max(0.0, $this->gap($lines[$k],
                    $prudent ? min($lines[$k]['forecast'], $lines[$k]['base']) : $lines[$k]['forecast'], 0.0, $lines[$k]['lead_days'] ?? 1.0)
                    - $lines[$k]['got']), $cityKeys)));
                if (in_array($prod['status'], ['liquidation', 'discontinued'], true)) {
                    $cityRec = 0;
                    $notes['status'] = $prod['status'] === 'liquidation' ? 'liquidation' : 'Producto descontinuado: no se compra (§13)';
                } elseif (!empty($prod['first_purchase'])) {
                    // .216 (dueño, 07/12/2026): la primera compra (también en testeo) ya viene con el ideal; el dueño la cambia
                    $notes['first'] = 'Primera compra: revisa la cantidad antes de aprobar';
                } elseif ($g['dying']) {
                    $cityRec = 0;
                    $notes['dying'] = 'Demanda cayendo con campañas pausadas o CPA negativo: no reponer, evaluar liquidación (§75)';
                } elseif ($g['cpa']['health'] === 'negative') {
                    $cityRec = max(0, min($cityIdeal, $without(true)));
                    $notes['negative'] = 'CPA sobre el Break-even: compra prudente, sin días de seguridad ni tendencia al alza (§43)';
                } elseif ($g['cpa']['health'] === 'warning') {
                    $cityRec = max(0, min($cityIdeal, $without(false)));
                    $notes['warning'] = 'CPA cerca del Break-even: compra sin días de seguridad (§42)';
                }
                $needShare = $this->spread($cityIdeal, $cityKeys, $lines);
                $recShare = $this->spread($cityRec, $cityKeys, $lines);
                foreach ($cityKeys as $k) {
                    $perLine[$k] = ['need' => $needShare[$k], 'rec' => $recShare[$k]];
                }
                $ideal += $cityIdeal;
                $recommended += $cityRec;
            }
            if ($ideal <= 0) {
                continue;
            }
            if (($notes['status'] ?? null) === 'liquidation') {
                // .216: queda en 0, pero con el ideal a la vista por si consigue más unidades
                $notes['status'] = "Producto en liquidación: no se compra (§13); lo ideal serían {$ideal}, por si consigues más";
            }
            $supplier = $prod['supplier'] ?? null;
            // .235: sin proveedor, «Llega a» del dueño (receiving_override)
            $receiving = $supplier['receiving_warehouse_id'] ?? ($prod['receiving_override'] ?? null);
            if ($receiving !== null && !isset($warehouses[$receiving])) {
                $receiving = null;
            }
            $purchases[$skuKey] = ['product_id' => $p, 'variant_id' => $v ?: null, 'ideal' => $ideal, 'recommended' => $recommended,
                'per_line' => $perLine, 'notes' => array_values($notes), 'supplier' => $supplier, 'receiving_warehouse_id' => $receiving,
                'extra' => 0, 'min_fill' => 0, 'pack_note' => null]; // .212: lo que sobra por el bulto o el mínimo se queda donde llega
        }

        // ---- 6b. Bultos (.212): al bulto más cercano; con tallas libres, parejo en días; con tallas fijas, lo que pide la talla
        // que más necesita. Si baja, bajan las líneas (parejo); si sube, lo de más se queda donde llega la compra ----
        $rateBy = [];
        $stockBy = [];
        foreach ($lines as $l) {
            if ($l['allowed']) {
                $sk = "{$l['product_id']}|" . (int) $l['variant_id'];
                $rateBy[$sk] = ($rateBy[$sk] ?? 0.0) + $l['forecast'];
                $stockBy[$sk] = ($stockBy[$sk] ?? 0.0) + $l['projected'] - $l['waiting'];
            }
        }
        $byProduct = [];
        foreach ($purchases as $sk => $pr) {
            $byProduct[$pr['product_id']][] = $sk;
        }
        foreach ($byProduct as $p => $skus) {
            $sup = $products[$p]['supplier'] ?? null;
            $pack = (int) ($sup['pack_size'] ?? 0);
            $want = [];
            foreach ($skus as $sk) {
                $want[$sk] = max(0, $purchases[$sk]['recommended']);
            }
            $total = array_sum($want);
            if ($pack <= 0 || $total <= 0) {
                continue;
            }
            $prodRate = array_sum(array_filter($rateBy, fn ($k) => str_starts_with($k, "{$p}|"), ARRAY_FILTER_USE_KEY));
            $mix = array_filter(array_map('intval', (array) ($sup['pack_mix'] ?? [])));
            if ($mix) {
                $ratio = 0.0;
                foreach ($mix as $mv => $q) {
                    $ratio = max($ratio, ($want["{$p}|{$mv}"] ?? 0) / $q);
                }
                $packs = (int) round($ratio);
                $alt = $ratio > $packs ? $packs + 1 : $packs - 1;
                $got = [];
                foreach ($mix as $mv => $q) {
                    $sk = "{$p}|{$mv}";
                    if (!isset($purchases[$sk])) { // una talla que no hacía falta: llega con el bulto
                        $purchases[$sk] = $this->emptyPurchase($p, (int) $mv, $purchases[$skus[0]]);
                        $want[$sk] = 0;
                    }
                    $got[$sk] = $packs * $q;
                }
                foreach ($want as $sk => $w) {
                    $got[$sk] ??= $w; // una talla que no viene en el bulto: pieza por pieza
                }
                $altGot = null;
                if ($alt >= 0) {
                    $altGot = [];
                    foreach ($got as $sk => $q) {
                        $mv = (int) explode('|', $sk)[1];
                        $altGot[$sk] = isset($mix[$mv]) ? $alt * $mix[$mv] : $q;
                    }
                }
            } else {
                $packs = (int) round($total / $pack);
                $alt = $packs * $pack < $total ? $packs + 1 : $packs - 1;
                $got = $this->fill($packs * $pack, $want, array_map(fn ($sk) => $rateBy[$sk] ?? 0.0, array_combine(array_keys($want), array_keys($want))));
                $altGot = $alt >= 0 ? $this->fill($alt * $pack, $want, array_map(fn ($sk) => $rateBy[$sk] ?? 0.0, array_combine(array_keys($want), array_keys($want)))) : null;
            }
            foreach ($got as $sk => $q) {
                if ($q < $want[$sk]) {
                    $pl = $purchases[$sk]['per_line'];
                    $cut = $this->fill($q, array_map(fn ($x) => $x['rec'], $pl), array_combine(array_keys($pl), array_map(fn ($k) => $lines[$k]['forecast'], array_keys($pl))));
                    foreach ($cut as $k => $r) {
                        $purchases[$sk]['per_line'][$k]['rec'] = $r;
                    }
                } else {
                    $purchases[$sk]['extra'] += $q - $want[$sk];
                }
                $purchases[$sk]['recommended'] = $q;
            }
            $note = $this->packNote($pack, $mix, $packs, $alt, $altGot, $want, $got, $prodRate);
            foreach (array_keys($got) as $sk) {
                $purchases[$sk]['pack_note'] = $note;
            }
        }

        // ---- 6d. .213: las cantidades que fijó el dueño y sus topes de dinero (parejo en días: se recorta primero lo que queda
        // con más días; lo que fijó a mano no se toca) ----
        foreach ((array) ($cons['purchases'] ?? []) as $sk => $q) {
            if (isset($purchases[$sk])) {
                $this->setRec($purchases, (string) $sk, max(0, (int) $q), $lines);
                $purchases[$sk]['fixed'] = true;
                $purchases[$sk]['pack_note'] = null;
            }
        }
        $budgetInfo = null;
        $caps = [];
        foreach ((array) ($cons['product_budget'] ?? []) as $cp => $usd) {
            $caps[] = [array_values(array_filter(array_keys($purchases), fn ($sk) => (int) explode('|', $sk)[0] === (int) $cp)), (float) $usd];
        }
        if (!empty($cons['budget'])) {
            $caps[] = [array_keys($purchases), (float) $cons['budget']];
        }
        if ($caps) {
            $budgetInfo = ['total' => !empty($cons['budget']) ? (float) $cons['budget'] : null, 'cut' => 0, 'days_full' => null, 'days_with_cap' => null];
            foreach ($caps as [$sks, $cap]) {
                [$n, $before, $after] = $this->cutToBudget($purchases, $sks, $cap, $lines, $rateBy, $stockBy, $products);
                if ($n > 0) {
                    $budgetInfo['cut'] += $n;
                    $budgetInfo['days_full'] = max($budgetInfo['days_full'] ?? 0, (int) round($before));
                    $budgetInfo['days_with_cap'] = max($budgetInfo['days_with_cap'] ?? 0, (int) round($after));
                }
            }
        }

        // ---- 6c. El reparto: lo de cada almacén; si llega a otro, un traslado que depende de la recepción (§58, §59) ----
        foreach ($purchases as $skuKey => $pr) {
            $receiving = $pr['receiving_warehouse_id'];
            if ($receiving === null) {
                continue;
            }
            [$p, $v] = array_map('intval', explode('|', $skuKey));
            foreach ($pr['per_line'] as $k => $pl) {
                $w = $lines[$k]['warehouse_id'];
                if ($pl['rec'] > 0 && $receiving !== $w) {
                    $no = isset($forbidden["c|{$receiving}|{$w}|{$skuKey}"]); // .213: el dueño quitó el de la compra ("c|…"): esa parte no se compra (o se queda donde llega)
                    $transfers[] = ['from' => $receiving, 'to' => $w, 'product_id' => $p, 'variant_id' => $v ?: null, 'quantity' => $pl['rec'],
                        'depends_on_purchase' => true, 'kept' => !$no && $this->connected($receiving, $w), 'from_key' => "{$receiving}|{$p}|{$v}", 'to_key' => $k,
                        'reason' => 'Mercancía recién comprada: retirar solo después de la recepción del proveedor (§58)',
                        'unreachable' => !$no && !$this->connected($receiving, $w), 'forbidden' => $no];
                }
            }
        }

        // ---- 7. Mínimo de traslado y paradas de la ruta (§68–§71) ----
        $min = (int) $s['transfer_min_units'];
        do {
            $touch = [];
            foreach ($transfers as $t) {
                if ($t['kept']) {
                    $touch[$t['from']] = ($touch[$t['from']] ?? 0) + $t['quantity'];
                    $touch[$t['to']] = ($touch[$t['to']] ?? 0) + $t['quantity'];
                }
            }
            $changed = false;
            foreach ($transfers as &$t) {
                if ($t['kept'] && empty($t['fixed']) && (($touch[$t['from']] ?? 0) < $min || ($touch[$t['to']] ?? 0) < $min)) {
                    $t['kept'] = false;
                    $t['dropped_small'] = true;
                    $changed = true;
                }
            }
            unset($t);
        } while ($changed);
        // Un traslado de mercancía comprada que no se hace: esa parte no se compra todavía (§71)
        foreach ($transfers as $t) {
            if ($t['depends_on_purchase'] && !$t['kept']) {
                $skuKey = "{$t['product_id']}|" . (int) $t['variant_id'];
                if ((int) ($products[$t['product_id']]['supplier']['pack_size'] ?? 0) > 0 || !empty($purchases[$skuKey]['fixed'])) {
                    $purchases[$skuKey]['extra'] += $t['quantity']; // .212: con bulto no se baja la compra: se queda donde llega
                } else {
                    $purchases[$skuKey]['recommended'] -= $t['quantity'];
                }
                $purchases[$skuKey]['per_line'][$t['to_key']]['rec'] -= $t['quantity'];
                $purchases[$skuKey]['per_line'][$t['to_key']]['dropped'] = $t['quantity'];
            }
        }

        // ---- 7b. El mínimo del proveedor (.212): si lo suyo no llega, se completa con lo que se acaba primero (de lo que ya
        // se compra y se vende), un bulto (o una pieza) a la vez; se queda donde llega la compra ----
        $supplierRows = [];
        $bySupplier = [];
        foreach ($purchases as $sk => $pr) {
            if (!empty($pr['supplier']) && $pr['recommended'] > 0) {
                $bySupplier[$pr['supplier']['id']][] = $sk;
            }
        }
        foreach ($bySupplier as $sid => $skus) {
            $sup = $purchases[$skus[0]]['supplier'];
            $minU = (int) ($sup['min_units'] ?? 0);
            $minUsd = (float) ($sup['min_usd'] ?? 0);
            $cost = fn ($sk) => (float) ($products[(int) explode('|', $sk)[0]]['unit_cost'] ?? 0);
            $sum = function (bool $usd) use (&$purchases, &$skus, $cost) {
                return array_sum(array_map(fn ($sk) => $purchases[$sk]['recommended'] * ($usd ? $cost($sk) : 1), $skus));
            };
            $short = fn () => ($minU > 0 && $sum(false) < $minU) || ($minUsd > 0 && $sum(true) < $minUsd - 0.005);
            $candidates = array_values(array_filter($skus, fn ($sk) => ($rateBy[$sk] ?? 0) > 0 && ($minUsd <= 0 || $cost($sk) > 0) && empty($purchases[$sk]['fixed'])));
            $guard = 0;
            while ($candidates && $short() && $guard++ < 5000) {
                $pick = $candidates[0];
                foreach ($candidates as $sk) {
                    $days = fn ($x) => (($stockBy[$x] ?? 0) + $purchases[$x]['recommended']) / $rateBy[$x];
                    if ($days($sk) < $days($pick) - 1e-9) {
                        $pick = $sk;
                    }
                }
                $p = (int) explode('|', $pick)[0];
                $packSup = $products[$p]['supplier'] ?? [];
                $mix = array_filter(array_map('intval', (array) ($packSup['pack_mix'] ?? [])));
                $add = $mix ? array_combine(array_map(fn ($mv) => "{$p}|{$mv}", array_keys($mix)), array_values($mix))
                    : [$pick => max(1, (int) ($packSup['pack_size'] ?? 0))];
                if (!$this->fitsBudget($purchases, $add, $cons, $products)) { // .213: el tope del dueño manda
                    $candidates = array_values(array_diff($candidates, [$pick]));
                    continue;
                }
                foreach ($add as $sk => $q) {
                    if (!isset($purchases[$sk])) {
                        $purchases[$sk] = $this->emptyPurchase($p, (int) explode('|', $sk)[1], $purchases[$pick]);
                        $skus[] = $sk;
                    }
                    $purchases[$sk]['recommended'] += $q;
                    $purchases[$sk]['extra'] += $q;
                    $purchases[$sk]['min_fill'] += $q;
                }
            }
            $units = (int) $sum(false);
            $usd = round($sum(true), 2);
            $supplierRows[] = ['supplier_id' => (int) $sid, 'supplier' => $sup['name'], 'units' => $units, 'usd' => $usd,
                'min_units' => $minU ?: null, 'min_usd' => $minUsd ?: null, 'reached' => !$short(),
                'missing_units' => $minU > 0 ? max(0, $minU - $units) : 0, 'missing_usd' => $minUsd > 0 ? round(max(0, $minUsd - $usd), 2) : 0.0,
                'filled' => array_sum(array_map(fn ($sk) => $purchases[$sk]['min_fill'], $skus))];
        }

        // ---- 8. Lead time, semáforo, score y balance final por línea (§48, §49, §73, §74, §78–§83, §121) ----
        $maxForecast = max(array_merge([0.0], array_column($lines, 'forecast')));
        $deadDays = (int) $s['dead_stock_days'];
        foreach ($lines as $k => &$l) {
            $p = $l['product_id'];
            $prod = $products[$p];
            $g = $groups["{$p}|{$l['city_id']}"];
            $lead = $l['lead_days']; // .211: del paso 4
            $inQty = 0;
            $outQty = 0;
            foreach ($transfers as $t) {
                if ($t['kept'] && $t['to_key'] === $k) {
                    $inQty += $t['quantity'];
                }
                if ($t['kept'] && $t['from_key'] === $k) {
                    $outQty += $t['quantity'];
                }
            }
            $skuKey = "{$p}|" . (int) $l['variant_id'];
            $ownPurchase = 0;
            if (isset($purchases[$skuKey])) {
                $pr = $purchases[$skuKey];
                $lineRec = max(0, $pr['per_line'][$k]['rec'] ?? 0);
                if ($pr['receiving_warehouse_id'] === null || $pr['receiving_warehouse_id'] === $l['warehouse_id']) {
                    $ownPurchase = $lineRec; // sin almacén de recepción, lo comprado se cuenta donde hace falta
                }
                if ($pr['receiving_warehouse_id'] === $l['warehouse_id']) {
                    $ownPurchase += array_sum(array_map(fn ($t) => $t['kept'] && $t['depends_on_purchase'] && $t['from'] === $l['warehouse_id']
                        && $t['product_id'] === $p && (int) $t['variant_id'] === (int) $l['variant_id'] ? $t['quantity'] : 0, $transfers));
                    $ownPurchase += $pr['extra']; // .212: lo que sobra por el bulto o el mínimo se queda aquí
                }
            }
            // .211: lo que queda después de darle su pieza a cada cliente que espera
            $after = $l['projected'] + $inQty - $outQty + $ownPurchase - (int) round($l['waiting']);
            $l['transfers_in'] = $inQty;
            $l['transfers_out'] = $outQty;
            $l['purchase_here'] = $ownPurchase;
            $l['after'] = $after;
            $l['coverage_after'] = $l['forecast'] > 0 ? $after / $l['forecast'] : null;
            $l['stockout_date'] = $l['days_left'] !== null ? date('Y-m-d', strtotime($this->in['today'] . ' +' . (int) floor($l['days_left']) . ' days')) : null;
            $leadEff = $lead ?? 1.0;
            // .211: el porqué con el tiempo: el día que llega la compra, cuánto queda, los que esperan y los días sin stock
            $l['waiting_at_arrival'] = 0;
            if ($l['allowed'] && $l['need'] >= 0.5) {
                $now = $l['stock']['available'] + $l['stock']['in_transit'] + $inQty - $outQty;
                $have = fn (float $t) => $now + array_sum(array_map(fn ($a) => $a[0] <= $t ? $a[1] : 0, $l['arrivals'])) - $l['waiting'] - $l['forecast'] * $t;
                $left = $have($leadEff);
                $l['reasons'][] = 'Llega en ' . $this->whole($leadEff) . ' días; ese día ' . ($left >= 0.5 ? 'te quedan ' . (int) floor($left) : 'no te queda nada');
                $l['waiting_at_arrival'] = (int) round(max(0.0, -$left));
                if ($l['waiting_at_arrival'] > 0) {
                    $l['reasons'][] = "Incluye {$l['waiting_at_arrival']} de clientes que esperan";
                }
                $short = 0;
                for ($d = 1; $d <= (int) ceil($leadEff); $d++) {
                    $short += $have($d) < 0 ? 1 : 0;
                }
                if ($short > 0) {
                    $l['reasons'][] = "Aunque compres hoy, te quedas {$short} " . ($short === 1 ? 'día' : 'días') . ' sin stock antes de que llegue: busca un traslado';
                }
            }
            // Demanda despreciable: en todo el horizonte no llega a media unidad (decisión nuestra: no es urgente ni se compra)
            $relevant = $l['allowed'] && $l['forecast'] * $l['target_days'] >= 0.5;
            $l['buy_today'] = $relevant && $l['days_left'] !== null && $l['days_left'] <= $leadEff + (float) ($prod['safety_days'] ?? $safetyGlobal);
            $daysSince = $this->in['days_since_delivery'][$k] ?? null;
            $l['dead'] = $l['stock']['physical'] > 0 && ($daysSince === null || $daysSince >= $deadDays);
            $l['cpa'] = $g['cpa'];
            $l['trend'] = $g['trend'];
            $l['meta'] = ['all_paused' => $g['all_paused'], 'spend_change' => $g['spend_change'], 'confirms' => $g['meta_confirms']];
            $l['confidence'] = $l['limited'] ? 'low' : (($prod['history_days'] ?? 0) < 30 || $l['delivered30'] < 20 ? 'medium' : 'high');
            // Semáforo (§78). R8, aprobado por Fran: azul = "más del doble de lo que pediste: pides 7 días y una agencia
            // tiene para 15", así que el exceso se mide contra la cobertura pedida, sin los días de seguridad.
            $requested = (float) ($prod['coverage_days'] ?? $coverage);
            if (in_array($prod['status'], ['liquidation', 'discontinued'], true) || $g['dying']) {
                $l['light'] = 'black';
            } elseif (!$relevant) {
                $l['light'] = $l['stock']['physical'] > 0 ? 'black' : 'green';
            } elseif ($l['stock']['available'] <= 0 || $l['days_left'] <= $leadEff) {
                $l['light'] = 'red';
            } elseif ($l['need'] >= 0.5 || $l['coverage'] < $l['target_days']) {
                $l['light'] = 'orange';
            } elseif ($l['coverage'] > $requested * $excessMult) {
                $l['light'] = 'blue';
            } else {
                $l['light'] = 'green';
            }
            $l['excess_units'] = $l['forecast'] > 0 ? max(0, (int) floor($l['projected'] - $requested * $excessMult * $l['forecast'])) : 0;
            // Score de prioridad (§80–§83): ordena, no decide cantidades
            $w = $this->s['score_weights'];
            $comp = [
                'stockout' => $l['forecast'] <= 0 ? 0.0 : ($l['days_left'] !== null && $l['days_left'] <= $leadEff ? 1.0
                    : max(0.0, min(1.0, 1 - ($l['coverage'] ?? 0) / max(0.1, $l['target_days'])))),
                'velocity' => 0.5 * ($maxForecast > 0 ? $l['forecast'] / $maxForecast : 0) + 0.5 * max(0.0, min(1.0, 0.5 + ($g['trend'] ?? 0))),
                'lead_time' => $lead === null ? 0.5 : max(0.0, min(1.0, $lead / max(0.1, $l['target_days']))),
                'economics' => ['healthy' => 1.0, 'unknown' => 0.5, 'warning' => 0.5, 'negative' => 0.0][$g['cpa']['health']],
                'confidence' => ['high' => 1.0, 'medium' => 0.6, 'low' => 0.3][$l['confidence']],
            ];
            $l['score'] = $relevant ? (int) round(array_sum(array_map(fn ($c, $key) => $c * (float) $w[$key], $comp, array_keys($comp)))) : 0;
            $l['score_parts'] = $comp;
        }
        unset($l);

        // ---- 9. Bloques del resultado (§55, §79, §84–§88, §108–§111, §121) ----
        $purchaseRows = [];
        $capital = 0.0;
        $missingCost = 0;
        foreach ($purchases as $skuKey => $pr) {
            $p = $pr['product_id'];
            $prod = $products[$p];
            $prLines = array_map(fn ($k) => $lines[$k], array_keys($pr['per_line']));
            // .212: una talla que no hacía falta y llega con el bulto (o por el mínimo): sus líneas, si las hay
            $prLines = $prLines ?: array_values(array_filter($lines, fn ($l) => $l['product_id'] === $p && (int) $l['variant_id'] === (int) $pr['variant_id']));
            $score = max(array_merge([0], array_column($prLines, 'score')));
            $cost = $prod['unit_cost'] ?? null;
            $rec = max(0, $pr['recommended']);
            if ($cost === null && $rec > 0) {
                $missingCost += $rec;
            }
            $capital += $rec * (float) $cost;
            $first = $prLines[0] ?? ['target_days' => (float) ($prod['coverage_days'] ?? $coverage) + (float) ($prod['safety_days'] ?? $safetyGlobal),
                'lead_days' => $this->leadFor(['product_id' => $p, 'warehouse_id' => $pr['receiving_warehouse_id'] ?? 0]), 'trend' => null];
            $agg = ['available' => 0, 'projected' => 0, 'forecast' => 0.0];
            foreach ($prLines as $pl) {
                $agg['available'] += $pl['stock']['available'];
                $agg['projected'] += $pl['projected'];
                $agg['forecast'] += $pl['forecast'];
            }
            $why = [
                "Stock proyectado disponible: {$agg['projected']}.",
                'Demanda prevista: ' . $this->num($agg['forecast']) . ' unidades/día.',
                'Cobertura actual: ' . ($agg['forecast'] > 0 ? $this->num($agg['projected'] / $agg['forecast']) : '—') . ' días.',
                'Días que elegiste + seguridad: ' . $this->whole($first['target_days']) . ', contados desde que llega.',
            ];
            if ($first['lead_days'] !== null) {
                $why[] = 'Tarda en llegar: ' . $this->whole($first['lead_days']) . ' días.';
            }
            $waitingAll = array_sum(array_column($prLines, 'waiting_at_arrival'));
            if ($waitingAll > 0) {
                $why[] = "Incluye {$waitingAll} de clientes que esperan.";
            }
            if ($first['trend'] !== null) {
                $why[] = 'Tendencia: ' . $this->pct($first['trend']) . '.';
            }
            $why[] = "Se requieren {$pr['ideal']} unidades para llegar al objetivo en los almacenes que les falta.";
            $reasonText = $pr['notes'] ? implode(' · ', $pr['notes']) : null;
            if ($pr['min_fill'] > 0) {
                $reasonText = trim(($reasonText ? $reasonText . ' · ' : '') . "+{$pr['min_fill']} para llegar al mínimo del proveedor");
            }
            if (array_filter(array_column($pr['per_line'], 'dropped'))) {
                $reasonText = trim(($reasonText ? $reasonText . ' · ' : '') . 'Una parte no se compra todavía: su traslado sería muy pequeño y aislado (§71)');
            }
            $purchaseRows[] = [
                'product_id' => $p, 'variant_id' => $pr['variant_id'], 'product' => $prod['name'],
                'variant' => $pr['variant_id'] ? ($this->in['variants'][$pr['variant_id']]['title'] ?? null) : null,
                'ideal' => $pr['ideal'], 'recommended' => $rec, 'reason' => $reasonText,
                'unit_cost_usd' => $cost, 'cost_usd' => $cost !== null ? round($rec * $cost, 2) : null,
                'supplier_id' => $pr['supplier']['id'] ?? null, 'supplier' => $pr['supplier']['name'] ?? null,
                'receiving_warehouse_id' => $pr['receiving_warehouse_id'],
                'receiving_warehouse' => $pr['receiving_warehouse_id'] ? $warehouses[$pr['receiving_warehouse_id']]['name'] : null,
                'lead_time_days' => $pr['supplier']['lead_time_days'] ?? null,
                'pack_note' => $pr['pack_note'], 'extra' => $pr['extra'], 'min_fill' => $pr['min_fill'], // .212
                // .213: de a cuánto sube o baja (el bulto), los días que alcanza con esta compra y si la fijó el dueño
                'pack_step' => ($mixOf = array_filter(array_map('intval', (array) ($prod['supplier']['pack_mix'] ?? []))))
                    ? (int) ($mixOf[(int) $pr['variant_id']] ?? 1) : max(1, (int) ($prod['supplier']['pack_size'] ?? 1)),
                'days_after' => ($rateBy[$skuKey] ?? 0) > 0 ? round((($stockBy[$skuKey] ?? 0) + $rec) / $rateBy[$skuKey], 1) : null,
                'fixed' => !empty($pr['fixed']),
                'score' => $score, 'priority' => $this->priority($score), 'buy_today' => (bool) array_filter(array_column($prLines, 'buy_today')),
                'explanation' => $why,
            ];
        }
        usort($purchaseRows, fn ($a, $b) => [$b['score'], $a['product']] <=> [$a['score'], $b['product']]);

        $transferRows = [];
        foreach ($transfers as $t) {
            if (!$t['kept']) {
                continue;
            }
            $transferRows[] = [
                'from_warehouse_id' => $t['from'], 'from' => $warehouses[$t['from']]['name'], 'to_warehouse_id' => $t['to'], 'to' => $warehouses[$t['to']]['name'],
                'product_id' => $t['product_id'], 'product' => $products[$t['product_id']]['name'], 'variant_id' => $t['variant_id'],
                'variant' => $t['variant_id'] ? ($this->in['variants'][$t['variant_id']]['title'] ?? null) : null,
                'quantity' => $t['quantity'], 'depends_on_purchase' => $t['depends_on_purchase'], 'reason' => $t['reason'],
                'fixed' => !empty($t['fixed']), // .213
            ];
        }

        $alerts = $this->alerts($lines, $transfers, $purchases, $groups);
        $cash = $in['cash_available'] ?? null;
        $balance = [];
        foreach ($lines as $l) {
            $w = $l['warehouse_id'];
            $balance[$w] ??= ['warehouse_id' => $w, 'warehouse' => $warehouses[$w]['name'], 'stock_now' => 0, 'stock_after' => 0, 'forecast' => 0.0];
            $balance[$w]['stock_now'] += $l['projected'];
            $balance[$w]['stock_after'] += $l['after'];
            $balance[$w]['forecast'] += $l['forecast'];
        }
        $balance = array_values(array_map(fn ($b) => $b + [
            'coverage_now' => $b['forecast'] > 0 ? round($b['stock_now'] / $b['forecast'], 1) : null,
            'coverage_after' => $b['forecast'] > 0 ? round($b['stock_after'] / $b['forecast'], 1) : null,
        ], $balance));
        usort($balance, fn ($a, $b) => strcmp($a['warehouse'], $b['warehouse']));

        $lineRows = [];
        foreach ($lines as $l) {
            $lineRows[] = [
                'warehouse_id' => $l['warehouse_id'], 'warehouse' => $warehouses[$l['warehouse_id']]['name'], 'city_id' => $l['city_id'],
                'product_id' => $l['product_id'], 'product' => $products[$l['product_id']]['name'], 'variant_id' => $l['variant_id'],
                'variant' => $l['variant_id'] ? ($this->in['variants'][$l['variant_id']]['title'] ?? null) : null,
                'allowed' => $l['allowed'], 'status' => $products[$l['product_id']]['status'],
                'physical' => (int) $l['stock']['physical'], 'reserved' => (int) $l['stock']['reserved'], 'available' => (int) $l['stock']['available'],
                'in_transit' => (int) $l['stock']['in_transit'], 'incoming' => $l['incoming_useful'], 'incoming_later' => $l['incoming_later'],
                'd7' => $l['rates'][7] ?? null, 'd14' => $l['rates'][14] ?? null, 'd30' => $l['rates'][30] ?? null,
                'base_daily' => round($l['base'], 3), 'forecast_daily' => round($l['forecast'], 3),
                'trend_pct' => $l['trend'] !== null ? round($l['trend'] * 100, 1) : null, 'trend' => $this->trendLabel($l['trend'], $stable),
                'target_days' => $l['target_days'], 'coverage_days' => $l['coverage'] !== null ? round($l['coverage'], 1) : null,
                'coverage_after' => $l['coverage_after'] !== null ? round($l['coverage_after'], 1) : null,
                'days_left' => $l['days_left'] !== null ? round($l['days_left'], 1) : null, 'stockout_date' => $l['stockout_date'],
                'lead_days' => $l['lead_days'], 'buy_today' => $l['buy_today'],
                'need_units' => $l['deficit_after_transfers'] ?? 0, 'excess_units' => $l['excess_units'],
                'transfers_in' => $l['transfers_in'], 'transfers_out' => $l['transfers_out'], 'purchase_here' => $l['purchase_here'], 'after' => $l['after'],
                'cpa' => $l['cpa'], 'meta' => $l['meta'], 'light' => $l['light'], 'score' => $l['score'], 'score_parts' => $l['score_parts'],
                'priority' => $this->priority($l['score']), 'confidence' => $l['confidence'], 'dead' => $l['dead'], 'reasons' => $l['reasons'],
                'range7' => $this->range7($l), // .214
            ];
        }
        usort($lineRows, fn ($a, $b) => [$b['score'], $a['product'], $a['warehouse']] <=> [$a['score'], $b['product'], $b['warehouse']]);

        return [
            'version' => self::VERSION,
            'today' => $in['today'],
            'coverage_days' => $coverage,
            'safety_days' => $safetyGlobal,
            'operative_days' => $coverage + $safetyGlobal,
            'purchases' => array_values(array_filter($purchaseRows, fn ($r) => $r['ideal'] > 0 || $r['recommended'] > 0)),
            'suppliers' => $supplierRows, // .212: lo de cada proveedor y su mínimo
            'budget' => $budgetInfo,      // .213: el tope de dinero del dueño y para cuántos días alcanza
            'transfers' => $transferRows,
            'alerts' => $alerts,
            'capital' => [
                'required_usd' => round($capital, 2),
                'cash_usd' => $cash,
                'additional_usd' => $cash !== null ? round(max(0, $capital - $cash), 2) : null,
                'units_without_cost' => $missingCost,
            ],
            'balance' => $balance,
            'lines' => $lineRows,
            // .235 (revisión del 15/12/2026): si elegir otro proveedor rehace las cuentas. Los planes generados antes de
            // ese plan no guardaron las opciones de cada proveedor: ahí el proveedor elegido solo se usa al aprobar.
            'supplier_recalc' => array_key_exists('supplier_catalog', $in),
        ];
    }

    // -----------------------------------------------------------------------------------------------------------------

    private function alerts(array $lines, array $transfers, array $purchases, array $groups): array
    {
        $out = [];
        $wh = $this->in['warehouses'];
        $label = fn ($l) => $this->in['products'][$l['product_id']]['name'] . ($l['variant_id'] ? ' ' . ($this->in['variants'][$l['variant_id']]['title'] ?? '') : '')
            . ' · ' . $wh[$l['warehouse_id']]['name'];
        foreach ($lines as $l) {
            if ($l['light'] === 'red') {
                $out[] = ['level' => 'red', 'title' => $label($l), 'text' => ($l['stock']['available'] <= 0 ? 'Sin stock disponible.' : $this->num($l['days_left']) . ' días de cobertura: alcanza hasta el ' . $l['stockout_date'] . '.')
                    . ($l['lead_days'] !== null ? ' Reponer tarda ' . $this->whole($l['lead_days']) . ' días.' : ' Falta configurar el proveedor.') . ($l['buy_today'] ? ' Comprar hoy.' : '')];
            } elseif ($l['light'] === 'blue') {
                $out[] = ['level' => 'blue', 'title' => $label($l), 'text' => "Exceso estimado: {$l['excess_units']} unidades (" . $this->num($l['coverage']) . ' días de cobertura).'];
            } elseif ($l['light'] === 'black' && $l['stock']['physical'] > 0) {
                $g = $groups["{$l['product_id']}|{$l['city_id']}"];
                $text = match (true) {
                    $this->in['products'][$l['product_id']]['status'] === 'liquidation' => 'En liquidación: priorizar la salida o redistribuirlo.',
                    $this->in['products'][$l['product_id']]['status'] === 'discontinued' => 'Descontinuado: no se repone.',
                    $g['dying'] => 'Demanda cayendo y campañas pausadas o CPA negativo. Recomendación: no reponer, evaluar liquidación.',
                    !$l['allowed'] => 'No se vende en esta ciudad: este stock se puede mover a otra.',
                    default => 'Sin demanda en este almacén.',
                };
                $out[] = ['level' => 'black', 'title' => $label($l), 'text' => $text];
            }
            if ($l['dead'] && $l['light'] !== 'black') {
                $out[] = ['level' => 'gray', 'title' => $label($l), 'text' => 'Inventario con baja o nula rotación: ' . $l['stock']['physical'] . ' unidades sin entregas en ' . (int) $this->s['dead_stock_days'] . ' días o más.'];
            }
        }
        foreach ($groups as $gk => $g) {
            if ($g['cpa']['health'] === 'negative') {
                [$p, $c] = explode('|', $gk);
                $city = collect($this->in['warehouses'])->firstWhere('city_id', (int) $c)['city'] ?? '';
                $out[] = ['level' => 'red', 'title' => $this->in['products'][(int) $p]['name'] . ($city ? " · {$city}" : ''),
                    'text' => 'Rentabilidad publicitaria negativa — Evitar sobrestock (CPA ' . $this->money($g['cpa']['meta_cpa']) . ' sobre el Break-even ' . $this->money($g['cpa']['break_even']) . ').'];
            }
        }
        foreach ($purchases as $pr) {
            if ($pr['recommended'] > 0 && empty($pr['supplier'])) {
                $override = $this->in['products'][$pr['product_id']]['receiving_override'] ?? null; // .235: «Llega a» sin proveedor
                $out[] = ['level' => 'orange', 'title' => $this->in['products'][$pr['product_id']]['name'],
                    'text' => $override !== null && isset($wh[$override])
                        ? 'Falta su proveedor (Reabastecimiento › Proveedores): la compra llega a ' . $wh[$override]['name']
                            // ajuste del dueño 1 (15/12/2026): con el interruptor (ToGetTransfers), sus traslados se crean al registrarla
                            . (!empty($this->in['to_get_transfers']) ? ' y sus traslados se crean solos cuando registres la compra.' : ' y el plan la reparte desde ahí cuando llegue.')
                        : 'Falta configurar su proveedor y el almacén donde llega (Reabastecimiento › Proveedores): la compra se cuenta en cada almacén que la necesita.'];
            }
        }
        foreach ($transfers as $t) {
            if (!$t['kept'] && !empty($t['dropped_small']) && !$t['depends_on_purchase']) {
                $out[] = ['level' => 'gray', 'title' => $this->in['products'][$t['product_id']]['name'] . ' · ' . $wh[$t['to']]['name'],
                    'text' => "Faltan {$t['quantity']} unidades, pero el traslado desde " . $wh[$t['from']]['name'] . ' sería pequeño y aislado: queda como déficit para la próxima ruta (§71).'];
            }
            if (!empty($t['unreachable'])) {
                $out[] = ['level' => 'orange', 'title' => $this->in['products'][$t['product_id']]['name'] . ' · ' . $wh[$t['to']]['name'],
                    'text' => 'La compra llega a ' . $wh[$t['from']]['name'] . ' y no hay ruta hasta este almacén: configura una ruta.'];
            }
        }
        $order = ['red' => 0, 'orange' => 1, 'blue' => 2, 'black' => 3, 'gray' => 4];
        usort($out, fn ($a, $b) => $order[$a['level']] <=> $order[$b['level']]);

        return $out;
    }

    private function cpaHealth(?array $cpa): array
    {
        $meta = $cpa['meta_cpa'] ?? null;
        $target = $cpa['target'] ?? null;
        $be = $cpa['break_even'] ?? null;
        $health = match (true) {
            $meta === null || $be === null => 'unknown',
            $meta > $be => 'negative',
            $target !== null && $meta <= $target => 'healthy',
            default => 'warning',
        };

        return ['health' => $health, 'meta_cpa' => $meta, 'target' => $target, 'break_even' => $be];
    }

    private function connected(int $a, int $b): bool
    {
        $wa = $this->in['warehouses'][$a] ?? null;
        $wb = $this->in['warehouses'][$b] ?? null;
        if (!$wa || !$wb) {
            return false;
        }
        if ($wa['city_id'] !== null && $wa['city_id'] === $wb['city_id']) {
            return true;
        }
        foreach ($this->in['routes'] as $r) {
            if (in_array($a, $r['stops'], true) && in_array($b, $r['stops'], true)) {
                return true;
            }
        }

        return false;
    }

    private function routeLead(int $a, int $b): float
    {
        $best = null;
        foreach ($this->in['routes'] as $r) {
            if (in_array($a, $r['stops'], true) && in_array($b, $r['stops'], true)) {
                $best = $best === null ? (float) $r['lead_time_days'] : min($best, (float) $r['lead_time_days']);
            }
        }
        if ($best === null && ($this->in['warehouses'][$a]['city_id'] ?? null) === ($this->in['warehouses'][$b]['city_id'] ?? -1)) {
            return 0.0;
        }

        return $best ?? 1.0;
    }

    /** .211: lo que tarda en llegar una compra a este almacén: el proveedor + el traslado desde donde recibe (sin proveedor, null) */
    private function leadFor(array $l): ?float
    {
        $supplier = $this->in['products'][$l['product_id']]['supplier'] ?? null;
        if ($supplier === null) {
            return null;
        }
        $receiving = $supplier['receiving_warehouse_id'] ?? null;
        $far = $receiving !== null && isset($this->in['warehouses'][$receiving]) && $receiving !== $l['warehouse_id'];

        return (float) $supplier['lead_time_days'] + ($far ? $this->routeLead($receiving, $l['warehouse_id']) : 0.0);
    }

    /**
     * .211: lo que le falta a una línea para no quedarse corta entre el día $from y el final de lo que cubre esta compra (llega
     * + cobertura): lo máximo de lo que se pide (los que esperan + lo de cada día + la seguridad) menos lo que hay (lo de hoy,
     * lo que viene en un traslado y cada compra desde el día que llega). Se mira al empezar, justo antes de cada llegada y al
     * final. Negativo = le sobra.
     */
    private function gap(array $l, float $f, float $safety, float $from): float
    {
        $to = ($l['lead_days'] ?? 1.0) + $l['cover'];
        $now = $l['stock']['available'] + $l['stock']['in_transit'];
        $have = fn (float $t, bool $sameDay) => $now + array_sum(array_map(fn ($a) => ($sameDay ? $a[0] <= $t : $a[0] < $t) ? $a[1] : 0, $l['arrivals']));
        $want = fn (float $t) => $l['waiting'] + $f * ($t + $safety);
        $worst = $want($from) - $have($from, true);
        foreach ($l['arrivals'] as [$day]) {
            if ($day > $from && $day <= $to) {
                $worst = max($worst, $want($day) - $have($day, false));
            }
        }

        return max($worst, $want($to) - $have($to, true));
    }

    /** .211: cuántos días le faltan todavía a una línea después de darle $given piezas (los que esperan sin ritmo, primero) */
    private function daysShort(array $l, int $given, string $field): float
    {
        return ($l[$field] - $given) / max($l['forecast'], 0.01);
    }

    /** .211: reparte $total piezas para que las líneas queden con los mismos días: cada pieza va a la que le faltan más */
    private function spread(int $total, array $keys, array $lines): array
    {
        return $this->fill($total, array_combine($keys, array_map(fn ($k) => $lines[$k]['need_left'], $keys)),
            array_combine($keys, array_map(fn ($k) => $lines[$k]['forecast'], $keys)));
    }

    /**
     * .212: reparte $total piezas entre claves para que queden con los mismos días: cada pieza va a la que le faltan más días
     * ($need piezas que le faltan, $rate lo que vende por día; con lo que sobra, igual: a la que menos días le sobran).
     */
    private function fill(int $total, array $need, array $rate): array
    {
        $keys = array_keys($need);
        $got = array_fill_keys($keys, 0);
        for ($i = 0; $keys && $i < $total; $i++) {
            $best = $keys[0];
            foreach ($keys as $k) {
                if (($need[$k] - $got[$k]) / max($rate[$k] ?? 0, 0.01) > ($need[$best] - $got[$best]) / max($rate[$best] ?? 0, 0.01) + 1e-9) {
                    $best = $k;
                }
            }
            $got[$best]++;
        }

        return $got;
    }

    /** .213: la compra de una talla pasa a $q: parejo en días entre sus almacenes (hasta lo que les falta); lo de más, donde llega */
    private function setRec(array &$purchases, string $sk, int $q, array $lines): void
    {
        $pl = $purchases[$sk]['per_line'];
        $need = array_map(fn ($x) => (int) $x['need'], $pl);
        $rate = array_combine(array_keys($pl), array_map(fn ($k) => $lines[$k]['forecast'], array_keys($pl)));
        $alloc = $this->fill(min($q, array_sum($need)), $need, $rate);
        foreach ($alloc as $k => $r) {
            $purchases[$sk]['per_line'][$k]['rec'] = $r;
        }
        $purchases[$sk]['extra'] = $q - array_sum($alloc);
        $purchases[$sk]['recommended'] = $q;
    }

    /**
     * .213: recorta $sks hasta que cuesten $cap o menos, parejo en días: siempre al que queda con más días (un bulto o una
     * pieza a la vez); lo que fijó el dueño no se toca. Devuelve [piezas recortadas, días antes, días después].
     */
    private function cutToBudget(array &$purchases, array $sks, float $cap, array $lines, array $rateBy, array $stockBy, array $products): array
    {
        $cost = fn ($sk) => (float) ($products[(int) explode('|', $sk)[0]]['unit_cost'] ?? 0);
        $usd = function () use (&$purchases, $sks, $cost) {
            return array_sum(array_map(fn ($sk) => max(0, $purchases[$sk]['recommended']) * $cost($sk), $sks));
        };
        $days = function ($sk) use (&$purchases, $rateBy, $stockBy) {
            return (($stockBy[$sk] ?? 0) + $purchases[$sk]['recommended']) / max($rateBy[$sk] ?? 0, 0.01);
        };
        $cand = array_values(array_filter($sks, fn ($sk) => empty($purchases[$sk]['fixed']) && $purchases[$sk]['recommended'] > 0 && $cost($sk) > 0));
        $before = $cand ? max(array_map($days, $cand)) : 0.0;
        $cut = [];
        while ($cand && $usd() > $cap + 0.005) {
            $pick = $cand[0];
            foreach ($cand as $sk) {
                if ($days($sk) > $days($pick) + 1e-9) {
                    $pick = $sk;
                }
            }
            $p = (int) explode('|', $pick)[0];
            $sup = $products[$p]['supplier'] ?? [];
            $mix = array_filter(array_map('intval', (array) ($sup['pack_mix'] ?? [])));
            $drop = [$pick => max(1, (int) ($sup['pack_size'] ?? 0))];
            if ($mix) { // con tallas fijas, un bulto entero
                $drop = [];
                foreach ($mix as $mv => $q) {
                    if (isset($purchases["{$p}|{$mv}"])) {
                        $drop["{$p}|{$mv}"] = $q;
                    }
                }
            }
            foreach ($drop as $sk => $q) {
                $q = min($q, $purchases[$sk]['recommended']);
                $this->setRec($purchases, $sk, $purchases[$sk]['recommended'] - $q, $lines);
                $cut[$sk] = ($cut[$sk] ?? 0) + $q;
            }
            $cand = array_values(array_filter($cand, fn ($sk) => $purchases[$sk]['recommended'] > 0));
        }
        foreach ($cut as $sk => $n) {
            $purchases[$sk]['pack_note'] = null;
            $purchases[$sk]['notes'][] = "Recortada por tu tope de dinero (−{$n})";
        }
        $after = $cut ? max(array_map($days, array_keys($cut))) : $before;

        return [array_sum($cut), $before, $after];
    }

    /** .213: si sumar estas piezas cabe en los topes de dinero del dueño (el total y el de su producto) */
    private function fitsBudget(array $purchases, array $add, array $cons, array $products): bool
    {
        $cost = fn ($sk) => (float) ($products[(int) explode('|', $sk)[0]]['unit_cost'] ?? 0);
        $spent = fn (callable $mine) => array_sum(array_map(fn ($sk) => max(0, $purchases[$sk]['recommended']) * $cost($sk), array_filter(array_keys($purchases), $mine)));
        $adding = fn (callable $mine) => array_sum(array_map(fn ($sk) => $add[$sk] * $cost($sk), array_filter(array_keys($add), $mine)));
        $all = fn ($sk) => true;
        if (!empty($cons['budget']) && $spent($all) + $adding($all) > (float) $cons['budget'] + 0.005) {
            return false;
        }
        foreach ((array) ($cons['product_budget'] ?? []) as $cp => $cap) {
            $mine = fn ($sk) => (int) explode('|', $sk)[0] === (int) $cp;
            if ($adding($mine) > 0 && $spent($mine) + $adding($mine) > (float) $cap + 0.005) {
                return false;
            }
        }

        return true;
    }

    /**
     * .214: lo que probablemente se venda en 7 días (P10–P90): el pronóstico × 7 ± 1,28 × lo que varía la venta de un día a
     * otro × √7, con los días con stock de los últimos 30 (desde que existe el producto). Con menos de 7 días, no se sabe.
     */
    private function range7(array $l): ?array
    {
        if (!$l['allowed'] || $l['forecast'] <= 0) {
            return null;
        }
        $out = $this->stockoutOf($l); // .235: los de su talla
        $span = min(30, max(7, (int) ($this->in['products'][$l['product_id']]['history_days'] ?? 30)));
        $vals = [];
        for ($ago = 1; $ago <= $span; $ago++) {
            if (!isset($out[$ago])) {
                $vals[] = (float) ($l['days'][$ago] ?? 0);
            }
        }
        if (count($vals) < 7) {
            return null;
        }
        $mean = array_sum($vals) / count($vals);
        $spread = 1.2816 * sqrt(array_sum(array_map(fn ($x) => ($x - $mean) ** 2, $vals)) / (count($vals) - 1) * 7);
        $center = $l['forecast'] * 7;

        return [(int) max(0, floor($center - $spread + 1e-9)), (int) ceil($center + $spread - 1e-9)];
    }

    /**
     * .235 (inventario-11): el proveedor $sid que eligió el dueño para el producto $p, como lo usa el plan (con
     * 'expected_unit_cost_usd', que compute() pasa al costo). null = no cambia nada: el proveedor no está en el catálogo
     * (inactivo, o un plan de antes de ese plan, que no guardó las opciones: entonces se usa solo al aprobar) o es el mismo.
     * - lo de «Reabastecimiento» › «Proveedores» para ese producto: lo que tarda, el bulto y su costo;
     * - si ahí no está: sin bulto y lo que tardó su última compra recibida de ese producto (o 1 día);
     * - el costo, el de «Proveedores»; si no lo tiene, lo que costó su última compra de ese producto ('last_cost'); si nunca
     *   se le compró, null: compute() deja la compra sin costo (revisión del 15/12/2026: nunca el del proveedor de antes);
     * - el mínimo, el de su ficha (Finanzas);
     * - dónde llega, en el mismo orden que PlanData para el proveedor del plan (secciones/inventario › regla 41): el almacén
     *   de «Proveedores», el de su última compra de ese producto, uno de la ciudad de «Proveedores» y, si no, el del plan.
     */
    private function supplierFor(array $in, int $p, int $sid): ?array
    {
        $catalog = $in['supplier_catalog'][$sid] ?? null;
        $current = $in['products'][$p]['supplier'] ?? null;
        if ($catalog === null || ($current !== null && (int) $current['id'] === $sid)) {
            return null;
        }
        $opt = $in['supplier_options'][$p][$sid] ?? null;
        $inPlan = fn ($w) => $w !== null && isset($in['warehouses'][(int) $w]) ? (int) $w : null;
        $receiving = $inPlan($opt['receiving_warehouse_id'] ?? null) ?? $inPlan($in['last_warehouse']["{$p}|{$sid}"] ?? null);
        if ($receiving === null && !empty($opt['city_id'])) {
            $receiving = collect($in['warehouses'])->firstWhere('city_id', (int) $opt['city_id'])['id'] ?? null;
        }
        $receiving ??= $inPlan($current['receiving_warehouse_id'] ?? null);

        return [
            'id' => $sid, 'name' => $catalog['name'],
            'lead_time_days' => (float) ($opt !== null ? $opt['lead_time_days'] : ($in['took_days']["{$p}|{$sid}"] ?? 1)),
            'receiving_warehouse_id' => $receiving,
            'pack_size' => !empty($opt['pack_size']) ? (int) $opt['pack_size'] : null,
            'pack_mix' => array_map('intval', (array) ($opt['pack_mix'] ?? [])),
            'min_units' => $catalog['min_units'] ?? null, 'min_usd' => $catalog['min_usd'] ?? null,
            'expected_unit_cost_usd' => isset($opt['expected_unit_cost_usd']) ? (float) $opt['expected_unit_cost_usd']
                : (isset($in['last_cost']["{$p}|{$sid}"]) ? (float) $in['last_cost']["{$p}|{$sid}"] : null),
        ];
    }

    /**
     * .235 (inventario-1): los días sin stock de una línea (días atrás => true). Una talla usa los suyos
     * ('stockout_by_size', "almacén|producto|talla"), sin caer en los del producto: una talla sin días sin stock no hereda los
     * del producto. Los productos sin tallas, la línea sin talla y los planes de antes de ese plan (sin esa clave) usan los
     * del producto entero ('stockout_days', "almacén|producto"), como antes.
     */
    private function stockoutOf(array $l): array
    {
        if ($l['variant_id'] && array_key_exists('stockout_by_size', $this->in)) {
            return $this->in['stockout_by_size']["{$l['warehouse_id']}|{$l['product_id']}|{$l['variant_id']}"] ?? [];
        }

        return $this->in['stockout_days']["{$l['warehouse_id']}|{$l['product_id']}"] ?? [];
    }

    /** .212: una talla que no hacía falta y llega con el bulto (o para llegar al mínimo) */
    private function emptyPurchase(int $p, int $v, array $like): array
    {
        return ['product_id' => $p, 'variant_id' => $v ?: null, 'ideal' => 0, 'recommended' => 0, 'per_line' => [], 'notes' => [],
            'supplier' => $like['supplier'], 'receiving_warehouse_id' => $like['receiving_warehouse_id'], 'extra' => 0, 'min_fill' => 0, 'pack_note' => null];
    }

    /**
     * .212: la nota del bulto: cuántos bultos, lo que sobra o lo que falta (con sus días) y la otra opción.
     * "Bulto de 100: 2 bultos = 200; te faltan 30, unos 3 días. Con 3 bultos (300) te sobran 70, unos 8 días más."
     */
    private function packNote(int $pack, array $mix, int $packs, int $alt, ?array $altGot, array $want, array $got, float $rate): string
    {
        $bultos = fn (int $n) => $n === 1 ? '1 bulto' : "{$n} bultos";
        $days = function (int $n, string $more = '') use ($rate) {
            $d = $rate > 0 ? max(1, (int) round($n / $rate)) : 0;

            return $d === 0 ? '' : ($d === 1 ? " (1 día{$more})" : " (unos {$d} días{$more})");
        };
        $size = fn (string $sk) => $this->in['variants'][(int) explode('|', $sk)[1]]['title'] ?? '';
        // lo que sobra y lo que falta: con tallas fijas, talla por talla; con tallas libres, el total
        $describe = function (array $g) use ($mix, $want, $days, $size) {
            $over = $under = [];
            $short = 0;
            foreach ($g as $sk => $q) {
                $w = $want[$sk] ?? 0;
                if ($q > $w) {
                    $over[] = ($q - $w) . ($mix ? ' ' . $size($sk) : '');
                } elseif ($q < $w) {
                    $under[] = ($w - $q) . ($mix ? ' ' . $size($sk) : '');
                    $short += $w - $q;
                }
            }
            $total = array_sum($want);
            $bought = array_sum($g);
            if (!$mix) {
                return $bought > $total ? 'te sobran ' . ($bought - $total) . $days($bought - $total, ' más')
                    : ($bought < $total ? 'te faltan ' . ($total - $bought) . $days($total - $bought) : 'quedan justos');
            }

            return trim(($over ? 'te sobran ' . implode(', ', $over) : '') . ($over && $under ? '; ' : '')
                . ($under ? 'te faltan ' . implode(', ', $under) . $days($short) : '')) ?: 'quedan justos';
        };
        $text = "Bulto de {$pack}" . ($mix ? ' (' . implode(', ', array_map(fn ($mv, $q) => "{$q} " . ($this->in['variants'][$mv]['title'] ?? ''), array_keys($mix), $mix)) . ')' : '')
            . ': ' . $bultos($packs) . ' = ' . array_sum($got) . '; ' . $describe($got) . '.';
        if ($altGot === null || array_sum($got) === array_sum($want) && !$mix) {
            return $text;
        }
        $other = array_sum($altGot) === 0 ? 'Sin comprar, ' . $describe($altGot) : 'Con ' . $bultos($alt) . ' (' . array_sum($altGot) . '), ' . $describe($altGot);

        return "{$text} {$other}.";
    }

    /** .211: el producto tuvo stock en esa ciudad hace 14 días o menos (hoy, o empezó con stock alguno de esos días) */
    private function recentStock(int $city, int $p, array $lines): bool
    {
        foreach ($this->cityWarehouses($city) as $w) {
            $ago = $this->in['last_stock']["{$w}|{$p}"] ?? null;
            if ($ago !== null && $ago <= self::RECENT_STOCK_DAYS) {
                return true;
            }
        }
        foreach ($lines as $l) {
            if ($l['city_id'] === $city && $l['product_id'] === $p && $l['stock']['available'] > 0) {
                return true;
            }
        }

        return false;
    }

    /** .211: lo entregado por día con stock en una ventana */
    private function stockRate(array $w): float
    {
        return $w['in_stock'] > 0 ? $w['delivered'] / $w['in_stock'] : 0.0;
    }

    private function cityWarehouses(int $cityId): array
    {
        return array_keys(array_filter($this->in['warehouses'], fn ($w) => $w['city_id'] === $cityId));
    }

    /** Unidades de los días 1..$span (día 1 = ayer) */
    private function sumDays(array $days, int $span): float
    {
        $sum = 0.0;
        foreach ($days as $ago => $units) {
            if ($ago >= 1 && $ago <= $span) {
                $sum += $units;
            }
        }

        return $sum;
    }

    private function priority(int $score): string
    {
        $r = $this->s['score_ranges'];
        return match (true) {
            $score >= $r['critical'] => 'Crítico',
            $score >= $r['high'] => 'Alta prioridad',
            $score >= $r['monitor'] => 'Monitorizar',
            default => 'Baja prioridad',
        };
    }

    private function trendLabel(?float $trend, float $stable): string
    {
        return match (true) {
            $trend === null => 'Histórico limitado',
            $trend > $stable => 'Creciendo',
            $trend < -$stable => 'Disminuyendo',
            default => 'Estable',
        };
    }

    private function pct(float $v): string
    {
        return ($v >= 0 ? '+' : '−') . number_format(abs($v) * 100, 0, ',', '.') . ' %';
    }

    /** .211: los días enteros sin decimales ("4 días", no "4,0 días") */
    private function whole(float $v): string
    {
        return floor($v) == $v ? (string) (int) $v : $this->num($v);
    }

    private function num(float $v): string
    {
        return number_format($v, abs($v) < 1 && $v != 0 ? 2 : 1, ',', '.');
    }

    private function money(?float $v): string
    {
        return $v === null ? '—' : '$' . number_format($v, 2, ',', '.');
    }
}
