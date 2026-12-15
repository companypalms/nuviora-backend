<?php

namespace App\Services\Attention;

use App\Constants\OrderStatus;
use App\Models\AttentionManualRun;
use App\Models\WhatsappMessage;
use App\Services\Orders\DeliveryCase;
use App\Support\SchemaCheck;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * El «Manual de atención» (proyecto 4, etapa A): qué conversaciones lee la IA. Solo lee.
 *
 * - Pedidos de los últimos 60 días (nunca antes del 14/04/2026, cuando el sistema empezó a separar lo que escribe una
 *   persona de lo automático) que terminaron en «Entregado» o «Cancelado», con vendedora y cliente.
 * - De cada cliente, una sola conversación: la de su pedido más nuevo que sirva. Sirve si en esa conversación (ConversationText::
 *   window) el cliente escribió algo y una persona le contestó (`outgoing_agent_message`).
 * - Hasta 20 entregadas y 10 canceladas; como mucho 4 por vendedora y 8 por producto, para que el manual no sea el de una
 *   sola vendedora o un solo producto. Las más nuevas primero.
 * - La mayor parte, de «a domicilio, paga al recibir», que es donde las vendedoras confirman: las encomiendas y las que ya
 *   pagaron (las atiende otro flujo, `secciones/whatsapp-y-n8n` › regla 20) son como mucho 5 de las 30, y cada conversación
 *   dice su caso.
 * - Nunca un cliente que ya leyó otra lectura (las que no fallaron y no fueron de ejemplo), ni los de prueba («Prueba n8n…»,
 *   los pedidos «#P…» de la copia local).
 */
final class ConversationSample
{
    public const DELIVERED = 20;
    public const CANCELLED = 10;
    public const PER_SELLER = 4;
    public const PER_PRODUCT = 8;
    /** Como mucho tantas por encomienda o ya pagadas (la ficha: «la muestra los separa, y la mayor parte sale de a domicilio»). */
    public const OTHER_CASES = 5;
    public const DAYS = 60;
    /** Desde este día el sistema guarda qué escribió una persona (`outgoing_agent_message`); antes, todo era «de la vendedora». */
    public const SINCE = '2026-04-14';
    /** Cuántos pedidos mira como mucho para encontrar las 30 (los más nuevos). */
    private const SCAN = 3000;

    /**
     * @param  list<int>  $exclude  clientes que no se leen
     * @return list<array{client_id: int, order_id: int, outcome: string, product_id: ?int, seller_id: int, case: string}>
     */
    public function pick(array $exclude = []): array
    {
        $statuses = DB::table('statuses')->whereIn('description', [OrderStatus::ENTREGADO, OrderStatus::CANCELADO])->pluck('description', 'id');
        if ($statuses->isEmpty()) {
            return [];
        }
        $since = now()->subDays(self::DAYS);
        $floor = Carbon::parse(self::SINCE, config('app.timezone'));
        if ($since->lt($floor)) {
            $since = $floor;
        }
        $orders = DB::table('orders')->whereIn('status_id', $statuses->keys()->all())->whereNotNull('agent_id')->whereNotNull('client_id')
            ->where('created_at', '>=', $since)
            ->when($exclude !== [], fn ($q) => $q->whereNotIn('client_id', $exclude))
            ->where(fn ($q) => $q->whereNull('name')->orWhere('name', 'not like', '#P%'))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::SCAN)
            ->get(array_merge(['id', 'client_id', 'agent_id', 'status_id', 'created_at', 'updated_at'],
                array_values(array_filter(['courier_shipment', 'prepaid_at'], fn (string $column) => SchemaCheck::hasColumn('orders', $column)))));
        if ($orders->isEmpty()) {
            return [];
        }
        $testClients = DB::table('clients')->whereIn('id', $orders->pluck('client_id')->unique()->all())
            ->where(fn ($q) => $q->where('first_name', 'like', 'Prueba%')->orWhere('last_name', 'like', 'Prueba%'))->pluck('id')->flip();
        $products = DB::table('order_products')->whereIn('order_id', $orders->pluck('id')->all())->orderBy('id')->get(['order_id', 'product_id'])
            ->groupBy('order_id')->map(fn ($rows) => (int) $rows->first()->product_id);
        // una sola consulta para descartar de entrada a quien ninguna persona le escribió en esos días (en el sistema real son
        // miles de pedidos); a los demás se les mira su conversación uno por uno (answered)
        $replied = DB::table('whatsapp_messages')->where('message_type', WhatsappMessage::TYPE_AGENT)
            ->where('created_at', '>=', $since->copy()->subMinutes(ConversationText::BEFORE_MINUTES))
            ->get(['client_id', 'order_id']);
        $repliedClients = $replied->pluck('client_id')->filter()->flip();
        $repliedOrders = $replied->pluck('order_id')->filter()->flip();

        $caps = ['delivered' => self::DELIVERED, 'cancelled' => self::CANCELLED];
        $count = ['delivered' => 0, 'cancelled' => 0];
        $perSeller = [];
        $perProduct = [];
        $others = 0;
        $taken = [];
        $out = [];
        foreach ($orders as $o) {
            if ($count['delivered'] >= $caps['delivered'] && $count['cancelled'] >= $caps['cancelled']) {
                break;
            }
            $outcome = $statuses[$o->status_id] === OrderStatus::ENTREGADO ? 'delivered' : 'cancelled';
            $product = $products[$o->id] ?? null;
            $case = self::caseOf($o);
            if (isset($taken[$o->client_id]) || isset($testClients[$o->client_id]) || $count[$outcome] >= $caps[$outcome]
                || ($case !== DeliveryCase::HOME_COD && $others >= self::OTHER_CASES)
                || ($perSeller[$o->agent_id] ?? 0) >= self::PER_SELLER || ($product && ($perProduct[$product] ?? 0) >= self::PER_PRODUCT)
                || (!isset($repliedClients[$o->client_id]) && !isset($repliedOrders[$o->id])) || !$this->answered($o)) {
                continue;
            }
            $taken[$o->client_id] = true;
            $count[$outcome]++;
            $perSeller[$o->agent_id] = ($perSeller[$o->agent_id] ?? 0) + 1;
            $others += $case !== DeliveryCase::HOME_COD ? 1 : 0;
            if ($product) {
                $perProduct[$product] = ($perProduct[$product] ?? 0) + 1;
            }
            $out[] = ['client_id' => (int) $o->client_id, 'order_id' => (int) $o->id, 'outcome' => $outcome, 'product_id' => $product, 'seller_id' => (int) $o->agent_id,
                'case' => $case];
        }

        return $out;
    }

    /** El caso del pedido (DeliveryCase): a domicilio o por encomienda, y si ya pagó. */
    public static function caseOf(object $order): string
    {
        return DeliveryCase::of((bool) ($order->courier_shipment ?? false), ($order->prepaid_at ?? null) !== null);
    }

    /**
     * Los clientes que ya leyó una lectura que cuenta: las de verdad que terminaron o siguen leyendo. Las de ejemplo (la PC
     * de pruebas) y las que fallaron no cuentan: esas conversaciones se pueden volver a leer.
     *
     * @return list<int>
     */
    public static function alreadyRead(): array
    {
        return AttentionManualRun::where('example', false)->where('status', '!=', AttentionManualRun::FAILED)->pluck('client_ids')
            ->flatten()->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** En la conversación de ese pedido, el cliente escribió y una persona le contestó. */
    private function answered(object $order): bool
    {
        [$from, $to] = ConversationText::window($order);
        $base = fn () => DB::table('whatsapp_messages')->whereBetween('created_at', [$from, $to])
            ->where(fn ($q) => $q->where('client_id', $order->client_id)->orWhere('order_id', $order->id));

        return $base()->where('message_type', WhatsappMessage::TYPE_AGENT)->exists() && $base()->where('is_from_client', true)->exists();
    }
}
