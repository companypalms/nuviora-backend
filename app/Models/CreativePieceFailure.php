<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Un punto que no cumplió una pieza devuelta. Quien lo escribe y lo lee es PieceFailures. */
class CreativePieceFailure extends Model
{
    protected $fillable = ['creative_batch_id', 'creative_batch_piece_id', 'delivery_id', 'check_id', 'editor_id', 'kind', 'point', 'ask', 'text', 'by',
        'reviewer_id', 'said', 'note', 'marks', 'leader_missed'];

    protected $casts = ['marks' => 'array', 'leader_missed' => 'boolean'];
}
