<?php

namespace App\Console\Commands;

use App\Services\Finance\ShippingFunds;
use Illuminate\Console\Command;

/** El repaso del fondo de envíos: las guías que esperan o que cambiaron se ponen al día. Correrlo otra vez no repite nada. */
class ShippingFundSweep extends Command
{
    protected $signature = 'finance:shipping-fund';

    protected $description = 'Pone al día las guías que salen del fondo de envíos de cada agencia';

    public function handle(ShippingFunds $funds): int
    {
        $this->info("Guías miradas: {$funds->sweep()}.");

        return self::SUCCESS;
    }
}
