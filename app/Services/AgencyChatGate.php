<?php

namespace App\Services;

use App\Constants\OrderStatus;
use App\Models\InternalConversation;
use App\Models\Status;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Reglas del "candado" del chat interno para agencias (secciones/pedidos-y-reparto › regla 69).
 *
 * Una agencia con demasiadas conversaciones esperando su respuesta queda
 * bloqueada del resto del sistema hasta que las conteste. "Esperando respuesta"
 * = el ÚLTIMO mensaje del hilo NO es suyo (lo escribió la vendedora o un admin).
 *
 * pedidos-13: cuentan solo las conversaciones de sus pedidos ABIERTOS (las de un pedido entregado, cancelado o rechazado,
 * no), se cuentan en la base (antes se traían todas y se filtraban una por una) y la cuenta se guarda 10 segundos, porque
 * el candado mira en cada clic de la agencia. Cuando alguien escribe en una conversación de la agencia, la cuenta guardada
 * se borra (InternalChatController::store): contestar la desbloquea en ese momento.
 */
class AgencyChatGate
{
    /** A partir de esta cantidad de hilos pendientes, la agencia queda bloqueada. */
    public const THRESHOLD = 5;

    /** Los pedidos cerrados: sus conversaciones no cuentan (no son TERMINAL_STATUSES, que incluye estados abiertos). */
    public const CLOSED_STATUSES = [OrderStatus::ENTREGADO, OrderStatus::CANCELADO, OrderStatus::RECHAZADO];

    /** Cuánto se guarda la cuenta de cada agencia. */
    public const CACHE_SECONDS = 10;

    public static function threshold(): int
    {
        return (int) config('services.agency_chat_gate.threshold', self::THRESHOLD);
    }

    public static function isAgency(?User $user): bool
    {
        if (!$user) return false;
        if (!$user->relationLoaded('role')) $user->load('role');

        return strtolower(trim($user->role->description ?? '')) === 'agencia';
    }

    /**
     * Las conversaciones de pedidos abiertos de la agencia cuyo último mensaje NO es suyo. El último mensaje se busca con
     * una subconsulta por conversación (usa el índice de conversation_id); sin mensajes da NULL y no cuenta. No se usa
     * whereHas('lastMessage'): latestOfMany arma un MAX(id) agrupado sobre toda la tabla de mensajes.
     */
    private static function pendingQuery(User $user): Builder
    {
        $closed = Status::whereIn('description', self::CLOSED_STATUSES)->pluck('id');

        return InternalConversation::query()
            ->whereHas('order', fn ($q) => $q->where('agency_id', $user->id)
                ->where(fn ($s) => $s->whereNull('status_id')->orWhereNotIn('status_id', $closed)))
            ->whereRaw('(select m.sender_id from internal_messages m where m.conversation_id = internal_conversations.id '
                . 'order by m.id desc limit 1) <> ?', [$user->id]);
    }

    /**
     * Conversaciones de la agencia que esperan su respuesta, la más reciente primero (siempre de la base, sin la cuenta
     * guardada).
     *
     * @return Collection<int, InternalConversation>
     */
    public static function pendingConversations(User $user, array $with = []): Collection
    {
        return self::pendingQuery($user)
            ->with(array_merge(['lastMessage'], $with))
            ->orderByDesc('last_message_at')
            ->get();
    }

    /** Cuántas esperan su respuesta (la cuenta guardada 10 segundos). */
    public static function pendingCount(User $user): int
    {
        return (int) Cache::remember(self::cacheKey($user->id), self::CACHE_SECONDS, fn () => self::pendingQuery($user)->count());
    }

    public static function cacheKey(int $agencyId): string
    {
        return 'agency-chat-gate:' . $agencyId;
    }

    /** Se vuelve a contar en el próximo clic de la agencia (alguien escribió en una de sus conversaciones). */
    public static function forget(?int $agencyId): void
    {
        if ($agencyId) {
            Cache::forget(self::cacheKey($agencyId));
        }
    }

    /** Cuántas tiene que contestar para bajar del umbral y seguir usando el sistema (0 si no está bloqueada). */
    public static function toUnlock(int $count): int
    {
        return max(0, $count - self::threshold() + 1);
    }

    public static function isBlocked(?User $user): bool
    {
        return self::isAgency($user) && self::pendingCount($user) >= self::threshold();
    }
}
