<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * `.164`: un pedido que entró por nuestro formulario de la tienda. Su id es el número del pedido (WEB-12); guarda lo que
 * vio el cliente (oferta, Bs y tasa), de dónde vino y lo que necesita la API de conversiones de Meta (el mismo event_id del
 * píxel, para que no se cuente doble). Nunca guarda la clave de Meta.
 *
 * `.223`: también la Binance del sistema del momento del pedido (system_rate), para compararla con la tasa de la landing; y
 * por qué Meta no recibió el "pedido hecho" (placed_capi_error).
 *
 * `.234` (dueño, 14/12/2026: «Que no se entregue sin mi aprobación»; 15/12/2026: «Solo yo… soy el único que tiene ese
 * poder»): rate_approved_at y rate_approved_by, cuándo y quién aprobó el pago con la tasa que se alejó (Storefront\PrepaidState).
 *
 * La venta extra (dueño, 15/12/2026, «apruebo todo»): si el cliente la sumó en el formulario, cuál (extra_product_id), cuántas
 * (extra_units) y por cuánto (extra_usd, ya en total_usd).
 *
 * El formulario sin terminar (5A, dueño 15/12/2026): el borrador con el que volvió el cliente (draft_id), si vino con su código.
 *
 * El chat en las landings (paso 2, dueño 15/12/2026): de qué lado de «¿Vende más con el chat?» venía la visita (chat_group: on,
 * off o vacío) y si ese visitante tuvo al menos una respuesta del chat en ese producto (chat_used).
 *
 * El Purchase al validar el pago (dueño, 28/12/2026): purchase_receipt (waiting, released o vacío; Storefront\PurchaseRelease).
 */
class StorefrontOrder extends Model
{
    protected $fillable = ['order_id', 'product_id', 'offer_id', 'variant_id', 'units', 'phone_last10', 'city_id', 'total_usd', 'total_bs',
        'rate', 'express_fee', 'event_id', 'visitor_id', 'landing_url', 'referrer', 'page_url', 'fbp', 'fbc', 'ip', 'user_agent',
        'capi_status', 'capi_error', 'whatsapp_opened_at', 'payment', 'purchase_mode', 'placed_capi_status', 'purchase_sent_at', 'after_hours',
        'ack_sent_at', 'confirm_due_at', 'confirm_sent_at', 'confirm_status', 'system_rate', 'placed_capi_error',
        'extra_product_id', 'extra_units', 'extra_usd', 'draft_id', 'chat_group', 'chat_used', 'purchase_receipt'];

    protected $casts = ['total_usd' => 'float', 'total_bs' => 'integer', 'rate' => 'float', 'express_fee' => 'float', 'units' => 'integer',
        'whatsapp_opened_at' => 'datetime', 'purchase_sent_at' => 'datetime', 'after_hours' => 'boolean', 'ack_sent_at' => 'datetime',
        'confirm_due_at' => 'datetime', 'confirm_sent_at' => 'datetime', 'system_rate' => 'float',
        // .234 (dueño, 14/12 y 15/12/2026): cuándo el Admin aprobó el pago con la tasa que se alejó («Aprobar el pago»)
        'rate_approved_at' => 'datetime', 'rate_approved_by' => 'integer',
        // la venta extra que sumó el cliente
        'extra_product_id' => 'integer', 'extra_units' => 'integer', 'extra_usd' => 'float', 'draft_id' => 'integer',
        // el chat en las landings (paso 2): de qué lado de «¿Vende más con el chat?» venía y si habló con el chat
        'chat_used' => 'boolean'];

    /** `.168`: las formas de pago del formulario. */
    public const COD = 'cod';
    public const PREPAID = 'pago_movil';
    public const ADVISOR = 'asesora';

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** El formulario sin terminar: el borrador con el que volvió (null si no vino con su código). */
    public function draft(): BelongsTo
    {
        return $this->belongsTo(StorefrontDraft::class, 'draft_id');
    }
}
