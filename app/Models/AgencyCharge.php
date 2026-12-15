<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** .206: un descuento a una agencia por un faltante. Las reglas, en App\Services\Inventory\AgencyCharges. */
class AgencyCharge extends Model
{
    protected $fillable = [
        'agency_id', 'custody_case_id', 'product_id', 'variant_id', 'quantity', 'amount_usd', 'description', 'status', 'closure_id',
        'created_by', 'applied_at', 'cancelled_at', 'cancelled_by', 'cancel_reason',
        // CLIENTE (S5): la venta no reportada (delivery_check_id) y lo retenido hasta que el dueño decida (kind hold o release)
        'delivery_check_id', 'kind', 'hold_key', 'released_at', 'released_by', 'settled_at',
    ];

    protected $casts = ['amount_usd' => 'float', 'applied_at' => 'datetime', 'cancelled_at' => 'datetime', 'released_at' => 'datetime', 'settled_at' => 'datetime'];
}
