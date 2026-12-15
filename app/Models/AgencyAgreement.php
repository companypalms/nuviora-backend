<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * S3: la respuesta de una agencia al acuerdo («Acepto», «Lo hablo con el dueño» o «Aceptado por teléfono» del dueño), con
 * quién, cuándo y una copia del texto. App\Services\Agencies\AgencyAgreements.
 */
class AgencyAgreement extends Model
{
    protected $fillable = ['agency_id', 'version', 'answer', 'name', 'note', 'user_id', 'text', 'answered_at'];

    protected $casts = [
        'answered_at' => 'datetime',
    ];
}
