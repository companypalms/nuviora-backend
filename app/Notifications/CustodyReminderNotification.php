<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * .202: el aviso a la agencia de lo que tiene por devolver (al cierre, y cada hora lo que venció). Lo manda
 * Inventory\CustodyCases::tick. P1S2 (S2): también la campanita del dueño («Se perdió en la calle», «La tiene el cliente» y
 * «Llegó dañada»), con su enlace a «Piezas en la calle» ($url).
 */
class CustodyReminderNotification extends Notification
{
    use Queueable;

    public function __construct(private string $title, private string $message, private string $url = '/orders')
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
            'type' => 'warning',
            'action_url' => $this->url,
            'sound' => 'waiting_sound',
        ];
    }
}
