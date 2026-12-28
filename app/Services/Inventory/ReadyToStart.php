<?php

namespace App\Services\Inventory;

use App\Models\CustodyCase;
use App\Models\InventoryAuditLog;
use App\Models\Order;
use App\Models\Setting;
use App\Models\StockCount;
use App\Models\User;
use App\Notifications\CustodyReminderNotification;
use App\Services\Agencies\AgencyRiders;
use App\Services\Agencies\RiderOwners;
use App\Services\Business\Holidays;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Todo en orden antes de recibir órdenes (dueño, 25/12/2026: «antes de que se le asignen órdenes a cualquier agencia todo tenga que estar en
 * orden. Ningún motorizado con mercancía»; «que ninguna agencia pueda comenzar hasta que hagan todo… en su perfil debe aparecer paso a
 * paso»; secciones/inventario › regla 124). Después de un inventario completo (InventoryReset), la agencia espera (InventoryPause) hasta que
 * se cumplan las tres cosas:
 *  1. Los pedidos que salieron antes del inventario están cerrados: ninguno en «Asignado a repartidor» ni «En ruta».
 *  2. Las piezas que salieron antes del inventario volvieron a la bodega. «El motorizado todavía la tiene» no cuenta como listo; lo que se
 *     perdió en la calle espera la decisión del dueño. La que volvió mala sí volvió.
 *  3. El inventario está firmado, también la segunda vuelta.
 *     Desde el 26/12/2026, por cada novedad que salió antes del inventario contesta «¿se lo entregaron al cliente?» (DeliveredQuestions).
 *  4. Con todo eso hecho, contestó «¿cambió la cantidad de algún producto?» (dueño, 26/12/2026: «no vaya a ser que ellos hayan contado mal»):
 *     «No, todo sigue igual», o corrige las que cambiaron (StockCounts::fix) y el dueño recibe el aviso con cada cambio.
 * Lo que sale después del inventario no frena. Cuando una agencia queda en orden se anota (settle) y no se vuelve a frenar hasta el próximo
 * inventario completo. El dueño puede dejarla recibir con un motivo (allow), y queda en la Auditoría.
 */
class ReadyToStart
{
    /** Por agencia: { count, how: done|owner, at, by, why, checked: cuándo contestó la pregunta, fixed: cuántas cantidades corrigió, asked: cuándo se le avisó al dueño, told: cuándo se le avisó a la agencia de la pregunta }. */
    public const SETTING = 'inventory.ready';

    public const REMIND_MINUTES = 58;

    public function __construct(private CustodyCases $custody, private OrderStock $stock, private StockCounts $stockCounts)
    {
    }

    /** @return Collection<int, StockCount> el último inventario completo de cada agencia, por agencia. */
    private function counts(?int $agencyId = null): Collection
    {
        return StockCount::where('kind', InventoryReset::KIND)->where('status', '<>', 'cancelled')->whereNotNull('agency_id')
            ->when($agencyId, fn ($q) => $q->where('agency_id', $agencyId))->orderBy('id')->get()->keyBy(fn ($c) => (int) $c->agency_id);
    }

    /** @return array<int, Carbon> cuándo se abrió el inventario que cada una de esas agencias todavía no termina. */
    public function openedAt(array $agencyIds): array
    {
        // De noche, entre el cierre y el conteo, el último inventario es el anterior: no vale
        $plan = InventoryReset::plan();
        $closed = $plan && now()->gte($plan['close']) ? $plan['close'] : null;

        return $this->counts()->only($agencyIds)->reject(fn (StockCount $c) => isset($this->mark($c)['how']) || ($closed && $c->opens_at->lt($closed)))
            ->map(fn (StockCount $c) => $c->opens_at)->all();
    }

    /** Lo anotado de una agencia para ese inventario, o null. */
    private function mark(StockCount $count): ?array
    {
        $all = Setting::get(self::SETTING);
        $mark = is_array($all) ? ($all[(int) $count->agency_id] ?? null) : null;

        return is_array($mark) && (int) ($mark['count'] ?? 0) === (int) $count->id ? $mark : null;
    }

    private function save(StockCount $count, array $mark): void
    {
        Setting::firstOrCreate(['key' => self::SETTING], ['value' => '[]']);
        DB::transaction(function () use ($count, $mark) {
            $row = Setting::where('key', self::SETTING)->lockForUpdate()->first();
            $all = json_decode((string) $row->value, true);
            $all = is_array($all) ? $all : [];
            $before = $all[(int) $count->agency_id] ?? [];
            $before = (int) ($before['count'] ?? 0) === (int) $count->id ? $before : []; // lo del inventario anterior no vale
            Setting::set(self::SETTING, [(int) $count->agency_id => ['count' => (int) $count->id] + $mark + $before] + $all);
        });
    }

    private static function signed(StockCount $count): bool
    {
        return !in_array($count->status, ['open', 'recount'], true);
    }

    /** @return array<int, 'sign'|'street'|'ask'> las agencias que esperan: por firmar, por lo que quedó con los motorizados o por la pregunta final. */
    public function waiting(): array
    {
        $out = [];
        foreach ($this->counts() as $agencyId => $count) {
            $mark = $this->mark($count);
            if (isset($mark['how'])) {
                continue; // ya quedó en orden, o el dueño la dejó recibir
            }
            if (!self::signed($count)) {
                $out[$agencyId] = 'sign';
            } elseif ($this->streetIds($count) !== [] || $this->cases($count)->isNotEmpty()) {
                $out[$agencyId] = 'street';
            } elseif (empty($mark['checked'])) {
                $out[$agencyId] = 'ask';
            }
        }

        return $out;
    }

    /** Lo que se le enseña a la agencia, paso a paso, o null si no espera. Sin montos. */
    public function steps(int $agencyId): ?array
    {
        $count = $this->counts($agencyId)->first();
        $mark = $count ? $this->mark($count) : null;
        if (!$count || isset($mark['how'])) {
            return null;
        }
        $street = $this->street($count);
        $questions = $this->questions($count);
        $pieces = $this->pieces($count, array_column(array_merge(...array_column($questions, 'pieces')), 'case_id'));
        $checked = !empty($mark['checked']);
        if (self::signed($count) && $street === [] && $questions === [] && $pieces === [] && $checked) {
            return null;
        }

        return [
            'signed' => self::signed($count),
            'recount' => $count->status === 'recount',
            'checked' => $checked,
            'orders' => $street,
            'questions' => $questions,
            'pieces' => array_values(array_filter($pieces, fn ($p) => !$p['owner'])),
            'owner' => array_values(array_filter($pieces, fn ($p) => $p['owner'])),
        ];
    }

    /** Para «Conteos de las agencias»: lo que le falta y, si el dueño la dejó recibir, cuándo y por qué. */
    public function forOwner(int $agencyId): ?array
    {
        $count = $this->counts($agencyId)->first();
        if (!$count) {
            return null;
        }
        $mark = $this->mark($count);
        if (isset($mark['how'])) {
            return ['waits' => false, 'how' => $mark['how'], 'at' => $this->custody->near(Carbon::parse($mark['at'])), 'why' => $mark['why'] ?? null,
                'fixed' => isset($mark['checked']) ? (int) ($mark['fixed'] ?? 0) : null];
        }
        $steps = $this->steps($agencyId);

        return $steps ? ['waits' => true] + $steps : null;
    }

    /** «Dejar que reciba órdenes»: el dueño, con su motivo. */
    public function allow(int $agencyId, string $why, int $by): bool
    {
        $count = $this->counts($agencyId)->first();
        $steps = $count ? $this->steps($agencyId) : null;
        if (!$steps) {
            return false;
        }
        $this->save($count, ['how' => 'owner', 'at' => now()->format('Y-m-d H:i:s'), 'by' => $by, 'why' => $why]);
        InventoryAuditLog::record('agency_allowed_to_start', 'agency', $agencyId, ['signed' => $steps['signed'], 'orders' => array_column($steps['orders'], 'order'), 'questions' => array_column($steps['questions'], 'order'),
            'pieces' => count($steps['pieces']) + count($steps['owner'])], ['receives_orders' => true], $why);

        return true;
    }

    /** El inventario de la agencia si ya le toca la pregunta final (terminó lo suyo; lo que decide el dueño no la traba), o null. */
    private function asking(int $agencyId): ?StockCount
    {
        $steps = $this->steps($agencyId);

        return $steps && $steps['signed'] && !self::left($steps) && !$steps['checked'] ? $this->counts($agencyId)->first() : null;
    }

    /** Lo que la agencia tiene anotado, para contestar «¿cambió la cantidad de algún producto?». null si todavía no le toca. */
    public function amounts(int $agencyId): ?array
    {
        $count = $this->asking($agencyId);

        return $count ? $this->stockCounts->amounts((int) $count->warehouse_id, Blind::products($agencyId)) : null;
    }

    /**
     * La respuesta de la agencia: sin cantidades, «No, todo sigue igual»; con ellas, se corrigen como en el inventario completo (lo que dice la
     * agencia que tiene es lo que tiene; sin faltante) y al dueño le llega cada cambio. null si no le toca contestar.
     *
     * @param array<int, array{product_id:int, variant_id:?int, quantity:int}> $counts
     */
    public function answer(int $agencyId, array $counts, int $by, ?string $ip): ?int
    {
        return DB::transaction(function () use ($agencyId, $counts, $by, $ip) {
            Setting::firstOrCreate(['key' => self::SETTING], ['value' => '[]']);
            Setting::where('key', self::SETTING)->lockForUpdate()->first(); // dos toques seguidos no corrigen dos veces
            $count = $this->asking($agencyId);
            if (!$count) {
                return null;
            }
            $changes = $counts ? $this->stockCounts->fix($count, $counts, $by, $ip) : [];
            $this->save($count, ['checked' => now()->format('Y-m-d H:i:s'), 'fixed' => count($changes)]);
            InventoryAuditLog::record('agency_confirmed_inventory', 'agency', $agencyId, ['count_id' => (int) $count->id], ['changes' => $changes],
                $changes ? 'Corrigió ' . self::plural(count($changes), 'cantidad', 'cantidades') . ' antes de recibir órdenes' : 'Dijo que todo sigue igual');
            if ($changes) {
                $name = (string) User::whereKey($agencyId)->value('names');
                DB::afterCommit(fn () => $this->notify($this->owners(), "{$name} corrigió " . self::plural(count($changes), 'cantidad', 'cantidades'),
                    implode(', ', array_map(fn ($c) => "{$c['piece']}: de {$c['before']} a {$c['now']}", array_slice($changes, 0, 10)))
                    . (count($changes) > 10 ? ' y ' . (count($changes) - 10) . ' más' : '') . '.', '/conteos-agencias'));
            }

            return count($changes);
        });
    }

    /**
     * Cada minuto (agencies:release-waiting), antes de repartir: la que ya cumplió las tres se anota y se le avisa; si lo único que falta lo
     * decide el dueño, se le avisa a él una vez.
     */
    public function settle(): int
    {
        $n = 0;
        foreach ($this->counts() as $agencyId => $count) {
            $mark = $this->mark($count);
            if (isset($mark['how']) || !self::signed($count)) {
                continue;
            }
            $steps = $this->steps($agencyId);
            $name = (string) User::whereKey($agencyId)->value('names');
            if ($steps && !$steps['checked'] && !self::left($steps) && empty($mark['told'])) {
                // Un panel abierto desde antes no tiene la pregunta: hay que decirle cómo verla
                $this->save($count, ['told' => now()->format('Y-m-d H:i:s')]);
                $this->notify([$agencyId], 'Solo te falta una pregunta', 'Dinos si cambió la cantidad de algún producto y empiezas a recibir órdenes. Si no ves la pregunta, recarga la página.');
            }
            if ($steps === null) {
                $this->save($count, ['how' => 'done', 'at' => now()->format('Y-m-d H:i:s')]);
                $this->notify([$agencyId], 'Todo en orden', '¡Gracias! Tu inventario quedó en orden y ya te llegan órdenes.');
                $this->notify($this->owners(), "{$name} ya está en orden", 'Firmó su inventario y no queda nada con los motorizados. Ya recibe órdenes.', '/conteos-agencias');
                $n++;
            } elseif ($steps['owner'] && !self::left($steps) && empty($mark['asked'])) {
                $this->save($count, ['asked' => now()->format('Y-m-d H:i:s')]);
                $this->notify($this->owners(), "A {$name} solo le falta tu decisión", self::plural(count($steps['owner']), 'pieza que se perdió', 'piezas que se perdieron')
                    . ' en la calle. Hasta que decidas, no recibe órdenes.', '/piezas-en-la-calle');
            }
        }

        return $n;
    }

    /** Cada hora, a la que ya firmó y le falta lo de los motorizados. Un feriado no se le recuerda (n8n-6). */
    public function remind(): int
    {
        if (Holidays::isHoliday(now())) {
            return 0;
        }
        $n = 0;
        foreach ($this->counts() as $agencyId => $count) {
            if (!self::signed($count) || isset($this->mark($count)['how']) || $count->last_reminder_at?->gt(now()->subMinutes(self::REMIND_MINUTES))) {
                continue;
            }
            $steps = $this->steps($agencyId);
            if (!$steps || (!self::left($steps) && $steps['checked'])) {
                continue; // solo falta lo del dueño
            }
            $what = array_filter([$steps['orders'] ? 'cerrar ' . self::plural(count($steps['orders']), 'pedido', 'pedidos') : null,
                $steps['questions'] ? 'decirnos si ' . (count($steps['questions']) === 1 ? 'se entregó 1 pedido' : 'se entregaron ' . count($steps['questions']) . ' pedidos') : null,
                $steps['pieces'] ? 'recibir ' . self::plural(array_sum(array_column($steps['pieces'], 'quantity')), 'pieza', 'piezas') . ' de los motorizados' : null])
                ?: ['decirnos si cambió la cantidad de algún producto'];
            $this->notify([$agencyId], 'Te falta poco para recibir órdenes', 'Te falta ' . collect($what)->join(', ', ' y ') . '. Entra al sistema: te lleva paso a paso.');
            $count->update(['last_reminder_at' => now(), 'reminders' => $count->reminders + 1]);
            $n++;
        }

        return $n;
    }

    // ── Lo que falta ───────────────────────────────────────────────────────────

    /** Le queda algo suyo por hacer con los motorizados (lo que decide el dueño, no). */
    private static function left(array $steps): bool
    {
        return $steps['orders'] || $steps['questions'] || $steps['pieces'];
    }

    /** «¿Se lo entregaron al cliente?», un pedido por pregunta. */
    private function questions(StockCount $count): array
    {
        $riders = (new RiderOwners())->load([(int) $count->agency_id]);

        return app(DeliveredQuestions::class)->present((int) $count->agency_id, fn (CustodyCase $c) => $riders->label((int) $count->agency_id,
            $c->getAttribute('agency_rider_id'), $c->rider_name, $c->left_at ?? $c->created_at) ?? AgencyRiders::NONE);
    }

    /**
     * Los pedidos que siguen con el motorizado y salieron antes del inventario. Pasar de «Asignado a repartidor» a «En ruta» no es una
     * salida nueva. Sin su salida anotada, cuenta como de antes. La logística propia tiene sus plazos (Logistics\Returns).
     *
     * @return array<int, ?Carbon> pedido => cuándo salió
     */
    private function streetIds(StockCount $count): array
    {
        $street = DB::table('statuses')->whereIn('description', HoldRelease::STREET)->pluck('id')->all();
        $ids = Order::where('agency_id', $count->agency_id)->whereIn('status_id', $street ?: [0])->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($ids === []) {
            return [];
        }
        $left = DB::table('order_tracking_comprehensive_logs')->whereIn('order_id', $ids)->whereIn('to_status_id', $street)
            ->where(fn ($q) => $q->whereNull('from_status_id')->orWhereNotIn('from_status_id', $street))
            ->groupBy('order_id')->selectRaw('order_id, MAX(created_at) AS at')->pluck('at', 'order_id');
        $own = array_flip($this->stock->withRiderMany($ids));
        $out = [];
        foreach ($ids as $id) {
            $at = isset($left[$id]) ? Carbon::parse($left[$id]) : null;
            if (!isset($own[$id]) && ($at === null || $at->lt($count->opens_at))) {
                $out[$id] = $at;
            }
        }

        return $out;
    }

    /** Las piezas que salieron antes del inventario y no han vuelto (también la que el pedido volvió a usar sin confirmarse). */
    private function cases(StockCount $count): Collection
    {
        return CustodyCase::where('agency_id', $count->agency_id)->whereIn('kind', CustodyCases::RIDER_KINDS)
            ->where(fn ($q) => $q->where(fn ($w) => $w->whereIn('status', CustodyCases::OPEN)->whereNull('damaged_at'))
                ->orWhere(fn ($w) => $w->whereIn('owed_state', CustodyCases::OWED_OPEN)->where('owed_qty', '>', 0)))
            ->whereRaw('COALESCE(left_at, created_at) < ?', [$count->opens_at->format('Y-m-d H:i:s')])
            ->orderBy('created_at')->orderBy('id')->get()
            ->filter(fn (CustodyCase $c) => self::isOwed($c) || $c->remaining() > 0)->values();
    }

    private static function isOwed(CustodyCase $c): bool
    {
        return in_array($c->owed_state, CustodyCases::OWED_OPEN, true) && (int) $c->owed_qty > 0;
    }

    private function street(StockCount $count): array
    {
        $left = $this->streetIds($count);
        if ($left === []) {
            return [];
        }
        $names = DB::table('statuses')->whereIn('description', HoldRelease::STREET)->pluck('description', 'id');
        $lines = DB::table('order_products')->whereIn('order_id', array_keys($left))->whereNotNull('product_id')->orderBy('id')->get()->groupBy('order_id');
        $riders = (new RiderOwners())->load([(int) $count->agency_id]);

        return Order::whereIn('id', array_keys($left))->get()->map(fn (Order $o) => [
            'order_id' => (int) $o->id,
            'order' => $o->number_label,
            'status' => (string) ($names[$o->status_id] ?? ''),
            'rider' => $riders->label((int) $count->agency_id, $o->getAttribute('agency_rider_id'), $o->getAttribute('rider_name'), $o->getAttribute('rider_at')) ?? AgencyRiders::NONE,
            'since' => $left[$o->id] ? $this->custody->near($left[$o->id]) : null,
            'products' => ($lines[$o->id] ?? collect())->map(fn ($l) => $this->custody->pieceLabel((int) $l->product_id, $l->variant_id ? (int) $l->variant_id : null)
                . ((int) $l->quantity > 1 ? " ×{$l->quantity}" : ''))->implode(', '),
        ])->sortBy(fn ($o) => [$left[$o['order_id']]?->timestamp ?? 0, $o['order_id']])->values()->all();
    }

    /** @param list<int> $asked las piezas que ya salen en su pregunta */
    private function pieces(StockCount $count, array $asked): array
    {
        $cases = $this->cases($count)->whereNotIn('id', $asked)->values();
        $orders = Order::whereIn('id', $cases->pluck('order_id')->filter()->all())->get()->keyBy('id');
        $riders = (new RiderOwners())->load([(int) $count->agency_id]);

        return $cases->map(function (CustodyCase $c) use ($orders, $riders, $count) {
            $owed = self::isOwed($c);

            return [
                'case_id' => (int) $c->id,
                'order_id' => (int) $c->order_id,
                'order' => $orders[$c->order_id]?->number_label ?? "#{$c->order_id}",
                'piece' => $this->custody->pieceLabel((int) $c->product_id, $c->variant_id ? (int) $c->variant_id : null),
                'quantity' => $owed ? (int) $c->owed_qty : $c->remaining(),
                'rider' => $riders->label((int) $count->agency_id, $c->getAttribute('agency_rider_id'), $c->rider_name, $c->left_at ?? $c->created_at) ?? AgencyRiders::NONE,
                // «Sí, ya la trajo»: el pedido volvió a usar la pieza y no está en «Por recibir»
                'owed' => $owed,
                // Dijo que se perdió en la calle: la agencia ya no la puede confirmar
                'owner' => !$owed && $c->status === 'missing',
            ];
        })->all();
    }

    /** @return list<int> */
    private function owners(): array
    {
        return User::whereNull('deactivated_at')->whereHas('role', fn ($q) => $q->where('description', 'Admin'))->pluck('id')->all();
    }

    private function notify(array $userIds, string $title, string $message, string $url = '/orders'): void
    {
        foreach (User::whereIn('id', $userIds)->get() as $user) {
            rescue(fn () => $user->notify(new CustodyReminderNotification($title, $message, $url)));
        }
    }

    private static function plural(int $n, string $one, string $many): string
    {
        return $n . ' ' . ($n === 1 ? $one : $many);
    }
}
