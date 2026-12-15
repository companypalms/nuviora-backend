<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Una lectura del «Manual de atención»: el dueño tocó «Leer 30 conversaciones» (las reglas, en
 * App\Services\Attention\ManualWriter). Nunca guarda el texto de una conversación.
 */
class AttentionManualRun extends Model
{
    public const QUEUED = 'queued';
    public const READING = 'reading';
    public const DONE = 'done';
    public const EXAMPLE = 'example';
    public const FAILED = 'failed';

    /** Las que todavía no terminaron. */
    public const OPEN = [self::QUEUED, self::READING];

    protected $fillable = ['requested_by', 'status', 'example', 'wanted', 'read_count', 'skipped', 'delivered', 'cancelled', 'sample',
        'client_ids', 'findings', 'model', 'tokens_in', 'tokens_out', 'note', 'error', 'started_at', 'finished_at'];

    protected $casts = ['example' => 'boolean', 'sample' => 'array', 'client_ids' => 'array', 'findings' => 'array',
        'started_at' => 'datetime', 'finished_at' => 'datetime'];

    public function items()
    {
        return $this->hasMany(AttentionManualItem::class, 'run_id');
    }
}
