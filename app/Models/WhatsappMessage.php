<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class WhatsappMessage extends Model
{
    // ─── Message type constants ───────────────────────────────────────────────
    // incoming_message         → cliente escribió (activa requires_attention)
    // outgoing_agent_message   → vendedora respondió manualmente (activa follow_up)
    // outgoing_automated_message → template/n8n (NO cuenta como respuesta humana)
    // system_event             → cambio de status, asignación, etc. (no afecta bucket)

    const TYPE_INCOMING   = 'incoming_message';
    const TYPE_AGENT      = 'outgoing_agent_message';
    const TYPE_AUTOMATED  = 'outgoing_automated_message';
    const TYPE_SYSTEM     = 'system_event';

    /**
     * Chats de WhatsApp (`.240`, whatsapp-16; dueño, 14/12/2026: «persona contra automático»). Para las pestañas de
     * «WhatsApp CRM» solo cuenta lo que escribe una persona: el cliente, o alguien nuestro desde «WhatsApp CRM» o desde el chat
     * del pedido (TYPE_AGENT: texto, plantilla o archivo). Los automáticos (n8n, lo que el sistema manda solo, el PDF) y el
     * aviso «Orden …» (TYPE_SYSTEM) no son respuesta. Vale desde este ajuste (la hora en que se publicó, que pone su migración);
     * lo de antes cuenta como antes. Vacío = cuenta todo, como antes de esta versión.
     * Un mensaje nuestro que Meta rechazó («fallido») igual cuenta: el dueño decidió persona contra automático, no salió contra
     * no salió (y en la copia local todo sale «fallido»). Lo que toca el cliente en un botón de una plantilla (por ejemplo, «¿Te
     * lo entregaron?», que procesa Clients\DeliveryQuestion) es un mensaje del cliente y cuenta: la opción recomendada de la
     * pregunta que se le hizo al dueño el 15/12/2026, mientras contesta.
     */
    public const HUMAN_SINCE_SETTING = 'whatsapp.solo_personas_desde';

    /** Sin corte: todo cuenta (como antes de la `.240`). */
    public const COUNT_ALL = '9999-12-31 00:00:00';

    protected $fillable = [
        'order_id',
        'client_id',
        'message_id',
        'body',
        'is_from_client',
        'message_type',
        'template_name',
        'status',
        'error_code',
        'error_reason',
        'media',
        'sent_at',
        // La IA en WhatsApp, etapa D: lo escribió la IA sola, de noche (el chat lo muestra como «Respondida sola»)
        'auto_reply',
    ];

    protected $casts = [
        'is_from_client' => 'boolean',
        'error_code' => 'integer',
        'media' => 'array',
        'sent_at' => 'datetime',
        'auto_reply' => 'boolean',
    ];

    /**
     * La plantilla de confirmación del pedido (el ancla de los recordatorios de n8n): por el nombre de la plantilla
     * (template_name) o, en los mensajes de antes de guardarlo, por el texto "Plantilla: confirmacion…". Los
     * recordatorios ("no_respondio_confirmacion_…") no empiezan con "confirmacion", así que no mueven el ancla.
     */
    public function scopeConfirmationTemplate($query)
    {
        return $query->where(fn ($q) => $q->where('template_name', 'like', 'confirmacion%')
            ->orWhere('body', 'like', 'Plantilla: confirmacion%'));
    }

    /**
     * Los nombres de las plantillas que ya se le mandaron a una orden (las que Meta rechazó no cuentan). Con esto n8n
     * manda "Sin Stock" una sola vez por pedido (dueño, 2026-11-02). Los mensajes de antes de guardar template_name
     * se reconocen por el texto "Plantilla: …"; los de plantillas importadas de antes guardaban su texto y no se ven.
     */
    public static function templatesSentToOrder(int $orderId): array
    {
        return static::where('order_id', $orderId)
            ->where('is_from_client', false)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'failed'))
            ->where(fn ($q) => $q->whereNotNull('template_name')->orWhere('body', 'like', 'Plantilla:%'))
            ->get(['template_name', 'body'])
            ->map(fn ($m) => $m->template_name ?: trim(substr($m->body, strlen('Plantilla:'))))
            ->filter()->unique()->values()->all();
    }

    /** Desde cuándo las pestañas cuentan solo lo de una persona («Y-m-d H:i:s»), o COUNT_ALL si el ajuste está vacío. */
    public static function humanOnlySince(): string
    {
        try {
            $value = trim((string) Setting::where('key', self::HUMAN_SINCE_SETTING)->value('value'));
        } catch (\Throwable) {
            return self::COUNT_ALL; // sin la tabla de ajustes: como antes
        }
        if ($value === '' || !preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $value)) {
            return self::COUNT_ALL;
        }
        try {
            return Carbon::parse($value)->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return self::COUNT_ALL;
        }
    }

    /** Los mensajes que cuentan para la pestaña (HUMAN_SINCE_SETTING). Es la única definición de «respuesta de una persona». */
    public function scopeCountsForBucket($query, ?string $since = null)
    {
        $since ??= self::humanOnlySince();

        return $query->where(fn ($q) => $q->where($q->qualifyColumn('is_from_client'), true)
            ->orWhere($q->qualifyColumn('message_type'), self::TYPE_AGENT)
            ->orWhere($q->qualifyColumn('sent_at'), '<', $since));
    }

    /**
     * Lo mismo que scopeCountsForBucket, en SQL, para las subconsultas de las pestañas del listado (por cliente: clients.id).
     * @return array{0: string, 1: array} la condición sobre el alias wm y sus valores
     */
    private static function countingCondition(string $since): array
    {
        return ['(wm.is_from_client = 1 OR wm.message_type = ? OR wm.sent_at < ?)', [self::TYPE_AGENT, $since]];
    }

    /** ¿Es del cliente (1) o nuestro (0) el último mensaje que cuenta? NULL si no tiene ninguno. */
    public static function lastCountingSql(string $since): array
    {
        [$cond, $bindings] = self::countingCondition($since);

        return ["(SELECT wm.is_from_client FROM whatsapp_messages wm WHERE wm.client_id = clients.id AND {$cond} ORDER BY wm.sent_at DESC, wm.id DESC LIMIT 1)", $bindings];
    }

    /** ¿Tiene el cliente algún mensaje que cuente? */
    public static function countingExistsSql(string $since): array
    {
        [$cond, $bindings] = self::countingCondition($since);

        return ["EXISTS (SELECT 1 FROM whatsapp_messages wm WHERE wm.client_id = clients.id AND {$cond})", $bindings];
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }
}
