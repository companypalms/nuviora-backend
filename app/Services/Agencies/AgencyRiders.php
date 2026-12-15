<?php

namespace App\Services\Agencies;

use App\Constants\OrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\HoldRelease;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * .224 El motorizado de cada salida (dueño, 14/12/2026, aprobado con el motorizado OBLIGATORIO para la agencia: «debe ser
 * algo muy utilizable, muy fácil de entender, muy visible, que el motorizado no ha devuelto»). Los motorizados de las
 * agencias no son usuarios del sistema (deliverer_id queda vacío, hallazgo inventario-17): la agencia elige o escribe su
 * nombre al pasar un pedido a «Asignado a repartidor» o a «En ruta».
 *
 * - Se guarda en el pedido (el motorizado actual, rider_name y rider_at), en la carrera (AgencyTrips) y, al abrirse, una
 *   copia en el caso «Por devolver» (Inventory\CustodyCases::open): el que debe la pieza no cambia si después lo despacha otro.
 * - Los nombres se guardan limpios: sin espacios de más ni caracteres invisibles, y todo en minúsculas pasa a mayúscula
 *   inicial («pedro  pérez» → «Pedro Pérez»). «pedro» y «Pedro» son el mismo: se usa el que ya existe en esa agencia.
 * - La lista de la agencia: los que usó en los últimos 90 días (en sus pedidos y en sus carreras), el más reciente primero.
 *   Cada agencia ve solo los suyos. Si un pedido pasa a otra agencia, su motorizado se borra (App\Models\Order::booted).
 * - El rol Agencia no puede dejarlo vacío (422 «Elige el motorizado que lleva el pedido.»). Admin, Gerente y los demás sí:
 *   de «Asignado a repartidor» a «En ruta» sigue el mismo (revisión de la .224: también de «Novedades» o «Novedad
 *   Solucionada» si la pieza salió con él); una salida nueva sin nombre queda «Sin motorizado anotado».
 */
final class AgencyRiders
{
    /** La lista de la agencia: los motorizados de estos últimos días. */
    public const DAYS = 90;

    /** El nombre más largo que se acepta (la columna guarda hasta 80). */
    public const MAX = 60;

    public const REQUIRED = 'Elige el motorizado que lleva el pedido.';

    public const TOO_LONG = 'El nombre del motorizado es muy largo (máximo 60 letras).';

    /** Cómo se lee una pieza o un pedido sin motorizado. */
    public const NONE = 'Sin motorizado anotado';

    /** Revisión de la .224: «x», «.», «123» o «-» no dicen quién lo lleva (con apuro se usaban para salir del cuadro). */
    public const NOT_A_NAME = 'Escribe el nombre del motorizado (al menos 2 letras).';

    public const NOT_NONE = 'Escribe el nombre del motorizado que lo lleva (no «Sin motorizado anotado»).';

    /**
     * Revisión de la .224: lo que tiene de malo un nombre ya limpio (muy largo, menos de 2 letras, o «Sin motorizado
     * anotado», que en la barra se confundiría con las piezas sin nombre), o null si sirve.
     */
    public static function problem(string $name): ?string
    {
        return match (true) {
            mb_strlen($name) > self::MAX => self::TOO_LONG,
            preg_match_all('/\p{L}/u', $name) < 2 => self::NOT_A_NAME,
            self::key($name) === mb_strtolower(self::NONE) => self::NOT_NONE,
            default => null,
        };
    }

    /** El nombre limpio (sin espacios de más ni invisibles; todo en minúsculas, con mayúscula inicial), o null si no hay. */
    public static function clean(mixed $raw): ?string
    {
        if (!is_scalar($raw)) {
            return null;
        }
        $s = (string) preg_replace('/\p{Cf}+/u', '', (string) $raw);
        $s = trim((string) preg_replace('/[\s\p{Cc}]+/u', ' ', $s));
        if ($s === '') {
            return null;
        }

        return $s === mb_strtolower($s) ? mb_convert_case($s, MB_CASE_TITLE, 'UTF-8') : $s;
    }

    /** El mismo motorizado se compara sin mayúsculas ni espacios de más. */
    public static function key(string $name): string
    {
        return mb_strtolower((string) self::clean($name));
    }

    /**
     * Los motorizados que la agencia usó en los últimos 90 días (sus pedidos y sus carreras), el más reciente primero y sin
     * repetir (con la forma en que se escribió la última vez).
     *
     * @return list<string>
     */
    public function names(int $agencyId): array
    {
        $since = now()->subDays(self::DAYS);
        $rows = DB::table('agency_trips')->where('agency_id', $agencyId)->whereNotNull('rider_name')->where('trip_date', '>=', $since->toDateString())
            ->groupBy('rider_name')->selectRaw('rider_name, MAX(created_at) AS at')->get()
            ->concat(DB::table('orders')->where('agency_id', $agencyId)->whereNotNull('rider_name')->where('rider_at', '>=', $since)
                ->groupBy('rider_name')->selectRaw('rider_name, MAX(rider_at) AS at')->get());

        $best = [];
        foreach ($rows as $row) {
            $name = self::clean($row->rider_name);
            if ($name === null) {
                continue;
            }
            $at = $row->at ? Carbon::parse($row->at)->timestamp : 0;
            $k = self::key($name);
            if (!isset($best[$k]) || $at > $best[$k]['at']) {
                $best[$k] = ['name' => $name, 'at' => $at];
            }
        }
        uasort($best, fn ($a, $b) => [$b['at'], $a['name']] <=> [$a['at'], $b['name']]);

        return array_values(array_column($best, 'name'));
    }

    /** El nombre tal como ya existe en la agencia («pedro» → «Pedro»), o el limpio si es nuevo. */
    public function resolve(?int $agencyId, string $name): string
    {
        $name = (string) self::clean($name);
        if ($agencyId) {
            foreach ($this->names($agencyId) as $known) {
                if (self::key($known) === self::key($name)) {
                    return $known;
                }
            }
        }

        return $name;
    }

    /**
     * Lo que se anota en una salida (el pedido pasa de $from a $to). ['ok' => false, 'message'] si falta el nombre (la
     * agencia) o es muy largo; si no, ['ok' => true, 'set' => bool, 'name' => ?string, 'rider_id' => ?int]: set = false deja
     * el que ya tenía.
     *
     * S6 (dueño, 15/12/2026): el motorizado se elige de «Mis motorizados» ($riderId, de la lista de esa agencia) o por su nombre.
     * Con la lista encendida (AgencyRiderList::on), la agencia no saca un pedido con un nombre que no está en su lista sin
     * escribir su teléfono ($rawPhone): queda agregado (422 con rider_phone_required si falta). Los demás roles pueden seguir
     * escribiendo solo el nombre (como en la .224).
     * S7: si el motorizado tiene piezas sin devolver (y el freno está encendido), la agencia no lo saca con un pedido nuevo: 422
     * con rider_blocked, lo que tiene y cómo se destraba (Agencies\RiderBrakes).
     * Revisión de la S7 (trampa 1): $listUi es false cuando el cambio viene del panel de antes de la S6 (una pestaña abierta desde
     * antes de publicar, que no manda rider_ui ni sabe pedir el teléfono). Con él, un nombre que no está en la lista sale como
     * en la .224 (solo el nombre), en vez de quedarse trabado en «Escribe el teléfono»; el freno lo mira igual por el nombre. Al
     * recargar la página, el panel nuevo usa la lista.
     */
    public function departure(Order $order, ?User $by, mixed $raw, ?string $from, ?string $to, mixed $riderId = null, mixed $rawPhone = null, bool $listUi = true): array
    {
        if (!in_array($to, HoldRelease::STREET, true) || $from === $to) {
            return ['ok' => true, 'set' => false, 'name' => null];
        }
        $isAgency = $by?->role?->description === 'Agencia';
        $agencyId = $order->agency_id ? (int) $order->agency_id : null;
        $row = null;
        if (is_scalar($riderId) && (string) $riderId !== '' && AgencyRiderList::ready()) {
            // S6: de la lista de la agencia del pedido (nunca la de otra)
            $row = $agencyId ? app(AgencyRiderList::class)->find($agencyId, (int) $riderId) : null;
            if ($row === null) {
                return ['ok' => false, 'message' => AgencyRiderList::NOT_IN_LIST];
            }
            $name = $row->name;
        } else {
            $name = self::clean($raw);
        }
        if ($name !== null && ($problem = self::problem($name)) !== null) {
            return ['ok' => false, 'message' => $problem];
        }
        if ($name !== null && $row === null && $agencyId && AgencyRiderList::ready()) {
            $list = app(AgencyRiderList::class);
            $row = $list->findByName($agencyId, $name);
            $hasPhone = is_scalar($rawPhone) && trim((string) $rawPhone) !== '';
            if ($row === null && ($hasPhone || ($isAgency && AgencyRiderList::on() && $listUi))) {
                if (!$hasPhone) {
                    return ['ok' => false, 'message' => sprintf(AgencyRiderList::PHONE_NEEDED, $this->resolve($agencyId, $name)), 'rider_phone_required' => true];
                }
                $added = $list->add($agencyId, $this->resolve($agencyId, $name), $rawPhone, $by);
                if (!$added['ok']) {
                    return ['ok' => false, 'message' => $added['message'], 'rider_phone_required' => true];
                }
                $row = $added['rider'];
            }
        }
        if ($name !== null && $isAgency) {
            $brake = app(RiderBrakes::class)->check($order, $from, $agencyId, $row?->name ?? $this->resolve($agencyId, $name), $row);
            if ($brake !== null) {
                return ['ok' => false, 'message' => $brake['message'] . ' ' . $brake['how'], 'rider_blocked' => [
                    'rider_id' => $brake['rider_id'], 'name' => $brake['name'], 'message' => $brake['message'], 'how' => $brake['how'],
                    'short' => $brake['short'], 'can_ask' => $brake['can_ask'], 'asked' => $brake['asked'],
                ]];
            }
        }
        if ($name === null) {
            if ($isAgency) {
                return ['ok' => false, 'message' => self::REQUIRED];
            }

            // Admin o Gerente sin nombre: de «Asignado a repartidor» a «En ruta» sigue el mismo; una salida nueva queda sin nombre.
            // Revisión de la .224: de «Novedades» o «Novedad Solucionada» también sigue el mismo si la pieza salió con él
            // (CustodyCases::leftWithRider): casi siempre es el mismo motorizado que vuelve a salir. Si el pedido nunca salió
            // desde que volvió, el nombre es de una salida vieja y se borra.
            // S1: si la novedad se marcó sin salir a la calle (cuenta como salida, pero sin motorizado), el nombre es de una
            // salida vieja: se borra
            $left = in_array($from, [OrderStatus::NOVEDADES, OrderStatus::NOVEDAD_SOLUCIONADA], true) && $order->getAttribute('rider_name') !== null
                ? app(CustodyCases::class)->departure($order) : null;
            $keep = in_array($from, HoldRelease::STREET, true) || ($left !== null && !$left['skipped']);

            return ['ok' => true, 'set' => !$keep, 'name' => null];
        }

        return ['ok' => true, 'set' => true, 'name' => $row?->name ?? $this->resolve($agencyId, $name), 'rider_id' => $row ? (int) $row->id : null];
    }

    /**
     * Anota en el pedido lo que decidió departure() (antes de guardarlo). S6: también el motorizado de la lista
     * (agency_rider_id); un nombre que no está en la lista lo deja vacío.
     */
    public static function apply(Order $order, array $departure): void
    {
        if (empty($departure['set'])) {
            return;
        }
        $hasColumn = array_key_exists('agency_rider_id', $order->getAttributes());
        if ($departure['name'] === null) {
            if ($order->getAttribute('rider_name') !== null) {
                $order->rider_name = null;
                $order->rider_at = null;
            }
            if ($hasColumn && $order->getAttribute('agency_rider_id') !== null) {
                $order->agency_rider_id = null;
            }

            return;
        }
        $order->rider_name = $departure['name'];
        $order->rider_at = now();
        $riderId = $departure['rider_id'] ?? null;
        if ($riderId !== null || $hasColumn) {
            $order->agency_rider_id = $riderId;
        }
    }
}
