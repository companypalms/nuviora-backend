<?php

namespace App\Jobs;

use App\Models\StorefrontOrder;
use App\Services\Storefront\MetaCapi;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * `.164`: manda a Meta la compra de un pedido del formulario de la tienda (API de conversiones), después de responderle al
 * cliente. `.168`: también el "pedido hecho" (AddPaymentInfo), y el Purchase al entregar con su hora ($time).
 *
 * `.223`: también al pedir va por la cola (antes, afterResponse corría en sync: un solo intento). Cada intento vuelve a armar
 * el mismo evento (el mismo event_id, la misma hora y el mismo pedido), así que aunque le llegue dos veces, Meta cuenta uno.
 */
class SendStorefrontEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public function __construct(public int $storefrontOrderId, public string $event = MetaCapi::PURCHASE, public ?int $time = null)
    {
    }

    public function handle(MetaCapi $capi): void
    {
        $front = StorefrontOrder::find($this->storefrontOrderId);
        if ($front && $capi->send($front, $this->event, $this->time) === 'failed' && $this->attempts() < $this->tries) {
            $this->release($this->backoff[$this->attempts() - 1] ?? 120);
        }
    }
}
