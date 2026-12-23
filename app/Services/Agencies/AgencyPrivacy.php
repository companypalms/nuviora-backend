<?php

namespace App\Services\Agencies;

use App\Models\InventoryMovement;
use App\Models\InventoryPurchase;
use App\Models\InventoryTransfer;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * .266 «La agencia no ve nada de otras agencias ni de los proveedores» (dueño, 17/12/2026: «las agencias no deben poder ver
 * ningún dato de otra agencia con la que nosotros trabajemos… ningún tipo de nombre, ningún tipo de dato que les dé a ellos el
 * indicio de poder averiguar con quién nosotros trabajamos» y «tampoco pueden tener ningún tipo de nombre ni de información
 * sobre mis proveedores»; aprobó las recomendadas de la ficha guias/trabajo/PLAN-AGENCIA-SIN-DATOS-AJENOS.md).
 *
 * Para la agencia, lo que no es suyo no tiene nombre. Lo guardado no cambia (el dueño sigue viendo todo con su nombre): aquí se
 * arma lo que se le manda a la agencia, en el momento de mandárselo, así también queda tapado lo viejo:
 * - una bodega que no es suya: «Almacén de Nuviora» (también el Almacén Principal: no se distingue de dónde sale); la de
 *   tránsito, «En tránsito»;
 * - lo que viene hacia ella: «Te lo mandamos nosotros» (traslados y compras por igual: Inventory\Receipts);
 * - las notas de un traslado o una compra: solo su número («Traslado #141», «Compra #26»);
 * - otra cuenta Agencia: «Nuviora».
 */
final class AgencyPrivacy
{
    public const NUVIORA = 'Nuviora';

    public const OUR_WAREHOUSE = 'Almacén de Nuviora';

    public const IN_TRANSIT = 'En tránsito';

    /** La agencia (vista completa o Lite). */
    public static function isAgency(?User $user): bool
    {
        return $user?->role?->description === 'Agencia';
    }

    /** La agencia o el repartidor: no les llega dónde hay stock en otros almacenes (ni en lo que piden ni en el aviso en vivo). */
    public static function isField(?User $user): bool
    {
        return in_array($user?->role?->description, ['Agencia', 'Repartidor'], true);
    }

    /** Las bodegas de esa agencia (ids). */
    public static function ownWarehouses(int $agencyId): array
    {
        return DB::table('warehouses')->where('user_id', $agencyId)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** El almacén virtual «En tránsito» (null si no existe). */
    public static function transitId(): ?int
    {
        if (!Schema::hasColumn('warehouses', 'code')) {
            return null;
        }
        $id = DB::table('warehouses')->where('code', \App\Models\Warehouse::TRANSIT_CODE)->value('id');

        return $id ? (int) $id : null;
    }

    /**
     * Un traslado (InventoryTransfer::toPayload) como lo ve la agencia: el extremo que no es suyo se llama «Almacén de Nuviora»
     * y va sin id; sin la nota del dueño, sin quién lo creó y sin los motivos (pueden nombrar a otra agencia o a un proveedor).
     */
    public static function transfer(array $row, array $own): array
    {
        foreach (['from', 'to'] as $end) {
            if (!in_array((int) ($row["{$end}_warehouse_id"] ?? 0), $own, true)) {
                $row["{$end}_warehouse"] = self::OUR_WAREHOUSE;
                $row["{$end}_warehouse_id"] = null;
            }
        }
        foreach (['notes', 'created_by', 'cancel_reason', 'received_on_behalf_reason'] as $key) {
            $row[$key] = null;
        }
        // Un traslado que reparte una compra: la agencia solo sabe que todavía no sale (waiting_purchase), no el número de la
        // compra ni cómo va (con eso preguntaría por ella y llegaría al proveedor). El panel le dice «Todavía no sale».
        $row['purchase_id'] = null;
        $row['driver_trip_id'] = null; // .295: el viaje del chofer pasa por otras agencias
        $row['purchase_status'] = null;

        return $row;
    }

    /**
     * Un movimiento del «Historial» como lo ve la agencia: su bodega con su nombre, la de tránsito como «En tránsito» y
     * cualquier otra como «Almacén de Nuviora» (sin id ni su ficha: código, ubicación, coordenadas, cuenta); quién lo hizo, solo
     * con su nombre (otra cuenta Agencia: «Nuviora»); y las notas de un traslado o una compra, solo con su número (así se tapan
     * las de antes: «Sale hacia…», «…vuelve a…», «Compra a <proveedor>»). Las notas de lo que el dueño movió a mano en su bodega
     * las sigue viendo (respuesta 3 del dueño), salvo la que nombre a otra agencia, otra bodega o un proveedor (un traslado
     * viejo hecho a mano, sin número): esa no viaja.
     *
     * @param  array<int, int>  $own
     * @param  array<int, string>  $names  id => nombre como lo ve esta agencia (userNames)
     * @param  array<int, string>  $foreign  lo que no debe leer (foreignNames), para revisar las notas escritas a mano
     */
    public static function movement(InventoryMovement $m, array $own, ?int $transit, array $names, array $foreign = []): array
    {
        $row = $m->attributesToArray();
        if ($m->relationLoaded('product')) {
            $row['product'] = $m->product?->toArray();
        }
        if ($m->relationLoaded('variant')) {
            $row['variant'] = $m->variant?->toArray();
        }
        foreach (['from' => $m->fromWarehouse, 'to' => $m->toWarehouse] as $end => $warehouse) {
            $id = (int) ($row["{$end}_warehouse_id"] ?? 0);
            if (!$id) {
                $row["{$end}_warehouse"] = null;
                continue;
            }
            if (in_array($id, $own, true)) {
                $row["{$end}_warehouse"] = ['id' => $id, 'name' => (string) ($warehouse?->name ?? '')];
            } elseif ($transit !== null && $id === $transit) {
                $row["{$end}_warehouse"] = ['id' => $id, 'name' => self::IN_TRANSIT];
            } else {
                $row["{$end}_warehouse_id"] = null;
                $row["{$end}_warehouse"] = ['id' => null, 'name' => self::OUR_WAREHOUSE];
            }
        }
        $userId = (int) ($row['user_id'] ?? 0);
        $name = $userId ? (string) ($names[$userId] ?? '') : null;
        $row['user'] = $userId ? ['id' => $name === self::NUVIORA ? null : $userId, 'names' => $name] : null;
        if ($name === self::NUVIORA) {
            $row['user_id'] = null;
        }
        $row['notes'] = self::movementNotes($m->reference_type, $m->reference_id ? (int) $m->reference_id : null, $m->notes);
        if ($row['notes'] !== null && self::mentionsAny((string) $row['notes'], $foreign)) {
            $row['notes'] = null;
        }

        return $row;
    }

    /** Las notas de un movimiento para la agencia: de un traslado o una compra, solo su número. */
    public static function movementNotes(?string $referenceType, ?int $referenceId, ?string $notes): ?string
    {
        return match ($referenceType) {
            InventoryTransfer::REFERENCE => "Traslado #{$referenceId}",
            InventoryPurchase::REFERENCE => "Compra #{$referenceId}",
            default => $notes,
        };
    }

    /**
     * Los nombres de las cuentas como los ve esa agencia (id => nombre): los suyos y los de los demás roles, con su nombre; los
     * de otra cuenta Agencia, «Nuviora».
     *
     * @param  array<int, int>|null  $ids  solo esas cuentas (null: todas)
     * @return array<int, string>
     */
    public static function userNames(int $agencyId, ?array $ids = null): array
    {
        $agencyRole = DB::table('roles')->where('description', 'Agencia')->value('id');

        return DB::table('users')->when($ids !== null, fn ($q) => $q->whereIn('id', $ids ?: [0]))->get(['id', 'names', 'role_id'])
            ->mapWithKeys(fn ($u) => [(int) $u->id => ((int) $u->id !== $agencyId && $agencyRole && (int) $u->role_id === (int) $agencyRole)
                ? self::NUVIORA : (string) $u->names])
            ->all();
    }

    /**
     * Los nombres que esa agencia no debe leer: los de las otras agencias, los de las bodegas que no son suyas (menos la de
     * tránsito) y los de los proveedores. Para revisar un texto libre ya guardado (la explicación de la IA de un faltante).
     *
     * @return array<int, string>
     */
    public static function foreignNames(int $agencyId): array
    {
        $agencyRole = DB::table('roles')->where('description', 'Agencia')->value('id');
        $transit = self::transitId();
        $names = [
            ...($agencyRole ? DB::table('users')->where('role_id', $agencyRole)->where('id', '<>', $agencyId)->pluck('names')->all() : []),
            ...DB::table('warehouses')->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '<>', $agencyId))
                ->when($transit, fn ($q) => $q->where('id', '<>', $transit))->pluck('name')->all(),
            ...(Schema::hasTable('suppliers') ? DB::table('suppliers')->pluck('name')->all() : []),
        ];

        return array_values(array_unique(array_filter(array_map(fn ($n) => trim((string) $n), $names), fn ($n) => mb_strlen($n) >= 3)));
    }

    /** Si el texto nombra algo ajeno a esa agencia (foreignNames), sin importar mayúsculas. */
    public static function mentionsForeign(string $text, int $agencyId): bool
    {
        return self::mentionsAny($text, self::foreignNames($agencyId));
    }

    /** Si el texto nombra alguno de esos nombres, sin importar mayúsculas. */
    public static function mentionsAny(string $text, array $names): bool
    {
        $haystack = mb_strtolower($text);
        foreach ($names as $name) {
            if (str_contains($haystack, mb_strtolower($name))) {
                return true;
            }
        }

        return false;
    }
}
