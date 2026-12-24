<?php

namespace App\Models;

use App\Services\Meta\Queue\QueueRules;
use Illuminate\Database\Eloquent\Model;

/**
 * Una pieza de un encargo (un anuncio de Meta): qué cambia en ella y, al aprobar, su número C####. Al entregar guarda el
 * enlace de Drive y el hook de la última entrega (paso 5a).
 */
class CreativeBatchPiece extends Model
{
    protected $fillable = ['creative_batch_id', 'number', 'position', 'change', 'format', 'link', 'hook',
        // .81: qué prueba, el formato que prueba, su hipótesis, por qué ese formato y, al terminar el test, si ganó
        'test', 'style', 'hypothesis', 'reason', 'result', 'result_at'];

    /**
     * El formato que se pidió queda guardado aparte al crear la pieza: 'style' pasa a ser el que entregó el editor (`.133`) y, sin
     * esto, se perdía lo que se había pedido.
     */
    protected static function booted(): void
    {
        static::creating(function (CreativeBatchPiece $p) {
            if ($p->style !== null && $p->asked_style === null) {
                $p->asked_style = $p->style;
            }
        });
    }

    protected $casts = ['result_at' => 'datetime', 'idea_reference_ids' => 'array', 'bofu_at' => 'datetime'];

    public function batch()
    {
        return $this->belongsTo(CreativeBatch::class, 'creative_batch_id');
    }

    /** `.92`: la referencia de la biblioteca de la que salió (si salió de una). */
    public function sourceReference()
    {
        return $this->belongsTo(CreativeReference::class, 'source_reference_id');
    }

    /** "C0457", o null si todavía no se aprobó. */
    public function code(): ?string
    {
        return $this->number !== null ? QueueRules::pieceCode($this->number) : null;
    }
}
