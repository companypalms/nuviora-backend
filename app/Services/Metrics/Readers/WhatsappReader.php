<?php

namespace App\Services\Metrics\Readers;

use App\Constants\OrderStatus;
use App\Models\WhatsappMessage;
use App\Services\Metrics\Filters;
use App\Services\Metrics\Period;
use App\Services\Metrics\Rules\WhatsappRules;
use App\Services\WhatsApp\ChatOwner;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;

/**
 * Lee, sin cambiar nada, los chats de WhatsApp para el panel del dueño (hallazgos whatsapp-11 y n8n-11; dueño, 14/12/2026):
 * las esperas de cada cliente con la dueña de su chat (el tiempo de respuesta de Equipo), las personas que escribieron y los
 * mensajes automáticos. Las reglas que lo convierten en números están en Rules\WhatsappRules.
 *
 * - Qué escribió una persona: WhatsappMessage::countsForBucket, la única definición (la de las pestañas de «WhatsApp CRM»),
 *   con el corte en el 14/04/2026 (WhatsappRules::SINCE): antes de ese día todo cuenta como escrito por una persona, porque el
 *   sistema no separaba lo automático. Nada se mide antes de esa fecha.
 * - La dueña del chat en cada momento: la misma regla que WhatsApp\ChatOwner (whatsapp-y-n8n › regla 2), con la historia que
 *   se guarda: el último traspaso (whatsapp_chat_handoffs) si después no cambió la vendedora de ningún pedido; si no, la que
 *   tenía en ese momento su último pedido con vendedora (el historial de estados); si no, la de su ficha de hoy
 *   (clients.agent_id: su historia no se guarda). Si esa regla cambia, hay que cambiarla también aquí (ownerSql).
 * - Solo llegan a PHP las filas que hacen falta (->cursor()): las que empiezan una espera, una por persona, un envío por fila.
 */
class WhatsappReader
{
    /**
     * Las jornadas de las tiendas desde el día antes del período hasta hoy (las respuestas pueden llegar después del período),
     * para el reloj de «con alguna tienda abierta».
     *
     * @return list<array{date: string, open_at: string, close_at: ?string}>
     */
    public function openDays(Period $period): array
    {
        return DB::table('business_days')->whereNotNull('open_at')->where('open_at', '<=', Carbon::now()->format('Y-m-d H:i:s'))
            ->where('date', '>=', $period->start->subDay()->toDateString())
            ->orderBy('open_at')
            ->get(['date', 'open_at', 'close_at'])
            ->map(fn ($d) => ['date' => substr((string) $d->date, 0, 10), 'open_at' => (string) $d->open_at,
                'close_at' => $d->close_at !== null ? (string) $d->close_at : null])
            ->all();
    }

    /**
     * Cada mensaje del cliente del período que empieza una espera (lo anterior que cuenta no era suyo), con la primera
     * respuesta a mano que le llegó (no cuenta lo que Meta rechazó) y la dueña del chat en ese momento. Con filtros, solo los
     * mensajes unidos a un pedido de esa tienda, ciudad o producto.
     *
     * @return LazyCollection<object{id, client_id, at, prev_client, reply_at, seller}>
     */
    public function waits(Period $period, Filters $filters): LazyCollection
    {
        $range = $this->range($period);
        if ($range === null) {
            return LazyCollection::empty();
        }
        $inner = $this->filtered(DB::table('whatsapp_messages as m')->join('clients as c', 'c.id', '=', 'm.client_id'), $filters, 'm.order_id')
            ->where('m.is_from_client', true)
            // lo del cliente siempre es incoming_message desde el 14/04: así la base usa el índice de (message_type, sent_at)
            ->where('m.message_type', WhatsappMessage::TYPE_INCOMING)
            ->whereBetween('m.sent_at', $range)
            ->select('m.id', 'm.client_id', 'm.sent_at as at', 'c.agent_id as client_seller')
            ->selectSub($this->previous(), 'prev_client');

        return DB::query()->fromSub($inner, 'x')
            // Varios mensajes seguidos del cliente son una sola espera: solo el primero
            ->where(fn ($q) => $q->whereNull('x.prev_client')->orWhere('x.prev_client', '<>', 1))
            ->select('x.id', 'x.client_id', 'x.at', 'x.prev_client')
            ->selectSub($this->firstReply(), 'reply_at')
            ->selectRaw(self::ownerSql() . ' AS seller')
            ->orderBy('x.client_id')->orderBy('x.at')->orderBy('x.id')
            ->cursor();
    }

    /**
     * Una fila por persona que escribió en el período (sin filtros: muchas escriben antes de tener un pedido): su primer
     * mensaje del período y si era nueva (ningún pedido antes), si hoy tiene dueña del chat, si alguien le escribió a mano
     * después, si hizo un pedido (después de escribir, o del que escribió mientras seguía abierto) y si ese pedido está
     * entregado hoy. Los cambios y las devoluciones no son pedidos.
     *
     * @return LazyCollection<object{client_id, first_at, is_new, has_seller, replied, ordered, bought}>
     */
    public function persons(Period $period): LazyCollection
    {
        $range = $this->range($period);
        if ($range === null) {
            return LazyCollection::empty();
        }
        $firsts = DB::table('whatsapp_messages as m')
            ->where('m.is_from_client', true)->where('m.message_type', WhatsappMessage::TYPE_INCOMING)
            ->whereBetween('m.sent_at', $range)->whereNotNull('m.client_id')
            ->groupBy('m.client_id')
            ->selectRaw('m.client_id, MIN(m.sent_at) AS first_at');

        // Alguien le escribió a mano después de su primer mensaje (countsForBucket: lo que Meta rechazó también, como en las pestañas)
        $replied = self::written()->whereColumn('whatsapp_messages.client_id', 'x.client_id')
            ->where('whatsapp_messages.is_from_client', false)
            ->whereColumn('whatsapp_messages.sent_at', '>=', 'x.first_at')
            ->selectRaw('1');
        // La dueña del chat de hoy (whatsapp-y-n8n › regla 2): la puesta a mano, la de algún pedido o la de su ficha
        $owner = 'c.agent_id IS NOT NULL' . (ChatOwner::enabled() ? ' OR c.chat_agent_id IS NOT NULL' : '')
            . ' OR EXISTS (SELECT 1 FROM orders oa WHERE oa.client_id = x.client_id AND oa.agent_id IS NOT NULL)';
        $ordered = 'SELECT 1 FROM orders o WHERE o.client_id = x.client_id AND o.is_exchange = 0 AND o.is_return = 0'
            . ' AND (o.created_at >= x.first_at OR EXISTS (SELECT 1 FROM whatsapp_messages w WHERE w.order_id = o.id'
            . ' AND w.is_from_client = 1 AND w.sent_at BETWEEN ? AND ?))';

        return DB::query()->fromSub($firsts, 'x')->join('clients as c', 'c.id', '=', 'x.client_id')
            ->select('x.client_id', 'x.first_at')
            ->selectRaw('CASE WHEN EXISTS (SELECT 1 FROM orders ob WHERE ob.client_id = x.client_id AND ob.created_at < x.first_at) THEN 0 ELSE 1 END AS is_new')
            ->selectRaw("CASE WHEN ({$owner}) THEN 1 ELSE 0 END AS has_seller")
            ->selectRaw('CASE WHEN EXISTS (' . $replied->toSql() . ') THEN 1 ELSE 0 END AS replied', $replied->getBindings())
            ->selectRaw("CASE WHEN EXISTS ({$ordered}) THEN 1 ELSE 0 END AS ordered", $range)
            ->selectRaw("CASE WHEN EXISTS ({$ordered} AND o.status_id IN (SELECT s.id FROM statuses s WHERE s.description = ?)) THEN 1 ELSE 0 END AS bought",
                [...$range, OrderStatus::ENTREGADO])
            ->orderBy('x.client_id')
            ->cursor();
    }

    /**
     * Cada mensaje automático con plantilla del período (n8n y el sistema; el PDF suelto no tiene plantilla): si Meta lo
     * rechazó, si su pedido está entregado hoy, cuándo escribió después el cliente y cuándo le llegó el siguiente automático.
     * Con filtros, solo los de los pedidos de esa tienda, ciudad o producto. «Después» es por hora y, en el mismo segundo, por
     * el orden en que se guardaron (el id): el «Sí, me lo entregaron» y sus gracias automáticas suelen caer en el mismo segundo.
     *
     * @return LazyCollection<object{id, template, client_id, order_id, at, failed, delivered, next_in_at, next_in_id, next_auto_at, next_auto_id}>
     */
    public function templates(Period $period, Filters $filters): LazyCollection
    {
        $range = $this->range($period);
        if ($range === null) {
            return LazyCollection::empty();
        }
        $after = fn (string $alias) => fn ($q) => $q->whereColumn("{$alias}.sent_at", '>', 'm.sent_at')
            ->orWhere(fn ($q) => $q->whereColumn("{$alias}.sent_at", '=', 'm.sent_at')->whereColumn("{$alias}.id", '>', 'm.id'));
        $nextIn = fn () => DB::table('whatsapp_messages as i')->whereColumn('i.client_id', 'm.client_id')->where('i.is_from_client', true)
            ->where($after('i'));
        $nextAuto = fn () => DB::table('whatsapp_messages as a')->whereColumn('a.client_id', 'm.client_id')
            ->where('a.message_type', WhatsappMessage::TYPE_AUTOMATED)->whereNotNull('a.template_name')
            ->where(fn ($q) => $q->whereNull('a.status')->orWhere('a.status', '<>', 'failed'))
            ->where($after('a'));

        return $this->filtered(DB::table('whatsapp_messages as m'), $filters, 'm.order_id')
            ->leftJoin('orders as o', 'o.id', '=', 'm.order_id')
            ->leftJoin('statuses as s', 's.id', '=', 'o.status_id')
            ->where('m.message_type', WhatsappMessage::TYPE_AUTOMATED)->whereNotNull('m.template_name')
            ->whereBetween('m.sent_at', $range)
            ->select('m.id', 'm.template_name as template', 'm.client_id', 'm.order_id', 'm.sent_at as at')
            ->selectRaw("CASE WHEN m.status = 'failed' THEN 1 ELSE 0 END AS failed")
            ->selectRaw('CASE WHEN s.description = ? THEN 1 ELSE 0 END AS delivered', [OrderStatus::ENTREGADO])
            ->selectSub($nextIn()->selectRaw('MIN(i.sent_at)'), 'next_in_at')
            ->selectSub($nextIn()->orderBy('i.sent_at')->orderBy('i.id')->limit(1)->select('i.id'), 'next_in_id')
            ->selectSub($nextAuto()->selectRaw('MIN(a.sent_at)'), 'next_auto_at')
            ->selectSub($nextAuto()->orderBy('a.sent_at')->orderBy('a.id')->limit(1)->select('a.id'), 'next_auto_id')
            ->orderBy('m.sent_at')->orderBy('m.id')
            ->cursor();
    }

    /** Desde el 14/04/2026 (o el inicio del período) hasta su final; null si el período termina antes. */
    private function range(Period $period): ?array
    {
        $from = max($period->start->format('Y-m-d H:i:s'), WhatsappRules::SINCE);
        $to = $period->end->format('Y-m-d H:i:s');

        return $to < $from ? null : [$from, $to];
    }

    /**
     * Los filtros de tienda, ciudad y producto: solo los mensajes unidos a un pedido así (como TeamReader::orders). Los de
     * origen y forma de pago (hallazgo panel-y-reportes-11), cuando existan en Filters, se suman aquí y en la condición de
     * arriba: es el único lugar de este lector que aplica filtros (el cuadro de personas no los usa).
     */
    private function filtered(Builder $query, Filters $filters, string $orderColumn): Builder
    {
        if ($filters->shopId === null && $filters->cityId === null && $filters->productId === null) {
            return $query;
        }

        return $query->join('orders as fo', 'fo.id', '=', $orderColumn)
            ->join('order_financials as ff', 'ff.order_id', '=', $orderColumn)
            ->when($filters->shopId, fn ($q, $id) => $q->where('fo.shop_id', $id))
            ->when($filters->cityId, fn ($q, $id) => $q->where('ff.city_id', $id))
            ->when($filters->productId, fn ($q, $id) => $q->where('ff.product_id', $id));
    }

    /** Los mensajes que escribió una persona (el cliente o alguien nuestro a mano), en una subconsulta sobre la tabla sin alias. */
    private static function written(): EloquentBuilder
    {
        return WhatsappMessage::query()->countsForBucket(WhatsappRules::SINCE);
    }

    /** Lo que Meta rechazó no le llegó al cliente: no es respuesta ni corta una espera. */
    private static function delivered(EloquentBuilder $query): EloquentBuilder
    {
        return $query->where(fn ($q) => $q->whereNull('whatsapp_messages.status')->orWhere('whatsapp_messages.status', '<>', 'failed'));
    }

    /** ¿Era del cliente (1) o nuestro (0) lo anterior que cuenta? null si no hay nada antes. */
    private function previous(): EloquentBuilder
    {
        return self::delivered(self::written())
            ->whereColumn('whatsapp_messages.client_id', 'm.client_id')
            ->where(fn ($q) => $q->whereColumn('whatsapp_messages.sent_at', '<', 'm.sent_at')
                ->orWhere(fn ($q) => $q->whereColumn('whatsapp_messages.sent_at', '=', 'm.sent_at')->whereColumn('whatsapp_messages.id', '<', 'm.id')))
            ->orderByDesc('whatsapp_messages.sent_at')->orderByDesc('whatsapp_messages.id')
            ->limit(1)
            ->select('whatsapp_messages.is_from_client');
    }

    /** Cuándo le escribió a mano alguien nuestro por primera vez después de ese mensaje (sin lo que Meta rechazó). */
    private function firstReply(): EloquentBuilder
    {
        return self::delivered(self::written())
            ->whereColumn('whatsapp_messages.client_id', 'x.client_id')
            ->where('whatsapp_messages.is_from_client', false)
            ->where(fn ($q) => $q->whereColumn('whatsapp_messages.sent_at', '>', 'x.at')
                ->orWhere(fn ($q) => $q->whereColumn('whatsapp_messages.sent_at', '=', 'x.at')->whereColumn('whatsapp_messages.id', '>', 'x.id')))
            ->selectRaw('MIN(whatsapp_messages.sent_at)');
    }

    /**
     * La dueña del chat cuando el cliente escribió (x.at), la regla de WhatsApp\ChatOwner con la historia que se guarda:
     * 1. el último traspaso de antes (whatsapp_chat_handoffs: «Reasignar Agente», el reparto, el reemplazo de una desactivada),
     *    si después ningún pedido suyo recibió vendedora (eso le devuelve el chat al pedido: OrderObserver);
     * 2. la vendedora que tenía en ese momento su último pedido con vendedora (el historial de estados; un pedido nuevo de la
     *    noche, todavía sin vendedora, no le quita el chat a la del pedido anterior);
     * 3. los pedidos de antes del historial (12/02/2026), por su vendedora de hoy;
     * 4. la de su ficha de hoy (un lead que nunca tuvo un pedido con vendedora).
     */
    private static function ownerSql(): string
    {
        $steps = [];
        if (ChatOwner::logsHandoffs()) {
            $steps[] = '(SELECT hh.to_agent_id FROM whatsapp_chat_handoffs hh WHERE hh.client_id = x.client_id AND hh.created_at <= x.at'
                . ' AND NOT EXISTS (SELECT 1 FROM order_tracking_comprehensive_logs l4 JOIN orders o4 ON o4.id = l4.order_id'
                . ' WHERE o4.client_id = x.client_id AND l4.seller_id IS NOT NULL'
                . ' AND (l4.previous_seller_id IS NULL OR l4.previous_seller_id <> l4.seller_id)'
                . ' AND l4.created_at > hh.created_at AND l4.created_at <= x.at)'
                . ' ORDER BY hh.created_at DESC, hh.id DESC LIMIT 1)';
        }
        $steps[] = '(SELECT l.seller_id FROM order_tracking_comprehensive_logs l JOIN orders o2 ON o2.id = l.order_id'
            . ' WHERE o2.client_id = x.client_id AND l.created_at <= x.at AND l.seller_id IS NOT NULL'
            . ' ORDER BY o2.id DESC, l.created_at DESC, l.id DESC LIMIT 1)';
        $steps[] = '(SELECT o3.agent_id FROM orders o3 WHERE o3.client_id = x.client_id AND o3.agent_id IS NOT NULL AND o3.created_at <= x.at'
            . ' AND NOT EXISTS (SELECT 1 FROM order_tracking_comprehensive_logs l3 WHERE l3.order_id = o3.id) ORDER BY o3.id DESC LIMIT 1)';
        $steps[] = 'x.client_seller';

        return 'COALESCE(' . implode(', ', $steps) . ')';
    }
}
