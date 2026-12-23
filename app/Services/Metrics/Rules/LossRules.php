<?php

namespace App\Services\Metrics\Rules;

use App\Constants\OrderStatus;
use App\Constants\ReturnReasons;
use App\Services\Metrics\Period;
use App\Services\Orders\Cancellations;
use App\Services\Orders\Rejections;
use Illuminate\Support\Str;

/**
 * Pérdidas del panel del dueño (diccionario de métricas, §4 y §8): cancelaciones y sus motivos, rechazos en puerta,
 * devoluciones y cambios, y lo que costó lo que no se vendió. PHP puro: recibe los pedidos con su cancelación
 * (OrderFactsReader::losses) y cuenta. Cada número tiene aquí mismo su explicación.
 *
 * Las reglas:
 * - Cuenta los pedidos CREADOS en el período (§1). Cancelados y rechazados = los que hoy están así (sin cambios ni
 *   devoluciones, que se cuentan aparte), salvo la venta no reportada que el dueño le cobró a la agencia (.229): cuenta como
 *   entregada, como en el resto del Panel.
 * - El motivo, el momento y quién canceló salen de la última cancelación del pedido (order_cancellations). Las de antes
 *   del 29/10/2026 no tienen motivo de la lista; las más viejas pueden no tener ni el registro.
 * - El rechazo en puerta se agrupa por la última novedad que tuvo el pedido, con los nombres de las tres ventanas de
 *   novedades juntos, y desde panel-y-reportes-12 también por el motivo de la lista que se eligió al marcarlo «Rechazado» o al
 *   cancelarlo después de salir (Orders\Rejections: una sola lista para las dos).
 */
final class LossRules
{
    public const METRICS = [
        'cancelled' => [
            'label' => 'Cancelados',
            'format' => 'count',
            'better' => 'lower',
            'matures' => true,
            'help' => 'Pedidos creados en este período que hoy están cancelados, por la vendedora, por administración o por el cierre automático de la jornada. Puede subir en los próximos días, si se cancelan pedidos que siguen en proceso.',
        ],
        'rejected' => [
            'label' => 'Rechazados en puerta',
            'format' => 'count',
            'better' => 'lower',
            'matures' => true,
            'help' => 'Pedidos creados en este período que el cliente no recibió cuando el repartidor llegó (hoy están en "Rechazado"). Ya costaron el envío.',
        ],
        'returns' => [
            'label' => 'Devoluciones y cambios',
            'format' => 'count',
            'better' => 'lower',
            'help' => 'Pedidos de cambio de producto o de devolución creados en este período. No son ventas nuevas: muestran clientes que no quedaron conformes.',
        ],
        'failed_shipping' => [
            'label' => 'Costo de envíos fallidos',
            'format' => 'money',
            'better' => 'lower',
            'matures' => true,
            'help' => 'Lo que se pagó (o se va a pagar) a agencias y repartidores por llevar pedidos de este período que no se entregaron: rechazados, o cancelados después de salir. Incluye lo que cobró MRW o Zoom por esas encomiendas, cuando se sabe cuánto fue (leído de la guía o corregido). Es dinero perdido.',
        ],
        'refunded' => [
            'label' => 'Dinero devuelto a clientes',
            'format' => 'money',
            'better' => 'lower',
            'matures' => true,
            'help' => 'Lo que se le devolvió a clientes por pedidos de este período que ya se habían entregado (reembolsos y devoluciones). Ya está restado del monto vendido.',
        ],
    ];

    /** Los motivos que no son de la lista. */
    public const EXTRA_REASONS = [
        Cancellations::SYSTEM_CATEGORY => 'Cierre de la jornada (sin resolver dos veces)',
        Cancellations::STALE_STOCK_CATEGORY => 'Más de 30 días en «Sin Stock» (lo canceló el sistema)',
        Cancellations::FORGOTTEN_CATEGORY => 'Nadie lo tocó en 7 días y guardaba una pieza (lo canceló el sistema)',
        'sin_lista' => 'Sin motivo de la lista (antes del 29/10)',
        'sin_registro' => 'Sin registro del motivo',
    ];

    /** En qué momento se cancelan: el estado que tenía el pedido justo antes. */
    public const STAGES = [
        'before_contact' => ['label' => 'Antes de hablar con el cliente', 'statuses' => [OrderStatus::NUEVO, OrderStatus::ASIGNADO_VENDEDOR, OrderStatus::SIN_STOCK]],
        'calls' => ['label' => 'En las llamadas', 'statuses' => [OrderStatus::LLAMADO_1, OrderStatus::LLAMADO_2, OrderStatus::LLAMADO_3]],
        'scheduled' => ['label' => 'Programados o esperando', 'statuses' => [OrderStatus::PROGRAMADO_MAS_TARDE, OrderStatus::PROGRAMADO_OTRO_DIA, 'Reprogramado', OrderStatus::REPROGRAMADO_HOY, OrderStatus::ESPERANDO_UBICACION]],
        'confirmed' => ['label' => 'Después de confirmar', 'statuses' => ['Confirmado', OrderStatus::PENDIENTE_AGENCIA, OrderStatus::ASIGNAR_A_AGENCIA, OrderStatus::ASIGNADO_A_REPARTIDOR, OrderStatus::ASIGNAR_REPARTIDOR]],
        'street' => ['label' => 'Ya en la calle', 'statuses' => [OrderStatus::EN_RUTA, OrderStatus::NOVEDADES, OrderStatus::NOVEDAD_SOLUCIONADA]],
        'unknown' => ['label' => 'Sin dato', 'statuses' => []],
    ];

    /** Quién cancela. */
    public const WHO = [
        'seller' => 'Vendedora',
        'admin' => 'Administración',
        'system' => 'Cierre automático',
        'other' => 'Otro',
        'unknown' => 'Sin dato',
    ];

    /**
     * panel-y-reportes-12: los nombres de las tres ventanas de novedades (la del pedido, ReportNovedadDialog; la del tablero,
     * NoveltyDialog; y la de la logística propia, LogisticsNovelty::TYPES), en minúsculas y sin acentos, con el nombre con que
     * se cuentan. Los otros tipos de la logística propia y «Rechazado» del tablero van con su nombre tal cual; cualquier otro
     * texto, «Otro». Las dos listas de las ventanas siguen siendo distintas (hallazgo pedidos-11).
     */
    public const NOVELTIES = [
        'no atendio' => 'No atendió',
        'cliente no atendio' => 'No atendió',
        'cliente no responde' => 'No atendió',
        'cambio ubicacion' => 'Cambió ubicación',
        'cambio de ubicacion' => 'Cambió ubicación',
        'cambio de ubicacion o direccion' => 'Cambió ubicación',
        'cambio metodo de pago' => 'Cambió método de pago',
        'cambio de metodo de pago' => 'Cambió método de pago',
        'otro' => 'Otro',
    ];

    /** Los tipos que se cuentan con su nombre tal cual. */
    public const NOVELTIES_AS_IS = ['Rechazado', 'Cliente tarda en bajar', 'Referencia o acceso al edificio', 'Cambio de producto o cantidad',
        'Descuento, precio o negociación', 'El cliente cancela', 'Problema de pago o vuelto'];

    public const NO_NOVELTY = 'Sin novedad registrada';

    public const REASONS_HELP = 'Por qué se cancelaron los pedidos de este período: el motivo de la lista que eligió quien canceló. Desde el 29/10/2026 se elige al cancelar; las de antes salen aparte.';
    public const STAGES_HELP = 'En qué momento se cancelaron: el estado que tenía el pedido justo antes. Si muchos se cancelan después de confirmar o ya en la calle, ya costaron trabajo y envío.';
    public const WHO_HELP = 'Quién canceló: la vendedora, administración (Admin, Gerente o Master) o el cierre automático de la jornada (pedidos que llegaron dos veces al cierre sin resolverse).';
    public const REJECTED_HELP = 'Los rechazos en puerta, según la última novedad que tuvo el pedido, con los nombres de las tres ventanas de novedades juntos (la del pedido, la del tablero y la de la logística propia).';

    /** panel-y-reportes-12: la caja «¿Por qué no lo recibieron?». */
    public const DOOR_HELP = 'Por qué el cliente no recibió el pedido: el motivo de la lista que se eligió al marcarlo «Rechazado» o al cancelarlo después de salir con el motorizado (la misma lista para los dos). Los rechazos de antes de que se pidiera salen «Sin motivo elegido».';
    public const LATEST_HELP = 'Los últimos motivos escritos por quien canceló, tal cual. Son los que lee la IA para su análisis.';

    /** Cuántos motivos escritos se muestran en la lista. */
    public const LATEST = 15;

    /** .249 (regla 80 de panel-y-reportes): la caja «¿Por qué cambian o devuelven?». */
    public const RETURNS_WHY_HELP = 'Los cambios creados y los reembolsos registrados en este período, por qué fueron y de qué producto. El motivo se elige al crearlos; lo de antes de que se pidiera sale «Sin motivo (de antes)». Los reembolsos van por la fecha en que se registraron.';

    /** La clave de «Sin motivo (de antes)» en returnsWhy. */
    public const NO_REASON = 'none';

    /**
     * .249: ¿por qué cambian o devuelven? Cada hecho es ['product' => nombre, 'reason' => clave de ReturnReasons o
     * null]. by_reason, en el orden fijo de la lista (y «Sin motivo (de antes)» al final), solo los que tienen algo, con
     * cuántos cambios y cuántos reembolsos; by_product, de cada producto cuántos de cada motivo y el total, del que más tiene
     * al que menos. Cuenta pedidos, no dinero (el dinero devuelto sigue en su tarjeta).
     *
     * @param iterable<array{product: string, reason: ?string}> $exchanges
     * @param iterable<array{product: string, reason: ?string}> $refunds
     * @return array{by_reason: list<array{key: string, label: string, exchanges: int, refunds: int, total: int}>,
     *               by_product: list<array{product: string, counts: array<string, int>, total: int}>}
     */
    public static function returnsWhy(iterable $exchanges, iterable $refunds): array
    {
        $labels = ReturnReasons::LABELS + [self::NO_REASON => ReturnReasons::NONE_LABEL];
        $reasons = array_fill_keys(array_keys($labels), ['exchanges' => 0, 'refunds' => 0]);
        $products = [];
        foreach (['exchanges' => $exchanges, 'refunds' => $refunds] as $kind => $facts) {
            foreach ($facts as $f) {
                $f = (array) $f;
                $key = isset(ReturnReasons::LABELS[$f['reason'] ?? '']) ? $f['reason'] : self::NO_REASON;
                $reasons[$key][$kind]++;
                $product = (string) ($f['product'] ?? '') ?: 'Sin producto';
                $products[$product] ??= ['product' => $product, 'counts' => array_fill_keys(array_keys($labels), 0), 'total' => 0];
                $products[$product]['counts'][$key]++;
                $products[$product]['total']++;
            }
        }
        $byReason = [];
        foreach ($reasons as $key => $n) {
            if ($n['exchanges'] + $n['refunds'] > 0) {
                $byReason[] = ['key' => $key, 'label' => $labels[$key], 'exchanges' => $n['exchanges'], 'refunds' => $n['refunds'],
                    'total' => $n['exchanges'] + $n['refunds']];
            }
        }
        $byProduct = array_values($products);
        usort($byProduct, fn ($a, $b) => [$b['total'], $a['product']] <=> [$a['total'], $b['product']]);

        return ['by_reason' => $byReason, 'by_product' => $byProduct];
    }

    /**
     * Un hecho es un pedido: ['created_at', 'kind', 'outcome', 'status', 'novedad_type', 'shipping', 'refunded',
     * 'order_number', y su última cancelación: 'category', 'source', 'reason', 'cancelled_at', 'previous_status',
     * 'user_name', 'user_role'].
     *
     * @param iterable<array|object> $facts
     */
    public static function compute(iterable $facts, Period $period): array
    {
        $start = $period->start->format('Y-m-d H:i:s');
        $end = $period->end->format('Y-m-d H:i:s');
        $t = ['created' => 0, 'cancelled' => 0, 'rejected' => 0, 'exchanges' => 0, 'returns_only' => 0, 'failed_shipping' => 0.0,
            'failed_orders' => 0, 'refunded' => 0.0, 'refunded_orders' => 0];
        $reasons = [];
        $stages = array_fill_keys(array_keys(self::STAGES), 0);
        $who = array_fill_keys(array_keys(self::WHO), 0);
        $novelties = [];
        $door = array_fill_keys([...array_keys(Rejections::REASONS), Rejections::NONE], ['rejected' => 0, 'cancelled' => 0]);
        $latest = [];
        $stageOf = [];
        foreach (self::STAGES as $key => $s) {
            foreach ($s['statuses'] as $status) {
                $stageOf[$status] = $key;
            }
        }

        foreach ($facts as $fact) {
            $f = (array) $fact;
            if ((string) $f['created_at'] < $start || (string) $f['created_at'] > $end) {
                continue;
            }
            if ($f['kind'] !== SalesRules::NORMAL) {
                $f['kind'] === 'exchange' ? $t['exchanges']++ : $t['returns_only']++;
                continue;
            }
            $t['created']++;
            if ($f['outcome'] === SalesRules::NOT_DELIVERED && (float) $f['shipping'] > 0) {
                $t['failed_shipping'] += (float) $f['shipping'];
                $t['failed_orders']++;
            }
            if ((float) $f['refunded'] > 0) {
                $t['refunded'] += (float) $f['refunded'];
                $t['refunded_orders']++;
            }
            // La venta no reportada que el dueño le cobró a la agencia (.229) sigue «Rechazado» o «Cancelado», pero el cliente sí
            // lo recibió: el Panel la cuenta como entregada (Ventas, Dinero), así que aquí no es un rechazo ni una cancelación
            if ($f['outcome'] === SalesRules::DELIVERED) {
                continue;
            }
            if ($f['status'] === OrderStatus::RECHAZADO) {
                $t['rejected']++;
                $n = self::novelty($f['novedad_type'] ?? null);
                $novelties[$n] = ($novelties[$n] ?? 0) + 1;
                $door[Rejections::reason($f['rejection_reason'] ?? null) ?? Rejections::NONE]['rejected']++;
                continue;
            }
            if ($f['status'] !== OrderStatus::CANCELADO) {
                continue;
            }

            $t['cancelled']++;
            $reason = $f['source'] === null && $f['category'] === null && $f['reason'] === null ? 'sin_registro'
                : ($f['category'] ?? ($f['source'] === 'system' ? Cancellations::SYSTEM_CATEGORY : 'sin_lista'));
            $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
            // panel-y-reportes-12: cancelado después de salir, con el motivo de la lista de la puerta
            if ($f['source'] !== 'system' && Rejections::reason($f['category']) !== null) {
                $door[$f['category']]['cancelled']++;
            }
            $stages[$stageOf[$f['previous_status'] ?? ''] ?? 'unknown']++;
            $who[self::who($f)]++;
            if ($f['source'] === 'user' && !empty($f['reason'])) {
                $latest[] = [
                    'order_number' => $f['order_number'],
                    'cancelled_at' => $f['cancelled_at'],
                    'category' => self::reasonLabel($reason),
                    'stage' => self::STAGES[$stageOf[$f['previous_status'] ?? ''] ?? 'unknown']['label'],
                    'who' => self::who($f) === 'seller' ? self::firstName($f['user_name']) : self::WHO[self::who($f)],
                    'reason' => $f['reason'],
                ];
            }
        }

        arsort($reasons);
        arsort($novelties);
        usort($latest, fn ($a, $b) => strcmp((string) $b['cancelled_at'], (string) $a['cancelled_at']));
        $t['returns'] = $t['exchanges'] + $t['returns_only'];
        $t['failed_shipping'] = round($t['failed_shipping'], 2);
        $t['refunded'] = round($t['refunded'], 2);

        return [
            'totals' => $t,
            'reasons' => array_map(fn ($k, $n) => ['key' => $k, 'label' => self::reasonLabel($k), 'count' => $n], array_keys($reasons), $reasons),
            'stages' => array_values(array_filter(array_map(fn ($k, $n) => ['key' => $k, 'label' => self::STAGES[$k]['label'], 'count' => $n], array_keys($stages), $stages), fn ($s) => $s['count'] > 0)),
            'who' => array_values(array_filter(array_map(fn ($k, $n) => ['key' => $k, 'label' => self::WHO[$k], 'count' => $n], array_keys($who), $who), fn ($w) => $w['count'] > 0)),
            'novelties' => array_map(fn ($k, $n) => ['label' => $k, 'count' => $n], array_keys($novelties), $novelties),
            'door' => self::doorRows($door),
            'latest' => array_slice($latest, 0, self::LATEST),
        ];
    }

    public static function cards(array $now, array $before, bool $maturing): array
    {
        $share = fn (int $n) => $now['created'] > 0 ? ' (' . number_format($n / $now['created'] * 100, 1, ',', '.') . ' %)' : '';
        $details = [
            'cancelled' => Card::plural($now['cancelled'], 'cancelado', 'cancelados') . ' de ' . Card::plural($now['created'], 'creado', 'creados') . $share($now['cancelled']),
            'rejected' => Card::plural($now['rejected'], 'rechazado', 'rechazados') . ' de ' . Card::plural($now['created'], 'creado', 'creados') . $share($now['rejected']),
            'returns' => Card::plural($now['exchanges'], 'cambio', 'cambios') . ' y ' . Card::plural($now['returns_only'], 'devolución', 'devoluciones'),
            'failed_shipping' => 'Envío de ' . Card::plural($now['failed_orders'], 'pedido que no se entregó', 'pedidos que no se entregaron'),
            'refunded' => Card::plural($now['refunded_orders'], 'pedido con dinero devuelto', 'pedidos con dinero devuelto'),
        ];
        $cards = [];
        foreach (self::METRICS as $key => $m) {
            $cards[] = Card::make($key, $m, $now[$key], $before[$key], $details[$key], $maturing);
        }

        return $cards;
    }

    public static function reasonLabel(string $key): string
    {
        // panel-y-reportes-12: el «Otro» de la lista de la puerta, distinto del «Otro» de siempre
        return $key === Rejections::OTHER ? 'Otro (ya había salido)' : (Cancellations::label($key) ?? self::EXTRA_REASONS[$key] ?? $key);
    }

    /** panel-y-reportes-12: el nombre con que se cuenta la última novedad de un rechazo (las tres ventanas juntas). */
    public static function novelty(?string $type): string
    {
        $type = trim((string) $type);
        if ($type === '') {
            return self::NO_NOVELTY;
        }
        if (in_array($type, self::NOVELTIES_AS_IS, true)) {
            return $type;
        }

        return self::NOVELTIES[mb_strtolower(Str::ascii($type))] ?? 'Otro';
    }

    /**
     * «¿Por qué no lo recibieron?», en el orden de la lista y «Sin motivo elegido» al final, solo los que tienen algo.
     *
     * @return list<array{key: string, label: string, rejected: int, cancelled: int, total: int}>
     */
    private static function doorRows(array $door): array
    {
        $rows = [];
        foreach ($door as $key => $n) {
            if ($n['rejected'] + $n['cancelled'] > 0) {
                $rows[] = ['key' => $key, 'label' => Rejections::label($key) ?? Rejections::NONE_LABEL, 'rejected' => $n['rejected'],
                    'cancelled' => $n['cancelled'], 'total' => $n['rejected'] + $n['cancelled']];
            }
        }

        return $rows;
    }

    private static function who(array $f): string
    {
        if ($f['source'] === 'system') {
            return 'system';
        }
        if ($f['source'] === null && $f['user_role'] === null) {
            return 'unknown';
        }

        return match ($f['user_role']) {
            'Vendedor' => 'seller',
            'Admin', 'Gerente', 'Master' => 'admin',
            default => 'other',
        };
    }

    /** Solo el primer nombre de la vendedora (dueño, 2026-10-29). */
    public static function firstName(?string $name): string
    {
        $name = trim((string) $name);

        return $name === '' ? 'Vendedora' : explode(' ', $name)[0];
    }
}
