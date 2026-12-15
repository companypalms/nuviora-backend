<?php

namespace App\Jobs;

use App\Services\Attention\ManualWriter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * El «Manual de atención»: un paso de una lectura, en su propia fila («attention»), para no atrasar los avisos en vivo. Un
 * trabajo por conversación y uno al final para juntar los temas: cada llamada a la IA puede tardar hasta 90 segundos y 31
 * seguidas en un solo trabajo pasarían el tiempo del trabajador. Cada paso deja anotado su avance y pide el siguiente; uno
 * que falla se salta (ManualWriter::step nunca lanza). Si el trabajador lo corta, la lectura queda «failed».
 */
class ReadAttentionConversations implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = 120;

    public function __construct(public int $runId, public int $step = 0)
    {
        $this->onQueue('attention');
    }

    public function handle(ManualWriter $writer): void
    {
        $next = $writer->step($this->runId, $this->step);
        if ($next !== null) {
            self::dispatch($this->runId, $next);
        }
    }

    public function failed(?\Throwable $e): void
    {
        ManualWriter::fail($this->runId, 'Se cortó la lectura: ' . ($e ? mb_strimwidth($e->getMessage(), 0, 200) : 'el trabajo no terminó'));
    }
}
