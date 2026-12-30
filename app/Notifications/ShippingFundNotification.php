<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/** La campanita del fondo de envíos (queda poco, una carga nueva, «No me llegó») y de una guía de cobro a destino. */
class ShippingFundNotification extends Notification
{
    use Queueable;

    public function __construct(private string $title, private string $message, private string $url, private string $type = 'info')
    {
    }

    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    public function toArray(object $notifiable): array
    {
        return ['title' => $this->title, 'message' => $this->message, 'type' => $this->type, 'action_url' => $this->url];
    }
}
