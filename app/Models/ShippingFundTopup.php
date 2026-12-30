<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Una carga al fondo de envíos: el pago móvil del dueño. Su captura está en el movimiento de caja. No se borra: se anula. */
class ShippingFundTopup extends Model
{
    public const RECEIVED = 'received'; // la agencia dijo «Me llegó»
    public const MISSING = 'missing';   // «No me llegó»

    protected $guarded = ['id'];

    protected $casts = ['amount' => 'float', 'paid_on' => 'date:Y-m-d', 'answered_at' => 'datetime', 'voided_at' => 'datetime'];

    public function fund()
    {
        return $this->belongsTo(ShippingFund::class, 'shipping_fund_id');
    }

    public function movement()
    {
        return $this->belongsTo(CashMovement::class, 'cash_movement_id');
    }
}
