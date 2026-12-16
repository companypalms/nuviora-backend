<?php

// La IA en WhatsApp, etapa E («La IA atiende a todos», también en horario, pero solo por tema): la base en memoria y lo que usan
// sus pruebas. Se arma sobre la de la etapa D (AloneSetup.php: el manual, la ficha de Comprimax, las vendedoras, la etapa B y la
// tabla attention_auto_replies con las columnas de la E). Meta y OpenAI son de mentira (Http::fake): nada sale de esta PC.
// No es una prueba (Pest solo corre los archivos que terminan en «Test.php»): cada prueba lo carga con require_once.

use App\Models\AttentionAutoReply;
use App\Models\AttentionManualItem;
use App\Models\AttentionSuggestion;
use App\Models\Setting;
use App\Models\WhatsappMessage;
use App\Services\Attention\AlwaysAttendant;
use App\Services\Attention\NightAttendant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/AloneSetup.php';

/** Lo de la etapa D, más las pestañas de «WhatsApp CRM» (para ver que el chat pasa a «Seguimiento» y vuelve a «Atención»). */
function todosBase(): void
{
    solaBase();
    Schema::create('whatsapp_conversations', fn ($t) => [$t->id(), $t->unsignedBigInteger('client_id'), $t->unsignedBigInteger('agent_id')->nullable(),
        $t->unsignedBigInteger('shop_id')->nullable(), $t->string('status')->default('open'), $t->string('conversation_bucket')->nullable(),
        $t->boolean('is_manual_bucket')->default(false), $t->timestamp('last_message_at')->nullable(), $t->timestamps()]);
    // como en el sistema real desde la .240: las pestañas cuentan solo lo que escribe una persona (lo automático no saca de «Atención»)
    Setting::set(WhatsappMessage::HUMAN_SINCE_SETTING, '2026-04-14 00:00:00');
}

/** El interruptor «La IA atiende a todos» (nace apagado), con su tope por día. */
function todosEncender(bool $on = true, int $daily = 300): void
{
    Setting::set(AlwaysAttendant::SETTING, ['enabled' => $on, 'daily' => $daily]);
}

/** Un tema aprobado del manual que la IA atiende siempre (lo prende el dueño, 1). */
function todosTema(string $topic, string $answer, ?int $product = null, ?string $says = null, string $kind = 'question'): AttentionManualItem
{
    $item = sugTema($topic, $answer, 'approved', $product, $says, null, $kind);
    expect(AlwaysAttendant::setTopic($item, true, 1))->toBeNull();

    return $item->fresh();
}

/** La pestaña del chat en «WhatsApp CRM» si alguien la movió (o null si se calcula sola). */
function todosPestana(int $client): ?string
{
    $conv = DB::table('whatsapp_conversations')->where('client_id', $client)->where('status', 'open')->first();

    return $conv && $conv->is_manual_bucket ? $conv->conversation_bucket : null;
}

/**
 * Una respuesta que ya salió a un cliente, con lo que pasó después: el cliente $id (con su pedido $id en $status) recibió hace
 * $hours horas una respuesta con el tema $itemId; si $then, el cliente escribió eso 5 minutos después.
 * $who: 'ia' (una fila «Respondida sola» de la etapa $scope) o 'vendedora' (la vendedora contestó con la sugerencia del tema, etapa C;
 * $simple: si el pedido era simple cuando se pidió la sugerencia, como los que contesta la IA).
 */
function todosRespuesta(int $id, int $itemId, float $hours, ?string $then = null, string $status = 'Nuevo', string $who = 'ia', string $scope = NightAttendant::ALWAYS,
    bool $simple = true): void
{
    $at = now()->subMinutes((int) round($hours * 60));
    $statusId = (int) DB::table('statuses')->where('description', $status)->value('id');
    sugChat($id, [], ['status_id' => $statusId, 'created_at' => $at->copy()->subHour(), 'updated_at' => $at], ['phone' => '+58414' . str_pad((string) $id, 7, '0', STR_PAD_LEFT)]);
    $question = WhatsappMessage::forceCreate(['client_id' => $id, 'order_id' => $id, 'body' => '¿Para cuándo me llega?', 'is_from_client' => true,
        'message_type' => WhatsappMessage::TYPE_INCOMING, 'status' => 'delivered', 'sent_at' => $at->copy()->subMinute(), 'created_at' => $at->copy()->subMinute(),
        'updated_at' => $at->copy()->subMinute()]);
    $reply = WhatsappMessage::forceCreate(['client_id' => $id, 'order_id' => $id, 'body' => 'Te llega mañana mismo.', 'is_from_client' => false,
        'message_type' => $who === 'ia' ? WhatsappMessage::TYPE_AUTOMATED : WhatsappMessage::TYPE_AGENT, 'auto_reply' => $who === 'ia', 'status' => 'sent',
        'sent_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
    if ($who === 'ia') {
        AttentionAutoReply::forceCreate(['client_id' => $id, 'order_id' => $id, 'product_id' => 1, 'message_id' => $question->id, 'status' => AttentionAutoReply::SENT,
            'signed' => true, 'text' => 'Te llega mañana mismo.', 'item_ids' => [$itemId], 'reply_message_id' => $reply->id, 'asked_at' => $at, 'sent_at' => $at,
            'candidate' => true, 'scope' => $scope, 'created_at' => $at, 'updated_at' => $at]);
    } else {
        AttentionSuggestion::forceCreate(['client_id' => $id, 'order_id' => $id, 'product_id' => 1, 'message_id' => $question->id, 'status' => AttentionSuggestion::READY,
            'text' => 'Te llega mañana mismo.', 'item_ids' => [$itemId], 'outcome' => AttentionSuggestion::USED, 'reply_message_id' => $reply->id,
            'outcome_at' => $at, 'simple' => $simple, 'created_at' => $at, 'updated_at' => $at]);
    }
    if ($then !== null) {
        $later = $at->copy()->addMinutes(5);
        WhatsappMessage::forceCreate(['client_id' => $id, 'order_id' => $id, 'body' => $then, 'is_from_client' => true, 'message_type' => WhatsappMessage::TYPE_INCOMING,
            'status' => 'delivered', 'sent_at' => $later, 'created_at' => $later, 'updated_at' => $later]);
    }
}

/** Muchas respuestas seguidas (clientes desde $from): $n en total, las primeras $bad con $then (y en $badStatus), las demás sin nada. */
function todosRespuestas(int $from, int $itemId, int $n, int $bad, ?string $then, float $hours = 2, string $who = 'ia', string $status = 'Nuevo',
    ?string $badStatus = null, string $scope = NightAttendant::ALWAYS, bool $simple = true): void
{
    for ($i = 0; $i < $n; $i++) {
        todosRespuesta($from + $i, $itemId, $hours, $i < $bad ? $then : null, $i < $bad ? ($badStatus ?? $status) : $status, $who, $scope, $simple);
    }
}

/** El tema tal como lo dejó el dueño al prenderlo hace $days días (sin pasar por setTopic: para medir lo de después). */
function todosPrendidoHace(AttentionManualItem $item, float $days): AttentionManualItem
{
    $item->forceFill(['always' => true, 'always_at' => Carbon::now()->subMinutes((int) round($days * 1440))])->save();

    return $item->fresh();
}
