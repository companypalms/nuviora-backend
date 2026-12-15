<?php

namespace App\Console\Commands;

use App\Services\Clients\DeliveryQuestion;
use App\Services\Clients\PayNotices;
use App\Services\Inventory\AgencyHolds;
use Illuminate\Console\Command;

/**
 * CLIENTE (S4 + S5 + S9):
 * - cada minuto, lo que le toca escribirle al cliente: la pregunta «¿Te lo entregaron?» (y las gracias que esperaban a Meta) y
 *   el aviso «Antes de recibir»;
 * - con --retener, una vez al día (5:00 a. m.): lo retenido en los cierres de las agencias (lo nuevo en duda se retiene y lo
 *   decidido se suelta). No va cada minuto: si lo retenido apareciera minutos después de que el cliente toca «Sí, me lo
 *   entregaron», la agencia sabría qué cliente habló (revisión del 15/12/2026).
 * Con --dry-run solo dice qué haría, sin mandar ni cambiar nada (con --retener: cuánto retendría y soltaría por agencia).
 * No muestra nombres ni teléfonos de clientes.
 */
class ClientMessages extends Command
{
    protected $signature = 'clientes:mensajes {--dry-run : Solo mostrar lo que haría, sin mandar ni cambiar nada} {--retener : Lo retenido en los cierres de las agencias (una vez al día)}';

    protected $description = 'Clientes: «¿Te lo entregaron?» y «Antes de recibir» (pago móvil); con --retener, lo retenido en los cierres de las agencias';

    public function handle(DeliveryQuestion $question, PayNotices $notices, AgencyHolds $holds): int
    {
        $dry = (bool) $this->option('dry-run');
        if ($this->option('retener')) {
            $rows = $holds->syncAll($dry);
            $money = fn (float $v) => '$' . number_format($v, 2, ',', '.');
            foreach ($rows as $r) {
                $this->line("- {$r['agency']}: " . ($dry ? 'retendría ' : 'se retiene ') . $money($r['hold']) . " ({$r['holds']})"
                    . ($r['releases'] ? ' · ' . ($dry ? 'soltaría ' : 'se suelta ') . $money($r['release']) . " ({$r['releases']})" : ''));
            }
            $this->line('Lo retenido: ' . ($rows === [] ? 'nada que cambiar.' : count($rows) . ' agencia(s)' . ($dry ? ' (prueba: no se cambió nada).' : '.')));

            return self::SUCCESS;
        }
        $q = $question->run($dry);
        $p = $notices->run($dry);
        foreach (array_merge($q['items'], $p['items']) as $line) {
            $this->line("- {$line}");
        }
        $this->line("¿Te lo entregaron?: {$q['sent']} enviadas | {$q['waiting']} esperando | {$q['skipped']} no salieron | {$q['failed']} fallaron | {$q['no_answer']} sin respuesta | {$q['thanks']} gracias que esperaban");
        $this->line("Antes de recibir: {$p['sent']} enviados | {$p['skipped']} no salieron | {$p['failed']} fallaron");

        return self::SUCCESS;
    }
}
