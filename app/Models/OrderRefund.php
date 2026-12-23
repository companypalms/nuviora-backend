<?php

namespace App\Models;

use App\Support\SchemaCheck;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Reembolso de una orden entregada (tarea 3b, Fran §7) o, desde el 23/12/2026, de una pagada que no se entregó (UndeliveredRefunds). Ver App\Http\Controllers\OrderRefundController. */
class OrderRefund extends Model
{
    public const METHODS = ['Pago móvil', 'Transferencia', 'Zelle', 'Binance', 'Efectivo', 'Otro'];

    protected $fillable = ['order_id', 'amount_usd', 'method', 'financial_account_id', 'amount', 'currency', 'rate', 'refunded_at', 'notes', 'receipt_path', 'user_id',
        'voided_at', 'voided_by', 'void_reason',
        'reason']; // .249: por qué devuelve el cliente (App\Constants\ReturnReasons)

    /** §77: el método del reembolso y el método del Módulo 1 por el que sale (para saber de qué cuenta de la caja). */
    public const METHOD_KIND = ['Pago móvil' => 'pago_movil', 'Transferencia' => 'transferencia', 'Zelle' => 'zelle', 'Binance' => 'binance'];

    protected $casts = [
        'amount_usd' => 'float',
        'refunded_at' => 'date:Y-m-d',
        'voided_at' => 'datetime',
    ];

    /** Las que no se anularon (solo se anulan las de un pedido que no se entregó). */
    public function scopeAlive(Builder $query): Builder
    {
        return SchemaCheck::hasColumn('order_refunds', 'voided_at') ? $query->whereNull($query->qualifyColumn('voided_at')) : $query;
    }

    public function voider()
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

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
            // .249: el motivo (null en los de antes)
            'reason' => $this->reason,
            'reason_label' => \App\Constants\ReturnReasons::label($this->reason),
            'undelivered' => $this->reason === \App\Constants\ReturnReasons::UNDELIVERED,
            'amount_bs' => $this->currency === 'VES' ? (float) $this->amount : null,
            'voided_at' => $this->voided_at?->toDateTimeString(),
            'void_reason' => $this->void_reason,
            'voided_by' => $this->voided_at ? $this->voider?->names : null,
            'has_receipt' => (bool) $this->receipt_path,
            'user_name' => $this->user?->names,
            'created_at' => $this->created_at?->toDateTimeString(),
        ];
    }
}
