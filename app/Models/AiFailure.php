<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Plan `.226` (dinero-3 = ia-2): una llamada a OpenAI que volvió con error o sin conexión. La anota Ai\AiHealth; la lee «Tu
 * día» («La IA falló N veces hoy»). Solo el mensaje de error de OpenAI, nunca lo que se le mandó.
 */
class AiFailure extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['area', 'place', 'status', 'message'];

    protected $casts = ['status' => 'integer'];
}
