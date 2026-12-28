<?php

namespace App\Console\Commands;

use App\Services\Storefront\PrepaidMessages;
use App\Services\Storefront\PurchaseRelease;
use Illuminate\Console\Command;

/**
 * `.168`: cada minuto, lo que le toca escribirle al cliente que pagó por adelantado en el formulario de la tienda (el aviso
 * de fuera de horario y el "ya confirmamos tu pago"; ver PrepaidMessages). Con --dry-run solo dice qué haría, sin mandar
 * nada ni cambiar nada. También suelta la compra para Meta de los pagos ya validados (PurchaseRelease). No muestra nombres ni teléfonos.
 */
class ConfirmStorefrontPayments extends Command
{
    protected $signature = 'tienda:confirmar-pagos {--dry-run : Solo mostrar lo que haría, sin mandar nada}';

    protected $description = 'Formulario de la tienda: aviso de fuera de horario y "ya confirmamos tu pago" a quien pagó por adelantado';

    public function handle(PrepaidMessages $messages): int
    {
        // Primero la compra de los pagos validados: si algo de los mensajes falla, ya salió (y al revés)
        $purchases = (int) rescue(fn () => PurchaseRelease::run((bool) $this->option('dry-run')), 0, true);
        $r = $messages->run((bool) $this->option('dry-run'));
        foreach ($r['items'] as $line) {
            $this->line("- {$line}");
        }
        $this->line("Avisos fuera de horario: {$r['ack']} | confirmados: {$r['confirmed']} | para la vendedora: {$r['seller']} | pagados sin stock: {$r['no_stock']} | esperando: {$r['waiting']} | compras a Meta: {$purchases}");

        return self::SUCCESS;
    }
}
