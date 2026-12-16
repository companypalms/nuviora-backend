<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * El chat en las landings, paso 3 (revisión): el cliente de un pedido abierto dejó una duda en el chat de la página que el chat
 * no supo responder. El sistema no le manda la plantilla (ya tiene vendedora): le llega a la vendedora del pedido, con la duda
 * en el «Historial» del pedido, para que le escriba. Al tocarlo se abre el pedido. La manda StoreChat\StoreChatWhatsapp.
 */
class StoreChatQuestionNotification extends Notification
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
            'title' => 'Una duda de tu cliente',
            'message' => $this->message,
            'type' => 'info',
            'order_id' => $this->orderId,
            'order_name' => $this->orderName,
            'action_url' => '/orders',
        ];
    }
}
