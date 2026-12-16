<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Chats de WhatsApp (`.240`; dueño, 14/12/2026): un chat que cambió de dueña sin que cambiara un pedido. El motivo sale
 * siempre de WhatsApp\ChatOwner::reasonFor (o es «manual»): ver la migración 2026_12_15_163010 para qué quiere decir cada uno.
 */
class WhatsappChatHandoff extends Model
{
    public const LEAD = 'lead';
    public const OPENING = 'opening';
    public const DEACTIVATED = 'deactivated';
    public const MANUAL = 'manual';
    /** La IA como primera línea, etapa B: el cliente escribió en un pedido que confirmó solo con el botón; el chat vuelve a su vendedora. */
    public const AUTO = 'auto_attention';

    protected $fillable = ['client_id', 'from_agent_id', 'to_agent_id', 'reason', 'by_user_id'];

    protected $casts = [
        'client_id' => 'integer',
        'from_agent_id' => 'integer',
        'to_agent_id' => 'integer',
        'by_user_id' => 'integer',
    ];
}
