<?php

namespace App\Console\Commands;

use App\Services\Clients\DeliveryQuestion;
use App\Services\Clients\PayNotices;
use App\Services\Inventory\AgencyHolds;
use Illuminate\Console\Command;

/**
 * CLIENTE (S4 + S5 + S9): cada minuto, lo que le toca escribirle al cliente (la pregunta «¿Te lo entregaron?» y el aviso «Antes de
 * recibir») y lo retenido en los cierres de las agencias al día. Con --dry-run solo dice qué haría, sin mandar ni cambiar nada.
 * No muestra nombres ni teléfonos.
 */
class ClientMessages extends Command
{
    protected $signature = 'clientes:mensajes {--dry-run : Solo mostrar lo que haría, sin mandar nada}';

    protected $description = 'Clientes: «¿Te lo entregaron?», «Antes de recibir» (pago móvil) y lo retenido en los cierres de las agencias';

    public function handle(DeliveryQuestion $question, PayNotices $notices, AgencyHolds $holds): int
    {
        $dry = (bool) $this->option('dry-run');
        $q = $question->run($dry);
        $p = $notices->run($dry);
        if (!$dry) {
            $holds->syncAll();
        }
        foreach (array_merge($q['items'], $p['items']) as $line) {
            $this->line("- {$line}");
        }
        $this->line("¿Te lo entregaron?: {$q['sent']} enviadas | {$q['waiting']} esperando | {$q['skipped']} no salieron | {$q['failed']} fallaron | {$q['no_answer']} sin respuesta");
        $this->line("Antes de recibir: {$p['sent']} enviados | {$p['skipped']} no salieron | {$p['failed']} fallaron");

        return self::SUCCESS;
    }
}
