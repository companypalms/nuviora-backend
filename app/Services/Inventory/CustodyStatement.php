<?php

namespace App\Services\Inventory;

use App\Models\CustodyCase;
use App\Models\InventoryTransfer;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\StockCount;
use App\Models\StockCountLine;
use App\Models\User;
use App\Services\Agencies\AgencyPrivacy;
use App\Services\Agencies\AgencyRiders;
use App\Services\Agencies\RiderOwners;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * .206 El justificante de un faltante (plan aprobado el 05/12/2026: "la agencia lo ve… con cada pedido, traslado y
 * devolución, y quién lo firmó; tú lo descargas en PDF"):
 *
 * - De un conteo: el saldo firmado (el conteo aceptado anterior de ese producto y talla, o cuando quedó cierto) y, desde ahí,
 *   cada cosa que cambió lo que tenía que haber en el estante, con su prueba: lo que entró contado y firmado, cada pedido que
 *   salió con el motorizado (y el que volvió a la bodega), cada devolución confirmada, las correcciones de otros conteos y lo
 *   que se movió a mano. Suma = lo que debería haber; contra lo que contó la agencia, lo que falta y cuánto vale (al precio de
 *   venta). Si algo cambió sin dejar rastro, sale en su propia línea.
 * - De una devolución o una recepción: el historial de la pieza (el pedido, el traslado o la compra).
 */
class CustodyStatement
{
    /**
     * Revisión de la P1S2: con $forAgency, el historial sin lo que solo ve el dueño (CustodyCases::OWNER_ONLY_EVENTS).
     * .266 (dueño, 17/12/2026: «las agencias no deben poder ver ningún dato de otra agencia… ni de mis proveedores»): y sin
     * nada ajeno. La pieza de un traslado dice solo su número («Traslado #141: la agencia contó 18 de 20», sin «desde
     * <bodega>»); otra cuenta Agencia sale como «Nuviora»; la explicación de un conteo que nombre algo ajeno se cambia por la
     * de los números, y la nota de un movimiento a mano que nombre algo ajeno no viaja (como en el «Historial»). El PDF sale
     * de aquí (pdf), así que dice lo mismo.
     */
    public function forCase(CustodyCase $case, bool $forAgency = false): array
    {
        $this->owners = null; // el nombre de hoy, leído de nuevo en cada justificante
        $this->forAgency = $forAgency && $case->agency_id ? (int) $case->agency_id : null;
        $this->foreignNames = null;
        $agency = (string) (User::whereKey($case->agency_id)->value('names') ?? '');
        $piece = $this->piece((int) $case->product_id, $case->variant_id ? (int) $case->variant_id : null);
        $price = AgencyCharges::salePrice($case);
        $missing = (int) $case->quantity;
        $base = [
            'case_id' => (int) $case->id,
            'agency' => $agency,
            'piece' => $piece,
            'why' => $this->forAgency && $case->transfer_id ? app(CustodyCases::class)->agencyWhy($case) : (string) $case->why,
            // .224: quién tenía la pieza (null: sin motorizado anotado); ajuste del 15/12/2026: con su nombre de hoy si cambió
            'rider' => $this->riderText($case),
            'missing' => $missing,
            'price' => round($price, 2),
            'value' => round($missing * $price, 2),
            'status' => $case->status,
            'decision' => $case->decision,
        ];
        if ($case->kind === 'count_short' && $case->count_id) {
            $s = $base + ['kind' => 'count'] + $this->forCount($case);
            $explanation = $case->explanation;
            // .266: la explicación la escribió la IA para el dueño; si nombra algo ajeno a la agencia, ella lee la de los números
            if ($this->forAgency && $explanation && AgencyPrivacy::mentionsForeign((string) $explanation, $this->forAgency)) {
                $explanation = null;
            }

            // .207: el faltante en palabras simples (la IA lo escribe de noche; mientras tanto, con los números)
            return $s + ['explanation' => $explanation ?: Watch\Watchman::plainExplanation($s)];
        }

        return $base + ['kind' => 'history', 'history' => app(CustodyCases::class)->history($case, $forAgency)];
    }

    public function pdf(CustodyCase $case, bool $forAgency = false): string
    {
        $options = new Options();
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml(view('custody.statement-pdf', ['s' => $this->forCase($case, $forAgency), 'today' => now()->format('d/m/Y g:i A')])->render(), 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->render();

        return $dompdf->output();
    }

    /** El conteo: el saldo firmado, cada cambio con su prueba, lo que debería haber y lo que contó. */
    private function forCount(CustodyCase $case): array
    {
        $count = StockCount::findOrFail($case->count_id);
        $w = (int) $case->warehouse_id;
        $p = (int) $case->product_id;
        $v = $case->variant_id ? (int) $case->variant_id : null;
        $line = StockCountLine::where('count_id', $count->id)->where('product_id', $p)
            ->when($v, fn ($q) => $q->where('variant_id', $v), fn ($q) => $q->whereNull('variant_id'))->firstOrFail();
        $t1 = $count->submitted_at ?? $count->updated_at;
        $users = $this->users();
        $this->currentCount = (int) $count->id;

        // El saldo firmado: el conteo aceptado anterior de ese producto y talla; si no hay, cuando quedó cierto
        $prev = StockCountLine::query()->join('stock_counts as c', 'c.id', '=', 'stock_count_lines.count_id')
            ->where('c.warehouse_id', $w)->where('c.status', 'accepted')->where('c.id', '<>', $count->id)->where('c.submitted_at', '<', $t1)
            ->where('stock_count_lines.product_id', $p)
            ->when($v, fn ($q) => $q->where('stock_count_lines.variant_id', $v), fn ($q) => $q->whereNull('stock_count_lines.variant_id'))
            ->orderByDesc('c.submitted_at')->first(['stock_count_lines.final', 'c.id as count_id', 'c.submitted_at', 'c.signed_by', 'c.kind']);
        $events = collect();
        if ($prev) {
            $t0 = Carbon::parse($prev->submitted_at);
            $balance = (int) $prev->final;
            $balanceText = ($prev->kind === 'owner' ? 'Conteo que te pasó la agencia, anotado el ' : 'Conteo firmado el ') . $this->when($t0)
                . ($prev->kind !== 'owner' ? ' por ' . ($users[$prev->signed_by] ?? 'la agencia') : '');
            $events = $this->events($w, $p, $v, $t0, $t1, (int) $prev->count_id);
        } else {
            $inv = DB::table('inventories')->where('warehouse_id', $w)->where('product_id', $p)->first(['verified_at', 'verified_source', 'verified_by']);
            $t0 = $inv && $inv->verified_at ? Carbon::parse($inv->verified_at) : $t1->copy()->subDays(7);
            $events = $this->events($w, $p, $v, $t0, $t1, null);
            $balance = $inv && $inv->verified_source === 'zero' ? 0 : (int) $line->expected - (int) $events->sum('qty');
            $balanceText = match ($inv->verified_source ?? null) {
                'zero' => 'Quedó en 0 el ' . $this->when($t0) . ': desde ahí todo lo que entró se contó y se firmó',
                'owner' => 'Lo marcaste como cierto el ' . $this->when($t0),
                default => 'Desde el ' . $this->when($t0),
            };
        }
        $sum = $balance + (int) $events->sum('qty');
        $unexplained = (int) $line->expected - $sum;
        if ($unexplained !== 0) {
            $events->push(['at' => $this->when($t1), 'qty' => $unexplained, 'text' => 'Cambió sin un movimiento que lo explique (revísalo en Inventario › Historial)']);
        }

        return [
            'balance' => ['qty' => $balance, 'text' => $balanceText],
            'lines' => $events->values()->all(),
            'expected' => (int) $line->expected,
            'counted' => (int) $line->final,
            'counted_text' => 'Contó la agencia: firmado el ' . $this->when($t1) . ' por ' . ($users[$count->signed_by] ?? 'la agencia')
                . ($line->recount !== null && $line->recount !== $line->counted ? " (primero contó {$line->counted}, al recontar {$line->recount})" : ''),
        ];
    }

    /**
     * Lo que cambió lo que tenía que haber en el estante entre $t0 y $t1 (lo del almacén + lo apartado en la bodega - lo que
     * no ha vuelto), cada cosa con su prueba.
     */
    private function events(int $w, int $p, ?int $v, Carbon $t0, Carbon $t1, ?int $excludeCount): Collection
    {
        $out = collect();
        $sameVariant = fn ($q, $col = 'variant_id') => $v ? $q->where($col, $v) : $q->whereNull($col);
        $users = $this->users();

        // 1. Lo que entró o salió del almacén (sin los pedidos, que van aparte, ni los movimientos internos de revisión)
        $moves = DB::table('inventory_movements')->where('product_id', $p)->where(fn ($q) => $sameVariant($q))
            ->where('created_at', '>', $t0)->where('created_at', '<=', $t1)->where('status', '<>', 'cancelled')
            ->where(fn ($q) => $q->where('to_warehouse_id', $w)->orWhere('from_warehouse_id', $w))
            ->where(fn ($q) => $q->whereNull('reference_type')->orWhereNotIn('reference_type', [OrderStock::REFERENCE, 'ReviewIntake', 'PuntoCero']))
            ->orderBy('created_at')->orderBy('id')->get();
        $byTransfer = [];
        foreach ($moves as $m) {
            $delta = $this->delta($m, $w);
            if ($delta === 0) {
                continue;
            }
            if ($m->reference_type === 'StockCount' && $excludeCount && (int) $m->reference_id === $excludeCount) {
                continue; // la corrección del conteo del saldo firmado ya está en el saldo
            }
            if ($m->reference_type === 'DefectiveReview' && preg_match('/no volvió|faltó/u', (string) $m->notes)) {
                continue; // la baja de un faltante: ya no estaba en el estante
            }
            if (in_array($m->reference_type, [InventoryTransfer::REFERENCE, 'InventoryPurchase'], true)) {
                $byTransfer[$m->reference_type . '|' . (int) $m->reference_id] = ($byTransfer[$m->reference_type . '|' . (int) $m->reference_id] ?? 0) + $delta;
                continue;
            }
            // .266: la nota escrita a mano la sigue leyendo la agencia (respuesta 3 del dueño), salvo la que nombre a otra agencia,
            // otra bodega o un proveedor (también la de un traslado viejo hecho a mano, sin número): la misma regla del «Historial»
            $notes = $m->notes && $this->forAgency && AgencyPrivacy::mentionsAny((string) $m->notes, $this->foreign()) ? null : $m->notes;
            $text = match ($m->reference_type) {
                'StockCount' => "Corrección del conteo #{$m->reference_id}",
                'DefectiveReview' => 'Pieza dañada que se dio de baja',
                default => ($delta > 0 ? 'Entrada' : 'Salida') . ' a mano' . ($m->user_id ? ' (' . ($users[$m->user_id] ?? '') . ')' : '') . ($notes ? ": {$notes}" : ''),
            };
            $out->push(['at' => $this->when(Carbon::parse($m->created_at)), 'qty' => $delta, 'text' => $text, 'sort' => $m->created_at]);
        }
        // Lo que entró de un traslado o una compra cuenta lo que llegó (lo que faltó quedó aparte, como faltante)
        foreach ($byTransfer as $key => $delta) {
            [$ref, $id] = explode('|', $key);
            $id = (int) $id;
            $isTransfer = $ref === InventoryTransfer::REFERENCE;
            $row = $isTransfer ? InventoryTransfer::find($id) : DB::table('inventory_purchases')->where('id', $id)->first();
            $short = (int) DB::table('custody_cases')->where($isTransfer ? 'transfer_id' : 'purchase_id', $id)
                ->where('kind', $isTransfer ? 'transfer_short' : 'purchase_short')->where('warehouse_id', $w)
                ->where('product_id', $p)->where(fn ($q) => $sameVariant($q))->where('created_at', '>', $t0)->sum('quantity');
            $qty = $delta - ($delta > 0 ? $short : 0);
            $at = $row && $row->received_at ? Carbon::parse($row->received_at) : $t1;
            if ($qty !== 0) {
                $out->push(['at' => $this->when($at), 'qty' => $qty, 'sort' => $at->format('Y-m-d H:i:s'),
                    'text' => ($qty > 0 ? 'Entró: ' : 'Salió: ') . ($isTransfer ? 'traslado' : 'compra') . " #{$id}"
                        . ($row && $row->counted_at ? ', contado y firmado por ' . ($users[$row->counted_by] ?? 'la agencia') : '')]);
            }
        }

        // 2. Los pedidos: salir con el motorizado le quita la pieza al estante; volver a la bodega (sin devolverla), se la pone
        $street = DB::table('statuses')->whereIn('description', HoldRelease::STREET)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $statuses = DB::table('statuses')->pluck('description', 'id');
        $delivered = (int) DB::table('statuses')->where('description', \App\Constants\OrderStatus::ENTREGADO)->value('id');
        $orderIds = DB::table('inventory_movements')->where('reference_type', OrderStock::REFERENCE)->where('product_id', $p)
            ->where(fn ($q) => $sameVariant($q))->where(fn ($q) => $q->where('from_warehouse_id', $w)->orWhere('to_warehouse_id', $w))
            ->where('created_at', '<=', $t1)->distinct()->pluck('reference_id')->all();
        $logs = DB::table('order_tracking_comprehensive_logs')->whereIn('order_id', $orderIds ?: [0])
            ->where('created_at', '>', $t0)->where('created_at', '<=', $t1)->orderBy('created_at')->orderBy('id')->get();
        foreach ($logs as $log) {
            $from = in_array((int) $log->from_status_id, $street, true);
            $to = in_array((int) $log->to_status_id, $street, true);
            if ($from === $to || (int) $log->to_status_id === $delivered) {
                continue; // entregado: la pieza ya no vuelve al estante
            }
            $at = Carbon::parse($log->created_at);
            $held = $this->held((int) $log->order_id, $w, $p, $v, $to ? $at : $at->copy()->addMinute());
            if ($held <= 0) {
                continue;
            }
            $order = Order::find($log->order_id);
            $label = $order?->number_label ?? "#{$log->order_id}";
            $now = $order ? (string) ($statuses[$order->status_id] ?? '') : '';
            $out->push(['at' => $this->when($at), 'qty' => $to ? -$held : $held, 'sort' => $log->created_at,
                'text' => $to ? "Salió con el motorizado: pedido {$label}" . ($now ? " (hoy: {$now})" : '') . ($log->user_id ? ' · lo marcó ' . ($users[$log->user_id] ?? '') : '')
                    : "Volvió a la bodega con el pedido {$label} (pasó a «" . ($statuses[$log->to_status_id] ?? '') . '»)']);
        }

        // 3. Lo que volvió y la agencia confirmó, lo que volvió a salir con su pedido y los faltantes de otros conteos
        // P1S2 (P1): también lo apartado por una «Falta» (puede ser de una pieza «Por confirmar», que no está en revisión)
        $cases = CustodyCase::where('warehouse_id', $w)->where('product_id', $p)->where(fn ($q) => $sameVariant($q))
            ->where(fn ($q) => $q->whereIn('kind', CustodyCases::IN_REVIEW_KINDS)->orWhereNotNull('owed_held_at'))->where('updated_at', '>', $t0)->get();
        foreach ($cases as $case) {
            $source = $case->order_id ? 'pedido ' . (Order::find($case->order_id)?->number_label ?? "#{$case->order_id}")
                : ($case->transfer_id ? "traslado #{$case->transfer_id}" : ($case->purchase_id ? "compra #{$case->purchase_id}" : "conteo #{$case->count_id}"));
            // Revisión de la P1S2 (trampa 7): de una pieza que no está en revisión («Por confirmar»: la sigue apartando su
            // pedido) solo cuenta lo apartado por su «Falta»; sus «Llegó» no cambian lo que debería haber en el estante
            $onlyShort = !in_array($case->kind, CustodyCases::IN_REVIEW_KINDS, true);
            foreach ($case->events ?? [] as $e) {
                if ($onlyShort && !in_array($e['kind'] ?? '', ['owed_short', 'owed_short_back'], true)) {
                    continue;
                }
                $at = Carbon::parse($e['at']);
                if ($at->lte($t0) || $at->gt($t1)) {
                    continue;
                }
                $qty = (int) ($e['qty'] ?? 0);
                $row = match (true) {
                    $e['kind'] === 'arrived' && $qty > 0 => [$qty, ($case->order_id ? 'Volvió' : 'Apareció') . ": {$source}" . (!empty($e['damaged']) ? ' (dañada)' : '')
                        . ', confirmado por ' . ($users[$e['by'] ?? 0] ?? 'la agencia')],
                    $e['kind'] === 'undone' && $qty > 0 => [-$qty, "Se deshizo la confirmación: {$source}"],
                    $e['kind'] === 'reclaimed' && $qty > 0 => [$qty, "Volvió y salió otra vez con su pedido: {$source}"],
                    // P1S2 (P1): la pieza en «Falta» (la tiene el motorizado) no cuenta en el estante, y vuelve si aparece
                    $e['kind'] === 'owed_short' && $qty > 0 => [-$qty, "Falta: {$source} (la tiene " . ($this->riderText($case) ?? 'el motorizado') . '): no está en el estante'],
                    $e['kind'] === 'owed_short_back' && $qty > 0 => [$qty, "Volvió la pieza que faltaba: {$source}"],
                    $e['kind'] === 'decided' && ($e['decision'] ?? null) === 'origin' && $qty > 0 => [$qty, "Se quedó en el origen: {$source}"],
                    $e['kind'] === 'opened' && $case->kind === 'count_short' && (int) $case->count_id !== (int) $excludeCount
                        && (int) $case->count_id !== (int) $this->currentCount => [-(int) $case->quantity, "Faltó en el conteo #{$case->count_id}"],
                    default => null,
                };
                if ($row) {
                    $out->push(['at' => $this->when($at), 'qty' => $row[0], 'text' => $row[1], 'sort' => $at->format('Y-m-d H:i:s')]);
                }
            }
        }

        return $out->sortBy('sort')->map(fn ($r) => ['at' => $r['at'], 'qty' => $r['qty'], 'text' => $r['text']])->values();
    }

    /** El conteo del faltante que se está explicando (sus propias piezas no son un cambio). */
    private ?int $currentCount = null;

    /** .266: la agencia que va a leer este justificante (null: el dueño). */
    private ?int $forAgency = null;

    /** .266: lo que esa agencia no debe leer (AgencyPrivacy::foreignNames), leído una vez por justificante. */
    private ?array $foreignNames = null;

    /** @return array<int, string> */
    private function foreign(): array
    {
        return $this->foreignNames ??= $this->forAgency ? AgencyPrivacy::foreignNames($this->forAgency) : [];
    }

    /**
     * Los nombres de las cuentas en este justificante (id => nombre). .266: para la agencia, otra cuenta Agencia (por ejemplo,
     * la que contó y firmó un traslado que salió de su bodega) sale como «Nuviora».
     */
    private function users(): \Illuminate\Support\Collection
    {
        return $this->forAgency ? collect(AgencyPrivacy::userNames($this->forAgency)) : User::pluck('names', 'id');
    }

    /** Lo que apartaba un pedido de ese producto y talla en ese almacén en ese momento. */
    private function held(int $orderId, int $w, int $p, ?int $v, Carbon $at): int
    {
        $warehouse = "CASE WHEN movement_type = 'out' THEN from_warehouse_id ELSE to_warehouse_id END";

        return (int) DB::table('inventory_movements')->where('reference_type', OrderStock::REFERENCE)->where('reference_id', $orderId)
            ->where('product_id', $p)->where(fn ($q) => $v ? $q->where('variant_id', $v) : $q->whereNull('variant_id'))
            ->whereIn('movement_type', ['out', 'in'])->where('status', 'completed')->where('created_at', '<=', $at)
            ->whereRaw("{$warehouse} = ?", [$w])
            ->sum(DB::raw("CASE WHEN movement_type = 'out' THEN quantity ELSE -quantity END"));
    }

    /** Cuánto cambió el stock de este almacén con un movimiento. */
    private function delta(object $m, int $w): int
    {
        $q = (int) $m->quantity;

        return match ($m->movement_type) {
            'in' => (int) $m->to_warehouse_id === $w ? $q : 0,
            'out' => (int) $m->from_warehouse_id === $w ? -$q : 0,
            'transfer' => ((int) $m->to_warehouse_id === $w ? $q : 0) - ((int) $m->from_warehouse_id === $w ? $q : 0),
            'adjustment' => preg_match('/Old:\s*(-?\d+),\s*New:\s*(-?\d+)/', (string) $m->notes, $hit) ? (int) $hit[2] - (int) $hit[1] : 0,
            default => 0,
        };
    }

    /**
     * Ajuste del dueño (15/12/2026): quién tenía la pieza, como se lee en el justificante. El nombre con que salió
     * (custody_cases.rider_name) y, si después la agencia le corrigió el nombre en «Mis motorizados», entre paréntesis el de
     * hoy: «Pedro (hoy: Pedro G.)». Solo mayúsculas o espacios distintos no es otro nombre. Null: sin motorizado anotado.
     * Revisión (15/12/2026, ya con la rama del motorizado renombrado en main, .237): el de hoy sale de la regla de quién tiene
     * cada pieza (Agencies\RiderOwners::label), la misma de «Piezas en la calle» (CustodyCases): la fila que la pieza copió del
     * pedido (agency_rider_id, S6) o, si solo guardó el nombre (antes de la lista, o con la lista apagada), la fila que tenía ese
     * nombre cuando salió. Un nombre que ninguna fila tuvo nunca, o una fila que ya no existe: solo el nombre con que salió.
     */
    private function riderText(CustodyCase $case): ?string
    {
        $then = $case->rider_name !== null ? AgencyRiders::clean((string) $case->rider_name) : null;
        if ($then === null || !$case->agency_id) {
            return $then;
        }
        $this->owners ??= new RiderOwners();
        $today = AgencyRiders::clean($this->owners->label((int) $case->agency_id, $case->getAttribute('agency_rider_id'), (string) $case->rider_name,
            $case->left_at ?? $case->created_at));
        if ($today === null || AgencyRiders::key($today) === AgencyRiders::key($then)) {
            return $then;
        }

        return "{$then} (hoy: {$today})";
    }

    /** Revisión (15/12/2026): de quién es cada pieza (RiderOwners), leído una vez por agencia en cada justificante. */
    private ?RiderOwners $owners = null;

    private function piece(int $productId, ?int $variantId): string
    {
        $p = DB::table('products')->where('id', $productId)->first(['title', 'showable_name']);
        $name = trim(preg_replace('/\p{Cf}/u', '', (string) ($p ? ($p->title ?: $p->showable_name) : "producto {$productId}")));
        $size = $variantId ? ProductVariant::whereKey($variantId)->value('title') : null;

        return $name . ($size ? " (talla {$size})" : '');
    }

    private function when(?Carbon $at): string
    {
        if (!$at) {
            return '';
        }
        $at = $at->copy()->setTimezone(config('app.timezone'));

        return $at->format('d/m g:i') . ($at->format('A') === 'AM' ? ' a. m.' : ' p. m.');
    }
}
