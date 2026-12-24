<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Las tareas que van en el mismo bloque y de las que se hace una o la otra (sin fila: se hacen a la vez). */
class CalendarBlock extends Model
{
    protected $fillable = ['hash', 'item_keys', 'updated_by'];
}
