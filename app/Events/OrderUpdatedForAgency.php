<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * .266 (dueño, 17/12/2026: «las agencias no deben poder ver ningún dato de otra agencia con la que nosotros trabajemos»): el
 * aviso en vivo de un pedido para la agencia (orders.agency.*) y el repartidor (orders.deliverer.*). Es el mismo pedido que
 * OrderUpdated, sin dónde más hay stock (stock_elsewhere vacío) y sin la ficha de la vendedora (agent en null, .265): antes les
 * llegaba OrderUpdated, con el nombre, el número y la ciudad de otra agencia cuando el pedido estaba en «Sin Stock».
 *
 * Sale con el MISMO nombre que OrderUpdated (broadcastAs), porque es el que escucha el panel: BroadcastMonitor
 * ('.App\\Events\\OrderUpdated') y LiteBroadcastMonitor ('OrderUpdated', con el prefijo App\Events de Echo). Lo manda un solo
 * lugar (relay, desde EventServiceProvider): cada vez que sale OrderUpdated.
 */
class OrderUpdatedForAgency implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public $order;

    public function __construct($order)
    {
        // Lo mismo que carga OrderUpdated, sin la vendedora (su ficha no viaja)
        $this->order = $order->loadMissing(['status', 'client', 'agency', 'deliverer', 'shop', 'products']);
    }

    /** Cada vez que sale OrderUpdated de un pedido con agencia o con repartidor, sale este a sus canales. */
    public static function relay(OrderUpdated $event): void
    {
        $order = $event->order;
        if (!$order || (!$order->agency_id && !$order->deliverer_id)) {
            return;
        }
        try {
            // una copia sin la vendedora: lo demás ya viene cargado (el pedido de OrderUpdated no cambia)
            $copy = clone $order;
            $copy->unsetRelation('agent');
            event(new self($copy));
        } catch (\Throwable $e) {
            report($e); // si este falla, el aviso de supervisión y de la vendedora sale igual
        }
    }

    /** El mismo nombre que OrderUpdated: el panel de la agencia y el del repartidor escuchan ese. */
    public function broadcastAs(): string
    {
        return OrderUpdated::class;
    }

    public function broadcastWith(): array
    {
        return ['order' => OrderUpdated::payload($this->order, true)];
    }

    /** @return array<int, \Illuminate\Broadcasting\Channel> */
    public function broadcastOn(): array
    {
        $channels = [];
        if ($this->order->agency_id) {
            $channels[] = new PrivateChannel('orders.agency.' . $this->order->agency_id);
        }
        if ($this->order->deliverer_id) {
            $channels[] = new PrivateChannel('orders.deliverer.' . $this->order->deliverer_id);
        }

        return $channels;
    }
}
