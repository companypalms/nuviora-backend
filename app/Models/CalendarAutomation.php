<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Lo que el dueño contestó de una recomendación de «Qué automatizar», lo que él pidió dejar de hacer y lo que escribió la IA. */
class CalendarAutomation extends Model
{
    protected $fillable = ['key', 'title', 'answer', 'answered_at', 'advice', 'archived_at', 'user_id'];

    protected $casts = ['answered_at' => 'datetime', 'archived_at' => 'datetime', 'advice' => 'array'];
}
