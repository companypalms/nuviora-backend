<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un dominio de la tienda y cuándo vence (tienda-11), leído cada mañana en el registro público (Storefront\StoreDomains), con
 * los avisos ya dados por fecha de vencimiento ({"2027-01-13": {"30": "2026-12-14"}}) o el de «sin fecha» ({"unknown": …}).
 */
class StoreDomain extends Model
{
    protected $fillable = ['domain', 'expires_on', 'checked_at', 'last_error', 'last_seen_at', 'reminded'];

    protected $casts = [
        'expires_on' => 'date:Y-m-d',
        'checked_at' => 'datetime',
        'last_seen_at' => 'datetime',
        'reminded' => 'array',
    ];
}
