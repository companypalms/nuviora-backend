<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;

/**
 * `.89`: un aviso de Meta Ads y los editores en la campanita (en el momento y guardado): al dueño, "ya llegó a la banca:
 * lánzalo hoy en…" (meta_ready); al editor líder, "este batch está atrasado y se necesita" (editor_late).
 * tienda-11 (dueño, 14/12/2026): también, a los Admin activos, la landing que no abre (store_down) y el dominio por vencer
 * (store_domain); que el filtro contra robots no deja revisar las landings (store_blind, 23/12/2026); y (nunca «Agotado», dueño, 22/12/2026) la campaña del Resto de Venezuela que hay que apagar
 * (courier_campaign). El tipo llega al panel en el aviso en vivo (broadcastType), así cada uno sale con su color.
 */
class MetaWorkNotification extends Notification
{
    public function __construct(private string $type, private string $message, private string $url)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database', 'broadcast'];
    }

    public function toDatabase(object $notifiable): array
    {
        return ['type' => $this->type, 'message' => $this->message, 'url' => $this->url];
    }

    public function toBroadcast(object $notifiable): BroadcastMessage
    {
        return new BroadcastMessage(['type' => $this->type, 'message' => $this->message, 'url' => $this->url, 'sound' => 'notification_sound']);
    }

    /**
     * tienda-11 (revisión del plan): sin esto, Laravel le pone al aviso en vivo el nombre de la clase como 'type'
     * (BroadcastNotificationCreated::broadcastWith) y la campanita nunca encuentra su color. Lo guardado en la base no cambia.
     */
    public function broadcastType(): string
    {
        return $this->type;
    }
}
