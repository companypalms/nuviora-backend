<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Una guía que sale del fondo de envíos. Al guardarse mueve la caja (FinanceTriggers). No se borra: se anula y nace otra. */
class ShippingFundGuide extends Model
{
    public const CHARGED = 'charged'; // descontada (en 0, no hubo nada que descontar)
    public const READING = 'reading'; // la IA la está leyendo
    public const REVIEW = 'review';   // la tiene que mirar el dueño
    public const COLLECT = 'collect'; // de cobro a destino: no se descuenta

    protected $guarded = ['id'];

    protected $casts = ['guide_day' => 'date:Y-m-d', 'moment' => 'datetime', 'amount' => 'float', 'rate' => 'float', 'amount_usd' => 'float',
        'corrected' => 'boolean', 'previous_amount' => 'float', 'voided_at' => 'datetime'];

    public function fund()
    {
        return $this->belongsTo(ShippingFund::class, 'shipping_fund_id');
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
}
