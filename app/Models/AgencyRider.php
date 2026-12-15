<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * S6: un motorizado de la lista «Mis motorizados» de una agencia (no tiene cuenta ni contraseña). Solo el nombre (dueño,
 * 15/12/2026: «no es necesario el número de teléfono»): phone y phone_key quedan vacíos y sin uso; las columnas son de la
 * migración .231 y no se borran. Las reglas, en App\Services\Agencies\AgencyRiderList; el freno de la S7, en
 * App\Services\Agencies\RiderBrakes.
 */
class AgencyRider extends Model
{
    protected $fillable = ['agency_id', 'name', 'phone', 'phone_key', 'created_by', 'removed_at', 'removed_by', 'flag', 'flagged_at', 'reviewed_at', 'reviewed_by'];

    protected $casts = [
        'removed_at' => 'datetime',
        'flagged_at' => 'datetime',
        'reviewed_at' => 'datetime',
    ];

    /** Los que siguen en la lista (no los que la agencia quitó). */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('removed_at');
    }
}
