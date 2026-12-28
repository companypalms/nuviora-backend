<?php

namespace App\Services\Storefront;

use App\Constants\OrderStatus;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * `.164` (dueño, 2026-11-19: "necesito que estipulemos unos KPIs claros para saber si funciona o no"): los 8 KPIs de nuestro
 * formulario, en los primeros 14 días o 100 pedidos, contra los productos de la tienda con Releasit en su arranque (sus
 * primeros 14 días). La regla que aprobó: si conversión, Meta, anuncio identificado y efectividad salen bien, se pasa a más
 * productos; si la conversión sale más de 10 % por debajo, se revisa el embudo.
 *
 * `.168`: en las campañas "al entregar" Meta ve los pedidos por el "pedido hecho" (el sistema las mide con él), y el
 * experimento: "Purchase al pedir" contra "Purchase al entregar", lado a lado, con los días ya cerrados.
 *
 * `.171` (dueño, 2026-11-21: "sin duplicar campañas"): el experimento es el producto con "Purchase según cómo paga"
 * prendido contra el mismo producto antes (sus últimos 14 días con anuncios), o contra el arranque de los demás productos si
 * antes no vendió.
 *
 * `.223` (tienda-3): «Técnico» cuenta también los "pedido hecho" que no llegaron a la API de Meta.
 *
 * Contar bien el formulario (dueño, 28/12/2026, «Sí, apruebo la ficha»): cada producto con su propia cuenta y desde su propia
 * fecha (StorefrontCount), solo con días terminados; los pedidos que entraron por Releasit esos días van aparte, y la conversión
 * que se compara es la de la página entera (los dos), contra el mismo producto en sus 14 días antes del formulario. «Técnico» dice
 * por qué salió Releasit. El experimento y su línea de comparación (baseline) no cambian.
 */
class StorefrontKpis
{
    public const DAYS = 14;

    public const ORDERS = 100;

    /** Con menos que esto todavía no se puede juzgar (sale "midiendo"). */
    private const MIN_ORDERS = 20;

    private const MIN_CLOSED = 10;

    /** Días terminados que hacen falta para opinar. */
    private const MIN_DAYS = 3;

    /** Por qué no alcanzó a cargar: lo que cuenta la página (StorefrontController::MEASURE) y cómo se dice. */
    private const LOAD_REASONS = ['carga_falla:tiempo' => 'Tardó más de 4 segundos', 'carga_falla:red' => 'Sin conexión o sin permiso',
        'carga_falla:servidor' => 'Error del servidor', 'carga_falla:salio' => 'Se fue antes de que cargara', 'carga_falla:editor' => 'Editor de Shopify'];

    /**
     * Los KPIs con su meta y cómo van (PHP puro).
     *
     * @param array{orders: int, visits: float, meta_purchases: float, capi_sent: int, capi_failed: int, placed_failed?: int, attributed: int, delivered: int, closed: int,
     *     duplicates: int, express: int, fallback: int, send_failed?: int, contact?: int, ip_limit?: int, days: int, funnel: array<string, int>, fields: array<string, int>,
     *     pay_step?: array<string, int>, releasit?: int, why?: array<string, int>, count?: array} $w el formulario; releasit = los pedidos
     *     que entraron por Releasit esos mismos días; why = los contadores de por qué salió Releasit; count = desde cuándo se cuenta (web)
     * @param array{orders: int, visits: float, attributed: int, delivered: int, closed: int, duplicates: int, express: int, products: int, own?: bool} $b Releasit
     * @return array{kpis: list<array{key: string, label: string, value: ?float, base: ?float, goal: string, state: string, unit: string, note: ?string, rows?: list<array{label: string, value: string, sub?: bool}>}>, verdict: array{key: string, text: string}, window: array{days: int, orders: int, releasit: int}}
     */
    public static function evaluate(array $w, array $b): array
    {
        $pct = fn (float $a, float $c) => $c > 0 ? round(100 * $a / $c, 1) : null;
        $releasit = $w['releasit'] ?? 0;
        $page = $w['orders'] + $releasit; // la página entera: los que entraron por el formulario y por Releasit
        $status = $w['count']['status'] ?? 'counting';
        $measured = in_array($status, ['counting', 'stopped'], true) && $w['visits'] > 0;
        $enough = $w['orders'] >= self::MIN_ORDERS && $w['days'] >= self::MIN_DAYS;
        $enoughPage = $measured && $page >= self::MIN_ORDERS && $w['days'] >= self::MIN_DAYS;
        $own = $b['own'] ?? false;
        $versus = $own ? 'este producto antes del formulario' : 'tus productos con Releasit en su arranque';
        $conv = $measured ? $pct($page, $w['visits']) : null;
        $convBase = $pct($b['orders'], $b['visits']);
        $meta = $measured ? $pct($w['meta_purchases'], $page) : null;
        $attr = $pct($w['attributed'], $w['orders']);
        $attrBase = $pct($b['attributed'], $b['orders']);
        $eff = $pct($w['delivered'], $w['closed']);
        $effBase = $pct($b['delivered'], $b['closed']);
        $dup = $pct($w['duplicates'], $w['orders']);
        $dupBase = $pct($b['duplicates'], $b['orders']);
        $exp = $pct($w['express'], $w['orders']);
        $expBase = $pct($b['express'], $b['orders']);
        $state = fn (?float $v, bool $ok, bool $ready = true) => $v === null || !$ready ? 'wait' : ($ok ? 'ok' : 'bad');

        $kpis = [
            ['key' => 'conversion', 'label' => 'Conversión', 'value' => $conv, 'base' => $convBase, 'unit' => 'pedidos por cada 100 visitas',
                'goal' => "Igual o mejor que {$versus}", 'state' => $state($conv, $convBase !== null && $conv >= $convBase, $enoughPage && $convBase !== null),
                'note' => 'Todos los pedidos de la página ÷ visitas a la landing que cuenta Meta, × 100.', 'rows' => $measured ? [
                    self::row('Por el formulario', $w['orders'], $pct($w['orders'], $w['visits'])),
                    self::row('Por Releasit', $releasit, $pct($releasit, $w['visits'])),
                ] : []],
            ['key' => 'meta', 'label' => 'Meta ve los pedidos', 'value' => $meta, 'base' => null, 'unit' => '%', 'goal' => '95 % o más',
                'state' => $state($meta, $meta >= 95, $enoughPage),
                'note' => 'Compras que Meta le atribuye a tus campañas de este producto ÷ todos los pedidos de la página (en las campañas "al entregar", el "pedido hecho"). La API de conversiones mandó ' . $w['capi_sent'] . ' compras y ' . ($w['placed_sent'] ?? 0) . ' "pedido hecho".'],
            ['key' => 'attribution', 'label' => 'Pedidos con su anuncio identificado', 'value' => $attr, 'base' => $attrBase, 'unit' => '%', 'goal' => $own ? 'Igual o más que antes, con Releasit' : 'Igual o más que con Releasit',
                'state' => $state($attr, $attrBase !== null && $attr >= $attrBase, $enough && $attrBase !== null), 'note' => 'Pedidos que dicen de qué anuncio vinieron (parámetros de URL).'],
            ['key' => 'effectiveness', 'label' => 'Efectividad', 'value' => $eff, 'base' => $effBase, 'unit' => '%', 'goal' => $own ? 'Igual o mejor que antes, con Releasit' : 'Igual o mejor que la tienda',
                'state' => $state($eff, $effBase !== null && $eff >= $effBase, $enough && $w['closed'] >= self::MIN_CLOSED && $effBase !== null), 'note' => 'Entregados ÷ cerrados (entregados, cancelados y rechazados).'],
            ['key' => 'duplicates', 'label' => 'Pedidos falsos o repetidos', 'value' => $dup, 'base' => $dupBase, 'unit' => '%', 'goal' => $own ? 'Igual o menos que antes, con Releasit' : 'Igual o menos que con Releasit',
                'state' => $state($dup, $dupBase !== null && $dup <= $dupBase, $enough && $dupBase !== null), 'note' => 'Cancelados como "Pedido duplicado o de prueba".'],
            ['key' => 'funnel', 'label' => 'Embudo del formulario', 'value' => $pct((float) ($w['funnel']['submit'] ?? 0), (float) ($w['funnel']['view'] ?? 0)), 'base' => null,
                'unit' => '% de los que lo vieron lo enviaron', 'goal' => 'Para saber en qué paso se van', 'state' => 'info',
                'note' => 'Lo vieron ' . ($w['funnel']['view'] ?? 0) . ' · empezaron ' . ($w['funnel']['start'] ?? 0) . ' · lo enviaron ' . ($w['funnel']['submit'] ?? 0)
                    . ' · pasaron a WhatsApp ' . ($w['funnel']['whatsapp'] ?? 0) . '.' . self::payStepNote($w['pay_step'] ?? [])],
            ['key' => 'express', 'label' => 'Delivery Express', 'value' => $exp, 'base' => $expBase, 'unit' => '% de los pedidos', 'goal' => 'Hoy, 1 de cada 4', 'state' => 'info',
                'note' => 'Pedidos que agregaron el Delivery Express.'],
            // .223: también los "pedido hecho" que no llegaron a la API de Meta (después de sus 3 intentos). .242 (tienda-5):
            // el valor no cambia; la nota suma los envíos con pago móvil que fallaron (no siempre son pedidos perdidos: muchos tocan
            // otra vez y entra), cuántos vieron el número de contacto y los frenados por muchos pedidos desde una misma conexión
            ['key' => 'technical', 'label' => 'Técnico', 'value' => (float) ($w['fallback'] + $w['capi_failed'] + ($w['placed_failed'] ?? 0)), 'base' => null, 'unit' => 'fallas',
                'goal' => '0 pedidos perdidos', 'state' => $w['fallback'] + $w['capi_failed'] + ($w['placed_failed'] ?? 0) === 0 ? 'ok' : 'bad',
                'note' => "Veces que se mostró Releasit de respaldo: {$w['fallback']}. Compras que no llegaron a la API de Meta: {$w['capi_failed']}. "
                    . '«Pedido hecho» que no llegó a la API de Meta: ' . ($w['placed_failed'] ?? 0) . '. '
                    . 'Envíos con pago móvil que fallaron (el cliente se quedó en el formulario; muchos tocan otra vez y entra, así que no siempre es un pedido perdido): '
                    . ($w['send_failed'] ?? 0) . '. Vieron el número para mandar su comprobante: ' . ($w['contact'] ?? 0) . '. '
                    . 'Frenados por muchos pedidos desde una misma conexión: ' . ($w['ip_limit'] ?? 0) . '.', 'rows' => self::whyRows($w['why'] ?? [])],
        ];
        $by = array_column($kpis, 'state', 'key');
        $core = [$by['conversion'], $by['meta'], $by['attribution'], $by['effectiveness']];
        $complete = $w['days'] >= self::DAYS || $w['orders'] >= self::ORDERS;
        $verdict = match (true) {
            $status === 'stopped' => ['key' => 'stopped', 'text' => 'La cuenta se detuvo: desde el ' . self::day(StorefrontCount::shift($w['count']['to'], 1)) . ' el formulario ya no está en la página. Cuando vuelva, empieza una cuenta nueva.'],
            $status === 'no_ads' => ['key' => 'no_ads', 'text' => $w['count']['auto'] === null && !$w['count']['manual'] ? 'Sin anuncios: no se mide la conversión.'
                : 'Sin visitas de Meta desde el ' . self::day($w['count']['from']) . ' (los anuncios están apagados o Meta no contesta): no se mide la conversión.'],
            $status === 'waiting' && ($w['count']['few'] ?? false) => ['key' => 'waiting', 'text' => 'Todavía no se cuenta: hacen falta ' . StorefrontCount::MIN_VISITS
                . ' visitas de Meta en un mismo día. También puedes poner la fecha tú.'],
            $status === 'waiting' => ['key' => 'waiting', 'text' => 'Todavía no se cuenta: el formulario no ha cargado en al menos la mitad de las visitas de un día. Empieza sola al día siguiente.'],
            $page === 0 && $w['days'] === 0 && isset($w['count']) => ['key' => 'measuring', 'text' => 'La cuenta empieza el ' . self::day($w['count']['from']) . ': todavía no hay un día terminado.'],
            // la página entera puede vender bien con el formulario fallando: no se puede llamar «funciona»
            isset($w['count']) && $enoughPage && $releasit > $w['orders'] => ['key' => 'review', 'text' => 'La mayoría de los pedidos entra por Releasit (' . $releasit . ' de ' . $page
                . '): el formulario no está cargando o la gente no lo usa. Mira por qué en «Técnico».'],
            $w['orders'] === 0 => ['key' => 'empty', 'text' => 'Todavía no hay pedidos del formulario.'],
            isset($w['count']) && (!$enoughPage) => ['key' => 'measuring', 'text' => 'Midiendo: opina con ' . self::MIN_DAYS . ' días terminados y ' . self::MIN_ORDERS
                . ' pedidos de la página, con los de Releasit (van ' . $w['days'] . ($w['days'] === 1 ? ' día y ' : ' días y ') . $page . ($page === 1 ? ' pedido).' : ' pedidos).')],
            $enoughPage && $convBase !== null && $conv < $convBase * 0.9 => ['key' => 'review', 'text' => $own
                ? 'La página vende más de 10 % por debajo de lo que vendía antes del formulario: revisa el embudo (en qué paso se van).'
                : 'La conversión sale más de 10 % por debajo de Releasit: revisa el embudo (en qué paso se van).'],
            $complete && !in_array('bad', $core, true) && !in_array('wait', $core, true) => ['key' => 'go', 'text' => 'Los 4 KPIs principales salen bien: puedes pasar el formulario a más productos.'],
            default => ['key' => 'measuring', 'text' => 'Midiendo: se decide a los ' . self::DAYS . ' días o ' . self::ORDERS . ' pedidos, lo que llegue primero.'],
        };

        return ['kpis' => $kpis, 'verdict' => $verdict, 'window' => ['days' => $w['days'], 'orders' => $w['orders'], 'releasit' => $releasit]];
    }

    private static function day(string $date): string
    {
        return Carbon::parse($date)->format('d/m');
    }

    /** @return array{label: string, value: string} */
    private static function row(string $label, int $orders, ?float $conversion): array
    {
        return ['label' => $label, 'value' => $orders . ($conversion !== null ? ' · ' . number_format($conversion, 1, ',', '.') . ' por cada 100' : '')];
    }

    /**
     * Por qué salió Releasit, en filas cortas (PHP puro). «No alcanzó a cargar» se abre en sus causas (sub); lo de antes de que la
     * página las contara queda como «Sin detalle». Son contadores de la página: dan una idea.
     *
     * @param array<string, int> $e fallback, view, releasit:*, carga_falla:*, carga:*
     * @return list<array{label: string, value: string, sub?: bool}>
     */
    public static function whyRows(array $e): array
    {
        $n = fn (string $k) => (int) ($e[$k] ?? 0);
        $rows = [];
        $add = function (string $label, int $count, bool $sub = false) use (&$rows) {
            if ($count > 0) {
                $rows[] = ['label' => $label, 'value' => (string) $count] + ($sub ? ['sub' => true] : []);
            }
        };
        if ($n('fallback') > 0) {
            $rows[] = ['label' => 'Salió Releasit de respaldo', 'value' => $n('fallback') . ' de ' . ($n('view') + max(0, $n('fallback') - $n('releasit:envio'))) . ' cargas'];
        }
        $add('No alcanzó a cargar', $n('releasit:carga'));
        $detail = 0;
        foreach (self::LOAD_REASONS as $kind => $label) {
            $add($label, $n($kind), true);
            $detail += $n($kind);
        }
        $add('Sin detalle (de antes de contarlo)', $n('releasit:carga') - $detail, true);
        $add('Falló al dibujarse', $n('releasit:dibujo'));
        $add('No se pudo enviar', $n('releasit:envio'));
        $add('Sin motivo guardado', $n('fallback') - $n('releasit:carga') - $n('releasit:dibujo') - $n('releasit:envio'));
        $times = ['menos de 1 s' => $n('carga:menos_1s'), '1 a 2 s' => $n('carga:1_a_2s'), '2 a 4 s' => $n('carga:2_a_4s')];
        if (($all = array_sum($times)) > 0) {
            $rows[] = ['label' => 'Cuánto tardó en cargar', 'value' => implode(' · ', array_map(fn ($k, $v) => str_replace(' ', "\u{A0}", $k . ': ' . round(100 * $v / $all) . ' %'), array_keys($times), $times))];
        }
        $add('Cargas frenadas por el tope de la conexión', $n('carga:tope'));

        return $rows;
    }

    /**
     * El formulario en 2 pasos (2C): lo que pasa en «Realiza tu pago» (los paso2:* de StorefrontController::EVENTS, cada uno una
     * vez por página), para la nota del embudo. Vacío mientras nadie llegó al paso 2. «Se fueron sin confirmar» es una resta
     * entre contadores sueltos (llegaron − recargaron − confirmaron − mandaron sin pagar ahora: la página recargada vuelve a
     * contar «llegaron»; una página que confirmó en el paso 2 no cuenta además «mandaron sin pagar ahora»): da una idea. Es detalle extra del paso 2: el G4 del M1a (pago:*, envio:*) sigue prendido también en 2
     * pasos y el antes y el después se comparan con él (pago:ahora con pago:ahora; paso2:continuar NO es pago:ahora, ni
     * paso2:confirmo_sin_pago es envio:al_recibir_tras_ahora). En una página de 2 pasos sí coinciden paso2:confirmo:* con
     * envio:ahora:*, paso2:foto con pago:foto_ok y paso2:sin_cuenta con pago:sin_cuenta (StorefrontController::EVENTS).
     *
     * @param array<string, int> $e los contadores paso2:* del período
     */
    public static function payStepNote(array $e): string
    {
        $n = fn (string $k) => (int) ($e["paso2:{$k}"] ?? 0);
        $reached = $n('llego:domicilio') + $n('llego:encomienda');
        if ($reached === 0) {
            return '';
        }
        $confirmed = $n('confirmo:domicilio') + $n('confirmo:encomienda');
        $gone = max(0, $reached - $n('recargo') - $confirmed - $n('confirmo_sin_pago'));

        return " En el paso 2 (pagar por adelantado): tocaron «Continuar al pago» {$n('continuar')} · llegaron {$reached} (a domicilio {$n('llego:domicilio')}, por encomienda {$n('llego:encomienda')})"
            . ($n('sin_cuenta') ? " · no les cargó la cuenta {$n('sin_cuenta')}" : '')
            . " · volvieron a cambiar sus datos {$n('cambiar_datos')} · salieron de la página (banco, otra app, recargaron o cerraron) {$n('salio')}"
            . " y volvieron sin recargar {$n('volvio')} · recargaron la página {$n('recargo')} · subieron la foto {$n('foto')}"
            . " · confirmaron {$confirmed} · volvieron y pidieron sin pagar ahora {$n('confirmo_sin_pago')} · se fueron sin confirmar {$gone}"
            . ' (contadores de la página: dan una idea).';
    }

    /** Otra que la de antes de contar por producto: al publicar o al volver atrás, ninguna versión lee lo guardado por la otra. */
    private static function cacheKey(array $productIds): string
    {
        return 'storefront:kpis2:' . implode(',', $productIds);
    }

    public static function forget(array $productIds): void
    {
        Cache::forget(self::cacheKey($productIds));
    }

    /**
     * Los KPIs de hoy (10 minutos en caché): uno por producto (products), primero los que ya se están contando y con más pedidos.
     * Arriba queda lo del primero, como lo leía el panel de antes.
     */
    public function current(array $productIds): array
    {
        return Cache::remember(self::cacheKey($productIds), 600, function () use ($productIds) {
            $launches = null; // la de siempre, una sola vez y solo si alguno no tiene su propio antes
            $names = DB::table('products')->whereIn('id', $productIds ?: [0])->get(['id', 'title', 'showable_name'])->keyBy('id');
            $list = [];
            foreach (array_unique($productIds) as $id) {
                $w = $this->web((int) $id);
                $b = $this->before((int) $id, $w['count']) ?? ($launches ??= $this->baseline($productIds));
                $list[] = ['id' => (int) $id, 'name' => ($names[$id] ?? null)?->showable_name ?: ($names[$id] ?? null)?->title ?: "Producto {$id}",
                    'count' => $w['count'] + ['basis' => ($b['own'] ?? false) ? 'own' : 'launches', 'base_from' => $b['from'] ?? null, 'base_to' => $b['to'] ?? null]] + self::evaluate($w, $b);
            }
            $live = fn (array $p) => in_array($p['count']['status'], ['counting', 'stopped'], true) ? 1 : 0;
            usort($list, fn ($x, $y) => [$live($y), $y['window']['orders']] <=> [$live($x), $x['window']['orders']]);
            $first = $list[0] ?? self::evaluate(['days' => 0] + self::EMPTY_WEB, self::EMPTY_BASE);

            return ['kpis' => $first['kpis'], 'verdict' => $first['verdict'], 'window' => $first['window'], 'products' => $list];
        });
    }

    private const EMPTY_WEB = ['orders' => 0, 'visits' => 0.0, 'meta_purchases' => 0.0, 'capi_sent' => 0, 'capi_failed' => 0, 'attributed' => 0, 'delivered' => 0,
        'closed' => 0, 'duplicates' => 0, 'express' => 0, 'fallback' => 0, 'funnel' => [], 'fields' => []];

    private const EMPTY_BASE = ['orders' => 0, 'visits' => 0.0, 'attributed' => 0, 'delivered' => 0, 'closed' => 0, 'duplicates' => 0, 'express' => 0, 'products' => 0];

    /**
     * Lo del formulario en un producto, desde su propia fecha (StorefrontCount) y solo con días terminados en que Meta le contó
     * visitas (con los anuncios en pausa entran pedidos sin visitas y la conversión subiría sola): sus pedidos, los que entraron por
     * Releasit esos mismos días, las visitas y compras de Meta y el embudo. Las fallas (Releasit de respaldo, lo que no llegó a Meta…) van
     * desde el día del cambio y hasta ahora, para verlas enseguida. Si todavía no se cuenta (sin anuncios, o el formulario no está
     * en la página), sus pedidos y sus fallas desde el primero, sin conversión.
     */
    public function web(int $productId): array
    {
        $counter = new StorefrontCount();
        $ep = $counter->for($productId);
        $today = today()->toDateString();
        $visits = array_filter($counter->visits($productId), fn ($v) => $v > 0);
        $few = false;
        $measured = []; // los días que se cuentan
        if ($ep !== null) {
            $from = $ep['from'];
            $measured = array_values(array_filter(array_keys($visits), fn ($day) => $day >= $from && ($ep['to'] === null || $day <= $ep['to'])));
            $status = $ep['to'] !== null ? 'stopped' : 'counting';
            $failFrom = $ep['changed'];
            $failUntil = $ep['to'] !== null ? min($today, StorefrontCount::shift($ep['to'], 1)) : $today;
            $until = $measured !== [] ? end($measured) : ($ep['to'] ?? StorefrontCount::shift($today, -1));
            if ($status === 'counting' && $measured === [] && $until >= $from) {
                $status = 'no_ads'; // ya hubo días terminados, y ninguno con visitas
                $until = $today;
            }
        } else {
            $recent = array_filter($visits, fn ($day) => $day >= StorefrontCount::shift($today, -self::DAYS), ARRAY_FILTER_USE_KEY);
            $status = $recent !== [] ? 'waiting' : 'no_ads';
            $few = $recent !== [] && max($recent) < StorefrontCount::MIN_VISITS;
            $first = DB::table('storefront_orders')->where('product_id', $productId)->whereNotNull('order_id')->min('created_at')
                ?? DB::table('storefront_events')->where('product_id', $productId)->min('date');
            $from = $failFrom = $first ? substr((string) $first, 0, 10) : $today;
            $until = $failUntil = $today;
        }
        // Sin conversión (sin anuncios, o todavía no se cuenta) valen todos los días: sus pedidos se ven igual
        $loose = in_array($status, ['waiting', 'no_ads'], true);
        $counts = fn (string $day) => $loose || in_array($day, $measured, true);
        $days = !$loose ? count($measured) : ($until >= $from ? (int) Carbon::parse($from)->diffInDays(Carbon::parse($until)) + 1 : 0);
        $between = fn (string $a, string $b) => [Carbon::parse($a)->startOfDay(), Carbon::parse($b)->endOfDay()];
        $fronts = fn (string $a, string $b) => DB::table('storefront_orders')->where('product_id', $productId)->whereNotNull('order_id')->whereBetween('created_at', $between($a, $b))
            ->get(['order_id', 'created_at', 'capi_status', 'placed_capi_status', 'express_fee']);
        $events = fn (string $a, string $b, bool $all) => DB::table('storefront_events')->where('product_id', $productId)->whereBetween('date', [$a, $b])->get(['date', 'kind', 'count'])
            ->filter(fn ($r) => $all || $counts(substr((string) $r->date, 0, 10)))->groupBy('kind')->map(fn ($g) => (int) $g->sum('count'))->all();
        // Con 0 días terminados, $until queda antes que $from y no entra nada
        $front = $fronts($from, $until)->filter(fn ($r) => $counts(substr((string) $r->created_at, 0, 10)));
        $ids = $front->pluck('order_id')->all();
        $releasit = $ep === null ? [] : array_filter($this->releasitOrders($productId, ...$between($from, $until)), $counts);
        $purchases = $measured === [] ? 0.0 : (float) DB::table('meta_insights_daily')->where('level', 'campaign')->whereIn('meta_id', StorefrontCount::campaigns($productId))
            ->whereIn('date', $measured)->sum('purchases');
        $seen = $events($from, $until, false);
        $failed = $events($failFrom, $failUntil, true);
        $failedFronts = $fronts($failFrom, $failUntil);

        return ['orders' => count($ids), 'releasit' => count($releasit),
            'visits' => array_sum(array_intersect_key($visits, array_flip($measured))) + 0.0, 'meta_purchases' => $purchases,
            'capi_sent' => $front->where('capi_status', 'sent')->count(), 'capi_failed' => $failedFronts->where('capi_status', 'failed')->count(),
            'placed_sent' => $front->where('placed_capi_status', 'sent')->count(),
            'placed_failed' => $failedFronts->where('placed_capi_status', 'failed')->count(), // .223
            'express' => $front->whereNotNull('express_fee')->count(),
            'attributed' => DB::table('order_sources')->whereIn('order_id', $ids ?: [0])->whereNotNull('ad_meta_id')->count(),
            ...$this->closed($ids),
            'fallback' => $failed['fallback'] ?? 0,
            // .242 (tienda-5): los dos primeros los manda la página; los frenados por conexión los cuenta el servidor
            'send_failed' => $failed['send_failed'] ?? 0, 'contact' => $failed['contact'] ?? 0, 'ip_limit' => $failed['ip_limit'] ?? 0,
            'why' => array_filter($failed, fn ($k) => in_array($k, ['view', 'fallback'], true) || preg_match('/^(releasit|carga|carga_falla):/', $k), ARRAY_FILTER_USE_KEY),
            'days' => $days,
            'funnel' => array_intersect_key($seen, array_flip(['view', 'start', 'submit', 'error', 'whatsapp', 'fallback'])),
            'pay_step' => array_filter($seen, fn ($k) => str_starts_with($k, 'paso2:'), ARRAY_FILTER_USE_KEY), // 2C
            'fields' => collect($seen)->filter(fn ($n, $k) => str_starts_with($k, 'field:'))->mapWithKeys(fn ($n, $k) => [substr($k, 6) => $n])->all(),
            'count' => ['status' => $status, 'from' => $from, 'to' => $ep['to'] ?? null, 'until' => $until, 'fails_from' => $failFrom, 'off' => $ep['off'] ?? null,
                'auto' => $ep['auto'] ?? null, 'manual' => $ep['manual'] ?? false, 'few' => $few]];
    }

    /**
     * Los pedidos del producto que entraron por Releasit: los que llegan de Shopify con él como producto principal. No son los del
     * formulario (WEB-), los hechos a mano (MAN-), los cambios, las devoluciones ni una venta extra. Shopify no dice cuál línea es la
     * extra: la principal es la de mayor importe, como en OrderEconomics.
     *
     * @return array<int, string> el pedido y su día
     */
    private function releasitOrders(int $productId, Carbon $from, Carbon $to): array
    {
        return DB::table('order_products as op')->join('orders as o', 'o.id', '=', 'op.order_id')->where('op.product_id', $productId)->where('op.is_upsell', false)
            ->whereBetween('o.created_at', [$from, $to])->where('o.is_return', false)->where('o.is_exchange', false)
            ->where('o.name', 'not like', 'WEB-%')->where('o.name', 'not like', 'MAN-%')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('order_products as x')->whereColumn('x.order_id', 'op.order_id')->where('x.is_upsell', false)
                ->whereColumn('x.product_id', '!=', 'op.product_id')->whereRaw('(x.price * x.quantity > op.price * op.quantity OR (x.price * x.quantity = op.price * op.quantity AND x.id < op.id))'))
            ->pluck('o.created_at', 'o.id')->map(fn ($v) => substr((string) $v, 0, 10))->all();
    }

    /**
     * El mismo producto en sus 14 días antes del formulario (hasta el último día en que no estaba en la página). Null si no tiene esos
     * 14 días, si son muy pocos pedidos o si en ellos el formulario ya estuvo: entonces se compara con el arranque de los demás.
     */
    private function before(int $productId, array $count): ?array
    {
        if ($count['off'] === null) {
            return null;
        }
        $to = $count['off'];
        $from = StorefrontCount::shift($to, 1 - self::DAYS);
        $visits = array_filter((new StorefrontCount())->visits($productId), fn ($v) => $v > 0);
        if ($visits === [] || min(array_keys($visits)) > $from) {
            return null;
        }
        $own = array_filter($visits, fn ($day) => $day >= $from && $day <= $to, ARRAY_FILTER_USE_KEY);
        $total = array_sum($own);
        $views = (int) DB::table('storefront_events')->where('product_id', $productId)->where('kind', 'view')->whereBetween('date', [$from, $to])->sum('count');
        // solo los días con visitas, como en lo de ahora
        $ids = array_keys(array_filter($this->releasitOrders($productId, Carbon::parse($from)->startOfDay(), Carbon::parse($to)->endOfDay()), fn ($day) => isset($own[$day])));
        if ($total <= 0 || $views >= $total * StorefrontCount::OFF || count($ids) < self::MIN_ORDERS) {
            return null;
        }
        $lines = DB::table('order_products')->whereIn('order_id', $ids)->groupBy('order_id')->selectRaw('order_id, SUM(price * quantity) s')->pluck('s', 'order_id');

        return ['orders' => count($ids), 'visits' => (float) $total, 'attributed' => DB::table('order_sources')->whereIn('order_id', $ids)->whereNotNull('ad_meta_id')->count(),
            ...$this->closed($ids), 'products' => 1, 'own' => true, 'from' => $from, 'to' => $to,
            // el Delivery Express de Releasit llega solo como $2 de más en el total (como en baseline)
            'express' => DB::table('orders')->whereIn('id', $ids)->get(['id', 'current_total_price'])
                ->filter(fn ($o) => abs((float) $o->current_total_price - (float) ($lines[$o->id] ?? 0) - 2) < 0.6)->count()];
    }

    /** La línea de comparación: los productos con Releasit en sus primeros 14 días (los que arrancaron en los últimos 180). */
    public function baseline(array $exclude): array
    {
        $out = ['orders' => 0, 'visits' => 0.0, 'attributed' => 0, 'delivered' => 0, 'closed' => 0, 'duplicates' => 0, 'express' => 0, 'products' => 0,
            'spend' => 0.0, 'revenue' => 0.0]; // .171: el gasto y lo vendido, para el experimento
        $firsts = DB::table('order_products as op')->join('orders as o', 'o.id', '=', 'op.order_id')->whereNotIn('op.product_id', $exclude ?: [0])
            ->where('o.name', 'not like', 'WEB-%')->groupBy('op.product_id')->selectRaw('op.product_id, MIN(o.created_at) f')->get()
            ->filter(fn ($r) => $r->f !== null && Carbon::parse($r->f)->gte(now()->subDays(180)) && Carbon::parse($r->f)->lte(now()->subDays(self::DAYS)));
        foreach ($firsts as $r) {
            $from = Carbon::parse($r->f)->startOfDay();
            $to = $from->copy()->addDays(self::DAYS);
            $ids = DB::table('order_products as op')->join('orders as o', 'o.id', '=', 'op.order_id')->where('op.product_id', $r->product_id)
                ->whereBetween('o.created_at', [$from, $to])->distinct()->pluck('o.id')->all();
            if ($ids === []) {
                continue;
            }
            $campaigns = DB::table('meta_campaigns')->where('product_id', $r->product_id)->pluck('meta_id')->map(fn ($v) => (string) $v)->all();
            $visits = (float) DB::table('meta_insights_daily')->where('level', 'campaign')->whereIn('meta_id', $campaigns ?: ['-'])
                ->whereBetween('date', [$from->toDateString(), $to->toDateString()])->sum('landing_page_views');
            if ($visits <= 0) {
                continue; // sin visitas de Meta no se puede comparar la conversión
            }
            $closed = $this->closed($ids);
            $lines = DB::table('order_products')->whereIn('order_id', $ids)->groupBy('order_id')->selectRaw('order_id, SUM(price * quantity) s')->pluck('s', 'order_id');
            $express = DB::table('orders')->whereIn('id', $ids)->get(['id', 'current_total_price'])
                ->filter(fn ($o) => abs((float) $o->current_total_price - (float) ($lines[$o->id] ?? 0) - 2) < 0.6)->count();
            $out['orders'] += count($ids);
            $out['visits'] += $visits;
            $out['attributed'] += DB::table('order_sources')->whereIn('order_id', $ids)->whereNotNull('ad_meta_id')->count();
            $out['delivered'] += $closed['delivered'];
            $out['closed'] += $closed['closed'];
            $out['duplicates'] += $closed['duplicates'];
            $out['express'] += $express;
            $out['products']++;
            $out['spend'] += (float) DB::table('meta_insights_daily')->where('level', 'campaign')->whereIn('meta_id', $campaigns ?: ['-'])
                ->whereBetween('date', [$from->toDateString(), $to->toDateString()])->sum('spend');
            $out['revenue'] += $this->deliveredRevenue($ids);
        }

        return $out;
    }

    /** Días que tarda un pedido en cerrarse (el mismo desfase del C y el BE): el experimento solo mira días ya cerrados. */
    public const MATURE_DAYS = 4;

    /** Con menos de esto todavía no se decide (en lo de ahora). */
    public const EXPERIMENT_DAYS = 14;

    public const EXPERIMENT_DELIVERED = 30;

    /** "Va mejor" si la publicidad se come 15 % menos de lo vendido (los productos y los momentos no son iguales). */
    public const EXPERIMENT_BETTER = 0.85;

    /** Puntos de efectividad que cuentan como "más efectividad". */
    public const EXPERIMENT_EFFECTIVENESS = 5;

    /**
     * Un lado del experimento con sus números (PHP puro): la efectividad, cuánto de lo vendido (los entregados) se fue en
     * publicidad, el costo por entregado y la ganancia por día.
     *
     * @return array{spend: float, orders: int, delivered: int, closed: int, revenue: float, effectiveness: ?float, ad_share: ?float, cost_per_delivered: ?float, profit_per_day: ?float}
     */
    public static function arm(float $spend, int $orders, int $delivered, int $closed, float $revenue, ?float $profitPerDay): array
    {
        return ['spend' => round($spend, 2), 'orders' => $orders, 'delivered' => $delivered, 'closed' => $closed, 'revenue' => round($revenue, 2),
            'effectiveness' => $closed > 0 ? round(100 * $delivered / $closed, 1) : null,
            'ad_share' => $revenue > 0 && $spend > 0 ? round(100 * $spend / $revenue, 1) : null,
            'cost_per_delivered' => $delivered > 0 && $spend > 0 ? round($spend / $delivered, 2) : null,
            'profit_per_day' => $profitPerDay !== null ? round($profitPerDay, 2) : null];
    }

    /**
     * El veredicto (PHP puro), con 14 días cerrados y 30 entregados ahora: va mejor si la publicidad se come 15 % menos de lo
     * vendido que antes, o si la efectividad sube 5 puntos sin que la publicidad suba; va peor si la publicidad sube y la
     * efectividad no; si no, sale parecido.
     *
     * @param ?array{ad_share: ?float, effectiveness: ?float} $before
     * @param array{delivered: int, ad_share: ?float, effectiveness: ?float} $after
     * @return array{key: string, text: string}
     */
    public static function experimentVerdict(?array $before, array $after, int $days): array
    {
        if ($days < self::EXPERIMENT_DAYS || $after['delivered'] < self::EXPERIMENT_DELIVERED) {
            return ['key' => 'measuring', 'text' => 'Midiendo: se decide con ' . self::EXPERIMENT_DAYS . ' días cerrados y ' . self::EXPERIMENT_DELIVERED
                . " entregados (van {$days} días y {$after['delivered']} entregados)."];
        }
        $a = $before['ad_share'] ?? null;
        $b = $after['ad_share'];
        if ($a === null || $b === null) {
            return ['key' => 'measuring', 'text' => 'No hay con qué comparar: faltan las ventas de antes o el gasto de Meta.'];
        }
        $ea = (float) ($before['effectiveness'] ?? 0);
        $eb = (float) ($after['effectiveness'] ?? 0);
        $numbers = 'la publicidad se come el ' . round($b) . ' % de lo vendido (antes ' . round($a) . ' %) y la efectividad es ' . round($eb)
            . ' % (antes ' . round($ea) . ' %)';
        if ($b <= $a * self::EXPERIMENT_BETTER || ($eb >= $ea + self::EXPERIMENT_EFFECTIVENESS && $b <= $a)) {
            return ['key' => 'go', 'text' => "Va mejor: {$numbers}. Puedes prenderlo en otro producto."];
        }
        if ($b > $a && $eb <= $ea) {
            return ['key' => 'back', 'text' => "Va peor: {$numbers}. Apaga «Purchase según cómo paga»."];
        }

        return ['key' => 'tie', 'text' => "Sale parecido: {$numbers}. No hace falta cambiar los demás productos."];
    }

    /**
     * `.171`: el experimento del producto con "Purchase según cómo paga" prendido (el primero de los del formulario), desde
     * la última vez que lo prendió y con los días ya cerrados, contra el mismo producto antes (sus últimos 14 días con gasto en Meta, si entregó al menos 10) o
     * contra el arranque de los demás productos.
     */
    public function experiment(array $productIds): array
    {
        $first = DB::table('meta_purchase_modes')->whereIn('product_id', $productIds ?: [0])->whereNull('campaign_meta_id')->orderBy('starts_on')->first();
        if (!$first) {
            return ['active' => false];
        }
        $productId = (int) $first->product_id;
        // desde la última vez que lo prendió (prenderlo para una prueba y apagarlo no cuenta)
        $mode = DB::table('meta_purchase_modes')->where('product_id', $productId)->whereNull('campaign_meta_id')->orderByDesc('starts_on')->orderByDesc('id')->first();
        $from = Carbon::parse($mode->starts_on)->startOfDay();
        $to = today()->subDays(self::MATURE_DAYS);
        if ($mode->ends_on !== null) {
            $to = $to->min(Carbon::parse($mode->ends_on));
        }
        $days = $to->gte($from) ? (int) $from->diffInDays($to) + 1 : 0;
        $campaigns = DB::table('meta_campaigns')->where('product_id', $productId)->pluck('meta_id')->map(fn ($v) => (string) $v)->all();

        $after = $days > 0 ? $this->window($productId, $campaigns, $from, $to) : self::arm(0, 0, 0, 0, 0, null);
        $fronts = $days > 0 ? DB::table('storefront_orders')->where('product_id', $productId)->whereNotNull('order_id')
            ->whereBetween('created_at', [$from, $to->copy()->endOfDay()])->get(['order_id', 'payment', 'purchase_mode', 'purchase_sent_at']) : collect();
        $metaOrders = $days > 0 ? (float) DB::table('meta_insights_daily')->where('level', 'campaign')->whereIn('meta_id', $campaigns ?: ['-'])
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])->sum('purchases') : 0.0;
        $waiting = $fronts->where('purchase_mode', 'delivery')->where('payment', '!=', 'pago_movil');
        $after += [
            'meta_sees' => $fronts->count() > 0 ? round(100 * $metaOrders / $fronts->count(), 1) : null,
            'prepaid' => $fronts->where('payment', 'pago_movil')->count(), 'advisor' => $fronts->where('payment', 'asesora')->count(),
            'courier' => DB::table('orders')->whereIn('id', $fronts->pluck('order_id')->all() ?: [0])->where('courier_shipment', true)->count(),
            // los Purchase que llegaron a Meta al entregar ÷ los entregados que no habían pagado antes
            'purchase_on_delivery' => [$waiting->whereNotNull('purchase_sent_at')->count(), DB::table('orders as o')->join('statuses as s', 's.id', '=', 'o.status_id')
                ->where('s.description', OrderStatus::ENTREGADO)->whereIn('o.id', $waiting->pluck('order_id')->all() ?: [0])->count()],
        ];

        // antes: sus últimos 14 días con gasto en Meta antes de prenderlo; si ahí no entregó al menos 10, el arranque de los demás
        $before = null;
        $basis = null;
        $last = DB::table('meta_insights_daily')->where('level', 'campaign')->whereIn('meta_id', $campaigns ?: ['-'])->where('date', '<', $from->toDateString())
            ->where('spend', '>', 0)->max('date');
        if ($last) {
            $end = Carbon::parse($last);
            $start = $end->copy()->subDays(self::DAYS - 1)->startOfDay();
            $own = $this->window($productId, $campaigns, $start, $end);
            if ($own['delivered'] >= self::MIN_CLOSED) {
                [$before, $basis] = [$own + ['from' => $start->toDateString(), 'to' => $end->toDateString()], 'own'];
            }
        }
        if ($before === null) {
            $b = $this->baseline([$productId]);
            if ($b['delivered'] > 0) {
                [$before, $basis] = [self::arm($b['spend'], $b['orders'], $b['delivered'], $b['closed'], $b['revenue'], null) + ['products' => $b['products']], 'launches'];
            }
        }

        $product = DB::table('products')->where('id', $productId)->first(['showable_name', 'title']);

        return ['active' => true, 'product' => $product?->showable_name ?: $product?->title,
            'from' => $from->toDateString(), 'to' => $to->toDateString(), 'days' => $days, 'before' => $before, 'basis' => $basis, 'after' => $after,
            'verdict' => self::experimentVerdict($before, $after, $days)];
    }

    /** Un producto entre dos días: sus pedidos (por fecha), el gasto de sus campañas, lo vendido entregado y la ganancia por día. */
    private function window(int $productId, array $campaigns, Carbon $from, Carbon $to): array
    {
        $ids = DB::table('order_products as op')->join('orders as o', 'o.id', '=', 'op.order_id')->where('op.product_id', $productId)
            ->whereBetween('o.created_at', [$from, $to->copy()->endOfDay()])->distinct()->pluck('o.id')->all();
        $spend = (float) DB::table('meta_insights_daily')->where('level', 'campaign')->whereIn('meta_id', $campaigns ?: ['-'])
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])->sum('spend');
        $closed = $this->closed($ids);
        $money = (float) DB::table('order_financials')->whereIn('order_id', $ids ?: [0])->selectRaw('COALESCE(SUM(revenue_main + revenue_upsell - revenue_refunded - cogs_main - cogs_upsell
            - delivery_cost - delivery_legacy_cost - commission_seller - commission_upsell - commission_leader - commission_deliverer), 0) m')->value('m');
        $days = (int) $from->diffInDays($to) + 1;

        return self::arm($spend, count($ids), $closed['delivered'], $closed['closed'], $this->deliveredRevenue($ids), ($money - $spend) / max(1, $days));
    }

    /** Lo vendido: el total de los pedidos entregados. */
    private function deliveredRevenue(array $ids): float
    {
        return (float) DB::table('orders as o')->join('statuses as s', 's.id', '=', 'o.status_id')->whereIn('o.id', $ids ?: [0])
            ->where('s.description', OrderStatus::ENTREGADO)->sum('o.current_total_price');
    }

    /** @return array{delivered: int, closed: int, duplicates: int} */
    private function closed(array $ids): array
    {
        $statuses = DB::table('orders as o')->join('statuses as s', 's.id', '=', 'o.status_id')->whereIn('o.id', $ids ?: [0])
            ->groupBy('s.description')->selectRaw('s.description d, COUNT(*) n')->pluck('n', 'd');
        $delivered = (int) ($statuses[OrderStatus::ENTREGADO] ?? 0);

        return ['delivered' => $delivered, 'closed' => $delivered + (int) ($statuses[OrderStatus::CANCELADO] ?? 0) + (int) ($statuses[OrderStatus::RECHAZADO] ?? 0),
            'duplicates' => DB::table('order_cancellations')->whereIn('order_id', $ids ?: [0])->where('category', 'duplicado')->distinct()->count('order_id')];
    }
}
