<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Lo que cobró MRW o Zoom por una encomienda: lo leído de la foto de la guía, o lo que corrigió el Admin o el Gerente. Solo lo
 * escribe App\Services\Finance\CourierCosts. No es una relación de Order a propósito: así ningún pedido que se manda entero (a la
 * agencia, a la vendedora, a n8n) se lleva un costo.
 */
class OrderCourierCost extends Model
{
    public const PENDING = 'pending'; // la IA la está leyendo
    public const READ = 'read';       // vale lo leído
    public const REVIEW = 'review';   // «Por revisar»: cuenta el promedio
    public const ERROR = 'error';     // la IA falló: cuenta el promedio
    public const OFF = 'off';         // sin clave de OpenAI: cuenta el promedio

    protected $guarded = ['id'];

    protected $casts = [
        'amount' => 'float',
        'rate' => 'float',
        'amount_usd' => 'float',
        'estimates' => 'array',
        'dated' => 'array',
        'reasons' => 'array',
        'read' => 'array',
        'replaced' => 'array', // las guías que tuvo antes ese pedido
        'pay_skip' => 'array', // su pago no se registra solo, mientras no cambie (CourierAutoPay)
        'read_at' => 'datetime',
        'corrected_at' => 'datetime',
    ];

    public function corrector()
    {
        return $this->belongsTo(User::class, 'corrected_by');
    }
}
