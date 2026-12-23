<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** .298: cada paso del viaje: quién lo tocó, cuándo, y si lo hizo el dueño por el chofer. */
class DriverTripEvent extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'on_behalf' => 'boolean',
        'data' => 'array',
        'at' => 'datetime',
        'undone_at' => 'datetime',
    ];
}
