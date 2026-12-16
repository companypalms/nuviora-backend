<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Una respuesta que la IA le sugirió a una vendedora en el chat de WhatsApp (etapa C de la IA en WhatsApp; las reglas, en
 * App\Services\Attention\ReplySuggester). Una sola por mensaje del cliente. La IA nunca la envía: la vendedora la usa, la
 * cambia o la ignora, y aquí queda cuál de las tres (para saber si la etapa D vale la pena). Nunca se borra.
 */
class AttentionSuggestion extends Model
{
    /** La vendedora la ve. */
    public const READY = 'ready';
    /** La IA no tenía una respuesta (lo atiende la vendedora): no se muestra. */
    public const NONE = 'none';
    /** La revisión la frenó antes de mostrarla (dólares, un número que no está en los datos, «soy una IA»…). */
    public const BLOCKED = 'blocked';
    /** OpenAI falló: no se muestra (ya quedó contado en «La IA falló N veces hoy»). */
    public const FAILED = 'failed';

    /** Lo que hizo la vendedora con la que vio. */
    public const USED = 'used';
    public const EDITED = 'edited';
    public const IGNORED = 'ignored';
    /** El cliente volvió a escribir antes de que alguien contestara: esa sugerencia ya no cuenta. */
    public const EXPIRED = 'expired';

    /**
     * simple (etapa E): si el pedido era simple cuando se pidió la sugerencia (lo que la IA contestaría sola). «Lo de las
     * vendedoras», con lo que se compara lo que contesta la IA, cuenta solo esos (AlwaysAttendant). Vacío: de antes, no cuenta.
     */
    protected $fillable = ['client_id', 'order_id', 'product_id', 'message_id', 'status', 'example', 'text', 'raw_text', 'reason', 'item_ids',
        'outcome', 'reply_message_id', 'outcome_by', 'outcome_at', 'requested_by', 'model', 'tokens_in', 'tokens_out', 'simple'];

    protected $casts = ['example' => 'boolean', 'item_ids' => 'array', 'outcome_at' => 'datetime', 'simple' => 'boolean'];
}
