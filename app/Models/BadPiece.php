<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una pieza mala (o en revisión) de una agencia. Las reglas, en App\Services\Inventory\BadPieces. */
class BadPiece extends Model
{
    /** En la agencia, esperando al chofer */
    public const WAITING = 'waiting';
    /** En la agencia: el chofer dice que está buena, o que no se la dieron, y falta lo que dice la agencia */
    public const ASKING = 'asking';
    /** La lleva el chofer */
    public const CARRIED = 'carried';
    /** En «Piezas malas» */
    public const DELIVERED = 'delivered';
    /** En la agencia: el chofer y la agencia no se pusieron de acuerdo. Decide el dueño */
    public const OWNER = 'owner';
    public const CLOSED = 'closed';

    protected $guarded = ['id'];

    protected $casts = ['handled_at' => 'datetime', 'delivered_at' => 'datetime', 'decided_at' => 'datetime', 'waiting_since' => 'datetime',
        'asked_at' => 'datetime', 'answered_at' => 'datetime', 'left_at' => 'datetime'];

    public function custodyCase(): BelongsTo
    {
        return $this->belongsTo(CustodyCase::class, 'custody_case_id');
    }

    /** Una bolsa con cosas que no están en el inventario: se recoge y se deja con las malas, sin mover el stock. */
    public function isBag(): bool
    {
        return (int) $this->product_id === 0;
    }

    public function item(): string
    {
        return "{$this->product_id}|" . (int) $this->variant_id;
    }
}
