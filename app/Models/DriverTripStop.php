<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** .298: una parada del viaje del chofer. */
class DriverTripStop extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'arrived_at' => 'datetime',
        'recounted_at' => 'datetime',
        'acked_at' => 'datetime',
        'claimed_at' => 'datetime',
        'done_at' => 'datetime',
        'asked_at' => 'datetime',
        'answered_at' => 'datetime',
        'answer_counts' => 'array',
    ];

    public function trip(): BelongsTo
    {
        return $this->belongsTo(DriverTrip::class, 'trip_id');
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }
}
