<?php

namespace App\Notifications;

use App\Models\AgencyWeeklyClosure;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/** La campanita del Admin: la agencia subió su cierre y el sistema no lo pudo leer por una falla nuestra (dueño, 31/12/2026). */
class ClosureUnreadNotification extends Notification
{
    use Queueable;

    public function __construct(private AgencyWeeklyClosure $closure)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'Un cierre se quedó sin leer',
            'message' => "{$this->closure->agency?->names} subió su cierre (semana {$this->closure->weekLabel()}), pero el sistema no lo pudo leer. La agencia ya cumplió. Ábrelo y toca «Volver a procesar».",
            'type' => 'warning',
            'url' => "/admin/cierres-agencias/{$this->closure->id}", // a dónde lleva al tocarlo (BroadcastMonitor)
            'action_url' => "/admin/cierres-agencias/{$this->closure->id}",
        ];
    }
}
