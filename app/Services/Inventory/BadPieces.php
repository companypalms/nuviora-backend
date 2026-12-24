<?php

namespace App\Services\Inventory;

use App\Models\BadPiece;
use App\Models\CustodyCase;
use App\Models\DriverTrip;
use App\Models\DriverTripStop;
use App\Models\Inventory;
use App\Models\InventoryAuditLog;
use App\Models\InventoryMovement;
use App\Models\InventoryTransfer;
use App\Models\ProductVariant;
use App\Models\Warehouse;
use App\Services\InventoryService;
use App\Support\SchemaCheck;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * La mercancía mala (dueño, 24/12/2026: «si llegó mala, pues se pasa al estatus de revisión… el chofer va a tener la tarea de
 * revisar la mercancía a ver que efectivamente esté mala… y llevarla para Valencia»; «se van a quedar en otro lado que yo voy a
 * estipular»; guias/trabajo/FICHA-MERCANCIA-MALA.md; inventario › regla 122).
 *
 * Una fila por cada pieza en revisión que está de verdad en la agencia. Mientras espera, sigue en su bodega, en revisión. Cuando
 * el chofer dice «Sí, está mala» y la mete en su bolsa, pasa al sitio «Piezas malas» (un almacén apagado, sin usuario): no se
 * vende desde ahí y ya no cuenta como inventario de la agencia. Ese sitio guarda también lo que va en el carro: de quién es cada
 * pieza lo dice su estado (carried: del chofer; delivered: ya la dejó).
 *
 * El dueño casi no interviene (24/12/2026: «si el chofer ve que una pieza está buena… los dos tienen que marcar que está buena… solo
 * exclusivamente si el almacén no quiere… me llega una notificación»): si el chofer dice que está buena o que no se la dieron, contesta
 * la agencia. De acuerdo, se resuelve solo; si no, le llega al dueño con lo que dijo cada uno, por qué, y las dos fotos.
 *
 * El dueño escribe la dirección del sitio cuando la sepa (24/12/2026: «por el momento no importa»). Mientras tanto, el chofer también
 * se las lleva y las guarda con él. Sin chofer ni dirección, todo sigue como antes: las decide el dueño. Nada se bota ni se descuenta solo.
 */
class BadPieces
{
    public const WAREHOUSE_CODE = 'BAD_PIECES';

    /** La referencia de sus movimientos: la pieza se mueve sin dejar de estar en revisión (LotLedger la lee así). */
    public const REFERENCE = 'BadPiece';

    /** El caso que se abre cuando le toca al dueño una pieza que no tenía uno abierto. */
    public const KIND = 'bad_piece';

    /** Si ningún chofer pasa en estos días, le vuelve a salir al dueño. */
    public const WAIT_DAYS = 7;

    /** Lo que se borra cuando la pieza vuelve a esperar: la mira otro chofer, o el mismo desde el principio. */
    private const BLANK = ['state' => BadPiece::WAITING, 'driver_said' => null, 'driver_why' => null, 'handled_at' => null, 'driver_photo' => null, 'asked_at' => null, 'agency_answer' => null,
        'agency_why' => null, 'answered_at' => null, 'answered_by' => null, 'left_at' => null];

    /** La foto viaja con el toque del chofer (también guardada sin internet): hasta 1,5 MB. */
    public const PHOTO_BYTES = 1_500_000;

    public function __construct(private VariantStock $variants, private DefectiveReview $review)
    {
    }

    /** Si el código llega antes que su migración, todo sigue como antes. */
    public static function ready(): bool
    {
        return SchemaCheck::hasTable('bad_pieces') && DriverTrips::ready();
    }

    public static function place(): ?Warehouse
    {
        return self::ready() ? Warehouse::where('code', self::WAREHOUSE_CODE)->first() : null;
    }

    /** ¿Las malas las mira el chofer? Sí, si hay uno (con dirección o sin ella). */
    public static function on(): bool
    {
        $place = self::place();

        return $place !== null && (trim((string) $place->location) !== '' || DriverTrips::drivers()->isNotEmpty());
    }

    /** ¿Ya se sabe dónde se dejan? Si no, el chofer las guarda con él. */
    public static function hasAddress(): bool
    {
        return trim((string) self::place()?->location) !== '';
    }

    public static function isPlace(?int $warehouseId): bool
    {
        return $warehouseId !== null && self::ready() && Warehouse::whereKey($warehouseId)->where('code', self::WAREHOUSE_CODE)->exists();
    }

    public function setPlace(string $address, ?string $maps): Warehouse
    {
        $place = self::place() ?? throw ValidationException::withMessages(['address' => 'Falta actualizar la base de datos.']);
        $before = ['address' => $place->location, 'maps_url' => $place->maps_url];
        $place->update(['location' => trim($address), 'maps_url' => $maps ?: null]);
        InventoryAuditLog::record('bad_pieces_place', 'warehouse', $place->id, $before, ['address' => $place->location, 'maps_url' => $place->maps_url]);

        return $place;
    }

    // ── La agencia ────────────────────────────────────────────────────────────────────────────────────────────────

    /** La agencia contestó y la pieza se queda en revisión: espera al chofer. $said: 'bad' o 'good' (un cambio por defecto). */
    public function arrived(CustodyCase $case, int $qty, ?string $said): void
    {
        if (!self::ready()) {
            return;
        }
        for ($i = 0; $i < $qty; $i++) {
            $this->add((int) $case->warehouse_id, (int) $case->agency_id ?: null, (int) $case->product_id, $case->variant_id ? (int) $case->variant_id : null, (int) $case->id, $said);
        }
    }

    /** La agencia tocó «Deshacer». false: el chofer o el dueño ya la vio. */
    public function undoArrived(CustodyCase $case, int $qty): bool
    {
        if (!self::ready()) {
            return true;
        }
        $pieces = BadPiece::where('custody_case_id', $case->id)->lockForUpdate()->orderByDesc('id')->limit($qty)->get();
        if ($pieces->contains(fn (BadPiece $b) => $b->state !== BadPiece::WAITING || $b->driver_said !== null)) {
            return false;
        }
        $pieces->each->delete();

        return true;
    }

    private function add(int $warehouseId, ?int $agencyId, int $productId, ?int $variantId, ?int $caseId = null, ?string $said = null): BadPiece
    {
        return BadPiece::create(['warehouse_id' => $warehouseId, 'agency_id' => $agencyId, 'product_id' => $productId, 'variant_id' => $variantId,
            'custody_case_id' => $caseId, 'agency_said' => $said, 'state' => BadPiece::WAITING, 'waiting_since' => now()]);
    }

    /**
     * Pone la lista de una agencia igual a lo que de verdad tiene en revisión en el estante: agrega lo que pasó a revisión por otra
     * razón («Pasar a revisión», un retorno) y cierra lo que el dueño ya resolvió por fuera («Revisar»). No mueve nada.
     */
    public function refresh(int $warehouseId): void
    {
        if (!self::ready() || ($agencyId = CustodyCases::agencyOf($warehouseId)) === null) {
            return;
        }
        DB::transaction(function () use ($warehouseId, $agencyId) {
            Warehouse::whereKey($warehouseId)->lockForUpdate()->first();
            $rows = BadPiece::where('warehouse_id', $warehouseId)->where('product_id', '>', 0)
                ->where(fn ($q) => $q->whereIn('state', [BadPiece::WAITING, BadPiece::ASKING])->orWhere(fn ($w) => $w->where('state', BadPiece::OWNER)->where(fn ($x) => $x->whereNull('driver_said')->orWhere('driver_said', '!=', 'missing'))))
                ->orderBy('id')->get()->groupBy(fn (BadPiece $b) => $b->item());
            $real = [];
            foreach (app(DailySnapshot::class)->current($warehouseId) as $r) {
                $real["{$r['product_id']}|{$r['variant_id']}"] = max(0, $r['review'] - $r['absent']);
            }
            foreach ($rows->keys()->merge(array_keys(array_filter($real)))->unique() as $item) {
                $have = $rows[$item] ?? collect();
                $diff = ($real[$item] ?? 0) - $have->count();
                [$p, $v] = array_map('intval', explode('|', $item));
                for (; $diff > 0; $diff--) {
                    $this->add($warehouseId, $agencyId, $p, $v ?: null);
                }
                if ($diff < 0) {
                    // primero las que nadie está mirando y no tienen un caso abierto
                    $open = CustodyCase::whereIn('id', $have->pluck('custody_case_id')->filter()->all() ?: [0])->whereIn('status', CustodyCases::OPEN)->pluck('id')->flip();
                    $have->sortBy(fn (BadPiece $b) => [isset($open[$b->custody_case_id]) ? 1 : 0, $b->driver_said ? 1 : 0, -$b->id])->take(-$diff)
                        ->each(fn (BadPiece $b) => $b->update(['state' => BadPiece::CLOSED, 'outcome' => 'resolved', 'decided_at' => now()]));
                }
            }
        });
    }

    // ── El viaje ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** Las que esperan en esa bodega y nadie ha tomado. */
    public function waitingAt(int $warehouseId): Collection
    {
        return !self::ready() ? collect() : $this->free($warehouseId)->orderBy('id')->get();
    }

    /** Las que esperan y las que quedaron sin respuesta de la agencia cuando el chofer se fue: el próximo las mira otra vez. */
    private function free(int $warehouseId)
    {
        return BadPiece::where('warehouse_id', $warehouseId)->where(fn ($q) => $q->where(fn ($w) => $w->where('state', BadPiece::WAITING)->whereNull('trip_id'))
            ->orWhere(fn ($w) => $w->where('state', BadPiece::ASKING)->whereNotNull('left_at')));
    }

    /** ¿Este viaje termina en «Piezas malas»? (se armó cuando ya había chofer: siempre, desde la .317) */
    public function placeStop(DriverTrip $trip): ?DriverTripStop
    {
        $place = self::place();

        return $place ? $trip->stops()->where('warehouse_id', $place->id)->first() : null;
    }

    /**
     * ¿Aquí se recogen las malas? En la última visita a esa agencia, para no pasearlas. En la salida, no: las de la primera ciudad se
     * recogen al volver.
     */
    public function isStop(DriverTrip $trip, DriverTripStop $stop): bool
    {
        return (int) $stop->position > 0 && self::ready() && !self::isPlace((int) $stop->warehouse_id) && CustodyCases::agencyOf((int) $stop->warehouse_id) !== null
            && $this->placeStop($trip) !== null
            && !$trip->stops()->where('warehouse_id', $stop->warehouse_id)->where('position', '>', $stop->position)->exists();
    }

    /** Las de esta parada: las que tomó al llegar o, si no ha llegado, las que esperan ahí. */
    public function atStop(DriverTrip $trip, DriverTripStop $stop): Collection
    {
        if (!$this->isStop($trip, $stop)) {
            return collect();
        }

        if ($stop->arrived_at) {
            return BadPiece::where('stop_id', $stop->id)->orderBy('id')->get();
        }
        // Ya siguió de largo (aquí no había nada): la que apareció después espera al próximo viaje, no lo devuelve
        return $trip->stops()->where('position', '>', $stop->position)->whereNotNull('arrived_at')->exists() ? collect() : $this->waitingAt((int) $stop->warehouse_id);
    }

    /** Las que le faltan en esta parada: por revisar, o por hablar con la agencia (hasta que toca «Seguir»). */
    public function pending(DriverTrip $trip, DriverTripStop $stop): Collection
    {
        return $this->atStop($trip, $stop)->filter(fn (BadPiece $b) => ($b->state === BadPiece::WAITING && $b->handled_at === null) || ($b->asked_at !== null && $b->left_at === null))->values();
    }

    /** Las que lleva en el carro. */
    public function carried(int $tripId): Collection
    {
        return !self::ready() ? collect() : BadPiece::where('trip_id', $tripId)->where('state', BadPiece::CARRIED)->orderBy('id')->get();
    }

    /** Llegó: esas piezas las revisa él. */
    public function claim(DriverTrip $trip, DriverTripStop $stop): void
    {
        if (!$this->isStop($trip, $stop)) {
            return;
        }
        $this->refresh((int) $stop->warehouse_id);
        $this->free((int) $stop->warehouse_id)->update(['trip_id' => $trip->id, 'stop_id' => $stop->id, 'driver_id' => $trip->driver_id] + self::BLANK);
    }

    /** Las que no revisó se quedan esperando al próximo viaje. */
    public function release(int $tripId, ?int $stopId = null): void
    {
        if (self::ready()) {
            $mine = fn () => BadPiece::where('trip_id', $tripId)->when($stopId, fn ($q) => $q->where('stop_id', $stopId));
            $mine()->where('state', BadPiece::WAITING)->update(['trip_id' => null, 'stop_id' => null, 'driver_id' => null] + self::BLANK);
            $this->leave($mine()->whereNotNull('asked_at')->whereNull('left_at')->lockForUpdate()->get(), now(), (int) Auth::id());
        }
    }

    /** «Sí, está mala», «No, está buena» (y por qué) o «No me la dieron». true: le toca al dueño. */
    public function say(BadPiece $piece, string $said, ?string $why, Carbon $at, int $by): bool
    {
        if ($said !== 'missing') {
            $piece->update(['driver_said' => $said, 'driver_why' => $said === 'good' ? $why : null]);

            return false;
        }
        $piece->update(['driver_said' => $said, 'handled_at' => $at, 'missed' => $piece->missed + 1]);
        if ($piece->isBag()) { // no es del inventario: la pide otra vez el próximo chofer
            $piece->update(['state' => BadPiece::ASKING, 'left_at' => $at]);

            return false;
        }
        if ($piece->missed < 2) {
            $this->ask($piece);

            return false;
        }
        // La agencia ya había dicho que la tenía, y otra vez no se la dieron
        $piece->update(['asked_at' => now()]);
        $this->toOwner($piece, 'La agencia dijo que la tenía, y el chofer dice que otra vez no se la dieron', $by);

        return true;
    }

    /** Ahora contesta la agencia, en su pantalla. */
    private function ask(BadPiece $piece): void
    {
        $piece->update(['state' => BadPiece::ASKING, 'asked_at' => now(), 'agency_answer' => null, 'agency_why' => null, 'answered_at' => null, 'answered_by' => null, 'left_at' => null]);
    }

    /** Lo que falta que contesten las agencias de ese usuario. */
    public function questionsFor(int $agencyId): Collection
    {
        return !self::ready() ? collect() : BadPiece::where('state', BadPiece::ASKING)->where('product_id', '>', 0)->whereNull('agency_answer')
            ->whereIn('warehouse_id', DB::table('warehouses')->where('user_id', $agencyId)->select('id'))->orderBy('asked_at')->orderBy('id')->get();
    }

    /**
     * La agencia contesta. $ok: «Sí, está buena» o «Sí, aquí está»; si no, por qué. Devuelve cómo quedó: sold (a la venta), back (la
     * tiene: se la da), no (el chofer sigue ahí: lo ve y dice si se la lleva) u owner (le toca al dueño).
     */
    public function answer(BadPiece $piece, bool $ok, ?string $why, int $by): string
    {
        if ($piece->state !== BadPiece::ASKING || $piece->agency_answer !== null) {
            throw ValidationException::withMessages(['piece' => 'Esa pieza ya está contestada.']);
        }
        $signed = ['agency_answer' => $ok ? 'yes' : 'no', 'agency_why' => $ok ? null : $why, 'answered_at' => now(), 'answered_by' => $by];
        if ($piece->driver_said === 'good') {
            if ($ok) {
                $this->agree($piece, $by);

                return 'sold';
            }
            $piece->update($signed);
            if ($piece->left_at === null) {
                return 'no';
            }
            $this->disagree($piece, $by);

            return 'owner';
        }
        if ($ok) { // la tiene: se la da ahora o, si el chofer ya se fue, en el próximo viaje
            $piece->update(['state' => BadPiece::WAITING] + ($piece->left_at ? ['trip_id' => null, 'stop_id' => null, 'driver_id' => null] : []) + self::BLANK);

            return 'back';
        }
        $piece->update($signed);
        $this->toOwner($piece, 'El chofer dice que no se la dieron y la agencia dice que no la tiene', $by);

        return 'owner';
    }

    /** Los dos dicen que está buena: vuelve a la venta en esa agencia, sin que el dueño haga nada. */
    private function agree(BadPiece $piece, int $by): void
    {
        [$w, $p, $v] = [(int) $piece->warehouse_id, (int) $piece->product_id, $piece->variant_id ? (int) $piece->variant_id : null];
        $result = $this->review->resolve($w, $p, $v ? ProductVariant::find($v) : null, 1, 'restock', 'El chofer y la agencia la revisaron.',
            'Pieza revisada: {qty} de {what} está buena y vuelve a la venta.');
        if (!$result['ok']) {
            throw ValidationException::withMessages(['piece' => $result['message']]);
        }
        if (($case = $this->openCase($piece)) !== null) {
            $case->quantity_back = (int) $case->quantity_back + 1;
            if ($case->remaining() === 0) {
                $case->status = 'returned';
            }
            app(CustodyCases::class)->addEvent($case, 'bad_agreed', 'El chofer y la agencia dicen que está buena: vuelve a la venta.', $by, ['qty' => 1]);
            $case->save();
        }
        $piece->update(['state' => BadPiece::CLOSED, 'outcome' => 'agreed', 'asked_at' => $piece->asked_at ?? now(), 'agency_answer' => 'yes', 'answered_at' => now(), 'answered_by' => $by, 'decided_at' => now()]);
        app(InventoryService::class)->recheckStock($p, $w, false);
    }

    private function disagree(BadPiece $piece, int $by): void
    {
        $this->toOwner($piece, 'El chofer dice que está buena y la agencia dice que está mala', $by);
    }

    /** «Tienen razón, está mala»: se la lleva. «Sigue estando buena» ($keep): lo decide el dueño. false: ya no espera al chofer. */
    public function reply(BadPiece $piece, bool $keep, int $by): bool
    {
        if ($piece->state !== BadPiece::ASKING || $piece->agency_answer !== 'no') {
            return false;
        }
        if ($keep) {
            $this->disagree($piece, $by);
        } else { // lo que dijo la agencia se queda, por si toca «Me equivoqué»
            $piece->update(['state' => BadPiece::WAITING, 'driver_said' => 'bad', 'handled_at' => null, 'asked_at' => null]);
        }

        return true;
    }

    /**
     * «Seguir»: el chofer no espera más. La que la agencia no ha contestado se queda ahí, en revisión, con la pregunta abierta: si no
     * contesta, la mira el próximo chofer. Devuelve cuántas le tocan al dueño (la agencia dijo que no mientras él se iba).
     */
    public function leave(Collection $pieces, Carbon $at, int $by): int
    {
        $owner = 0;
        foreach ($pieces as $piece) {
            if ($piece->state === BadPiece::ASKING && $piece->agency_answer === 'no') {
                $this->disagree($piece, $by);
                $owner++;
            }
            $piece->update(['left_at' => $at]);
        }

        return $owner;
    }

    /** «Ya está»: la metió en su bolsa. Sale de la agencia, sin dejar de estar en revisión, y queda a nombre del chofer. */
    public function carry(BadPiece $piece, Carbon $at, int $by): void
    {
        $this->move($piece, (int) $piece->warehouse_id, (int) self::place()->id, 'el chofer la revisó, está mala y se la llevó');
        $piece->update(['state' => BadPiece::CARRIED, 'handled_at' => $at]);
        if (($case = $this->openCase($piece)) !== null) {
            $case->quantity_back = (int) $case->quantity_back + 1;
            if ($case->remaining() === 0) {
                $case->status = 'returned';
            }
            app(CustodyCases::class)->addEvent($case, 'bad_taken', 'El chofer la revisó: está mala. Se la llevó.', $by, ['qty' => 1]);
            $case->save();
        }
    }

    /** «Ya la devolví»: dice que está buena. Si la agencia ya había dicho lo mismo, vuelve a la venta; si no, se le pregunta. */
    public function giveBack(BadPiece $piece, ?string $photo, Carbon $at, int $by): void
    {
        $piece->update(['handled_at' => $at, 'driver_photo' => $photo]);
        if ($piece->agency_said === 'good') {
            $this->agree($piece, $by);
        } else {
            $this->ask($piece);
        }
    }

    /** «Ya las dejé». Vale lo que dice el chofer: cuántas dejó y su foto. */
    public function drop(DriverTrip $trip, Carbon $at): int
    {
        return BadPiece::where('trip_id', $trip->id)->where('state', BadPiece::CARRIED)->update(['state' => BadPiece::DELIVERED, 'delivered_at' => $at]);
    }

    /** «Me equivoqué» en una pieza. false: la agencia ya contestó, o el dueño ya la decidió. */
    public function undo(BadPiece $piece, string $action, int $by): bool
    {
        if ($action === 'bad_say' && $piece->state === BadPiece::WAITING && $piece->handled_at === null) {
            $piece->update(['driver_said' => null, 'driver_why' => null]);

            return true;
        }
        if ($action === 'bad_agree' && $piece->state === BadPiece::WAITING && $piece->handled_at === null) { // otra vez delante de lo que dijo la agencia
            $piece->update(['state' => BadPiece::ASKING, 'driver_said' => 'good', 'handled_at' => now(), 'asked_at' => $piece->answered_at ?? now()]);

            return true;
        }
        if ($piece->state === BadPiece::CARRIED) {
            $this->move($piece, (int) self::place()->id, (int) $piece->warehouse_id, 'el chofer se equivocó: sigue en la agencia');
            if ($case = CustodyCase::find($piece->custody_case_id)) {
                if (collect($case->events ?? [])->contains('kind', 'bad_taken')) {
                    $case->quantity_back = max(0, (int) $case->quantity_back - 1);
                    $case->status = 'missing';
                    app(CustodyCases::class)->addEvent($case, 'undone', 'El chofer se equivocó: la pieza sigue en la agencia.', $by);
                    $case->save();
                }
            }
        } elseif (!in_array($piece->state, [BadPiece::ASKING, BadPiece::OWNER], true) || $piece->agency_answer !== null) {
            return false;
        } elseif ($piece->driver_photo) {
            Storage::disk(CustodyCases::PHOTO_DISK)->delete($piece->driver_photo);
        }
        // de vuelta a la pregunta anterior: si ya la había metido en la bolsa o devuelto, sigue dicho lo que dijo
        $piece->update(['state' => BadPiece::WAITING, 'handled_at' => null, 'driver_photo' => $piece->state === BadPiece::CARRIED ? $piece->driver_photo : null, 'asked_at' => null,
            'missed' => max(0, $piece->missed - ($action === 'bad_say' && $piece->driver_said === 'missing' ? 1 : 0)), 'driver_said' => $action === 'bad_say' || $piece->isBag() ? null : $piece->driver_said, 'left_at' => null]);

        return true;
    }

    /** La foto que viene con el toque (data:image/…;base64). null: no vino. */
    public function storePhoto(?string $data, string $folder): ?string
    {
        if (!$data) {
            return null;
        }
        $raw = base64_decode((string) preg_replace('/^data:image\/[a-z]+;base64,/', '', $data), true);
        $type = $raw !== false && strlen($raw) <= self::PHOTO_BYTES ? (@getimagesizefromstring($raw)[2] ?? null) : null;
        $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$type] ?? null;
        if (!$ext) {
            throw ValidationException::withMessages(['photo' => 'Esa foto no se pudo leer. Tómala otra vez.']);
        }
        $path = "bad-pieces/{$folder}/" . Str::uuid() . ".{$ext}";
        Storage::disk(CustodyCases::PHOTO_DISK)->put($path, $raw);

        return $path;
    }

    // ── El dueño ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** El caso abierto de la pieza (null: no tiene, o ya se cerró). */
    private function openCase(BadPiece $piece): ?CustodyCase
    {
        return $piece->custody_case_id ? CustodyCase::whereKey($piece->custody_case_id)->whereIn('status', CustodyCases::OPEN)->lockForUpdate()->first() : null;
    }

    /** Le toca al dueño: queda en «Te toca decidir» con su propio caso (una pieza por caso: cada una se decide sola). */
    private function toOwner(BadPiece $piece, string $why, int $by): void
    {
        $custody = app(CustodyCases::class);
        $case = $this->openCase($piece);
        if ($case && $case->remaining() > 1) {
            $case->quantity -= 1;
            $case->quantity_damaged = max(0, (int) $case->quantity_damaged - 1);
            $case->save();
            $one = $case->replicate();
            $one->fill(['quantity' => 1, 'quantity_back' => 0, 'quantity_damaged' => 1])->save();
            $case = $one;
        }
        if (!$case) {
            $from = $piece->custody_case_id ? CustodyCase::find($piece->custody_case_id) : null; // el cambio ya cerrado del que vino, con su foto
            $case = $custody->openReceipt(self::KIND, (int) $piece->warehouse_id, $piece->agency_id ? (int) $piece->agency_id : null, (int) $piece->product_id,
                $piece->variant_id ? (int) $piece->variant_id : null, 1, $why . ($from ? ' (' . $custody->sourceLabel($from) . ')' : ''), null);
            $case->fill(['photo_path' => $from?->photo_path, 'photo_at' => $from?->photo_at]);
        }
        $case->damaged_at ??= now(); // está en revisión y la decide el dueño
        $case->wait_until = null;
        $custody->addEvent($case, 'bad_checked', "{$why}.", $by);
        $case->save();
        $piece->update(['state' => BadPiece::OWNER, 'custody_case_id' => $case->id]);
    }

    /**
     * «Que recoja algo más»: cosas viejas que no están en el inventario (dueño, 24/12/2026: «todo lo que no está en el inventario… se lo
     * den al chofer en el próximo viaje»). Van en su bolsa, al mismo sitio, y no mueven el stock.
     */
    public function addBag(int $warehouseId, string $note, int $by): void
    {
        $agencyId = CustodyCases::agencyOf($warehouseId);
        if ($agencyId === null || !self::on()) {
            throw ValidationException::withMessages(['piece' => $agencyId === null ? 'Elige en qué agencia se recoge.' : 'Primero crea la cuenta del chofer.']);
        }
        $bag = $this->add($warehouseId, $agencyId, 0, null);
        $bag->update(['note' => trim($note)]);
        InventoryAuditLog::record('bad_pieces_bag', 'warehouse', $warehouseId, null, ['note' => $bag->note, 'by' => $by]);
    }

    /** «Ya no»: la bolsa que nadie ha recogido. */
    public function removeBag(BadPiece $piece, int $by): void
    {
        if (!$piece->isBag() || !in_array($piece->state, [BadPiece::WAITING, BadPiece::ASKING], true)) {
            throw ValidationException::withMessages(['piece' => 'Esa bolsa ya la recogió el chofer.']);
        }
        $piece->update(['trip_id' => null, 'stop_id' => null]);
        $this->close($piece, 'resolved', $by);
    }

    /** «La decido yo»: el dueño no espera al chofer. */
    public function takeOver(BadPiece $piece, int $by): void
    {
        DB::transaction(function () use ($piece, $by) {
            $piece = BadPiece::lockForUpdate()->findOrFail($piece->id);
            if ($piece->isBag() || !in_array($piece->state, [BadPiece::WAITING, BadPiece::ASKING], true)) {
                throw ValidationException::withMessages(['piece' => 'Esa pieza ya no está esperando al chofer.']);
            }
            // si ya la miró el chofer, se queda lo que dijo, con su foto
            $piece->update(['trip_id' => null, 'stop_id' => null] + ($piece->state === BadPiece::WAITING ? ['driver_id' => null] + self::BLANK : []));
            $this->toOwner($piece, 'El dueño la decide sin esperar al chofer', $by);
        });
    }

    /** La pieza de un caso, si le toca al dueño después de que la vio el chofer. */
    public static function ownerPiece(CustodyCase $case): ?BadPiece
    {
        return self::ready() && $case->id && $case->damaged_at !== null ? BadPiece::where('custody_case_id', $case->id)->where('state', BadPiece::OWNER)->first() : null;
    }

    /** Los casos que ahora esperan al chofer: no le salen al dueño (salvo que pasen WAIT_DAYS días sin que nadie pase). */
    public static function waitingCaseIds(): array
    {
        return !self::on() ? [] : BadPiece::whereIn('state', [BadPiece::WAITING, BadPiece::ASKING])->whereNotNull('custody_case_id')->where('waiting_since', '>', now()->subDays(self::WAIT_DAYS))
            ->distinct()->pluck('custody_case_id')->map(fn ($id) => (int) $id)->all();
    }

    /** «Está buena, a la venta», «Ya apareció» o «Está mala: que se la lleve» de una pieza que ya vio el chofer. */
    public function decideOwner(CustodyCase $case, BadPiece $piece, string $decision, int $by, ?string $note): array
    {
        $custody = app(CustodyCases::class);
        if ($decision === 'found' && $piece->driver_said !== 'missing') {
            $result = $this->review->resolve((int) $case->warehouse_id, (int) $case->product_id, $case->variant_id ? ProductVariant::find($case->variant_id) : null,
                1, 'restock', 'El dueño la revisó.', 'Pieza revisada: {qty} de {what} está buena y vuelve a la venta.');
            if (!$result['ok']) {
                return ['ok' => false, 'message' => $result['message']];
            }
            $case->fill(['quantity_back' => (int) $case->quantity_back + 1, 'status' => 'found', 'decision' => 'found', 'decided_at' => now(), 'decided_by' => $by, 'decision_note' => $note]);
            $custody->addEvent($case, 'decided', 'El dueño: está buena, vuelve a la venta.' . ($note ? " {$note}" : ''), $by);
            $case->save();
            $this->close($piece, 'sold', $by, $note);
            app(InventoryService::class)->recheckStock((int) $case->product_id, (int) $case->warehouse_id, false);

            return ['ok' => true, 'message' => 'Está buena, a la venta: listo.'];
        }
        $piece->update(['state' => BadPiece::WAITING, 'trip_id' => null, 'stop_id' => null, 'driver_id' => null, 'waiting_since' => now(), 'missed' => 0] + self::BLANK);
        $case->wait_until = null;
        $custody->addEvent($case, 'bad_waiting', ($decision === 'found' ? 'El dueño: ya apareció.' : 'El dueño: está mala.') . ' Se la lleva el chofer en el próximo viaje.' . ($note ? " {$note}" : ''), $by);
        $case->save();

        return ['ok' => true, 'message' => 'Listo: el chofer se la lleva en el próximo viaje.'];
    }

    /** El dueño decidió el caso (pérdida, descuento, está buena…): su pieza ya no espera al chofer. */
    public function caseDecided(CustodyCase $case, string $decision, int $by): void
    {
        if (!self::ready() || $decision === 'wait') {
            return;
        }
        $outcome = ['lost' => 'lost', 'charge' => 'charged', 'found' => 'sold'][$decision] ?? 'resolved';
        foreach (BadPiece::where('custody_case_id', $case->id)->whereIn('state', [BadPiece::WAITING, BadPiece::ASKING, BadPiece::OWNER])->get() as $piece) {
            if ($decision === 'found' && !CustodyCases::restocksOnArrival($case)) {
                continue; // «Queda en revisión»: sigue esperando al chofer
            }
            $this->close($piece, $outcome, $by);
        }
    }

    private function close(BadPiece $piece, string $outcome, int $by, ?string $note = null): void
    {
        $piece->update(['state' => BadPiece::CLOSED, 'outcome' => $outcome, 'decided_by' => $by, 'decided_at' => now(), 'decision_note' => $note]);
    }

    /** «Botar»: salen del inventario como pérdida. Solo las que ya están en «Piezas malas». */
    public function discard(array $ids, int $by): int
    {
        return DB::transaction(function () use ($ids, $by) {
            $pieces = BadPiece::whereIn('id', $ids)->where('state', BadPiece::DELIVERED)->orderBy('id')->lockForUpdate()->get();
            foreach ($pieces as $piece) {
                $this->out($piece, 'Mercancía mala que se botó.');
                $this->close($piece, 'discarded', $by);
            }
            if ($pieces->isNotEmpty()) {
                InventoryAuditLog::record('bad_pieces_discarded', 'warehouse', (int) self::place()->id, null, ['pieces' => $pieces->pluck('id')->all()]);
            }

            return $pieces->count();
        });
    }

    /** Una de las que llegaron: «Está buena, a la venta» en una agencia, o «No llegó: es del chofer». */
    public function decideDelivered(BadPiece $piece, string $decision, ?int $toWarehouse, int $by, ?string $note): string
    {
        return DB::transaction(function () use ($piece, $decision, $toWarehouse, $by, $note) {
            $piece = BadPiece::lockForUpdate()->findOrFail($piece->id);
            if ($piece->isBag() || $piece->state !== BadPiece::DELIVERED) {
                throw ValidationException::withMessages(['piece' => 'Esa pieza ya se decidió.']);
            }
            $place = (int) self::place()->id;
            $variant = $piece->variant_id ? (int) $piece->variant_id : null;
            if ($decision === 'driver') {
                $custody = app(CustodyCases::class);
                $case = $custody->openReceipt(self::KIND, $place, null, (int) $piece->product_id, $variant, 1, 'El chofer la llevaba y no llegó a «Piezas malas»', $piece->handled_at, driverId: $piece->driver_id ? (int) $piece->driver_id : null);
                $result = $custody->decide($case, 'driver', $by, $note);
                if (!$result['ok']) {
                    throw ValidationException::withMessages(['piece' => $result['message']]);
                }
                $this->close($piece, 'driver', $by, $note);

                return 'Anotado a nombre del chofer. El sistema no le descuenta nada.';
            }
            if (!$toWarehouse || CustodyCases::agencyOf($toWarehouse) === null) {
                throw ValidationException::withMessages(['to_warehouse_id' => 'Elige a qué agencia va.']);
            }
            $result = $this->review->resolve($place, (int) $piece->product_id, $variant ? ProductVariant::find($variant) : null, 1, 'restock', 'El dueño la revisó: está buena.',
                'Pieza revisada: {qty} de {what} está buena.');
            if (!$result['ok']) {
                throw ValidationException::withMessages(['piece' => $result['message']]);
            }
            $transfer = app(InventoryTransfers::class)->create($place, $toWarehouse, [['product_id' => (int) $piece->product_id, 'variant_id' => $variant, 'quantity' => 1]], 'Estaba buena');
            $this->close($piece, 'sold', $by, $note);
            $piece->update(['transfer_id' => $transfer->id]);

            return 'Listo: va en camino a ' . Warehouse::whereKey($toWarehouse)->value('name') . '. Se vende cuando la reciba.';
        });
    }

    /** Se canceló el traslado de una que estaba buena: vuelve a «Piezas malas», en revisión. */
    public function transferCancelled(InventoryTransfer $transfer): void
    {
        foreach ($transfer->lines as $line) {
            app(OrderStock::class)->intoReview((int) $transfer->from_warehouse_id, (int) $line->product_id, $line->variant_id ? (int) $line->variant_id : null, (int) $line->quantity,
                "Traslado #{$transfer->id} cancelado: vuelve a «Piezas malas».");
        }
        BadPiece::where('transfer_id', $transfer->id)->update(['state' => BadPiece::DELIVERED, 'outcome' => null, 'transfer_id' => null, 'decided_by' => null, 'decided_at' => null]);
    }

    /** El viaje se canceló con piezas malas en el carro: el dueño dice «Ya las dejó». */
    public function received(int $tripId): int
    {
        return BadPiece::where('trip_id', $tripId)->where('state', BadPiece::CARRIED)
            ->whereIn('trip_id', DriverTrip::where('status', DriverTrip::CANCELLED)->select('id'))->update(['state' => BadPiece::DELIVERED, 'delivered_at' => now()]);
    }

    /** Lo que ve el dueño: dónde está cada pieza mala. */
    public function overview(): array
    {
        if (!self::ready()) {
            return ['ready' => false];
        }
        foreach (Warehouse::active()->whereNotNull('user_id')->pluck('id') as $id) {
            $this->refresh((int) $id);
        }
        $place = self::place();
        $rows = BadPiece::whereIn('state', [BadPiece::WAITING, BadPiece::ASKING, BadPiece::CARRIED, BadPiece::DELIVERED])->orderBy('id')->get();
        $agencies = DB::table('users')->whereIn('id', $rows->pluck('agency_id')->filter()->unique()->all() ?: [0])->pluck('names', 'id');
        $drivers = DB::table('users')->whereIn('id', $rows->pluck('driver_id')->filter()->unique()->all() ?: [0])->pluck('names', 'id');
        $trips = DriverTrip::with('stops')->whereIn('id', $rows->pluck('trip_id')->filter()->unique()->all() ?: [0])->get()->keyBy('id');
        $custody = app(CustodyCases::class);
        $show = fn (BadPiece $b) => $this->present($b) + ['agency' => (string) ($agencies[$b->agency_id] ?? ''), 'driver' => (string) ($drivers[$b->driver_id] ?? '')];
        $shown = fn (string $state) => $rows->where('state', $state);

        return [
            'ready' => true,
            'on' => self::on(),
            'place' => ['address' => (string) $place?->location, 'maps_url' => (string) $place?->maps_url],
            'waiting' => $rows->whereIn('state', [BadPiece::WAITING, BadPiece::ASKING])->groupBy('agency_id')->map(fn (Collection $g, $id) => ['agency' => (string) ($agencies[$id] ?? ''), 'pieces' => $g->map($show)->values()->all()])->values()->all(),
            'carried' => $shown(BadPiece::CARRIED)->groupBy('trip_id')->map(fn (Collection $g, $id) => ['trip_id' => (int) $id, 'driver' => (string) ($drivers[$g->first()->driver_id] ?? ''),
                'cancelled' => ($trips[$id]->status ?? null) === DriverTrip::CANCELLED, 'pieces' => $g->map($show)->values()->all()])->values()->all(),
            'arrived' => $shown(BadPiece::DELIVERED)->sortByDesc('delivered_at')->groupBy('trip_id')->map(function (Collection $g, $id) use ($trips, $drivers, $place, $custody, $show) {
                $stop = $trips[$id]?->stops->firstWhere('warehouse_id', $place?->id);

                return ['trip_id' => (int) $id, 'stop_id' => $stop ? (int) $stop->id : null, 'driver' => (string) ($drivers[$g->first()->driver_id] ?? ''),
                    'when' => $g->first()->delivered_at ? $custody->near($g->first()->delivered_at) : '', 'said' => $stop?->bad_left, 'photo' => (bool) $stop?->bad_photo,
                    'brought' => BadPiece::where('trip_id', $id)->whereNotNull('delivered_at')->count(), 'pieces' => $g->map($show)->values()->all()];
            })->values()->all(),
            'warehouses' => Warehouse::active()->whereNotNull('user_id')->orderBy('name')->get(['id', 'name'])->filter(fn ($w) => CustodyCases::agencyOf((int) $w->id) !== null)
                ->map(fn ($w) => ['id' => (int) $w->id, 'name' => $w->name])->values()->all(),
        ];
    }

    /** Una foto de la carpeta privada. */
    public function photo(?string $path)
    {
        $disk = Storage::disk(CustodyCases::PHOTO_DISK);
        abort_unless($path && $disk->exists($path), 404, 'No hay foto.');

        return $disk->response($path, 'pieza.' . pathinfo($path, PATHINFO_EXTENSION), ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=3600']);
    }

    /** Una pieza, para el teléfono del chofer y para el dueño. Sin precios, pedidos ni clientes. */
    public function present(BadPiece $b): array
    {
        $product = DB::table('products')->where('id', $b->product_id)->first();
        $name = $b->isBag() ? $b->note : (($product->showable_name ?? null) ?: ($product->title ?? null) ?: "Producto {$b->product_id}");

        return [
            'id' => (int) $b->id,
            'bag' => $b->isBag(),
            'stop' => $b->stop_id ? (int) $b->stop_id : null,
            'product' => trim((string) preg_replace('/\p{Cf}/u', '', (string) $name)),
            'size' => $b->variant_id ? (string) DB::table('product_variants')->where('id', $b->variant_id)->value('title') : null,
            'image' => ($product->image ?? null) ?: null,
            'state' => $b->state,
            'agency_said' => $b->agency_said,
            'said' => $b->driver_said,
            'handled' => $b->handled_at !== null,
            'why' => $b->driver_why,
            // lo que contestó la agencia; open: todavía sale en la pantalla «Habla con la agencia»
            'answer' => $b->agency_answer,
            'agency_why' => $b->agency_why,
            'open' => $b->asked_at !== null && $b->left_at === null,
            'again' => $b->state === BadPiece::WAITING && $b->missed > 0,
            'agency_photo' => $b->custody_case_id !== null && CustodyCase::whereKey($b->custody_case_id)->whereNotNull('photo_path')->exists(),
            'driver_photo' => $b->driver_photo !== null,
        ];
    }

    // ── El inventario ─────────────────────────────────────────────────────────────────────────────────────────────

    /** De un almacén a otro sin dejar de estar en revisión: baja y sube el total y lo en revisión, en los dos. */
    private function move(BadPiece $piece, int $from, int $to, string $why): void
    {
        if ($piece->isBag()) {
            return;
        }
        [$p, $v] = [(int) $piece->product_id, $piece->variant_id ? (int) $piece->variant_id : null];
        foreach ([[$from, -1], [$to, 1]] as [$w, $n]) {
            $row = fn () => Inventory::where('warehouse_id', $w)->where('product_id', $p)->lockForUpdate()->first();
            if (!($inv = $row())) {
                Inventory::firstOrCreate(['warehouse_id' => $w, 'product_id' => $p], ['quantity' => 0]);
                $inv = $row();
            }
            if ($n < 0 && ((int) $inv->defective_stock < 1 || ($v && (int) $this->variants->locked($w, $p, $v)->defective_stock < 1))) {
                throw ValidationException::withMessages(['piece' => 'Esa pieza ya no está en revisión ahí. Llama al dueño.']);
            }
            DB::table('inventories')->where('id', $inv->id)->update(['quantity' => $inv->quantity + $n, 'defective_stock' => $inv->defective_stock + $n, 'updated_at' => now()]);
            if ($v) {
                $this->variants->add($w, $p, $v, $n, $n);
            }
        }
        InventoryMovement::create(['product_id' => $p, 'variant_id' => $v, 'size' => $v ? ProductVariant::whereKey($v)->value('title') : null, 'from_warehouse_id' => $from,
            'to_warehouse_id' => $to, 'quantity' => 1, 'movement_type' => 'transfer', 'status' => 'completed', 'reference_type' => self::REFERENCE, 'reference_id' => $piece->id,
            'user_id' => Auth::id(), 'notes' => "Pieza mala: {$why}."]);
    }

    private function out(BadPiece $piece, string $note): void
    {
        if ($piece->isBag()) {
            return;
        }
        $result = $this->review->resolve((int) self::place()->id, (int) $piece->product_id, $piece->variant_id ? ProductVariant::find($piece->variant_id) : null, 1, 'discard', $note);
        if (!$result['ok']) {
            throw ValidationException::withMessages(['piece' => $result['message']]);
        }
    }
}
