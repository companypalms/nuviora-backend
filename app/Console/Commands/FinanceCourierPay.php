<?php

namespace App\Console\Commands;

use App\Services\Finance\CourierAutoPay;
use App\Services\Finance\ShippingFunds;
use Illuminate\Console\Command;

/**
 * El pago a MRW y Zoom se registra solo (Finance\CourierAutoPay): cada madrugada, un pago por empresa y por día de las guías, de la cuenta
 * que eligió el dueño en Finanzas › «Caja». Sin cuenta elegida no hace nada, y correrlo otra vez no repite nada.
 */
class FinanceCourierPay extends Command
{
    protected $signature = 'finance:courier-pay';

    protected $description = 'Registra solo lo que se pagó a MRW y a Zoom por las guías de cada día';

    public function handle(CourierAutoPay $auto, ShippingFunds $funds): int
    {
        $funds->sweep(); // primero, lo que sale del fondo de una agencia: eso no se paga desde el banco
        $done = $auto->run();
        foreach (['adjusted' => 'Ajustado', 'paid' => 'Registrado', 'failed' => 'No se pudo'] as $key => $label) {
            foreach ($done[$key] as $text) {
                $key === 'failed' ? $this->warn("{$label}: {$text}") : $this->info("{$label}: {$text}");
            }
        }
        if (array_filter($done) === []) {
            $this->info('Nada por registrar.');
        }

        return self::SUCCESS;
    }
}
