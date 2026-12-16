<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * La venta extra de un producto en nuestro formulario de la tienda (dueño, 15/12/2026, «apruebo todo»): otro producto que el
 * cliente suma en una casilla antes del resumen, con su descuento: «(OPCIONAL) AGREGA 1 TOALLA CON 20 % DE DESCUENTO por solo
 * Bs …». Una por producto, sin tallas, nunca por debajo de lo que costó. Nace apagada (is_active). El precio sale de unidades ×
 * precio × (1 − %), como el de las ofertas, así sigue solo al precio del producto.
 */
class StorefrontExtra extends Model
{
    protected $fillable = ['product_id', 'extra_product_id', 'units', 'discount_pct', 'title', 'is_active'];

    protected $casts = ['product_id' => 'integer', 'extra_product_id' => 'integer', 'units' => 'integer', 'discount_pct' => 'float', 'is_active' => 'boolean'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function extraProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'extra_product_id');
    }
}
