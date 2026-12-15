<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * S10, la pregunta de un número: «¿Cuántas Wake Easy tienes ahora en el estante?» al confirmar una devolución. Lo que respondió
 * la agencia, lo que debería haber (ella no lo ve) y el conteo corto que se abrió si no cuadró. Las reglas, en
 * Inventory\ShelfChecks.
 */
class ShelfCheck extends Model
{
    protected $fillable = [
        'agency_id', 'warehouse_id', 'product_id', 'variant_id', 'case_id', 'reason', 'status', 'answer', 'expected',
        'answered_at', 'answered_by', 'answer_ip', 'count_id', 'note', // revisión de la S10: note = lo que lee el dueño (las dudosas)
    ];

    protected $casts = [
        'agency_id' => 'integer',
        'warehouse_id' => 'integer',
        'product_id' => 'integer',
        'variant_id' => 'integer',
        'case_id' => 'integer',
        'answer' => 'integer',
        'expected' => 'integer',
        'answered_by' => 'integer',
        'count_id' => 'integer',
        'answered_at' => 'datetime',
    ];
}
