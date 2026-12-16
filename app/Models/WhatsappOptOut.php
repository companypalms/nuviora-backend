<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * El formulario sin terminar (5B, dueño 15/12/2026): un teléfono que no quiere más estos mensajes («No, gracias» o el marketing
 * bloqueado en WhatsApp, el error 131050 de Meta). Solo sus últimos 10 dígitos. Lo lleva Services\Storefront\AbandonedMessages.
 */
class WhatsappOptOut extends Model
{
    public const UPDATED_AT = null;

    public const BUTTON = 'boton';

    public const META_131050 = 'meta_131050';

    protected $fillable = ['phone_last10', 'source', 'draft_id', 'created_at'];

    protected $casts = ['draft_id' => 'integer', 'created_at' => 'datetime'];
}
