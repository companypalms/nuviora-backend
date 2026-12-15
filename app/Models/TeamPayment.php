<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Plan «.237» (dinero-13 = calendario-6): lo que el dueño le pagó a una persona del equipo por una semana (vendedora) o una
 * quincena (líder de editores), con «Registrar pago» en «Tu día». Sale de la caja ese día («Pago al equipo (comisiones)») y la
 * ganancia no cambia. earned_usd es lo que el sistema decía que ganó, para comparar. No se borra: se anula con su motivo
 * (Services\Finance\TeamPayments).
 */
class TeamPayment extends Model
{
    public const SELLER_WEEK = 'seller_week';

    public const EDITOR_LEADER = 'editor_leader';

    public const KINDS = [self::SELLER_WEEK, self::EDITOR_LEADER];

    protected $fillable = [
        'kind', 'user_id', 'period_start', 'period_end', 'earned_usd', 'amount', 'currency', 'rate', 'amount_usd', 'paid_at',
        'financial_account_id', 'recorded_by', 'voided_at', 'void_reason', 'voided_by',
    ];

    protected $casts = [
        'period_start' => 'date:Y-m-d',
        'period_end' => 'date:Y-m-d',
        'paid_at' => 'date:Y-m-d',
        'earned_usd' => 'float',
        'amount' => 'float',
        'rate' => 'float',
        'amount_usd' => 'float',
        'voided_at' => 'datetime',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function account()
    {
        return $this->belongsTo(FinancialAccount::class, 'financial_account_id');
    }
}
