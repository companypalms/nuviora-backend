<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * `.224` (meta-ads-3): el pedido urgente de la escalera de una campaña (Services\Meta\Queue\BatchAsks). 'asked': el batch que
 * lo cubre ya está en la cola del líder desde asked_on; 'blocked': no se pudo pedir (blocked_reason), visto así por última vez
 * el blocked_on y sin interrupción desde blocked_since. closed_on: su batch entró a la campaña, la campaña se pausó o volvió a
 * vender debajo del BE.
 */
class MetaBatchAsk extends Model
{
    protected $fillable = ['product_id', 'campaign_meta_id', 'city', 'status', 'creative_batch_id', 'asked_on', 'blocked_reason', 'blocked_on',
        'blocked_since', 'closed_on'];

    protected $casts = [
        'asked_on' => 'date:Y-m-d',
        'blocked_on' => 'date:Y-m-d',
        'blocked_since' => 'date:Y-m-d',
        'closed_on' => 'date:Y-m-d',
    ];
}
