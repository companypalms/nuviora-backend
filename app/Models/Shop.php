<?php

namespace App\Models;

use App\Services\Business\Holidays;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Shop extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'shopify_domain',
        'shopify_access_token',
        'shopify_webhook_secret',
        'status_id',
        'auto_open_at',
        'auto_close_at',
        'auto_schedule_enabled',
        'auto_open_days',
    ];

    protected $casts = [
        'auto_schedule_enabled' => 'boolean',
        'auto_open_days' => 'array',
    ];

    /**
     * Si la tienda abre sola ese día de la semana (1 = lunes … 7 = domingo). Sin días elegidos, todos (como antes).
     * Dueño, 2026-11-01: "que podamos apagar los domingos". Abrir a mano sigue pudiéndose cualquier día.
     */
    public function opensOn(int $dayOfWeekIso): bool
    {
        return !is_array($this->auto_open_days) || in_array($dayOfWeekIso, array_map('intval', $this->auto_open_days), true);
    }

    /**
     * Si la tienda abre sola ese día: su día de la semana está elegido y no es feriado. n8n-6 (dueño, 15/12/2026: «No voy a
     * trabajar ninguno de los 4 días de los feriados que tocan, es decir, ni 24, ni 25, ni 31, ni primero»): un feriado
     * (Business\Holidays) no abre sola, como un domingo desmarcado. Abrir a mano sigue pudiéndose.
     */
    public function opensOnDate(CarbonInterface $day): bool
    {
        return $this->opensOn($day->dayOfWeekIso) && !Holidays::isHoliday($day);
    }

    /**
     * El token de la API de Shopify y el secreto de los webhooks nunca salen en una respuesta: GET /api/shops los daba a
     * cualquier usuario con sesión, y también viajaban con las órdenes que cargan su tienda. Los usa solo el backend
     * (ShopifyService y ShopifyWebhookController); la pantalla solo sabe si están cargados.
     */
    protected $hidden = ['shopify_access_token', 'shopify_webhook_secret'];

    protected $appends = ['is_open', 'has_access_token', 'has_webhook_secret'];

    public function getHasAccessTokenAttribute(): bool
    {
        return trim((string) $this->getAttributeFromArray('shopify_access_token')) !== '';
    }

    public function getHasWebhookSecretAttribute(): bool
    {
        return trim((string) $this->getAttributeFromArray('shopify_webhook_secret')) !== '';
    }

    /**
     * Determina si la tienda está abierta basado en el horario automático 
     * y la hora actual del servidor.
     */
    public function getIsOpenAttribute()
    {
        if (!$this->auto_schedule_enabled || !$this->auto_open_at || !$this->auto_close_at) {
            return true; // Si no hay horario, asumimos abierta por defecto o gestionada manualmente
        }

        $at = now();
        $now = $at->format('H:i:s');
        $open = $this->auto_open_at;
        $close = $this->auto_close_at;

        if ($open < $close) {
            // Horario normal (ej: 08:00 a 20:00)
            return $now >= $open && $now <= $close && $this->opensOnDate($at);
        } else {
            // Horario cruzando medianoche (ej: 22:00 a 06:00): la madrugada es del día que abrió
            return $now >= $open ? $this->opensOnDate($at) : ($now <= $close && $this->opensOnDate($at->copy()->subDay()));
        }
    }

    public function status()
    {
        return $this->belongsTo(Status::class);
    }

    public function sellers()
    {
        return $this->belongsToMany(User::class, 'shop_user')->withPivot('is_default_roster');
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }
}
