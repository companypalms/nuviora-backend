<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class OrderProduct extends Model // 👈 mejor singular
{
    use HasFactory;

    protected $fillable = [
        'order_id',
        'product_id',
        'variant_id',
        'product_number',
        'title',
        'name',
        'showable_name',
        'price',
        'quantity',
        'image',
        'description',
        'size',
        'is_upsell',
        'upsell_user_id',
        'returned_variant_id', // .249: en una orden de cambio, la talla que devuelve el cliente (variant_id es la que se lleva)
    ];

    /**
     * La venta extra (dueño, 15/12/2026, «apruebo todo»): la venta extra que el cliente sumó en el formulario no le cuenta a la
     * vendedora en «con upsell» de Equipo ni en «Upsells por vendedora» de «Mi grupo» (tampoco da el $1 de upsell:
     * CommissionService solo paga uno con quien lo agregó). Se descuenta solo esa línea exacta, la misma que dice «La sumó el
     * cliente en el formulario» (StorefrontOrders::addedByClient: upsell sin quién y del producto que guardó su pedido del
     * formulario). Un upsell de antes sin quién lo agregó sigue contando como siempre. Va dentro de una consulta con
     * order_products como op.
     */
    public const SELLER_UPSELL_SQL = 'op.is_upsell = 1 AND NOT (op.upsell_user_id IS NULL AND EXISTS (SELECT 1 FROM storefront_orders sx'
        . ' WHERE sx.order_id = op.order_id AND sx.extra_product_id = op.product_id))';

    protected static function booted()
    {
        // La variante manda (tarea 4): `size` guarda su nombre para leerlo. Una línea que llega solo con el
        // nombre de la talla se enlaza a la variante del catálogo que se llame así, si existe.
        static::saving(function (OrderProduct $line) {
            if ($line->variant_id && ($line->isDirty('variant_id') || $line->isDirty('product_id'))) {
                $variant = ProductVariant::find($line->variant_id);
                if (!$variant || (int) $variant->product_id !== (int) $line->product_id) {
                    $line->variant_id = null;
                } else {
                    $line->size = $variant->title;
                }
            }
            if (!$line->variant_id && trim((string) $line->size) !== '' && ($line->isDirty('size') || $line->isDirty('product_id'))) {
                $line->variant_id = ProductVariant::where('product_id', $line->product_id)
                    ->where('key', ProductVariant::keyFor($line->size))->value('id');
            }
        });
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function variant()
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    /** .249: en una orden de cambio, la talla que devuelve el cliente. */
    public function returnedVariant()
    {
        return $this->belongsTo(ProductVariant::class, 'returned_variant_id');
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function upsellUser()
    {
        return $this->belongsTo(User::class, 'upsell_user_id');
    }
}
