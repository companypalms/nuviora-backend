<?php
// app/Models/BusinessDay.php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class BusinessDay extends Model
{
    use HasFactory;

    // pedidos-8: la foto del roster al cerrar y quién reabrió (BusinessService::closeShop y reopenShop)
    protected $fillable = ['date', 'shop_id', 'open_at', 'close_at', 'opened_by', 'closed_by', 'roster_at_close', 'reopened_at', 'reopened_by'];
    protected $appends = ['is_open'];

    public function shop()
    {
        return $this->belongsTo(Shop::class);
    }

    protected $casts = [
        'open_at'         => 'datetime',
        'close_at'        => 'datetime',
        'date'            => 'date',
        'roster_at_close' => 'array',
        'reopened_at'     => 'datetime',
    ];

    public function opener()
    {
        return $this->belongsTo(User::class, 'opened_by');
    }
    public function closer()
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function getIsOpenAttribute(): bool
    {
        return !is_null($this->open_at) && is_null($this->close_at);
    }
}
