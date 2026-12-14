<?php

namespace App\Jobs;

use App\Models\MetaConnection;
use App\Models\MetaSyncLog;
use App\Services\Meta\MetaSyncRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * Sincroniza una conexión de Meta por la cola (documento de Fran del 2026-10-08, Módulo 2, §7: "mediante jobs/backend",
 * sin depender de que alguien tenga abierto el dashboard).
 *
 * Cada trabajo corre lo que le cabe en ~35 s y encola el resto, porque la cola relanza lo que pasa de 90 s
 * (retry_after). Una sola sincronización por conexión a la vez (§56): no se encola otra mientras haya una esperando, y
 * un candado impide que dos partes corran juntas.
 *
 * `.224` (meta-ads-1; dueño, 14/12/2026: "relectura a las 4:10 (domingos 4:40), espera su turno y avisa en «Tu día» si no
 * corrió"): la relectura (la de 7 días y la de 30) tiene su propio «único», para no perderse detrás de una parte de la
 * lectura normal que espera en la cola. Para que igual nunca corran dos a la vez, un trabajo nuevo mira la fila
 * 'running' de meta_sync_logs (como «Sincronizar ahora»): la relectura espera su turno mientras corra otra, y una lectura
 * normal que llega mientras corre una relectura también espera, en vez de descartarse (la relectura no trae hoy ni la
 * jerarquía). Esperar es volver a la cola en 30 s, hasta WAIT_TURNS veces; después se rinde (la relectura que no corrió
 * la avisa «Tu día»; la normal la hace su vuelta siguiente).
 *
 * Va por su propia cola, "meta", que procesa el scheduler (routes/console.php). Así nunca ocupa los workers de
 * siempre, que leen los comprobantes de pago mientras la agencia espera para entregar (2026-10-09).
 */
class SyncMetaConnection implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;      // si falla, la siguiente vuelta (30 min) lo vuelve a intentar (§7)
    public int $timeout = 85;   // menos que retry_after (90) de la cola
    public int $uniqueFor = 900;

    /**
     * .224: cuántas veces volvió a la cola esperando su turno (no va en $options, que se guarda en el registro). Es una
     * propiedad con su valor de fábrica, no del constructor: un trabajo que ya estaba en la cola al publicar (guardado sin
     * «turns») se abre con 0 en vez de cortarse con un error (revisión de la .224).
     */
    public int $turns = 0;

    public function __construct(
        public int $connectionId,
        public string $kind = 'scheduled',
        public ?int $userId = null,
        public array $options = [],
        public ?int $logId = null,
        public ?array $steps = null,
        int $turns = 0,
    ) {
        $this->turns = $turns;
        $this->onQueue(self::QUEUE);
    }

    public const QUEUE = 'meta';

    /**
     * .224: cuántas veces vuelve a la cola esperando su turno: 40 vueltas de al menos 30 s. Revisión de la .224: con el
     * trabajador de la cola «meta» ocupado son unos 20 minutos; si está parado (corre con --stop-when-empty y arranca cada
     * minuto), cada vuelta espera a que arranque otra vez y pueden ser hasta unos 40. Solo se gastan vueltas mientras haya
     * otra sincronización 'running' de menos de 20 minutos.
     */
    public const WAIT_TURNS = 40;

    /** .224: cuánto espera cada vuelta (en segundos). */
    public const WAIT_SECONDS = 30;

    /** Una sincronización «corriendo» desde hace más de esto se cortó (SyncMetaAds la marca así; «Sincronizar ahora» igual). */
    public const RUNNING_MINUTES = 20;

    /** .224: la relectura de 7 días y la de 30 tienen su propio «único» ("recheck7:1"); las demás, el de la conexión. */
    public function uniqueId(): string
    {
        return $this->kind === 'recheck'
            ? 'recheck' . (int) ($this->options['days'] ?? 7) . ':' . $this->connectionId
            : (string) $this->connectionId;
    }

    /**
     * .224: el tipo de la sincronización de esa conexión que está corriendo (la última fila 'running' empezada hace menos
     * de 20 minutos, la misma consulta de MetaConnectionController::running), o null.
     */
    public static function busy(int $connectionId): ?string
    {
        return MetaSyncLog::where('meta_connection_id', $connectionId)->where('status', 'running')
            ->where('started_at', '>=', now()->subMinutes(self::RUNNING_MINUTES))
            ->latest('id')->value('kind');
    }

    public function handle(MetaSyncRunner $runner): void
    {
        $connection = MetaConnection::find($this->connectionId);
        if (!$connection) {
            return;
        }

        // .224: un trabajo nuevo espera su turno si choca con una relectura (o, si es la relectura, con cualquier otra).
        // Las partes siguientes no miran la fila 'running': es la suya.
        if ($this->logId === null) {
            $busy = self::busy($this->connectionId);
            if ($busy !== null && ($this->kind === 'recheck' || $busy === 'recheck')) {
                $this->wait();

                return;
            }
        }

        $lock = Cache::lock('meta-sync:' . $this->connectionId, 120);
        if (!$lock->get()) {
            if ($this->logId !== null) {
                // La parte anterior todavía no soltó el candado: esta sigue en un momento.
                self::dispatch($this->connectionId, $this->kind, $this->userId, $this->options, $this->logId, $this->steps, $this->turns)->delay(now()->addSeconds(20));
            } elseif ($this->kind === 'recheck') {
                $this->wait(); // .224: la relectura no se pierde: espera su turno
            }
            return; // una sincronización nueva mientras otra corre: la que corre ya trae los datos
        }

        $remaining = [];
        $log = null;
        try {
            $log = $this->logId ? MetaSyncLog::find($this->logId) : $runner->start($connection, $this->kind, $this->userId, $this->options);
            if (!$log || $log->status !== 'running') {
                return;
            }
            $remaining = $runner->run($log, $this->steps, (int) config('services.meta.job_budget_seconds', 35));
        } finally {
            $lock->release();
        }

        if ($remaining && $log) {
            // Sin espera: el mismo worker de la cola "meta" sigue con la parte siguiente
            self::dispatch($this->connectionId, $this->kind, $this->userId, $this->options, $log->id, $remaining, $this->turns);
        }
    }

    /**
     * .224: vuelve a la cola en 30 s, sin crear registro. Después de WAIT_TURNS vueltas (entre 20 y unos 40 minutos) se rinde: la relectura
     * que no corrió la avisa «Tu día» (Meta\RecheckWatch) y la lectura normal la hace su vuelta siguiente (cada 30 minutos).
     */
    private function wait(): void
    {
        if ($this->turns >= self::WAIT_TURNS) {
            return;
        }
        self::dispatch($this->connectionId, $this->kind, $this->userId, $this->options, null, null, $this->turns + 1)
            ->delay(now()->addSeconds(self::WAIT_SECONDS));
    }
}
