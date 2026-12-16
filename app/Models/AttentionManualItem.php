<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Un tema del «Manual de atención», escrito por la IA y aprobado, corregido o quitado por el dueño. Nunca se borra. */
class AttentionManualItem extends Model
{
    public const PENDING = 'pending';
    public const APPROVED = 'approved';
    public const CORRECTED = 'corrected';
    public const REMOVED = 'removed';

    /** Los 4 grupos de la pantalla, en su orden. */
    public const KINDS = ['question', 'objection', 'closing', 'call'];

    protected $fillable = ['run_id', 'kind', 'product_id', 'topic', 'client_says', 'answer', 'seen', 'seen_delivered', 'seen_cancelled', 'warning',
        'unknown_numbers', 'status', 'owner_text', 'removed_reason', 'decided_by', 'decided_at', 'auto_reply', 'auto_reply_by', 'auto_reply_at',
        'always', 'always_by', 'always_at', 'always_baseline', 'always_brake_at', 'always_brake'];

    /**
     * Etapas D y E: solo estos grupos traen una respuesta para el cliente (los otros dos son consejos para la vendedora). always
     * (etapa E): «La IA lo atiende siempre», con lo medido antes de prenderlo y el último freno (AlwaysAttendant).
     */
    public const AUTO_KINDS = ['question', 'objection'];

    protected $casts = ['unknown_numbers' => 'array', 'decided_at' => 'datetime', 'auto_reply' => 'boolean', 'auto_reply_at' => 'datetime',
        'always' => 'boolean', 'always_at' => 'datetime', 'always_baseline' => 'array', 'always_brake_at' => 'datetime', 'always_brake' => 'array'];

    public function run()
    {
        return $this->belongsTo(AttentionManualRun::class, 'run_id');
    }
}
