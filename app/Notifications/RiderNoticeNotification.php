<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * S6 y S7: la campanita de los motorizados. Al dueño: un motorizado dudoso, una agencia que pide permiso para que un
 * motorizado frenado salga hoy y una pieza que dejó de frenar porque espera su decisión. A la agencia: el dueño dejó salir hoy
 * a su motorizado. Lo mandan App\Services\Agencies\AgencyRiderList y RiderBrakes.
 */
class RiderNoticeNotification extends Notification
{
    use Queueable;

    public function __construct(private string $title, private string $message, private string $url = '/piezas-en-la-calle')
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
