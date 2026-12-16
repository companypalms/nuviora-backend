<?php

namespace App\Console\Commands;

use App\Services\StoreChat\StoreChatWhatsapp;
use Illuminate\Console\Command;

/**
 * El chat en las landings, paso 3 (dueño 15/12/2026, pregunta 2, la A): cada minuto, a cada cliente del chat que dejó su
 * WhatsApp y espera, la plantilla duda_del_chat con la tienda abierta (o la nota en su pedido abierto, o la pregunta en su
 * chat si ese día ya se le escribió); lo que no sale vuelve al dueño (StoreChat\StoreChatWhatsapp). Con «Escribirle solo por
 * WhatsApp» apagado no manda nada. Con --dry-run solo dice lo que haría, sin mandar ni cambiar nada. No muestra nombres ni
 * teléfonos.
 */
class StoreChatWhatsappCommand extends Command
{
    protected $signature = 'tienda:chat-whatsapp {--dry-run : Solo mostrar lo que haría, sin mandar nada}';

    protected $description = 'Chat de la tienda: le escribe por WhatsApp (plantilla duda_del_chat) a quien dejó su número porque el chat no supo responderle';

    public function handle(StoreChatWhatsapp $messages): int
    {
        $r = $messages->run((bool) $this->option('dry-run'));
        foreach ($r['items'] as $line) {
            $this->line("- {$line}");
        }
        $this->line("Escritos: {$r['sent']} | nota en su pedido: {$r['order']} | a su chat (ya se le escribió hoy): {$r['joined']}"
            . " | no salieron (al dueño): {$r['failed']} | esperando la apertura: {$r['waiting']} | vuelven al dueño (apagado): {$r['back']}");

        return self::SUCCESS;
    }
}
