<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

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
        $orderArray = $this->order->toArray();
        // Revisión del arreglo de la .232 (.237; hallazgo 5): «Lo lleva» de la tarjeta con el nombre de hoy de su motorizado, como en
        // las listas (si no, el tablero volvía a decir el nombre con que salió al llegar este aviso)
        try {
            $orderArray = (new \App\Services\Agencies\RiderOwners())->addLabel($this->order, $orderArray);
        } catch (\Throwable $e) {
            report($e); // sin el nombre de hoy, la tarjeta dice el nombre con que salió (como antes): el aviso sale igual
        }

        $orderArray['stock_elsewhere'] = ($this->order->status?->description === \App\Constants\OrderStatus::SIN_STOCK)
            ? $this->order->getStockAvailabilityElsewhere()
            : [];

        return ['order' => $orderArray];
    }

    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<int, \Illuminate\Broadcasting\Channel>
     */
    public function broadcastOn(): array
    {
        $channels = [new PrivateChannel('orders')];

        if ($this->order->agency_id) {
            $channels[] = new PrivateChannel('orders.agency.' . $this->order->agency_id);
        }
        if ($this->order->agent_id) {
            $channels[] = new PrivateChannel('orders.agent.' . $this->order->agent_id);
            // cadenas-4: también el canal del grupo de la vendedora, que escucha su líder. Se busca al transmitir (con la
            // vendedora de ese momento) y no en el constructor: así Event::fake de otras pruebas no lo ejecuta
            if ($groupId = \App\Services\SalesGroups\GroupChannel::groupOf((int) $this->order->agent_id)) {
                $channels[] = new PrivateChannel(\App\Services\SalesGroups\GroupChannel::PREFIX . $groupId);
            }
        }
        if ($this->order->deliverer_id) {
            $channels[] = new PrivateChannel('orders.deliverer.' . $this->order->deliverer_id);
        }

        return $channels;
    }
}
