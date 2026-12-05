<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** .205: el conteo firmado de una agencia. Las reglas, en App\Services\Inventory\StockCounts. */
class StockCount extends Model
{
    protected $fillable = [
        'warehouse_id', 'agency_id', 'kind', 'status', 'opens_at', 'due_at', 'submitted_at', 'signed_by', 'sign_ip', 'accepted_at',
        'accepted_by', 'overdue_notified_at', 'last_reminder_at', 'reminders', 'note', 'accuracy',
        'started_at', // .207: cuándo la agencia abrió la lista
    ];

    protected $casts = [
        'opens_at' => 'datetime',
        'due_at' => 'datetime',
        'submitted_at' => 'datetime',
        'accepted_at' => 'datetime',
        'overdue_notified_at' => 'datetime',
        'last_reminder_at' => 'datetime',
        'started_at' => 'datetime',
        'accuracy' => 'float',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(StockCountLine::class, 'count_id');
    }
}
