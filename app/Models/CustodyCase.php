<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * .202: una pieza (o varias del mismo producto y talla) de un pedido que salió con el motorizado y tiene que volver a la
 * agencia. Las reglas, en App\Services\Inventory\CustodyCases.
 */
class CustodyCase extends Model
{
    protected $fillable = [
        'kind', 'order_id', 'warehouse_id', 'agency_id', 'product_id', 'variant_id', 'quantity', 'quantity_back',
        'quantity_damaged', 'status', 'why', 'left_at', 'due_at', 'overdue_notified_at', 'no_reason', 'no_note', 'answered_at',
        'answered_by', 'extended_until', 'late_at', 'last_reminder_at', 'reminders', 'confirmed_at', 'confirmed_by', 'decision',
        'decided_at', 'decided_by', 'decision_note', 'wait_until', 'unit_cost_usd', 'events',
        'transfer_id', 'purchase_id', // .204: lo que no cuadró al recibir
        'count_id', // .205: lo que faltó en un conteo
        'explanation', // .207: el faltante en palabras simples
        'rider_name', // .224: quién tenía la pieza al abrirse (Agencies\AgencyRiders)
        'agency_rider_id', // S6: el motorizado de la lista «Mis motorizados» (el freno de la S7 lo sigue)
        // Revisión de la .224: lo que el motorizado todavía debe de un pedido que volvió a salir con su pieza sin que la agencia
        // la confirmara (Inventory\CustodyCases::reclaim y settleOwed)
        'owed_qty', 'owed_at', 'owed_state', 'owed_note', 'owed_rider', 'owed_missing_at', 'owed_closed_at', 'owed_closed_by', 'owed_closed_how',
        // P1S2: la «Falta» apartada (P1) y lo que llegó dañado, con su foto (S2)
        'owed_held', 'owed_held_at', 'owed_wait_until', 'damaged_at', 'photo_path', 'photo_at',
        'owed_out_due', 'photo_sha1', // revisión de la P1S2
        'driver_id', // .295: lo que falta y lo llevaba el chofer (sin agencia hasta que decida el dueño)
    ];

    protected $casts = [
        'left_at' => 'datetime',
        'due_at' => 'datetime',
        'overdue_notified_at' => 'datetime',
        'answered_at' => 'datetime',
        'extended_until' => 'datetime',
        'late_at' => 'datetime',
        'last_reminder_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'decided_at' => 'datetime',
        'wait_until' => 'datetime',
        'events' => 'array',
        'unit_cost_usd' => 'float',
        'owed_qty' => 'integer',
        'owed_at' => 'datetime',
        'owed_missing_at' => 'datetime',
        'owed_closed_at' => 'datetime',
        'owed_held' => 'integer',
        'owed_out_due' => 'integer',
        'owed_held_at' => 'datetime',
        'owed_wait_until' => 'datetime',
        'damaged_at' => 'datetime',
        'photo_at' => 'datetime',
    ];

    /** P1S2: la foto no viaja en el JSON (la ruta del archivo es del servidor): solo «tiene foto» (CustodyCases::present). */
    protected $hidden = ['photo_path', 'photo_sha1'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class);
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(User::class, 'agency_id');
    }

    /** Las que todavía faltan por llegar. */
    public function remaining(): int
    {
        return max(0, (int) $this->quantity - (int) $this->quantity_back);
    }
}
