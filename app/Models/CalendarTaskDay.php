<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Una tarea que se repite y salió por hacer ese día; closed_at = cuándo quedó resuelta (null: no se hizo). «Qué automatizar». */
class CalendarTaskDay extends Model
{
    protected $fillable = ['item_key', 'date', 'closed_at'];

    protected $casts = ['date' => 'date:Y-m-d', 'closed_at' => 'datetime'];
}
