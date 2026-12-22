<?php

namespace App\Models;

use App\Support\SchemaCheck;
use Illuminate\Database\Eloquent\Model;

/**
 * Cada vez que una landing deja de abrir: desde cuándo, hasta cuándo y por qué (StoreWatch). LandingWatch dice cómo está ahora;
 * esto queda después de que vuelve a abrir.
 */
class LandingOutage extends Model
{
    /** Cuántos días se guardan. */
    public const KEEP_DAYS = 90;

    protected $fillable = ['landing_id', 'url', 'failed_at', 'confirmed_at', 'ended_at', 'reason', 'reasons'];

    protected $casts = ['failed_at' => 'datetime', 'confirmed_at' => 'datetime', 'ended_at' => 'datetime', 'reasons' => 'array'];

    /** Si la tabla ya existe (el código puede llegar antes que su migración). */
    public static function ready(): bool
    {
        return SchemaCheck::hasTable('landing_outages');
    }
}
