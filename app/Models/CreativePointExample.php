<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Un pedazo de una pieza que enseña un punto: «Así sí» o «Así no». Quien lo escribe y lo lee es PieceExamples. */
class CreativePointExample extends Model
{
    protected $fillable = ['point', 'kind', 'side', 'stored_file_id', 'from_s', 'to_s', 'caption', 'created_by', 'approved_at', 'archived_at'];

    protected $casts = ['from_s' => 'float', 'to_s' => 'float', 'approved_at' => 'datetime', 'archived_at' => 'datetime'];
}
