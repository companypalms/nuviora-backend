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
        'reviewer_seen_pct', 'reviewer_seen_at', 'reviewer_seen_by_hand', 'aida', 'seen_pct', 'seen_by_hand', 'short', 'measure_status', 'measures', 'file_hash', 'measured_at',
        'ai_status', 'ai_usage', 'ai_at', 'ai_stage', 'ai_stage_data', 'ai_stage_answer', 'ai_stage_by', 'ai_stage_at', 'ai_purpose_status', 'ai_purpose', 'ai_purpose_data',
        'ai_purpose_usage', 'ai_purpose_at', 'ai_purpose_answer', 'ai_purpose_answer_by', 'ai_purpose_answer_at'];

    protected $casts = ['answers' => 'array', 'asked' => 'array', 'points' => 'array', 'version' => 'integer', 'delivered_at' => 'datetime', 'reviewer_seen_at' => 'datetime', 'reviewer_seen_by_hand' => 'boolean',
        'aida' => 'array', 'seen_by_hand' => 'boolean', 'short' => 'boolean', 'measures' => 'array', 'measured_at' => 'datetime', 'ai_usage' => 'array', 'ai_at' => 'datetime', 'ai_stage_data' => 'array', 'ai_stage_at' => 'datetime',
        'ai_purpose_data' => 'array', 'ai_purpose_usage' => 'array', 'ai_purpose_at' => 'datetime', 'ai_purpose_answer_at' => 'datetime'];
}
