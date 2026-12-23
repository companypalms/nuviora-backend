<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * El aviso en vivo de un pedido que cambió: sale a supervisión (orders), a su vendedora (orders.agent.*) y a la líder de su
 * grupo (orders.group.*). .266 (dueño, 17/12/2026: «las agencias no deben poder ver ningún dato de otra agencia con la que
 * nosotros trabajemos»): la agencia (orders.agency.*) y el repartidor (orders.deliverer.*) ya no lo reciben: les llega su propio
 * aviso, OrderUpdatedForAgency, sin dónde más hay stock ni la ficha de la vendedora. Lo manda un solo lugar
 * (EventServiceProvider: cada vez que sale este, sale el otro), así no hay que tocar cada `event(new OrderUpdated(...))`.
 */
class OrderUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $order;

    /**
     * Create a new event instance.
     */
    public function __construct($order)
    {
        // 🔄 Asegurarnos de tener las relaciones cargadas para el frontend
        // 'products' se carga para poder calcular stock_elsewhere en broadcastWith().
        $this->order = $order->load(['status', 'client', 'agent', 'agency', 'deliverer', 'shop', 'products']);
    }

    /**
     * Payload enviado al frontend. Incluimos stock_elsewhere cuando la orden
     * está en "Sin Stock" para que el Kanban/Dialog muestre dónde sí hay stock.
     */
    public function broadcastWith(): array
    {
        return ['order' => self::payload($this->order)];
    }

    /**
     * El pedido como lo lleva el aviso. .266: con $field (la agencia y el repartidor: OrderUpdatedForAgency), sin dónde más hay
     * stock (stock_elsewhere va vacío: no se calcula), sin la ficha de la vendedora (agent en null, como en lo que piden: .265) y
     * sin cuántos mensajes del cliente hay sin leer (como en lo que piden: Order::getWhatsappUnreadCountAttribute).
     */
    public static function payload($order, bool $field = false): array
    {
        $orderArray = $order->toArray();
        // Revisión del arreglo de la .232 (.237; hallazgo 5): «Lo lleva» de la tarjeta con el nombre de hoy de su motorizado, como en
        // las listas (si no, el tablero volvía a decir el nombre con que salió al llegar este aviso)
        try {
            $orderArray = (new \App\Services\Agencies\RiderOwners())->addLabel($order, $orderArray);
        } catch (\Throwable $e) {
            report($e); // sin el nombre de hoy, la tarjeta dice el nombre con que salió (como antes): el aviso sale igual
        }

        if ($field) {
            $orderArray['agent'] = null;
            $orderArray = \App\Services\Payments\UndeliveredRefunds::hideFromField($order, $orderArray);
            $orderArray['stock_elsewhere'] = [];
            $orderArray['whatsapp_unread_count'] = 0;

            return $orderArray;
        }

        $orderArray['stock_elsewhere'] = ($order->status?->description === \App\Constants\OrderStatus::SIN_STOCK)
            ? $order->getStockAvailabilityElsewhere()
            : [];

        return $orderArray;
    }

    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<int, \Illuminate\Broadcasting\Channel>
     */
    public function broadcastOn(): array
    {
        $channels = [new PrivateChannel('orders')];

        // .266: la agencia y el repartidor reciben OrderUpdatedForAgency (sin dónde más hay stock ni la ficha de la vendedora)
        if ($this->order->agent_id) {
            $channels[] = new PrivateChannel('orders.agent.' . $this->order->agent_id);
            // cadenas-4: también el canal del grupo de la vendedora, que escucha su líder. Se busca al transmitir (con la
            // vendedora de ese momento) y no en el constructor: así Event::fake de otras pruebas no lo ejecuta
            if ($groupId = \App\Services\SalesGroups\GroupChannel::groupOf((int) $this->order->agent_id)) {
                $channels[] = new PrivateChannel(\App\Services\SalesGroups\GroupChannel::PREFIX . $groupId);
            }
        }

        return $channels;
    }
}
