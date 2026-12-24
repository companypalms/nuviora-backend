<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Lo que ya se sabe de un video: lo que dice la voz y lo que se ve (PieceReading, se paga una sola vez), y lo que se midió de un ganador (PieceWinner). */
class CreativeFileReading extends Model
{
    protected $fillable = ['stored_file_id', 'voice', 'reading', 'model', 'measures'];

    protected $casts = ['reading' => 'array', 'measures' => 'array'];
}
