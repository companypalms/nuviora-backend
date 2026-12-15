<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * S7: lo que pasa con un motorizado de la lista: «Pedir permiso» (ask), «Dejar salir hoy» (pass), la pieza que dejó de
 * frenar porque espera al dueño (lapsed) y los cambios de nombre o teléfono (edit). App\Services\Agencies\RiderBrakes.
 */
class AgencyRiderEvent extends Model
{
    protected $fillable = ['agency_rider_id', 'agency_id', 'kind', 'reason', 'user_id', 'pass_date', 'case_id', 'answered_at', 'answered_by', 'data'];

    protected $casts = [
        'answered_at' => 'datetime',
        'data' => 'array',
    ];
}
