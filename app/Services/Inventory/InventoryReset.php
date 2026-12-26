<?php

namespace App\Services\Inventory;

use App\Constants\OrderStatus;
use App\Models\Inventory;
use App\Models\CustodyCase;
use App\Models\InventoryAuditLog;
use App\Models\Order;
use App\Models\OrderActivityLog;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\Status;
use App\Models\StockCount;
use App\Models\User;
use App\Notifications\CustodyReminderNotification;
use App\Observers\OrderObserver;
use App\Services\InventoryService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * El reseteo del inventario (dueño, 23/12/2026: «a las 11:30 de la noche… pases los pedidos buenos a llamado 1»; «yo no quiero
 * tener que mañana tocar nada. Quiero que el sistema se lo pida a la agencia automáticamente»). Las fechas viven en el ajuste
 * SETTING; sin él, no hace nada. No es el punto cero (regla 61): no cancela ningún pedido ni enciende nada.
 *
 * 0. Apenas empieza, al cerrar y al abrir el conteo (reviewToGood): lo que está «en revisión» se da por bueno y vuelve a la venta
 *    (dueño, 23/12/2026: «quita todo lo de revisión por el momento y colócalo… como revisado y bueno»). Quedan aparte las piezas que
 *    no están en el estante (las tiene un motorizado o faltaron al contar) y las que llegaron dañadas con su foto: tienen su caso.
 * 1. El día del cierre (WARN_HOURS): a cada agencia, cuántos pedidos le faltan por cerrar.
 * 2. A la hora del cierre, una sola vez (release): lo que aparta una pieza la suelta. Nada se cancela y al cliente no se le escribe.
 *    - «Asignar a agencia», «Novedades», «Novedad Solucionada» y «Pendiente de asignación a agencia» pasan a «Llamado 1» con su
 *      vendedora (sin una que trabaje, a «Nuevo», para que se reparta al abrir);
 *    - pero la novedad que salió con el motorizado se queda donde está hasta que su agencia diga si se entregó (26/12/2026, DeliveredQuestions);
 *    - «Programado para otro dia» y los demás sueltan la pieza y siguen en su estado, con su fecha;
 *    - lo que lleva más de FRESH_DAYS días parado también la suelta, sin moverse de estado: no les llega a las vendedoras;
 *    - lo que salió con el motorizado y no se confirmó queda «Por devolver», como siempre. Si salió hace más de FRESH_DAYS días, y en
 *      los pedidos ya cerrados que seguían apartando, se cierra sin tocar el stock: lo que hay de verdad lo dice el conteo;
 *    - lo que está en la calle («Asignado a repartidor», «En ruta») no se toca: el conteo le dice a la agencia que no lo cuente.
 * 3. A la hora del conteo, una sola vez (openCounts): se abre el inventario completo de cada agencia (StockCounts, KIND). Mientras no
 *    lo firme, un aviso cada hora.
 */
class InventoryReset
{
    public const SETTING = 'inventory.reset';
    public const STATE = 'inventory.reset_state';
    public const KIND = 'reset';

    /** Si el servidor estuvo caído a la hora del cierre, todavía lo hace en estas horas; después ya no (podría soltar pedidos del día siguiente). */
    public const LATE_HOURS = 6;
    public const FRESH_DAYS = 7;
    /** A qué horas del día del cierre se le recuerda a la agencia. */
    public const WARN_HOURS = [14, 18, 21];
    /** Entre qué horas se le recuerda el conteo. */
    public const COUNT_HOURS = [8, 20];
    /** Los productos que se movieron en este tiempo se cuentan aunque el sistema diga 0. */
    public const RECENT_DAYS = 60;

    public const TO_SELLER = [OrderStatus::ASIGNAR_A_AGENCIA, OrderStatus::NOVEDADES, OrderStatus::NOVEDAD_SOLUCIONADA, OrderStatus::PENDIENTE_AGENCIA];

    public function __construct(private OrderStock $stock, private CustodyCases $custody, private StockCounts $counts)
    {
    }

    /** @return array{close: Carbon, count: Carbon, due: Carbon}|null */
    public static function plan(): ?array
    {
        $s = Setting::get(self::SETTING);
        if (!is_array($s) || empty($s['close_at']) || empty($s['count_at']) || empty($s['due_at'])) {
            return null;
        }

        return ['close' => Carbon::parse($s['close_at']), 'count' => Carbon::parse($s['count_at']), 'due' => Carbon::parse($s['due_at'])];
    }

    /** Cada cinco minutos. Lo hecho se anota con la fecha del cierre: unas fechas nuevas empiezan de cero. */
    public function tick(): array
    {
        $out = ['warned' => 0, 'closed' => null, 'opened' => 0, 'reminded' => 0, 'good' => 0];
        $plan = self::plan();
        if (!$plan) {
            return $out;
        }
        $key = $plan['close']->format('Y-m-d H:i');
        $state = Setting::get(self::STATE);
        $state = is_array($state) && ($state['key'] ?? null) === $key ? $state : ['key' => $key];
        $now = now();

        if (empty($state['review_at']) && $now->lt($plan['due'])) {
            $state['review_at'] = $now->format('Y-m-d H:i:s');
            Setting::set(self::STATE, $state);
            $out['good'] += $this->reviewToGood()['pieces'];
        }
        // 23/12/2026, el dueño con urgencia: «todo lo que esté en estatus de revisión… disponible para la agencia utilizarlo y venderlo».
        // También las que tenían una tarjeta abierta. Una sola vez, antes del cierre
        if (empty($state['cases_at']) && $now->lt($plan['close'])) {
            $state['cases_at'] = $now->format('Y-m-d H:i:s');
            Setting::set(self::STATE, $state);
            $state['cases'] = $this->casesToGood();
            Setting::set(self::STATE, $state);
            $out['good'] += $state['cases']['pieces'] + $this->reviewToGood()['pieces'];
        }
        if ($now->lt($plan['close']) && $now->isSameDay($plan['close'])) {
            $hour = collect(self::WARN_HOURS)->filter(fn ($h) => $now->hour >= $h)->max();
            if ($hour !== null && $now->hour === $hour && ($state['warned'] ?? null) !== $hour) {
                $state['warned'] = $hour;
                Setting::set(self::STATE, $state);
                $out['warned'] = $this->warn();
            }
        }
        if (empty($state['closed_at']) && $now->gte($plan['close']) && $now->lt($plan['close']->copy()->addHours(self::LATE_HOURS))) {
            // Primero se anota: si algo se corta a mitad, no se repite solo (se puede correr otra vez a mano: solo hace lo que quede)
            $state['closed_at'] = $now->format('Y-m-d H:i:s');
            Setting::set(self::STATE, $state);
            $out['closed'] = $this->release();
            $out['good'] += $this->reviewToGood()['pieces'];
            $state['closed'] = $out['closed'];
            Setting::set(self::STATE, $state);
        }
        if (empty($state['opened_at']) && $now->gte($plan['count']) && $now->lt($plan['due'])) {
            $state['opened_at'] = $now->format('Y-m-d H:i:s');
            Setting::set(self::STATE, $state);
            $out['good'] += $this->reviewToGood()['pieces'];
            $this->askAgain($state['cases']['riders'] ?? []);
            $out['opened'] = $this->openCounts($plan['due']);
        } elseif (!empty($state['opened_at'])) { // hasta que firme, aunque pasen los días (dueño, 23/12/2026)
            $out['reminded'] = $this->remind();
        }

        return $out;
    }

    // ── Lo que está en revisión ───────────────────────────────────────────────

    /**
     * Las piezas en revisión de cada almacén, producto y talla: las que se pueden dar por buenas (free) y las que tienen un caso abierto
     * (kept). Sin talla (variant_id null) es lo del total que no está en ninguna talla.
     *
     * @return list<array{warehouse_id:int, product_id:int, variant_id:?int, free:int, kept:int}>
     */
    public function inReview(): array
    {
        $cases = [];
        $add = function ($rows) use (&$cases) {
            foreach ($rows as $c) {
                $k = "{$c->warehouse_id}|{$c->product_id}|" . (int) $c->variant_id;
                $cases[$k] = ($cases[$k] ?? 0) + (int) $c->n;
            }
        };
        // Lo mismo que CustodyCases::openFor, pero sin mezclar lo que no tiene talla con lo de las tallas
        $add(DB::table('custody_cases')->whereIn('status', CustodyCases::OPEN)->whereIn('kind', CustodyCases::IN_REVIEW_KINDS)
            ->groupBy('warehouse_id', 'product_id', 'variant_id')->selectRaw('warehouse_id, product_id, variant_id, SUM(quantity - quantity_back) AS n')->get());
        $add(DB::table('custody_cases')->where('owed_state', 'missing')->where('owed_held', '>', 0)
            ->groupBy('warehouse_id', 'product_id', 'variant_id')->selectRaw('warehouse_id, product_id, variant_id, SUM(owed_held) AS n')->get());

        $out = [];
        $sized = DB::table('inventory_variants')->where('defective_stock', '<>', 0)->get(['warehouse_id', 'product_id', 'variant_id', 'defective_stock'])
            ->groupBy(fn ($r) => "{$r->warehouse_id}|{$r->product_id}");
        foreach (DB::table('inventories')->where('defective_stock', '>', 0)->orderBy('id')->get(['warehouse_id', 'product_id', 'defective_stock']) as $inv) {
            $rows = $sized["{$inv->warehouse_id}|{$inv->product_id}"] ?? collect();
            $parts = $rows->map(fn ($r) => [(int) $r->variant_id, (int) $r->defective_stock])->push([0, (int) $inv->defective_stock - (int) $rows->sum('defective_stock')]);
            foreach ($parts as [$v, $n]) {
                if ($n <= 0) {
                    continue;
                }
                $kept = min($n, $cases["{$inv->warehouse_id}|{$inv->product_id}|{$v}"] ?? 0);
                $out[] = ['warehouse_id' => (int) $inv->warehouse_id, 'product_id' => (int) $inv->product_id, 'variant_id' => $v ?: null, 'free' => $n - $kept, 'kept' => $kept];
            }
        }

        return $out;
    }

    /** Las da por buenas: vuelven a la venta y queda en los movimientos y en la Auditoría. @return array{pieces:int, kept:int, failed:int} */
    public function reviewToGood(): array
    {
        $done = ['pieces' => 0, 'kept' => 0, 'failed' => 0];
        $touched = [];
        foreach ($this->inReview() as $r) {
            $done['kept'] += $r['kept'];
            if ($r['free'] <= 0) {
                continue;
            }
            try {
                $res = app(DefectiveReview::class)->resolve($r['warehouse_id'], $r['product_id'], $r['variant_id'] ? ProductVariant::find($r['variant_id']) : null, $r['free'],
                    'restock', '', 'El dueño dio por buenas las piezas en revisión (23/12/2026): {qty} de {what} vuelven a la venta.');
                if (!$res['ok']) {
                    $done['failed']++;
                    Log::warning('inventory:reseteo: revisión', $r + ['why' => $res['message']]);
                    continue;
                }
                $done['pieces'] += $r['free'];
                $touched["{$r['product_id']}|{$r['warehouse_id']}"] = [$r['product_id'], $r['warehouse_id']];
                InventoryAuditLog::record('review_restocked', 'inventory', null, null, ['warehouse_id' => $r['warehouse_id'], 'product_id' => $r['product_id'],
                    'variant_id' => $r['variant_id'], 'quantity' => $r['free']], 'El dueño: todo lo que está en revisión se da por bueno');
            } catch (\Throwable $e) {
                $done['failed']++;
                report($e);
            }
        }
        foreach ($touched as [$p, $w]) { // lo que esperaba en «Sin Stock» puede seguir
            try {
                app(InventoryService::class)->recheckStock($p, $w, false);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        if ($done['pieces'] || $done['failed']) {
            Log::info('inventory:reseteo: en revisión a bueno', $done);
        }

        return $done;
    }

    /**
     * Las piezas en revisión que tienen una tarjeta abierta (con el motorizado, un faltante, una dañada): el dueño las da por buenas. Usa
     * las mismas decisiones del panel («Apareció», «Está buena, a la venta»), así que cada tarjeta queda con su historia y se le suelta a la
     * agencia lo retenido por ella. Si alguna no se deja, sigue como estaba. También lo que la agencia contó de menos al recibir una
     * compra (el dueño, 23/12/2026, por los 60 Cervimax de Caracas: «Sí están… Ellos contaron mal»).
     *
     * Las que podía tener un motorizado se anotan (riders): al abrir el conteo se le vuelve a preguntar a la agencia (askAgain).
     *
     * @return array{pieces:int, cases:int, failed:int, riders:array<int,int>}
     */
    public function casesToGood(): array
    {
        $done = ['pieces' => 0, 'cases' => 0, 'failed' => 0, 'riders' => []];
        $by = (int) User::active()->whereHas('role', fn ($q) => $q->where('description', 'Admin'))->orderBy('id')->value('id');
        $note = '23/12/2026: el dueño dio por bueno todo lo que estaba en revisión.';
        $each = function (string $what, $ids, callable $do) use (&$done) {
            foreach ($ids as $id) {
                try {
                    $n = 0;
                    $res = DB::transaction(function () use ($id, $do, &$n) {
                        return $do(CustodyCase::findOrFail($id), $n);
                    });
                    if ($res['ok']) {
                        $done['cases']++;
                        $done['pieces'] += $n;
                    } else {
                        $done['failed']++;
                        Log::warning("inventory:reseteo: {$what} {$id}: {$res['message']}");
                    }
                } catch (\Throwable $e) {
                    $done['failed']++;
                    report($e);
                }
            }
        };
        $each('tarjeta', CustodyCase::whereIn('status', CustodyCases::OPEN)->whereIn('kind', CustodyCases::IN_REVIEW_KINDS)->orderBy('id')->pluck('id')->all(),
            function (CustodyCase $case, int &$n) use ($by, $note, &$done) {
                $n = $case->remaining();
                $rider = in_array($case->kind, CustodyCases::RETURN_KINDS, true) && $case->damaged_at === null && CustodyCases::restocksOnArrival($case);
                $res = $this->custody->decide($case, 'found', $by, $note);
                if ($res['ok'] && $rider) {
                    $done['riders'][$case->id] = $n;
                }

                return $res;
            });
        $each('falta', CustodyCase::where('owed_state', 'missing')->where('owed_held', '>', 0)->orderBy('id')->pluck('id')->all(),
            function (CustodyCase $case, int &$n) use ($by, $note) {
                $n = (int) $case->owed_held;

                return $this->custody->decideOwed($case, 'found', $by, $note);
            });
        if ($done['cases'] || $done['failed']) {
            Log::info('inventory:reseteo: tarjetas en revisión a bueno', $done);
        }

        return $done;
    }

    /**
     * Al abrir el conteo: por cada pieza que el 23 se puso a la venta y la podía tener un motorizado, la agencia vuelve a decir si llegó. Si
     * todavía no llegó, su tarjeta sigue abierta y entra al stock el día que la traiga (cerrada, volvía después del conteo y nadie la
     * sumaba). La que ya se vendió o cuyo pedido volvió a salir se queda como está.
     *
     * @param  array<int, int>  $riders  id de la tarjeta => piezas
     */
    public function askAgain(array $riders): int
    {
        $asked = 0;
        foreach ($riders as $id => $n) {
            try {
                $asked += DB::transaction(function () use ($id, $n) {
                    $case = CustodyCase::whereKey($id)->lockForUpdate()->first();
                    if (!$case || $case->status !== 'found' || ($order = Order::find($case->order_id)) === null) {
                        return 0;
                    }
                    if (in_array(Status::whereKey($order->status_id)->value('description'), OrderStatus::DEDUCTION_STATUSES, true)) {
                        return 0;
                    }
                    $free = $case->variant_id
                        ? CityStock::bestByVariant([(int) $case->warehouse_id], [(int) $case->variant_id])[(int) $case->variant_id] ?? 0
                        : (int) (Inventory::where('warehouse_id', $case->warehouse_id)->where('product_id', $case->product_id)->first()?->useful_stock ?? 0);
                    if ($free < $n) {
                        return 0;
                    }
                    app(OrderStock::class)->intoReview((int) $case->warehouse_id, (int) $case->product_id, $case->variant_id ? (int) $case->variant_id : null, $n,
                        "Inventario completo: la agencia dice si llegó (pedido {$order->number_label}).");
                    $case->fill(['status' => 'pending', 'decision' => null, 'decided_at' => null, 'decided_by' => null, 'decision_note' => null,
                        'confirmed_at' => null, 'confirmed_by' => null]);
                    $case->quantity_back = max(0, (int) $case->quantity_back - $n);
                    $this->custody->addEvent($case, 'asked_again', 'Inventario completo: se le vuelve a preguntar a la agencia si esta pieza ya llegó.', null, ['qty' => $n]);
                    $case->save();

                    return 1;
                });
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $asked;
    }

    // ── El cierre ──────────────────────────────────────────────────────────────

    /**
     * Qué se haría con cada pedido, sin cambiar nada.
     *
     * @return array{move: Collection<int, Order>, release: Collection<int, Order>, drop: Collection<int, Order>, ask: Collection<int, Order>, street: int}
     */
    public function preview(): array
    {
        $names = DB::table('statuses')->pluck('description', 'id');
        $st = fn (Order $o) => (string) ($names[$o->status_id] ?? '');
        $net = "SUM(CASE WHEN movement_type = 'out' THEN quantity ELSE -quantity END)";
        $held = DB::table('inventory_movements')->where('reference_type', OrderStock::REFERENCE)->where('status', 'completed')
            ->whereIn('movement_type', ['out', 'in'])->groupBy('reference_id', 'product_id', 'variant_id')->havingRaw("{$net} <> 0")
            ->pluck('reference_id')->map(fn ($id) => (int) $id)->unique();
        $toSeller = $names->filter(fn ($n) => in_array($n, self::TO_SELLER, true))->keys()->all();
        $ids = $held->merge(Order::whereIn('status_id', $toSeller ?: [0])->pluck('id'))->unique()->values();
        $orders = $ids->chunk(500)->flatMap(fn ($c) => Order::whereIn('id', $c->all())->get());
        $own = array_flip($this->stock->withRiderMany($orders->pluck('id')->all()));
        $left = $this->custody->leftWithRiderMany($orders->pluck('id')->all());
        $old = now()->subDays(self::FRESH_DAYS);

        // La que solo tiene piezas dadas por perdidas no se pregunta: ya la decide el dueño
        $cards = CustodyCase::where('kind', CustodyCases::HOLD)->whereIn('status', CustodyCases::OPEN)->whereIn('order_id', $orders->pluck('id')->all())->get(['order_id', 'status']);
        $lost = $cards->pluck('order_id')->diff($cards->where('status', '<>', 'missing')->pluck('order_id'))->flip();
        $asks = CustodyCases::enabled();

        $out = ['move' => collect(), 'release' => collect(), 'drop' => collect(), 'ask' => collect(), 'street' => 0];
        foreach ($orders as $o) {
            $status = $st($o);
            if ($status === OrderStatus::ENTREGADO || isset($own[$o->id])) {
                continue; // lo entregado, y lo que tiene un rider de la logística propia (vuelve con el retorno)
            }
            if (in_array($status, HoldRelease::STREET, true)) {
                $out['street']++;
                continue;
            }
            $holds = $held->contains((int) $o->id);
            $closed = $o->is_return || in_array($status, OrderStatus::RETURN_STATUSES, true);
            if ($asks && $holds && !$closed && $left[$o->id] !== null && !isset($lost[$o->id]) && in_array($status, DeliveredQuestions::STATUSES, true)) {
                $out['ask']->push($o);
                continue;
            }
            if ($holds && ($closed || ($left[$o->id] !== null && $left[$o->id]->lt($old)))) {
                $out['drop']->push($o);
            }
            if ($closed) {
                continue;
            }
            if (in_array($status, self::TO_SELLER, true) && ($o->updated_at === null || $o->updated_at->gte($old))) {
                $out['move']->push($o);
            } elseif ($holds) {
                $out['release']->push($o);
            }
        }

        return $out;
    }

    /** Suelta todo. Se puede correr otra vez: solo hace lo que quede. @return array{moved:int, released:int, dropped:int, asked:int, street:int, failed:int, backup:string} */
    public function release(): array
    {
        $plan = $this->preview();
        $done = ['moved' => 0, 'released' => 0, 'dropped' => 0, 'asked' => 0, 'street' => $plan['street'], 'failed' => 0, 'backup' => $this->backup($plan)];
        $names = DB::table('statuses')->pluck('description', 'id');
        $before = OrderObserver::$muteWebhooks;
        OrderObserver::$muteWebhooks = true; // como el cierre de la jornada: n8n no se entera y al cliente no se le escribe
        $each = function (Collection $orders, callable $do) use (&$done) {
            $n = 0;
            foreach ($orders as $o) {
                try {
                    $n += $do($o) ? 1 : 0;
                } catch (\Throwable $e) {
                    $done['failed']++;
                    report($e);
                }
            }

            return $n;
        };
        try {
            $done['dropped'] = $each($plan['drop'], fn (Order $o) => (bool) $this->stock->closeWithoutAdding($o, 'reseteo del inventario: lo que hay lo dice el conteo'));
            $move = function (Order $o) use ($names) {
                $o = Order::find($o->id);
                if (!$o || !in_array($names[$o->status_id] ?? '', self::TO_SELLER, true)) {
                    return false; // alguien lo movió mientras tanto
                }
                $this->toSeller($o, 'Cierre para el conteo de inventario');

                return true;
            };
            $done['asked'] = $each($plan['ask'], function (Order $o) use ($names, $move, &$done) {
                $o = Order::find($o->id);
                $status = $o ? (string) ($names[$o->status_id] ?? '') : '';
                if (!in_array($status, DeliveredQuestions::STATUSES, true)) {
                    return false;
                }
                $this->custody->settleHolds($o, $status); // la que salió antes de «Por confirmar» no tiene su tarjeta: se abre
                if (CustodyCase::where('order_id', $o->id)->where('kind', CustodyCases::HOLD)->whereIn('status', CustodyCases::IN_COLUMN)->doesntExist()) {
                    $done['moved'] += $move($o) ? 1 : 0; // sin una agencia que conteste, como siempre

                    return false;
                }
                $this->log($o, 'Cierre para el conteo de inventario: se quedó en «' . $status . '» porque salió con el motorizado. Falta que la agencia diga si se entregó.', ['old_status' => $o->status_id]);

                return true;
            });
            $done['moved'] += $each($plan['move'], $move);
            $done['released'] = $each($plan['release'], fn (Order $o) => (bool) $this->stock->release($o->fresh(), 'se cierra todo para contar el inventario'));
        } finally {
            OrderObserver::$muteWebhooks = $before;
        }
        Log::info('inventory:reseteo: cierre', $done);

        return $done;
    }

    /** El pedido vuelve a su vendedora en «Llamado 1» (sin una que trabaje, a «Nuevo») y suelta su pieza. Quien llama calla a n8n. */
    public function toSeller(Order $o, string $why): void
    {
        $names = DB::table('statuses')->whereIn('description', [OrderStatus::LLAMADO_1, OrderStatus::NUEVO])->pluck('id', 'description');
        $from = $o->status_id;
        $agent = $o->agent_id;
        $keeps = $agent && isset($names[OrderStatus::LLAMADO_1]) && User::active()->whereKey($agent)->exists();
        $o->status_id = $names[$keeps ? OrderStatus::LLAMADO_1 : OrderStatus::NUEVO];
        $o->agent_id = $keeps ? $agent : null;
        $o->save();
        $this->stock->sync($o); // el observer ya lo hace; aquí no cambia nada si ya está
        $this->log($o, "{$why}: pasó de «" . Status::whereKey($from)->value('description') . '» a «' . ($keeps ? OrderStatus::LLAMADO_1 : OrderStatus::NUEVO)
            . '» y soltó su pieza. No se canceló: vuélvelo a pasar a la agencia cuando abra la jornada. Al cliente no se le escribió.', ['old_status' => $from, 'new_status' => $o->status_id, 'agent_id' => $agent]);
    }

    // ── El conteo ──────────────────────────────────────────────────────────────

    public function openCounts(Carbon $due): int
    {
        $n = 0;
        foreach (StockCounts::agencyWarehouses() as $w => $agencyId) {
            if (User::active()->whereKey($agencyId)->doesntExist()) {
                continue;
            }
            $products = $this->products((int) $w);
            if (!$products) {
                continue;
            }
            try {
                $this->counts->open((int) $w, self::KIND, now(), $due, $products);
                $this->notify([$agencyId], 'Hoy toca tu inventario completo', 'Cuenta todo lo que tienes en tu bodega y fírmalo hoy, antes de las '
                    . $due->format('g:i') . ($due->hour < 12 ? ' a. m.' : ' p. m.') . ' Entra al sistema: te sale solo.');
                $n++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $n;
    }

    /** Lo que se cuenta: lo que el sistema dice que hay, y lo que se movió hace poco aunque diga 0. */
    public function products(int $warehouseId): array
    {
        $now = Inventory::where('warehouse_id', $warehouseId)->where(fn ($q) => $q->where('quantity', '<>', 0)->orWhere('defective_stock', '<>', 0))->pluck('product_id');
        $moved = DB::table('inventory_movements')->where('created_at', '>=', now()->subDays(self::RECENT_DAYS))
            ->where(fn ($q) => $q->where('from_warehouse_id', $warehouseId)->orWhere('to_warehouse_id', $warehouseId))->distinct()->pluck('product_id');

        return $now->merge($moved)->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
    }

    private function remind(): int
    {
        $now = now();
        if ($now->hour < self::COUNT_HOURS[0] || $now->hour >= self::COUNT_HOURS[1]) {
            return 0;
        }
        $n = 0;
        foreach (StockCount::where('kind', self::KIND)->whereIn('status', ['open', 'recount'])->get() as $c) {
            if (($c->last_reminder_at ?? $c->opens_at)?->gt($now->copy()->subMinutes(58))) {
                continue;
            }
            $this->notify([$c->agency_id], 'Falta tu inventario', $c->status === 'recount' ? 'Hay productos que no cuadraron: míralos y cuéntalos otra vez.'
                : 'Todavía no has firmado tu inventario completo. Hasta que esté todo en orden, no te llegan órdenes nuevas.');
            $c->update(['last_reminder_at' => $now, 'reminders' => $c->reminders + 1]);
            $n++;
        }

        return $n + rescue(fn () => app(ReadyToStart::class)->remind(), 0); // la que ya firmó y tiene algo con los motorizados (25/12/2026)
    }

    // ── El aviso del día del cierre ────────────────────────────────────────────

    private function warn(): int
    {
        $names = DB::table('statuses')->whereIn('description', [...HoldRelease::STREET, OrderStatus::NOVEDADES])->pluck('id')->all();
        $n = 0;
        foreach (array_unique(StockCounts::agencyWarehouses()) as $agencyId) {
            $open = Order::where('agency_id', $agencyId)->whereIn('status_id', $names ?: [0])->count();
            $back = DB::table('custody_cases')->where('agency_id', $agencyId)->whereIn('kind', CustodyCases::RIDER_KINDS)->whereIn('status', CustodyCases::IN_COLUMN)->count();
            if (!$open && !$back) {
                continue;
            }
            $what = array_filter([$open ? ($open === 1 ? '1 pedido en la calle o en novedades' : "{$open} pedidos en la calle o en novedades") : null,
                $back ? ($back === 1 ? '1 devolución por confirmar' : "{$back} devoluciones por confirmar") : null]);
            $this->notify([$agencyId], 'Hoy no puede quedar nada abierto', 'Te falta cerrar ' . implode(' y ', $what) . '. Mañana cuentas tu inventario completo.');
            $n++;
        }

        return $n;
    }

    // ── Piezas sueltas ─────────────────────────────────────────────────────────

    private function notify(array $userIds, string $title, string $message): void
    {
        foreach (User::whereIn('id', $userIds)->get() as $user) {
            try {
                $user->notify(new CustodyReminderNotification($title, $message));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    private function log(Order $o, string $text, array $props): void
    {
        OrderActivityLog::insert(['order_id' => $o->id, 'user_id' => null, 'actor_role' => 'Sistema', 'action' => 'inventory_reset', 'description' => $text,
            'properties' => json_encode(array_filter($props, fn ($v) => $v !== null)), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Cómo estaba cada pedido que se toca y lo que apartaba, por si hay que devolverlo. */
    private function backup(array $plan): string
    {
        $rows = collect(['move', 'release', 'drop', 'ask'])->flatMap(fn ($k) => $plan[$k]->map(fn (Order $o) => ['id' => $o->id, 'name' => $o->name, 'what' => $k,
            'status_id' => $o->status_id, 'agent_id' => $o->agent_id, 'agency_id' => $o->agency_id, 'held' => $this->stock->held($o)->values()->all()]))->values()->all();
        $dir = storage_path('app/respaldos');
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $path = $dir . '/reseteo-' . now()->format('Ymd-His') . '.json';
        file_put_contents($path, json_encode(['at' => now()->format('Y-m-d H:i:s'), 'orders' => $rows, 'last_movement_id' => DB::table('inventory_movements')->max('id')], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return $path;
    }
}
