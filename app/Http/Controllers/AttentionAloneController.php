<?php

namespace App\Http\Controllers;

use App\Models\AttentionAutoReply;
use App\Models\AttentionManualItem;
use App\Models\InventoryAuditLog;
use App\Models\Order;
use App\Models\Product;
use App\Services\Attention\NightAttendant;
use App\Services\Clients\DeliveryQuestion;
use App\Services\StoreChat\StoreChatCost;
use App\Services\StoreChat\StoreChatFacts;
use App\Services\WhatsApp\WebhookSignature;
use App\Support\SchemaCheck;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * «IA en WhatsApp» › «Atiende sola» (la etapa D de la IA en WhatsApp: de noche, los domingos y los feriados, la IA contesta sola
 * lo simple). Solo el Admin (las rutas van con role:Admin). Responde «¿Qué contestó sola la IA mientras no había nadie, y qué
 * pasó después con esos pedidos?»:
 * - GET: el interruptor (nace apagado) con quién lo cambió y cuándo, lo que falta para que conteste (la clave de la firma de Meta
 *   en el servidor, la IA, algún tema marcado), el tope y lo gastado hoy, el marcador de los últimos 30 días (respondidas solas,
 *   pasaron a una persona y qué pasó después con esos pedidos), los temas aprobados con «La IA puede contestar sola» y, como
 *   guía, cuánto los usaron tal cual las vendedoras en la etapa C, y lo último que pasó.
 * - PUT settings: prender o apagar y cambiar el tope. PUT topics/{item}: marcar o desmarcar un tema. Todo queda en la auditoría.
 * Desde la etapa E («Atiende a todos», AttentionAlwaysController), aquí se cuenta solo lo de la D (NightAttendant::NIGHT): todo lo
 * de noche con «Atiende sola» encendida, también lo que contestó con un tema que la IA atiende siempre (cuenta en el tope y el gasto
 * de la D; el freno de ese tema igual lo mira). Cada tema dice si además lo atiende siempre.
 */
class AttentionAloneController extends Controller
{
    /** Lo último que pasó, en la pantalla. */
    public const RECENT = 15;

    public function index(): JsonResponse
    {
        return response()->json($this->board());
    }

    public function update(Request $request): JsonResponse
    {
        $range = 'El tope va de ' . NightAttendant::DAILY_MIN . ' a ' . number_format(NightAttendant::DAILY_MAX, 0, ',', '.') . ' respuestas por día.';
        $data = $request->validate([
            'enabled' => 'sometimes|boolean',
            'daily' => 'sometimes|integer|min:' . NightAttendant::DAILY_MIN . '|max:' . NightAttendant::DAILY_MAX,
        ], ['daily.min' => $range, 'daily.max' => $range]);
        NightAttendant::save($data);

        return response()->json($this->board());
    }

    public function topic(Request $request, AttentionManualItem $item): JsonResponse
    {
        $data = $request->validate(['on' => 'required|boolean']);
        $why = NightAttendant::setTopic($item, (bool) $data['on'], $request->user()?->id);
        if ($why !== null) {
            return response()->json(['message' => $why, 'errors' => ['on' => [$why]]], 422);
        }

        return response()->json($this->board());
    }

    /** Todo lo de la pantalla. */
    private function board(): array
    {
        $settings = NightAttendant::settings();
        $topics = $this->topics();

        return [
            'mode' => NightAttendant::mode(),
            'settings' => $settings,
            'daily_range' => [NightAttendant::DAILY_MIN, NightAttendant::DAILY_MAX],
            'switched' => $this->switched(),
            'secret' => WebhookSignature::hasSecret(),
            'hours' => ['from' => DeliveryQuestion::TEAM_FROM, 'to' => DeliveryQuestion::TEAM_TO, 'off_now' => NightAttendant::offHours()],
            'marked' => collect($topics)->where('on', true)->count(),
            'today' => self::today() + ['daily' => $settings['daily']],
            'days' => NightAttendant::DAYS,
            'goal' => ['uses' => AttentionSuggestionController::READY_USES, 'rate' => AttentionSuggestionController::READY_RATE],
            'score' => NightAttendant::score(),
            'topics' => $topics,
            'recent' => self::recent(),
        ];
    }

    /**
     * Los temas aprobados (o corregidos) que tienen una respuesta para el cliente, con «La IA puede contestar sola» y la guía de
     * la etapa C (cuántas veces las vendedoras usaron su sugerencia tal cual) y cuántas veces lo contestó sola.
     */
    private function topics(): array
    {
        if (!SchemaCheck::hasColumn('attention_manual_items', 'auto_reply')) {
            return [];
        }
        $items = AttentionManualItem::whereIn('status', [AttentionManualItem::APPROVED, AttentionManualItem::CORRECTED])
            // un orden fijo: al marcar o desmarcar un tema no salta de lugar (en el teléfono, otro quedaría debajo del dedo)
            ->whereIn('kind', AttentionManualItem::AUTO_KINDS)->orderByDesc('seen')->orderBy('id')->get();
        $empty = ['used' => 0, 'edited' => 0, 'ignored' => 0];
        $byTopic = SchemaCheck::hasTable('attention_suggestions') ? AttentionSuggestionController::measure()['by_topic'] : [];
        $sent = [];
        if (SchemaCheck::hasTable('attention_auto_replies')) {
            $rows = AttentionAutoReply::where('status', AttentionAutoReply::SENT)->where('created_at', '>=', now()->subDays(NightAttendant::DAYS));
            foreach (NightAttendant::ofScope($rows, NightAttendant::NIGHT)->pluck('item_ids') as $ids) {
                foreach (array_unique(array_map('intval', (array) $ids)) as $id) {
                    $sent[$id] = ($sent[$id] ?? 0) + 1;
                }
            }
        }
        $names = $this->productNames($items->pluck('product_id')->filter()->unique()->all());

        return $items->map(function (AttentionManualItem $i) use ($byTopic, $empty, $sent, $names) {
            $c = $byTopic[$i->id] ?? $empty;

            return [
                'id' => (int) $i->id,
                'kind' => (string) $i->kind,
                'topic' => (string) $i->topic,
                'product' => $i->product_id ? ($names[$i->product_id] ?? null) : null,
                'answer' => \App\Services\Attention\ReplySuggester::answerOf($i),
                'on' => (bool) $i->auto_reply,
                'on_at' => $i->auto_reply_at?->toIso8601String(),
                // etapa E: además la atiende siempre (también en horario), en «Atiende a todos»
                'always' => (bool) ($i->always ?? false),
                'suggestions' => $c + ['ready' => AttentionSuggestionController::ready($c)],
                'sent' => (int) ($sent[$i->id] ?? 0),
            ];
        })->values()->all();
    }

    /** Lo último que pasó en esa etapa (sin datos del cliente: el pedido, su estado, el porqué y lo que se le mandó). La usa también la E. */
    public static function recent(string $scope = NightAttendant::NIGHT): array
    {
        if (!SchemaCheck::hasTable('attention_auto_replies')) {
            return [];
        }
        $rows = NightAttendant::ofScope(AttentionAutoReply::whereIn('status', [AttentionAutoReply::SENT, AttentionAutoReply::PERSON]), $scope)
            ->orderByDesc('id')->limit(self::RECENT)->get();
        $orders = Order::with('status:id,description')->whereIn('id', $rows->pluck('order_id')->filter()->unique())->get(['id', 'name', 'status_id'])->keyBy('id');

        return $rows->map(fn (AttentionAutoReply $r) => [
            'id' => (int) $r->id,
            'at' => $r->created_at?->toIso8601String(),
            'status' => $r->status,
            'reason' => $r->reason,
            'text' => $r->status === AttentionAutoReply::SENT ? $r->text : null,
            'example' => (bool) $r->example,
            'order' => $r->order_id ? ($orders->get($r->order_id)?->name ?? "#{$r->order_id}") : null,
            'order_status' => $r->order_id ? $orders->get($r->order_id)?->status?->description : null,
            'follow' => $r->follow,
        ])->values()->all();
    }

    /**
     * Lo de hoy (hora de Venezuela) de esa etapa: cuántas veces se llamó a la IA (es lo que cuenta el tope), cuántas salieron, los
     * tokens y lo que costó en dólares solo si el modelo tiene su precio escrito (un precio nunca se inventa). La usa también la E.
     */
    public static function today(string $scope = NightAttendant::NIGHT): array
    {
        if (!SchemaCheck::hasTable('attention_auto_replies')) {
            return ['asked' => 0, 'sent' => 0, 'tokens_in' => 0, 'tokens_out' => 0, 'usd' => null];
        }
        $rows = NightAttendant::ofScope(AttentionAutoReply::where('asked_at', '>=', now()->startOfDay()), $scope)->get(['status', 'model', 'tokens_in', 'tokens_out']);
        $usd = null;
        foreach ($rows->groupBy(fn ($r) => (string) $r->model) as $model => $group) {
            $in = (int) $group->sum('tokens_in');
            $out = (int) $group->sum('tokens_out');
            if ($in + $out === 0) {
                continue;
            }
            $cost = StoreChatCost::usd($model !== '' ? $model : null, $in, 0, $out);
            if ($cost === null) {
                $usd = null;
                break;
            }
            $usd = ($usd ?? 0.0) + $cost;
        }

        return ['asked' => $rows->count(), 'sent' => $rows->where('status', AttentionAutoReply::SENT)->count(), 'tokens_in' => (int) $rows->sum('tokens_in'),
            'tokens_out' => (int) $rows->sum('tokens_out'), 'usd' => $usd !== null ? round($usd, 4) : null];
    }

    /** El último cambio del interruptor (de la auditoría): prendido o apagado, cuándo y quién. */
    private function switched(): ?array
    {
        try {
            $log = InventoryAuditLog::with('user:id,names')->whereIn('action', ['ia_atiende_sola_on', 'ia_atiende_sola_off'])->orderByDesc('id')->first();
        } catch (\Throwable $e) {
            report($e);

            return null;
        }

        return $log ? ['on' => $log->action === 'ia_atiende_sola_on', 'at' => $log->created_at?->toIso8601String(), 'by' => $log->user?->names] : null;
    }

    /** @return array<int, string> */
    private function productNames(array $ids): array
    {
        $ids = array_values(array_filter($ids));

        return $ids === [] ? [] : Product::whereIn('id', $ids)->get()->mapWithKeys(fn (Product $p) => [$p->id => StoreChatFacts::name($p)])->all();
    }
}
