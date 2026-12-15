<?php

namespace App\Services\Agencies;

use App\Models\AgencyRider;
use App\Models\AgencyRiderEvent;
use App\Models\Order;
use Illuminate\Support\Carbon;

/**
 * De quién es cada salida o pieza (arreglo de la .232 (.237), motorizado sin teléfono, dueño 15/12/2026). La revisión en el navegador
 * encontró que si la agencia corrige «Pedro» a «Pedro G.» y después agrega un «Pedro» nuevo (otra persona), la misma pieza
 * quedaba cargada a los dos, porque el freno reconocía al motorizado por su nombre y por sus nombres de antes: desde que el freno
 * empezara, pararía a un inocente. Ahora cada pieza tiene UN solo motorizado:
 * - si la salida guardó la fila de «Mis motorizados» (agency_rider_id, desde la .231), es de esa fila, se llame como se llame hoy;
 * - si solo tiene el nombre (las salidas de antes de la lista, o con la lista apagada), es de la fila que tenía ese nombre en ese
 *   momento; si ninguna lo tenía entonces, de la PRIMERA que lo tuvo (la renombrada). Un motorizado nuevo con ese mismo nombre no
 *   hereda lo de antes de existir;
 * - si ninguna fila de la agencia tuvo nunca ese nombre, es de ese nombre suelto (los nombres de antes de la S6, como en la .224).
 * Todo dentro de su agencia: el mismo nombre en otra agencia es otro motorizado. Los nombres de antes de cada fila salen de sus
 * «edit» (agency_rider_events.data.name: cómo se llamaba hasta esa corrección).
 *
 * Lo usan el freno (RiderBrakes), «Mis motorizados» (AgencyRiderList: lo que debe y lo que lleva, para quitarlo), la barra de
 * la agencia (Inventory\RiderDebts) y «Por recibir» y «Piezas en la calle» (Inventory\CustodyCases: el nombre de hoy de quien la
 * tiene, y si el pedido vuelve a salir con el mismo motorizado). Se arma de una vez por agencia (dos consultas).
 * Revisión del arreglo (15/12/2026): también el cuadro «¿Qué motorizado lo lleva?» (AgencyRiderController: el que ya lo lleva,
 * por su fila), la tarjeta del tablero (OrderController y el aviso en vivo OrderUpdated: rider_label), las alarmas de robo
 * (Inventory\Watch\TheftAlarms: cada fila es un motorizado) y las líneas de Watchman y de la campanita «ya no frena».
 */
final class RiderOwners
{
    /** @var array<int, array<string, list<array{id: int, from: int, to: ?int}>>> agencia → nombre → qué fila lo tuvo y cuándo */
    private array $held = [];

    /** @var array<int, string> fila → su nombre de hoy */
    private array $names = [];

    /** @var array<int, true> las agencias ya leídas */
    private array $loaded = [];

    /** Lee de una vez las filas de estas agencias (también las quitadas: su historia sigue contando) y sus cambios de nombre. */
    public function load(array $agencyIds): self
    {
        $ids = array_values(array_diff(array_unique(array_map('intval', array_filter($agencyIds))), array_keys($this->loaded)));
        if ($ids === []) {
            return $this;
        }
        foreach ($ids as $id) {
            $this->loaded[$id] = true;
        }
        if (!AgencyRiderList::ready()) {
            return $this; // sin la lista (el código llega antes que la migración): todo por el nombre, como en la .224
        }
        $rows = AgencyRider::whereIn('agency_id', $ids)->orderBy('id')->get(['id', 'agency_id', 'name', 'created_at']);
        if ($rows->isEmpty()) {
            return $this;
        }
        $edits = AgencyRiderEvent::whereIn('agency_rider_id', $rows->pluck('id')->all())->where('kind', 'edit')->orderBy('id')
            ->get(['agency_rider_id', 'data', 'created_at'])->groupBy('agency_rider_id');
        $touched = [];
        foreach ($rows as $row) {
            $agency = (int) $row->agency_id;
            $this->names[(int) $row->id] = (string) $row->name;
            $from = self::stamp($row->created_at) ?? 0;
            // Cada «edit» con nombre dice cómo se llamaba hasta ese momento; el de «volvió a la lista» no cambia el nombre
            foreach ($edits[$row->id] ?? [] as $edit) {
                $before = is_array($edit->data) ? ($edit->data['name'] ?? null) : null;
                if (!is_string($before) || trim($before) === '') {
                    continue;
                }
                $to = max($from, self::stamp($edit->created_at) ?? $from);
                $this->hold($agency, $before, (int) $row->id, $from, $to);
                $touched[$agency] = true;
                $from = $to;
            }
            $this->hold($agency, (string) $row->name, (int) $row->id, $from, null);
            $touched[$agency] = true;
        }
        // La que lo tuvo primero va primero (con la misma hora, la fila más vieja)
        foreach (array_keys($touched) as $agency) {
            foreach ($this->held[$agency] as &$list) {
                usort($list, fn ($a, $b) => [$a['from'], $a['id']] <=> [$b['from'], $b['id']]);
            }
            unset($list);
        }

        return $this;
    }

    /**
     * La fila de «Mis motorizados» de esa salida o pieza, o null si es un nombre suelto (ninguna fila de la agencia lo tuvo nunca)
     * o no tiene motorizado. $at: cuándo salió con él (la pieza: left_at; el pedido: rider_at).
     */
    public function owner(int $agencyId, mixed $riderId, ?string $name, mixed $at = null): ?int
    {
        if ($riderId !== null && $riderId !== '' && (int) $riderId > 0) {
            return (int) $riderId; // la salida guardó la fila: manda la fila
        }
        $key = $name !== null ? AgencyRiders::key($name) : '';
        if ($key === '' || $agencyId <= 0) {
            return null;
        }
        $this->load([$agencyId]);
        $held = $this->held[$agencyId][$key] ?? [];
        if ($held === []) {
            return null;
        }
        $t = self::stamp($at);
        if ($t !== null) {
            // La que tenía ese nombre en ese momento. Revisión del arreglo (hallazgo 4): una fila quitada nunca suelta su nombre;
            // si la agencia después le pone ese nombre a otra fila («Juan» → «Pedro»), las dos lo «tienen» a la vez, y es de la
            // que lo tomó más tarde (la que sigue en la lista). Antes ganaba la quitada y el «Pedro» de hoy esquivaba el freno
            $now = null;
            foreach ($held as $h) {
                if ($h['from'] <= $t && ($h['to'] === null || $t < $h['to']) && ($now === null || $h['from'] >= $now['from'])) {
                    $now = $h;
                }
            }
            if ($now !== null) {
                return $now['id'];
            }
        }

        return $held[0]['id']; // de antes de la lista (o sin fecha): la primera que lo tuvo
    }

    /** El nombre de hoy de esa fila (null si no existe). */
    public function name(int $riderId): ?string
    {
        if (!array_key_exists($riderId, $this->names)) {
            $this->names[$riderId] = AgencyRiderList::ready() ? AgencyRider::whereKey($riderId)->value('name') : null;
        }

        return $this->names[$riderId];
    }

    /**
     * Cómo se lee quién la tiene: el nombre de hoy de su fila («Pedro G.», aunque salió como «Pedro»); si es un nombre suelto, el
     * nombre con que salió. Null: sin motorizado anotado.
     */
    public function label(int $agencyId, mixed $riderId, ?string $name, mixed $at = null): ?string
    {
        $owner = $this->owner($agencyId, $riderId, $name, $at);
        $clean = $name !== null ? AgencyRiders::clean($name) : null;

        return $owner !== null ? ($this->name($owner) ?? $clean) : $clean;
    }

    /**
     * Revisión del arreglo de la .232 (.237; hallazgo 5): el motorizado que lleva el pedido, con su nombre de HOY, para la tarjeta del
     * Kanban de la agencia («Lo lleva: Pedro G.»). orders.rider_name guarda el nombre con que salió y corregir el nombre no lo
     * cambia. Null: el pedido no tiene motorizado anotado.
     */
    public function orderLabel(Order $order): ?string
    {
        $name = $order->getAttribute('rider_name');
        if ($name === null || !$order->agency_id) {
            return $name;
        }

        return $this->label((int) $order->agency_id, $order->getAttribute('agency_rider_id'), (string) $name, $order->getAttribute('rider_at'));
    }

    /**
     * Lo mismo, agregado a lo que se manda del pedido (las listas del Kanban y el aviso en vivo): rider_label (el nombre de hoy) y
     * rider_label_at (el rider_at de la salida para la que se calculó). El panel mezcla lo que llega con lo que ya tenía: si la
     * respuesta de un cambio de estado trae otra salida sin rider_label, el de antes ya no es de esta salida y la tarjeta dice
     * rider_name (que en una salida nueva es el nombre de hoy).
     */
    public function addLabel(Order $order, array $data): array
    {
        if ($order->getAttribute('rider_name') === null) {
            return $data;
        }
        $data['rider_label'] = $this->orderLabel($order);
        $data['rider_label_at'] = $data['rider_at'] ?? null;

        return $data;
    }

    /**
     * ¿Las dos salidas son del mismo motorizado? Las dos con fila: la misma fila. Los dos nombres sueltos: el mismo nombre. Una
     * con fila y la otra suelta: no (el nombre suelto nunca fue de esa fila).
     *
     * @param  array{0: mixed, 1: ?string, 2?: mixed}  $a  [agency_rider_id, nombre, cuándo]
     * @param  array{0: mixed, 1: ?string, 2?: mixed}  $b
     */
    public function same(int $agencyId, array $a, array $b): bool
    {
        if ($a[1] === null || $b[1] === null) {
            return false;
        }
        $ownerA = $this->owner($agencyId, $a[0], $a[1], $a[2] ?? null);
        $ownerB = $this->owner($agencyId, $b[0], $b[1], $b[2] ?? null);
        if ($ownerA !== null || $ownerB !== null) {
            return $ownerA === $ownerB;
        }

        return AgencyRiders::key($a[1]) === AgencyRiders::key($b[1]);
    }

    private function hold(int $agencyId, string $name, int $riderId, int $from, ?int $to): void
    {
        $key = AgencyRiders::key($name);
        if ($key !== '') {
            $this->held[$agencyId][$key][] = ['id' => $riderId, 'from' => $from, 'to' => $to];
        }
    }

    private static function stamp(mixed $at): ?int
    {
        if ($at === null || $at === '') {
            return null;
        }
        if ($at instanceof \DateTimeInterface) {
            return $at->getTimestamp();
        }
        try {
            return Carbon::parse((string) $at)->getTimestamp();
        } catch (\Throwable) {
            return null;
        }
    }
}
