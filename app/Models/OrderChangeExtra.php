<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class OrderChangeExtra extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_id',
        'change_payment_details',
        'change_receipt',
        'change_approved_by',
        'change_approved_at',
        'change_approved_signature',
        // Plan «.237» (dinero-9): la cuenta de la caja de donde salió el vuelto de la empresa (la elige el Admin en «Vueltos sin
        // cuenta») y, en bolívares, los Bs que salieron (fijos)
        'change_financial_account_id',
        'change_paid_ves',
    ];

    protected $casts = [
        'change_payment_details' => 'array',
        'change_approved_at' => 'datetime',
        'change_paid_ves' => 'float',
    ];

    public function approver()
    {
        return $this->belongsTo(User::class, 'change_approved_by');
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
}
