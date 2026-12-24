<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Lo que escribió la IA para «Tu asistente» un día: la frase y el porqué de lo primero. */
class CalendarAdvice extends Model
{
    protected $table = 'calendar_advices';

    protected $fillable = ['date', 'first_id', 'mind', 'why', 'tries', 'asked_at', 'model', 'tokens_in', 'tokens_out'];

    protected $casts = ['date' => 'date', 'asked_at' => 'datetime'];
}
