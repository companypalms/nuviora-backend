<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * CLIENTE (S4): el cliente tocó «Todavía lo quiero» en la pregunta «¿Te lo entregaron?» de un pedido que se canceló. Le llega a
 * la vendedora del pedido para que le escriba. La manda Clients\DeliveryQuestion.
 */
class ClientStillWantsNotification extends Notification
{
    use Queueable;

    public function __construct(private int $orderId, private string $message)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'El cliente todavía lo quiere',
            'message' => $this->message,
            'type' => 'info',
            'order_id' => $this->orderId,
            'action_url' => '/orders',
        ];
    }
}
