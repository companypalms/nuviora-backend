<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un mensaje de un cliente que llegó fuera del horario del equipo con «La IA atiende sola» encendida (etapa D de la IA en
 * WhatsApp; las reglas, en App\Services\Attention\NightAttendant), y qué pasó con él. Una sola fila por mensaje. Nunca se borra.
 * candidate: si le tocaba a la IA (un pedido simple de un producto con ficha); el marcador compara solo esos.
 * scope: de qué etapa es (NightAttendant::NIGHT, la D, de noche; NightAttendant::ALWAYS, la E, «La IA atiende a todos»). Vacío:
 * de noche (las filas de antes de la etapa E). No cambia nunca: con él se cuentan el tope, el gasto y el marcador de cada etapa.
 */
class AttentionAutoReply extends Model
{
    /** Espera a que el cliente termine de escribir (unos segundos) para decidir. */
    public const QUEUED = 'queued';
    /** La IA le contestó sola: el mensaje salió («Respondida sola» en el chat). */
    public const SENT = 'sent';
    /** No le contestó: queda para la vendedora al abrir, con su motivo. */
    public const PERSON = 'person';
    /** No le tocaba (no cuenta en el marcador): ya le contestó una persona, el cliente siguió escribiendo, se apagó… */
    public const SKIPPED = 'skipped';

    /** Lo que pasó después de una respondida sola. */
    public const FOLLOW_REPLIED = 'replied';    // el cliente volvió a escribir (lo atiende quien le toque)
    public const FOLLOW_ATTENDED = 'attended';  // ya le escribió una persona
    public const FOLLOW_SELLER = 'seller';      // no volvió a escribir: a la hora de trabajo pasó a la vendedora para que lo llame

    protected $fillable = ['client_id', 'order_id', 'product_id', 'message_id', 'status', 'reason_code', 'reason', 'signed', 'button', 'batch', 'example',
        'text', 'raw_text', 'item_ids', 'reply_message_id', 'asked_at', 'sent_at', 'follow_due_at', 'followed_at', 'follow', 'follow_to', 'model',
        'tokens_in', 'tokens_out', 'candidate', 'scope'];

    protected $casts = ['signed' => 'boolean', 'button' => 'boolean', 'example' => 'boolean', 'candidate' => 'boolean', 'item_ids' => 'array', 'asked_at' => 'datetime',
        'sent_at' => 'datetime', 'follow_due_at' => 'datetime', 'followed_at' => 'datetime'];
}
