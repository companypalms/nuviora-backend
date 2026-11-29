<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** `.190`: un cambio que el dueño aprobó y el sistema hizo en Meta (Apply\MetaApply). */
class MetaAction extends Model
{
    protected $fillable = [
        'meta_analysis_id', 'mission_key', 'kind', 'campaign_meta_id', 'meta_ad_account_id', 'before', 'after', 'status', 'error',
        'simulated', 'requested_by', 'finished_at',
    ];

    protected $casts = [
        'before' => 'array',
        'after' => 'array',
        'simulated' => 'boolean',
        'finished_at' => 'datetime',
    ];

    public function analysis()
    {
        return $this->belongsTo(MetaAnalysis::class, 'meta_analysis_id');
    }

    public function account()
    {
        return $this->belongsTo(MetaAdAccount::class, 'meta_ad_account_id');
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
