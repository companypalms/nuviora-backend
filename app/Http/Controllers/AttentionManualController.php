<?php

namespace App\Http\Controllers;

use App\Jobs\ReadAttentionConversations;
use App\Models\AttentionManualItem;
use App\Models\AttentionManualRun;
use App\Models\Product;
use App\Services\Attention\ConversationSample;
use App\Services\Attention\ManualWriter;
use App\Services\StoreChat\StoreChatFacts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * «IA en WhatsApp» › «Manual de atención» (proyecto 4, etapa A). Solo el Admin (las rutas van con role:Admin).
 * Responde «¿Cómo atienden mis vendedoras, y qué apruebo para que lo use la IA?»:
 * - GET: los temas (los 4 grupos), el marcador, la lectura de ahora y las últimas.
 * - POST «Leer 30 conversaciones»: como mucho 3 por día (hora de Venezuela) y una a la vez. No corre sola: su «apagar» es no
 *   tocar el botón. Nunca le escribe a nadie ni toca un pedido.
 * - PUT de un tema: aprobar, corregir (el texto del dueño), quitar (con su motivo) o deshacer. Nada se borra.
 */
class AttentionManualController extends Controller
{
    /** Lecturas por día (el tope del gasto en IA: unas 31 llamadas del modelo económico cada una). */
    public const DAILY = 3;
    /** Una lectura que no avanza en este tiempo se trabó (el trabajador se cortó): queda «failed» y se puede volver a leer. */
    public const STALE_MINUTES = 20;
    /** Los motivos rápidos de «Quitar» (la pantalla los ofrece como botones; también se puede escribir otro). */
    public const REASONS = ['No es así', 'No lo quiero', 'Ya lo dice la ficha'];

    public function index(): JsonResponse
    {
        return response()->json($this->board());
    }

    public function read(Request $request): JsonResponse
    {
        self::closeStale();
        $mode = ManualWriter::mode();
        if ($mode === 'off') {
            return response()->json(['message' => 'La IA no está configurada en este servidor: no puedo leer las conversaciones.'], 422);
        }
        $lock = Cache::lock('attention-manual-read', 30);
        if (!$lock->get()) {
            return response()->json(['message' => 'Ya estoy leyendo: espera a que termine.'], 422);
        }
        try {
            if (AttentionManualRun::whereIn('status', AttentionManualRun::OPEN)->exists()) {
                return response()->json(['message' => 'Ya estoy leyendo: espera a que termine.'], 422);
            }
            if (self::todayCount() >= self::DAILY) {
                return response()->json(['message' => 'Ya van ' . self::DAILY . ' lecturas hoy. Vuelve a leer mañana.'], 422);
            }
            $sample = app(ConversationSample::class)->pick(ConversationSample::alreadyRead());
            if ($sample === []) {
                return response()->json(['message' => 'No encontré conversaciones nuevas para leer: en los últimos ' . ConversationSample::DAYS
                    . ' días no hay pedidos entregados o cancelados con respuestas de una vendedora que no haya leído antes.'], 422);
            }
            $run = AttentionManualRun::create([
                'requested_by' => $request->user()?->id,
                'status' => AttentionManualRun::QUEUED,
                'example' => $mode === 'example',
                'wanted' => count($sample),
                'sample' => $sample,
                'client_ids' => [],
            ]);
        } finally {
            $lock->release();
        }
        ReadAttentionConversations::dispatch($run->id);

        return response()->json(['message' => count($sample) < ConversationSample::DELIVERED + ConversationSample::CANCELLED
            ? 'Leyendo ' . count($sample) . ': no hay más con respuestas de vendedoras.' : 'Leyendo ' . count($sample) . ' conversaciones.'] + $this->board());
    }

    public function update(Request $request, AttentionManualItem $item): JsonResponse
    {
        $data = $request->validate([
            'action' => 'required|in:approve,correct,remove,undo',
            'text' => 'required_if:action,correct|nullable|string|max:2000',
            'reason' => 'required_if:action,remove|nullable|string|max:120',
        ], ['text.required_if' => 'Escribe la respuesta corregida.', 'reason.required_if' => 'Elige por qué lo quitas.']);
        $text = trim((string) ($data['text'] ?? ''));
        if ($data['action'] === 'correct' && $text === '') {
            return response()->json(['message' => 'Escribe la respuesta corregida.', 'errors' => ['text' => ['Escribe la respuesta corregida.']]], 422);
        }
        // las reglas que no tienen excepción valen también para lo que escribe el dueño: al cliente nunca dólares ni la tasa, y
        // nunca se le dice que es una IA (ni que es una persona); «automático», los médicos o las garantías solo avisan
        $broken = $data['action'] === 'correct' ? array_values(array_intersect(ManualWriter::checks($text), [ManualWriter::WARN_DOLLARS, ManualWriter::WARN_AI])) : [];
        if ($broken !== []) {
            $message = in_array(ManualWriter::WARN_DOLLARS, $broken, true)
                ? 'Al cliente nunca se le dicen dólares ni la tasa: escribe «[precio de hoy en Bs]» donde va el precio.'
                : 'Al cliente nunca se le dice que habla con una IA, un robot o una persona: quítalo de la respuesta.';

            return response()->json(['message' => $message, 'errors' => ['text' => [$message]]], 422);
        }
        $item->fill(match ($data['action']) {
            'approve' => ['status' => AttentionManualItem::APPROVED, 'removed_reason' => null],
            'correct' => ['status' => AttentionManualItem::CORRECTED, 'owner_text' => $text, 'removed_reason' => null],
            'remove' => ['status' => AttentionManualItem::REMOVED, 'removed_reason' => trim((string) $data['reason'])],
            'undo' => ['status' => AttentionManualItem::PENDING, 'removed_reason' => null],
        });
        $undo = $data['action'] === 'undo';
        $item->decided_by = $undo ? null : $request->user()?->id;
        $item->decided_at = $undo ? null : now();
        $item->save();
        // etapa D: un tema que deja de estar aprobado pierde «La IA puede contestar sola» (si se vuelve a aprobar, se vuelve a marcar)
        if (in_array($data['action'], ['remove', 'undo'], true)) {
            \App\Services\Attention\NightAttendant::unapproved($item);
        }

        return response()->json(['item' => self::itemJson($item->fresh(['run']), self::productNames([$item->product_id])), 'score' => self::score()]);
    }

    /** Todo lo de la pantalla. */
    private function board(): array
    {
        self::closeStale();
        $items = AttentionManualItem::with('run:id,example')->orderByDesc('seen')->orderBy('id')->get();
        $names = self::productNames($items->pluck('product_id')->filter()->unique()->all());
        $runs = AttentionManualRun::orderByDesc('id')->limit(5)->get();
        $today = self::todayCount();
        $open = $runs->first(fn (AttentionManualRun $r) => in_array($r->status, AttentionManualRun::OPEN, true));

        return [
            'mode' => ManualWriter::mode(),
            'daily' => self::DAILY,
            'today' => $today,
            'wanted' => ConversationSample::DELIVERED + ConversationSample::CANCELLED,
            'reasons' => self::REASONS,
            'current' => $open ? self::runJson($open) : null,
            'runs' => $runs->map(fn (AttentionManualRun $r) => self::runJson($r))->values(),
            'score' => self::score(),
            'products' => collect($names)->map(fn ($name, $id) => ['id' => (int) $id, 'name' => $name])->sortBy('name')->values(),
            'items' => $items->map(fn (AttentionManualItem $i) => self::itemJson($i, $names))->values(),
        ];
    }

    /** El marcador: leídas (de las lecturas terminadas), por aprobar y aprobados (también los corregidos). */
    private static function score(): array
    {
        $finished = AttentionManualRun::whereIn('status', [AttentionManualRun::DONE, AttentionManualRun::EXAMPLE]);
        $counts = AttentionManualItem::selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');

        return [
            'read' => (int) (clone $finished)->sum('read_count'),
            'delivered' => (int) (clone $finished)->sum('delivered'),
            'cancelled' => (int) (clone $finished)->sum('cancelled'),
            'pending' => (int) ($counts[AttentionManualItem::PENDING] ?? 0),
            'approved' => (int) ($counts[AttentionManualItem::APPROVED] ?? 0) + (int) ($counts[AttentionManualItem::CORRECTED] ?? 0),
            'removed' => (int) ($counts[AttentionManualItem::REMOVED] ?? 0),
            'total' => (int) $counts->sum(),
        ];
    }

    private static function runJson(AttentionManualRun $r): array
    {
        return [
            'id' => $r->id,
            'status' => $r->status,
            'example' => (bool) $r->example,
            'wanted' => (int) $r->wanted,
            'read' => (int) $r->read_count,
            'skipped' => (int) $r->skipped,
            'delivered' => (int) $r->delivered,
            'cancelled' => (int) $r->cancelled,
            'note' => $r->note,
            'error' => $r->error,
            'at' => $r->created_at?->toIso8601String(),
            'finished_at' => $r->finished_at?->toIso8601String(),
        ];
    }

    /**
     * Un tema para la pantalla. Los «Ojo» son de lo que escribió la IA; si el dueño lo corrigió, se miran sobre su texto (lo
     * que la IA proponía sigue en «La IA proponía…»): solo un precio escrito, porque los dólares y «soy una IA» ya no se
     * pueden guardar, y lo que el dueño promete es suyo.
     */
    private static function itemJson(AttentionManualItem $i, array $names): array
    {
        $corrected = $i->status === AttentionManualItem::CORRECTED;
        $warnings = $corrected ? array_values(array_intersect(ManualWriter::checks((string) $i->owner_text), [ManualWriter::WARN_PRICE]))
            : ($i->warning ? array_values(array_filter(explode("\n", $i->warning))) : []);

        return [
            'id' => $i->id,
            'kind' => $i->kind,
            'product_id' => $i->product_id,
            'product' => $i->product_id ? ($names[$i->product_id] ?? null) : null,
            'topic' => $i->topic,
            'client_says' => $i->client_says,
            'answer' => $i->answer,
            'owner_text' => $i->owner_text,
            'seen' => (int) $i->seen,
            'seen_delivered' => (int) $i->seen_delivered,
            'seen_cancelled' => (int) $i->seen_cancelled,
            'warnings' => $warnings,
            'unknown_numbers' => $corrected ? [] : ($i->unknown_numbers ?? []),
            'status' => $i->status,
            'removed_reason' => $i->removed_reason,
            'example' => (bool) ($i->run?->example),
            'decided_at' => $i->decided_at?->toIso8601String(),
            // etapa D: «La IA puede contestar sola» (se marca en la pestaña «Atiende sola»)
            'auto_reply' => (bool) ($i->auto_reply ?? false),
            // etapa E: «La IA lo atiende siempre» (se prende en la pestaña «Atiende a todos»)
            'always' => (bool) ($i->always ?? false),
        ];
    }

    /** @return array<int, string> */
    private static function productNames(array $ids): array
    {
        $ids = array_values(array_filter($ids));

        return $ids === [] ? [] : Product::whereIn('id', $ids)->get()->mapWithKeys(fn (Product $p) => [$p->id => StoreChatFacts::name($p)])->all();
    }

    /** Las lecturas de hoy (hora de Venezuela), también las de ejemplo y las que fallaron: cada una gastó. */
    private static function todayCount(): int
    {
        return AttentionManualRun::where('created_at', '>=', now()->startOfDay())->count();
    }

    /** Una lectura que no avanza hace 20 minutos se trabó: queda «failed» (sus conversaciones se pueden volver a leer). */
    private static function closeStale(): void
    {
        AttentionManualRun::whereIn('status', AttentionManualRun::OPEN)->where('updated_at', '<', now()->subMinutes(self::STALE_MINUTES))
            ->update(['status' => AttentionManualRun::FAILED, 'error' => 'Se trabó: no avanzó en ' . self::STALE_MINUTES . ' minutos. Puedes volver a leer.',
                'findings' => null, 'finished_at' => now()]);
    }
}
