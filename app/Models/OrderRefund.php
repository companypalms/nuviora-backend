<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Reembolso de una orden entregada (tarea 3b, Fran §7). Ver App\Http\Controllers\OrderRefundController. */
class OrderRefund extends Model
{
    public const METHODS = ['Pago móvil', 'Transferencia', 'Zelle', 'Binance', 'Efectivo', 'Otro'];

    protected $fillable = ['order_id', 'amount_usd', 'method', 'financial_account_id', 'amount', 'currency', 'rate', 'refunded_at', 'notes', 'receipt_path', 'user_id',
        'reason']; // plan «.238»: por qué devuelve el cliente (App\Constants\ReturnReasons)

    /** §77: el método del reembolso y el método del Módulo 1 por el que sale (para saber de qué cuenta de la caja). */
    public const METHOD_KIND = ['Pago móvil' => 'pago_movil', 'Transferencia' => 'transferencia', 'Zelle' => 'zelle', 'Binance' => 'binance'];

    protected $casts = [
        'amount_usd' => 'float',
        'refunded_at' => 'date:Y-m-d',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function toPayload(): array
    {
        return [
            'id' => $this->id,
            'order_id' => $this->order_id,
            'order_name' => $this->order?->name,
            'amount_usd' => $this->amount_usd,
            'method' => $this->method,
            'refunded_at' => $this->refunded_at?->toDateString(),
            'notes' => $this->notes,
            // plan «.238»: el motivo (null en los de antes)
            'reason' => $this->reason,
            'reason_label' => \App\Constants\ReturnReasons::label($this->reason),
            'has_receipt' => (bool) $this->receipt_path,
            'user_name' => $this->user?->names,
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
