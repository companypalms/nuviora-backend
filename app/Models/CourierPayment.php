<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Lo que se le pagó a MRW o a Zoom por las guías de un día («Pagado a MRW y Zoom», en Finanzas › «Caja»). Sale de la caja y la
 * ganancia no cambia: cada pedido ya resta su envío. No se borra: se anula con su motivo (Services\Finance\CourierPayments).
 */
class CourierPayment extends Model
{
    protected $fillable = [
        'company', 'guide_day', 'guides_count', 'amount', 'currency', 'rate', 'amount_usd', 'paid_at', 'financial_account_id', 'recorded_by',
        'voided_at', 'void_reason', 'voided_by', 'automatic',
    ];

    protected $casts = [
        'guide_day' => 'date:Y-m-d',
        'paid_at' => 'date:Y-m-d',
        'guides_count' => 'integer',
        'amount' => 'float',
        'rate' => 'float',
        'amount_usd' => 'float',
        'voided_at' => 'datetime',
        'automatic' => 'boolean', // lo registró el sistema (Services\Finance\CourierAutoPay)
    ];

    public function account()
    {
        return $this->belongsTo(FinancialAccount::class, 'financial_account_id');
    }

    public function lines()
    {
        return $this->hasMany(CourierPaymentOrder::class);
    }
}
