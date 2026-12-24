<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** La prioridad y el lugar que una cosa del calendario tiene «solo hoy» (la de siempre está en CalendarItemPlan). */
class CalendarDayPlan extends Model
{
    protected $fillable = ['date', 'item_key', 'occurs_on', 'priority', 'rank', 'updated_by'];

    protected $casts = [
        'date' => 'date:Y-m-d',
        'occurs_on' => 'date:Y-m-d',
        'rank' => 'integer',
    ];
}
