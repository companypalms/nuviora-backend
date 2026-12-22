<?php

namespace App\Services\Inventory\Watch;

use App\Constants\OrderStatus;
use App\Models\CustodyCase;
use App\Models\InventoryAuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Services\Agencies\AgencyRiders;
use App\Services\Agencies\RiderOwners;
use App\Services\Agencies\WorkingHours;
use App\Services\Business\Holidays;
use App\Services\Calendar\Calendar;
use App\Services\Inventory\CustodyCases;
use App\Services\Inventory\HoldRelease;
use App\Services\Inventory\PuntoCero;
use App\Services\Inventory\ShelfChecks;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * S8 · Las alarmas de robo (estudios/ESTUDIO-SEGURIDAD-INVENTARIO-MOTORIZADOS-14-12-2026.md, parte 4, S8). El dueño lo aprobó
 * el 15/12/2026: «Primero quiero que hagamos todo lo que acabas de decir porque me parece excelente todo lo que falta por
 * hacer. Entonces vamos a hacerlo ya»; pregunta 16, la recomendada: adelantadas de la `.239`, con la IA y con las devoluciones
 * tarde o perdidas. Lo pidió el 14/12/2026: «los motorizados de Caracas están vendiendo mi mismo producto… y dicen que el
 * cliente no quiso recibir».
 *
 * - Su propio interruptor (`negocio-8`, diseñado en trabajo/plan-graves-medianas/plan-238.md): el vigilante (.207) esperaba el
 *   punto cero, que no se hará; las alarmas que no necesitan conteos corren cada noche a las 4:30 a. m. sin él. El ajuste
 *   guarda cuándo se encendieron (vacío = apagadas). Cierre: la migración 2026_12_15_091013 las enciende al publicar (dueño,
 *   15/12/2026: «dame la versión ya con los interruptores encendidos»); el dueño las apaga o enciende en su interruptor.
 * - Del vigilante: muchos rechazos o cancelaciones después de salir por agencia (con menos de 2 semanas de «Por devolver»,
 *   contra las otras agencias de su ciudad), las devoluciones tarde o perdidas, un «Entregado» que cambió y la IA que lee al
 *   cliente («Posible entrega no reportada», con los datos personales tapados y su tope por día).
 * - Las nuevas (signals): por motorizado (los pedidos que no entrega y las piezas que no devuelve, contra los demás de su
 *   agencia y de su ciudad: la `.224` guarda quién llevaba cada salida); por agencia y producto (pedidos quietos en «Asignar a
 *   agencia», novedades sin marcar la salida, lo que no se entrega justo después de un «Llegó», un pedido que sale y sale, un
 *   «Llegó» muy rápido o fuera de horario); un «Entregado» con un pago a otra cuenta (la forma C) y el teléfono del cliente
 *   que cambió después de salir.
 * - Todo le llega al dueño en una sola tarea de «Tu día»: «Seguridad del inventario: N por decidir», con «Es real» o «Falsa
 *   alarma». **Nunca mueven stock, nunca cobran y nunca le dicen nada al cliente ni a la agencia.**
 * - Esperan la S4 («¿Te lo entregaron?»): «el cliente dice que se lo entregaron», «el motorizado no llegó» y el cliente que
 *   escribe después de cerrado el pedido (la IA ya lee lo que escribió desde la salida).
 * - Cierre (15/12/2026): usan también las piezas «Por confirmar» de la S1 (lo que no vuelve y el «Llegó» de cada una), las
 *   recepciones que la agencia contó corto (S10, también por la agencia que recibe) y la pregunta de un número (S10), que va
 *   en la línea de cada «Llegó».
 * - Revisión del cierre (las tres revisiones del 15/12/2026): el «Llegó» de una «Por confirmar» cuenta para lo que falla
 *   después desde que su pedido soltó la pieza; una pregunta que cuadró no borra un «Llegó» (pregunta 45 de los pendientes);
 *   la novedad sin salida no es un «Llegó» rápido; la re-entrega sin salida no se le carga a ningún motorizado; un pedido que
 *   sigue saliendo vuelve a avisar; la «Vista Lite» vuelve a avisar si se duplican sus novedades sin salida.
 * - Revisión (las tres revisiones del 15/12/2026): solo una fecha las enciende; la alerta abierta se pone al día y lo ya
 *   decidido no vuelve (Watchman::raiseFor); los «Llegó» rápidos, las novedades sin salida y lo que falla después de un
 *   «Llegó» se miden contra lo normal o contra las otras agencias de su ciudad; «Asignar a agencia» no cuenta los días
 *   libres; el mismo motorizado escrito distinto se suma y cuentan sus salidas sin «En ruta»; el teléfono solo si cambian
 *   sus últimos 10 dígitos; la forma C también con un capture que no deja ver la cuenta (receipt_unclear).
 */
final class TheftAlarms
{
    /** Vacío (o sin fila) = apagadas; si no, cuándo las encendió el dueño. */
    public const SETTING = 'inventory.theft_alarms';

    /**
     * Las señales del vigilante (.207) que no necesitan conteos: Watchman::signals las corre sin el punto cero. Cierre de la S8:
     * también las recepciones que llegan cortas (con la S10, cada agencia cuenta y firma lo que le llega sin el punto cero).
     */
    public const FROM_WATCH = ['post_street_returns', 'late_returns', 'delivered_changed', 'short_receipts'];

    /** La IA que lee al cliente (Watchman::conversations). */
    public const FROM_AI = 'delivered_unreported';

    /** Las nuevas de la S8, con su nombre en palabras. */
    public const KINDS = [
        'rider_returns' => 'Un motorizado con muchos pedidos sin entregar',
        'rider_unreturned' => 'Un motorizado con piezas que no vuelven',
        'stale_assign' => 'Pedidos quietos en «Asignar a agencia»',
        'novelty_no_departure' => 'Novedades sin marcar la salida',
        'fail_after_arrive' => 'No se entrega justo después de un «Llegó»',
        'many_departures' => 'Un pedido que sale y sale sin entregarse',
        'fast_arrive' => '«Llegó» muy rápido o fuera de horario',
        'receipt_other_account' => 'Entregado con un pago a otra cuenta',
        'receipt_unclear' => 'Entregas con un pago que no deja ver a qué cuenta fue', // revisión: el capture recortado
        'phone_changed' => 'El teléfono del cliente cambió después de salir',
    ];

    /** Todas las que llegan a «Seguridad del inventario». */
    public static function alarmKinds(): array
    {
        return [...self::FROM_WATCH, self::FROM_AI, ...array_keys(self::KINDS)];
    }

    // ── El interruptor ─────────────────────────────────────────────────────────────────────────────────────────────

    public static function on(): bool
    {
        return self::since() !== null;
    }

    /**
     * Cuándo las encendió el dueño, o null si están apagadas. Revisión de la S8: solo una fecha las enciende (la que guarda su
     * interruptor). «0», «off», «false», «1» o cualquier otra cosa = apagadas, y queda anotado en el registro: nada las enciende
     * sin su interruptor (o la migración que las enciende al publicar, con su fecha).
     */
    public static function since(): ?Carbon
    {
        $raw = Setting::get(self::SETTING);
        $v = is_string($raw) ? trim($raw) : '';
        if ($v !== '' && preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $v)) {
            try {
                return Carbon::parse($v);
            } catch (\Throwable) {
                // una fecha imposible («2026-13-45»): apagadas, como cualquier otro valor raro
            }
        }
        if ($raw !== null && $raw !== '' && $raw !== false) {
            Log::warning('Alarmas de robo: el ajuste ' . self::SETTING . ' no es una fecha (' . json_encode($raw) . '): quedan apagadas.');
        }

        return null;
    }

    /** Cómo están, para «Conteos de las agencias» y «Piezas en la calle». */
    public static function state(): array
    {
        $since = self::since();

        return [
            'on' => $since !== null,
            'since' => $since?->format('Y-m-d H:i:s'),
            'returns_on' => CustodyCases::enabled(),          // sin «Por devolver», las que leen lo que vuelve no encuentran nada
            'punto_cero' => PuntoCero::done(),
            'ai' => WatchAi::available(),
            'ai_daily' => (int) (Setting::get(Watchman::SETTING_AI_DAILY) ?? Watchman::AI_DAILY),
            'open' => self::openQuery()->count(),
        ];
    }

    /** El dueño las enciende o las apaga. Queda en la Auditoría. Al apagarlas, las que ya salieron siguen hasta que las marque. */
    public function set(bool $on): array
    {
        $before = ['on' => self::on(), 'since' => self::since()?->format('Y-m-d H:i:s')];
        if ($on !== $before['on']) {
            Setting::set(self::SETTING, $on ? now()->format('Y-m-d H:i:s') : '');
            InventoryAuditLog::record($on ? 'theft_alarms_on' : 'theft_alarms_off', 'setting', null, $before,
                ['on' => $on, 'since' => self::since()?->format('Y-m-d H:i:s')]);
            Calendar::forgetToday();
        }

        return self::state();
    }

    // ── Las señales nuevas de la S8 ────────────────────────────────────────────────────────────────────────────────

    /** Un motorizado se mide con al menos estas salidas en la semana… */
    public const RIDER_MIN_TRIPS = 8;

    /** …y se compara con un grupo (los demás de su agencia, de su ciudad o todos) que sume al menos estas. */
    public const RIDER_REF_TRIPS = 10;

    /** Las piezas que no vuelven se comparan con un grupo que haya tenido al menos estas por devolver en 30 días. */
    public const RIDER_REF_PIECES = 5;

    /** Revisión del cierre: una carrera que se abrió y se cerró en estos segundos o menos es la re-entrega sin salida marcada. */
    public const SAME_MOMENT_SECONDS = 5;

    /** Lo que no se entregó en una salida (agency_trips.result), en palabras. */
    private const RESULTS = ['rechazado' => ['rechazado', 'rechazados'], 'novedad' => ['en novedad', 'en novedad'],
        'cancelado' => ['cancelado', 'cancelados'], 'otro' => ['por otro motivo', 'por otro motivo']];

    /**
     * Cada noche, con las alarmas encendidas (Watchman::run). Devuelve cuántas alertas nuevas salieron. Cada señal va aparte:
     * si una falla (lo anota en el registro), las demás corren igual.
     */
    public function signals(): int
    {
        $agencies = User::whereHas('role', fn ($q) => $q->where('description', 'Agencia'))->pluck('names', 'id');
        $cities = DB::table('warehouses')->whereNotNull('user_id')->whereIn('user_id', $agencies->keys()->all())->pluck('city_id', 'user_id');
        $n = 0;
        foreach (['riderReturns', 'riderUnreturned', 'staleAssign', 'noveltyNoDeparture', 'failAfterArrive', 'manyDepartures', 'fastArrive',
            'receiptOtherAccount', 'receiptUnclear', 'phoneChanged'] as $signal) {
            try {
                $n += $this->{$signal}($agencies, $cities);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $n;
    }

    // ── Por motorizado ─────────────────────────────────────────────────────────────────────────────────────────────

    /** Sin las que volvieron sin salir con el cierre ya aprobado (AgencyTrips, «No salió»): no son una entrega fallida. */
    private static function departed(\Illuminate\Database\Query\Builder $trips): \Illuminate\Database\Query\Builder
    {
        return $trips->where(fn ($q) => $q->whereNull('result')->orWhere('result', '<>', 'no_salio'));
    }

    /**
     * Un motorizado con muchos pedidos sin entregar (el estudio, S8 punto 4): sus salidas de la semana (las carreras cerradas y
     * no anuladas, con su nombre: .224) que no terminaron en «Entregado», contra los demás de su agencia; si no hay con
     * quién, contra los de su ciudad o contra todos. El 15 % o más, y el doble del grupo o 10 puntos más. Revisión: suma las
     * salidas que no pasaron por «En ruta» (departuresWithoutRoute) y junta el mismo motorizado escrito distinto
     * (riderAliases: «Pedro» y «Pedro P.»). Revisión del arreglo de la .232 (.237): el de «Mis motorizados» va por su fila (riderGroups).
     */
    private function riderReturns(Collection $agencies, Collection $cities): int
    {
        $from = now()->subDays(7);
        $columns = ['order_id', 'agency_id', 'rider_name', 'result', 'started_at', 'closed_at'];
        if (Schema::hasColumn('agency_trips', 'agency_rider_id')) {
            $columns[] = 'agency_rider_id'; // S6: la fila de «Mis motorizados» de esa salida
        }
        $trips = self::departed(DB::table('agency_trips'))->whereNotNull('rider_name')->whereNull('voided_at')->whereNotNull('closed_at')
            ->where('trip_date', '>=', $from->toDateString())->where('started_at', '>=', $from)->orderBy('started_at')
            ->get($columns)
            // Revisión del cierre (trampa 5): la re-entrega desde «Novedad Solucionada» abre y cierra su carrera a la vez con el
            // motorizado de la salida anterior (AgencyTrips::onStatusChange): nadie dijo quién la llevó. Como en la S1 («la pieza
            // no se le carga a nadie»), no cuenta para ningún motorizado
            ->reject(fn ($t) => abs(Carbon::parse($t->started_at)->diffInSeconds(Carbon::parse($t->closed_at))) <= self::SAME_MOMENT_SECONDS)
            ->concat($this->departuresWithoutRoute($from));
        $clean = $trips->map(fn ($t) => [(int) $t->agency_id, AgencyRiders::clean($t->rider_name), $t])->filter(fn ($t) => $t[1] !== null)->values();
        [$groupOf, $owners] = self::riderGroups($clean, fn ($t) => [$t->agency_rider_id ?? null, $t->started_at ?? null]);
        $riders = [];
        foreach ($clean as $i => [$agencyId, $name, $t]) {
            [$k, $row] = $groupOf[$i];
            $riders[$k] ??= ['agency' => $agencyId, 'row' => $row, 'names' => [], 'out' => 0, 'fail' => 0, 'by' => [], 'orders' => []];
            $riders[$k]['names'][$name] = ($riders[$k]['names'][$name] ?? 0) + 1;
            $riders[$k]['out']++;
            if ($t->result !== 'entregado') {
                $result = isset(self::RESULTS[$t->result]) ? $t->result : 'otro';
                $riders[$k]['fail']++;
                $riders[$k]['by'][$result] = ($riders[$k]['by'][$result] ?? 0) + 1;
                $riders[$k]['orders'][] = [(int) $t->order_id, $result];
            }
        }
        $n = 0;
        foreach ($riders as $k => $r) {
            if ($r['out'] < self::RIDER_MIN_TRIPS) {
                continue;
            }
            $rate = $r['fail'] / $r['out'];
            $groups = $this->groups($riders, $k, $cities, 'out', 'fail');
            $ref = collect($groups)->first(fn ($g) => $g['total'] >= self::RIDER_REF_TRIPS);
            if ($ref === null || $rate < 0.15 || $rate < max(2 * $ref['rate'], $ref['rate'] + 0.10)) {
                continue;
            }
            $agency = (string) ($agencies[$r['agency']] ?? 'Una agencia');
            [$name, $also] = self::riderName($r['names'], $r['row'] !== null ? $owners->name($r['row']) : null);
            $labels = ['agency' => "los demás de {$agency}", 'city' => 'los motorizados de su ciudad', 'all' => 'los demás motorizados'];
            $lines = ["Salió {$r['out']} veces con un pedido y {$r['fail']} no se entregaron: " . $this->breakdown($r['by']) . '.'];
            if ($also !== '' && $r['row'] !== null) {
                // Revisión del arreglo de la .232 (.237): el de «Mis motorizados» salió con un nombre que la agencia después le corrigió
                $lines[] = "La agencia le corrigió el nombre en «Mis motorizados»{$also}: es el mismo motorizado.";
            } elseif ($also !== '') {
                $lines[] = "La agencia lo escribió de " . count($r['names']) . ' formas (' . implode(', ', array_map(fn ($x) => "«{$x}»", array_keys($r['names']))) . '): se suman.';
            }
            if ($groups['agency']['total'] > 0) {
                $lines[] = "Los demás motorizados de {$agency}: " . round($groups['agency']['rate'] * 100) . " % de {$groups['agency']['total']} salidas.";
            }
            if ($groups['city']['total'] > 0) {
                $lines[] = 'Los motorizados de su ciudad: ' . round($groups['city']['rate'] * 100) . " % de {$groups['city']['total']} salidas.";
            }
            if ($ref['key'] === 'all') {
                $lines[] = ($groups['agency']['total'] + $groups['city']['total'] > 0
                    ? "Los demás motorizados de {$agency} y de su ciudad tienen menos de " . self::RIDER_REF_TRIPS . ' salidas esta semana'
                    : "No hay otros motorizados de {$agency} ni de su ciudad con salidas esta semana")
                    . ': se compara con todos (' . round($ref['rate'] * 100) . " % de {$ref['total']} salidas).";
            }
            $labelsOf = $this->orderLabels(array_column($r['orders'], 0));
            foreach (array_slice($r['orders'], 0, 8) as [$orderId, $result]) {
                $lines[] = ($labelsOf[$orderId] ?? "#{$orderId}") . ' · ' . self::RESULTS[$result][0];
            }
            // revisión: la abierta se pone al día y lo ya decidido no vuelve el lunes (Watchman::raiseFor)
            $n += Watchman::raiseFor('rider_returns', 'rider_returns|' . mb_substr($k, 0, 70), array_column($r['orders'], 0), $r['agency'],
                "{$agency} · {$name}{$also}: " . round($rate * 100) . ' % de sus salidas no se entregaron esta semana (' . $labels[$ref['key']] . ': ' . round($ref['rate'] * 100) . ' %)',
                ['lines' => $lines, 'riders' => array_keys($r['names'])], min(95, 50 + (int) round(($rate - $ref['rate']) * 200)));
        }

        return $n;
    }

    /**
     * Un motorizado con piezas que no vuelven (el estudio, S8 punto 4, con la S6 de la .224): de lo que quedó «Por devolver» a su
     * nombre en 30 días, lo vencido, lo perdido, lo que «la tiene el cliente», lo descontado y lo que «Falta». Dos piezas o más,
     * y el doble de los demás de su agencia (o de su ciudad, o de todos) o 10 puntos más. Una pieza nueva pone al día la
     * abierta. Revisión: junta el mismo motorizado escrito distinto (riderAliases). Revisión del arreglo de la .232 (.237): el de «Mis
     * motorizados» va por su fila (riderGroups).
     *
     * Cierre de la S8 (con la S1, .226): también las piezas «Por confirmar» (CustodyCases::RIDER_KINDS, lo que el motorizado
     * tiene que traer): la vencida, la que «No ha vuelto» o la que el pedido soltó sin confirmar («Falta»). Como lo «a tiempo»
     * (CustodyCases::onTime), no se mide lo que se entregó, «Nunca salió» ni la misma salida del mismo motorizado.
     */
    private function riderUnreturned(Collection $agencies, Collection $cities): int
    {
        $cases = CustodyCase::whereIn('kind', CustodyCases::RIDER_KINDS)->whereNotNull('rider_name')->whereNotNull('agency_id')
            ->where('created_at', '>=', now()->subDays(30))->orderBy('id')->get()
            ->reject(fn (CustodyCase $c) => in_array($c->status, ['delivered', 'never_left'], true) || $c->owed_closed_how === 'same_rider');
        $clean = $cases->map(fn ($c) => [(int) $c->agency_id, AgencyRiders::clean($c->rider_name), $c])->filter(fn ($c) => $c[1] !== null)->values();
        [$groupOf, $owners] = self::riderGroups($clean, fn (CustodyCase $c) => [$c->getAttribute('agency_rider_id'), $c->left_at ?? $c->created_at]);
        $riders = [];
        foreach ($clean as $i => [$agencyId, $name, $c]) {
            [$k, $row] = $groupOf[$i];
            $riders[$k] ??= ['agency' => $agencyId, 'row' => $row, 'names' => [], 'pieces' => 0, 'lost' => 0, 'cases' => []];
            $riders[$k]['names'][$name] = ($riders[$k]['names'][$name] ?? 0) + 1;
            $riders[$k]['pieces'] += (int) $c->quantity;
            $lost = self::unreturned($c);
            if ($lost > 0) {
                $riders[$k]['lost'] += $lost;
                $riders[$k]['cases'][] = $c;
            }
        }
        $n = 0;
        $custody = app(CustodyCases::class);
        foreach ($riders as $k => $r) {
            if ($r['lost'] < 2 || $r['pieces'] === 0) {
                continue;
            }
            $rate = $r['lost'] / $r['pieces'];
            $groups = $this->groups($riders, $k, $cities, 'pieces', 'lost');
            $ref = collect($groups)->first(fn ($g) => $g['total'] >= self::RIDER_REF_PIECES);
            $refRate = $ref['rate'] ?? 0.0;
            if ($rate < max(2 * $refRate, $refRate + 0.10)) {
                continue;
            }
            $agency = (string) ($agencies[$r['agency']] ?? 'Una agencia');
            [$name, $also] = self::riderName($r['names'], $r['row'] !== null ? $owners->name($r['row']) : null);
            $labels = ['agency' => "los demás de {$agency}", 'city' => 'los motorizados de su ciudad', 'all' => 'los demás motorizados'];
            $labelsOf = $this->orderLabels(array_map(fn ($c) => (int) $c->order_id, $r['cases']));
            $lines = array_map(fn (CustodyCase $c) => ($labelsOf[(int) $c->order_id] ?? "#{$c->order_id}") . ' · ' . $custody->pieceLabel((int) $c->product_id, $c->variant_id)
                . ' · ' . self::unreturnedText($c) . ($also !== '' ? " · a nombre de «{$c->rider_name}»" : ''), array_slice($r['cases'], 0, 10));
            // revisión: una pieza nueva pone al día la alerta abierta (antes abría otra con las mismas piezas)
            $n += Watchman::raiseFor('rider_unreturned', 'rider_unreturned|' . mb_substr($k, 0, 70), array_map(fn (CustodyCase $c) => (int) $c->id, $r['cases']), $r['agency'],
                "{$agency} · {$name}{$also}: {$r['lost']} de {$r['pieces']} piezas no volvieron en 30 días"
                . ($ref ? ' (' . $labels[$ref['key']] . ": {$ref['bad']} de {$ref['total']})" : ''),
                ['lines' => $lines, 'riders' => array_keys($r['names'])], min(95, 60 + 10 * $r['lost']));
        }

        return $n;
    }

    /**
     * Revisión (trampa, 15/12/2026): la carrera se abre solo en «En ruta», pero la agencia puede pasar un pedido de «Asignado a
     * repartidor» directo a «Novedades»: el motorizado salió y esa salida no contaba. Cada una, con el motorizado que tenía el
     * pedido en ese momento (el último cambio de motorizado del historial antes de esa hora; si no hay, el del pedido si ya
     * estaba anotado).
     *
     * @return Collection<int, object{order_id: int, agency_id: int, rider_name: ?string, result: string}>
     */
    private function departuresWithoutRoute(Carbon $from): Collection
    {
        $assigned = $this->statusId(OrderStatus::ASIGNADO_A_REPARTIDOR);
        if (!$assigned) {
            return collect();
        }
        $skip = DB::table('statuses')->whereIn('description', [OrderStatus::EN_RUTA, OrderStatus::ASIGNADO_A_REPARTIDOR, OrderStatus::ASIGNAR_A_AGENCIA,
            OrderStatus::ASIGNAR_REPARTIDOR, OrderStatus::ENTREGADO])->pluck('id')->all();
        $statuses = DB::table('statuses')->pluck('description', 'id');
        $logs = DB::table('order_tracking_comprehensive_logs as l')->join('orders as o', 'o.id', '=', 'l.order_id')
            ->where('l.from_status_id', $assigned)->whereNotIn('l.to_status_id', $skip ?: [0])->where('l.created_at', '>=', $from)->whereNotNull('o.agency_id')
            ->orderBy('l.created_at')->get(['l.order_id', 'l.to_status_id', 'l.created_at', 'o.agency_id', 'o.rider_name', 'o.rider_at']);
        if ($logs->isEmpty()) {
            return collect();
        }
        $changes = DB::table('order_activity_logs')->whereIn('order_id', $logs->pluck('order_id')->unique()->all())->where('action', 'updated')
            ->where('properties', 'like', '%rider_name%')->orderBy('created_at')->orderBy('id')->get(['order_id', 'properties', 'created_at'])->groupBy('order_id');
        $results = [OrderStatus::NOVEDADES => 'novedad', OrderStatus::RECHAZADO => 'rechazado', OrderStatus::CANCELADO => 'cancelado'];

        return $logs->map(function ($l) use ($changes, $statuses, $results) {
            $at = Carbon::parse($l->created_at);
            $rider = null;
            $found = false;
            foreach ($changes[$l->order_id] ?? [] as $c) {
                if (Carbon::parse($c->created_at)->gt($at)) {
                    break;
                }
                $props = json_decode((string) $c->properties, true) ?: [];
                if (array_key_exists('rider_name', $props)) {
                    $rider = is_array($props['rider_name']) ? ($props['rider_name']['new'] ?? null) : $props['rider_name'];
                    $found = true;
                }
            }
            if (!$found && $l->rider_at !== null && Carbon::parse($l->rider_at)->lte($at)) {
                $rider = $l->rider_name;
            }

            return (object) ['order_id' => (int) $l->order_id, 'agency_id' => (int) $l->agency_id, 'rider_name' => $rider,
                'result' => $results[$statuses[$l->to_status_id] ?? ''] ?? 'otro',
                'started_at' => $l->created_at]; // revisión del arreglo de la .232 (.237): cuándo salió (de quién era ese nombre entonces)
        })->values();
    }

    /**
     * Revisión (trampa, 15/12/2026): el nombre del motorizado se escribe a mano, y «Pedro» y «Pedro P.» contaban como dos (con
     * 7 salidas cada uno no llegaban al mínimo). En cada agencia se juntan los nombres que son el mismo escrito de otra forma:
     * el mismo primer nombre y lo demás que empieza igual («Pedro», «Pedro P.», «pedro pérez»; sin mayúsculas ni acentos).
     * Un nombre corto que puede ser de dos («Pedro» con «Pedro Pérez» y «Pedro Gómez») queda solo.
     *
     * @param  array<int, list<string>>  $byAgency  agencia => nombres limpios
     * @return array<string, string>  "agencia|nombre" => "agencia|clave del grupo"
     */
    private static function riderAliases(array $byAgency): array
    {
        $out = [];
        foreach ($byAgency as $agencyId => $names) {
            $names = array_values(array_unique($names));
            $words = [];
            foreach ($names as $name) {
                $words[$name] = preg_split('/\s+/u', trim((string) preg_replace('/[^\p{L}]+/u', ' ', self::fold($name))), -1, PREG_SPLIT_NO_EMPTY) ?: [self::fold($name)];
            }
            usort($names, fn ($a, $b) => [count($words[$b]), mb_strlen($b), $a] <=> [count($words[$a]), mb_strlen($a), $b]);
            $same = function (array $a, array $b): bool {
                if ($a[0] !== $b[0]) {
                    return false;
                }
                for ($i = 1; $i < min(count($a), count($b)); $i++) {
                    if (!str_starts_with($a[$i], $b[$i]) && !str_starts_with($b[$i], $a[$i])) {
                        return false;
                    }
                }

                return true;
            };
            $reps = []; // la clave de cada grupo => las palabras del nombre más largo
            foreach ($names as $name) {
                $match = array_keys(array_filter($reps, fn ($rep) => $same($rep, $words[$name])));
                $key = count($match) === 1 ? $match[0] : implode(' ', $words[$name]);
                $reps[$key] ??= $words[$name];
                $out["{$agencyId}|{$name}"] = "{$agencyId}|{$key}";
            }
        }

        return $out;
    }

    /**
     * Revisión del arreglo de la .232 (.237; hallazgo 6, motorizado renombrado; dueño, 15/12/2026: cada pieza tiene UN solo motorizado):
     * de qué motorizado es cada salida o pieza. La de una fila de «Mis motorizados» (Agencies\RiderOwners: la fila que guardó la
     * salida, o la que tenía ese nombre entonces) va con su fila: dos filas nunca se juntan. Antes «Pedro G.» (que se llamaba
     * «Pedro») y el «Pedro» nuevo que la agencia agregó después se sumaban por el nombre, y la alarma le cargaba al uno lo del
     * otro. Los nombres sueltos (sin fila: los de antes de la lista) se juntan entre ellos como antes (riderAliases).
     *
     * @param  Collection<int, array{0: int, 1: string, 2: object}>  $clean  [agencia, nombre limpio, la salida o la pieza]
     * @param  \Closure(object): array{0: mixed, 1: mixed}  $of  [la fila guardada, cuándo salió]
     * @return array{0: array<int, array{0: string, 1: ?int}>, 1: RiderOwners}  por cada una: [la clave del grupo, la fila o null]
     */
    private static function riderGroups(Collection $clean, \Closure $of): array
    {
        $owners = (new RiderOwners())->load($clean->pluck(0)->unique()->values()->all());
        $rows = $clean->map(function (array $e) use ($owners, $of) {
            [$riderId, $at] = $of($e[2]);

            return $owners->owner($e[0], $riderId, $e[1], $at);
        });
        $loose = $clean->filter(fn (array $e, int $i) => $rows[$i] === null);
        $aliases = self::riderAliases($loose->groupBy(0)->map(fn ($g) => $g->pluck(1)->all())->all());
        $out = [];
        foreach ($clean as $i => [$agencyId, $name]) {
            $out[$i] = $rows[$i] !== null ? ["{$agencyId}|id:{$rows[$i]}", $rows[$i]] : [$aliases["{$agencyId}|{$name}"], null];
        }

        return [$out, $owners];
    }

    /**
     * El nombre con que se muestra un motorizado (el que más se usó; si empatan, el más largo) y « (también «…»)» con las
     * otras formas en que se escribió. Revisión del arreglo de la .232 (.237): el de «Mis motorizados» ($current), con su nombre de
     * hoy y « (antes «…»)» con los nombres que tenía cuando salió (su fila los tuvo: no son otra forma de escribirlo, y
     * «también «Pedro»» se leía como si sumara al «Pedro» nuevo).
     *
     * @param  array<string, int>  $names
     * @return array{0: string, 1: string}
     */
    private static function riderName(array $names, ?string $current = null): array
    {
        if ($current !== null) {
            $before = array_values(array_filter(array_keys($names), fn ($n) => AgencyRiders::key((string) $n) !== AgencyRiders::key($current)));

            return [$current, $before ? ' (antes «' . implode('», «', $before) . '»)' : ''];
        }
        $list = array_keys($names);
        usort($list, fn ($a, $b) => [$names[$b], mb_strlen($b)] <=> [$names[$a], mb_strlen($a)]);
        $others = array_slice($list, 1);

        return [$list[0], $others ? ' (también «' . implode('», «', $others) . '»)' : ''];
    }

    /** Sin mayúsculas ni acentos («Pérez» → «perez»), para comparar nombres. */
    public static function fold(string $text): string
    {
        return strtr(mb_strtolower($text), ['á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e', 'í' => 'i', 'ì' => 'i',
            'ï' => 'i', 'î' => 'i', 'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o', 'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u', 'ñ' => 'n', 'ç' => 'c']);
    }

    // ── Por agencia y producto (el estudio, S8 punto 8) ───────────────────────────────────────────────────────────────

    /**
     * Pedidos con más de 24 horas en «Asignar a agencia» sin marcar la salida (sin las encomiendas): la pieza está apartada
     * para ese pedido y nadie dice dónde está (el estudio, parte 3, paso 13). Revisión: las 24 horas no cuentan los días que
     * la agencia no trabaja según su horario por día (lo del sábado no avisa el lunes si el domingo descansa); los feriados el
     * sistema no los conoce. Uno nuevo pone al día la alerta abierta.
     */
    private function staleAssign(Collection $agencies): int
    {
        $assign = $this->statusId(OrderStatus::ASIGNAR_A_AGENCIA);
        $orders = DB::table('orders')->where('status_id', $assign)->whereNotNull('agency_id')
            ->where(fn ($q) => $q->whereNull('courier_shipment')->orWhere('courier_shipment', false))->get(['id', 'agency_id']);
        if ($orders->isEmpty()) {
            return 0;
        }
        $entered = DB::table('order_tracking_comprehensive_logs')->whereIn('order_id', $orders->pluck('id')->all())->where('to_status_id', $assign)
            ->groupBy('order_id')->selectRaw('order_id, MAX(created_at) AS at')->pluck('at', 'order_id')->map(fn ($at) => Carbon::parse($at));
        $weeks = User::whereIn('id', $orders->pluck('agency_id')->unique()->all())->get()->mapWithKeys(fn (User $a) => [(int) $a->id => WorkingHours::weekSchedule($a)]);
        $stale = $orders->filter(fn ($o) => isset($entered[$o->id]) && self::hoursWithoutRestDays($entered[$o->id], $weeks[(int) $o->agency_id] ?? null) > 24)
            ->sortBy(fn ($o) => $entered[$o->id]->timestamp);
        $n = 0;
        foreach ($stale->groupBy('agency_id') as $agencyId => $group) {
            $ids = $group->pluck('id')->map(fn ($id) => (int) $id)->all();
            $labels = $this->orderLabels($ids);
            $products = $this->productsOf($ids);
            $count = count($ids);
            $agency = (string) ($agencies[$agencyId] ?? 'Una agencia');
            $lines = array_map(fn (int $id) => ($labels[$id] ?? "#{$id}") . ' · ' . ($products[$id] ?? 'sin producto') . ' · desde el ' . self::at($entered[$id]), array_slice($ids, 0, 10));
            $week = $weeks[(int) $agencyId] ?? null;
            $lines[] = is_array($week) && in_array(null, $week, true) ? "Sin contar los días que {$agency} no trabaja." : null;
            $lines[] = 'Está apartada para ese pedido: pregúntale a la agencia dónde está.';
            $n += Watchman::raiseFor('stale_assign', "stale_assign|{$agencyId}", $ids, (int) $agencyId, // revisión: sin repetir los mismos pedidos
                "{$agency}: " . ($count === 1 ? '1 pedido lleva' : "{$count} pedidos llevan") . ' más de 24 horas en «Asignar a agencia» sin marcar la salida',
                ['lines' => $lines], 55 + min(30, 5 * $count));
        }

        return $n;
    }

    /**
     * Revisión: las horas desde $from hasta ahora sin contar los días que la agencia no trabaja según su horario por día ($week
     * de WorkingHours::weekSchedule; null = trabaja todos los días). En la hora de Venezuela. n8n-6 (dueño, 15/12/2026: «No voy
     * a trabajar ninguno de los 4 días de los feriados que tocan»): los feriados tampoco cuentan (inventario, pregunta 49).
     */
    private static function hoursWithoutRestDays(Carbon $from, ?array $week): float
    {
        $tz = config('app.timezone');
        $cursor = $from->copy()->setTimezone($tz);
        $end = now()->setTimezone($tz);
        $holidays = Holidays::dates();
        $hours = 0.0;
        while ($cursor->lt($end)) {
            $next = $cursor->copy()->addDay()->startOfDay();
            $next = $next->gt($end) ? $end->copy() : $next;
            if (($week === null || ($week[$cursor->dayOfWeekIso] ?? null) !== null) && !in_array($cursor->toDateString(), $holidays, true)) {
                $hours += abs($cursor->diffInSeconds($next)) / 3600;
            }
            $cursor = $next;
        }

        return $hours;
    }

    /**
     * Novedades sin marcar la salida: pedidos que pasaron de «Asignar a agencia» a «Novedades» directo. Así no queda qué
     * motorizado llevaba el pedido ni cuándo salió. Revisión (las tres revisiones del 15/12/2026):
     * - Llamar al cliente antes de despachar es normal en algunas agencias: cuenta lo que pesan en sus novedades de la semana
     *   (3 o más) contra las otras agencias de su ciudad con 10 novedades o más (o todas): el doble o 20 puntos más. Sin con
     *   quién comparar, la mitad o más.
     * - Una agencia con la «Vista Lite» no tiene «Asignado a repartidor» ni «En ruta»: no puede marcar la salida (pregunta 37
     *   de trabajo/PENDIENTES.md). Avisa una vez que es por eso, y ya decidido no vuelve cada semana.
     */
    private function noveltyNoDeparture(Collection $agencies, Collection $cities): int
    {
        $assign = $this->statusId(OrderStatus::ASIGNAR_A_AGENCIA);
        $logs = DB::table('order_tracking_comprehensive_logs as l')->join('orders as o', 'o.id', '=', 'l.order_id')
            ->where('l.to_status_id', $this->statusId(OrderStatus::NOVEDADES))->where('l.created_at', '>=', now()->subDays(7))->whereNotNull('o.agency_id')
            ->orderBy('l.created_at')->get(['l.order_id', 'l.from_status_id', 'l.user_id', 'l.created_at', 'o.agency_id']);
        if ($logs->isEmpty()) {
            return 0;
        }
        $lite = rescue(fn () => User::whereIn('id', $logs->pluck('agency_id')->unique()->all())->where('is_lite_view', true)->pluck('id')->map(fn ($id) => (int) $id)->all(), [], false);
        $per = [];
        foreach ($logs->groupBy('agency_id') as $agencyId => $group) {
            $none = $group->where('from_status_id', $assign)->unique('order_id')->values();
            $per[(int) $agencyId] = ['total' => $group->unique('order_id')->count(), 'none' => $none->count(), 'logs' => $none, 'lite' => in_array((int) $agencyId, $lite, true)];
        }
        $compare = array_filter($per, fn ($r) => !$r['lite']); // las de la «Vista Lite» no cuentan para lo normal
        $users = User::whereIn('id', $logs->pluck('user_id')->filter()->unique()->all())->pluck('names', 'id');
        $n = 0;
        foreach ($per as $agencyId => $r) {
            if ($r['none'] < 3) {
                continue;
            }
            $ref = $r['lite'] ? null : self::agencyRef($compare, $cities, $agencyId, 'total', 'none', 10);
            $share = $r['none'] / $r['total'];
            if (!$r['lite'] && $share < ($ref ? max(2 * $ref['rate'], $ref['rate'] + 0.20) : 0.5)) {
                continue;
            }
            $agency = (string) ($agencies[$agencyId] ?? 'Una agencia');
            $ids = $r['logs']->pluck('order_id')->map(fn ($id) => (int) $id)->all();
            $labels = $this->orderLabels($ids);
            $products = $this->productsOf($ids);
            $lines = $r['logs']->take(10)->map(fn ($l) => ($labels[(int) $l->order_id] ?? "#{$l->order_id}") . ' · ' . ($products[(int) $l->order_id] ?? 'sin producto')
                . ' · lo marcó ' . ($users[$l->user_id] ?? 'alguien') . ' el ' . self::at(Carbon::parse($l->created_at)))->all();
            if ($r['lite']) {
                $lines[] = 'Con la «Vista Lite» no tiene «Asignado a repartidor» ni «En ruta»: no puede marcar la salida. Apagarla es la pregunta 37 de tus pendientes.';
                // Revisión del cierre (trampa 8): ya decidida no vuelve cada semana, pero sí si se duplican (de 3 a 5 es el nivel 1,
                // de 6 a 11 el 2, de 12 a 23 el 3…): el nivel va como lo que sigue la alerta (Watchman::raiseFor)
                $n += Watchman::raiseFor('novelty_no_departure', "novelty_no_departure|{$agencyId}|lite", [self::doublingLevel($r['none'], 3)], $agencyId,
                    "{$agency} tiene la «Vista Lite»: {$r['none']} de sus {$r['total']} novedades de esta semana no dicen si el pedido salió ni con qué motorizado",
                    ['lines' => $lines], 55);
                continue;
            }
            $lines[] = $ref ? ($ref['key'] === 'city' ? 'En las otras agencias de su ciudad' : 'En las otras agencias') . ": {$ref['bad']} de {$ref['total']}."
                : 'No hay otras agencias con suficientes novedades para comparar.';
            $lines[] = 'Así no queda qué motorizado llevaba el pedido ni cuándo salió: pregúntale a la agencia.';
            $n += Watchman::raiseFor('novelty_no_departure', "novelty_no_departure|{$agencyId}", $ids, $agencyId,
                "{$agency}: {$r['none']} de sus {$r['total']} pedidos que pasaron a «Novedades» esta semana no marcaron la salida",
                ['lines' => $lines], min(90, 60 + (int) round(($share - ($ref['rate'] ?? 0)) * 50)));
        }

        return $n;
    }

    /** Revisión del cierre: cuántas veces se duplicó $n desde $min (de $min a 2×$min−1 es el 1, hasta 4×$min−1 el 2…). */
    private static function doublingLevel(int $n, int $min): int
    {
        $level = 1;
        while ($n >= 2 * $min) {
            $n = intdiv($n, 2);
            $level++;
        }

        return $level;
    }

    /**
     * Lo que no se entrega justo después de un «Llegó» (el estudio: «la agencia cómplice que toca «Llegó» sin la pieza»).
     * Revisión (las tres revisiones del 15/12/2026): por cada «Llegó» que tocó la agencia, mira solo el primer pedido de ese
     * mismo producto y talla que la agencia intentó entregar en las 48 horas siguientes (el que usa esa pieza): una salida
     * con el motorizado o una novedad sin salir (sin la pieza, el pedido ni sale). Avisa si 2 o más de esos primeros pedidos
     * no se entregaron y son muchos más de lo normal de ese producto en esa agencia (sus salidas de 30 días fuera de esas
     * ventanas; con menos de 10, las de toda la agencia): el doble o 20 puntos más. Sin con qué comparar, la mitad o más.
     * Revisión del cierre: el «Llegó» de una «Por confirmar» cuenta desde que su pedido soltó la pieza (holdsBackToSale), y un
     * «Llegó» cuya pregunta de un número cuadró cuenta igual (lo dice su línea).
     */
    private function failAfterArrive(Collection $agencies): int
    {
        // Los «Llegó» de «Por devolver» de la semana: la pieza vuelve a la venta en ese momento ('at')
        $arrived = CustodyCase::whereIn('kind', CustodyCases::RETURN_KINDS)->where('status', 'returned')->whereNotNull('confirmed_at')
            ->where('confirmed_at', '>=', now()->subDays(7))->whereColumn('confirmed_by', 'agency_id')->orderBy('confirmed_at')->get()
            ->map(fn (CustodyCase $c) => ['case' => $c, 'at' => $c->confirmed_at->copy(), 'sale' => false]);
        // Revisión del cierre (fidelidad 2, regresiones 3): el «Llegó» de una «Por confirmar» (S1) deja la pieza apartada para su
        // mismo pedido, así que el siguiente pedido no la usa. Vuelve a la venta cuando ese pedido se cancela, se rechaza o vuelve
        // a ventas sin haber salido otra vez: la ventana empieza ahí (holdsBackToSale)
        $arrived = $arrived->concat($this->holdsBackToSale())->sortBy(fn ($a) => $a['at']->timestamp)->values();
        if ($arrived->isEmpty()) {
            return 0;
        }
        // Cierre de la S8 (con la S10): lo que dijo la pregunta de un número. Revisión del cierre (trampa 2): que cuadre no prueba
        // que la pieza volvió (la agencia puede mirar el número en «Inventario» antes de tocar «Llegó»: pregunta 45 de tus
        // pendientes), y que el pedido siguiente falle lo contradice: cuenta igual, y la línea dice que cuadró
        $checks = $this->shelfChecks($arrived->pluck('case'));
        $agencyIds = $arrived->map(fn ($a) => (int) $a['case']->agency_id)->unique()->values()->all();
        $from30 = now()->subDays(30);
        // Las salidas de esas agencias en 30 días (para lo normal y para los intentos) y las novedades sin salir de la semana
        $trips = self::departed(DB::table('agency_trips'))->whereNull('voided_at')->whereNotNull('closed_at')->whereIn('agency_id', $agencyIds)
            ->where('started_at', '>=', $from30)->orderBy('started_at')->get(['id', 'order_id', 'agency_id', 'started_at', 'result']);
        $novelties = DB::table('order_tracking_comprehensive_logs as l')->join('orders as o', 'o.id', '=', 'l.order_id')
            ->where('l.from_status_id', $this->statusId(OrderStatus::ASIGNAR_A_AGENCIA))->where('l.to_status_id', $this->statusId(OrderStatus::NOVEDADES))
            ->whereIn('o.agency_id', $agencyIds)->where('l.created_at', '>=', $arrived->first()['at'])
            ->get(['l.order_id', 'o.agency_id', 'l.created_at']);
        $attempts = collect();
        foreach ($trips as $t) {
            $attempts->push(['key' => "t{$t->id}", 'order' => (int) $t->order_id, 'agency' => (int) $t->agency_id, 'at' => Carbon::parse($t->started_at),
                'failed' => $t->result !== 'entregado', 'text' => 'salió el %s y no se entregó (' . (self::RESULTS[$t->result][0] ?? $t->result) . ')']);
        }
        foreach ($novelties as $l) {
            $attempts->push(['key' => "n{$l->order_id}", 'order' => (int) $l->order_id, 'agency' => (int) $l->agency_id, 'at' => Carbon::parse($l->created_at),
                'failed' => true, 'text' => 'pasó a «Novedades» sin salir el %s', 'novelty' => true]);
        }
        $attempts = $attempts->sortBy(fn ($a) => $a['at']->timestamp)->values();
        $lines = DB::table('order_products')->whereIn('order_id', $attempts->pluck('order')->unique()->all() ?: [0])->get(['order_id', 'product_id', 'variant_id'])
            ->groupBy('order_id')->map(fn ($rows) => $rows->map(fn ($r) => (int) $r->product_id . '|' . (int) $r->variant_id)->unique()->all());
        $has = fn (int $order, int $product, ?int $variant) => in_array($product . '|' . (int) $variant, $lines[$order] ?? [], true);
        $hasProduct = fn (int $order, int $product) => collect($lines[$order] ?? [])->contains(fn ($k) => str_starts_with($k, "{$product}|"));

        // El primer intento de ese producto y talla después de cada «Llegó» (cada intento se usa una vez)
        $groups = [];
        $used = [];
        $windows = [];
        foreach ($arrived as $arrival) {
            $case = $arrival['case'];
            $from = $arrival['at'];
            $until = $from->copy()->addHours(48);
            $windows[] = [(int) $case->agency_id, (int) $case->product_id, $from, $until];
            $first = $attempts->first(fn ($a) => $a['agency'] === (int) $case->agency_id && $a['order'] !== (int) $case->order_id && !isset($used[$a['key']])
                && $a['at']->gt($from) && $a['at']->lte($until) && $has($a['order'], (int) $case->product_id, $case->variant_id ? (int) $case->variant_id : null));
            if ($first === null) {
                continue;
            }
            $used[$first['key']] = true;
            $k = "{$case->agency_id}|{$case->product_id}|" . (int) $case->variant_id;
            $groups[$k] ??= ['agency' => (int) $case->agency_id, 'product' => (int) $case->product_id, 'variant' => $case->variant_id ? (int) $case->variant_id : null,
                'total' => 0, 'failed' => []];
            $groups[$k]['total']++;
            if ($first['failed']) {
                $groups[$k]['failed'][] = ['case' => $case, 'sale' => $arrival['sale'] ? $from : null, 'attempt' => $first];
            }
        }
        $inWindow = fn (array $a, int $product) => collect($windows)->contains(fn ($w) => $w[0] === $a['agency'] && $w[1] === $product && $a['at']->gt($w[2]) && $a['at']->lte($w[3]));

        $custody = app(CustodyCases::class);
        $n = 0;
        foreach ($groups as $g) {
            if (count($g['failed']) < 2) {
                continue;
            }
            $agency = (string) ($agencies[$g['agency']] ?? 'Una agencia');
            $product = $custody->pieceLabel($g['product'], $g['variant']);
            // Lo normal: las salidas de 30 días de ese producto en esa agencia, fuera de las ventanas de 48 horas; si son menos de 10, las de toda la agencia
            $normal = $attempts->filter(fn ($a) => $a['agency'] === $g['agency'] && empty($a['novelty']) && $hasProduct($a['order'], $g['product']) && !$inWindow($a, $g['product']));
            $normalOf = $product;
            if ($normal->count() < 10) {
                $normal = $attempts->filter(fn ($a) => $a['agency'] === $g['agency'] && empty($a['novelty']));
                $normalOf = 'todos sus productos';
            }
            $base = $normal->count() >= 10 ? $normal->where('failed', true)->count() / $normal->count() : null;
            $share = count($g['failed']) / $g['total'];
            if ($share < ($base !== null ? max(2 * $base, $base + 0.20) : 0.5)) {
                continue;
            }
            $orderIds = array_map(fn ($f) => $f['attempt']['order'], $g['failed']);
            $labels = $this->orderLabels([...$orderIds, ...array_map(fn ($f) => (int) $f['case']->order_id, $g['failed'])]);
            $lines = array_map(fn ($f) => '«Llegó» de ' . ($labels[(int) $f['case']->order_id] ?? '#' . $f['case']->order_id) . ' el ' . self::at($f['case']->confirmed_at)
                . (isset(self::CHECK_TEXT[$checks[(int) $f['case']->id] ?? '']) ? ' (' . self::CHECK_TEXT[$checks[(int) $f['case']->id]] . ')' : '') // con la S10
                . ($f['sale'] ? ', volvió a la venta el ' . self::at($f['sale']) : '') // revisión del cierre: la «Por confirmar»
                . ' → ' . ($labels[$f['attempt']['order']] ?? '#' . $f['attempt']['order']) . ' ' . sprintf($f['attempt']['text'], self::at($f['attempt']['at'])),
                array_slice($g['failed'], 0, 8));
            $lines[] = $base !== null ? "Lo normal de {$normalOf} en {$agency}: " . round($base * 100) . " % sin entregar ({$normal->count()} salidas en 30 días)."
                : "Todavía no hay 10 salidas de {$agency} en 30 días para saber lo normal.";
            $lines[] = "Puede que la pieza nunca haya vuelto: pídele a {$agency} un conteo corto de {$product}.";
            $n += Watchman::raiseFor('fail_after_arrive', "fail_after_arrive|{$g['agency']}|{$g['product']}|" . (int) $g['variant'], $orderIds, $g['agency'],
                "{$agency} · {$product}: " . count($g['failed']) . " de {$g['total']} pedidos que salieron justo después de un «Llegó» no se entregaron",
                ['lines' => $lines], 70, $g['product']);
        }

        return $n;
    }

    /**
     * Revisión del cierre (fidelidad 2, regresiones 3): los «Llegó» de «Por confirmar» (S1) que tocó la agencia cuya pieza volvió
     * a la venta esta semana: el pedido se canceló, se rechazó o volvió a ventas (OrderStatus::RETURN_STATUSES) sin volver a
     * salir ni entregarse antes (si salió o se entregó, la usó él). 'at' = ese momento. Sin la novedad sin salida (la pieza no
     * salió, o la agencia no lo marcó: eso ya es «Novedades sin marcar la salida») ni «Sí, está aquí» (se responde al despachar).
     *
     * @return Collection<int, array{case: CustodyCase, at: Carbon, sale: bool}>
     */
    private function holdsBackToSale(): Collection
    {
        $holds = CustodyCase::where('kind', CustodyCases::HOLD)->where('status', 'returned')->whereNotNull('confirmed_at')
            ->where('confirmed_at', '>=', now()->subDays(30))->whereColumn('confirmed_by', 'agency_id')->orderBy('confirmed_at')->get()
            ->reject(fn (CustodyCase $c) => CustodyCases::skipped($c) || self::answeredHere($c))->values();
        if ($holds->isEmpty()) {
            return collect();
        }
        $back = DB::table('statuses')->whereIn('description', OrderStatus::RETURN_STATUSES)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $used = DB::table('statuses')->whereIn('description', [...HoldRelease::STREET, OrderStatus::ENTREGADO])->pluck('id')->map(fn ($id) => (int) $id)->all();
        $logs = DB::table('order_tracking_comprehensive_logs')->whereIn('order_id', $holds->pluck('order_id')->unique()->all())
            ->whereIn('to_status_id', [...$back, ...$used] ?: [0])->where('created_at', '>=', $holds->first()->confirmed_at)
            ->orderBy('created_at')->orderBy('id')->get(['order_id', 'to_status_id', 'created_at'])->groupBy('order_id');
        $week = now()->subDays(7);

        return $holds->map(function (CustodyCase $c) use ($logs, $back, $week) {
            $next = collect($logs[$c->order_id] ?? [])->first(fn ($l) => Carbon::parse($l->created_at)->gte($c->confirmed_at));
            if ($next === null || !in_array((int) $next->to_status_id, $back, true)) {
                return null; // todavía apartada para su pedido, o la usó él
            }
            $at = Carbon::parse($next->created_at);

            return $at->gte($week) ? ['case' => $c, 'at' => $at, 'sale' => true] : null;
        })->filter()->values();
    }

    /** Revisión del cierre (regresiones 1): la pieza «Por confirmar» se cerró con «Sí, está aquí» al volver a salir, no con «Llegó». */
    private static function answeredHere(CustodyCase $c): bool
    {
        $events = collect($c->events ?? []);

        return $c->kind === CustodyCases::HOLD && $events->contains('kind', 'hold_returned') && !$events->contains('kind', 'arrived');
    }

    /** Un pedido que salió 3 veces o más (en 30 días, con una esta semana) sin entregarse: cada salida se le paga a la agencia. */
    private function manyDepartures(Collection $agencies): int
    {
        $recent = DB::table('agency_trips')->whereNull('voided_at')->where('started_at', '>=', now()->subDays(7))->distinct()->pluck('order_id')->all();
        if ($recent === []) {
            return 0;
        }
        $trips = self::departed(DB::table('agency_trips'))->whereIn('order_id', $recent)->whereNull('voided_at')->whereNotNull('closed_at')->where('started_at', '>=', now()->subDays(30))
            ->orderBy('started_at')->get(['id', 'order_id', 'agency_id', 'rider_name', 'result', 'started_at'])->groupBy('order_id');
        $delivered = $this->statusId(OrderStatus::ENTREGADO);
        $status = DB::table('orders')->whereIn('id', $recent)->pluck('status_id', 'id');
        $labels = $this->orderLabels($recent);
        $n = 0;
        foreach ($trips as $orderId => $group) {
            if ($group->count() < 3 || $group->contains('result', 'entregado') || (int) ($status[$orderId] ?? 0) === $delivered) {
                continue;
            }
            $agencyId = (int) $group->last()->agency_id;
            $label = $labels[(int) $orderId] ?? "#{$orderId}";
            $lines = $group->map(fn ($t) => self::at(Carbon::parse($t->started_at)) . ' · ' . ($t->rider_name ? "con {$t->rider_name}" : mb_strtolower(AgencyRiders::NONE)) . ' · '
                . (self::RESULTS[$t->result][0] ?? $t->result))->values()->all();
            $lines[] = 'A la agencia se le paga cada salida.';
            // revisión del cierre (trampa 6): con cada salida nueva la abierta se pone al día y, ya decidida, vuelve a avisar
            $n += Watchman::raiseFor('many_departures', "many_departures|{$orderId}", $group->pluck('id')->all(), $agencyId,
                ($agencies[$agencyId] ?? 'Una agencia') . ": el pedido {$label} salió {$group->count()} veces sin entregarse",
                ['lines' => $lines], min(90, 60 + 5 * ($group->count() - 3)), null, (int) $orderId);
        }

        return $n;
    }

    /** «Llegó» raro: menos de estos minutos después de que el pedido salió de la calle. */
    public const FAST_ARRIVE_MINUTES = 10;

    /**
     * Un «Llegó» muy rápido o fuera del horario de la agencia. Revisión (las tres revisiones del 15/12/2026):
     * - Los minutos se cuentan desde que el pedido salió de la calle (el primer paso después de salir con el motorizado, casi
     *   siempre «Novedades»), no desde que se abrió el caso: el caso se abre cuando la vendedora cancela, a veces horas
     *   después, y la pieza ya estaba de vuelta. Sin ese paso, desde que se abrió el caso.
     * - Cuenta lo que pesan en sus «Llegó» de la semana: 3 o más y el 30 % o más; y, si hay con quién comparar (las otras
     *   agencias de su ciudad con 10 «Llegó» o más, o todas), el doble que ellas o 20 puntos más. Sin con quién comparar, los
     *   rápidos no cuentan (puede ser su forma de trabajar: marcar la novedad cuando el motorizado ya volvió); solo los de
     *   fuera de horario.
     */
    private function fastArrive(Collection $agencies, Collection $cities): int
    {
        // Cierre de la S8: también el «Llegó» de una pieza «Por confirmar» (S1); «Nunca salió» no es un «Llegó»
        // Revisión de la P1S2 (regresiones 8): y «Llegó dañada», que ya no se cierra como devuelta (espera al dueño o ya la
        // decidió): un «Llegó dañada» muy rápido o con la agencia cerrada es igual de raro
        $cases = CustodyCase::whereIn('kind', CustodyCases::RIDER_KINDS)
            ->where(fn ($q) => $q->where('status', 'returned')->when(CustodyCases::p1s2Ready(), fn ($w) => $w->orWhereNotNull('damaged_at')))->whereNotNull('confirmed_at')
            ->where('confirmed_at', '>=', now()->subDays(7))->whereColumn('confirmed_by', 'agency_id')->orderBy('confirmed_at')->get()
            // revisión del cierre (regresiones 1): «Sí, está aquí» se responde al despachar otra vez, no es un «Llegó»
            ->reject(fn (CustodyCase $c) => self::answeredHere($c))->values();
        if ($cases->isEmpty()) {
            return 0;
        }
        $street = $this->streetIds();
        $statuses = DB::table('statuses')->pluck('description', 'id');
        $exits = DB::table('order_tracking_comprehensive_logs')->whereIn('order_id', $cases->pluck('order_id')->unique()->all())
            ->whereNotIn('to_status_id', $street ?: [0])->where('created_at', '>=', $cases->min('left_at') ?? now()->subDays(30))
            ->orderBy('created_at')->get(['order_id', 'to_status_id', 'created_at'])->groupBy('order_id');
        $schedules = User::whereIn('id', $cases->pluck('agency_id')->unique()->all())->get()->mapWithKeys(fn (User $a) => [(int) $a->id => WorkingHours::weekSchedule($a)]);
        $checks = $this->shelfChecks($cases); // cierre de la S8 (con la S10): la pregunta de un número de cada «Llegó»
        $per = [];
        foreach ($cases as $c) {
            $agencyId = (int) $c->agency_id;
            $exit = collect($exits[$c->order_id] ?? [])->first(fn ($l) => $c->left_at === null || Carbon::parse($l->created_at)->gte($c->left_at));
            $exitAt = $exit ? Carbon::parse($exit->created_at) : null;
            $fromExit = $exitAt !== null && $exitAt->lte($c->confirmed_at);
            $fromAt = $fromExit ? $exitAt : $c->created_at;
            $minutes = (int) round(abs($fromAt->diffInSeconds($c->confirmed_at)) / 60);
            $at = $c->confirmed_at->copy()->setTimezone(config('app.timezone'));
            $schedule = $schedules[$agencyId] ?? null;
            $hours = $schedule[$at->dayOfWeekIso] ?? null;
            $off = $schedule !== null && ($hours === null || !WorkingHours::inHours($at, $hours[0], $hours[1]));
            // Revisión del cierre (regresiones 1, trampa 4): la novedad sin salida («Asignar a agencia» → «Novedades») no salió con
            // el motorizado (o la agencia no lo marcó, y eso ya es «Novedades sin marcar la salida»): los minutos desde la novedad
            // no dicen nada. Solo cuenta si fue fuera de su horario
            $fast = $minutes < self::FAST_ARRIVE_MINUTES && !($c->kind === CustodyCases::HOLD && CustodyCases::skipped($c));
            // Revisión del cierre (trampa 2): la pregunta de un número que cuadró no lo borra (la agencia puede mirar el número
            // antes de tocar «Llegó»: pregunta 45 de tus pendientes); su línea lo dice
            $check = $checks[(int) $c->id] ?? null;
            $per[$agencyId] ??= ['total' => 0, 'odd' => 0, 'items' => []];
            $per[$agencyId]['total']++;
            if ($fast || $off) {
                $per[$agencyId]['odd']++;
                $since = $fromExit ? 'de pasar a «' . ($statuses[$exit->to_status_id] ?? 'otro estado') . '»' : 'de abrirse';
                $per[$agencyId]['items'][] = [$c, $fast, $off, ($fast
                    ? "{$minutes} min después {$since}" . ($off ? ', fuera de su horario' : '')
                    : 'el ' . self::DAYS[$at->dayOfWeekIso] . ' ' . $at->format('d/m') . ' a las ' . self::clock($at) . ', fuera de su horario')
                    . ($c->damaged_at !== null ? ' · «Llegó dañada»' : '') // revisión de la P1S2
                    . (isset(self::CHECK_TEXT[$check ?? '']) ? ' · ' . self::CHECK_TEXT[$check] : '')];
            }
        }
        $custody = app(CustodyCases::class);
        $n = 0;
        foreach ($per as $agencyId => $r) {
            $ref = self::agencyRef($per, $cities, $agencyId, 'total', 'odd', 10);
            $items = $ref ? $r['items'] : array_values(array_filter($r['items'], fn ($i) => $i[2])); // sin con quién comparar, solo los de fuera de horario
            $odd = count($items);
            $share = $odd / $r['total'];
            if ($odd < 3 || $share < 0.30 || ($ref && $share < max(2 * $ref['rate'], $ref['rate'] + 0.20))) {
                continue;
            }
            $agency = (string) ($agencies[$agencyId] ?? 'Una agencia');
            $labels = $this->orderLabels(array_map(fn ($i) => (int) $i[0]->order_id, $items));
            $lines = array_map(fn ($i) => ($labels[(int) $i[0]->order_id] ?? "#{$i[0]->order_id}") . ' · ' . $custody->pieceLabel((int) $i[0]->product_id, $i[0]->variant_id)
                . " · {$i[3]}", array_slice($items, 0, 10));
            $lines[] = $ref ? ($ref['key'] === 'city' ? 'En las otras agencias de su ciudad' : 'En las otras agencias') . ": {$ref['bad']} de {$ref['total']}."
                : 'No hay otras agencias con suficientes «Llegó» para comparar: solo cuentan los de fuera de su horario.';
            $lines[] = 'Un «Llegó» de verdad necesita que el motorizado traiga la pieza: si fue muy rápido o con la agencia cerrada, pide un conteo corto.';
            $n += Watchman::raiseFor('fast_arrive', "fast_arrive|{$agencyId}", array_map(fn ($i) => (int) $i[0]->id, $items), (int) $agencyId,
                "{$agency}: {$odd} de sus {$r['total']} «Llegó» fueron muy rápidos o fuera de su horario esta semana", ['lines' => $lines],
                min(80, 50 + (int) round(($share - ($ref['rate'] ?? 0)) * 50)));
        }

        return $n;
    }

    /** Cierre de la S8 (con la S10): lo que dijo la pregunta de un número, junto a su «Llegó» (revisión del cierre: también si cuadró). */
    private const CHECK_TEXT = ['ok' => 'la pregunta de un número cuadró', 'off' => 'la pregunta de un número no cuadró',
        'skipped' => 'en la pregunta de un número dijo «No puedo contar ahora»'];

    /**
     * Cierre de la S8 (con la S10, .227): la pregunta de un número que salió con cada «Llegó» (Inventory\ShelfChecks), ya
     * respondida: id del caso => ok (contó a ciegas y cuadró), off (no cuadró), skipped («No puedo contar
     * ahora») o unsure (no se sabe: puede andar en la calle o hay una recepción sin firmar). Sin la tabla, nada.
     *
     * @param  Collection<int, CustodyCase>  $cases
     * @return array<int, string>
     */
    private function shelfChecks(Collection $cases): array
    {
        if ($cases->isEmpty() || !ShelfChecks::ready()) {
            return [];
        }
        $out = [];
        foreach ($cases->pluck('id')->chunk(1000) as $ids) {
            foreach (DB::table('shelf_checks')->whereIn('case_id', $ids->all())->whereIn('status', ['ok', 'off', 'skipped', 'unsure'])->orderBy('id')
                ->get(['case_id', 'status']) as $row) {
                $out[(int) $row->case_id] = (string) $row->status;
            }
        }

        return $out;
    }

    /**
     * Revisión: con quién se compara una agencia: las otras de su ciudad si suman al menos $min; si no, todas las demás si
     * suman $min; si no, null. Cada una con su total, lo malo y la tasa.
     *
     * @param  array<int, array>  $per
     * @return array{key: string, total: int, bad: int, rate: float}|null
     */
    private static function agencyRef(array $per, Collection $cities, int $id, string $totalKey, string $badKey, int $min): ?array
    {
        $city = $cities[$id] ?? null;
        foreach (['city', 'all'] as $g) {
            if ($g === 'city' && $city === null) {
                continue;
            }
            $total = 0;
            $bad = 0;
            foreach ($per as $k => $r) {
                if ((int) $k !== $id && ($g === 'all' || ($cities[$k] ?? null) === $city)) {
                    $total += $r[$totalKey];
                    $bad += $r[$badKey];
                }
            }
            if ($total >= $min) {
                return ['key' => $g, 'total' => $total, 'bad' => $bad, 'rate' => $bad / $total];
            }
        }

        return null;
    }

    // ── La forma C y el teléfono del cliente (el estudio, S8 puntos 9 y 10) ─────────────────────────────────────────────

    /**
     * Un pedido «Entregado» esta semana con un comprobante que, según la revisión de comprobantes, no fue a la cuenta de la
     * empresa (la forma C: el motorizado cobró en su cuenta y subió el capture). No muestra la cuenta ni el teléfono que se leyó.
     */
    private function receiptOtherAccount(Collection $agencies): int
    {
        $orders = DB::table('orders')->where('status_id', $this->statusId(OrderStatus::ENTREGADO))->whereNotNull('agency_id')
            ->where('delivered_at', '>=', now()->subDays(7))->get(['id', 'agency_id', 'rider_name'])->keyBy('id');
        if ($orders->isEmpty()) {
            return 0;
        }
        $checks = DB::table('receipt_checks')->whereIn('order_id', $orders->keys()->all())->orderBy('id')->get(['order_id', 'issues', 'reviewed_at'])
            ->filter(fn ($c) => collect(json_decode((string) $c->issues, true) ?: [])->contains(fn ($i) => is_array($i) && ($i['code'] ?? null) === 'destination' && ($i['level'] ?? null) === 'fail'))
            ->groupBy('order_id');
        $labels = $this->orderLabels($checks->keys()->map(fn ($id) => (int) $id)->all());
        $n = 0;
        foreach ($checks as $orderId => $group) {
            $o = $orders[$orderId];
            $n += Watchman::raise('receipt_other_account', "receipt_other_account|{$orderId}", (int) $o->agency_id,
                ($agencies[$o->agency_id] ?? 'Una agencia') . ': el pedido ' . ($labels[(int) $orderId] ?? "#{$orderId}") . ' se marcó «Entregado» con un pago que no fue a la cuenta de la empresa',
                ['lines' => [
                    'La revisión de comprobantes leyó que el pago fue a otra cuenta.',
                    $o->rider_name ? "Lo entregó {$o->rider_name}." : null,
                    $group->contains(fn ($c) => $c->reviewed_at !== null) ? 'Alguien aprobó ese comprobante a mano.' : null,
                    'Mira el comprobante en el pedido y búscalo en la conciliación: si el dinero no llegó a la empresa, lo cobró otro.',
                ]], 85, null, (int) $orderId);
        }

        return $n;
    }

    /**
     * Revisión (las tres revisiones del 15/12/2026): la forma C se salta con un capture recortado: si no se ve a qué teléfono,
     * cuenta o correo se pagó, la revisión de comprobantes solo da un aviso (no el fallo de receiptOtherAccount). Uno solo
     * puede ser una foto mala; 2 o más entregas de un mismo motorizado en la semana (o de la agencia, sin motorizado anotado)
     * es una alarma, con menos gravedad. Cuenta también la lectura dudosa de «no fue a la cuenta de la empresa»; no el número
     * que se parece al de la empresa ni el de una cuenta que sí es de la empresa. No muestra lo que se leyó.
     */
    private function receiptUnclear(Collection $agencies): int
    {
        $orders = DB::table('orders')->where('status_id', $this->statusId(OrderStatus::ENTREGADO))->whereNotNull('agency_id')
            ->where('delivered_at', '>=', now()->subDays(7))->get(['id', 'agency_id', 'rider_name'])->keyBy('id');
        if ($orders->isEmpty()) {
            return 0;
        }
        $issuesOf = fn ($c) => collect(json_decode((string) $c->issues, true) ?: [])->filter(fn ($i) => is_array($i) && ($i['code'] ?? null) === 'destination');
        $checks = DB::table('receipt_checks')->whereIn('order_id', $orders->keys()->all())->get(['order_id', 'issues', 'reviewed_at'])->groupBy('order_id');
        $groups = [];
        foreach ($checks as $orderId => $group) {
            $issues = $group->flatMap(fn ($c) => $issuesOf($c)->all());
            $unclear = $issues->contains(fn ($i) => in_array($i['level'] ?? null, ['warning', 'warn'], true)
                && (str_starts_with((string) ($i['text'] ?? ''), 'No se ve a qué') || str_starts_with((string) ($i['text'] ?? ''), 'Lectura dudosa')));
            if (!$unclear || $issues->contains(fn ($i) => ($i['level'] ?? null) === 'fail')) {
                continue; // un fallo claro ya es receiptOtherAccount
            }
            $o = $orders[$orderId];
            $rider = AgencyRiders::clean($o->rider_name);
            $k = (int) $o->agency_id . '|' . ($rider !== null ? AgencyRiders::key($rider) : '');
            $groups[$k] ??= ['agency' => (int) $o->agency_id, 'rider' => $rider, 'orders' => [], 'approved' => 0];
            $groups[$k]['orders'][] = (int) $orderId;
            $groups[$k]['approved'] += $group->contains(fn ($c) => $c->reviewed_at !== null) ? 1 : 0;
        }
        $n = 0;
        foreach ($groups as $k => $g) {
            if (count($g['orders']) < 2) {
                continue;
            }
            $agency = (string) ($agencies[$g['agency']] ?? 'Una agencia');
            $labels = $this->orderLabels($g['orders']);
            $count = count($g['orders']);
            $lines = array_map(fn (int $id) => $labels[$id] ?? "#{$id}", array_slice($g['orders'], 0, 10));
            $lines[] = 'La revisión de comprobantes no pudo leer a qué cuenta fue el pago (capture recortado o borroso).';
            $lines[] = $g['approved'] ? "Alguien aprobó a mano {$g['approved']} de esos comprobantes." : null;
            $lines[] = 'Búscalos en la conciliación: si el dinero no llegó a la empresa, lo cobró otro.';
            $n += Watchman::raiseFor('receipt_unclear', 'receipt_unclear|' . mb_substr($k, 0, 70), $g['orders'], $g['agency'],
                $agency . ($g['rider'] !== null ? " · {$g['rider']}" : ' (' . mb_strtolower(AgencyRiders::NONE) . ')')
                . ": {$count} entregas esta semana con un pago que no deja ver a qué cuenta fue",
                ['lines' => $lines] + ($g['rider'] !== null ? ['riders' => [$g['rider']]] : []), min(80, 55 + 5 * $count));
        }

        return $n;
    }

    /**
     * El teléfono del cliente cambió después de que el pedido salió con el motorizado (y no se entregó): la pregunta «¿Te lo
     * entregaron?» va al teléfono de la salida (S4). Lo anota ClientObserver en el historial del pedido; aquí no sale el número.
     */
    private function phoneChanged(Collection $agencies): int
    {
        $departures = DB::table('order_tracking_comprehensive_logs as l')->join('orders as o', 'o.id', '=', 'l.order_id')
            ->whereIn('l.to_status_id', $this->streetIds() ?: [0])->where('l.created_at', '>=', now()->subDays(7))->whereNotNull('o.agency_id')
            ->where('o.status_id', '<>', $this->statusId(OrderStatus::ENTREGADO))
            ->groupBy('l.order_id', 'o.agency_id')->selectRaw('l.order_id, o.agency_id, MAX(l.created_at) AS at')->get()->keyBy('order_id');
        if ($departures->isEmpty()) {
            return 0;
        }
        $changes = DB::table('order_activity_logs')->whereIn('order_id', $departures->keys()->all())->where('action', 'client_updated')
            ->where('created_at', '>=', Carbon::parse($departures->min('at')))->orderBy('id')->get(['id', 'order_id', 'user_id', 'description', 'properties', 'created_at'])
            ->filter(fn ($c) => array_key_exists('phone', (array) (json_decode((string) $c->properties, true) ?: []))
                && Carbon::parse($c->created_at)->gt(Carbon::parse($departures[$c->order_id]->at)) && self::phoneReallyChanged($c));
        $users = $changes->isEmpty() ? collect() : User::whereIn('id', $changes->pluck('user_id')->filter()->unique()->all())->pluck('names', 'id');
        $labels = $this->orderLabels($changes->pluck('order_id')->map(fn ($id) => (int) $id)->all());
        $n = 0;
        foreach ($changes as $c) {
            $d = $departures[$c->order_id];
            $n += Watchman::raise('phone_changed', "phone_changed|{$c->order_id}|{$c->id}", (int) $d->agency_id,
                ($agencies[$d->agency_id] ?? 'Una agencia') . ': el teléfono del cliente del pedido ' . ($labels[(int) $c->order_id] ?? "#{$c->order_id}")
                . ' cambió después de salir con el motorizado',
                ['lines' => [
                    'Salió con el motorizado el ' . self::at(Carbon::parse($d->at)) . ' y el teléfono cambió el ' . self::at(Carbon::parse($c->created_at))
                        . ' (lo cambió ' . ($c->user_id ? ($users[$c->user_id] ?? 'alguien') : 'un pedido nuevo de la tienda o el sistema') . ').',
                    'Si le preguntas al cliente si se lo entregaron, usa el número de antes: está en el historial del pedido.',
                ]], 65, null, (int) $c->order_id);
        }

        return $n;
    }

    /**
     * Revisión (las tres revisiones del 15/12/2026): un pedido nuevo de Shopify encuentra al cliente por los últimos 10
     * dígitos y guarda el teléfono como viene («04141234567» pasa a «+584141234567»): eso no es un cambio de número. Se
     * comparan los últimos 10 dígitos de antes (en el texto del historial, ClientObserver) y de ahora. Si no se puede leer el
     * de antes, cuenta como cambio; si antes no tenía teléfono, no (la pregunta de la S4 no tenía a dónde ir).
     */
    private static function phoneReallyChanged(object $change): bool
    {
        $now = (string) ((json_decode((string) $change->properties, true) ?: [])['phone'] ?? '');
        if (!preg_match("/'Teléfono' del cliente de '([^']*)' a '([^']*)'/u", (string) $change->description, $m)) {
            return true;
        }
        $digits = fn (string $phone) => substr((string) preg_replace('/\D/', '', $phone), -10);
        $before = $digits($m[1]);

        return $before === '' || strlen($before) < 7 ? false : $before !== $digits($now !== '' ? $now : $m[2]);
    }

    // ── Piezas sueltas ─────────────────────────────────────────────────────────────────────────────────────────────

    private function streetIds(): array
    {
        return DB::table('statuses')->whereIn('description', HoldRelease::STREET)->pluck('id')->all();
    }

    private const DAYS = [1 => 'lun', 2 => 'mar', 3 => 'mié', 4 => 'jue', 5 => 'vie', 6 => 'sáb', 7 => 'dom'];

    /** «13/12 10:30 p. m.» (hora de Venezuela). */
    private static function at(Carbon $at): string
    {
        $at = $at->copy()->setTimezone(config('app.timezone'));

        return $at->format('d/m') . ' ' . self::clock($at);
    }

    /** «9:30 p. m.» */
    private static function clock(Carbon $at): string
    {
        return $at->format('g:i') . ($at->format('A') === 'AM' ? ' a. m.' : ' p. m.');
    }

    private function statusId(string $description): int
    {
        return (int) DB::table('statuses')->where('description', $description)->value('id');
    }

    /** Lo que lleva cada pedido, en palabras («Wake Easy, Comprimax (talla M)»). */
    private function productsOf(array $ids): array
    {
        $custody = app(CustodyCases::class);

        return DB::table('order_products')->whereIn('order_id', $ids ?: [0])->orderBy('id')->get(['order_id', 'product_id', 'variant_id'])->groupBy('order_id')
            ->map(fn ($rows) => $rows->map(fn ($r) => $custody->pieceLabel((int) $r->product_id, $r->variant_id ? (int) $r->variant_id : null))->unique()->implode(', '))
            ->mapWithKeys(fn ($v, $k) => [(int) $k => $v])->all();
    }

    /**
     * Cuántas piezas de un caso no volvieron (0 si volvió o todavía está en plazo).
     * Revisión de la P1S2 (fidelidad 2, regresiones 2 y 3):
     * - la «Falta» que el dueño dio por «Pérdida» o «Descontar» sigue contando (antes desaparecía al decidirla);
     * - la que llegó dañada sí volvió: no cuenta mientras espera al dueño, ni si la dio por buena o por pérdida (merma). Solo
     *   cuenta si el dueño se la descontó a la agencia (no le creyó), con su propio texto.
     */
    private static function unreturned(CustodyCase $c): int
    {
        if ($c->owed_state === 'missing' || in_array($c->owed_closed_how, ['lost', 'charged'], true)) {
            return max(1, (int) $c->owed_qty);
        }
        if ($c->damaged_at !== null) {
            return $c->status === 'charged' ? max(1, (int) $c->quantity - (int) $c->quantity_back) : 0;
        }
        $lost = in_array($c->status, ['late', 'missing', 'lost', 'charged'], true) || in_array($c->no_reason, ['lost_street', 'client_has'], true);

        return $lost ? max(1, (int) $c->quantity - (int) $c->quantity_back) : 0;
    }

    private static function unreturnedText(CustodyCase $c): string
    {
        return match (true) {
            $c->owed_state === 'missing' => 'falta: ' . ($c->owed_note ?: 'volvió a salir sin la pieza'),
            // Revisión de la P1S2: la «Falta» ya decidida y la que llegó dañada, con su texto
            $c->owed_closed_how === 'charged' => 'falta: descontada a la agencia',
            $c->owed_closed_how === 'lost' => 'falta: el dueño la dio por perdida',
            $c->damaged_at !== null => 'llegó dañada: descontada a la agencia',
            (bool) $c->no_reason => 'la agencia dijo: ' . mb_strtolower(CustodyCases::REASONS[$c->no_reason] ?? $c->no_reason),
            $c->status === 'late' => $c->kind === CustodyCases::HOLD ? '«Por confirmar» vencida' : '«Por devolver» vencida', // revisión del cierre (fidelidad 5)
            $c->status === 'lost' => 'el dueño la dio por perdida',
            $c->status === 'charged' => 'descontada a la agencia',
            default => 'no volvió',
        };
    }

    /**
     * Los grupos con que se compara un motorizado: los demás de su agencia, los de su ciudad (sin él) y todos los demás, cada
     * uno con su total, lo malo y la tasa.
     *
     * @return array{agency: array, city: array, all: array}
     */
    private function groups(array $riders, string $self, Collection $cities, string $totalKey, string $badKey): array
    {
        $me = $riders[$self];
        $city = $cities[$me['agency']] ?? null;
        $out = [];
        foreach (['agency', 'city', 'all'] as $g) {
            $total = 0;
            $bad = 0;
            foreach ($riders as $k => $r) {
                $in = match ($g) {
                    'agency' => $r['agency'] === $me['agency'],
                    'city' => $city !== null && ($cities[$r['agency']] ?? null) === $city,
                    'all' => true,
                };
                if ($k !== $self && $in) {
                    $total += $r[$totalKey];
                    $bad += $r[$badKey];
                }
            }
            $out[$g] = ['key' => $g, 'total' => $total, 'bad' => $bad, 'rate' => $total > 0 ? $bad / $total : 0.0];
        }

        return $out;
    }

    /** «3 rechazados, 2 en novedad y 1 cancelado». */
    private function breakdown(array $by): string
    {
        $parts = [];
        foreach (self::RESULTS as $key => [$one, $many]) {
            if (!empty($by[$key])) {
                $parts[] = $by[$key] . ' ' . ($by[$key] === 1 ? $one : $many);
            }
        }

        return count($parts) > 1 ? implode(', ', array_slice($parts, 0, -1)) . ' y ' . end($parts) : (string) ($parts[0] ?? '');
    }

    /** «#1234» de cada pedido, de una vez. */
    private function orderLabels(array $ids): array
    {
        return $ids === [] ? [] : DB::table('orders')->whereIn('id', array_unique($ids))->pluck('name', 'id')
            ->map(fn ($name) => '#' . ltrim((string) $name, '#'))->all();
    }

    // ── Lo que el dueño tiene por decidir ──────────────────────────────────────────────────────────────────────────

    private static function openQuery()
    {
        return DB::table('custody_alerts')->where('status', 'open')->whereIn('kind', self::alarmKinds());
    }

    /**
     * Las abiertas, ordenadas por lo grave y por lo que el dueño decidió antes en las parecidas (.208). Revisión: se ordenan
     * todas (hasta 500) antes de cortar, para que una grave y vieja no quede fuera de las primeras.
     */
    public static function open(int $limit = 50): Collection
    {
        return Learner::rank(self::openQuery()->orderByDesc('id')->limit(500)->get())->take($limit)->values();
    }

    /**
     * Para «Tu día» («Seguridad del inventario: N por decidir»): cuántas esperan y las primeras 30, en orden. Sale aunque las
     * alarmas se hayan apagado después, mientras quede alguna sin marcar.
     *
     * @return array{count: int, items: list<array{id: int, title: string, kind: string, kind_label: string, score: int, order_id: ?int}>}
     */
    public static function forDay(): array
    {
        return [
            'count' => self::openQuery()->count(),
            'items' => self::open(30)->map(fn ($a) => ['id' => (int) $a->id, 'title' => (string) $a->title, 'kind' => (string) $a->kind,
                'kind_label' => Watchman::KINDS[$a->kind] ?? (string) $a->kind, 'score' => (int) $a->score, 'order_id' => $a->order_id ? (int) $a->order_id : null])->values()->all(),
        ];
    }
}
