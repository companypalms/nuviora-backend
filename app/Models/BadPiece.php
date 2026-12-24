<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una pieza mala (o en revisión) de una agencia. Las reglas, en App\Services\Inventory\BadPieces. */
class BadPiece extends Model
{
    /** En la agencia, esperando al chofer */
    public const WAITING = 'waiting';
    /** La lleva el chofer */
    public const CARRIED = 'carried';
    /** En «Piezas malas» */
    public const DELIVERED = 'delivered';
    /** En la agencia: el chofer dijo que está buena o que no se la dieron. Decide el dueño */
    public const OWNER = 'owner';
    public const CLOSED = 'closed';

    protected $guarded = ['id'];

    protected $casts = ['handled_at' => 'datetime', 'delivered_at' => 'datetime', 'decided_at' => 'datetime', 'waiting_since' => 'datetime'];

    public function custodyCase(): BelongsTo
    {
        return $this->belongsTo(CustodyCase::class, 'custody_case_id');
    }

    public function item(): string
    {
        return "{$this->product_id}|" . (int) $this->variant_id;
    }
}
