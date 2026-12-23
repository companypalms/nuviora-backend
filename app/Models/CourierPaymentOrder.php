<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Una guía de un pago a MRW o a Zoom, con lo que se pagó por ella. active_order_id es el pedido mientras el pago vale, y no se puede
 * repetir; al anular queda vacío y el pedido se puede pagar otra vez.
 */
class CourierPaymentOrder extends Model
{
    protected $fillable = ['courier_payment_id', 'order_id', 'active_order_id', 'guide_number', 'usd'];

    protected $casts = [
        'order_id' => 'integer',
        'active_order_id' => 'integer',
        'usd' => 'float',
    ];
}
