<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * La solicitud de rechazo del Master («Por aprobar rechazo»): el Admin o el Gerente la aprueban (el pedido pasa a «Rechazado»)
 * o la niegan (vuelve a «Confirmado»). panel-y-reportes-12: lleva el motivo de la lista (reason, Orders\Rejections) y la
 * nota (request_note), que pasan al pedido al aprobarse.
 */
class OrderRejectionReview extends Model
{
    protected $fillable = [
        'order_id',
        'user_id',
        'status',
        'request_note',
        'response_note',
        'reason',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** panel-y-reportes-12: sin ella, aprobar o negar fallaba («Attempt to assign property on null»). */
    public function order()
    {
        return $this->belongsTo(Order::class);
    }
}
