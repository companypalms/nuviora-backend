<?php

namespace App\Jobs;

use App\Models\PaymentReceipt;
use App\Models\ReceiptCheck;
use App\Services\Ai\AiHealth;
use App\Services\Payments\ReceiptChecker;
use App\Services\Payments\ReceiptFingerprint;
use App\Services\Payments\ReceiptReader;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lee un comprobante con IA y lo compara con la orden (Fran, 2026-10-03). Se encola al subirlo, para que la
 * vendedora o la agencia no esperen. Si no cuadra el monto o el destino, encola una segunda lectura dígito por
 * dígito (2026-10-04) y el comprobante sigue "revisando" hasta que termine. Si el modelo principal no lo lee con
 * seguridad, encola otra lectura completa con el de respaldo (Fran, 2026-10-09: Luna → Sol → revisión manual). Cada
 * lectura va en su propio trabajo, para no pasar el tiempo límite.
 *
 * Plan `.226` (dueño, 14/12/2026):
 * - dinero-1: en «enforce», la foto del repartidor se lee en el momento (readNow), dentro de la subida, hasta 30 segundos; así
 *   el «Entregado» que su app pide enseguida ya encuentra la revisión terminada. Lo que no alcanza sigue en la cola de siempre.
 * - dinero-2: «Revisar otra vez» (requeue) va por su propia fila (RETRY_QUEUE), que lee un trabajador de corta vida que el reloj
 *   prende cada minuto (routes/console.php): no atrasa los avisos en vivo y funciona aunque el trabajador fijo esté parado. Cada
 *   envío lleva su marca (retryToken = retry_queued_at): la lectura vieja que seguía esperando en la cola parada, o una anterior
 *   de la misma fila, ya no hace nada ni llama a OpenAI (no se paga dos veces).
 */
class AnalyzePaymentReceipt implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Plan .226: la fila de «Revisar otra vez» (uno por uno o «Revisar otra vez todos»). */
    public const RETRY_QUEUE = 'receipts-retry';

    /** Plan .226: ninguna llamada de la lectura al momento espera más que esto… */
    private const NOW_CALL_SECONDS = 25;

    /** …ni empieza otra si quedan menos de estos segundos. */
    private const NOW_MIN_SECONDS = 5;

    public int $tries = 3;
    public int $timeout = 75; // menos que retry_after (90) de la cola, para que no se relance mientras corre

    /** Segunda lectura (solo monto y destino). Con valor por defecto: los trabajos ya encolados no lo traen. */
    public bool $reread = false;

    /** Lectura completa con el modelo de respaldo. */
    public bool $escalate = false;

    /** Plan .226: la marca del envío a «Revisar otra vez» (retry_queued_at). Los trabajos de antes no la traen: null. */
    public ?string $retryToken = null;

    public function __construct(public int $receiptId, bool $reread = false, bool $escalate = false, ?string $retryToken = null)
    {
        $this->reread = $reread;
        $this->escalate = $escalate;
        $this->retryToken = $retryToken;
    }

    public function backoff(): array
    {
        return [10, 30];
    }

    /** Crea la revisión "pendiente" y la encola. No hace nada si la revisión está apagada. */
    public static function forReceipt(PaymentReceipt $receipt): void
    {
        if (ReceiptChecker::mode() === 'off') {
            return;
        }
        ReceiptCheck::updateOrCreate(
            ['payment_receipt_id' => $receipt->id],
            ['order_id' => $receipt->order_id, 'status' => ReceiptCheck::PENDING, 'error' => null]
        );
        self::dispatch($receipt->id)->afterCommit();
    }

    /**
     * Plan .226 (dinero-1): lee el comprobante ahora, dentro de la subida, hasta $seconds segundos (el repartidor en «enforce»).
     * Hace los mismos pasos que la cola (lectura, respaldo y relectura); cada llamada a OpenAI espera como mucho 25 segundos o
     * lo que queda, y no empieza otra si quedan menos de 5. Si no termina a tiempo o la IA falla, el paso que falta va a la cola
     * de siempre (con sus 3 intentos) y la revisión sigue «Revisando». El corte por tiempo no cuenta como falla de la IA.
     */
    public static function readNow(PaymentReceipt $receipt, int $seconds): void
    {
        ReceiptCheck::updateOrCreate(
            ['payment_receipt_id' => $receipt->id],
            ['order_id' => $receipt->order_id, 'status' => ReceiptCheck::PENDING, 'error' => null]
        );
        @set_time_limit($seconds + 60);
        $deadline = now()->addSeconds($seconds)->getTimestamp();
        $next = [false, false];
        while ($next !== null) {
            $left = $deadline - now()->getTimestamp();
            if ($left < self::NOW_MIN_SECONDS) {
                break;
            }
            try {
                $step = $next;
                $next = AiHealth::quietConnections(fn () => (new self($receipt->id, ...$step))
                    ->step(app(ReceiptReader::class)->withTimeout(min(self::NOW_CALL_SECONDS, $left)), app(ReceiptChecker::class)));
            } catch (Throwable $e) {
                Log::info("Lectura al momento del comprobante {$receipt->id}: sigue en la cola ({$e->getMessage()})");
                break;
            }
        }
        if ($next !== null) {
            self::dispatch($receipt->id, ...$next)->afterCommit();
        }
    }

    /**
     * Plan .226 (dinero-2): «Revisar otra vez» por la fila de «Revisar otra vez». Una sola actualización condicional: solo si no
     * se está leyendo (no está «Revisando», o está atascado). Devuelve false si ya se estaba leyendo: dos toques no lo mandan
     * dos veces.
     */
    public static function requeue(ReceiptCheck $check): bool
    {
        $now = now()->startOfSecond();
        $updated = ReceiptCheck::whereKey($check->id)->where(function ($q) {
            $q->where('status', '!=', ReceiptCheck::PENDING)
                ->orWhere(fn ($d) => $d->whereNull('retry_queued_at')->where('updated_at', '<=', now()->subMinutes(ReceiptChecker::STUCK_MINUTES)))
                ->orWhere('retry_queued_at', '<=', now()->subMinutes(ReceiptChecker::RETRY_LINE_MINUTES));
        })->update(['status' => ReceiptCheck::PENDING, 'error' => null, 'retry_queued_at' => $now, 'updated_at' => $now]);
        if ($updated === 0) {
            return false;
        }
        self::dispatch((int) $check->payment_receipt_id, false, false, $now->format('Y-m-d H:i:s'))->onQueue(self::RETRY_QUEUE)->afterCommit();

        return true;
    }

    public function handle(ReceiptReader $reader, ReceiptChecker $checker): void
    {
        if ($this->stale()) {
            return; // plan .226: ya se mandó a «Revisar otra vez»: esta lectura vieja no hace nada
        }
        $then = $this->step($reader, $checker);
        if ($then) {
            // el paso siguiente, en la misma fila y con la misma marca
            self::dispatch($this->receiptId, ...$then, retryToken: $this->retryToken)->onQueue($this->queue);
        }
    }

    /**
     * Una lectura (la principal, la del respaldo o la relectura) y su revisión. Devuelve el paso siguiente
     * ([reread, escalate]) o null si ya terminó. El que sigue lo encola handle() o lo hace readNow().
     */
    public function step(ReceiptReader $reader, ReceiptChecker $checker): ?array
    {
        $receipt = PaymentReceipt::with('order')->find($this->receiptId);
        if (!$receipt || !$receipt->order) {
            return null; // lo borraron mientras esperaba
        }
        $check = ReceiptCheck::firstOrCreate(['payment_receipt_id' => $receipt->id], ['order_id' => $receipt->order_id]);
        // Las huellas del archivo, para saber si el mismo comprobante está en otra orden (Fran, 2026-10-09)
        app(ReceiptFingerprint::class)->ensure($receipt);

        if ($this->reread) {
            // Con el mismo modelo que hizo la lectura que vale (el de respaldo, si ya se escaló)
            $checker->recordReread($check, $reader->reread($receipt, isset($check->extracted['escalado']) ? $check->model : null));

            return $this->next($check->refresh(), $checker, false);
        }
        if ($this->escalate) {
            $checker->recordEscalation($check, $reader->read($receipt, ReceiptReader::fallbackModel()));
        } else {
            $checker->record($check, $reader->read($receipt));
        }

        return $this->next($check->refresh(), $checker, true);
    }

    /** Lo que sigue después de una lectura: el modelo de respaldo si no se leyó con seguridad, o la segunda lectura. */
    private function next(ReceiptCheck $check, ReceiptChecker $checker, bool $canReread): ?array
    {
        $then = match (true) {
            $checker->needsEscalation($check) => [false, true],
            $canReread && $checker->needsReread($check) => [true, false],
            default => null,
        };
        if ($then) {
            // Sin el resultado de esta lectura a la vista: puede ser un error que la siguiente corrige
            $check->forceFill(['status' => ReceiptCheck::PENDING, 'issues' => []])->save();
        }

        return $then;
    }

    /** Plan .226: si este trabajo ya no vale (el comprobante se mandó a «Revisar otra vez» después de encolarlo). */
    private function stale(): bool
    {
        $check = ReceiptCheck::where('payment_receipt_id', $this->receiptId)->first();
        $current = $check?->retry_queued_at?->format('Y-m-d H:i:s');

        return $this->retryToken !== $current;
    }

    public function failed(Throwable $e): void
    {
        Log::warning('Revisión ' . ($this->reread ? '(segunda lectura) ' : ($this->escalate ? '(modelo de respaldo) ' : '')) . "del comprobante {$this->receiptId} falló: " . $e->getMessage());
        if ($this->stale()) {
            return; // plan .226: otra lectura más nueva de «Revisar otra vez» manda
        }
        if ($this->reread || $this->escalate) {
            // Sin la segunda lectura (o sin el modelo de respaldo) vale lo de la primera
            $check = ReceiptCheck::with('order')->where('payment_receipt_id', $this->receiptId)->first();
            if ($check?->order) {
                app(ReceiptChecker::class)->evaluateOrder($check->order);
            }
            return;
        }
        ReceiptCheck::where('payment_receipt_id', $this->receiptId)->update([
            'status' => ReceiptCheck::ERROR,
            'error' => mb_strimwidth($e->getMessage(), 0, 500),
        ]);
    }
}
