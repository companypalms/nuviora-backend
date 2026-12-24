<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Lo que la IA ya leyó de un video: lo que dice la voz y lo que se ve. Se paga una sola vez (PieceReading). */
class CreativeFileReading extends Model
{
    protected $fillable = ['stored_file_id', 'voice', 'reading', 'model'];

    protected $casts = ['reading' => 'array'];
}
