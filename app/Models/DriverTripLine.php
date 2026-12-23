<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** .298: un producto (y talla) de un traslado que va en el viaje: lo que decía el plan y lo que el chofer firmó. */
class DriverTripLine extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'planned' => 'integer',
        'taken' => 'integer',
        'left_at' => 'datetime',
        'handed_at' => 'datetime',
    ];

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(InventoryTransfer::class, 'transfer_id');
    }

    /** «producto|talla» (0 sin talla): así pregunta el teléfono, una vez por producto. */
    public function item(): string
    {
        return "{$this->product_id}|" . (int) $this->variant_id;
    }
}
