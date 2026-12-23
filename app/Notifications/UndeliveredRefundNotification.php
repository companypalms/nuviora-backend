<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Dueño, 23/12/2026 (devolver lo pagado, decisión 5: «La vendedora»): ya se le devolvió dinero al cliente de un pedido que no se
 * entregó, y falta avisarle. Le llega a la vendedora del pedido; si no tiene una activa, a los Admin. La manda OrderRefundController.
 */
class UndeliveredRefundNotification extends Notification
{
    use Queueable;

    public function __construct(private int $orderId, private string $orderName, private string $message)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'Dinero devuelto: avísale al cliente',
            'message' => $this->message,
            'type' => 'info',
            'order_id' => $this->orderId,
            'order_name' => $this->orderName,
            'action_url' => '/orders',
        ];
    }
}
