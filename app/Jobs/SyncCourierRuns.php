<?php

namespace App\Jobs;

use App\Services\Agencies\CourierRuns;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Reparte la carrera de encomiendas de una agencia y un día entre sus pedidos (CourierRuns::sync). Va por la cola "delivery": quien
 * despacha no espera. Si falla, lo hace el repaso de cada hora (delivery:closures).
 */
class SyncCourierRuns implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;
    public int $timeout = 30;
    public int $uniqueFor = 120;

    public function __construct(public int $agencyId, public string $date)
    {
        $this->onQueue('delivery');
    }

    public function uniqueId(): string
    {
        return "{$this->agencyId}:{$this->date}";
    }

    public function backoff(): array
    {
        return [10, 30];
    }

    public function handle(CourierRuns $runs): void
    {
        $runs->sync($this->agencyId, $this->date);
    }
}
