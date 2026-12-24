<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** «Tu entrevista de la mañana» de un día: en qué paso va, lo que contestó el dueño, lo que propuso la IA y lo que gastó. */
class CalendarInterview extends Model
{
    protected $fillable = ['date', 'status', 'step', 'data', 'asks', 'usage', 'finished_at'];

    protected $casts = ['date' => 'date', 'data' => 'array', 'usage' => 'array', 'asks' => 'integer', 'finished_at' => 'datetime'];

    public static function ofDay(string $date): ?self
    {
        return self::whereDate('date', $date)->first();
    }

    /** Lo que eligió ese día como lo más importante, si ya puso la entrevista en su día. */
    public static function chosenOn(string $date): ?string
    {
        $row = self::ofDay($date);

        return $row?->status === 'done' ? ($row->data['saved']['top'] ?? null) : null;
    }
}
