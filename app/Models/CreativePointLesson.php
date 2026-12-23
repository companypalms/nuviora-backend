<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A alguien se le repitió el mismo punto: ve los ejemplos antes de empezar, y su líder habla con él. Lo maneja PieceLessons. */
class CreativePointLesson extends Model
{
    protected $fillable = ['user_id', 'point', 'kind', 'times', 'asked_at', 'passed_at', 'talked_at', 'talked_by'];

    protected $casts = ['times' => 'integer', 'asked_at' => 'datetime', 'passed_at' => 'datetime', 'talked_at' => 'datetime'];
}
