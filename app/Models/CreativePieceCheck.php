<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Un archivo de una pieza: el borrador (lo que el editor subió y eligió antes de entregar) y, con 'delivered_at', lo que
 * entregó. Quien lo escribe y lo lee es PieceDrafts.
 */
class CreativePieceCheck extends Model
{
    protected $fillable = ['creative_batch_piece_id', 'stored_file_id', 'link', 'version', 'editor_id', 'kind', 'asked', 'points', 'answers', 'delivered_at',
        'reviewer_seen_pct', 'reviewer_seen_at', 'reviewer_seen_by_hand', 'aida', 'seen_pct', 'seen_by_hand', 'short'];

    protected $casts = ['answers' => 'array', 'asked' => 'array', 'points' => 'array', 'version' => 'integer', 'delivered_at' => 'datetime', 'reviewer_seen_at' => 'datetime', 'reviewer_seen_by_hand' => 'boolean',
        'aida' => 'array', 'seen_by_hand' => 'boolean', 'short' => 'boolean'];
}
