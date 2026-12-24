<?php

namespace App\Services\Inventory;

use App\Models\BadPiece;
use App\Models\DriverTrip;
use App\Models\DriverTripEvent;
use App\Models\DriverTripLine;
use App\Models\DriverTripStop;
use App\Models\InventoryPurchase;
use App\Models\InventoryTransfer;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Notifications\CustodyReminderNotification;
use App\Support\SchemaCheck;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * .298 El viaje del chofer entre ciudades (dueño, 23/12/2026: «que él tenga un manual en su rol que le explique paso a paso qué
 * debe hacer… como si fuera para un señor de 80 años»; «Sí, apruebo la ficha», guias/trabajo/FICHA-CHOFER.md; inventario › regla 120).
 *
 * El dueño arma el viaje con los traslados que ya pueden salir y el orden de la ruta. El chofer hace un paso a la vez:
 * llegó (arrive), contó lo que le dieron (take), se lo llevó (leave: ahí salen los traslados), lo entregó (hand) y, cuando la
 * agencia firmó su conteo, siguió (next). «Me equivoqué» (undo) devuelve el último paso si la otra parte no ha firmado.
 *
 * Las tres firmas y de quién es lo que falta:
 * - Al recoger, viaja lo que el chofer dice que le dieron; lo demás del plan se queda en el origen. A la agencia que entrega se
 *   le pregunta «¿Es así?» (answer): si dice que dio más, esa diferencia queda en revisión y la decide el dueño (pickup_short).
 *   Si no contesta en ANSWER_HOURS horas, vale lo del chofer; el viaje nunca espera por esa respuesta.
 * - Al entregar, la agencia que recibe cuenta y firma sin ver cuántas vienen. Si no da igual, cuentan juntos otra vez y vale la
 *   segunda (askRecount): lo que falte queda a nombre del chofer hasta que el dueño decida (Receipts::countTransfer).
 * El sistema nunca descuenta solo.
 *
 * Las piezas malas (24/12/2026, Inventory\BadPieces): en la última visita a cada agencia, entre entregar y recoger lo bueno, las revisa
 * una por una (bad_ask, bad_say, bad_done) y al final las deja donde dijo el dueño (bad_drop).
 *
 * Cada toque lleva una clave del teléfono (client_key): mandado dos veces, cuenta una. Sin internet, el teléfono los guarda y los
 * manda después, con la hora en que se tocaron. El dueño puede hacer cualquier paso por el chofer, con un motivo.
 * Sin viaje armado, los traslados siguen como siempre («Salió» y «Recibido»).
 */
class DriverTrips
{
    public const ROLE = 'Chofer';

    /** Con menos piezas, el viaje no se paga (dueño, 23/12/2026): avisa, pero deja seguir. */
    public const MIN_PIECES = 30;

    /** A quién llama el botón «Llamar»: {name, phone}. Opcional: sin él no sale el botón, y el manual dice «Llama al dueño» (su número lo tiene el chofer). */
    public const SETTING_CALL = 'driver.call';

    /** La agencia que entrega contesta «¿Es así?» en estas horas; después, vale lo que dijo el chofer. */
    public const ANSWER_HOURS = 24;

    /** Un toque que llega con más de estos minutos venía guardado sin internet: el chofer ya se fue de esa parada. */
    public const LATE_MINUTES = 5;

    public const ACTIONS = ['arrive', 'take', 'leave', 'hand', 'recounted', 'next', 'bad_ask', 'bad_say', 'bad_done', 'bad_agree', 'bad_keep', 'bad_leave', 'bad_drop', 'undo'];

    /** La parada de «Piezas malas» va después de todas las de la ruta. */
    public const BAD_POSITION = 1000;

    /** Lo que se anota y no es un paso: deshacer, y «cuenta otra vez» (se vendió una mientras contaba). */
    public const NOT_STEPS = ['undo', 'again'];

    public function __construct(private InventoryTransfers $transfers, private OrderStock $stock, private CustodyCases $custody, private BadPieces $bad)
    {
    }

    /** Si el código llega al servidor antes que su migración, todo lo demás sigue igual. */
    public static function ready(): bool
    {
        return SchemaCheck::hasTable('driver_trips') && SchemaCheck::hasColumn('custody_cases', 'driver_id');
    }

    // ── Lo que preguntan los traslados y la recepción ─────────────────────────────────────────────────────────────

    /** ¿Este traslado va en un viaje que todavía no termina? */
    public static function isOnOpenTrip(InventoryTransfer $transfer): bool
    {
        return $transfer->driver_trip_id && self::ready()
            && DriverTrip::whereKey($transfer->driver_trip_id)->whereIn('status', DriverTrip::OPEN)->exists();
    }

    /** El chofer que se llevó este traslado (null: salió como siempre). Vale aunque el viaje se cancele después. */
    public static function driverOf(InventoryTransfer $transfer): ?int
    {
        if (!$transfer->driver_trip_id || !self::ready()
            || !DriverTripLine::where('transfer_id', $transfer->id)->where('trip_id', $transfer->driver_trip_id)->whereNotNull('left_at')->exists()) {
            return null;
        }
        $id = DriverTrip::whereKey($transfer->driver_trip_id)->value('driver_id');

        return $id ? (int) $id : null;
    }

    /**
     * La agencia contó algo distinto de lo que trae el chofer: la primera vez se guarda y se le pide contar otra vez con él.
     * El mismo conteo repetido a los pocos segundos es un doble toque, no un segundo conteo.
     */
    public static function askRecount(InventoryTransfer $transfer, array $counted): bool
    {
        if (!self::isOnOpenTrip($transfer)) {
            return false;
        }

        return DB::transaction(function () use ($transfer, $counted) {
            $t = InventoryTransfer::with('lines')->lockForUpdate()->find($transfer->id);
            if (!$t || $t->status !== InventoryTransfer::IN_TRANSIT || !$t->count_required || $t->counted_at !== null) {
                return false;
            }
            $counted = array_filter(array_map('intval', $counted));
            $sent = [];
            foreach ($t->lines as $l) {
                $key = "{$l->product_id}|" . (int) $l->variant_id;
                $sent[$key] = ($sent[$key] ?? 0) + (int) $l->quantity;
            }
            ksort($counted);
            ksort($sent);
            if ($counted === $sent) {
                return false;
            }
            if ($t->first_count_at !== null) {
                $first = array_map('intval', (array) $t->first_count);
                ksort($first);

                return $first === $counted && $t->first_count_at->gt(now()->subSeconds(15));
            }
            $t->update(['first_count' => $counted, 'first_count_at' => now()]);

            return true;
        });
    }

    // ── El dueño: armar, ver y cancelar ───────────────────────────────────────────────────────────────────────────

    /** A quién llama el chofer. */
    public static function call(): array
    {
        $call = Setting::get(self::SETTING_CALL);

        return ['name' => (string) ($call['name'] ?? ''), 'phone' => (string) ($call['phone'] ?? '')];
    }

    /** Los choferes que pueden llevar un viaje. */
    public static function drivers(): Collection
    {
        return User::whereNull('deactivated_at')->whereHas('role', fn ($q) => $q->where('description', self::ROLE))->orderBy('names')->get();
    }

    /** El recorrido de cada ruta activa: ida por sus almacenes y vuelta (§61). */
    public static function paths(): array
    {
        $out = [];
        foreach (DB::table('replenishment_routes')->where('is_active', true)->orderBy('id')->get(['id', 'name']) as $r) {
            $stops = DB::table('replenishment_route_stops')->where('route_id', $r->id)->orderBy('position')->pluck('warehouse_id')->map(fn ($x) => (int) $x)->all();
            if (count($stops) > 1) {
                $out[(int) $r->id] = ['id' => (int) $r->id, 'name' => (string) $r->name, 'path' => array_merge($stops, array_reverse(array_slice($stops, 0, -1)))];
            }
        }

        return $out;
    }

    /**
     * Dónde se recoge y dónde se entrega en el recorrido: la primera visita al origen que tenga después una visita al destino.
     * null: esa ruta no pasa por los dos.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function legs(array $path, int $from, int $to): ?array
    {
        $pick = array_search($from, $path, true);
        if ($pick === false) {
            return null;
        }
        foreach ($path as $i => $w) {
            if ($i > $pick && $w === $to) {
                return [$pick, $i];
            }
        }

        return null;
    }

    /** Los traslados que no han salido, con la razón por la que no pueden ir en un viaje (null: pueden). */
    public function candidates(): array
    {
        $rows = InventoryTransfer::with(['lines.product:id,title,showable_name', 'lines.variant:id,title', 'fromWarehouse:id,name,is_active', 'toWarehouse:id,name,is_active', 'purchase:id,status,warehouse_id'])
            ->whereIn('status', InventoryTransfer::NOT_DISPATCHED)->orderBy('id')->limit(300)->get();
        $paths = self::paths();

        return $rows->reject(fn (InventoryTransfer $t) => self::isOnOpenTrip($t))->map(fn (InventoryTransfer $t) => [
            'id' => (int) $t->id,
            'from' => (string) $t->fromWarehouse?->name,
            'to' => (string) $t->toWarehouse?->name,
            'units' => $t->units(),
            'items' => $t->lines->map(fn ($l) => $this->name($l->product, (int) $l->product_id) . ($l->variant ? " {$l->variant->title}" : '') . " × {$l->quantity}")->values()->all(),
            'why_not' => $this->whyNot($t),
            'routes' => array_values(array_map(fn ($r) => $r['id'], array_filter($paths, fn ($r) => self::legs($r['path'], (int) $t->from_warehouse_id, (int) $t->to_warehouse_id) !== null))),
        ])->values()->all();
    }

    private function whyNot(InventoryTransfer $t): ?string
    {
        if (!in_array($t->status, InventoryTransfer::NOT_DISPATCHED, true)) {
            return 'Ya salió o se canceló.';
        }
        if (!$t->fromWarehouse?->is_active || !$t->toWarehouse?->is_active) {
            return 'Uno de los dos almacenes está apagado.';
        }
        if ($t->purchase && $t->purchase->status !== InventoryPurchase::RECEIVED) {
            return 'Espera una compra que no ha llegado.';
        }

        return $t->purchase && (int) $t->purchase->warehouse_id !== (int) $t->from_warehouse_id ? 'Su compra llegó a otro almacén.' : null;
    }

    /** Armar el viaje: los traslados quedan tomados por él hasta que termine o se cancele. No mueve nada. */
    public function create(int $driverId, string $date, int $routeId, array $transferIds, int $by): DriverTrip
    {
        $fail = fn (string $key, string $text) => throw ValidationException::withMessages([$key => $text]);
        if (!self::drivers()->contains('id', $driverId)) {
            $fail('driver_id', 'Esa cuenta no es de un chofer activo.');
        }
        $route = self::paths()[$routeId] ?? null;
        if (!$route) {
            $fail('route_id', 'Esa ruta no existe o está apagada.');
        }
        $trip = DB::transaction(function () use ($driverId, $date, $route, $transferIds, $by, $fail) {
            User::whereKey($driverId)->lockForUpdate()->first(); // dos toques a la vez no arman dos viajes
            if (DriverTrip::where('driver_id', $driverId)->whereDate('trip_date', $date)->whereIn('status', DriverTrip::OPEN)->exists()) {
                $fail('trip_date', 'Ese chofer ya tiene un viaje para ese día.');
            }
            $rows = InventoryTransfer::with(['lines', 'fromWarehouse', 'toWarehouse', 'purchase'])->whereIn('id', $transferIds)->orderBy('id')->lockForUpdate()->get();
            if ($rows->isEmpty()) {
                $fail('transfers', 'Elige al menos un traslado.');
            }
            $visits = [];
            foreach ($rows as $t) {
                $why = self::isOnOpenTrip($t) ? 'Ya va en otro viaje.' : $this->whyNot($t);
                $legs = self::legs($route['path'], (int) $t->from_warehouse_id, (int) $t->to_warehouse_id);
                if ($why || !$legs) {
                    $fail('transfers', "El traslado de {$t->fromWarehouse?->name} a {$t->toWarehouse?->name} no puede ir: " . ($why ?? 'la ruta no pasa por los dos.'));
                }
                $visits[$t->id] = $legs;
            }
            $trip = DriverTrip::create(['driver_id' => $driverId, 'route_id' => $route['id'], 'trip_date' => $date, 'status' => DriverTrip::PLANNED, 'created_by' => $by]);
            $positions = array_unique(array_merge(...array_values($visits)));
            // Las piezas malas: si en una agencia de la ruta hay, el viaje pasa por ella al volver (en la salida no se recogen)
            if (BadPieces::on()) {
                foreach (array_unique($route['path']) as $w) {
                    $this->bad->refresh($w);
                    $visited = array_filter($positions, fn ($i) => $i > 0 && $route['path'][$i] === $w);
                    if (!$visited && $this->bad->waitingAt($w)->isNotEmpty()) {
                        $positions[] = max(array_keys($route['path'], $w, true));
                    }
                }
            }
            sort($positions);
            $stops = [];
            foreach ($positions as $i) {
                $stops[$i] = $trip->stops()->create(['position' => $i, 'warehouse_id' => $route['path'][$i]]);
            }
            if (BadPieces::on()) { // lo último: dejarlas donde dijo el dueño o, si todavía no lo dijo, guardarlas
                $trip->stops()->create(['position' => self::BAD_POSITION, 'warehouse_id' => BadPieces::place()->id]);
            }
            foreach ($rows as $t) {
                foreach ($t->lines as $l) {
                    $trip->lines()->create(['transfer_id' => $t->id, 'transfer_line_id' => $l->id, 'product_id' => $l->product_id, 'variant_id' => $l->variant_id,
                        'pickup_stop_id' => $stops[$visits[$t->id][0]]->id, 'drop_stop_id' => $stops[$visits[$t->id][1]]->id, 'planned' => (int) $l->quantity]);
                }
                $t->update(['driver_trip_id' => $trip->id]);
            }

            return $trip;
        });
        self::tell([$trip->driver_id], 'Tienes un viaje', 'Es el ' . $trip->trip_date->format('d/m') . '. Abre la página ese día: te dice a dónde vas primero.', '/chofer');

        return $trip->fresh();
    }

    /** Cancelar: lo que no ha salido queda libre; lo que ya va en el carro se termina a mano en «En camino». */
    public function cancel(DriverTrip $trip, string $reason, int $by): int
    {
        return DB::transaction(function () use ($trip, $reason, $by) {
            $trip = DriverTrip::lockForUpdate()->findOrFail($trip->id);
            if (!in_array($trip->status, DriverTrip::OPEN, true)) {
                throw ValidationException::withMessages(['trip' => 'Ese viaje ya terminó o se canceló.']);
            }
            $trip->update(['status' => DriverTrip::CANCELLED, 'cancelled_at' => now(), 'cancelled_by' => $by, 'cancel_reason' => mb_substr($reason, 0, 500)]);
            InventoryTransfer::where('driver_trip_id', $trip->id)->whereIn('status', InventoryTransfer::NOT_DISPATCHED)->update(['driver_trip_id' => null]);
            $this->bad->release((int) $trip->id);

            return $this->bad->carried((int) $trip->id)->count() + (int) DB::table('inventory_transfer_lines as l')->join('inventory_transfers as t', 't.id', '=', 'l.transfer_id')
                ->where('t.driver_trip_id', $trip->id)->where('t.status', InventoryTransfer::IN_TRANSIT)->sum('l.quantity');
        });
    }

    // ── El chofer ─────────────────────────────────────────────────────────────────────────────────────────────────

    /** El viaje que le toca hoy: el que ya empezó, o el que está armado para hoy (o de antes, sin hacer). */
    public function currentFor(int $driverId): ?DriverTrip
    {
        return DriverTrip::where('driver_id', $driverId)->where('status', DriverTrip::ACTIVE)->orderBy('id')->first()
            ?? DriverTrip::where('driver_id', $driverId)->where('status', DriverTrip::PLANNED)->whereDate('trip_date', '<=', today())->orderBy('trip_date')->orderBy('id')->first()
            // recién terminado: su pantalla de «Terminaste» no desaparece de golpe
            ?? DriverTrip::where('driver_id', $driverId)->where('status', DriverTrip::DONE)->where('finished_at', '>=', now()->subHours(6))->orderByDesc('finished_at')->first();
    }

    public function nextDate(int $driverId): ?string
    {
        $date = DriverTrip::where('driver_id', $driverId)->where('status', DriverTrip::PLANNED)->whereDate('trip_date', '>', today())->min('trip_date');

        return $date ? substr((string) $date, 0, 10) : null;
    }

    /**
     * Un paso del viaje. Lo hace el chofer, o el dueño por él ($reason).
     *
     * @param array{stop_id?: ?int, item?: ?string, quantity?: ?int, key?: ?string, ago?: ?int, claimed?: bool, piece?: ?int, said?: ?string, photo?: ?string} $d
     */
    public function act(DriverTrip $trip, string $action, array $d, User $user, ?string $reason = null): DriverTrip
    {
        $after = [];
        try {
            $trip = DB::transaction(function () use ($trip, $action, $d, $user, $reason, &$after) {
                $trip = DriverTrip::lockForUpdate()->findOrFail($trip->id);
                $key = isset($d['key']) ? mb_substr((string) $d['key'], 0, 60) : null;
                if ($key && DriverTripEvent::where('client_key', $key)->where('trip_id', $trip->id)->exists()) {
                    return $trip; // el mismo toque otra vez
                }
                if ($trip->status === DriverTrip::CANCELLED) {
                    self::stop('Este viaje se canceló. Llama al dueño.');
                }
                $sign = ['user_id' => $user->id, 'on_behalf' => $reason !== null, 'reason' => $reason, 'client_key' => $key, 'at' => $this->momentOf($trip, (int) ($d['ago'] ?? 0))];
                if ($action === 'undo') {
                    $this->undo($trip, $sign);

                    return $trip->fresh();
                }
                $stop = $trip->stops()->find($d['stop_id'] ?? 0) ?? self::stop('Esa parada no es de este viaje.');
                if ($stop->done_at) {
                    return $trip; // ya estaba hecho (otro teléfono, o el dueño)
                }
                if ($this->currentStop($trip)?->id !== $stop->id) {
                    self::stop('Primero termina la parada en la que estás.');
                }
                if ($action !== 'arrive' && !$stop->arrived_at) {
                    self::stop('Primero toca «Ya llegué».');
                }
                $event = match ($action) {
                    'arrive' => $this->arrive($trip, $stop, $sign),
                    'take' => $this->take($trip, $stop, (string) ($d['item'] ?? ''), (int) ($d['quantity'] ?? 0), $sign),
                    'leave' => $this->leave($trip, $stop, $sign, $after),
                    'hand' => $this->hand($trip, $stop, (string) ($d['item'] ?? ''), $sign),
                    'recounted' => $this->recounted($stop),
                    'next' => $this->next($trip, $stop, (bool) ($d['claimed'] ?? false), $sign, $after),
                    'bad_ask' => $this->badAsk($trip, $stop, $sign),
                    'bad_say' => $this->badSay($trip, $stop, (int) ($d['piece'] ?? 0), (string) ($d['said'] ?? ''), $d['why'] ?? null, $sign, $after),
                    'bad_done' => $this->badDone($trip, $stop, (int) ($d['piece'] ?? 0), $d['photo'] ?? null, $sign, $after),
                    'bad_agree', 'bad_keep' => $this->badReply($trip, $stop, (int) ($d['piece'] ?? 0), $action === 'bad_keep', $sign, $after),
                    'bad_leave' => $this->badLeave($trip, $stop, $sign, $after),
                    'bad_drop' => $this->badDrop($trip, $stop, (int) ($d['quantity'] ?? 0), $d['photo'] ?? null, $sign, $after),
                };
                if ($event !== null) {
                    $trip->events()->create($event + ['stop_id' => $stop->id, 'action' => $action] + $sign);
                }
                $this->closeIfDone($trip, $after);

                return $trip->fresh();
            });
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Illuminate\Database\QueryException $e) {
            throw $e;
        } catch (\Exception $e) { // «Stock insuficiente…» y los demás avisos del inventario
            report($e);
            self::stop('El sistema no deja sacar esas piezas. Llama al dueño.');
        }
        foreach ($after as $notice) {
            $notice();
        }

        return $trip;
    }

    private function arrive(DriverTrip $trip, DriverTripStop $stop, array $sign): ?array
    {
        if ($stop->arrived_at) {
            return null;
        }
        $this->bad->claim($trip, $stop);
        $stop->update(['arrived_at' => $sign['at']]);
        if ($trip->status === DriverTrip::PLANNED) {
            $trip->update(['status' => DriverTrip::ACTIVE, 'started_at' => $sign['at']]);
        }

        return [];
    }

    /** «Sí, son 5» o «Son 3»: una sola pregunta por producto, aunque vaya a dos ciudades. Se reparte primero a la más cercana. */
    private function take(DriverTrip $trip, DriverTripStop $stop, string $item, int $qty, array $sign): ?array
    {
        if (!$this->delivered($trip, $stop)) {
            self::stop('Primero termina de entregar.');
        }
        $this->badFirst($trip, $stop, $sign);
        $lines = $this->pickups($trip, $stop)->filter(fn (DriverTripLine $l) => $l->item() === $item);
        if ($lines->isEmpty()) {
            self::stop('Ese producto no se recoge aquí.');
        }
        // guardado sin internet: ya se las llevó. Vale lo que contó (hasta lo del plan) y leave() avisa si el sistema tenía menos
        $max = $this->isLate($sign) ? (int) $lines->sum('planned') : $this->expected($stop, $lines);
        if ($qty < 0 || $qty > $max) {
            self::stop("Lleva solo {$max}. Devuelve lo que sobra.");
        }
        $positions = $trip->stops()->pluck('position', 'id');
        $left = $qty;
        foreach ($lines->sortBy(fn ($l) => [$positions[$l->drop_stop_id] ?? 0, $l->id]) as $line) {
            $n = min($left, (int) $line->planned);
            $line->update(['taken' => $n]);
            $left -= $n;
        }

        return ['item' => $item, 'quantity' => $qty, 'data' => ['planned' => (int) $lines->sum('planned'), 'expected' => $max]];
    }

    /**
     * «Sí, me las llevo»: salen los traslados con lo que el chofer contó. Lo que no le dieron se queda en el origen. Si mientras
     * contaba se vendió alguna, vuelve a preguntar por ese producto; si el toque venía guardado sin internet (ya se fue), sale lo
     * que el sistema tiene y se le avisa al dueño.
     */
    private function leave(DriverTrip $trip, DriverTripStop $stop, array $sign, array &$after): array
    {
        if (!$this->delivered($trip, $stop)) {
            self::stop('Primero termina de entregar.');
        }
        $this->badFirst($trip, $stop, $sign);
        $lines = $this->pickups($trip, $stop);
        $late = $this->isLate($sign);
        $cut = [];
        foreach ($lines->groupBy(fn (DriverTripLine $l) => $l->item()) as $item => $group) {
            $max = $this->expected($stop, $group);
            if ($max > 0 && $group->contains(fn ($l) => $l->taken === null)) {
                self::stop('Todavía falta contar algo.');
            }
            $over = (int) $group->sum('taken') - $max;
            if ($over > 0 && !$late) {
                DriverTripLine::whereIn('id', $group->pluck('id'))->update(['taken' => null]);
                $label = $this->custody->pieceLabel((int) $group->first()->product_id, $group->first()->variant_id ? (int) $group->first()->variant_id : null);
                // se guarda el «cuenta otra vez» (sin deshacerlo con un error) y el teléfono vuelve a esa pregunta
                return ['action' => 'again', 'data' => ['text' => "Espera. De {$label} ahora solo puedes llevar {$max}. Cuenta otra vez."]];
            }
            foreach ($group->sortByDesc('id') as $l) {
                $minus = min(max(0, $over), (int) $l->taken);
                $l->taken = (int) $l->taken - $minus;
                $over -= $minus;
                if ($minus > 0) {
                    $cut[$item] = ($cut[$item] ?? 0) + $minus;
                }
                $l->save();
            }
        }
        foreach ($lines->groupBy('transfer_id') as $transferId => $group) {
            $transfer = InventoryTransfer::findOrFail($transferId);
            $took = (int) $group->sum('taken');
            if ($took === 0) {
                $transfer->update(['driver_trip_id' => null]); // no le dieron nada: el traslado queda pendiente para otro día
                continue;
            }
            if ($took < (int) $group->sum('planned')) {
                $this->transfers->lower($transfer, $group->mapWithKeys(fn ($l) => [(int) $l->transfer_line_id => (int) $l->taken])->all(),
                    'El chofer recogió ' . $took . ' de ' . $group->sum('planned') . ': lo demás se quedó en el origen.');
            }
            $this->transfers->dispatch($transfer->fresh(), true);
            DriverTripLine::whereIn('id', $group->pluck('id'))->update(['left_at' => $sign['at']]);
        }
        $total = (int) $lines->sum('taken');
        $planned = (int) $lines->sum('planned');
        $agency = CustodyCases::agencyOf((int) $stop->warehouse_id);
        $stop->update(['done_at' => $sign['at'], 'asked_at' => $agency && $total > 0 ? now() : null]);
        if ($agency && $total > 0) {
            $after[] = fn () => self::tell([$agency], 'El chofer recogió en tu bodega', 'Dice cuántas piezas se llevó. Entra y contesta si es así.', '/orders');
        }
        $place = (string) $stop->warehouse?->name;
        if ($total < $planned) {
            $after[] = fn () => self::tellOwners('El chofer recogió menos', "En {$place} le dieron {$total} de {$planned} piezas. Las demás siguen ahí en el sistema: revisa si de verdad están.");
        }
        if ($cut) {
            $after[] = fn () => self::tellOwners('El chofer lleva piezas de más', "En {$place} recogió sin internet " . array_sum($cut) . ' pieza(s) que el sistema ya no tenía ahí. Revísalo con el chofer.');
        }

        return ['quantity' => $total, 'data' => array_filter(['planned' => $planned, 'cut' => $cut])];
    }

    /** «Ya se lo di»: baja ese producto. La agencia lo cuenta en «Por recibir». */
    private function hand(DriverTrip $trip, DriverTripStop $stop, string $item, array $sign): ?array
    {
        $lines = $this->drops($trip, $stop)->filter(fn (DriverTripLine $l) => $l->item() === $item);
        if ($lines->isEmpty()) {
            self::stop('Ese producto no se baja aquí.');
        }
        $new = $lines->whereNull('handed_at');
        if ($new->isEmpty()) {
            return null;
        }
        DriverTripLine::whereIn('id', $new->pluck('id'))->update(['handed_at' => $sign['at']]);

        return ['item' => $item, 'quantity' => (int) $new->sum('taken')];
    }

    private function recounted(DriverTripStop $stop): ?array
    {
        if ($stop->recounted_at) {
            return null;
        }
        $stop->update(['recounted_at' => now()]);

        return [];
    }

    /**
     * «Seguir», cuando la agencia ya firmó. $claimed: sigue sin que el sistema vea la firma (el teléfono no tenía internet y la
     * agencia le dijo que ya firmó, o el dueño lo deja seguir): queda anotado y el dueño se entera si de verdad falta.
     */
    private function next(DriverTrip $trip, DriverTripStop $stop, bool $claimed, array $sign, array &$after): ?array
    {
        $drops = $this->drops($trip, $stop);
        if ($drops->isEmpty() || $stop->acked_at) {
            return null;
        }
        if ($drops->contains(fn ($l) => $l->handed_at === null)) {
            self::stop('Todavía falta bajar algo.');
        }
        $signed = !$this->waitsFor($stop, $drops);
        if (!$signed && !$claimed) {
            self::stop('La agencia todavía no ha firmado. Quédate ahí.');
        }
        $stop->update(['acked_at' => $sign['at']] + ($signed ? [] : ['claimed_at' => $sign['at']]) + ($this->pickups($trip, $stop)->isEmpty() && $this->bad->pending($trip, $stop)->isEmpty() ? ['done_at' => $sign['at']] : []));
        if (!$signed) {
            $place = (string) $stop->warehouse?->name;
            $after[] = fn () => self::tellOwners('El chofer siguió sin la firma', "En {$place} dejó " . (int) $drops->sum('taken') . ' piezas y la agencia todavía no ha firmado su conteo. Pídeselo hoy.');
        }

        return $signed ? [] : ['data' => ['without_signature' => true]];
    }

    // ── Las piezas malas ──────────────────────────────────────────────────────────────────────────────────────────

    /** Antes de recoger lo bueno, las malas. Si el toque venía guardado sin internet (ya se fue), las que no revisó quedan para otro viaje. */
    private function badFirst(DriverTrip $trip, DriverTripStop $stop, array $sign): void
    {
        if ($this->bad->pending($trip, $stop)->isEmpty()) {
            return;
        }
        if (!$this->isLate($sign)) {
            self::stop('Primero revisa las piezas malas.');
        }
        $this->bad->release((int) $trip->id, (int) $stop->id);
    }

    /** «Ya las tengo»: la agencia le dio las malas para que las mire. */
    private function badAsk(DriverTrip $trip, DriverTripStop $stop, array $sign): ?array
    {
        if (!$this->delivered($trip, $stop)) {
            self::stop('Primero termina de entregar.');
        }
        if ($stop->bad_asked_at || ($n = $this->bad->pending($trip, $stop)->count()) === 0) {
            return null;
        }
        $stop->update(['bad_asked_at' => $sign['at']]);

        return ['quantity' => $n];
    }

    /** La pieza que toca. null: el dueño ya la decidió, o ya la vio: el teléfono sigue con la próxima. */
    private function badPiece(DriverTrip $trip, DriverTripStop $stop, int $id): ?BadPiece
    {
        if (!$this->delivered($trip, $stop)) {
            self::stop('Primero termina de entregar.');
        }
        $piece = BadPiece::lockForUpdate()->find($id);
        if (!$piece || (int) $piece->warehouse_id !== (int) $stop->warehouse_id || !$this->bad->isStop($trip, $stop)) {
            self::stop('Esa pieza no es de aquí.');
        }

        return $piece->state === BadPiece::WAITING && (int) $piece->stop_id === (int) $stop->id && $piece->handled_at === null ? $piece : null;
    }

    private function badSay(DriverTrip $trip, DriverTripStop $stop, int $id, string $said, ?string $why, array $sign, array &$after): ?array
    {
        if (!in_array($said, ['bad', 'good', 'missing'], true)) {
            self::stop('Di si está mala o está buena.');
        }
        if (!($piece = $this->badPiece($trip, $stop, $id))) {
            return null;
        }
        $why = trim((string) $why) ?: null;
        if ($said === 'good' && !$why && !$sign['on_behalf']) {
            self::stop('Di por qué está buena.');
        }
        if ($this->bad->say($piece, $said, $why, $sign['at'], (int) $sign['user_id'])) {
            $after[] = fn () => $this->tellDisagreement($piece);
        } elseif ($said === 'missing' && $piece->isBag()) {
            $this->badFinish($trip, $stop, $sign);
        } elseif ($said === 'missing') {
            $after[] = fn () => $this->tellAgency($piece);
        }

        return ['item' => "bad:{$id}", 'quantity' => 1, 'data' => ['said' => $said]];
    }

    /** «Ya está» (en la bolsa de las malas) o «Ya la devolví» (con su foto). */
    private function badDone(DriverTrip $trip, DriverTripStop $stop, int $id, ?string $photo, array $sign, array &$after): ?array
    {
        if (!($piece = $this->badPiece($trip, $stop, $id))) {
            if (BadPiece::whereKey($id)->where('state', BadPiece::CLOSED)->exists()) { // la decidió el dueño mientras él la miraba
                $after[] = fn () => self::tellOwners('El chofer revisó una pieza que ya decidiste', 'Pregúntale si se la llevó o la dejó en la agencia.');
            }

            return null;
        }
        if ($piece->isBag()) { // «Ya la tengo»: no hay nada que revisar
            $piece->update(['driver_said' => 'bad']);
        }
        if (!in_array($piece->driver_said, ['bad', 'good'], true)) {
            self::stop('Primero di si está mala o está buena.');
        }
        if ($piece->driver_said === 'bad') {
            $this->bad->carry($piece, $sign['at'], (int) $sign['user_id']);
        } else {
            if (!$photo && !$sign['on_behalf']) {
                self::stop('Tómale una foto antes de devolverla.');
            }
            $this->bad->giveBack($piece, $this->bad->storePhoto($photo, (string) $trip->id), $sign['at'], (int) $sign['user_id']);
            if ($piece->state === BadPiece::ASKING) {
                $after[] = fn () => $this->tellAgency($piece);
            }
        }
        $this->badFinish($trip, $stop, $sign);

        return ['item' => "bad:{$id}", 'quantity' => 1, 'data' => ['said' => $piece->driver_said]];
    }

    /** La agencia dijo que está mala: «Tienen razón» (se la lleva) o «Sigue estando buena» (lo decide el dueño). */
    private function badReply(DriverTrip $trip, DriverTripStop $stop, int $id, bool $keep, array $sign, array &$after): ?array
    {
        $piece = BadPiece::lockForUpdate()->find($id);
        if (!$piece || (int) $piece->stop_id !== (int) $stop->id) {
            self::stop('Esa pieza no es de aquí.');
        }
        if (!$this->bad->reply($piece, $keep, (int) $sign['user_id'])) {
            return null;
        }
        if ($keep) {
            $after[] = fn () => $this->tellDisagreement($piece);
        }

        return ['item' => "bad:{$id}", 'quantity' => 1];
    }

    /** «Seguir», después de hablar con la agencia. */
    private function badLeave(DriverTrip $trip, DriverTripStop $stop, array $sign, array &$after): ?array
    {
        $pending = $this->bad->pending($trip, $stop);
        // la bolsa aparte se pide después de hablar
        if ($pending->contains(fn (BadPiece $b) => $b->state === BadPiece::WAITING && !$b->isBag())) {
            self::stop('Primero revisa las piezas malas.');
        }
        $pending = $pending->whereNotNull('asked_at')->values();
        if ($pending->isEmpty()) {
            return null;
        }
        $no = $pending->filter(fn (BadPiece $b) => $b->state === BadPiece::ASKING && $b->agency_answer === 'no');
        $this->bad->leave($pending, $sign['at'], (int) $sign['user_id']);
        foreach ($no as $piece) {
            $after[] = fn () => $this->tellDisagreement($piece);
        }
        $this->badFinish($trip, $stop, $sign);

        return ['quantity' => $pending->count(), 'data' => ['pieces' => $pending->pluck('id')->all()]];
    }

    /** Si era lo último que hacía aquí, la parada queda terminada. */
    private function badFinish(DriverTrip $trip, DriverTripStop $stop, array $sign): void
    {
        if ($this->bad->pending($trip, $stop)->isEmpty() && $this->pickups($trip, $stop)->isEmpty()) {
            $stop->update(['done_at' => $sign['at']]);
        }
    }

    /** «Ya las dejé», en el sitio de las piezas malas. $qty: cuántas dejó (si le falta una, lo decide el dueño). */
    private function badDrop(DriverTrip $trip, DriverTripStop $stop, int $qty, ?string $photo, array $sign, array &$after): ?array
    {
        $n = $this->bad->carried((int) $trip->id)->count();
        if (!BadPieces::isPlace((int) $stop->warehouse_id) || $n === 0) {
            self::stop('Aquí no se dejan piezas malas.');
        }
        if ($qty < 0 || $qty > $n) {
            self::stop("Llevas {$n}. Cuenta otra vez.");
        }
        if (!$photo && !$sign['on_behalf']) {
            self::stop('Tómales una foto antes de irte.');
        }
        $path = $this->bad->storePhoto($photo, (string) $trip->id);
        $this->bad->drop($trip, $sign['at']);
        $stop->update(['done_at' => $sign['at'], 'bad_left' => $qty, 'bad_photo' => $path]);
        $kept = !BadPieces::hasAddress(); // todavía no hay dónde dejarlas: las guarda él
        $after[] = fn () => self::tellOwners($qty < $n ? 'Faltan piezas malas' : ($kept ? 'El chofer guardó ' : ($n === 1 ? 'Llegó ' : 'Llegaron ')) . ($n === 1 ? '1 pieza mala' : "{$n} piezas malas"),
            $qty < $n ? "El chofer recogió {$n} y " . ($kept ? 'tiene' : 'dejó') . " {$qty}. Mira cuál falta en «Piezas en la calle»."
                : ($kept ? 'Las tiene con él hasta que digas dónde se dejan. No hay apuro.' : 'Cuando quieras, mira las fotos y bótalas en «Piezas en la calle». No hay apuro.'), '/piezas-en-la-calle');

        return ['quantity' => $qty, 'data' => ['carried' => $n]];
    }

    /** «Me equivoqué»: deshace el último paso, si la otra parte no ha firmado y no ha llegado a la parada siguiente. */
    private function undo(DriverTrip $trip, array $sign): void
    {
        $last = $trip->events()->whereNull('undone_at')->whereNotIn('action', self::NOT_STEPS)->reorder('id', 'desc')->first() ?? self::stop('No hay nada que deshacer.');
        $stop = $trip->stops()->find($last->stop_id);
        $signed = 'La agencia ya contestó. Llama al dueño.';
        switch ($last->action) {
            case 'arrive':
                $this->bad->release((int) $trip->id, (int) $stop->id);
                $stop->update(['arrived_at' => null]);
                if ($trip->events()->whereNull('undone_at')->whereNotIn('action', self::NOT_STEPS)->count() === 1) {
                    $trip->update(['status' => DriverTrip::PLANNED, 'started_at' => null]);
                }
                break;
            case 'take':
                DriverTripLine::where('trip_id', $trip->id)->where('pickup_stop_id', $stop->id)->whereNull('left_at')->get()
                    ->filter(fn ($l) => $l->item() === $last->item)->each(fn ($l) => $l->update(['taken' => null]));
                break;
            case 'leave':
                if ($stop->answer) {
                    self::stop($signed);
                }
                $this->undoLeave($trip, $stop);
                break;
            case 'hand':
                $lines = $this->drops($trip, $stop)->filter(fn ($l) => $l->item() === $last->item);
                if ($lines->contains(fn ($l) => $l->transfer->status !== InventoryTransfer::IN_TRANSIT || $l->transfer->first_count_at !== null)) {
                    self::stop($signed);
                }
                DriverTripLine::whereIn('id', $lines->pluck('id'))->update(['handed_at' => null]);
                break;
            case 'recounted':
                $stop->update(['recounted_at' => null]);
                break;
            case 'next':
                $stop->update(['acked_at' => null, 'done_at' => null, 'claimed_at' => null]);
                break;
            case 'bad_ask':
                $stop->update(['bad_asked_at' => null]);
                break;
            case 'bad_leave':
                BadPiece::whereIn('id', $last->data['pieces'] ?? [])->where('stop_id', $stop->id)->update(['left_at' => null]);
                $stop->update(['done_at' => null]);
                break;
            case 'bad_say':
            case 'bad_done':
            case 'bad_agree':
            case 'bad_keep':
                $piece = BadPiece::lockForUpdate()->find((int) substr((string) $last->item, 4));
                if (!$piece || !$this->bad->undo($piece, $last->action, (int) $sign['user_id'])) {
                    self::stop('Esa pieza ya se decidió. Llama al dueño.');
                }
                $stop->update(['done_at' => null]);
                break;
            case 'bad_drop':
                if (!$this->canUndrop($trip)) {
                    self::stop('Esas piezas ya se decidieron. Llama al dueño.');
                }
                BadPiece::where('trip_id', $trip->id)->where('state', BadPiece::DELIVERED)->update(['state' => BadPiece::CARRIED, 'delivered_at' => null]);
                $stop->update(['done_at' => null, 'bad_left' => null, 'bad_photo' => null]);
                break;
        }
        if ($trip->status === DriverTrip::DONE) {
            $trip->update(['status' => DriverTrip::ACTIVE, 'finished_at' => null]);
        }
        $last->update(['undone_at' => now()]);
        $trip->events()->create(['stop_id' => $stop?->id, 'action' => 'undo', 'data' => ['of' => $last->action]] + $sign);
    }

    /** Las que dejó siguen todas ahí: el dueño no ha decidido ninguna. */
    private function canUndrop(DriverTrip $trip): bool
    {
        return !BadPiece::where('trip_id', $trip->id)->whereNotNull('delivered_at')->where('state', '!=', BadPiece::DELIVERED)->exists();
    }

    private function undoLeave(DriverTrip $trip, DriverTripStop $stop): void
    {
        foreach (DriverTripLine::where('trip_id', $trip->id)->where('pickup_stop_id', $stop->id)->get()->groupBy('transfer_id') as $transferId => $group) {
            $transfer = InventoryTransfer::find($transferId);
            if (!$transfer || $transfer->status === InventoryTransfer::CANCELLED) {
                continue;
            }
            if ($transfer->status === InventoryTransfer::IN_TRANSIT) {
                $this->transfers->bringBack($transfer, $group->map(fn ($l) => ['product_id' => (int) $l->product_id, 'variant_id' => $l->variant_id ? (int) $l->variant_id : null,
                    'quantity' => (int) $l->planned])->values()->all(), 'El chofer tocó «Me equivoqué».');
            } elseif (!in_array($transfer->status, InventoryTransfer::NOT_DISPATCHED, true) || self::isOnOpenTrip($transfer)) {
                continue; // ya se recibió, o va en otro viaje
            }
            $transfer->fresh()->update(['driver_trip_id' => $trip->id]);
            $ids = $transfer->fresh('lines')->lines->mapWithKeys(fn ($l) => ["{$l->product_id}|" . (int) $l->variant_id => (int) $l->id]);
            foreach ($group as $l) {
                $l->update(['left_at' => null, 'taken' => null, 'transfer_line_id' => $ids[$l->item()] ?? $l->transfer_line_id]);
            }
        }
        $stop->update(['done_at' => null, 'asked_at' => null]);
    }

    // ── La agencia que entrega ────────────────────────────────────────────────────────────────────────────────────

    /** «El chofer dice que se llevó…»: lo que esa agencia todavía no contestó. Sin a dónde va. */
    public function questionsFor(int $agencyId): array
    {
        if (!self::ready()) {
            return [];
        }

        return DriverTripStop::whereNotNull('asked_at')->whereNull('answer')->where('asked_at', '>', now()->subHours(self::ANSWER_HOURS))
            ->whereIn('warehouse_id', DB::table('warehouses')->where('user_id', $agencyId)->select('id'))->orderBy('asked_at')->get()
            ->map(fn (DriverTripStop $s) => [
                'id' => (int) $s->id,
                'when' => $this->custody->near($s->asked_at),
                'items' => $this->itemsOf($this->leftFrom($s), fn (Collection $g) => ['quantity' => (int) $g->sum('taken')], true),
            ])->values()->all();
    }

    /**
     * La agencia contesta. $said: «producto|talla» => las que dice que entregó (null: es así). Si dice más que el chofer, la
     * diferencia sale de la venta en su bodega y la decide el dueño, con lo que dijo cada uno.
     */
    public function answer(DriverTripStop $stop, int $by, ?array $said): string
    {
        $diff = [];
        DB::transaction(function () use ($stop, $by, $said, &$diff) {
            $stop = DriverTripStop::lockForUpdate()->findOrFail($stop->id);
            if (!$stop->asked_at || $stop->answer) {
                throw ValidationException::withMessages(['answer' => 'Esa pregunta ya está contestada.']);
            }
            $groups = $this->leftFrom($stop)->groupBy(fn ($l) => $l->item());
            $counts = [];
            foreach ($groups as $item => $lines) {
                $taken = (int) $lines->sum('taken');
                $counts[$item] = $said === null ? $taken : max(0, (int) ($said[$item] ?? $taken));
                if ($counts[$item] !== $taken) {
                    $diff[$item] = $counts[$item] - $taken;
                }
            }
            $stop->update(['answer' => $diff ? 'no' : 'yes', 'answered_at' => now(), 'answered_by' => $by, 'answer_counts' => $counts]);
            $trip = $stop->trip;
            foreach ($diff as $item => $n) {
                $line = $groups[$item]->first();
                $variantId = $line->variant_id ? (int) $line->variant_id : null;
                $n = min($n, $this->sellable((int) $stop->warehouse_id, (int) $line->product_id, $variantId));
                if ($n <= 0) {
                    continue; // dice menos que el chofer (él firmó más: responde por eso), o el sistema ya no las tiene ahí
                }
                $taken = (int) $groups[$item]->sum('taken');
                $why = "Traslado #{$line->transfer_id}: la agencia dice que dio {$counts[$item]} y el chofer dice que le dieron {$taken}";
                $this->stock->intoReview((int) $stop->warehouse_id, (int) $line->product_id, $variantId, $n, $why);
                $this->custody->openReceipt('pickup_short', (int) $stop->warehouse_id, null, (int) $line->product_id, $variantId, $n, $why, $stop->done_at,
                    transferId: (int) $line->transfer_id, driverId: (int) $trip->driver_id);
            }
        });
        if (!$diff) {
            return 'Gracias. Quedó anotado.';
        }
        self::tellOwners('El chofer y la agencia no dicen lo mismo', "Al recoger en {$stop->warehouse?->name}: " . implode(', ', array_map(function ($item, $n) {
            [$p, $v] = array_map('intval', explode('|', $item));

            return $this->custody->pieceLabel($p, $v ?: null) . ($n > 0 ? ": la agencia dice {$n} más" : ': la agencia dice ' . abs($n) . ' menos');
        }, array_keys($diff), $diff)) . '. Decídelo en «Piezas en la calle».', '/piezas-en-la-calle');

        return 'Gracias. El dueño lo va a revisar.';
    }

    /** «El chofer dice que está buena…» y «El chofer dice que no le diste…»: lo que esa agencia no ha contestado, cada pieza sola. */
    public function badQuestionsFor(int $agencyId): array
    {
        return $this->bad->questionsFor($agencyId)->map(function (BadPiece $b) {
            $p = $this->bad->present($b);

            return ['id' => $p['id'], 'product' => $p['product'], 'size' => $p['size'], 'image' => $p['image'], 'said' => $p['said'], 'why' => $p['why'],
                'agency_photo' => $p['agency_photo'], 'driver_photo' => $p['driver_photo'], 'when' => $this->custody->near($b->asked_at)];
        })->values()->all();
    }

    /** La agencia contesta por una pieza mala. */
    public function answerBad(BadPiece $piece, bool $ok, ?string $why, int $by): string
    {
        [$piece, $result] = DB::transaction(function () use ($piece, $ok, $why, $by) {
            if ($piece->trip_id) {
                DriverTrip::lockForUpdate()->find($piece->trip_id); // el mismo orden que un toque del chofer
            }
            $piece = BadPiece::lockForUpdate()->findOrFail($piece->id);

            return [$piece, $this->bad->answer($piece, $ok, $why, $by)];
        });
        if ($result === 'owner') {
            $this->tellDisagreement($piece);
        }

        return match ($result) {
            'sold' => 'Listo: vuelve a la venta. Ponla con las buenas.',
            'back' => $piece->trip_id ? 'Listo: dásela al chofer.' : 'Listo: se la das al chofer en el próximo viaje.',
            'no' => 'Listo: el chofer lo ve en su teléfono.',
            default => 'Gracias. Quedó anotado: lo van a revisar.',
        };
    }

    private function badLabel(BadPiece $piece): string
    {
        return $this->custody->pieceLabel((int) $piece->product_id, $piece->variant_id ? (int) $piece->variant_id : null);
    }

    private function tellAgency(BadPiece $piece): void
    {
        $user = (int) DB::table('warehouses')->where('id', $piece->warehouse_id)->value('user_id');
        self::tell($user ? [$user] : [], $piece->driver_said === 'missing' ? 'El chofer busca una pieza' : 'El chofer dice que una pieza está buena', $this->badLabel($piece) . '. Contesta en tu pantalla.', '/orders');
    }

    /** Lo único que le llega al dueño: no se pusieron de acuerdo. Con lo que dijo cada uno. */
    private function tellDisagreement(BadPiece $piece): void
    {
        $place = (string) DB::table('warehouses')->where('id', $piece->warehouse_id)->value('name');
        $agency = $piece->agency_why ? " La agencia: «{$piece->agency_why}»." : '';
        self::tellOwners('El chofer y la agencia no están de acuerdo', "{$place}, {$this->badLabel($piece)}. El chofer: " . ($piece->driver_said === 'missing' ? 'no se la dieron.' : 'está buena' . ($piece->driver_why ? " («{$piece->driver_why}»)" : '') . '.')
            . "{$agency} Decídelo en «Piezas en la calle».", '/piezas-en-la-calle');
    }

    // ── Lo que se manda a la pantalla ─────────────────────────────────────────────────────────────────────────────

    /**
     * El viaje, como lo lee el teléfono del chofer: sus paradas y cada producto con lo que falta por hacer. El teléfono decide con
     * esto qué pantalla toca (también sin internet; las mismas reglas de act(), en src/components/driver/trip.ts). Sin precios,
     * clientes ni proveedores.
     */
    public function present(DriverTrip $trip): array
    {
        $trip->load(['stops.warehouse.city', 'lines.transfer.lines']);
        $last = $trip->events()->whereNull('undone_at')->reorder('id', 'desc')->first();

        return [
            'id' => (int) $trip->id,
            'status' => $trip->status,
            'date' => $trip->trip_date->toDateString(),
            // «Espera. Ahora solo puedes llevar 3»: lo dice hasta que vuelva a contar
            'notice' => $last?->action === 'again' ? ($last->data['text'] ?? null) : null,
            'can_undo' => $this->canUndo($trip),
            'items' => $this->itemsOf($trip->lines, fn () => []),
            'lines' => $trip->lines->map(fn (DriverTripLine $l) => [
                'item' => $l->item(), 'pickup' => (int) $l->pickup_stop_id, 'drop' => (int) $l->drop_stop_id, 'planned' => (int) $l->planned, 'taken' => $l->taken,
                'left' => $l->left_at !== null, 'handed' => $l->handed_at !== null, 'gone' => $this->gone($trip, $l),
            ])->values()->all(),
            'stops' => $trip->stops->map(fn (DriverTripStop $s) => $this->presentStop($trip, $s))->values()->all(),
            // las piezas malas de todo el viaje, cada una con su parada (las de una parada a la que no ha llegado pueden cambiar)
            'bad' => $trip->stops->flatMap(fn (DriverTripStop $s) => $this->bad->atStop($trip, $s)->map(fn (BadPiece $b) => ['stop' => (int) $s->id] + $this->bad->present($b)))->values()->all(),
        ];
    }

    private function presentStop(DriverTrip $trip, DriverTripStop $stop): array
    {
        $w = $stop->warehouse;
        $drops = $this->drops($trip, $stop);
        $isPlace = BadPieces::isPlace((int) $stop->warehouse_id);

        return [
            'id' => (int) $stop->id,
            'bad_place' => $isPlace, // la última: donde se dejan las piezas malas
            'bad_asked' => $stop->bad_asked_at !== null,
            'city' => (string) ($w?->city?->name ?? ''),
            'place' => trim((string) preg_replace('/^\s*Bodega\s+Agencia:\s*/iu', '', (string) $w?->name)),
            'address' => $w?->location ?: null,
            'maps' => $w ? self::maps($w) : null,
            'agency' => CustodyCases::agencyOf((int) $stop->warehouse_id) !== null,
            'arrived' => $stop->arrived_at !== null,
            'done' => $stop->done_at !== null,
            'acked' => $stop->acked_at !== null,
            'recounted' => $stop->recounted_at !== null,
            // waiting: falta que la agencia cuente; recount: contó y no dio igual; signed: ya firmó (o no hay quien firme)
            'wait' => match (true) {
                $drops->isEmpty() || !$this->waitsFor($stop, $drops) => 'signed',
                $drops->contains(fn ($l) => $l->transfer->status === InventoryTransfer::IN_TRANSIT && $l->transfer->first_count_at !== null) => 'recount',
                default => 'waiting',
            },
            // cuántas puede llevar de cada producto (lo del plan, o las que de verdad quedan ahí)
            'expect' => (object) ($stop->done_at ? [] : $this->pickups($trip, $stop)->groupBy(fn ($l) => $l->item())->map(fn ($g) => $this->expected($stop, $g))->all()),
            'counted' => (object) $this->countsAt($drops),
        ];
    }

    /** Ya no va en este viaje: no le dieron nada de ese traslado, o el dueño lo canceló. */
    private function gone(DriverTrip $trip, DriverTripLine $l): bool
    {
        return !$l->transfer || $l->transfer->status === InventoryTransfer::CANCELLED || ($l->left_at === null && ((int) $l->transfer->driver_trip_id !== (int) $trip->id
            || !in_array($l->transfer->status, InventoryTransfer::NOT_DISPATCHED, true)));
    }

    /** Para el dueño: además, lo que dijo cada uno y qué le toca revisar. */
    public function presentForOwner(DriverTrip $trip): array
    {
        $base = $this->present($trip);
        $names = User::whereIn('id', $trip->events()->pluck('user_id')->push($trip->driver_id)->filter()->unique()->all())->pluck('names', 'id');
        foreach ($trip->stops as $i => $stop) {
            $all = $trip->lines->where('pickup_stop_id', $stop->id);
            $base['stops'][$i] += [
                'warehouse' => (string) $stop->warehouse?->name,
                'arrived_at' => $stop->arrived_at ? $this->custody->near($stop->arrived_at) : null,
                'done_at' => $stop->done_at ? $this->custody->near($stop->done_at) : null,
                'without_signature' => $stop->claimed_at !== null && $this->waitsFor($stop, $this->drops($trip, $stop)),
                'pickup' => $this->itemsOf($all, fn (Collection $g) => ['planned' => (int) $g->sum('planned'),
                    'taken' => $g->contains(fn ($l) => $l->taken === null) ? null : (int) $g->sum('taken'),
                    'agency_said' => $stop->answer_counts[$g->first()->item()] ?? null]),
                'drop' => $this->itemsOf($this->drops($trip, $stop), fn (Collection $g) => ['quantity' => (int) $g->sum('taken'),
                    'handed' => !$g->contains(fn ($l) => $l->handed_at === null), 'counted' => ((array) $base['stops'][$i]['counted'])[$g->first()->item()] ?? null]),
                'answer' => match (true) {
                    !$stop->asked_at => null,
                    $stop->answer !== null => $stop->answer,
                    default => $stop->asked_at->gt(now()->subHours(self::ANSWER_HOURS)) ? 'waiting' : 'none',
                },
            ];
        }

        return $base + [
            'driver_id' => (int) $trip->driver_id,
            'driver' => (string) ($names[$trip->driver_id] ?? ''),
            'planned_units' => (int) $trip->lines->sum('planned'),
            'cancel_reason' => $trip->cancel_reason,
            'finished_at' => $trip->finished_at ? $this->custody->near($trip->finished_at) : null,
            'to_decide' => (int) \App\Models\CustodyCase::whereIn('transfer_id', $trip->lines->pluck('transfer_id')->unique()->all() ?: [0])
                ->whereNotNull('driver_id')->whereIn('status', CustodyCases::OPEN)->get()->sum(fn ($c) => $c->remaining()),
            'on_behalf' => $trip->events->where('on_behalf', true)->whereNull('undone_at')->map(fn ($e) => ['action' => $e->action, 'reason' => (string) $e->reason,
                'by' => (string) ($names[$e->user_id] ?? ''), 'when' => $this->custody->near($e->at ?? $e->created_at)])->values()->all(),
        ];
    }

    // ── Piezas sueltas ────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * La parada en la que está: la primera sin terminar que todavía tiene algo que hacer. Las que se quedaron sin nada (no le
     * dieron las cajas, o el dueño canceló ese traslado) se saltan solas.
     */
    private function currentStop(DriverTrip $trip): ?DriverTripStop
    {
        foreach ($trip->stops()->whereNull('done_at')->get() as $stop) {
            if ($this->drops($trip, $stop)->isNotEmpty() || $this->pickups($trip, $stop)->isNotEmpty() || $this->bad->pending($trip, $stop)->isNotEmpty()
                || (BadPieces::isPlace((int) $stop->warehouse_id) && $this->bad->carried((int) $trip->id)->isNotEmpty())) {
                return $stop;
            }
        }

        return null;
    }

    private function closeIfDone(DriverTrip $trip, array &$after): void
    {
        if ($this->currentStop($trip->fresh()) !== null || $trip->status === DriverTrip::DONE) {
            return;
        }
        $trip->update(['status' => DriverTrip::DONE, 'finished_at' => now()]);
        $after[] = fn () => self::tellOwners('El chofer terminó el viaje', 'Míralo en «En camino»: lo que recogió, lo que entregó y si algo no dio igual.');
    }

    /** Lo que se recoge en esta parada y todavía no ha salido. */
    private function pickups(DriverTrip $trip, DriverTripStop $stop): Collection
    {
        return DriverTripLine::with('transfer')->where('trip_id', $trip->id)->where('pickup_stop_id', $stop->id)->whereNull('left_at')->orderBy('id')->get()
            ->filter(fn ($l) => $l->transfer && (int) $l->transfer->driver_trip_id === (int) $trip->id && in_array($l->transfer->status, InventoryTransfer::NOT_DISPATCHED, true))->values();
    }

    /** Lo que se baja en esta parada (ya va en el carro, o ya se bajó). */
    private function drops(DriverTrip $trip, DriverTripStop $stop): Collection
    {
        return DriverTripLine::with('transfer.lines')->where('trip_id', $trip->id)->where('drop_stop_id', $stop->id)->whereNotNull('left_at')->where('taken', '>', 0)->orderBy('id')->get()
            ->filter(fn ($l) => $l->transfer && $l->transfer->status !== InventoryTransfer::CANCELLED)->values();
    }

    /** Lo que de verdad salió de esta parada. */
    private function leftFrom(DriverTripStop $stop): Collection
    {
        return DriverTripLine::where('pickup_stop_id', $stop->id)->whereNotNull('left_at')->where('taken', '>', 0)->orderBy('id')->get();
    }

    /** ¿Ya terminó de entregar aquí? (primero se baja, después se recoge) */
    private function delivered(DriverTrip $trip, DriverTripStop $stop): bool
    {
        return $stop->acked_at !== null || $this->drops($trip, $stop)->isEmpty();
    }

    /** ¿Falta que la agencia firme? Un almacén sin agencia no firma: lo recibe el dueño en «En camino», como siempre. */
    private function waitsFor(DriverTripStop $stop, Collection $drops): bool
    {
        return CustodyCases::agencyOf((int) $stop->warehouse_id) !== null && $drops->contains(fn ($l) => $l->transfer->status === InventoryTransfer::IN_TRANSIT);
    }

    /** Lo que contó la agencia, por producto: la firma, o su primer conteo si no dio igual. */
    private function countsAt(Collection $drops): array
    {
        $out = [];
        foreach ($drops->unique('transfer_id') as $l) {
            $t = $l->transfer;
            if ($t->counted_at !== null || $t->status === InventoryTransfer::RECEIVED) {
                foreach ($t->lines as $line) {
                    $key = "{$line->product_id}|" . (int) $line->variant_id;
                    $out[$key] = ($out[$key] ?? 0) + (int) ($t->counted_at ? $line->counted_quantity : $line->quantity);
                }
            } elseif ($t->first_count_at !== null) {
                foreach ($t->lines as $line) {
                    $key = "{$line->product_id}|" . (int) $line->variant_id;
                    $out[$key] = ($out[$key] ?? 0) + (int) (((array) $t->first_count)[$key] ?? 0);
                }
            }
        }

        return $out;
    }

    /** Cuántas puede llevar: lo del plan, o lo que de verdad queda a la venta en ese almacén. */
    private function expected(DriverTripStop $stop, Collection $lines): int
    {
        $line = $lines->first();

        return min((int) $lines->sum('planned'), $this->sellable((int) $stop->warehouse_id, (int) $line->product_id, $line->variant_id ? (int) $line->variant_id : null));
    }

    /** A la venta en ese almacén (sin lo que está en revisión). Sin talla: lo que no tiene talla anotada. */
    private function sellable(int $warehouseId, int $productId, ?int $variantId): int
    {
        $total = DB::table('inventories')->where('warehouse_id', $warehouseId)->where('product_id', $productId)->selectRaw('COALESCE(SUM(quantity - defective_stock), 0) AS n')->value('n');
        $sizes = DB::table('inventory_variants')->where('warehouse_id', $warehouseId)->where('product_id', $productId)
            ->when($variantId, fn ($q) => $q->where('variant_id', $variantId))->selectRaw('COALESCE(SUM(quantity - defective_stock), 0) AS n')->value('n');

        return max(0, $variantId ? min((int) $total, (int) $sizes) : (int) $total - (int) $sizes);
    }

    /** Agrupa por producto y talla, con su nombre y su foto. */
    private function itemsOf(Collection $lines, callable $extra, bool $agency = false): array
    {
        if ($lines->isEmpty()) {
            return [];
        }
        $products = DB::table('products')->whereIn('id', $lines->pluck('product_id')->unique())->get()->keyBy('id');
        $sizes = DB::table('product_variants')->whereIn('id', $lines->pluck('variant_id')->filter()->unique()->all() ?: [0])->pluck('title', 'id');

        return $lines->groupBy(fn (DriverTripLine $l) => $l->item())->map(fn (Collection $g, string $item) => [
            'item' => $item,
            'product' => $this->name($products[$g->first()->product_id] ?? null, (int) $g->first()->product_id),
            'size' => $g->first()->variant_id ? (string) ($sizes[$g->first()->variant_id] ?? '') : null,
            'image' => ($products[$g->first()->product_id]->image ?? null) ?: null,
        ] + $extra($g))->values()->all();
    }

    private function name(?object $product, int $id): string
    {
        return trim((string) preg_replace('/\p{Cf}/u', '', (string) (($product->showable_name ?? null) ?: ($product->title ?? null) ?: "Producto {$id}")));
    }

    private function canUndo(DriverTrip $trip): bool
    {
        if ($trip->status === DriverTrip::CANCELLED) {
            return false;
        }
        $last = $trip->events()->whereNull('undone_at')->whereNotIn('action', self::NOT_STEPS)->reorder('id', 'desc')->first();
        if (!$last) {
            return false;
        }
        $stop = $trip->stops->firstWhere('id', $last->stop_id);
        $piece = str_starts_with((string) $last->item, 'bad:') ? BadPiece::find((int) substr($last->item, 4)) : null;

        // la agencia no ha contestado, ni el dueño ha decidido
        $asked = $piece && in_array($piece->state, [BadPiece::ASKING, BadPiece::OWNER], true) && $piece->agency_answer === null;

        return match ($last->action) {
            'bad_say' => $piece !== null && (($piece->state === BadPiece::WAITING && $piece->handled_at === null && $piece->driver_said !== null) || $asked),
            'bad_done' => $piece !== null && ($piece->state === BadPiece::CARRIED || $asked),
            'bad_agree' => $piece?->state === BadPiece::WAITING,
            'bad_keep' => false, // ya le llegó al dueño
            'bad_drop' => $this->canUndrop($trip),
            'leave' => !$stop?->answer,
            'hand' => $stop && !$this->drops($trip, $stop)->contains(fn ($l) => $l->item() === $last->item
                && ($l->transfer->status !== InventoryTransfer::IN_TRANSIT || $l->transfer->first_count_at !== null)),
            default => true,
        };
    }

    /** Cuándo lo tocó: hace $ago segundos (no la hora del teléfono, que puede estar mal), nunca antes del paso anterior. */
    private function momentOf(DriverTrip $trip, int $ago): Carbon
    {
        $when = now()->subSeconds(max(0, $ago));
        $last = Carbon::parse($trip->events()->max('at') ?? $trip->created_at);

        return $when->lt($last) ? $last : $when;
    }

    private function isLate(array $sign): bool
    {
        return $sign['at']->lt(now()->subMinutes(self::LATE_MINUTES));
    }

    private static function maps(Warehouse $w): ?string
    {
        if ($w->maps_url) {
            return (string) $w->maps_url;
        }

        $where = $w->latitude && $w->longitude ? "{$w->latitude},{$w->longitude}" : ($w->code === BadPieces::WAREHOUSE_CODE ? rawurlencode((string) $w->location) : '');

        return $where !== '' ? "https://www.google.com/maps/search/?api=1&query={$where}" : null;
    }

    private static function stop(string $message): never
    {
        throw ValidationException::withMessages(['trip' => $message]);
    }

    private static function tellOwners(string $title, string $message, string $url = '/inventory/in-transit'): void
    {
        self::tell(User::whereNull('deactivated_at')->whereHas('role', fn ($q) => $q->where('description', 'Admin'))->pluck('id')->all(), $title, $message, $url);
    }

    /** La campanita. Si falla, el viaje sigue. */
    private static function tell(array $userIds, string $title, string $message, string $url): void
    {
        foreach ($userIds as $id) {
            try {
                User::find($id)?->notify(new CustodyReminderNotification($title, $message, $url));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }
}
