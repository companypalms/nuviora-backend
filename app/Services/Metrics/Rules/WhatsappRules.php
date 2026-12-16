<?php

namespace App\Services\Metrics\Rules;

/**
 * Panel del dueño › WhatsApp y el «Tiempo de respuesta en WhatsApp» de Equipo (hallazgos whatsapp-11 y n8n-11; dueño,
 * 14/12/2026; `secciones/panel-y-reportes` › reglas 84 a 86). PHP puro: recibe lo que lee Readers\WhatsappReader y cuenta.
 * Cada número tiene aquí mismo su explicación.
 *
 * Las reglas:
 * - Lo que escribió una persona sale de WhatsappMessage::countsForBucket (la única definición, la de las pestañas de
 *   «WhatsApp CRM»): lo del cliente, o lo nuestro escrito a mano desde el sistema. Lo automático (n8n, el sistema, el PDF) y
 *   el aviso «Orden …» no son respuesta.
 * - El tiempo de respuesta, además, no cuenta lo nuestro que Meta rechazó: no le llegó al cliente (a diferencia de las
 *   pestañas, donde sí corta la espera).
 * - El reloj solo corre con alguna tienda abierta (la jornada), aunque ese día la vendedora libre: el sistema no guarda
 *   quién trabajó cada día (el roster se apaga al cerrar).
 * - Lo que nadie contestó está «esperando» mientras ninguna tienda cerró desde que el cliente escribió; si cerró sin
 *   contestarle, «sin contestar».
 * - «Después» de un mensaje es por hora y, en el mismo segundo, por el orden en que se guardaron (el id).
 * - Todo se mide desde el 14/04/2026: antes, el sistema guardaba lo automático como escrito a mano.
 */
final class WhatsappRules
{
    /** Desde cuándo se separa lo automático de lo escrito a mano (la columna message_type nació ese día). */
    public const SINCE = '2026-04-14 00:00:00';

    /** Una respuesta a un mensaje automático cuenta si llega dentro de estas horas. */
    public const REPLY_HOURS = 24;

    public const SINCE_NOTE = 'Antes del 14/04/2026 el sistema no separaba lo automático de lo escrito a mano: esas fechas no se cuentan.';

    public const PERSONS_HELP = 'Todas las personas que nos escribieron por WhatsApp en estas fechas: clientes con pedido, clientes de antes y personas nuevas. Cada una cuenta una vez, el día de su primer mensaje de estas fechas. «Nuevas» son las que nunca habían hecho un pedido.';

    public const PERSONS_FILTERS_NOTE = 'Este cuadro no usa los filtros de tienda, ciudad, producto, origen ni pago: muchas personas escriben antes de tener un pedido.';

    public const TEMPLATES_HELP = 'Cada mensaje automático que mandaron n8n y el sistema en estas fechas, con su nombre en Meta. Desde el 02/11/2026 el sistema guarda el nombre de cada plantilla: antes de esa fecha este cuadro sale vacío. El PDF del producto que sale suelto (sin plantilla) no está. Con los filtros de tienda, ciudad, producto, origen o pago, solo los mensajes de esos pedidos.';

    /** Lo que explica cada columna del cuadro de mensajes automáticos, al pasar el cursor. */
    public const TEMPLATE_COLUMNS = [
        'sent' => 'Los que Meta aceptó. Los que rechazó salen debajo: «N no salieron».',
        'replied' => 'En cuántos el cliente escribió (o tocó un botón, como «Sí, confirmar pedido») después de este mensaje, antes de que le llegara otro automático y dentro de las 24 horas. Los de las últimas 24 horas todavía pueden sumar.',
        'delivered' => 'De los pedidos que recibieron este mensaje, cuántos están entregados hoy. Al pasar el cursor: cuántos de los que contestaron. Los de los últimos días todavía pueden subir.',
    ];

    /** Las 3 tarjetas de «Personas que escribieron». Todas pueden cambiar después (alguien contesta, se reparte, se entrega). */
    public const CARDS = [
        'no_seller' => [
            'label' => 'Sin vendedora',
            'format' => 'count',
            'better' => 'lower',
            'matures' => true,
            'help' => 'De las personas que escribieron, cuántas siguen hoy sin vendedora: ningún pedido suyo tiene vendedora y el cliente tampoco, así que ninguna vendedora ve su chat en «WhatsApp CRM»; solo el Admin y el Gerente. Pasa sobre todo con las que escriben con todas las tiendas cerradas.',
        ],
        'no_reply' => [
            'label' => 'Nadie les contestó',
            'format' => 'count',
            'better' => 'lower',
            'matures' => true,
            'help' => 'De las personas que escribieron, a cuántas nadie les escribió a mano desde el sistema después de su primer mensaje de estas fechas. Los mensajes automáticos no cuentan; uno escrito a mano que Meta no dejó salir sí cuenta como escrito, como en las pestañas de «WhatsApp CRM». Un «gracias» que no pedía respuesta también cuenta aquí.',
        ],
        'bought' => [
            'label' => 'Compraron',
            'format' => 'count',
            'better' => 'higher',
            'matures' => true,
            'help' => 'De las personas que escribieron, cuántas tienen hoy entregado un pedido que hicieron después de escribir o del que escribieron mientras seguía abierto (venta = «Entregado»). Las que tienen un pedido en camino todavía pueden sumar. Un cliente repetido de antes (un pedido hecho a mano que creó otro cliente con el mismo teléfono escrito de otra forma) puede no verse aquí; los pedidos a mano de ahora ya buscan al cliente por los últimos 10 dígitos.',
        ],
    ];

    /**
     * El nombre en palabras simples de cada plantilla (`secciones/whatsapp-y-n8n` › regla 14). Una plantilla que no está aquí
     * sale con su nombre de Meta: cuando nace una plantilla nueva, se agrega aquí.
     */
    public const LABELS = [
        'confirmacion_pedido_nuevo_competencia' => 'Confirma tu pedido',
        'no_respondio_confirmacion_en_1_hora_2' => 'Recordatorio de la 1 hora',
        'no_respondio_confirmacion_en_2_horas' => 'Recordatorio de las 3 horas',
        'pedido_recibido_fuera_de_horario' => 'Pedido fuera de horario',
        'seguimiento_pedido_segundo_dia' => 'Seguimiento del día siguiente',
        'ultimo_aviso_pedido' => 'Último aviso',
        'recuperacion_pedido_cancelado' => 'Recuperación del cancelado',
        'asignado_a_repartidor_basico' => 'Asignado a repartidor',
        'en_ruta_basico' => 'En ruta',
        'reprogramados_para_hoy_basico' => 'Reprogramado para hoy',
        'programado_para_otro_dia' => 'Programado para otro día',
        'cancelado_basico' => 'Cancelado',
        'sin_stock_basico' => 'Sin stock',
        'entregado_basico' => 'Entregado',
        'asignado_a_repartidor_pagado' => 'Asignado a repartidor (ya pagó)',
        'en_ruta_pagado' => 'En ruta (ya pagó)',
        'reprogramado_para_hoy_pagado' => 'Reprogramado para hoy (ya pagó)',
        'guia_encomienda_foto' => 'Foto de la guía de la encomienda',
        'pago_recibido_fuera_de_horario' => 'Pagó con la tienda cerrada',
        'pago_confirmado_domicilio' => 'Ya confirmamos tu pago (domicilio)',
        'pago_confirmado_encomienda' => 'Ya confirmamos tu pago (encomienda)',
        'pedido_encomienda_asesora' => 'Encomienda con asesora',
        'recordatorio_ubicacion' => 'Recordatorio de la ubicación',
        'guia_de_tu_producto' => 'PDF del producto',
        'pregunta_entrega_pedido' => '¿Te lo entregaron?',
        'gracias_por_avisarnos' => 'Gracias por avisarnos',
        'antes_de_recibir_pago_movil' => 'Antes de recibir (pago móvil)',
    ];

    /**
     * Los tramos con alguna tienda abierta, en orden y sin pisarse (dos tiendas abiertas a la vez cuentan una vez). Una
     * jornada sin cierre llega hasta ahora si es de hoy, o hasta las 23:59:59 de su día si es de un día pasado.
     *
     * @param  iterable<array|object>  $days  filas de business_days: date, open_at, close_at ('Y-m-d H:i:s')
     * @return list<array{0: string, 1: string}>
     */
    public static function intervals(iterable $days, string $now): array
    {
        $today = substr($now, 0, 10);
        $raw = [];
        foreach ($days as $d) {
            $d = (array) $d;
            $open = isset($d['open_at']) ? (string) $d['open_at'] : '';
            if ($open === '' || $open > $now) {
                continue;
            }
            $date = substr((string) ($d['date'] ?? $open), 0, 10);
            $close = !empty($d['close_at']) ? (string) $d['close_at'] : ($date >= $today ? $now : "{$date} 23:59:59");
            $close = min($close, $now);
            if ($close > $open) {
                $raw[] = [$open, $close];
            }
        }
        usort($raw, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $out = [];
        foreach ($raw as [$open, $close]) {
            $last = count($out) - 1;
            if ($last >= 0 && $open <= $out[$last][1]) {
                $out[$last][1] = max($out[$last][1], $close);
            } else {
                $out[] = [$open, $close];
            }
        }

        return $out;
    }

    /** Las horas con alguna tienda abierta entre dos momentos ('Y-m-d H:i:s'). */
    public static function openHours(string $from, string $to, array $intervals): float
    {
        if ($to <= $from || $intervals === []) {
            return 0.0;
        }
        // El primer tramo que termina después de $from (búsqueda binaria: los tramos están en orden y no se pisan)
        $lo = 0;
        $hi = count($intervals);
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($intervals[$mid][1] <= $from) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }
        $seconds = 0;
        for ($i = $lo; $i < count($intervals) && $intervals[$i][0] < $to; $i++) {
            $start = max($from, $intervals[$i][0]);
            $end = min($to, $intervals[$i][1]);
            if ($end > $start) {
                $seconds += strtotime($end) - strtotime($start);
            }
        }

        return round($seconds / 3600, 4);
    }

    /**
     * Las esperas: cada mensaje del cliente que empieza una (lo anterior que cuenta no era del cliente) con su vendedora y lo
     * que tardó la primera respuesta a mano, en horas con tienda abierta; sin respuesta, hours en null y:
     * - waiting (esperando): ninguna tienda cerró desde que escribió (escribió en la jornada que sigue abierta, o con todo
     *   cerrado y todavía no termina la jornada siguiente): todavía se le puede contestar a tiempo;
     * - si no (alguna tienda cerró sin contestarle), «sin contestar».
     * Sin $now (lo de ahora), nada cuenta como esperando.
     *
     * @param  iterable<array|object>  $rows  client_id, at, prev_client (1 del cliente, 0 nuestro, null nada antes), reply_at, seller
     * @param  list<array{0: string, 1: string}>  $intervals  los de intervals(), armados con este mismo $now
     * @return \Generator<array{seller: ?int, hours: ?float, waiting: bool}>
     */
    public static function waits(iterable $rows, array $intervals, ?string $now = null): \Generator
    {
        foreach ($rows as $r) {
            $r = (array) $r;
            // El lector ya trae solo las que empiezan una espera; se vuelve a mirar por si acaso
            if ($r['prev_client'] !== null && (int) $r['prev_client'] === 1) {
                continue;
            }
            $answered = $r['reply_at'] !== null;
            yield [
                'seller' => $r['seller'] !== null ? (int) $r['seller'] : null,
                'hours' => $answered ? self::openHours((string) $r['at'], (string) $r['reply_at'], $intervals) : null,
                'waiting' => !$answered && $now !== null && !self::closedSince((string) $r['at'], $intervals, $now),
            ];
        }
    }

    /**
     * ¿Cerró alguna tienda entre ese momento y ahora? El primer tramo abierto que termina después de ese momento: si terminó
     * antes de ahora, cerró; si termina ahora (la jornada de hoy, todavía sin cerrar) o no hay ninguno (de noche), no.
     */
    private static function closedSince(string $at, array $intervals, string $now): bool
    {
        $lo = 0;
        $hi = count($intervals);
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi, 2);
            if ($intervals[$mid][1] <= $at) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }

        return $lo < count($intervals) && $intervals[$lo][1] < $now;
    }

    /** ¿El período toca las últimas 24 horas? Entonces «Contestaron» todavía puede subir. */
    public static function repliesOpen(string $periodEnd, string $now): bool
    {
        return strtotime($periodEnd) > strtotime($now) - self::REPLY_HOURS * 3600;
    }

    /**
     * Cuenta a las personas que escribieron.
     *
     * @param  iterable<array|object>  $rows  una por persona: is_new, has_seller, replied, ordered, bought (0 o 1)
     * @return array{wrote: int, new: int, no_seller: int, no_reply: int, ordered: int, bought: int}
     */
    public static function persons(iterable $rows): array
    {
        $out = ['wrote' => 0, 'new' => 0, 'no_seller' => 0, 'no_reply' => 0, 'ordered' => 0, 'bought' => 0];
        foreach ($rows as $r) {
            $r = (array) $r;
            $out['wrote']++;
            $out['new'] += (int) (bool) $r['is_new'];
            $out['no_seller'] += (int) !$r['has_seller'];
            $out['no_reply'] += (int) !$r['replied'];
            $out['ordered'] += (int) (bool) $r['ordered'];
            $out['bought'] += (int) (bool) $r['bought'];
        }

        return $out;
    }

    /** Las tarjetas «Sin vendedora», «Nadie les contestó» y «Compraron», contra el período anterior. */
    public static function personCards(array $now, array $before, bool $maturing): array
    {
        $of = fn (int $n) => $n . ' de ' . $now['wrote'] . ($now['wrote'] > 0 ? ' (' . self::pctText($n * 100 / $now['wrote']) . ' %)' : '');
        $details = [
            'no_seller' => $of($now['no_seller']),
            'no_reply' => $of($now['no_reply']),
            'bought' => $of($now['bought']) . ' · ' . ($now['ordered'] === 1 ? '1 tenía o hizo un pedido' : "{$now['ordered']} tenían o hicieron un pedido"),
        ];
        $cards = [];
        foreach (self::CARDS as $key => $m) {
            $cards[] = Card::make($key, $m, $now[$key], $before[$key] ?? null, $details[$key], $maturing);
        }

        return $cards;
    }

    /**
     * Una fila por plantilla: salieron (Meta las aceptó), no salieron, contestaron (el cliente escribió después, antes del
     * siguiente automático y dentro de las 24 horas) y, de sus pedidos, cuántos están entregados hoy. De la que más salió a
     * la que menos (a igual cantidad, por nombre).
     *
     * @param  iterable<array|object>  $rows  un mensaje automático: template, client_id, order_id, at, failed, delivered,
     *                                        next_in_at (el siguiente mensaje del cliente) y next_auto_at (el siguiente automático);
     *                                        y, para desempatar el mismo segundo, next_in_id y next_auto_id (el orden en que se guardaron)
     */
    public static function templates(iterable $rows): array
    {
        $by = [];
        foreach ($rows as $r) {
            $r = (array) $r;
            $key = (string) $r['template'];
            $t = &$by[$key];
            $t ??= ['sent' => 0, 'failed' => 0, 'replied' => 0, 'orders' => [], 'replied_orders' => []];
            if ((int) $r['failed'] === 1) {
                $t['failed']++;
                unset($t);
                continue;
            }
            $t['sent']++;
            $replied = self::answered($r);
            $t['replied'] += $replied ? 1 : 0;
            if ($r['order_id'] !== null) {
                $order = (int) $r['order_id'];
                $t['orders'][$order] = (bool) $r['delivered'];
                if ($replied) {
                    $t['replied_orders'][$order] = (bool) $r['delivered'];
                }
            }
            unset($t);
        }

        $out = [];
        foreach ($by as $template => $t) {
            $delivered = count(array_filter($t['orders']));
            $out[] = [
                'template' => $template,
                'label' => self::LABELS[$template] ?? $template,
                'sent' => $t['sent'],
                'failed' => $t['failed'],
                'replied' => $t['replied'],
                'replied_pct' => self::pct($t['replied'], $t['sent']),
                'orders' => count($t['orders']),
                'delivered' => $delivered,
                'delivered_pct' => self::pct($delivered, count($t['orders'])),
                'replied_orders' => count($t['replied_orders']),
                'delivered_replied' => count(array_filter($t['replied_orders'])),
            ];
        }
        usort($out, fn ($a, $b) => [$b['sent'], $a['label']] <=> [$a['sent'], $b['label']]);

        return $out;
    }

    /**
     * ¿El cliente contestó este mensaje? Antes del siguiente automático y dentro de las 24 horas. En el mismo segundo manda el
     * orden en que se guardaron: al tocar «Sí, me lo entregaron», las gracias automáticas se guardan en la misma petición,
     * casi siempre en el mismo segundo y después del botón; ese «Sí» es la respuesta a la pregunta. Sin ese orden, el mismo
     * segundo cuenta como contestado (lo automático de ese segundo lo dispara lo que escribió el cliente).
     */
    private static function answered(array $r): bool
    {
        $in = $r['next_in_at'] ?? null;
        if ($in === null) {
            return false;
        }
        $in = (string) $in;
        if (strtotime($in) > strtotime((string) $r['at']) + self::REPLY_HOURS * 3600) {
            return false;
        }
        $auto = $r['next_auto_at'] ?? null;
        if ($auto === null || $in !== (string) $auto) {
            return $auto === null || $in < (string) $auto;
        }
        $inId = $r['next_in_id'] ?? null;
        $autoId = $r['next_auto_id'] ?? null;

        return $inId === null || $autoId === null || (int) $inId < (int) $autoId;
    }

    /** null cuando no hay base: la pantalla muestra «—» en vez de un 0 % engañoso. */
    private static function pct(int $part, int $total): ?float
    {
        return $total > 0 ? round($part * 100 / $total, 1) : null;
    }

    /** "20", "33,3": un decimal solo si hace falta. */
    private static function pctText(float $value): string
    {
        $rounded = round($value, 1);

        return $rounded == floor($rounded) ? number_format($rounded, 0, ',', '.') : number_format($rounded, 1, ',', '.');
    }
}
