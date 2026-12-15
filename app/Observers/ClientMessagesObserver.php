<?php

namespace App\Observers;

use App\Constants\OrderStatus;
use App\Models\Order;
use App\Models\Status;
use App\Services\Clients\DeliveryQuestion;
use App\Services\Clients\PayNotices;
use Illuminate\Support\Facades\Log;

/**
 * CLIENTE (S4 y S9): lo que el sistema le escribe al cliente por un cambio de estado, venga de donde venga (el Kanban, la
 * aprobación de un rechazo, el asistente…):
 * - «Cancelado» o «Rechazado» de un pedido que salió con el motorizado: se programa «¿Te lo entregaron?» (DeliveryQuestion).
 * - «En ruta» de un pedido que paga por pago móvil: el aviso «Antes de recibir» (PayNotices).
 * Si algo falla, el cambio del pedido se mantiene: queda en el log y no se manda nada.
 */
class ClientMessagesObserver
{
    public function updated(Order $order): void
    {
        if (!$order->wasChanged('status_id')) {
            return;
        }
        try {
            $to = Status::whereKey($order->status_id)->value('description');
            if (in_array($to, [OrderStatus::CANCELADO, OrderStatus::RECHAZADO], true)) {
                app(DeliveryQuestion::class)->onStatusChange($order, $to);
            } elseif ($to === OrderStatus::EN_RUTA) {
                app(PayNotices::class)->onStatusChange($order, $to);
            }
        } catch (\Throwable $e) {
            Log::warning('CLIENT_MESSAGES_ERROR: ' . $e->getMessage(), ['order_id' => $order->id]);
        }
    }
}
