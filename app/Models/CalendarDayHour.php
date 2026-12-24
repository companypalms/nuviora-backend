<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** La hora, los minutos y la alarma que una cosa del calendario tiene un solo día, y si se pasó a otro día (moved). */
class CalendarDayHour extends Model
{
    protected $fillable = ['item_key', 'occurs_on', 'date', 'moved', 'start', 'minutes', 'alarm', 'updated_by'];

    protected $casts = [
        'occurs_on' => 'date:Y-m-d',
        'date' => 'date:Y-m-d',
        'moved' => 'boolean',
        'start' => 'integer',
        'minutes' => 'integer',
    ];
}
