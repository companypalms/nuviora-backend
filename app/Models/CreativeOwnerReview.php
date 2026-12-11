<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * `.219`: lo que opinó el dueño de un batch que llegó a la banca: aprobado o devuelto al líder, y pieza por pieza los
 * motivos, la nota, los segundos marcados y la nota de voz. Cada nota dice para quién es (los dos, el líder o el editor).
 */
class CreativeOwnerReview extends Model
{
    protected $fillable = ['creative_batch_id', 'version', 'verdict', 'pieces', 'note', 'note_for', 'voice_file_id', 'voice_for', 'reviewed_by'];

    protected $casts = [
        'pieces' => 'array',
    ];

    public function batch()
    {
        return $this->belongsTo(CreativeBatch::class, 'creative_batch_id');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
