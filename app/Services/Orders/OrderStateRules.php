<?php

namespace App\Services\Orders;

use App\Constants\OrderStatus;
use App\Models\Order;
use App\Models\Status;

/**
 * .222 (pedidos-1, dueño 14/12/2026: "Por el momento solo arreglemos esas graves y medianas…"): la marca «Día anterior»
 * (reset_count) es de los pedidos que llegaron al cierre de la jornada sin resolverse y nunca se confirmaron. Un pedido se
 * confirmó cuando tiene received_at: lo pone el paso a "Asignar a agencia" o a "En ruta", y nadie lo borra.
 * - El cierre cancela solo los que tienen la marca y nunca se confirmaron (closingCancels). Antes también cancelaba los
 *   que ya habían ido a la agencia y volvían sin resolverse (de una novedad a "Programado para mas tarde", por ejemplo).
 * - La marca se borra al confirmarse (clearClosingMark, en OrderStateObserver: cualquier camino que guarde con Eloquent).
 *   Los cambios en bloque con el query builder, como el cierre, no pasan por ahí.
 * .286 (dueño, 23/12/2026, «Sí, apruebo la ficha»): el que ya pagó por adelantado (prepaid_at, «✅ Ya pagó») se trata igual que
 * uno confirmado (closingKeeps): antes el segundo cierre lo cancelaba con el dinero del cliente, sin avisarle a nadie. Vale
 * también si su comprobante tiene un problema: ese lo decide una persona. No se le pone received_at: es el reloj de la agencia.
 * .222 (pedidos-6): un pedido en "Nuevo" con vendedora no lo ve nadie: ella no tiene esa columna y el reparto lo salta
 * porque ya tiene vendedora.
 * - El "Nuevo" que recibe vendedora pasa a "Asignado a vendedor" (sellerLeavesNew, en OrderStateObserver): a mano, en
 *   bloque, con "Pasar a otra vendedora" de la líder o con "Reasignar Agente" del chat.
 * - Pasar a "Nuevo" desde el menú un pedido con vendedora no cambia (dueño, 14/12/2026): los que queden le salen al dueño
 *   en "Tu día" (hiddenNew, el recordatorio nuevo_con_vendedora).
 */
final class OrderStateRules
{
    /**
     * El cierre de la jornada nunca lo cancela: ya se confirmó una vez, o ya pagó por adelantado (.286). Sirve con un Order o
     * una fila, que tiene que traer received_at y prepaid_at. 28/12/2026: tampoco una encomienda con los pagos anotados completos a la
     * que solo le falta el comprobante (con el Order, que trae courier_shipment y current_total_price).
     */
    public static function closingKeeps(object $order): bool
    {
        return !empty($order->received_at) || !empty($order->prepaid_at)
            || ($order instanceof Order && DeliveryCase::courierPaymentsCover($order));
    }

    /** El cierre de la jornada lo cancela: ya llegó así a otro cierre, nunca se confirmó y no ha pagado (closingKeeps). */
    public static function closingCancels(object $order): bool
    {
        return (int) ($order->reset_count ?? 0) > 0 && !self::closingKeeps($order);
    }

    /** Ya se confirmó o ya pagó: la marca «Día anterior» se borra (no guarda). */
    public static function clearClosingMark(Order $order): void
    {
        if ((int) $order->reset_count > 0 && self::closingKeeps($order)) {
            $order->reset_count = 0;
        }
    }

    /**
     * Un "Nuevo" que recibe vendedora pasa a "Asignado a vendedor", para que ella lo vea (no guarda). Solo mira los estados
     * cuando cambió la vendedora; lo que la suelta (agent_id null) se queda en "Nuevo" para el reparto.
     */
    public static function sellerLeavesNew(Order $order): void
    {
        if (!$order->isDirty('agent_id') || !$order->agent_id) {
            return;
        }
        $ids = self::newAndAssigned();
        if ($ids['nuevo'] && $ids['asignado'] && (int) $order->status_id === (int) $ids['nuevo']) {
            $order->status_id = $ids['asignado'];
        }
    }

    /**
     * Para "Tu día": los pedidos en "Nuevo" con vendedora, de todas las tiendas, del más viejo al más nuevo (hasta 50).
     *
     * @return list<array{id: int, name: string, seller: string, since: string}>
     */
    public static function hiddenNew(): array
    {
        $nuevo = self::newAndAssigned()['nuevo'];
        if (!$nuevo) {
            return [];
        }

        return Order::where('status_id', $nuevo)->whereNotNull('agent_id')->with('agent:id,names')
            ->orderBy('updated_at')->orderBy('id')->limit(50)->get(['id', 'name', 'agent_id', 'updated_at'])
            ->map(fn (Order $o) => [
                'id' => (int) $o->id,
                'name' => (string) $o->name,
                'seller' => (string) ($o->agent?->names ?? ''),
                'since' => $o->updated_at?->format('d/m') ?? '',
            ])->values()->all();
    }

    /** Para "Tu día": cuántos pedidos hay en "Nuevo" con vendedora, todos (la lista de hiddenNew llega hasta 50). */
    public static function hiddenNewCount(): int
    {
        $nuevo = self::newAndAssigned()['nuevo'];

        return $nuevo ? Order::where('status_id', $nuevo)->whereNotNull('agent_id')->count() : 0;
    }

    public static function newStatusId(): ?int
    {
        return self::newAndAssigned()['nuevo'];
    }

    /**
     * Los ids de "Nuevo" y "Asignado a vendedor", una vez (once: las pruebas lo vacían entre caso y caso, y cada archivo
     * de prueba siembra los estados con sus propios ids).
     *
     * @return array{nuevo: ?int, asignado: ?int}
     */
    private static function newAndAssigned(): array
    {
        return once(fn () => [
            'nuevo' => Status::where('description', OrderStatus::NUEVO)->value('id'),
            'asignado' => Status::where('description', OrderStatus::ASIGNADO_VENDEDOR)->value('id'),
        ]);
    }
}
