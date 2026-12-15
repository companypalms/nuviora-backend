<?php

namespace App\Services\Inventory;

use App\Constants\OrderStatus;
use App\Models\CustodyCase;
use App\Models\Order;
use App\Models\User;
use App\Services\Agencies\AgencyRiders;
use App\Services\Agencies\RiderOwners;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * .224 «Lo que el motorizado no ha devuelto» (dueño, 14/12/2026: «debe ser algo muy utilizable, muy fácil de entender, muy
 * visible, que el motorizado no ha devuelto. Deben ser algo que se vea en el Kanban de las agencias para que las agencias
 * estén fastidiando y repitiéndole al motorizado que tiene que devolver el producto y que nunca pase por alto eso»; «no le
 * deja de aparecer el aviso a la agencia hasta que el motorizado regrese el producto»): lo que lee la barra fija de la
 * agencia (GET /custody/rider-bar). Sin montos: la agencia no ve precios.
 *
 * 1. Lo que debe cada motorizado: las piezas «Por devolver» de la agencia (las devoluciones y la pieza de un cambio,
 *    CustodyCases::RETURN_KINDS) que siguen abiertas (CustodyCases::OPEN), agrupadas por el motorizado que la tenía al
 *    abrirse el caso. Abiertas son: pending (en plazo, o vencida sin responder todavía), extended (plazo extra: «El
 *    motorizado todavía la tiene», «La tiene el cliente» u «Otro»), late (vencida) y missing («Se perdió o se dañó en la
 *    calle»: la decide el dueño, pero todavía no decidió). «Esperar» del dueño la deja abierta. Solo sale cuando la
 *    agencia la confirma (returned) o el dueño decide «Apareció» (found), «Pérdida» (lost) o «Descontar a la agencia»
 *    (charged). Esas piezas solo nacen con «Por devolver» encendido.
 *    Revisión de la .224: si el pedido vuelve a salir con ella (reclaimed) sin que la agencia la confirmara, NO sale: sigue
 *    como «La pieza de #1240 la tiene Pedro: ¿ya te la trajo?» (owedItem) hasta que la agencia toque «Sí, ya la trajo», el
 *    dueño la cierre o el pedido vuelva a salir (o se entregue) con ese mismo motorizado (CustodyCases::settleOwed).
 *    S1 (dueño, 15/12/2026): también las piezas «Por confirmar» (el pedido volvió de la calle como novedad o reprogramado y
 *    la sigue apartando): «Pedro tiene 1 pieza por confirmar», con la misma señal (ámbar en plazo, roja vencida). La
 *    novedad que ya está «Por confirmar» no se repite en la parte 2.
 * 2. Lo que sigue con el motorizado después del cierre: los pedidos de la agencia en «Asignado a repartidor» o «En ruta», y
 *    en «Novedades» si salieron con el motorizado (CustodyCases::leftWithRider), con la regla 60 (HoldRelease::afterClose:
 *    de un día anterior, o de hoy si la agencia ya cerró; el día libre de la agencia no sale, como en «Tu día» y en su
 *    tarjeta). Funciona aunque «Por devolver» esté apagado.
 *
 * Arreglo de la .232 (.237; motorizado sin teléfono, dueño 15/12/2026): cada pieza es de UN solo motorizado (Agencies\RiderOwners) y
 * la barra dice su nombre de HOY: si la agencia corrigió «Pedro» a «Pedro G.», dice «Pedro G. 1» (antes seguía diciendo
 * «Pedro 1»), y un «Pedro» nuevo no aparece debiendo lo de antes de existir. Lo que salió con un nombre suelto (sin fila de
 * «Mis motorizados», ni ahora ni antes) dice el nombre con que salió. Cada grupo trae rider_id (la fila, o null).
 */
class RiderDebts
{
    /**
     * Revisión de la .224: los nombres de productos y tallas que ya se leyeron en esta consulta (la barra se pide cada minuto
     * por cada agencia abierta: se leen de una vez, no uno por pieza).
     *
     * @var array{products: array<int, string>, variants: array<int, string>}
     */
    private array $names = ['products' => [], 'variants' => []];

    public function __construct(private CustodyCases $custody, private OrderStock $stock)
    {
    }

    public function forAgency(int $agencyId): array
    {
        return [
            'agency_id' => $agencyId,
            'switch_on' => CustodyCases::enabled(),
            'owed' => $this->owed($agencyId),
            'street' => $this->street($agencyId),
            // S10: lo que le llegó y espera que lo cuente («Mercancía por contar», sin cantidades) y la pregunta de un número que
            // todavía no respondió. Revisión de la S10 (regresiones 4): si eso falla, la barra de la .224 sigue saliendo sin ello
            'receipts' => $this->safely(fn () => app(Receipts::class)->barFor($agencyId), ['count' => 0, 'items' => []]),
            'shelf_check' => $this->safely(fn () => app(ShelfChecks::class)->pendingFor($agencyId), null),
            'checked_at' => now()->toIso8601String(),
        ];
    }

    /** Revisión de la S10: lo nuevo de la barra no tumba lo que ya funcionaba (el error queda en el registro). */
    private function safely(callable $read, mixed $fallback): mixed
    {
        try {
            return $read();
        } catch (\Throwable $e) {
            report($e);

            return $fallback;
        }
    }

    /** Sin agencia (el dueño sin ?agency_id=): la barra vacía, con la misma forma. */
    public function empty(): array
    {
        return ['agency_id' => null, 'switch_on' => CustodyCases::enabled(), 'owed' => ['pieces' => 0, 'to_confirm' => 0, 'overdue_pieces' => 0, 'summary' => '', 'riders' => []],
            'street' => ['count' => 0, 'orders' => []], 'receipts' => ['count' => 0, 'items' => []], 'shelf_check' => null,
            'checked_at' => now()->toIso8601String()];
    }

    /** 1. Lo que debe cada motorizado, agrupado (el que tiene vencidas y más piezas, primero). */
    public function owed(int $agencyId): array
    {
        // S1: también las piezas «Por confirmar» (las novedades y los reprogramados que salieron con el motorizado)
        // P1S2 (S2): la que llegó dañada sí volvió (la decide el dueño): no la debe el motorizado
        $cases = CustodyCase::where('agency_id', $agencyId)->whereIn('kind', CustodyCases::RIDER_KINDS)->whereIn('status', CustodyCases::OPEN)
            ->when(CustodyCases::p1s2Ready(), fn ($q) => $q->whereNull('damaged_at'))->orderBy('created_at')->orderBy('id')->get()->filter(fn (CustodyCase $c) => $c->remaining() > 0);
        // Revisión de la .224: también la pieza que el pedido volvió a usar sin que la agencia confirmara que llegó (sigue
        // hasta que la confirme, o se quita sola si el pedido vuelve a salir con el mismo motorizado: CustodyCases::settleOwed)
        $owed = CustodyCase::where('agency_id', $agencyId)->whereIn('owed_state', CustodyCases::OWED_OPEN)->where('owed_qty', '>', 0)
            ->orderBy('owed_at')->orderBy('id')->get();
        $all = $cases->concat($owed);
        $orders = Order::whereIn('id', $all->pluck('order_id')->filter()->unique()->all())->pluck('name', 'id');
        $this->loadNames($all->pluck('product_id')->all(), $all->pluck('variant_id')->filter()->all());

        // Arreglo de la .232 (.237): por motorizado (su fila, con su nombre de hoy), no por el nombre con que salió
        $owners = (new RiderOwners())->load([$agencyId]);
        $groups = [];
        foreach ($cases->map(fn ($c) => [$c, false])->concat($owed->map(fn ($c) => [$c, true])) as [$case, $isOwed]) {
            $riderId = $owners->owner((int) $case->agency_id, $case->getAttribute('agency_rider_id'), $case->rider_name, $case->left_at ?? $case->created_at);
            $rider = $owners->label((int) $case->agency_id, $riderId, $case->rider_name);
            $key = $riderId !== null ? "id:{$riderId}" : ($rider !== null ? 'name:' . AgencyRiders::key($rider) : '');
            $groups[$key] ??= ['rider' => $rider, 'rider_id' => $riderId, 'label' => $rider ?? AgencyRiders::NONE, 'pieces' => 0, 'to_confirm' => 0, 'overdue_pieces' => 0,
                'overdue' => false, 'items' => []];
            $item = $isOwed ? $this->owedItem($case, $orders[$case->order_id] ?? null, $rider) : $this->item($case, $orders[$case->order_id] ?? null);
            $groups[$key]['items'][] = $item;
            $groups[$key]['pieces'] += $item['quantity'];
            $groups[$key]['to_confirm'] += !$isOwed && $case->kind === CustodyCases::HOLD ? $item['quantity'] : 0; // S1
            $groups[$key]['overdue_pieces'] += $item['overdue'] ? $item['quantity'] : 0;
            $groups[$key]['overdue'] = $groups[$key]['overdue'] || $item['overdue'];
        }
        foreach ($groups as &$g) {
            usort($g['items'], fn ($a, $b) => [$b['overdue'], $a['since_at'], $a['case_id']] <=> [$a['overdue'], $b['since_at'], $b['case_id']]);
        }
        unset($g);
        $groups = array_values($groups);
        usort($groups, fn ($a, $b) => [$b['overdue'], $b['pieces'], $a['rider'] === null, $a['label']] <=> [$a['overdue'], $a['pieces'], $b['rider'] === null, $b['label']]);

        return [
            'pieces' => array_sum(array_column($groups, 'pieces')),
            'to_confirm' => array_sum(array_column($groups, 'to_confirm')), // S1: de ellas, las «Por confirmar»
            'overdue_pieces' => array_sum(array_column($groups, 'overdue_pieces')),
            'summary' => $this->summary($groups),
            'riders' => $groups,
        ];
    }

    /** 2. Lo que sigue con el motorizado después del cierre (el más viejo primero). */
    public function street(int $agencyId): array
    {
        $st = DB::table('statuses')->whereIn('description', [...HoldRelease::STREET, OrderStatus::NOVEDADES])->pluck('description', 'id');
        $orders = $st->isEmpty() ? collect() : Order::where('agency_id', $agencyId)->whereIn('status_id', $st->keys()->all())->orderBy('id')->get();
        $agency = User::find($agencyId);
        if ($orders->isEmpty() || HoldRelease::restToday($agency)) {
            return ['count' => 0, 'orders' => []];
        }
        // Desde cuándo está en su estado de ahora (como la regla 60)
        $entered = DB::table('order_tracking_comprehensive_logs as l')->join('orders as o', 'o.id', '=', 'l.order_id')
            ->whereIn('l.order_id', $orders->pluck('id')->all())->whereColumn('l.to_status_id', 'o.status_id')
            ->groupBy('l.order_id')->selectRaw('l.order_id, MAX(l.created_at) AS entered_at')->pluck('entered_at', 'l.order_id');

        // Las «Novedades» cuentan solo si salieron con el motorizado (de una vez para todas)
        $novedades = $orders->filter(fn ($o) => $st[$o->status_id] === OrderStatus::NOVEDADES)->pluck('id')->all();
        $leftAt = $this->custody->leftWithRiderMany($novedades);
        // S1: la novedad que ya tiene su pieza «Por confirmar» está arriba, con lo que debe cada motorizado: no se repite aquí
        $confirming = $novedades ? CustodyCase::whereIn('order_id', $novedades)->where('kind', CustodyCases::HOLD)->whereIn('status', CustodyCases::OPEN)
            ->pluck('order_id')->map(fn ($id) => (int) $id)->flip()->all() : [];
        // Revisión de la .224: la logística propia y lo que lleva cada pedido, de una vez para todos
        $ownRider = array_flip($this->stock->withRiderMany($orders->pluck('id')->all()));
        $lines = DB::table('order_products')->whereIn('order_id', $orders->pluck('id')->all())->whereNotNull('product_id')->orderBy('id')
            ->get(['order_id', 'product_id', 'variant_id', 'quantity'])->groupBy('order_id');
        $this->loadNames($lines->flatten(1)->pluck('product_id')->all(), $lines->flatten(1)->pluck('variant_id')->filter()->all());
        $owners = (new RiderOwners())->load([$agencyId]); // arreglo de la .232 (.237): el nombre de hoy de quien lo lleva

        $out = [];
        foreach ($orders as $order) {
            $status = (string) $st[$order->status_id];
            $left = $leftAt[(int) $order->id] ?? null;
            if ($status === OrderStatus::NOVEDADES && ($left === null || isset($confirming[(int) $order->id]))) {
                continue; // la novedad que nunca salió de la bodega no está con el motorizado (S1: o ya está arriba, «Por confirmar»)
            }
            $since = Carbon::parse($entered[$order->id] ?? $order->updated_at ?? now());
            if (!HoldRelease::afterClose($since, $agency)) {
                continue;
            }
            if (isset($ownRider[(int) $order->id])) {
                continue; // la logística propia tiene sus propios plazos de retorno (Logistics\Returns)
            }
            $rider = $owners->label($agencyId, $order->getAttribute('agency_rider_id'), $order->getAttribute('rider_name'), $order->getAttribute('rider_at'));
            $out[] = [
                'order_id' => (int) $order->id,
                'order' => $order->number_label,
                'rider' => $rider,
                'rider_label' => $rider ?? AgencyRiders::NONE,
                'status' => $status,
                'since_at' => $since->toIso8601String(),
                'since' => $this->custody->near($since),
                'label' => $status . ' desde ' . $this->sinceWords($since),
                'left_at' => $left?->toIso8601String(),
                'products' => $this->products($lines[$order->id] ?? collect()),
            ];
        }
        usort($out, fn ($a, $b) => [Carbon::parse($a['since_at'])->timestamp, $a['order_id']] <=> [Carbon::parse($b['since_at'])->timestamp, $b['order_id']]);

        return ['count' => count($out), 'orders' => $out];
    }

    /** Una pieza, como la lee la barra (sin montos). */
    private function item(CustodyCase $c, ?string $orderName): array
    {
        $deadline = $c->status === 'extended' ? $c->extended_until : $c->due_at;
        $overdue = $c->status === 'late' || ($deadline !== null && $deadline->lt(now()));
        $since = $c->created_at ?? $c->left_at ?? now();

        return [
            'case_id' => (int) $c->id,
            'kind' => $c->kind,
            'order_id' => (int) $c->order_id,
            'order' => '#' . ltrim((string) ($orderName ?? $c->order_id), '#'),
            'product' => $this->label((int) $c->product_id, null),
            'size' => $c->variant_id ? (string) ($this->names['variants'][(int) $c->variant_id] ?? '') : null,
            'quantity' => $c->remaining(),
            'why' => (string) $c->why,
            'status' => $c->status,
            'overdue' => $overdue,
            'signal' => $overdue ? 'red' : 'amber',
            'signal_label' => match (true) {
                $overdue => 'Vencida',
                $deadline !== null && $c->status === 'extended' => 'Plazo extra hasta ' . $this->custody->near($deadline),
                $deadline !== null => 'Vence ' . $this->custody->near($deadline),
                default => 'Por devolver',
            },
            'deadline' => $deadline ? $this->custody->near($deadline) : null,
            'deadline_at' => $deadline?->toIso8601String(),
            'since_at' => $since->toIso8601String(),
            'elapsed' => self::elapsed($since),
            'left_at' => $c->left_at?->toIso8601String(),
            // La agencia la confirma en «Por recibir»; lo que dijo que se perdió en la calle ya no está ahí (lo decide el dueño)
            'in_column' => in_array($c->status, CustodyCases::IN_COLUMN, true),
            'note' => $this->note($c),
            'owed' => false,
            'question' => null,
            // S1: la pieza sigue apartada para su pedido; se confirma con «Llegó» en «Por recibir» (o «Nunca salió»)
            'to_confirm' => $c->kind === CustodyCases::HOLD,
        ];
    }

    /**
     * Revisión de la .224 (dueño: «no le deja de aparecer el aviso a la agencia hasta que el motorizado regrese el producto»):
     * la pieza que el pedido volvió a usar sin que la agencia confirmara que llegó. No está en «Por recibir»: se confirma aquí
     * mismo, en la barra («Sí, ya la trajo», POST /custody/owed). Si además falta (el pedido salió con otro motorizado o la
     * soltó), va en rojo, «Falta», y lo sabe el dueño. Sin montos.
     */
    private function owedItem(CustodyCase $c, ?string $orderName, ?string $rider): array
    {
        $missing = $c->owed_state === 'missing';
        $deadline = $this->custody->owedDeadline($c);
        $overdue = $missing || ($deadline !== null && $deadline->lt(now()));
        $since = $c->created_at ?? $c->owed_at ?? now();
        $order = '#' . ltrim((string) ($orderName ?? $c->order_id), '#');
        $who = $rider ?? 'el motorizado';

        return [
            'case_id' => (int) $c->id,
            'kind' => $c->kind,
            'order_id' => (int) $c->order_id,
            'order' => $order,
            'product' => $this->label((int) $c->product_id, null),
            'size' => $c->variant_id ? (string) ($this->names['variants'][(int) $c->variant_id] ?? '') : null,
            'quantity' => (int) $c->owed_qty,
            'why' => (string) $c->why,
            'status' => $missing ? 'owed_missing' : 'owed',
            'overdue' => $overdue,
            'signal' => $overdue ? 'red' : 'amber',
            'signal_label' => match (true) {
                $missing => 'Falta',
                $overdue => 'Vencida',
                $deadline !== null => 'Vence ' . $this->custody->near($deadline),
                default => 'Por devolver',
            },
            'deadline' => $deadline ? $this->custody->near($deadline) : null,
            'deadline_at' => $deadline?->toIso8601String(),
            'since_at' => $since->toIso8601String(),
            'elapsed' => self::elapsed($since),
            'left_at' => $c->left_at?->toIso8601String(),
            'in_column' => false,
            'note' => match (true) {
                // Segunda revisión de la .224: la pieza sin motorizado anotado que volvió a salir (no se sabe quién la tenía)
                !$missing && $c->owed_note !== null => "{$c->owed_note}: si es el mismo motorizado, o ya te la trajo, toca «Sí, ya la trajo».",
                !$missing => 'El pedido volvió a salir con esta pieza antes de que confirmaras que llegó.',
                $c->no_reason === 'lost_street' => 'Dijiste que se perdió en la calle y el pedido la volvió a usar: lo decide el dueño.',
                // S1: la agencia respondió «No ha vuelto» antes de que el pedido volviera a salir
                $c->owed_note === CustodyCases::NOT_BACK_NOTE => "Respondiste «No ha vuelto» antes de que saliera otra vez: {$who} todavía tiene la suya. Lo sabe el dueño.",
                $c->owed_rider !== null => "Salió con {$c->owed_rider} con otra pieza del estante: {$who} todavía tiene la suya. Lo sabe el dueño.",
                default => "{$c->owed_note}: {$who} todavía tiene la suya. Lo sabe el dueño.",
            },
            'owed' => true,
            'question' => "La pieza de {$order} la tiene {$who}: ¿ya te la trajo?",
        ];
    }

    /** Lo que ya respondió la agencia o decidió el dueño (sin montos). */
    private function note(CustodyCase $c): ?string
    {
        if ($c->status === 'missing' && $c->no_reason === 'lost_street') {
            return 'Dijiste que se perdió o se dañó en la calle: lo decide el dueño.';
        }
        if ($c->decision === 'wait') {
            return 'El dueño decidió esperar: sigue por devolver.';
        }

        return match ($c->no_reason) {
            'rider_has' => 'Respondiste: el motorizado todavía la tiene.',
            'client_has' => 'Respondiste: la tiene el cliente.',
            'other' => 'Respondiste: ' . ($c->no_note ?: 'otro') . '.',
            // S1: el pedido la sigue apartando (no cae en «Sin Stock»), pero la pieza tiene que volver a la bodega
            // Revisión de la S1 (M3 de la trampa): «Nunca salió» solo antes del plazo; después, «Llegó»
            default => $c->kind === CustodyCases::HOLD
                ? (CustodyCases::neverLeftOpen($c) ? 'Se marcó la novedad sin la salida: si de verdad no salió, toca «Nunca salió» en «Por recibir».'
                    : 'El pedido la sigue apartando: confírmala en «Por recibir» cuando el motorizado la traiga.')
                : null,
        };
    }

    /**
     * «Pedro no ha devuelto 2 piezas · María 1 · sin motorizado anotado 1». S1: «Pedro tiene 1 pieza por confirmar» si todas
     * las suyas son «Por confirmar», o «Pedro no ha devuelto 2 piezas (1 por confirmar)».
     */
    private function summary(array $groups): string
    {
        $parts = [];
        foreach ($groups as $i => $g) {
            $n = $g['pieces'];
            $k = $g['to_confirm'] ?? 0;
            $pieces = $n === 1 ? 'pieza' : 'piezas';
            $parts[] = match (true) {
                $i === 0 && $g['rider'] !== null && $k === $n => "{$g['rider']} tiene {$n} {$pieces} por confirmar",
                $i === 0 && $g['rider'] !== null => "{$g['rider']} no ha devuelto {$n} {$pieces}" . ($k > 0 ? " ({$k} por confirmar)" : ''),
                $i === 0 => "{$n} {$pieces} sin motorizado anotado" . ($k > 0 ? ($k === $n ? ' (por confirmar)' : " ({$k} por confirmar)") : ''),
                $g['rider'] !== null => "{$g['rider']} {$n}",
                default => "sin motorizado anotado {$n}",
            };
        }

        return implode(' · ', $parts);
    }

    /** "hace menos de 1 min", "hace 25 min", "hace 3 h 20 min", "hace 2 días 3 h". */
    public static function elapsed(Carbon $since): string
    {
        $min = max(0, (int) floor($since->diffInSeconds(now(), false) / 60));
        if ($min < 1) {
            return 'hace menos de 1 min';
        }
        if ($min < 60) {
            return "hace {$min} min";
        }
        $h = intdiv($min, 60);
        $m = $min % 60;
        if ($h < 24) {
            return "hace {$h} h" . ($m ? " {$m} min" : '');
        }
        $d = intdiv($h, 24);
        $h %= 24;

        return 'hace ' . $d . ($d === 1 ? ' día' : ' días') . ($h ? " {$h} h" : '');
    }

    /** "las 9:10 a. m." (hoy), "ayer a las 9:10 a. m." o "el 05/12 9:10 a. m." (hora de Venezuela). */
    private function sinceWords(Carbon $at): string
    {
        $local = $at->copy()->setTimezone(config('app.timezone'));
        $time = $local->format('g:i') . ($local->format('A') === 'AM' ? ' a. m.' : ' p. m.');

        return match (true) {
            $local->isToday() => "las {$time}",
            $local->isYesterday() => "ayer a las {$time}",
            default => 'el ' . $local->format('d/m') . " {$time}",
        };
    }

    /** "Comprimax (talla M) ×2, Solo Brillo": lo que lleva el pedido (sus líneas, ya leídas). */
    private function products(\Illuminate\Support\Collection $lines): string
    {
        return $lines->map(fn ($l) => $this->label((int) $l->product_id, $l->variant_id ? (int) $l->variant_id : null) . ((int) $l->quantity > 1 ? " ×{$l->quantity}" : ''))
            ->implode(', ');
    }

    /**
     * Revisión de la .224: lee de una vez los nombres de estos productos y tallas (los que faltan). Lo mismo que
     * CustodyCases::pieceLabel, sin una consulta por pieza.
     */
    private function loadNames(array $productIds, array $variantIds): void
    {
        $productIds = array_values(array_diff(array_unique(array_map('intval', $productIds)), array_keys($this->names['products'])));
        $variantIds = array_values(array_diff(array_unique(array_map('intval', $variantIds)), array_keys($this->names['variants'])));
        if ($productIds) {
            $rows = DB::table('products')->whereIn('id', $productIds)->get(['id', 'title', 'showable_name'])->keyBy('id');
            foreach ($productIds as $id) {
                $p = $rows[$id] ?? null;
                $this->names['products'][$id] = trim((string) preg_replace('/\p{Cf}/u', '', (string) ($p ? ($p->title ?: $p->showable_name) : "producto {$id}")));
            }
        }
        if ($variantIds) {
            $this->names['variants'] += DB::table('product_variants')->whereIn('id', $variantIds)->pluck('title', 'id')
                ->mapWithKeys(fn ($t, $id) => [(int) $id => (string) $t])->all();
        }
    }

    /** "Comprimax (talla M)", con los nombres ya leídos (loadNames). */
    private function label(int $productId, ?int $variantId): string
    {
        $size = $variantId ? ($this->names['variants'][$variantId] ?? null) : null;

        return ($this->names['products'][$productId] ?? "producto {$productId}") . ($size ? " (talla {$size})" : '');
    }
}
