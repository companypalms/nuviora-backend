<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** .205: un producto y talla de un conteo. */
class StockCountLine extends Model
{
    protected $fillable = ['count_id', 'product_id', 'variant_id', 'expected', 'counted', 'recount', 'final', 'diff', 'was_verified', 'outcome', 'case_id'];

    protected $casts = [
        'was_verified' => 'boolean', 'product_id' => 'integer', 'variant_id' => 'integer', 'expected' => 'integer', 'counted' => 'integer',
        'recount' => 'integer', 'final' => 'integer', 'diff' => 'integer',
    ];
}
