<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class OrderPayment extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id',
        'method',
        'amount',
        'rate',
        'reference',
        'usd_rate',
        'eur_rate',
        'binance_usd_rate',
        // El formulario en 2 pasos (2A): el teléfono desde donde el cliente hizo el pago móvil
        'payer_phone',
    ];

    /**
     * El formulario en 2 pasos (2A): el teléfono desde donde pagó es un dato personal del cliente. Escondido de entrada en
     * toda respuesta (la agencia, el repartidor, los registros del pedido, Meta, n8n); solo lo muestra Payments\PayerPhone a
     * la vendedora, su líder, el Admin, el Gerente y el Master.
     */
    protected $hidden = ['payer_phone'];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
}
