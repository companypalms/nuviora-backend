<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Algo que hay que mirar en un archivo: lo que el editor le avisó a su líder (PieceChecks) o lo que se midió o vio la IA (PieceWatch, con 'code'). */
class CreativePieceAlert extends Model
{
    protected $fillable = ['check_id', 'point', 'origin', 'level', 'editor_reason', 'verdict', 'verdict_by', 'verdict_at', 'code', 'spans', 'data', 'evidence', 'shown_to',
        'late', 'seen_at', 'editor_answer', 'editor_cause', 'answered_at'];

    protected $casts = ['verdict_at' => 'datetime', 'spans' => 'array', 'data' => 'array', 'late' => 'boolean', 'seen_at' => 'datetime', 'answered_at' => 'datetime'];
}
