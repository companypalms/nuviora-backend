<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** La hora, los minutos, la prioridad y la alarma de una cosa del calendario: siempre (weekday 0) o un día de la semana (1 a 7). */
class CalendarHour extends Model
{
    protected $fillable = ['item_key', 'weekday', 'start', 'minutes', 'priority', 'alarm', 'venezuela', 'updated_by'];

    protected $casts = ['weekday' => 'integer', 'start' => 'integer', 'minutes' => 'integer', 'venezuela' => 'boolean'];
}
