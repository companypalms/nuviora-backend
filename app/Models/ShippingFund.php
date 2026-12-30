<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** El fondo de envíos de una agencia (Finance\ShippingFunds es quien lo escribe). */
class ShippingFund extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['started_on' => 'date:Y-m-d', 'min_ves' => 'float', 'low_alerted_at' => 'datetime'];

    public function agency()
    {
        return $this->belongsTo(User::class, 'agency_id');
    }

    public function account()
    {
        return $this->belongsTo(FinancialAccount::class, 'financial_account_id');
    }

    public function topups()
    {
        return $this->hasMany(ShippingFundTopup::class);
    }

    public function guides()
    {
        return $this->hasMany(ShippingFundGuide::class);
    }
}
