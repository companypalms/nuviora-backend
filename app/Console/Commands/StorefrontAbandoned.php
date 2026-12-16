<?php

namespace App\Console\Commands;

use App\Services\Storefront\AbandonedMessages;
use App\Services\Storefront\StorefrontDrafts;
use Illuminate\Console\Command;

/**
 * El formulario sin terminar (5A, dueño 15/12/2026): cada minuto, los pedidos nuevos (de cualquier lado) cierran los borradores
 * de su teléfono; 15 minutos sin tocar el formulario y sin pedido = «sin terminar»; y a los 7 días se borran sus datos
 * (StorefrontDrafts::tick). Solo números: no muestra nombres ni teléfonos.
 *
 * La 5B: al quedar «sin terminar», el grupo sin mensajes o el aviso a n8n (AbandonedMessages::onAbandoned, dentro de tick); el
 * freno (10 «No, gracias» en los últimos 50, o la nota del número en Meta, una vez por hora) y el día del veredicto.
 */
class StorefrontAbandoned extends Command
{
    protected $signature = 'tienda:sin-terminar';

    protected $description = 'Formulario de la tienda: marca los formularios sin terminar, los une con su pedido, avisa a n8n, frena si hace falta y borra sus datos a los 7 días';

    public function handle(StorefrontDrafts $drafts, AbandonedMessages $messages): int
    {
        $r = $drafts->tick();
        $this->line("Sin terminar: {$r['abandoned']} | pidieron (al irse): {$r['ordered']} | unidos a un pedido nuevo: {$r['linked']}"
            . " | vencidos: {$r['expired']} | datos borrados: {$r['erased']}");
        // 5B: el freno y el veredicto (si algo falla, lo de arriba ya quedó)
        try {
            $brake = $messages->brake();
            if ($brake !== null) {
                $this->warn("Freno: «Escribirle por WhatsApp» se apagó solo ({$brake}).");
            }
            $messages->noteVerdict();
        } catch (\Throwable $e) {
            report($e);
            $this->error('El freno no se pudo revisar: ' . $e->getMessage());
        }

        return self::SUCCESS;
    }
}
