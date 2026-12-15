<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * CLIENTE (S4): la alarma «el cliente dice que sí lo recibió» (tocó «Sí, me lo entregaron» en la pregunta). Le llega al dueño
 * (va a «Piezas en la calle») y a la líder de vendedoras (va a su Kanban). La manda Clients\DeliveryQuestion.
 */
class DeliveryAlarmNotification extends Notification
{
    use Queueable;

    public function __construct(private string $title, private string $message, private string $actionUrl)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->title,
            'message' => $this->message,
            'type' => 'error',
            'action_url' => $this->actionUrl,
            'sound' => 'waiting_sound',
        ];
    }
}
