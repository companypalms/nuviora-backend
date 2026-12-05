<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * .202: el aviso a la agencia de lo que tiene por devolver (al cierre, y cada hora lo que venció). Lo manda
 * Inventory\CustodyCases::tick.
 */
class CustodyReminderNotification extends Notification
{
    use Queueable;

    public function __construct(private string $title, private string $message)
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
            'action_url' => '/orders',
            'sound' => 'waiting_sound',
        ];
    }
}
