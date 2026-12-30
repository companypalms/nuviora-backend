<?php

namespace App\Jobs;

use App\Services\Finance\CourierCosts;
use App\Services\Finance\CourierGuideReader;
use App\Services\Finance\ShippingFunds;
use App\Services\Payments\ReceiptReader;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lee la foto de la guía de una encomienda (dueño, 22/12/2026). Se encola al subirla, en la misma fila que los comprobantes: quien
 * la sube no espera y la entrega nunca se frena. Si el modelo principal no la lee con seguridad, otra lectura con el de respaldo de
 * los comprobantes, en su propio trabajo. Una foto que ya no es la del pedido, o un monto que ya corrigió una persona, no se leen.
 */
class ReadCourierGuide implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;
    public int $timeout = 75; // menos que retry_after (90) de la cola, para que no se relance mientras corre

    public function __construct(public int $orderId, public string $photo, public bool $escalate = false)
    {
    }

    public function backoff(): array
    {
        return [10, 30];
    }

    public function handle(CourierGuideReader $reader, CourierCosts $costs): void
    {
        if (!$costs->waiting($this->orderId, $this->photo)) {
            return;
        }
        $read = $reader->read($this->photo, $this->escalate ? ReceiptReader::fallbackModel() : null);
        $costs->record($this->orderId, $this->photo, $read);
        if (!$this->escalate && !$read['secure'] && ReceiptReader::fallbackModel() !== null) {
            self::dispatch($this->orderId, $this->photo, true)->onQueue($this->queue);

            return;
        }
        ShippingFunds::tellCollect($this->orderId); // ya es la última lectura de esa foto
    }

    public function failed(Throwable $e): void
    {
        Log::warning('Lectura de la guía' . ($this->escalate ? ' (modelo de respaldo)' : '') . " del pedido {$this->orderId} falló: " . $e->getMessage());
        // Con el de respaldo, vale lo de la primera lectura (ya quedó «Por revisar»)
        app(CourierCosts::class)->failed($this->orderId, $this->photo);
        if ($this->escalate) {
            ShippingFunds::tellCollect($this->orderId);
        }
    }
}
