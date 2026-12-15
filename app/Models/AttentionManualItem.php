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
        'unknown_numbers', 'status', 'owner_text', 'removed_reason', 'decided_by', 'decided_at'];

    protected $casts = ['unknown_numbers' => 'array', 'decided_at' => 'datetime'];

    public function run()
    {
        return $this->belongsTo(AttentionManualRun::class, 'run_id');
    }
}
