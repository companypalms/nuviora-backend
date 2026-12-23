<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** .295: un viaje del chofer entre ciudades. Las reglas, en App\Services\Inventory\DriverTrips. */
class DriverTrip extends Model
{
    public const PLANNED = 'planned';
    public const ACTIVE = 'active';
    public const DONE = 'done';
    public const CANCELLED = 'cancelled';

    /** Los que todavía mandan sobre sus traslados */
    public const OPEN = [self::PLANNED, self::ACTIVE];

    protected $guarded = ['id'];

    protected $casts = [
        'trip_date' => 'date',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function stops(): HasMany
    {
        return $this->hasMany(DriverTripStop::class, 'trip_id')->orderBy('position');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(DriverTripLine::class, 'trip_id')->orderBy('id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(DriverTripEvent::class, 'trip_id')->orderBy('id');
    }
}
