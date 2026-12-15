<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * CLIENTE (S4 + S5): «¿Te lo entregaron?» de una salida de un pedido que se canceló o se rechazó. Las reglas, en
 * App\Services\Clients\DeliveryQuestion (la pregunta y la respuesta) y App\Services\Clients\UnreportedSales (lo que decide
 * el dueño).
 */
class DeliveryCheck extends Model
{
    protected $fillable = [
        'order_id', 'agency_id', 'agent_id', 'rider_name', 'trigger', 'left_at', 'triggered_at', 'due_at', 'phone', 'status',
        'skip_reason', 'waited_at', 'message_id', 'wa_id', 'sent_at', 'answer', 'answered_at', 'answer_message_id',
        'client_wrote_at', 'alarm_at', 'thanks_status', 'thanks_error', 'thanks_message_id', 'leader_done_at', 'leader_done_by',
        'leader_finding', 'leader_note', 'decision', 'decided_at', 'decided_by', 'decision_note', 'wait_until', 'charge_id',
        'voided_trips',
    ];

    protected $casts = [
        'left_at' => 'datetime',
        'triggered_at' => 'datetime',
        'due_at' => 'datetime',
        'waited_at' => 'datetime',
        'sent_at' => 'datetime',
        'answered_at' => 'datetime',
        'client_wrote_at' => 'datetime',
        'alarm_at' => 'datetime',
        'leader_done_at' => 'datetime',
        'decided_at' => 'datetime',
        'wait_until' => 'datetime',
        'voided_trips' => 'array',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
}
