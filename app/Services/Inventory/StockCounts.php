<?php

namespace App\Services\Inventory;

use App\Constants\OrderStatus;
use App\Models\CustodyCase;
use App\Models\Inventory;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\StockCount;
use App\Models\StockCountLine;
use App\Models\User;
use App\Notifications\CustodyReminderNotification;
use App\Services\Agencies\WorkingHours;
use App\Services\Business\Holidays;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * .205 El conteo firmado (dueño, 05/12/2026: "que cuenten todos los sábados al finalizar la jornada"; "tomar el inventario
 * actual como casi cierto, hasta que yo lo valide 100% y coloque que es cierto el stock de cada producto, ya sea porque la
 * agencia me lo pasa o porque quedaron en cero y yo meto nuevo stock"):
 *
 * - Cada sábado, al cierre de cada agencia, se abre su conteo: todos sus productos y tallas, con los campos vacíos. Hay que
 *   firmarlo antes de que abra su siguiente día de trabajo. Lo que está en la calle no se cuenta.
 * - Al firmar se compara con lo que debería haber en el estante en ese momento: lo del almacén, más lo apartado por pedidos
 *   que siguen en la bodega, menos lo que todavía no volvió (por devolver y los faltantes de una recepción o de un conteo).
 *   Lo que no cuadra se cuenta una vez más, y ese segundo número es el que queda.
 * - Si todo cuadra, se acepta solo. Si no, el dueño lo revisa: «Aceptar el conteo» o «Que cuente otra vez».
 * - El stock de cada producto en cada agencia es «provisional» hasta que es «cierto»: cuando el dueño acepta un conteo de
 *   ese producto (el del sistema o uno que la agencia le pasó y él anota), cuando queda en 0 en esa agencia (desde ahí todo
 *   lo que entra se cuenta y se firma, .204), o cuando el dueño toca «Es cierto». Mientras es provisional, una diferencia solo
 *   corrige el stock; ya cierto, lo que falta queda como faltante (custody_cases, kind count_short) y lo decide el dueño.
 * - En el almacén de una agencia el stock ya no se ajusta a mano: se corrige con un conteo.
 * - Todo empieza después del punto cero.
 */
class StockCounts
{
    /** El día del conteo de cada semana (ISO: 6 = sábado). */
    public const WEEKDAY = 6;

    /** Sin horario, el conteo se abre a esta hora y vence a esta otra del día siguiente. */
    public const DEFAULT_CLOSE = '18:00';
    public const DEFAULT_OPEN = '08:00';

    /** Un conteo que pide el dueño se cuenta en este tiempo. */
    public const SPOT_HOURS = 24;

    /** Lo que la agencia corrigió en la pregunta final del inventario completo (fix). */
    public const FIX = 'fix';

    public function __construct(private DailySnapshot $snapshot, private OrderStock $stock, private CustodyCases $custody)
    {
    }

    public static function enabled(): bool
    {
        return PuntoCero::done();
    }

    /** Los almacenes de las agencias: almacén => agencia. */
    public static function agencyWarehouses(): array
    {
        return DB::table('warehouses as w')->join('users as u', 'u.id', '=', 'w.user_id')->join('roles as r', 'r.id', '=', 'u.role_id')
            ->where('r.description', 'Agencia')->where('w.is_active', true)->get(['w.id as warehouse_id', 'u.id as agency_id'])
            ->mapWithKeys(fn ($r) => [(int) $r->warehouse_id => (int) $r->agency_id])->all();
    }

    /**
     * Cuándo se abre el conteo del sábado $day y cuándo vence (la apertura de su siguiente día de trabajo). n8n-6 (dueño,
     * 15/12/2026: «No voy a trabajar ninguno de los 4 días de los feriados que tocan»): un feriado no es día de trabajo.
     */
    public static function weeklyWindow(?User $agency, Carbon $day): array
    {
        $schedule = $agency ? WorkingHours::weekSchedule($agency) : null;
        $saturday = $day->copy()->startOfDay();
        $close = $schedule === null ? self::DEFAULT_CLOSE : (($schedule[self::WEEKDAY] ?? null)[1] ?? self::DEFAULT_CLOSE);
        $opens = $saturday->copy()->setTimeFromTimeString($close);
        for ($i = 1; $i <= 7; $i++) {
            $next = $saturday->copy()->addDays($i);
            $hours = $schedule === null ? [self::DEFAULT_OPEN, null] : ($schedule[$next->dayOfWeekIso] ?? null);
            if ($hours !== null && !Holidays::isHoliday($next)) {
                return [$opens, $next->setTimeFromTimeString($hours[0] ?? self::DEFAULT_OPEN)];
            }
        }

        return [$opens, $saturday->copy()->addDays(2)->setTimeFromTimeString(self::DEFAULT_OPEN)];
    }

    // ── Abrir ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Abre un conteo: con todos los productos del almacén (o solo los dados) y todas sus tallas. Lo de antes sin firmar se
     * cancela (vale el nuevo).
     * Revisión de la S10 (regresiones 2, trampa 7): el conteo corto de la pregunta de un número no se pierde: el nuevo lleva sus
     * productos y su nota (lo que debería haber, que solo ve el dueño). Lo que el dueño anota por la agencia (owner) se firma en
     * el momento y no cancela el conteo corto.
     *
     * 23/12/2026 (dueño, el inventario completo: «no se les quita hasta que ellos cuenten y firmen»): ningún otro conteo lo reemplaza. El
     * pedido por el dueño o el sorpresa se le suman; lo que el dueño anota por la agencia lo cierra solo si trae todos sus productos.
     */
    public function open(int $warehouseId, string $kind, Carbon $opensAt, Carbon $dueAt, ?array $productIds = null, ?string $note = null): StockCount
    {
        return DB::transaction(function () use ($warehouseId, $kind, $opensAt, $dueAt, $productIds, $note) {
            $reset = $kind === InventoryReset::KIND ? null : $this->pendingReset($warehouseId);
            if ($reset && $kind !== 'owner') {
                return $this->addTo($reset, $productIds ?? [], $note);
            }
            $whole = $reset && array_diff($reset->lines()->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->all(), $productIds ?? []) === [];
            $before = StockCount::where('warehouse_id', $warehouseId)->whereIn('status', ['open', 'recount'])
                ->when($kind === 'owner', fn ($q) => $q->where('kind', '<>', 'check'))
                ->when($reset && !$whole, fn ($q) => $q->where('id', '<>', $reset->id))->lockForUpdate()->get();
            StockCount::whereIn('id', $before->pluck('id')->all() ?: [0])->update(['status' => 'cancelled']);
            $checks = $before->where('kind', 'check');
            $carry = $checks->isEmpty() ? []
                : StockCountLine::whereIn('count_id', $checks->pluck('id')->all())->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
            $note = trim(implode(' · ', array_filter([$note, ...$checks->pluck('note')->filter()->all()])));
            $count = $this->create($warehouseId, $kind, $opensAt, $dueAt, $productIds === null ? null : array_values(array_unique([...$productIds, ...$carry])),
                $note !== '' ? $note : null, $productIds === null ? $carry : []);
            ShelfChecks::moveCount($checks->pluck('id')->all(), (int) $count->id);

            return $count;
        });
    }

    /** El inventario completo que la agencia todavía no firma en ese almacén. */
    private function pendingReset(int $warehouseId): ?StockCount
    {
        return StockCount::where('warehouse_id', $warehouseId)->where('kind', InventoryReset::KIND)->whereIn('status', ['open', 'recount'])
            ->lockForUpdate()->orderByDesc('id')->first();
    }

    /** Suma productos al inventario completo. En la segunda vuelta ya se contaron todos: solo queda la nota. */
    private function addTo(StockCount $reset, array $productIds, ?string $note): StockCount
    {
        $missing = array_values(array_diff(array_map('intval', $productIds), $reset->lines()->pluck('product_id')->map(fn ($id) => (int) $id)->all()));
        if ($reset->status === 'open' && $missing) {
            foreach ($this->linesFor((int) $reset->warehouse_id, $missing) as [$productId, $variantId]) {
                $reset->lines()->create(['product_id' => $productId, 'variant_id' => $variantId]);
            }
        }
        if ($note) {
            $reset->update(['note' => mb_substr(trim(($reset->note ? "{$reset->note} · " : '') . $note), 0, 500)]);
        }

        return $reset;
    }

    /** Crea el conteo con sus líneas, sin tocar los demás. $also: productos que van aunque el almacén ya no los tenga. */
    private function create(int $warehouseId, string $kind, Carbon $opensAt, Carbon $dueAt, ?array $productIds, ?string $note, array $also = []): StockCount
    {
        $count = StockCount::create(['warehouse_id' => $warehouseId, 'agency_id' => CustodyCases::agencyOf($warehouseId), 'kind' => $kind,
            'status' => 'open', 'opens_at' => $opensAt, 'due_at' => $dueAt, 'note' => $note ? mb_substr($note, 0, 500) : null]);
        $lines = $this->linesFor($warehouseId, $productIds);
        $missing = array_values(array_diff($also, array_map(fn ($l) => $l[0], $lines)));
        foreach ([...$lines, ...($missing ? $this->linesFor($warehouseId, $missing) : [])] as [$productId, $variantId]) {
            $count->lines()->create(['product_id' => $productId, 'variant_id' => $variantId]);
        }

        return $count;
    }

    /** «Pedir un conteo»: la agencia cuenta esos productos ahora. */
    public function requestSpot(int $warehouseId, array $productIds, ?string $note = null): StockCount
    {
        $count = $this->open($warehouseId, 'spot', now(), now()->addHours(self::SPOT_HOURS), $productIds, $note);
        $this->notify($count->agency_id, 'El dueño pidió un conteo', 'Cuenta ' . count(array_unique($productIds)) . ' producto(s) de tu bodega y fírmalo en «Por recibir» (la primera columna de Órdenes) antes del ' . self::when($count->due_at) . '.');

        return $count;
    }

    /**
     * S10, la pregunta de un número: si no cuadró (o la agencia no pudo contar), un conteo corto de ese producto. Si la agencia
     * ya tiene un conteo abierto, se le suma ese producto (no se cancela el otro). El porqué ($note, con lo que debería haber)
     * lo ve solo el dueño.
     * Revisión de la S10 (fidelidad 6, trampa 7): si está contando otra vez otro conteo, el corto va aparte y no cancela nada:
     * la agencia lo ve en «Por recibir» cuando firme el otro (forAgency muestra primero el más viejo). Mientras tanto, ese
     * producto sigue a ciegas.
     */
    public function openCheck(int $warehouseId, int $productId, string $note): StockCount
    {
        return DB::transaction(function () use ($warehouseId, $productId, $note) {
            $open = StockCount::where('warehouse_id', $warehouseId)->whereIn('status', ['open', 'recount'])->where('opens_at', '<=', now())
                ->lockForUpdate()->orderByDesc('id')->first();
            if ($open && $open->status === 'open') {
                if (!$open->lines()->where('product_id', $productId)->exists()) {
                    foreach ($this->linesFor($warehouseId, [$productId]) as [$p, $v]) {
                        $open->lines()->create(['product_id' => $p, 'variant_id' => $v]);
                    }
                }
                $open->note = mb_substr(trim(($open->note ? "{$open->note} · " : '') . $note), 0, 500);
                $open->save();

                return $open;
            }
            $count = $this->create($warehouseId, 'check', now(), now()->addHours(self::SPOT_HOURS), [$productId], $note);
            $this->notify($count->agency_id, 'Conteo corto', 'Cuenta ' . $this->label($productId, null) . ' de tu bodega y fírmalo en «Por recibir»'
                . ($open ? ' (te sale cuando termines el que estás contando otra vez)' : '') . ' antes del ' . self::when($count->due_at) . '.');

            return $count;
        });
    }

    /**
     * «Anotar el conteo por la agencia»: el conteo que la agencia le pasó al dueño (por WhatsApp). Se firma a nombre del dueño
     * con su nota y pasa a revisión (o se acepta solo si cuadra).
     *
     * @param array<int, array{product_id:int, variant_id:?int, quantity:int}> $counts
     */
    public function ownerEntry(int $warehouseId, array $counts, string $note, int $by): StockCount
    {
        $productIds = array_values(array_unique(array_map(fn ($c) => (int) $c['product_id'], $counts)));
        if (!$productIds) {
            throw ValidationException::withMessages(['counts' => 'Anota al menos un producto.']);
        }
        $count = $this->open($warehouseId, 'owner', now(), now(), $productIds, $note);

        return $this->submit($count, $counts, $by, null, true);
    }

    // ── Contar ─────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * La agencia firma lo que contó. La primera vez, lo que no cuadra se pide contar otra vez (solo esas líneas); la segunda,
     * queda ese número. Si todo cuadra, se acepta solo; si no, lo revisa el dueño.
     *
     * @param array<int, array{product_id:int, variant_id:?int, quantity:int}> $counts
     */
    public function submit(StockCount $count, array $counts, int $by, ?string $ip, bool $noRecount = false): StockCount
    {
        return DB::transaction(function () use ($count, $counts, $by, $ip, $noRecount) {
            $count = StockCount::lockForUpdate()->findOrFail($count->id);
            if (!in_array($count->status, ['open', 'recount'], true)) {
                throw ValidationException::withMessages(['count' => 'Este conteo ya se firmó.']);
            }
            $given = [];
            foreach ($counts as $c) {
                $qty = (int) ($c['quantity'] ?? -1);
                if ($qty < 0) {
                    throw ValidationException::withMessages(['counts' => 'Una cantidad no puede quedar vacía ni ser negativa.']);
                }
                $given[(int) $c['product_id'] . '|' . (int) ($c['variant_id'] ?? 0)] = $qty;
            }
            $expected = $this->expected((int) $count->warehouse_id);
            $recount = $count->status === 'recount';
            $reset = $count->kind === InventoryReset::KIND;
            if ($reset && !$recount) {
                $this->beforeReset($count, $given);
            }
            $lines = $count->lines()->get();
            $pending = $recount ? $lines->filter(fn ($l) => $l->counted !== null && $l->recount === null && $l->counted !== $l->expected) : $lines;
            foreach ($pending as $line) {
                $key = "{$line->product_id}|" . (int) $line->variant_id;
                if (!array_key_exists($key, $given)) {
                    throw ValidationException::withMessages(['counts' => 'Falta contar ' . $this->label((int) $line->product_id, $line->variant_id) . ' (0 si no hay ninguna).']);
                }
                $line->expected = $expected[$key] ?? 0;
                $line->{$recount ? 'recount' : 'counted'} = $given[$key];
                $line->save();
            }

            $count->signed_by = $by;
            $count->sign_ip = $ip;
            $count->submitted_at = now();
            $needsRecount = !$recount && !$noRecount && $lines->contains(fn ($l) => $l->counted !== $l->expected);
            if ($needsRecount) {
                $count->status = 'recount';
                $count->save();

                return $count->fresh();
            }

            // Queda el último número; lo que contó y cuadró al primero, queda igual
            $verified = Inventory::where('warehouse_id', $count->warehouse_id)->whereNotNull('verified_at')->pluck('product_id')->flip();
            foreach ($count->lines()->get() as $line) {
                $line->final = $line->recount ?? $line->counted;
                // En el reseteo, lo que cuadró al primero ya está bien: una pieza que llegó mientras contaba otra vez lo demás no lo cambia
                $line->expected = $reset && $line->recount === null ? (int) $line->expected : ($expected["{$line->product_id}|" . (int) $line->variant_id] ?? 0);
                $line->diff = $line->final - $line->expected;
                // El reseteo es el punto de partida: lo que no cuadra se corrige, sin faltante (dueño, 23/12/2026)
                $line->was_verified = !$reset && isset($verified[$line->product_id]);
                $line->save();
            }
            $count->status = 'review';
            $count->save();
            // El reseteo se acepta solo (dueño, 23/12/2026: «que sea automático y no necesite de mí»)
            if ($reset || $count->lines()->where('diff', '<>', 0)->doesntExist()) {
                return $this->accept($count, $by);
            }

            return $count->fresh();
        });
    }

    /**
     * El inventario completo (InventoryReset): antes de firmarlo, lo que se quedó con un motorizado tiene que tener respuesta (si no,
     * al confirmarlo después se sumaría dos veces), y lo que la agencia tiene y no estaba en la lista entra al conteo.
     */
    private function beforeReset(StockCount $count, array $given): void
    {
        $ask = app(DeliveredQuestions::class)->cases(null, null, (int) $count->warehouse_id);
        $n = $ask->whereNull('no_reason')->pluck('order_id')->unique()->count();
        if ($n > 0) {
            throw ValidationException::withMessages(['counts' => 'Primero dinos si ' . ($n === 1 ? 'se entregó 1 pedido que tenía' : "se entregaron {$n} pedidos que tenían")
                . ' los motorizados. Sale en los pasos de «Para recibir órdenes»; si no lo ves, recarga la página. Lo que escribiste no se pierde.']);
        }
        $waiting = DB::table('custody_cases')->where('warehouse_id', $count->warehouse_id)->whereIn('kind', CustodyCases::RIDER_KINDS)->whereNotIn('id', $ask->pluck('id')->all())
            ->where(fn ($q) => $q->where('status', 'pending')->orWhere(fn ($w) => $w->where('status', 'late')->whereNull('no_reason')))->count();
        if ($waiting > 0) {
            throw ValidationException::withMessages(['counts' => 'Primero contesta en «Por recibir» si ' . ($waiting === 1 ? 'volvió la pieza que tenía' : "volvieron las {$waiting} piezas que tenían")
                . ' los motorizados. Después firmas: lo que escribiste no se pierde.']);
        }
        $have = $count->lines()->get()->mapWithKeys(fn ($l) => ["{$l->product_id}|" . (int) $l->variant_id => true]);
        $extra = array_values(array_unique(array_map(fn ($k) => (int) explode('|', $k)[0], array_keys(array_diff_key($given, $have->all())))));
        $known = Inventory::where('warehouse_id', $count->warehouse_id)->whereIn('product_id', $extra ?: [0])->pluck('product_id')->map(fn ($id) => (int) $id)->all();
        foreach ($known ? $this->linesFor((int) $count->warehouse_id, $known) : [] as [$p, $v]) {
            if (!isset($have["{$p}|" . (int) $v]) && array_key_exists("{$p}|" . (int) $v, $given)) {
                $count->lines()->create(['product_id' => $p, 'variant_id' => $v]);
            }
        }
    }

    /**
     * Lo anotado en la bodega, producto por producto y talla por talla, para la pregunta final (ReadyToStart). Es lo mismo que se compara en un
     * conteo: lo que hay en el estante, también lo dañado y lo apartado. $hidden: los que la agencia no ve ahora (Blind), sin su número.
     */
    public function amounts(int $warehouseId, array $hidden = []): array
    {
        $expected = $this->expected($warehouseId);
        $groups = $this->group(array_map(fn ($l) => (object) ['product_id' => $l[0], 'variant_id' => $l[1]], $this->linesFor($warehouseId, null, true)));
        foreach ($groups as &$g) {
            foreach ($g['sizes'] as &$s) {
                $s['have'] = in_array($g['product_id'], $hidden, true) ? null : (int) ($expected["{$g['product_id']}|" . (int) $s['variant_id']] ?? 0);
            }
            unset($s);
        }

        return $groups;
    }

    /**
     * Lo que la agencia corrige en la pregunta final (dueño, 26/12/2026). Queda como un conteo aparte, firmado, solo con lo que cambió; el
     * stock se corrige sin faltante, como en el inventario completo, y sin porcentaje: no es un conteo de toda la bodega.
     *
     * @param array<int, array{product_id:int, variant_id:?int, quantity:int}> $counts
     * @return list<array{piece: string, before: int, now: int}>
     */
    public function fix(StockCount $reset, array $counts, int $by, ?string $ip): array
    {
        return DB::transaction(function () use ($reset, $counts, $by, $ip) {
            $w = (int) $reset->warehouse_id;
            $expected = $this->expected($w);
            $known = [];
            foreach ($this->linesFor($w, null, true) as [$p, $v]) {
                $known["{$p}|" . (int) $v] = [$p, $v];
            }
            $given = [];
            foreach ($counts as $c) {
                $key = (int) $c['product_id'] . '|' . (int) ($c['variant_id'] ?? 0);
                if (!isset($known[$key])) {
                    throw ValidationException::withMessages(['counts' => 'Ese producto no es de tu bodega.']);
                }
                $given[$key] = (int) $c['quantity'];
            }
            $changed = array_filter($given, fn ($qty, $key) => $qty !== (int) ($expected[$key] ?? 0), ARRAY_FILTER_USE_BOTH);
            if (!$changed) {
                return [];
            }
            $count = StockCount::create(['warehouse_id' => $w, 'agency_id' => $reset->agency_id, 'kind' => self::FIX, 'status' => 'review', 'opens_at' => now(), 'due_at' => now(),
                'submitted_at' => now(), 'signed_by' => $by, 'sign_ip' => $ip, 'note' => 'Lo corrigió la agencia al terminar su inventario completo']);
            $out = [];
            foreach ($changed as $key => $qty) {
                [$p, $v] = $known[$key];
                $before = (int) ($expected[$key] ?? 0);
                $count->lines()->create(['product_id' => $p, 'variant_id' => $v, 'expected' => $before, 'counted' => $qty, 'final' => $qty, 'diff' => $qty - $before, 'was_verified' => false]);
                $out[] = ['piece' => $this->label((int) $p, $v ? (int) $v : null), 'before' => $before, 'now' => $qty];
            }
            $this->accept($count, $by);
            $count->fresh()->update(['accuracy' => null]);

            return $out;
        });
    }

    // ── El dueño ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * «Aceptar el conteo»: lo contado pasa a ser el stock, y cada producto contado queda cierto. Si ya era cierto y falta
     * algo, es un faltante (en revisión en la agencia, lo decide el dueño); si era provisional, solo se corrige.
     */
    public function accept(StockCount $count, int $by): StockCount
    {
        return DB::transaction(function () use ($count, $by) {
            $count = StockCount::lockForUpdate()->findOrFail($count->id);
            if ($count->status !== 'review') {
                throw ValidationException::withMessages(['count' => 'Ese conteo no está por revisar.']);
            }
            $w = (int) $count->warehouse_id;
            $label = 'Conteo del ' . self::when($count->submitted_at ?? now());
            $lines = $count->lines()->get();
            foreach ($lines as $line) {
                $v = $line->variant_id ? (int) $line->variant_id : null;
                if ((int) $line->diff === 0) {
                    $line->outcome = 'ok';
                } elseif ($line->was_verified && $line->diff < 0) {
                    $n = -$line->diff;
                    $this->stock->intoReview($w, (int) $line->product_id, $v, $n, "{$label}: debería haber {$line->expected} y la agencia contó {$line->final}");
                    $case = $this->custody->openReceipt('count_short', $w, $count->agency_id, (int) $line->product_id, $v, $n,
                        "{$label}: debería haber {$line->expected} y la agencia contó {$line->final}", $count->submitted_at ?? now());
                    $case->count_id = $count->id;
                    $case->save();
                    $line->outcome = 'short';
                    $line->case_id = $case->id;
                } else {
                    $this->correct($w, (int) $line->product_id, $v, (int) $line->diff, "{$label}" . ($line->was_verified ? ': sobraban' : ($count->kind === self::FIX ? ': lo corrigió la agencia al terminar su inventario' : ': corrección de arranque (el stock era provisional)')), (int) $count->id);
                    $line->outcome = $line->was_verified ? 'over' : 'corrected';
                }
                $line->save();
            }
            $this->verify($w, $lines->pluck('product_id')->unique()->all(), 'count', $by);
            $count->status = 'accepted';
            $count->accepted_at = now();
            $count->accepted_by = $by;
            $count->accuracy = $lines->count() ? round(100 * $lines->where('diff', 0)->count() / $lines->count(), 2) : 100;
            $count->save();
            foreach ($lines->pluck('product_id')->unique() as $productId) {
                try {
                    app(\App\Services\InventoryService::class)->recheckStock((int) $productId, $w, false);
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            return $count->fresh();
        });
    }

    /** «Que cuente otra vez»: el mismo conteo vuelve a la agencia, con los campos vacíos. */
    public function reopen(StockCount $count): StockCount
    {
        if (!in_array($count->status, ['review', 'recount'], true)) {
            throw ValidationException::withMessages(['count' => 'Ese conteo no está por revisar.']);
        }
        $count->lines()->update(['expected' => null, 'counted' => null, 'recount' => null, 'final' => null, 'diff' => null]);
        $count->update(['status' => 'open', 'kind' => $count->kind === 'owner' ? 'spot' : $count->kind, 'due_at' => now()->addHours(self::SPOT_HOURS),
            'submitted_at' => null, 'overdue_notified_at' => null]);
        $this->notify($count->agency_id, 'Cuenta otra vez', 'El dueño te pide contar otra vez y firmarlo en «Por recibir» antes del ' . self::when($count->due_at) . '.');

        return $count->fresh();
    }

    /** El stock de estos productos en esta agencia ya es cierto (por un conteo, porque quedó en 0 o porque lo dice el dueño). */
    public function verify(int $warehouseId, array $productIds, string $source, ?int $by): int
    {
        return Inventory::where('warehouse_id', $warehouseId)->whereIn('product_id', $productIds)
            ->update(['verified_at' => now(), 'verified_by' => $by, 'verified_source' => $source]);
    }

    /** Lo que quedó en 0 en una agencia (nada en el estante, nada apartado, nada por volver) ya es cierto. */
    public function verifyEmpty(?int $warehouseId = null, ?int $productId = null): int
    {
        $warehouses = $warehouseId ? [$warehouseId] : array_keys(self::agencyWarehouses());
        $done = 0;
        foreach ($warehouses as $w) {
            if (!CustodyCases::agencyOf((int) $w)) {
                continue;
            }
            $busy = collect($this->snapshot->current((int) $w))->filter(fn ($r) => $r['held_shelf'] || $r['held_street'] || $r['absent'])
                ->pluck('product_id')->unique()->all();
            $done += Inventory::where('warehouse_id', $w)->whereNull('verified_at')->where('quantity', 0)->where('defective_stock', 0)
                ->when($productId, fn ($q) => $q->where('product_id', $productId))
                ->whereNotIn('product_id', $busy ?: [0])
                ->update(['verified_at' => now(), 'verified_by' => null, 'verified_source' => 'zero']);
        }

        return $done;
    }

    /**
     * Cada 15 minutos: abre el conteo del sábado al cierre de cada agencia, marca lo vencido y se lo recuerda a la agencia cada
     * hora mientras trabaja; lo que quedó en 0 pasa a cierto.
     *
     * @return array{opened: int, overdue: int, reminded: int, verified: int}
     */
    public function tick(): array
    {
        $out = ['opened' => 0, 'overdue' => 0, 'reminded' => 0, 'verified' => 0];
        // Revisión de la S10 (trampa 5, regresiones 7): sin punto cero, lo vencido de las agencias con la recepción a ciegas
        // encendida (el conteo corto, el que pide el dueño) también se marca y se recuerda. Lo demás sigue esperando el punto cero.
        $enabled = self::enabled();
        $switched = Receipts::switches();
        if (!$enabled && !$switched) {
            return $out;
        }
        $now = now();
        // El sábado del punto cero ya contaron por fuera: el primer conteo dentro del sistema es el sábado siguiente
        $zero = $enabled ? Carbon::parse((string) \App\Models\Setting::get(PuntoCero::SETTING)) : null;
        if ($zero && $now->dayOfWeekIso === self::WEEKDAY && !$zero->isSameDay($now)) {
            foreach (self::agencyWarehouses() as $w => $agencyId) {
                [$opens, $due] = self::weeklyWindow(User::find($agencyId), $now);
                // 23/12/2026: con el inventario completo sin firmar, o firmado hoy, no se le pide otro conteo encima
                if ($now->lt($opens) || StockCount::where('warehouse_id', $w)->where('kind', 'weekly')->where('opens_at', $opens)->exists()
                    || StockCount::where('warehouse_id', $w)->where('kind', InventoryReset::KIND)
                        ->where(fn ($q) => $q->whereIn('status', ['open', 'recount'])->orWhere('accepted_at', '>=', $now->copy()->startOfDay()))->exists()) {
                    continue;
                }
                $this->open((int) $w, 'weekly', $opens, $due);
                $this->notify($agencyId, 'Conteo de la semana', 'Cuenta todo lo que hay en tu bodega y fírmalo en «Por recibir» (la primera columna de Órdenes) antes del ' . self::when($due) . '.');
                $out['opened']++;
            }
        }
        foreach (StockCount::whereIn('status', ['open', 'recount'])->where('kind', '<>', InventoryReset::KIND)->where('due_at', '<', $now)->get() as $count) { // el reseteo se recuerda solo (InventoryReset)
            if (!$enabled && !isset($switched[(int) $count->agency_id])) {
                continue;
            }
            if (!$count->overdue_notified_at) {
                $count->overdue_notified_at = $now;
                $count->save();
                $out['overdue']++;
            }
            $agency = User::find($count->agency_id);
            $works = $agency && $this->worksNow($agency, $now);
            if ($works && (!$count->last_reminder_at || $count->last_reminder_at->lte($now->copy()->subMinutes(55)))) {
                $this->notify($count->agency_id, 'Conteo vencido', 'Tu conteo venció el ' . self::when($count->due_at) . ': cuéntalo y fírmalo en «Por recibir».');
                $count->last_reminder_at = $now;
                $count->reminders++;
                $count->save();
                $out['reminded']++;
            }
        }
        $out['verified'] = $enabled ? $this->verifyEmpty() : 0;

        return $out;
    }

    // ── Lo que se lee ──────────────────────────────────────────────────────────────────────────────────────────────

    /** Para la agencia: su conteo abierto (sin lo que debería haber) y lo que está en la calle (no se cuenta). */
    public function forAgency(int $agencyId): array
    {
        $warehouses = DB::table('warehouses')->where('user_id', $agencyId)->pluck('id')->all();
        $count = StockCount::whereIn('warehouse_id', $warehouses ?: [0])->whereIn('status', ['open', 'recount'])->where('opens_at', '<=', now())
            ->orderBy('id')->first();
        if (!$count) {
            return [];
        }
        $lines = $count->lines()->get();
        if ($count->status === 'recount') {
            $lines = $lines->filter(fn ($l) => $l->counted !== null && $l->recount === null && $l->counted !== $l->expected);
        }
        $streetNow = Order::whereIn('status_id', DB::table('statuses')->whereIn('description', HoldRelease::STREET)->pluck('id')->all())
            ->where('agency_id', $agencyId)->get(['id', 'name']);

        return [[
            'id' => (int) $count->id,
            'kind' => $count->kind,
            'label' => match ($count->kind) { 'weekly' => 'Conteo de la semana', 'check' => 'Conteo corto', InventoryReset::KIND => 'Inventario completo',
                default => 'Conteo que pidió el dueño' }, // S10: check
            'status' => $count->status,
            'due' => self::near($count->due_at),
            'overdue' => $count->due_at !== null && $count->due_at->lt(now()),
            'products' => $count->kind === InventoryReset::KIND ? $this->withReset($count, $lines) : $this->group($lines),
            'others' => $count->kind === InventoryReset::KIND && $count->status === 'open' ? $this->others($count, $lines) : [],
            'street' => $streetNow->map(fn ($o) => $o->number_label)->values()->all(),
        ]];
    }

    /**
     * El inventario completo: en la segunda vuelta la agencia ve lo que dice el sistema, lo que contó y las pistas de cada producto, para
     * que lo resuelva ella (dueño, 23/12/2026). La primera vez sigue a ciegas, como todos los conteos (regla 112).
     */
    private function withReset(StockCount $count, $lines): array
    {
        $groups = $this->group($lines);
        if ($count->status !== 'recount') {
            return $groups;
        }
        $by = $lines->keyBy(fn ($l) => "{$l->product_id}|" . (int) $l->variant_id);
        try {
            $hints = app(CountHints::class)->for($count, $lines);
        } catch (\Throwable $e) { // sin pistas también se puede contar
            report($e);
            $hints = [];
        }
        foreach ($groups as &$g) {
            $g['hints'] = $hints[$g['product_id']] ?? [];
            foreach ($g['sizes'] as &$s) {
                $l = $by["{$g['product_id']}|" . (int) $s['variant_id']];
                $s += ['expected' => (int) $l->expected, 'counted' => (int) $l->counted];
            }
            unset($s);
        }

        return $groups;
    }

    /** Lo que esta bodega tuvo alguna vez y no está en la lista: «Tengo algo que no está en la lista». */
    private function others(StockCount $count, $lines): array
    {
        $ids = Inventory::where('warehouse_id', $count->warehouse_id)->whereNotIn('product_id', $lines->pluck('product_id')->unique()->all() ?: [0])->pluck('product_id')->all();

        return $ids ? $this->group(array_map(fn ($l) => (object) ['product_id' => $l[0], 'variant_id' => $l[1]], $this->linesFor((int) $count->warehouse_id, $ids))) : [];
    }

    /** Para la pantalla del dueño. */
    public function overview(): array
    {
        $weeklyOn = self::enabled(); // .249: el conteo de cada sábado (necesita el punto cero)
        $agencies = self::agencyWarehouses();
        $names = User::whereIn('id', array_values($agencies))->pluck('names', 'id');
        $receipts = Receipts::switches(); // S10
        $waiting = Receipts::waitingByAgency();
        $checks = ShelfChecks::monthByAgency();
        $review = StockCount::where('status', 'review')->orderBy('submitted_at')->get();
        $rows = [];
        $pendingCharges = AgencyCharges::pendingByAgency();
        $verifiedTotal = 0;
        $productsTotal = 0;
        foreach ($agencies as $w => $agencyId) {
            $inv = Inventory::where('warehouse_id', $w)->where(fn ($q) => $q->where('quantity', '<>', 0)->orWhereNotNull('verified_at'))->get(['product_id', 'verified_at']);
            $verified = $inv->whereNotNull('verified_at')->count();
            $verifiedTotal += $verified;
            $productsTotal += $inv->count();
            $open = StockCount::where('warehouse_id', $w)->whereIn('status', ['open', 'recount'])->orderByDesc('id')->first();
            $last = StockCount::where('warehouse_id', $w)->where('status', 'accepted')->where('kind', '<>', self::FIX)->orderByDesc('accepted_at')->first();
            // .249 (inventario-8): sin el punto cero el conteo del sábado no sale (tick): no hay «próximo conteo» que
            // prometer (y no se lee la fecha vacía del punto cero, que daba «hoy»)
            $opens = null;
            if ($weeklyOn) {
                [$opens] = self::weeklyWindow(User::find($agencyId), self::nextWeekday());
                if ($opens->isToday() && ($opens->lt(now()) || Carbon::parse((string) \App\Models\Setting::get(PuntoCero::SETTING))->isToday())) {
                    [$opens] = self::weeklyWindow(User::find($agencyId), self::nextWeekday()->addWeek());
                }
            }
            $month = now()->startOfMonth();
            // S1 (inventario-4): también lo «Por confirmar»; «volvió a salir sin confirmar» ya no cuenta como a tiempo (CustodyCases::onTime)
            $returns = CustodyCase::where('agency_id', $agencyId)->whereIn('kind', CustodyCases::RIDER_KINDS)->where('created_at', '>=', $month)
                ->whereNotIn('status', CustodyCases::OPEN)->get(['status', 'confirmed_at', 'due_at', 'owed_closed_how', 'damaged_at']); // P1S2: con la dañada
            ['on_time' => $onTime, 'total' => $measured, 'never_left' => $neverLeft] = CustodyCases::onTime($returns);
            // Revisión de la P1S2 (regresiones 3): también la «Falta» que el dueño dio por «Pérdida» o «Descontar» (sus piezas son
            // owed_qty); la que llegó dañada no faltó (CustodyCases::shortPieces)
            $shorts = CustodyCase::where('agency_id', $agencyId)->where('created_at', '>=', $month)
                ->where(fn ($q) => $q->whereIn('kind', ['count_short', 'transfer_short', 'purchase_short'])->orWhereIn('status', ['lost', 'charged'])
                    ->orWhereIn('owed_closed_how', ['lost', 'charged']))->get()
                ->filter(fn (CustodyCase $c) => CustodyCases::shortPieces($c) > 0)->values();
            $accepted = StockCount::where('warehouse_id', $w)->where('status', 'accepted')->where('kind', '<>', self::FIX)->orderByDesc('accepted_at')->limit(4)->pluck('accuracy');
            $pending = $pendingCharges[$agencyId] ?? ['total' => 0, 'count' => 0];
            $rows[] = [
                'risk' => Watch\Learner::agencyLevel((int) $agencyId), // .208
                // S10: la recepción firmada y a ciegas de esta agencia (su interruptor), lo que espera su conteo y la pregunta de un
                // número de este mes
                'receipts' => [
                    'on' => isset($receipts[$agencyId]) || PuntoCero::done(),
                    'switch' => isset($receipts[$agencyId]),
                    'since' => isset($receipts[$agencyId]) ? self::when(Carbon::parse($receipts[$agencyId])) : null,
                    'waiting' => (int) ($waiting[$agencyId] ?? 0),
                    // revisión de la S10: unsure = no se pudo saber (piezas que pueden andar en la calle o una caja sin firmar)
                    'checks' => $checks[$agencyId]['checks'] ?? ['asked' => 0, 'matched' => 0, 'unsure' => 0],
                    'unsure_notes' => $checks[$agencyId]['unsure_notes'] ?? [],
                ],
                // .206: el tablero de la agencia
                'board' => [
                    'accuracy' => $accepted->isNotEmpty() ? (int) round((float) $accepted->avg()) : null,
                    'returns_on_time' => $measured ? (int) round(100 * $onTime / $measured) : null,
                    'returns' => $measured,
                    // Revisión de la S1 (M4 de la trampa): «Nunca salió» no se mide como «a tiempo»; se cuenta aparte
                    'never_left' => $neverLeft,
                    'receipt_issues' => CustodyCase::where('agency_id', $agencyId)->where('created_at', '>=', $month)->whereIn('kind', Receipts::KINDS)->count(),
                    'short_value' => round($shorts->sum(fn ($c) => CustodyCases::shortPieces($c) * AgencyCharges::salePrice($c)), 2),
                    'short_pieces' => (int) $shorts->sum(fn ($c) => CustodyCases::shortPieces($c)),
                    'to_charge' => $pending['total'],
                ],
                'agency_id' => (int) $agencyId,
                'warehouse_id' => (int) $w,
                'agency' => (string) ($names[$agencyId] ?? ''),
                'verified' => $verified,
                'products' => $inv->count(),
                'next' => $opens ? self::when($opens) : null, // .249: null sin el punto cero (el conteo del sábado está apagado)
                'open' => $open ? ['id' => (int) $open->id, 'status' => $open->status, 'due' => self::near($open->due_at),
                    'overdue' => $open->due_at !== null && $open->due_at->lt(now()), 'kind' => $open->kind] : null,
                'last' => $last ? ['when' => self::when($last->accepted_at), 'accuracy' => $last->accuracy] : null,
                'ready' => rescue(fn () => app(ReadyToStart::class)->forOwner((int) $agencyId)), // 25/12/2026: lo que le falta para recibir órdenes
            ];
        }
        $monthShort = CustodyCase::where('kind', 'count_short')->where('created_at', '>=', now()->startOfMonth())->get();

        return [
            'weekly_on' => $weeklyOn, // .249: si no, la pantalla dice «Apagado: esperaba el punto cero»
            'scoreboard' => [
                'verified' => $verifiedTotal,
                'products' => $productsTotal,
                'review' => $review->count(),
                'short_value' => round($monthShort->sum(fn ($c) => $c->quantity * (float) $c->unit_cost_usd), 2),
                'short_pieces' => (int) $monthShort->sum('quantity'),
            ],
            'review' => $review->map(fn ($c) => $this->present($c, true))->values()->all(),
            'agencies' => $rows,
            'history' => StockCount::where('status', 'accepted')->where('accepted_at', '>=', now()->subDays(60))->orderByDesc('accepted_at')->limit(50)->get()
                ->map(fn ($c) => $this->present($c, false))->values()->all(),
        ];
    }

    /** Los productos de una agencia, con sus tallas y si su stock ya es cierto (para «Es cierto», «Pedir» y «Anotar»). */
    public function products(int $warehouseId): array
    {
        $inv = Inventory::where('warehouse_id', $warehouseId)->get(['product_id', 'quantity', 'verified_at', 'verified_source'])->keyBy('product_id');
        $out = [];
        foreach ($this->group(collect($this->linesFor($warehouseId, null, true))->map(fn ($l) => (object) ['product_id' => $l[0], 'variant_id' => $l[1]])) as $p) {
            $row = $inv[$p['product_id']] ?? null;
            $out[] = $p + ['quantity' => (int) ($row->quantity ?? 0), 'verified' => $row?->verified_at !== null,
                'verified_how' => match ($row?->verified_source) { 'count' => 'por un conteo', 'zero' => 'quedó en 0', 'owner' => 'lo dijiste tú',
                    'receipt' => 'llegó por primera vez y la agencia lo firmó', default => null }, // S10: receipt
                'verified_when' => $row?->verified_at ? self::when(Carbon::parse($row->verified_at)) : null];
        }
        usort($out, fn ($a, $b) => [$a['verified'], $a['product']] <=> [$b['verified'], $b['product']]);

        return $out;
    }

    /** Para «Tu día»: los conteos por revisar, los vencidos y los faltantes de conteo por decidir. */
    public function facts(): array
    {
        $names = User::pluck('names', 'id');

        return [
            'review' => StockCount::where('status', 'review')->get()->map(fn ($c) => ['agency' => (string) ($names[$c->agency_id] ?? ''),
                'when' => self::when($c->submitted_at), 'diffs' => $c->lines()->where('diff', '<>', 0)->count()])->values()->all(),
            'overdue' => StockCount::whereIn('status', ['open', 'recount'])->where('due_at', '<', now())->get()->map(fn ($c) => ['agency' => (string) ($names[$c->agency_id] ?? ''),
                'due' => self::when($c->due_at)])->values()->all(),
            'short' => $this->custody->needsOwner()->where('kind', 'count_short')->map(fn ($c) => $this->custody->present($c))->values()->all(),
        ];
    }

    /** Un conteo, como lo lee el dueño. */
    public function present(StockCount $c, bool $withLines): array
    {
        $names = User::whereIn('id', array_filter([$c->agency_id, $c->signed_by, $c->accepted_by]))->pluck('names', 'id');
        $lines = $c->lines()->get();
        $out = [
            'id' => (int) $c->id,
            'agency' => (string) ($names[$c->agency_id] ?? ''),
            'kind' => $c->kind,
            'kind_label' => match ($c->kind) { 'weekly' => 'Conteo de la semana', 'spot' => 'Conteo pedido', 'check' => 'Conteo corto (pregunta de un número)', InventoryReset::KIND => 'Inventario completo',
                self::FIX => 'Corrección de la agencia al terminar su inventario', default => 'Anotado por ti' },
            'status' => $c->status,
            'signed' => $c->submitted_at ? self::when($c->submitted_at) . ' · ' . ($names[$c->signed_by] ?? '') : null,
            'note' => $c->note,
            'accuracy' => $c->accuracy,
            'lines_total' => $lines->count(),
            'diffs' => $lines->where('diff', '<>', 0)->count(),
            'short' => (int) $lines->filter(fn ($l) => $l->diff < 0 && $l->was_verified)->sum(fn ($l) => -$l->diff),
        ];
        if ($withLines) {
            // .249 (inventario-8): el «debería haber» puede estar inflado por piezas que siguen apartadas por pedidos ya
            // cerrados. Solo avisa (el número no cambia)
            $inflated = $c->status === 'review' ? $this->closedHolds((int) $c->warehouse_id) : [];
            $out['lines'] = $lines->filter(fn ($l) => (int) $l->diff !== 0)->map(fn ($l) => [
                'product' => $this->label((int) $l->product_id, null),
                'size' => $l->variant_id ? (string) ProductVariant::whereKey($l->variant_id)->value('title') : null,
                'expected' => $l->expected, 'counted' => $l->counted, 'recount' => $l->recount, 'final' => $l->final, 'diff' => $l->diff,
                'verified' => $l->was_verified,
                'effect' => $l->diff < 0 ? ($l->was_verified ? 'Faltante: lo decides tú' : 'Se corrige (era provisional)') : ($l->was_verified ? 'Sobran: se suman' : 'Se corrige (era provisional)'),
                'inflated' => $l->diff < 0 ? self::inflatedFor($inflated, (int) $l->product_id, $l->variant_id ? (int) $l->variant_id : null) : null,
            ])->values()->all();
        }

        return $out;
    }

    /**
     * .249 (inventario-8; secciones/inventario › regla 76): lo que siguen apartando en este almacén los pedidos que ya
     * no apartan (cancelados, rechazados, devueltos o vueltos atrás: la misma regla que LedgerCheck::holdFindings, sin su fecha
     * de corte, porque justo los viejos son los que inflan el «debería haber» de un conteo). Por producto y talla, como las
     * líneas del conteo ("producto|talla", 0 sin talla): cuántas piezas y hasta 5 pedidos. La talla la da OrderStock::held, la
     * misma cuenta que suelta la pieza (un movimiento viejo sin talla toma la de su línea). Los que tiene un rider de la
     * logística propia no cuentan (vuelven con el retorno).
     *
     * @return array<string, array{pieces: int, orders: list<string>}>
     */
    public function closedHolds(int $warehouseId): array
    {
        $returns = DB::table('statuses')->whereIn('description', OrderStatus::RETURN_STATUSES)->pluck('id')->map(fn ($id) => (int) $id)->all() ?: [0];
        $net = "SUM(CASE WHEN m.movement_type = 'out' THEN m.quantity ELSE -m.quantity END)";
        // Los pedidos cerrados con algo sin cuadrar en este almacén (por talla o por el nombre de la talla: lo viejo sin talla lo
        // resuelve held, que es quien dice cuánto aparta de verdad cada talla)
        $ids = DB::table('inventory_movements as m')->join('orders as o', 'o.id', '=', 'm.reference_id')
            ->where('m.reference_type', OrderStock::REFERENCE)->where('m.status', 'completed')->whereIn('m.movement_type', ['out', 'in'])
            ->whereRaw('COALESCE(m.from_warehouse_id, m.to_warehouse_id) = ?', [$warehouseId])
            ->where(fn ($q) => $q->where('o.is_return', true)->orWhereIn('o.status_id', $returns))
            ->groupBy('m.reference_id', 'm.product_id', 'm.variant_id', 'm.size')
            ->havingRaw("{$net} <> 0")
            ->selectRaw('m.reference_id AS order_id')
            ->pluck('order_id')->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
        if ($ids === []) {
            return [];
        }
        $withRider = array_flip($this->stock->withRiderMany($ids));
        $out = [];
        foreach (Order::whereIn('id', $ids)->orderBy('id')->get() as $order) {
            if (isset($withRider[(int) $order->id])) {
                continue;
            }
            foreach ($this->stock->held($order) as $h) {
                if ($h['warehouse_id'] !== $warehouseId || $h['quantity'] <= 0) {
                    continue;
                }
                $key = $h['product_id'] . '|' . (int) $h['variant_id'];
                $out[$key] ??= ['pieces' => 0, 'orders' => []];
                $out[$key]['pieces'] += $h['quantity'];
                $label = '#' . ltrim((string) ($order->name ?? $order->id), '#');
                if (count($out[$key]['orders']) < 5 && !in_array($label, $out[$key]['orders'], true)) {
                    $out[$key]['orders'][] = $label;
                }
            }
        }

        return $out;
    }

    /**
     * .249: lo apartado que puede inflar una línea del conteo: lo de su talla y, en un producto con tallas, lo que quedó
     * sin talla conocida (puede ser esta). Lo de otra talla, no: no explica este faltante.
     *
     * @param array<string, array{pieces: int, orders: list<string>}> $inflated
     * @return array{pieces: int, orders: list<string>}|null
     */
    private static function inflatedFor(array $inflated, int $productId, ?int $variantId): ?array
    {
        $own = $inflated["{$productId}|" . ($variantId ?? 0)] ?? null;
        $unknown = $variantId ? ($inflated["{$productId}|0"] ?? null) : null;
        if ($own === null || $unknown === null) {
            return $own ?? $unknown;
        }

        return ['pieces' => $own['pieces'] + $unknown['pieces'],
            'orders' => array_slice(array_values(array_unique([...$own['orders'], ...$unknown['orders']])), 0, 5)];
    }

    // ── Piezas sueltas ─────────────────────────────────────────────────────────────────────────────────────────────

    /** Lo que debería haber en el estante ahora, por "producto|talla". */
    public function expected(int $warehouseId): array
    {
        $out = [];
        foreach ($this->snapshot->current($warehouseId) as $r) {
            $out["{$r['product_id']}|{$r['variant_id']}"] = $r['stock'] + $r['held_shelf'] - $r['absent'];
        }
        // En el inventario completo, la pieza de una novedad que espera «¿se lo entregaron?» no se busca en el estante
        foreach (app(DeliveredQuestions::class)->offShelf($warehouseId) as $key => $n) {
            $out[$key] = ($out[$key] ?? 0) - $n;
        }

        return $out;
    }

    /** Corrige el stock de un producto y talla como corrección de conteo (con "Old/New", como cualquier ajuste). */
    private function correct(int $warehouseId, int $productId, ?int $variantId, int $delta, string $notes, ?int $countId = null): void
    {
        $inv = Inventory::where('warehouse_id', $warehouseId)->where('product_id', $productId)->lockForUpdate()->first();
        if (!$inv) {
            Inventory::create(['warehouse_id' => $warehouseId, 'product_id' => $productId, 'quantity' => 0]);
            $inv = Inventory::where('warehouse_id', $warehouseId)->where('product_id', $productId)->lockForUpdate()->first();
        }
        $old = (int) $inv->quantity;
        $new = max((int) $inv->defective_stock, $old + $delta);
        if ($new === $old) {
            return;
        }
        DB::table('inventories')->where('id', $inv->id)->update(['quantity' => $new, 'updated_at' => now()]);
        if ($variantId) {
            app(VariantStock::class)->add($warehouseId, $productId, $variantId, $new - $old);
        }
        InventoryMovement::create([
            'product_id' => $productId,
            'variant_id' => $variantId,
            'size' => $variantId ? ProductVariant::whereKey($variantId)->value('title') : null,
            'to_warehouse_id' => $warehouseId,
            'quantity' => abs($new - $old),
            'movement_type' => 'adjustment',
            'status' => 'completed',
            'reference_type' => 'StockCount',
            'reference_id' => $countId,
            'user_id' => Auth::id(),
            'reason' => 'count_error',
            'notes' => "{$notes} (Old: {$old}, New: {$new})",
        ]);
    }

    /**
     * Los productos y tallas a contar: los que el almacén tiene (o tuvo apartados), con todas sus tallas y «sin talla» si el
     * producto no tiene o si algo quedó sin talla. $all: también los que están en 0 (para la lista del dueño).
     *
     * @return list<array{0:int, 1:?int}>
     */
    private function linesFor(int $warehouseId, ?array $productIds, bool $all = false): array
    {
        $rows = $this->snapshot->current($warehouseId);
        $present = [];
        foreach ($rows as $r) {
            if ($all || $r['stock'] || $r['held_shelf'] || $r['absent']) {
                $present[$r['product_id']] ??= false;
                if ($r['variant_id'] === 0 && ($r['stock'] || $r['held_shelf'] || $r['absent'])) {
                    $present[$r['product_id']] = true; // algo sin talla
                }
            }
        }
        if ($productIds !== null) {
            $present = array_intersect_key($present + array_fill_keys($productIds, false), array_flip($productIds));
        }
        $out = [];
        foreach ($present as $productId => $noSize) {
            $sizes = ProductVariant::where('product_id', $productId)->orderBy('id')->pluck('id')->all();
            foreach ($sizes as $v) {
                $out[] = [(int) $productId, (int) $v];
            }
            if (!$sizes || $noSize) {
                $out[] = [(int) $productId, null];
            }
        }

        return $out;
    }

    /** Las líneas agrupadas por producto, con sus tallas (sin cantidades). */
    private function group($lines): array
    {
        $out = [];
        foreach ($lines as $l) {
            $p = (int) $l->product_id;
            $out[$p] ??= ['product_id' => $p, 'product' => $this->label($p, null), 'sizes' => []];
            $hasSizes = ProductVariant::where('product_id', $p)->exists();
            $out[$p]['sizes'][] = ['variant_id' => $l->variant_id ? (int) $l->variant_id : null,
                'size' => $l->variant_id ? (string) ProductVariant::whereKey($l->variant_id)->value('title') : ($hasSizes ? 'Sin talla' : null)];
        }
        usort($out, fn ($a, $b) => strcmp($a['product'], $b['product']));

        return array_values($out);
    }

    private function label(int $productId, ?int $variantId): string
    {
        $p = DB::table('products')->where('id', $productId)->first(['title', 'showable_name']);
        $name = trim(preg_replace('/\p{Cf}/u', '', (string) ($p ? ($p->title ?: $p->showable_name) : "producto {$productId}")));
        $size = $variantId ? ProductVariant::whereKey($variantId)->value('title') : null;

        return $name . ($size ? " (talla {$size})" : '');
    }

    private function worksNow(User $agency, Carbon $now): bool
    {
        if (Holidays::isHoliday($now)) {
            return false; // n8n-6: un feriado no se le recuerda nada a la agencia (no trabaja nadie)
        }
        $schedule = WorkingHours::weekSchedule($agency);
        if ($schedule === null) {
            return WorkingHours::inHours($now, CustodyCases::REMIND_HOURS[0], CustodyCases::REMIND_HOURS[1]);
        }
        $hours = $schedule[$now->dayOfWeekIso] ?? null;

        return $hours !== null && WorkingHours::inHours($now, $hours[0], $hours[1]);
    }

    private function notify(?int $agencyId, string $title, string $message): void
    {
        if (!$agencyId) {
            return;
        }
        try {
            User::find($agencyId)?->notify(new CustodyReminderNotification($title, $message));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** El próximo sábado (o hoy, si es sábado). */
    private static function nextWeekday(): Carbon
    {
        $d = now()->startOfDay();
        while ($d->dayOfWeekIso !== self::WEEKDAY) {
            $d->addDay();
        }

        return $d;
    }

    private static function near(?Carbon $at): string
    {
        if (!$at) {
            return '';
        }
        $at = $at->copy()->setTimezone(config('app.timezone'));
        $time = $at->format('g:i') . ($at->format('A') === 'AM' ? ' a. m.' : ' p. m.');

        return match (true) {
            $at->isToday() => "hoy {$time}",
            $at->isYesterday() => "ayer {$time}",
            $at->isTomorrow() => "mañana {$time}",
            default => $at->format('d/m') . " {$time}",
        };
    }

    private static function when(?Carbon $at): string
    {
        if (!$at) {
            return '';
        }
        $at = $at->copy()->setTimezone(config('app.timezone'));

        return $at->format('d/m g:i') . ($at->format('A') === 'AM' ? ' a. m.' : ' p. m.');
    }
}
