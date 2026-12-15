<?php

namespace App\Services\Agencies;

use App\Models\AgencyRider;
use App\Models\AgencyRiderEvent;
use App\Models\CustodyCase;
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
 * 13: «Obligatorio; lo agrega la agencia y a ti solo te avisa de los dudosos»):
 *
 * - Cada agencia tiene su lista «Mis motorizados», con nombre y teléfono (no tienen cuenta ni contraseña). La administra ella:
 *   agrega, corrige el nombre o el teléfono y quita (quitar no borra: su historia sigue contando para el freno de la S7). No
 *   puede quitar a uno que todavía tiene piezas por devolver o un pedido en la calle.
 * - En cada salida, el cuadro «¿Qué motorizado lo lleva?» elige de esa lista y deja agregar uno nuevo con su teléfono. Con la
 *   lista encendida (riders.list_on_at, la enciende la migración al publicar), la agencia no saca un pedido con un nombre que no
 *   está en su lista sin escribir su teléfono: queda agregado para la próxima vez. Los nombres que ya usó antes de la S6 (de la
 *   .224, sin teléfono) salen en el cuadro; al elegir uno, se escribe su teléfono una sola vez.
 * - El teléfono se guarda con sus últimos 10 dígitos (phone_key): «0414-1234567», «+58 414 1234567» y «584141234567» son el
 *   mismo. En una agencia no se repite. El mismo teléfono en otra agencia, o el que antes estuvo con otro nombre, se marca
 *   «dudoso»; también el motorizado nuevo de una agencia que tiene a otro frenado (S7). Al dueño solo le avisan los dudosos
 *   (la campanita), y la primera semana después de publicar no le avisa nada, mientras las agencias cargan sus motorizados.
 * - Los nombres y teléfonos son datos personales: solo los ven la agencia (los suyos) y el dueño. No viajan a n8n ni al cliente.
 */
final class AgencyRiderList
{
    /** Desde cuándo la lista con teléfono es obligatoria para la agencia (vacío: apagada, como en la .224). */
    public const SETTING = 'riders.list_on_at';

    /** La primera semana no se le avisa nada al dueño (las agencias cargan sus motorizados). */
    public const QUIET_DAYS = 7;

    public const NAME_REQUIRED = 'Escribe el nombre del motorizado.';

    public const PHONE_BAD = 'Escribe el teléfono del motorizado con su código, por ejemplo 0414-1234567.';

    public const PHONE_NEEDED = 'Escribe el teléfono de %s: queda en «Mis motorizados» para la próxima vez.';

    public const NOT_IN_LIST = 'Ese motorizado ya no está en tu lista. Elige otro.';

    public static function ready(): bool
    {
        return Schema::hasTable('agency_riders');
    }

    /** La lista con teléfono está encendida (la agencia no saca un pedido con un motorizado sin teléfono). */
    public static function on(): bool
    {
        return self::ready() && self::since() !== null;
    }

    public static function since(): ?Carbon
    {
        $value = (string) (Setting::get(self::SETTING) ?? '');

        return $value !== '' ? Carbon::parse($value) : null;
    }

    /**
     * El teléfono limpio: ['phone' => «0414-1234567», 'key' => «4141234567»], o null si no parece un teléfono (de 10 a 15
     * dígitos). Un número venezolano se escribe siempre igual, venga como venga.
     */
    public static function phone(mixed $raw): ?array
    {
        if (!is_scalar($raw)) {
            return null;
        }
        $digits = (string) preg_replace('/\D+/', '', (string) $raw);
        if (strlen($digits) < 10 || strlen($digits) > 15) {
            return null;
        }
        $key = substr($digits, -10);
        $venezuelan = (strlen($digits) === 10 || (strlen($digits) === 11 && $digits[0] === '0') || (strlen($digits) === 12 && str_starts_with($digits, '58')))
            && in_array($key[0], ['2', '4'], true);

        return ['phone' => $venezuelan ? '0' . substr($key, 0, 3) . '-' . substr($key, 3) : '+' . $digits, 'key' => $key];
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
     * Los nombres que la agencia usó antes de la S6 (la lista de la .224: 90 días, sin teléfono) y que todavía no están en
     * «Mis motorizados» (ni quitados, ni con un nombre viejo de uno que se corrigió). En el cuadro piden su teléfono una vez.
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
     * Agrega un motorizado a la lista de la agencia. Si ya está (mismo nombre y teléfono) lo devuelve; si la agencia lo había
     * quitado, vuelve a la lista con su historia. ['ok' => true, 'rider', 'message'] o ['ok' => false, 'message'].
     */
    public function add(int $agencyId, mixed $rawName, mixed $rawPhone, ?User $by): array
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
        $phone = self::phone($rawPhone);
        if ($phone === null) {
            return ['ok' => false, 'message' => self::PHONE_BAD];
        }

        return DB::transaction(function () use ($agencyId, $name, $phone, $by) {
            $mine = AgencyRider::where('agency_id', $agencyId)->lockForUpdate()->get();
            $key = AgencyRiders::key($name);
            $active = $mine->whereNull('removed_at');
            $samePhone = $active->firstWhere('phone_key', $phone['key']);
            $sameName = $active->first(fn (AgencyRider $r) => AgencyRiders::key($r->name) === $key);
            if ($samePhone && $sameName && $samePhone->is($sameName)) {
                return ['ok' => true, 'rider' => $samePhone, 'message' => "{$samePhone->name} ya estaba en tu lista."];
            }
            if ($samePhone) {
                return ['ok' => false, 'message' => "Ese teléfono ya está en tu lista como {$samePhone->name}."];
            }
            if ($sameName) {
                return ['ok' => false, 'message' => "{$sameName->name} ya está en tu lista con el teléfono {$sameName->phone}. Si cambió de teléfono, corrígelo en «Mis motorizados»."];
            }
            // La agencia lo había quitado: vuelve con su historia (el mismo nombre y el mismo teléfono)
            $back = $mine->whereNotNull('removed_at')->first(fn (AgencyRider $r) => $r->phone_key === $phone['key'] && AgencyRiders::key($r->name) === $key);
            if ($back) {
                $back->forceFill(['removed_at' => null, 'removed_by' => null, 'phone' => $phone['phone']])->save();
                $this->event($back, 'edit', 'Volvió a la lista.', $by, ['back' => true]);

                return ['ok' => true, 'rider' => $back, 'message' => "{$back->name} volvió a tu lista."];
            }
            $rider = AgencyRider::create(['agency_id' => $agencyId, 'name' => $name, 'phone' => $phone['phone'], 'phone_key' => $phone['key'], 'created_by' => $by?->id]);
            $this->flag($rider, 'agregó');

            return ['ok' => true, 'rider' => $rider, 'message' => "{$rider->name} quedó en tu lista."];
        });
    }

    /** Corrige el nombre o el teléfono (queda anotado cómo era). */
    public function edit(AgencyRider $rider, mixed $rawName, mixed $rawPhone, ?User $by): array
    {
        $name = AgencyRiders::clean($rawName);
        if ($name === null) {
            return ['ok' => false, 'message' => self::NAME_REQUIRED];
        }
        if (($problem = AgencyRiders::problem($name)) !== null) {
            return ['ok' => false, 'message' => $problem];
        }
        $phone = self::phone($rawPhone);
        if ($phone === null) {
            return ['ok' => false, 'message' => self::PHONE_BAD];
        }
        $others = AgencyRider::active()->where('agency_id', $rider->agency_id)->where('id', '!=', $rider->id)->get();
        if ($same = $others->firstWhere('phone_key', $phone['key'])) {
            return ['ok' => false, 'message' => "Ese teléfono ya está en tu lista como {$same->name}."];
        }
        if ($same = $others->first(fn (AgencyRider $r) => AgencyRiders::key($r->name) === AgencyRiders::key($name))) {
            return ['ok' => false, 'message' => "{$same->name} ya está en tu lista."];
        }
        if ($name === $rider->name && $phone['phone'] === $rider->phone) {
            return ['ok' => true, 'rider' => $rider, 'message' => 'Sin cambios.'];
        }
        $before = ['name' => $rider->name, 'phone' => $rider->phone];
        $phoneChanged = $phone['key'] !== $rider->phone_key;
        $rider->forceFill(['name' => $name, 'phone' => $phone['phone'], 'phone_key' => $phone['key']])->save();
        $this->event($rider, 'edit', 'Antes: ' . $before['name'] . ' · ' . $before['phone'] . '.', $by, $before);
        if ($phoneChanged) {
            $rider->forceFill(['flag' => null, 'flagged_at' => null, 'reviewed_at' => null, 'reviewed_by' => null])->save();
            $this->flag($rider, 'cambió el teléfono de', $before['name']);
        }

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
        return ['id' => (int) $r->id, 'name' => $r->name, 'phone' => $r->phone, 'needs_phone' => false];
    }

    /** Las piezas que el motorizado todavía tiene que traer a esta agencia (abiertas, también lo que «Falta»). */
    public function piecesOut(AgencyRider $rider): int
    {
        $key = AgencyRiders::key($rider->name);
        $mine = fn (CustodyCase $c) => ($c->getAttribute('agency_rider_id') !== null && (int) $c->getAttribute('agency_rider_id') === (int) $rider->id)
            || ($c->getAttribute('agency_rider_id') === null && $c->rider_name !== null && AgencyRiders::key((string) $c->rider_name) === $key);
        $open = CustodyCase::where('agency_id', $rider->agency_id)->whereIn('kind', CustodyCases::RIDER_KINDS)->whereIn('status', CustodyCases::OPEN)->get()
            ->filter($mine)->sum(fn (CustodyCase $c) => $c->remaining());
        $owed = CustodyCase::where('agency_id', $rider->agency_id)->whereIn('owed_state', CustodyCases::OWED_OPEN)->where('owed_qty', '>', 0)->get()
            ->filter($mine)->sum(fn (CustodyCase $c) => (int) $c->owed_qty);

        return (int) ($open + $owed);
    }

    /** Los pedidos de la agencia que el motorizado lleva ahora («Asignado a repartidor» o «En ruta»). */
    private function ordersOut(AgencyRider $rider): array
    {
        $statuses = DB::table('statuses')->whereIn('description', HoldRelease::STREET)->pluck('id')->all();
        if ($statuses === []) {
            return [];
        }
        $key = AgencyRiders::key($rider->name);

        return Order::where('agency_id', $rider->agency_id)->whereIn('status_id', $statuses)->whereNotNull('rider_name')->get()
            ->filter(fn (Order $o) => ($o->getAttribute('agency_rider_id') !== null && (int) $o->getAttribute('agency_rider_id') === (int) $rider->id)
                || AgencyRiders::key((string) $o->rider_name) === $key)
            ->map(fn (Order $o) => $o->number_label)->values()->all();
    }

    /**
     * Por qué es dudoso (o null): el mismo teléfono en otra agencia, o con otro nombre antes en esta; o una agencia que lo
     * agrega mientras tiene a otro frenado (S7). Lo anota y, pasada la primera semana, le avisa al dueño.
     */
    private function flag(AgencyRider $rider, string $verb, ?string $before = null): void
    {
        $why = [];
        $same = AgencyRider::where('phone_key', $rider->phone_key)->where('id', '!=', $rider->id)->orderBy('id')->get();
        $agencies = User::whereIn('id', $same->pluck('agency_id')->push($rider->agency_id)->unique()->all())->pluck('names', 'id');
        foreach ($same->where('agency_id', '!=', $rider->agency_id)->take(2) as $other) {
            $why[] = 'el mismo teléfono está en ' . ($agencies[$other->agency_id] ?? 'otra agencia')
                . (AgencyRiders::key($other->name) === AgencyRiders::key($rider->name) ? '' : " como {$other->name}");
        }
        foreach ($same->where('agency_id', $rider->agency_id)->take(1) as $old) {
            if (AgencyRiders::key($old->name) !== AgencyRiders::key($rider->name)) {
                $why[] = "el mismo teléfono estuvo en su lista como {$old->name}";
            }
        }
        if (RiderBrakes::on()) {
            $braked = app(RiderBrakes::class)->brakedIn((int) $rider->agency_id, (int) $rider->id);
            if ($braked !== []) {
                $why[] = 'lo agregó mientras ' . implode(' y ', array_slice($braked, 0, 2)) . (count($braked) === 1 ? ' está frenado' : ' están frenados');
            }
        }
        if ($why === []) {
            return;
        }
        $flag = mb_substr(ucfirst(implode('; ', $why)) . '.', 0, 300);
        $rider->forceFill(['flag' => $flag, 'flagged_at' => now(), 'reviewed_at' => null, 'reviewed_by' => null])->save();

        $since = self::since();
        if ($since === null || now()->lt($since->copy()->addDays(self::QUIET_DAYS))) {
            return; // la primera semana, nada: las agencias están cargando sus motorizados
        }
        $agency = $agencies[$rider->agency_id] ?? 'Una agencia';
        $what = $before !== null ? "{$verb} {$before} ({$rider->name}, {$rider->phone})" : "{$verb} a {$rider->name} ({$rider->phone})";
        self::notifyOwner('Motorizado dudoso', "{$agency} {$what}: {$flag} Revísalo en «Piezas en la calle».");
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
