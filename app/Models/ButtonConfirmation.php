<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * La IA como primera línea, etapa B «Confirmar con el botón»: lo que hizo el sistema con un pedido cuyo cliente tocó
 * «Sí, confirmar pedido». Las reglas, en App\Services\Attention\ConfirmByButton.
 */
class ButtonConfirmation extends Model
{
    public const WAITING_PAY = 'waiting_pay';
    public const WAITING_LOCATION = 'waiting_location';
    public const READY = 'ready';
    public const DONE = 'done';
    public const SELLER = 'seller';
    public const SKIPPED = 'skipped';

    /** Las que todavía son de «Atención automática». */
    public const ACTIVE = [self::WAITING_PAY, self::WAITING_LOCATION, self::READY];

    protected $fillable = [
        'order_id', 'client_id', 'phone', 'status', 'reason', 'from_agent_id', 'to_agent_id', 'tap_message_id', 'confirmation_message_id',
        'pay_wa_id', 'pay_method', 'pay_answered_at', 'location_asked_at', 'location_at', 'due_at', 'done_at', 'handed_at',
    ];

    protected $casts = [
        'pay_answered_at' => 'datetime',
        'location_asked_at' => 'datetime',
        'location_at' => 'datetime',
        'due_at' => 'datetime',
        'done_at' => 'datetime',
        'handed_at' => 'datetime',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }
}
