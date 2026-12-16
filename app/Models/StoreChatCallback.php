<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * `.161`: un cliente del chat de la tienda por contactar: lo que el chat no supo responder y el WhatsApp que dejó. Sale en
 * "Chat de la tienda › Por contactar", en la campanita y en el calendario del dueño hasta que alguien toca "Ya lo contacté".
 * "assigned_to" queda para cuando se lo pase a una vendedora o a la líder de ventas.
 * El chat en las landings, paso 3 (dueño, 15/12/2026, pregunta 2, la A): con «Escribirle solo por WhatsApp» prendido, el de la
 * tienda nace «por escribirle» (wa_status) y el sistema le escribe con la plantilla duda_del_chat (StoreChat\StoreChatWhatsapp):
 * sin campanita y sin el calendario, salvo que no salga.
 */
class StoreChatCallback extends Model
{
    public const PENDING = 'pending';
    public const DONE = 'done';

    /** Paso 3: por escribirle (el sistema le escribe en horario), sin pasar todavía por el dueño. */
    public const WA_WAITING = 'waiting';

    /** Paso 3: se le escribió con la plantilla (Meta la aceptó); lo atiende la vendedora del turno cuando conteste. */
    public const WA_SENT = 'sent';

    /**
     * Paso 3: tenía un pedido abierto con vendedora: no se le escribió; a ella le llegó el aviso y la pregunta quedó en el
     * «Historial» del pedido y en el chat del cliente (sin vendedora, vuelve al dueño: WA_FAILED).
     */
    public const WA_ORDER = 'order';

    /** Paso 3: ese día ya se le había escrito por otra duda: la pregunta quedó en su chat (una sola plantilla). */
    public const WA_JOINED = 'joined';

    /** Paso 3: no salió (el motivo en wa_error): vuelve al dueño, en «Por contactar» y en «Tu día». */
    public const WA_FAILED = 'failed';

    protected $fillable = ['conversation_id', 'product_id', 'question', 'phone', 'source', 'status', 'assigned_to', 'contacted_by', 'contacted_at',
        'wa_status', 'wa_sent_at', 'wa_error', 'client_id'];

    protected $casts = ['contacted_at' => 'datetime', 'wa_sent_at' => 'datetime', 'client_id' => 'integer'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(StoreChatConversation::class, 'conversation_id');
    }
}
