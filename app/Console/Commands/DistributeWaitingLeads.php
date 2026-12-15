<?php

namespace App\Console\Commands;

use App\Services\CrmAssignmentService;
use Illuminate\Console\Command;

/**
 * Chats de WhatsApp (plan `.232`, whatsapp-2, regla 57; dueño, 14/12/2026): «Quien escribe con todo cerrado no recibe
 * vendedora». Cada minuto: con «Repartir al abrir» encendido, alguna tienda abierta y vendedoras en el roster, a quien escribió
 * en las últimas 72 horas sin pedido y sin vendedora (o con su vendedora desactivada) se le da una del turno. Así cubre la
 * apertura sola, la apertura a mano con «Guardar Roster» más tarde y el roster vacío en el momento del mensaje.
 * Con --dry-run solo dice cuántos repartiría. No muestra nombres ni teléfonos.
 */
class DistributeWaitingLeads extends Command
{
    protected $signature = 'whatsapp:repartir-leads {--dry-run : Solo decir cuántos repartiría, sin cambiar nada}';

    protected $description = 'WhatsApp: al abrir, una vendedora del turno a quien escribió sin pedido y sin vendedora (últimas 72 h)';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $r = CrmAssignmentService::distributeWaiting($dry);
        if (isset($r['skipped'])) {
            $this->line("No se reparte: {$r['skipped']}.");

            return self::SUCCESS;
        }
        $this->line(($dry ? 'Repartiría: ' : 'Repartidos: ') . "{$r['assigned']} (sin pedido: {$r['opening']} · vendedora desactivada: {$r['deactivated']})"
            . ($dry ? ' (prueba: no se cambió nada).' : '.'));

        return self::SUCCESS;
    }
}
