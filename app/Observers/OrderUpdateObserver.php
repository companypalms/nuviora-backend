<?php

namespace App\Observers;

use App\Models\OrderUpdate;
use App\Models\OrderActivityLog;

class OrderUpdateObserver
{
    public function created(OrderUpdate $orderUpdate): void
    {
        // Don't log if it's an automated status update note (optional, but keep it for now)
        // Las 100 primeras letras (no bytes): cortar por bytes puede partir una tilde, una «» o un emoji a la mitad, y MySQL
        // (modo estricto) no guarda ese texto roto (el chat en las landings, paso 3: la nota automática de la duda del cliente).
        OrderActivityLog::create([
            'order_id' => $orderUpdate->order_id,
            'user_id' => auth()->id(),
            'action' => 'note_added',
            'description' => "Añadió una nota/actualización: " . mb_substr((string) $orderUpdate->message, 0, 100) . (mb_strlen((string) $orderUpdate->message) > 100 ? '...' : ''),
            'properties' => $orderUpdate->toArray()
        ]);
    }
}
