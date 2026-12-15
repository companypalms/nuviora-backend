<?php

namespace App\Services\Agencies;

use App\Models\AgencyRider;
use App\Models\AgencyRiderEvent;
use App\Models\CustodyCase;
use App\Models\InventoryAuditLog;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\RiderNoticeNotification;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\HoldRelease;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S6 «El motorizado de cada salida», lo que faltaba de la .224 (dueño, 15/12/2026, aprobado con la recomendada de la pregunta
 * 13: «Obligatorio; lo agrega la agencia y a ti solo te avisa de los dudosos»).
 *
 * Motorizado sin teléfono (dueño, 15/12/2026: «la agencia nada más debería colocar el nombre del motorizado… no es necesario
 * el número de teléfono, simplemente el nombre del motorizado para que ellos puedan tener el orden»):
 * - Cada agencia tiene su lista «Mis motorizados», solo con nombres (no tienen cuenta ni contraseña, y no se pide, ni se
 *   guarda, ni se muestra un teléfono: las columnas phone y phone_key de la migración .231 quedan vacías y sin uso). La
 *   administra ella: agrega, corrige el nombre y quita (quitar no borra: su historia sigue contando para el freno de la S7).
 *   No puede quitar a uno que todavía tiene piezas por devolver, un pedido en la calle o algo que lo frena.
 * - En cada salida, el cuadro «¿Qué motorizado lo lleva?» elige de esa lista o escribe el nombre de uno nuevo. Con el
 *   interruptor encendido (riders.list_on_at, la enciende la migración al publicar), el nombre nuevo que la agencia escribe al
 *   despachar queda solo en su lista, sin pedir nada más (AgencyRiders::departure). Los nombres que usó antes de la S6 (de la
 *   .224) salen en el cuadro y, al usarlos, también quedan en la lista.
 * - «pedro» y «Pedro» son el mismo: en una agencia no se repite un nombre. El que se agrega con el nombre de uno que la
 *   agencia quitó vuelve con su historia (la misma fila). Cada agencia tiene su lista: el mismo nombre en otra agencia es
 *   otro motorizado (hay muchos «Pedro»).
 * - «Dudoso»: el motorizado nuevo de una agencia que tiene a otro frenado (S7). Al dueño solo le avisan los dudosos (la
 *   campanita), y la primera semana después de publicar no le avisa nada, mientras las agencias cargan sus motorizados.
 * - Los nombres son datos personales: solo los ven la agencia (los suyos) y el dueño. No viajan a n8n ni al cliente.
 * - El dueño enciende o apaga «Anotar al motorizado nuevo en la lista» en «Piezas en la calle» (con su auditoría): cada regla
 *   tiene su «apagar». Apagado, la agencia saca el pedido solo con el nombre, como en la .224.
 */
final class AgencyRiderList
{
    /** Desde cuándo el motorizado nuevo que escribe la agencia queda en su lista (vacío: apagado, como en la .224). */
    public const SETTING = 'riders.list_on_at';

    /** La primera semana no se le avisa nada al dueño (las agencias cargan sus motorizados). */
    public const QUIET_DAYS = 7;

    public const NAME_REQUIRED = 'Escribe el nombre del motorizado.';

    public const NOT_IN_LIST = 'Ese motorizado ya no está en tu lista. Elige otro.';

    public static function ready(): bool
    {
        return Schema::hasTable('agency_riders');
    }

    /** Encendido: el motorizado nuevo que la agencia escribe al despachar queda en su lista «Mis motorizados». */
    public static function on(): bool
    {
        return self::ready() && self::since() !== null;
    }

    public static function since(): ?Carbon
    {
        $value = (string) (Setting::get(self::SETTING) ?? '');

        return $value !== '' ? Carbon::parse($value) : null;
    }

    /** Revisión de la S7 (regresiones 5 y trampa 1): el interruptor «Anotar al motorizado nuevo en la lista», como lo ve el dueño. */
    public static function switchState(): array
    {
        $since = self::since();

        return ['on' => self::on(), 'since' => $since?->format('Y-m-d H:i:s'),
            'quiet_until' => $since && !self::loud() ? $since->copy()->addDays(self::QUIET_DAYS)->format('d/m') : null];
    }

    /**
     * El dueño enciende o apaga «Anotar al motorizado nuevo en la lista» (queda en la auditoría del inventario). Apagado, la
     * agencia saca el pedido solo con el nombre, como en la .224; el freno de la S7 sigue con su propio interruptor. Al volver
     * a encenderlo, la primera semana sin campanita empieza otra vez: las agencias vuelven a cargar sus motorizados.
     */
    public function setSwitch(bool $on): array
    {
        $before = self::switchState();
        if (self::ready() && $on !== $before['on']) {
            Setting::set(self::SETTING, $on ? now()->format('Y-m-d H:i:s') : '');
            InventoryAuditLog::record($on ? 'rider_list_on' : 'rider_list_off', 'setting', null, $before, self::switchState());
        }

        return self::switchState();
    }

    /** Los motorizados de la lista de la agencia (los que siguen), por nombre. */
    public function rows(int $agencyId): Collection
    {
        return self::ready() ? AgencyRider::active()->where('agency_id', $agencyId)->orderBy('name')->get() : collect();
    }

    public function find(int $agencyId, int $id): ?AgencyRider
    {
        return self::ready() ? AgencyRider::active()->where('agency_id', $agencyId)->whereKey($id)->first() : null;
    }

    /** El de la lista con ese nombre («pedro» y «Pedro» son el mismo), o null. */
    public function findByName(int $agencyId, string $name): ?AgencyRider
    {
        $key = AgencyRiders::key($name);

        return $this->rows($agencyId)->first(fn (AgencyRider $r) => AgencyRiders::key($r->name) === $key);
    }

    /**
     * Los nombres que la agencia usó antes de la S6 (la lista de la .224: 90 días) y que todavía no están en «Mis motorizados»
     * (ni quitados, ni con un nombre viejo de uno que se corrigió). Salen al final del cuadro; al usarlos, quedan en la lista.
     *
     * @return list<string>
     */
    public function legacyNames(int $agencyId): array
    {
        $names = app(AgencyRiders::class)->names($agencyId);
        if (!self::ready() || $names === []) {
            return $names;
        }
        $rows = AgencyRider::where('agency_id', $agencyId)->get(['id', 'name']);
        $known = $rows->map(fn ($r) => AgencyRiders::key($r->name))->all();
        foreach (AgencyRiderEvent::whereIn('agency_rider_id', $rows->pluck('id')->all())->where('kind', 'edit')->get(['data']) as $event) {
            if (!empty($event->data['name'])) {
                $known[] = AgencyRiders::key((string) $event->data['name']);
            }
        }
        $known = array_flip($known);

        return array_values(array_filter($names, fn (string $n) => !isset($known[AgencyRiders::key($n)])));
    }

    /**
     * Agrega un motorizado a la lista de la agencia, solo con su nombre (dueño, 15/12/2026: «no es necesario el número de
     * teléfono»). Si ya está (el mismo nombre) lo devuelve con 'already' => true; si la agencia lo había quitado, vuelve a la
     * lista con su historia. ['ok' => true, 'rider', 'message', 'already'] o ['ok' => false, 'message'].
     * Revisión del cambio (pantallas): sin teléfono, el nombre es lo único que separa a dos motorizados. Si la agencia agrega un
     * segundo «Pedro», no se agrega a nadie: el mensaje se lo dice y le recuerda cómo distinguirlo (el panel deja el
     * formulario abierto, sin decir «listo»), para que las piezas de los dos no se mezclen.
     */
    public function add(int $agencyId, mixed $rawName, ?User $by): array
    {
        if (!self::ready()) {
            return ['ok' => false, 'message' => 'La lista de motorizados todavía no está lista. Intenta en un rato.'];
        }
        $name = AgencyRiders::clean($rawName);
        if ($name === null) {
            return ['ok' => false, 'message' => self::NAME_REQUIRED];
        }
        if (($problem = AgencyRiders::problem($name)) !== null) {
            return ['ok' => false, 'message' => $problem];
        }

        return DB::transaction(function () use ($agencyId, $name, $by) {
            $mine = AgencyRider::where('agency_id', $agencyId)->lockForUpdate()->get();
            $key = AgencyRiders::key($name);
            $same = fn (AgencyRider $r) => AgencyRiders::key($r->name) === $key;
            if ($active = $mine->whereNull('removed_at')->first($same)) {
                return ['ok' => true, 'rider' => $active, 'already' => true,
                    'message' => "{$active->name} ya está en tu lista. Si es otro motorizado, agrégale algo que lo distinga, como la inicial de su apellido."];
            }
            // La agencia lo había quitado: vuelve con su historia (la misma fila; el freno lo sigue reconociendo)
            if ($back = $mine->whereNotNull('removed_at')->sortByDesc('id')->first($same)) {
                $back->forceFill(['removed_at' => null, 'removed_by' => null])->save();
                $this->event($back, 'edit', 'Volvió a la lista.', $by, ['back' => true]);

                return ['ok' => true, 'rider' => $back, 'already' => false, 'message' => "{$back->name} volvió a tu lista."];
            }
            // Sin teléfono: las columnas de la .231 no aceptan vacío (NOT NULL), quedan en ''
            $rider = AgencyRider::create(['agency_id' => $agencyId, 'name' => $name, 'phone' => '', 'phone_key' => '', 'created_by' => $by?->id]);
            $this->flag($rider);

            return ['ok' => true, 'rider' => $rider, 'already' => false, 'message' => "{$rider->name} quedó en tu lista."];
        });
    }

    /**
     * Corrige el nombre (queda anotado cómo era). Arreglo de la .232 (.237): lo que salió solo con su nombre de antes sigue siendo suyo
     * (RiderOwners), y si después la agencia agrega a otro con ese nombre, el nuevo no hereda lo de antes de existir.
     */
    public function edit(AgencyRider $rider, mixed $rawName, ?User $by): array
    {
        $name = AgencyRiders::clean($rawName);
        if ($name === null) {
            return ['ok' => false, 'message' => self::NAME_REQUIRED];
        }
        if (($problem = AgencyRiders::problem($name)) !== null) {
            return ['ok' => false, 'message' => $problem];
        }
        $others = AgencyRider::active()->where('agency_id', $rider->agency_id)->where('id', '!=', $rider->id)->get();
        if ($same = $others->first(fn (AgencyRider $r) => AgencyRiders::key($r->name) === AgencyRiders::key($name))) {
            return ['ok' => false, 'message' => "{$same->name} ya está en tu lista."];
        }
        if ($name === $rider->name) {
            return ['ok' => true, 'rider' => $rider, 'message' => 'Sin cambios.'];
        }
        $before = $rider->name;
        $rider->forceFill(['name' => $name])->save();
        $this->event($rider, 'edit', "Antes: {$before}.", $by, ['name' => $before]);

        return ['ok' => true, 'rider' => $rider->fresh(), 'message' => 'Listo: quedó corregido.'];
    }

    /** Lo quita de la lista (no lo borra). No se puede si todavía tiene piezas por devolver o un pedido en la calle. */
    public function remove(AgencyRider $rider, ?User $by): array
    {
        $pieces = $this->piecesOut($rider);
        if ($pieces > 0) {
            return ['ok' => false, 'message' => "{$rider->name} todavía tiene " . ($pieces === 1 ? '1 pieza' : "{$pieces} piezas")
                . ' por devolver. Cuando vuelvan, lo puedes quitar.'];
        }
        $street = $this->ordersOut($rider);
        if ($street !== []) {
            return ['ok' => false, 'message' => "{$rider->name} todavía lleva " . (count($street) === 1 ? 'el pedido ' : 'los pedidos ') . implode(', ', $street)
                . '. Cuando lo entregue o vuelva, lo puedes quitar.'];
        }
        // Revisión de la S7 (fidelidad 3 y trampa 2): mientras tenga algo que lo frena (o lo frenará desde la fecha del freno),
        // sigue en la lista, a la vista con «No puede salir»
        $pending = app(RiderBrakes::class)->forAgency((int) $rider->agency_id, collect([$rider]), [])['id:' . $rider->id];
        if ($pending['reasons'] !== []) {
            return ['ok' => false, 'message' => "Todavía no puedes quitar a {$rider->name} de tu lista: " . lcfirst((string) $pending['short']) . '.'];
        }
        $rider->forceFill(['removed_at' => now(), 'removed_by' => $by?->id])->save();

        return ['ok' => true, 'message' => "{$rider->name} salió de tu lista."];
    }

    /** El dueño revisó al motorizado dudoso («Ya lo revisé»). */
    public function review(AgencyRider $rider, User $by): array
    {
        $rider->forceFill(['reviewed_at' => now(), 'reviewed_by' => $by->id])->save();

        return ['ok' => true, 'message' => 'Listo: ya no sale como dudoso.'];
    }

    /** Los dudosos que el dueño todavía no revisó (el más nuevo primero). */
    public function dubious(): Collection
    {
        return self::ready() ? AgencyRider::whereNotNull('flagged_at')->whereNull('reviewed_at')->orderByDesc('flagged_at')->get() : collect();
    }

    /** Lo que ve la agencia (y el dueño) de un motorizado de la lista. */
    public function present(AgencyRider $r): array
    {
        return ['id' => (int) $r->id, 'name' => $r->name];
    }

    /**
     * Las piezas que el motorizado todavía tiene que traer a esta agencia (abiertas, también lo que «Falta»). Arreglo de la .232 (.237):
     * solo las suyas (RiderOwners: su fila, o lo que salió solo con su nombre cuando lo tenía), no las de otro con su mismo
     * nombre de hoy.
     */
    public function piecesOut(AgencyRider $rider): int
    {
        $owners = (new RiderOwners())->load([(int) $rider->agency_id]);
        $mine = fn (CustodyCase $c) => $owners->owner((int) $c->agency_id, $c->getAttribute('agency_rider_id'), $c->rider_name, $c->left_at ?? $c->created_at)
            === (int) $rider->id;
        $open = CustodyCase::where('agency_id', $rider->agency_id)->whereIn('kind', CustodyCases::RIDER_KINDS)->whereIn('status', CustodyCases::OPEN)->get()
            ->filter($mine)->sum(fn (CustodyCase $c) => $c->remaining());
        $owed = CustodyCase::where('agency_id', $rider->agency_id)->whereIn('owed_state', CustodyCases::OWED_OPEN)->where('owed_qty', '>', 0)->get()
            ->filter($mine)->sum(fn (CustodyCase $c) => (int) $c->owed_qty);

        return (int) ($open + $owed);
    }

    /**
     * Los pedidos de la agencia que el motorizado lleva ahora («Asignado a repartidor» o «En ruta»). Arreglo de la .232 (.237): los que
     * salieron con su fila (o solo con su nombre cuando lo tenía); el pedido que salió con «Pedro» de la fila que hoy se llama
     * «Pedro G.» no es del «Pedro» nuevo.
     */
    private function ordersOut(AgencyRider $rider): array
    {
        $statuses = DB::table('statuses')->whereIn('description', HoldRelease::STREET)->pluck('id')->all();
        if ($statuses === []) {
            return [];
        }
        $owners = (new RiderOwners())->load([(int) $rider->agency_id]);

        return Order::where('agency_id', $rider->agency_id)->whereIn('status_id', $statuses)->whereNotNull('rider_name')->get()
            ->filter(fn (Order $o) => $owners->owner((int) $o->agency_id, $o->getAttribute('agency_rider_id'), $o->rider_name, $o->getAttribute('rider_at'))
                === (int) $rider->id)
            ->map(fn (Order $o) => $o->number_label)->values()->all();
    }

    /**
     * Dudoso: la agencia lo agrega mientras tiene a otro frenado (S7). Lo anota y, pasada la primera semana, le avisa al dueño.
     * Motorizado sin teléfono (dueño, 15/12/2026): es la única razón; lo del teléfono (el mismo en otra agencia, el de otro
     * país, cambiarlo) se fue con el teléfono, y el mismo nombre en otra agencia es otro motorizado.
     */
    private function flag(AgencyRider $rider): void
    {
        if (!RiderBrakes::on()) {
            return;
        }
        $braked = app(RiderBrakes::class)->brakedIn((int) $rider->agency_id, (int) $rider->id, $rider->name);
        if ($braked === []) {
            return;
        }
        $flag = mb_substr('Lo agregó mientras ' . implode(' y ', array_slice($braked, 0, 2)) . (count($braked) === 1 ? ' está frenado.' : ' están frenados.'), 0, 300);
        $rider->forceFill(['flag' => $flag, 'flagged_at' => now(), 'reviewed_at' => null, 'reviewed_by' => null])->save();

        $since = self::since();
        if ($since === null || now()->lt($since->copy()->addDays(self::QUIET_DAYS))) {
            return; // la primera semana, nada: las agencias están cargando sus motorizados
        }
        $agency = User::whereKey($rider->agency_id)->value('names') ?? 'Una agencia';
        self::notifyOwner('Motorizado dudoso', "{$agency} agregó a {$rider->name}: {$flag} Revísalo en «Piezas en la calle».");
    }

    private function event(AgencyRider $rider, string $kind, string $reason, ?User $by, array $data = []): void
    {
        AgencyRiderEvent::create(['agency_rider_id' => $rider->id, 'agency_id' => $rider->agency_id, 'kind' => $kind, 'reason' => mb_substr($reason, 0, 300),
            'user_id' => $by?->id, 'data' => $data ?: null]);
    }

    /** La campanita del dueño (los Admin activos). */
    public static function notifyOwner(string $title, string $message): void
    {
        $admins = User::whereNull('deactivated_at')->whereHas('role', fn ($q) => $q->where('description', 'Admin'))->get();
        foreach ($admins as $admin) {
            try {
                $admin->notify(new RiderNoticeNotification($title, $message));
            } catch (\Throwable $e) {
                report($e); // un aviso que no sale no frena lo demás
            }
        }
    }

    /** ¿Ya pasó la primera semana? (los avisos al dueño). */
    public static function loud(): bool
    {
        $since = self::since();

        return $since !== null && now()->gte($since->copy()->addDays(self::QUIET_DAYS));
    }
}
