<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * `.107`: la prioridad, los minutos y el lugar que el dueño le puso a una cosa de su calendario (para todos los días). Sin
 * fila, la cosa usa lo de siempre (Calendar\Rules\DayPlan).
 */
class CalendarItemPlan extends Model
{
    protected $fillable = ['item_key', 'priority', 'minutes', 'rank', 'keep_late', 'updated_by'];

    protected $casts = [
        'minutes' => 'integer',
        'rank' => 'integer',
        'keep_late' => 'boolean', // 24/12/2026: atrasada (o a su hora) se queda en su prioridad
    ];
}
