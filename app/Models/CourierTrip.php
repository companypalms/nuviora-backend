<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Un viaje de encomiendas de una agencia a MRW o a Zoom. Ver App\Services\Agencies\CourierTrips. */
class CourierTrip extends Model
{
    protected $fillable = ['agency_id', 'trip_date', 'company', 'extra', 'allowed_by', 'rider_name', 'agency_rider_id', 'left_at', 'left_by', 'order_ids'];

    protected $casts = ['trip_date' => 'date:Y-m-d', 'extra' => 'integer', 'agency_rider_id' => 'integer', 'left_at' => 'datetime', 'order_ids' => 'array'];
}
