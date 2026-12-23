<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Algo que hay que mirar en un archivo entregado. Hoy, lo que el editor le avisó a su líder (PieceChecks). */
class CreativePieceAlert extends Model
{
    protected $fillable = ['check_id', 'point', 'origin', 'level', 'editor_reason', 'verdict', 'verdict_by', 'verdict_at'];

    protected $casts = ['verdict_at' => 'datetime'];
}
