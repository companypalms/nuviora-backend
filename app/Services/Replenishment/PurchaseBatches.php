<?php

namespace App\Services\Replenishment;

use App\Models\InventoryPurchase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * .212 (dueño, 05/12/2026, «apruebo»): los pedidos a proveedores. Al aprobar un plan nace uno por proveedor (PlanApproval)
 * con una compra por recibir por producto y todas sus tallas. El dueño se lo manda con «Mandar por WhatsApp»: se abre su
 * WhatsApp con el pedido escrito y él toca enviar. El sistema nunca le manda nada al proveedor (§18).
 */
class PurchaseBatches
{
    public const STATE_TEXT = ['pending' => 'Por recibir', 'partial' => 'Recibido en parte', 'received' => 'Recibido', 'cancelled' => 'Cancelado'];

    /** Los últimos pedidos, del más nuevo al más viejo, con lo que lleva cada uno. */
    public function list(int $limit = 60): array
    {
        $batches = DB::table('purchase_batches as b')->join('suppliers as s', 's.id', '=', 'b.supplier_id')->orderByDesc('b.id')->limit($limit)
            ->get(['b.*', 's.name as supplier', 's.contact_name', 's.phone']);
        $purchases = DB::table('inventory_purchases as p')->join('products as pr', 'pr.id', '=', 'p.product_id')
            ->leftJoin('warehouses as w', 'w.id', '=', 'p.warehouse_id')->whereIn('p.purchase_batch_id', $batches->pluck('id'))->orderBy('p.id')
            ->get(['p.*',
                'pr.title', 'pr.showable_name', 'w.name as warehouse'])->groupBy('purchase_batch_id');
        $sizes = DB::table('product_variants')->whereIn('product_id', $purchases->flatten()->pluck('product_id')->unique())->pluck('title', 'id');

        return $batches->map(function ($b) use ($purchases, $sizes) {
            $items = ($purchases->get($b->id) ?? collect())->map(fn ($p) => [
                'purchase_id' => (int) $p->id, 'product' => $p->showable_name ?: $p->title, 'quantity' => (int) $p->quantity,
                'sizes' => $this->sizes((array) json_decode((string) $p->expected_variants, true), $sizes),
                'warehouse' => $p->warehouse, 'status' => $p->status, 'usd' => (float) $p->total_usd,
                // 24/12/2026: qué contestó el proveedor (SupplierAnswers) y cuántas de cada talla, para «Tiene menos»
                'answer' => $p->supplier_answer ?? null, 'hour' => $p->supplier_hour ?? null, 'expected_at' => $p->expected_at ? substr((string) $p->expected_at, 0, 10) : null,
                'can_answer' => $p->status === InventoryPurchase::PENDING && empty($p->count_status),
                'by_size' => $this->bySize((array) json_decode((string) $p->expected_variants, true), (int) $p->quantity, $sizes),
            ])->values()->all();
            $state = $this->state(array_column($items, 'status'));
            // Primero se pregunta; cuando contestó todo, el mensaje es la confirmación (solo lo que sí tiene)
            $live = array_values(array_filter($items, fn ($it) => $it['status'] !== InventoryPurchase::CANCELLED));
            $answered = $live !== [] && !array_filter($live, fn ($it) => $it['answer'] === null);
            $text = $answered || !SupplierAnswers::ready() ? $this->text($b, $live ?: $items)
                : SupplierAnswers::askText((string) ($b->contact_name ?: $b->supplier), $live ?: $items, $b->trip_date, $b->expected_at);

            return [
                'id' => (int) $b->id, 'supplier_id' => (int) $b->supplier_id, 'supplier' => $b->supplier, 'forecast_id' => $b->forecast_id ? (int) $b->forecast_id : null,
                'created_at' => substr((string) $b->created_at, 0, 16), 'expected_at' => $b->expected_at, 'total_units' => (int) $b->total_units,
                'total_usd' => (float) $b->total_usd, 'sent_at' => $b->sent_at ? substr((string) $b->sent_at, 0, 16) : null,
                'state' => $state, 'state_text' => self::STATE_TEXT[$state], 'items' => $items, 'text' => $text,
                'answered' => $answered, 'trip_date' => $b->trip_date ?? null, 'confirmed_at' => ($b->confirmed_at ?? null) ? substr((string) $b->confirmed_at, 0, 16) : null,
                'whatsapp_url' => ($phone = self::waPhone($b->phone)) ? 'https://wa.me/' . $phone . '?text=' . rawurlencode($text) : null,
            ];
        })->all();
    }

    /**
     * .217 (dueño, 07/12/2026): «Por conseguir», lo que el último plan aprobado quería comprar y no tenía proveedor, por
     * producto y con sus tallas. Un producto sale de aquí cuando el dueño registra una compra suya después de aprobar el plan.
     * .235 (inventario-11; dueño, 14/12/2026: «respeta «Llega a» sin proveedor»): también dónde llega ('warehouse',
     * el almacén que quedó al aprobar), para que el «Llega a» que eligió no se pierda.
     */
    public function toGet(): array
    {
        $plan = DB::table('inventory_forecasts')->whereNotNull('approved_at')->orderByDesc('approved_at')->orderByDesc('id')->first(['id', 'approved_at']);
        if (!$plan) {
            return [];
        }
        $rows = DB::table('forecast_purchase_recommendations as r')->join('products as pr', 'pr.id', '=', 'r.product_id')
            ->where('r.forecast_id', $plan->id)->where('r.approved_qty', '>', 0)->whereNull('r.approved_supplier_id')->whereNull('r.inventory_purchase_id')
            ->orderBy('r.id')->get(['r.product_id', 'r.variant_id', 'r.approved_qty', 'r.approved_receiving_warehouse_id', 'pr.title', 'pr.showable_name']);
        $bought = DB::table('inventory_purchases')->whereIn('product_id', $rows->pluck('product_id')->unique())
            ->where('status', '<>', InventoryPurchase::CANCELLED)->where('created_at', '>=', $plan->approved_at)->pluck('product_id')->flip();
        $sizes = DB::table('product_variants')->whereIn('product_id', $rows->pluck('product_id')->unique())->pluck('title', 'id');
        // Ajuste del dueño 1 (15/12/2026): los traslados «por armar» de cada producto, que se crean solos al registrar la compra
        $toBuild = ToGetTransfers::on() ? DB::table('forecast_transfer_recommendations')->where('forecast_id', $plan->id)->whereIn('product_id', $rows->pluck('product_id')->unique())
            ->where('to_build_qty', '>', 0)->whereNull('built_at')->get(['product_id', 'approved_to_warehouse_id', 'to_build_qty'])->groupBy('product_id') : collect();
        $warehouses = DB::table('warehouses')->whereIn('id', $rows->pluck('approved_receiving_warehouse_id')->filter()
            ->merge($toBuild->flatten()->pluck('approved_to_warehouse_id'))->unique())->pluck('name', 'id');

        return $rows->reject(fn ($r) => isset($bought[$r->product_id]))->groupBy('product_id')->map(fn ($g) => [
            'product_id' => (int) $g->first()->product_id, 'product' => $g->first()->showable_name ?: $g->first()->title,
            'quantity' => (int) $g->sum('approved_qty'), 'forecast_id' => (int) $plan->id, 'approved_at' => substr((string) $plan->approved_at, 0, 16),
            'sizes' => $this->sizes($g->filter(fn ($r) => $r->variant_id)->mapWithKeys(fn ($r) => [(int) $r->variant_id => (int) $r->approved_qty])->all(), $sizes),
            'warehouse' => ($wid = $g->pluck('approved_receiving_warehouse_id')->filter()->first()) ? ($warehouses[$wid] ?? null) : null, // .235
            // ajuste del dueño 1: a dónde va cada parte («10 a Bodega Agencia: PYP»), que se crea sola al registrar la compra
            'transfers' => ($toBuild->get($g->first()->product_id) ?? collect())->groupBy('approved_to_warehouse_id')
                ->map(fn ($t, $to) => ['to' => $warehouses[$to] ?? null, 'quantity' => (int) $t->sum('to_build_qty')])->values()->all(),
        ])->values()->all();
    }

    /** El dueño tocó «Mandar por WhatsApp»: queda anotado cuándo (la primera vez). */
    public function markSent(int $id): void
    {
        DB::table('purchase_batches')->where('id', $id)->whereNull('sent_at')->update(['sent_at' => now(), 'sent_by' => Auth::id(), 'updated_at' => now()]);
    }

    /**
     * El texto del pedido para el proveedor: cada producto con sus tallas y el total (sin nombres de almacenes ni nada
     * interno). "Hola Pedro, te confirmo este pedido: …"
     */
    public function text(object $batch, array $items): string
    {
        $lines = array_map(fn ($it) => '• ' . $it['product'] . ': ' . ($it['sizes'] !== '' ? "{$it['sizes']} ({$it['quantity']})" : $it['quantity']), $items);
        $name = trim((string) ($batch->contact_name ?: $batch->supplier));

        return "Hola {$name}, te confirmo este pedido:\n" . implode("\n", $lines) . "\nTotal: {$batch->total_units} " . ((int) $batch->total_units === 1 ? 'pieza' : 'piezas')
            . ' · $' . number_format((float) $batch->total_usd, 2, ',', '.') . "\nPedido #{$batch->id}. ¡Gracias!";
    }

    /** 24/12/2026: el dueño tocó «Confirmar por WhatsApp», cuando el proveedor ya dijo qué tiene. */
    public function markConfirmed(int $id): void
    {
        DB::table('purchase_batches')->where('id', $id)->whereNull('confirmed_at')->update(['confirmed_at' => now(), 'updated_at' => now()]);
    }

    /** @return list<array{variant_id:int, title:?string, quantity:int}> lo que no dice su talla, con variant_id 0 */
    private function bySize(array $variants, int $total, $titles): array
    {
        $rest = $total - array_sum($variants);
        $rows = array_map(fn ($v, $q) => ['variant_id' => (int) $v, 'title' => (string) ($titles[$v] ?? '?'), 'quantity' => (int) $q], array_keys($variants), $variants);

        return $rest > 0 ? [...$rows, ['variant_id' => 0, 'title' => null, 'quantity' => $rest]] : $rows;
    }

    /** El número para wa.me: solo dígitos y con el código del país (un 0414… de Venezuela pasa a 58414…). */
    public static function waPhone(?string $phone): ?string
    {
        $d = preg_replace('/\D+/', '', (string) $phone);
        if (str_starts_with($d, '00')) {
            $d = substr($d, 2);
        }
        if (strlen($d) === 11 && str_starts_with($d, '0')) {
            $d = '58' . substr($d, 1);
        } elseif (strlen($d) === 10 && str_starts_with($d, '4')) {
            $d = '58' . $d;
        }

        return strlen($d) >= 10 ? $d : null;
    }

    private function sizes(array $variants, $titles): string
    {
        return implode(', ', array_map(fn ($v, $q) => ($titles[$v] ?? '?') . " {$q}", array_keys($variants), $variants));
    }

    private function state(array $statuses): string
    {
        $live = array_filter($statuses, fn ($s) => $s !== InventoryPurchase::CANCELLED);

        return match (true) {
            !$live => 'cancelled',
            !array_diff($live, [InventoryPurchase::RECEIVED]) => 'received',
            in_array(InventoryPurchase::RECEIVED, $live, true) => 'partial',
            default => 'pending',
        };
    }
}
