<?php

namespace App\Services;

use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use Illuminate\Support\Facades\Log;

/**
 * ConversationBucketService
 *
 * Única fuente de verdad para calcular y persistir el conversation_bucket.
 * Basado en la columna is_from_client (ya que message_type no existe en DB).
 *
 * .232 (whatsapp-16; dueño, 14/12/2026: «persona contra automático»): la pestaña sale del último mensaje QUE CUENTA
 * (WhatsappMessage::scopeCountsForBucket): lo del cliente o de una persona nuestra. Un automático (n8n, el PDF, lo que el
 * sistema manda solo) o el aviso «Orden …» ya no saca un chat de «Atención». Es la misma regla del listado en SQL
 * (WhatsappCrmController::applyBucketFilter), para que la lista, los contadores y este cálculo coincidan.
 */
class ConversationBucketService
{
    /**
     * Recalcula y persiste el conversation_bucket para un cliente dado.
     */
    public static function recalculate(int $clientId): string
    {
        $conv = WhatsappConversation::firstOrCreate(
            ['client_id' => $clientId, 'status' => 'open'],
            ['conversation_bucket' => WhatsappConversation::BUCKET_FOLLOW_UP]
        );

        // 1. Obtener el último mensaje (cualquiera: rompe el bloqueo manual, como siempre; whatsapp-13 sigue pendiente)
        $lastMessage = WhatsappMessage::where('client_id', $clientId)
            ->latest('id')
            ->first();

        // 2. Si hay interaccion (cliente o vendedora), se rompe el bloqueo manual y recalcula
        if ($lastMessage) {
            $conv->is_manual_bucket = false;
        }
        // .232: la pestaña, del último mensaje que cuenta (no de cualquiera)
        $bucket = self::calculateBucket($conv, self::lastCountingMessage($clientId));

        $conv->update([
            'conversation_bucket' => $bucket,
            'last_message_at'     => $lastMessage?->sent_at ?? now(),
            'is_manual_bucket'    => $conv->is_manual_bucket ?? false
        ]);

        return $bucket;
    }

    /** .232: la pestaña de un cliente ahora mismo, sin guardar nada (para el aviso en vivo). */
    public static function bucketFor(int $clientId): string
    {
        $conv = WhatsappConversation::where('client_id', $clientId)->where('status', 'open')->orderByDesc('id')->first()
            ?? new WhatsappConversation(['client_id' => $clientId]);

        return self::calculateBucket($conv, self::lastCountingMessage($clientId));
    }

    /** .232: el último mensaje que cuenta para la pestaña, con el mismo orden que el SQL del listado. */
    public static function lastCountingMessage(int $clientId): ?WhatsappMessage
    {
        return WhatsappMessage::where('client_id', $clientId)->countsForBucket()
            ->orderByDesc('sent_at')->orderByDesc('id')->first();
    }

    /**
     * Lógica central de cálculo. $lastMessage es el último mensaje que cuenta (.232).
     */
    public static function calculateBucket(WhatsappConversation $conv, ?WhatsappMessage $lastMessage, ?\App\Models\Order $latestOrder = null): string
    {
        // 1. Si es manual y no ha escrito el cliente después (manejado en recalculate), respetamos
        if ($conv->is_manual_bucket) {
            return $conv->conversation_bucket;
        }

        // 2. Prioridad MÁXIMA: Si el último mensaje es del cliente -> ATENCIÓN
        // Esto rompe cualquier estado "Cerrado" anterior.
        if ($lastMessage && $lastMessage->is_from_client) {
            return WhatsappConversation::BUCKET_ATTENTION;
        }

        // 3. Prioridad MEDIA: Cerrado por estatus de pedido terminal
        // Solo si el cliente NO ha escrito recientemente (verificado arriba).
        if (!$latestOrder) {
            $latestOrder = \App\Models\Order::where('client_id', $conv->client_id)
                ->orderBy('created_at', 'desc')
                ->with('status')
                ->first();
        }

        if ($latestOrder) {
            if (!$latestOrder->relationLoaded('status')) {
                $latestOrder->load('status');
            }
            if ($latestOrder->status) {
                $desc = $latestOrder->status->description;
                if (in_array($desc, ['Entregado', 'Cancelado', 'Rechazado'])) {
                    return WhatsappConversation::BUCKET_CLOSED;
                }
            }
        }

        // 4. Prioridad BAJA: Si la última interacción fue de la vendedora -> SEGUIMIENTO
        if ($lastMessage && !$lastMessage->is_from_client) {
            return WhatsappConversation::BUCKET_FOLLOW_UP;
        }

        return WhatsappConversation::BUCKET_FOLLOW_UP;
    }

    public static function closeBucket(int $clientId): void
    {
        WhatsappConversation::where('client_id', $clientId)
            ->update([
                'status' => 'closed',
                'conversation_bucket' => WhatsappConversation::BUCKET_CLOSED
            ]);
    }
}
