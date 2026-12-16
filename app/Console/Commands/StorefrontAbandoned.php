<?php

namespace App\Console\Commands;

use App\Services\Storefront\StorefrontDrafts;
use Illuminate\Console\Command;

/**
 * El formulario sin terminar (5A, dueño 15/12/2026): cada minuto, los pedidos nuevos (de cualquier lado) cierran los borradores
 * de su teléfono; 15 minutos sin tocar el formulario y sin pedido = «sin terminar»; y a los 7 días se borran sus datos
 * (StorefrontDrafts::tick). Solo números: no muestra nombres ni teléfonos. Todavía no le escribe a nadie (eso es la 5B).
 */
class StorefrontAbandoned extends Command
{
    protected $signature = 'tienda:sin-terminar';

    protected $description = 'Formulario de la tienda: marca los formularios sin terminar, los une con su pedido y borra sus datos a los 7 días';

    public function handle(StorefrontDrafts $drafts): int
    {
        $r = $drafts->tick();
        $this->line("Sin terminar: {$r['abandoned']} | pidieron (al irse): {$r['ordered']} | unidos a un pedido nuevo: {$r['linked']}"
            . " | vencidos: {$r['expired']} | datos borrados: {$r['erased']}");

        return self::SUCCESS;
    }
}
