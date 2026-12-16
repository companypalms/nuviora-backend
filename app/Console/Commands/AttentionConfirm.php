<?php

namespace App\Console\Commands;

use App\Services\Attention\ConfirmByButton;
use Illuminate\Console\Command;

/**
 * La IA como primera línea, etapa B («Confirmar con el botón»): cada minuto, lo que espera de los pedidos que el cliente
 * confirmó con el botón. Pasa a «Asignar a agencia» lo que quedó listo fuera de horario (al abrir); pasa a su vendedora lo que
 * no contestó en 1 hora de trabajo, lo que alguien tocó a mano o todo, si el dueño apagó el interruptor; y lo de «Atención
 * automática» que necesita una persona (por ejemplo, una novedad que reportó la agencia) pasa a su vendedora. Con --dry-run solo
 * dice qué haría. No muestra nombres ni teléfonos de clientes (solo el número del pedido).
 */
class AttentionConfirm extends Command
{
    protected $signature = 'atencion:confirmar {--dry-run : Solo mostrar lo que haría, sin mandar ni cambiar nada}';

    protected $description = 'Confirmar con el botón: lo listo pasa a «Asignar a agencia» al abrir y lo que espera más de 1 hora de trabajo pasa a su vendedora';

    public function handle(ConfirmByButton $confirm): int
    {
        $dry = (bool) $this->option('dry-run');
        $out = $confirm->run($dry);
        foreach ($out['items'] as $line) {
            $this->line("- {$line}");
        }
        $this->line("Confirmar con el botón: {$out['done']} a la agencia | {$out['seller']} a su vendedora | {$out['waiting']} esperando al cliente"
            . ($dry ? ' (prueba: no se cambió nada).' : '.'));

        return self::SUCCESS;
    }
}
