<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** CLIENTE (S9): el aviso «Antes de recibir» al cliente que paga por pago móvil. Las reglas, en App\Services\Clients\PayNotices. */
class PayNotice extends Model
{
    protected $fillable = ['order_id', 'payment_account_id', 'status', 'reason', 'message_id', 'amount_bs', 'sent_at'];

    protected $casts = ['amount_bs' => 'float', 'sent_at' => 'datetime'];
}
