<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un pago de honorarios a un rider por un día de trabajo (§18.5), con las carreras que cubre. Plan «.237» (dinero-13): sale
 * de la caja cuando el Admin dice de qué cuenta salió (financial_account_id; en bolívares, con los Bs fijos en paid_ves).
 */
class RiderPayout extends Model
{
    public $timestamps = false;

    protected $fillable = ['rider_id', 'center_id', 'pay_date', 'amount_usd', 'method', 'paid_by', 'paid_at', 'note', 'details', 'created_at',
        'financial_account_id', 'paid_ves'];

    protected $casts = [
        'pay_date' => 'date',
        'amount_usd' => 'float',
        'paid_at' => 'datetime',
        'details' => 'array',
        'created_at' => 'datetime',
        'paid_ves' => 'float',
    ];

    public function payer()
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function rider()
    {
        return $this->belongsTo(User::class, 'rider_id');
    }

    public function center()
    {
        return $this->belongsTo(LogisticsCenter::class, 'center_id');
    }

    public function account()
    {
        return $this->belongsTo(FinancialAccount::class, 'financial_account_id');
    }
}
