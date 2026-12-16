<?php

namespace App\Http\Controllers;

use App\Constants\OrderStatus;
use App\Models\ButtonConfirmation;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\Attention\AutoAccount;
use App\Services\Attention\ConfirmByButton;
use App\Services\Attention\ConfirmTemplates;
use App\Support\SchemaCheck;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * La IA como primera línea, etapa B («Confirmar con el botón»): la pantalla «Atención automática» del dueño (solo Admin). El
 * interruptor (nace apagado), los productos donde vale, las plantillas de Meta (con el texto para crear la nueva), el marcador
 * de hoy y lo que pasó con cada toque. Las reglas viven en App\Services\Attention\ConfirmByButton.
 */
class AutoAttentionController extends Controller
{
    /** Cómo se lee cada estado en la pantalla. */
    public const LABELS = [
        ButtonConfirmation::WAITING_PAY => 'Esperando cómo paga',
        ButtonConfirmation::WAITING_LOCATION => 'Esperando su ubicación',
        ButtonConfirmation::READY => 'Listo: pasa a la agencia al abrir',
        ButtonConfirmation::DONE => 'Cerró solo',
        ButtonConfirmation::SELLER => 'Pasó a su vendedora',
        ButtonConfirmation::SKIPPED => 'No se confirmó solo',
    ];

    public function __construct(private ConfirmByButton $confirm, private ConfirmTemplates $templates)
    {
    }

    /** GET /attention/confirm */
    public function show(): JsonResponse
    {
        return response()->json(['status' => true, 'data' => $this->state()]);
    }

    /** POST /attention/confirm/switch {on} */
    public function toggle(Request $request): JsonResponse
    {
        $data = $request->validate(['on' => 'required|boolean']);
        $this->confirm->setOn((bool) $data['on']);
        $state = $this->state();

        return response()->json(['status' => true, 'data' => $state, 'message' => $state['on']
            ? ($state['ready'] ? '«Confirmar con el botón» encendido.' : '«Confirmar con el botón» encendido: falta lo que dice la tarjeta para que confirme solo.')
            : '«Confirmar con el botón» apagado: todo lo atiende la vendedora, como antes.']);
    }

    /** POST /attention/confirm/products {product_ids: []} */
    public function products(Request $request): JsonResponse
    {
        $data = $request->validate(['product_ids' => 'present|array', 'product_ids.*' => 'integer|exists:products,id']);
        $this->confirm->setProducts($data['product_ids']);

        return response()->json(['status' => true, 'data' => $this->state(), 'message' => 'Productos guardados.']);
    }

    /** POST /attention/confirm/recheck: «Revisar en Meta» (el dueño acaba de crear o aprobar la plantilla). */
    public function recheck(): JsonResponse
    {
        ConfirmTemplates::forget();

        return response()->json(['status' => true, 'data' => $this->state()]);
    }

    private function state(): array
    {
        $on = ConfirmByButton::on();
        $since = (string) (Setting::get(ConfirmByButton::SWITCH) ?? '');
        $enabled = ConfirmByButton::products();
        $templates = [];
        foreach ([ConfirmTemplates::PAY, ConfirmTemplates::LOCATION] as $name) {
            $status = $this->templates->status($name);
            $templates[] = [
                'name' => $name,
                'active' => !empty($status['active']),
                'status' => (string) ($status['status'] ?? ''),
                'is_new' => $name === ConfirmTemplates::PAY,
                // El texto exacto para crearla en Meta (Utilidad, Español), con sus botones y los ejemplos que pide Meta
                'text' => ConfirmTemplates::text($name),
                'buttons' => $name === ConfirmTemplates::PAY ? array_values(ConfirmTemplates::BUTTONS) : [],
                'examples' => $name === ConfirmTemplates::PAY ? ConfirmTemplates::PAY_EXAMPLES : [],
            ];
        }
        $allActive = collect($templates)->every(fn ($t) => $t['active']);

        return [
            'on' => $on,
            'since' => $on && $since !== '' ? $since : null,
            'products' => $this->productList($enabled),
            'templates' => $templates,
            'ready' => $on && $enabled !== [] && $allActive,
            'account' => AutoAccount::id() ? ['id' => AutoAccount::id(), 'name' => AutoAccount::NAME] : null,
            'wait_minutes' => ConfirmByButton::WAIT_MINUTES,
        ] + $this->today();
    }

    /** Los productos que se venden (con pedidos en los últimos 30 días), más los que ya tienen el botón. */
    private function productList(array $enabled): array
    {
        $recent = DB::table('order_products')->join('orders', 'orders.id', '=', 'order_products.order_id')
            ->where('orders.created_at', '>=', now()->subDays(30))->whereNotNull('order_products.product_id')
            ->groupBy('order_products.product_id')->selectRaw('order_products.product_id AS id, COUNT(*) AS n')->orderByDesc('n')->limit(60)
            ->pluck('n', 'id');
        $ids = collect($recent->keys())->map(fn ($id) => (int) $id)->merge($enabled)->unique()->values();
        $products = $ids->isEmpty() ? Product::orderBy('id')->limit(60)->get() : Product::whereIn('id', $ids)->get();

        return $products->map(fn (Product $p) => [
            'id' => $p->id,
            'name' => (string) ($p->showable_name ?: ($p->name ?: $p->title)),
            'on' => in_array($p->id, $enabled, true),
            'orders_30d' => (int) ($recent[$p->id] ?? 0),
        ])->sortByDesc('orders_30d')->values()->all();
    }

    /** El marcador de hoy (hora de Venezuela) y lo que pasó con cada toque de hoy. */
    private function today(): array
    {
        $empty = ['score' => ['closed_today' => 0, 'to_sellers_today' => 0, 'delivered' => ['closed' => 0, 'delivered' => 0]], 'today' => []];
        if (!SchemaCheck::hasTable('button_confirmations')) {
            return $empty;
        }
        $start = now()->startOfDay();
        $rows = ButtonConfirmation::where('created_at', '>=', $start)->orderByDesc('id')->limit(100)->get();
        $closed7 = ButtonConfirmation::where('status', ButtonConfirmation::DONE)->where('done_at', '>=', now()->subDays(7))->pluck('order_id');
        $deliveredId = DB::table('statuses')->where('description', OrderStatus::ENTREGADO)->value('id');
        $orders = Order::with('status:id,description')->whereIn('id', $rows->pluck('order_id'))->get(['id', 'name', 'status_id'])->keyBy('id');
        $people = User::whereIn('id', $rows->pluck('from_agent_id')->merge($rows->pluck('to_agent_id'))->filter()->unique())->pluck('names', 'id');

        return [
            'score' => [
                'closed_today' => ButtonConfirmation::where('status', ButtonConfirmation::DONE)->where('done_at', '>=', $start)->count(),
                'to_sellers_today' => $rows->whereIn('status', [ButtonConfirmation::SELLER, ButtonConfirmation::SKIPPED])->count(),
                'delivered' => [
                    'closed' => $closed7->count(),
                    'delivered' => $deliveredId ? Order::whereIn('id', $closed7)->where('status_id', $deliveredId)->count() : 0,
                ],
            ],
            'today' => $rows->map(fn (ButtonConfirmation $r) => [
                'id' => $r->id,
                'order_id' => $r->order_id,
                'order' => $orders->get($r->order_id)?->name ?? "#{$r->order_id}",
                'order_status' => $orders->get($r->order_id)?->status?->description,
                'status' => $r->status,
                'label' => self::LABELS[$r->status] ?? $r->status,
                'reason' => $r->reason,
                'pay' => $r->pay_method ? (ConfirmTemplates::BUTTONS[$r->pay_method] ?? $r->pay_method) : null,
                'at' => $r->created_at?->format('H:i'),
                'seller' => $people[$r->to_agent_id ?: $r->from_agent_id] ?? null,
            ])->values()->all(),
        ];
    }
}
