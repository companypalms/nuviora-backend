<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** `.189`: un problema de Meta que vio la lectura (Alerts\MetaAlerts): abierto hasta que se arregla. */
class MetaAlert extends Model
{
    protected $fillable = [
        'fingerprint', 'kind', 'level', 'meta_connection_id', 'meta_ad_account_id', 'target_meta_id', 'campaign_meta_id', 'name',
        'reason', 'opened_at', 'closed_at', 'notified_open_at', 'notified_close_at',
    ];

    protected $casts = [
        'opened_at' => 'datetime',
        'closed_at' => 'datetime',
        'notified_open_at' => 'datetime',
        'notified_close_at' => 'datetime',
    ];

    public function account()
    {
        return $this->belongsTo(MetaAdAccount::class, 'meta_ad_account_id');
    }

    public function connection()
    {
        return $this->belongsTo(MetaConnection::class, 'meta_connection_id');
    }
}
