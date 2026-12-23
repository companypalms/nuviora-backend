<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Cómo está una landing con campañas prendidas (tienda-11): «up» (abre), «failing» (no abrió en una vuelta: todavía no se
 * avisa), «down» (no abre en dos vueltas seguidas: desde cuándo y por qué), «blocked» (el filtro contra robots de Shopify no
 * deja revisarla, desde failing_since: no se sabe si abre) u «off» (sus anuncios se apagaron: ya no se revisa). La escribe el vigilante cada 10 minutos (Storefront\StoreWatch).
 */
class LandingWatch extends Model
{
    protected $table = 'landing_watch';

    protected $fillable = ['landing_id', 'product_id', 'url', 'domain', 'state', 'failing_since', 'down_since', 'recovered_at', 'last_checked_at',
        'last_ok_at', 'notified_down_at', 'last_error'];

    protected $casts = [
        'failing_since' => 'datetime',
        'down_since' => 'datetime',
        'recovered_at' => 'datetime',
        'last_checked_at' => 'datetime',
        'last_ok_at' => 'datetime',
        'notified_down_at' => 'datetime',
    ];

    public function landing()
    {
        return $this->belongsTo(Landing::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
