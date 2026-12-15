<?php

namespace App\Services\Agencies;

use App\Constants\OrderStatus;
use App\Models\AgencyRider;
use App\Models\AgencyRiderEvent;
use App\Models\CustodyCase;
use App\Models\InventoryAuditLog;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\RiderNoticeNotification;
use App\Services\Inventory\CustodyCases;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * S7 «Sin devolver, no sale» (dueño, 15/12/2026, aprobado con las recomendadas de las preguntas 13 y 14: «Lo vencido, una
 * venta no reportada cobrada y la segunda pérdida en 30 días»; «el freno, encendido a las 2 semanas»).
 *
 * Un motorizado (por su teléfono, en todas las agencias donde esté) no puede llevar pedidos nuevos si tiene:
 * - una pieza vencida que no volvió ni con el plazo extra (custody_cases «late» de lo que sale con el motorizado, también la
 *   «Por confirmar» de la S1) o una que «Falta» porque el pedido volvió a salir sin la suya (owed missing);
 * - una venta no reportada cobrada en los últimos 30 días (S5: delivery_checks con «Cobrar la venta a la agencia»; si la S5
 *   todavía no está, esto no cuenta);
 * - una SEGUNDA «Se perdió o se dañó en la calle» en 30 días. La primera no lo frena: le pueden robar a uno honrado.
 *
 * Cuándo no frena:
 * - el freno está apagado (riders.brake_from vacío) o todavía no llegó su fecha (la migración la pone 14 días después de
 *   publicar; el dueño lo puede encender antes o apagar en «Piezas en la calle»);
 * - el dueño lo dejó salir hoy («Dejar salir hoy», con su motivo: solo ese día, hora de Venezuela);
 * - la pieza que la agencia ya le pasó al dueño («La tiene el cliente») espera su decisión más de 48 horas: su demora no
 *   castiga a la agencia (le avisa una vez). Revisión de la S7 (fidelidad 1): lo vencido sin respuesta, con el plazo extra
 *   vencido o lo que «Falta» NO deja de frenar: el motorizado la tiene y la puede traer («hasta que el motorizado regrese el
 *   producto»). Frena hasta que llegue o el dueño decida;
 * - es el mismo pedido que el motorizado se anotó HOY (de «Asignado a repartidor» a «En ruta», o la novedad que vuelve a salir
 *   con él el mismo día). Revisión de la S7 (trampa 6 y regresiones 4): si se anotó otro día, es una salida nueva y se revisa
 *   sin las piezas de ese mismo pedido (la pregunta de la S1 «¿Está aquí?» las resuelve).
 * Se destraba solo cuando la pieza llega (la agencia toca «Llegó») o el dueño decide. La agencia puede «Pedir permiso», con un
 * motivo que le llega al dueño. Solo frena a la agencia (Admin, Gerente y Master no eligen motorizados de la lista). Frena una
 * salida, nunca a la agencia entera (recomendada de la pregunta 14: frenaría las ventas de todos los clientes).
 *
 * Revisión de la S7 (fidelidad 2, trampa 4 y regresiones 2): lo que es de OTRA agencia (el mismo teléfono) frena igual, pero a
 * esta agencia no se le dice qué pedido, ni de cuándo, ni de qué agencia: «Pedrito tiene algo pendiente que tiene que resolver
 * con el dueño». El dueño ve todo, con la agencia de cada pedido.
 * Quién es «el mismo» (identities): el de la lista; los de su agencia con su mismo nombre, también los quitados (quitarlo y
 * agregarlo con otro teléfono no lo esquiva); los que tienen su teléfono o el teléfono de antes que se cambió siendo dudoso
 * (keep_phone), en cualquier agencia; y sus nombres de antes de corregirlos. Las piezas de antes de la S6 no tienen el motorizado
 * de la lista: se reconocen por la agencia y el nombre.
 */
final class RiderBrakes
{
    /** Desde cuándo frena (vacío: apagado). La migración de la S7 lo pone 14 días después de publicar. */
    public const SETTING = 'riders.brake_from';

    /** La venta cobrada y las pérdidas se miran en estos días. */
    public const DAYS = 30;

    /** Lo que la agencia le pasó al dueño y espera su decisión más de estas horas deja de frenar. */
    public const OWNER_HOURS = 48;

    /** La segunda pérdida en 30 días frena (la primera no). */
    public const LOSSES = 2;

    /** Los estados de donde sale el mismo pedido que el motorizado ya lleva (no es un pedido nuevo, si se anotó hoy). */
    private const SAME_OUTING = [OrderStatus::ASIGNADO_A_REPARTIDOR, OrderStatus::EN_RUTA, OrderStatus::NOVEDADES, OrderStatus::NOVEDAD_SOLUCIONADA];

    // ── El interruptor ─────────────────────────────────────────────────────────────────────────────────────────────

    public static function from(): ?Carbon
    {
        $value = Schema::hasTable('settings') ? (string) (Setting::get(self::SETTING) ?? '') : '';

        return $value !== '' ? Carbon::parse($value) : null;
    }

    /** El freno frena hoy (con su fecha ya cumplida y la lista de motorizados lista). */
    public static function on(): bool
    {
        $from = self::from();

        return $from !== null && now()->gte($from) && AgencyRiderList::ready();
    }

    /** Cómo está el freno, para «Piezas en la calle» y el cuadro del motorizado. */
    public static function state(): array
    {
        $from = self::from();

        return [
            'on' => self::on(),
            'scheduled' => $from !== null && now()->lt($from),   // tiene su fecha y todavía no llegó
            'from' => $from?->format('Y-m-d H:i:s'),
            'from_text' => $from ? $from->format('d/m/Y') . ' a las ' . $from->format('G:i') : null,
            'date_text' => $from?->format('d/m'),
        ];
    }

    /** El dueño lo enciende ya o lo apaga (queda en la auditoría del inventario). */
    public function setSwitch(bool $on): array
    {
        $before = self::state();
        if ($on !== $before['on'] || (!$on && $before['scheduled'])) {
            Setting::set(self::SETTING, $on ? now()->format('Y-m-d H:i:s') : '');
            InventoryAuditLog::record($on ? 'rider_brake_on' : 'rider_brake_off', 'setting', null, $before, self::state());
        }

        return self::state();
    }

    // ── Lo que frena ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * S7 en la salida: lo que le dice a la agencia si el motorizado elegido no puede llevar este pedido, o null si sale. Solo
     * con el freno encendido, y no si es el mismo pedido que el motorizado se anotó hoy.
     */
    public function check(Order $order, ?string $from, ?int $agencyId, string $name, ?AgencyRider $row): ?array
    {
        if (!$agencyId || !self::on()) {
            return null;
        }
        if (in_array($from, self::SAME_OUTING, true) && $this->sameRider($order, $name, $row) && $this->notedToday($order)) {
            return null; // el mismo pedido que se anotó hoy: no es un pedido nuevo
        }
        $eval = $this->evaluateMany([['key' => 'x', 'agency_id' => $agencyId, 'name' => $name, 'row' => $row]], (int) $order->id)['x'];

        return $eval['blocked'] ? $eval : null;
    }

    /** Lo de cada motorizado de la lista de la agencia (y de los nombres de antes), para el cuadro «¿Qué motorizado lo lleva?». */
    public function forAgency(int $agencyId, Collection $rows, array $legacy): array
    {
        $subjects = [];
        foreach ($rows as $row) {
            $subjects[] = ['key' => 'id:' . $row->id, 'agency_id' => $agencyId, 'name' => $row->name, 'row' => $row];
        }
        foreach ($legacy as $name) {
            $subjects[] = ['key' => 'name:' . AgencyRiders::key($name), 'agency_id' => $agencyId, 'name' => $name, 'row' => null];
        }

        return $this->evaluateMany($subjects);
    }

    /**
     * Los nombres de los motorizados frenados de la agencia (menos el nuevo), para marcar al nuevo como dudoso. Revisión de la S7
     * (fidelidad 3 y trampa 9): también los que quitó en los últimos 30 días y los nombres de antes de la S6 (sin teléfono).
     * El que tiene el mismo nombre que el nuevo no cuenta: es el mismo (AgencyRiderList::flag lo mira aparte).
     */
    public function brakedIn(int $agencyId, int $exceptId, ?string $exceptName = null): array
    {
        $exceptKey = $exceptName !== null ? AgencyRiders::key($exceptName) : null;
        $rows = AgencyRider::where('agency_id', $agencyId)->where('id', '!=', $exceptId)
            ->where(fn ($q) => $q->whereNull('removed_at')->orWhere('removed_at', '>=', now()->subDays(self::DAYS)))->get()
            ->reject(fn (AgencyRider $r) => $exceptKey !== null && AgencyRiders::key($r->name) === $exceptKey)->values();
        $legacy = array_values(array_filter(app(AgencyRiderList::class)->legacyNames($agencyId), fn (string $n) => AgencyRiders::key($n) !== $exceptKey));
        $eval = $this->forAgency($agencyId, $rows, $legacy);

        return collect($eval)->filter(fn (array $e) => $e['blocked'])->pluck('name')->unique()->values()->all();
    }

    /**
     * Lo de cada motorizado: sus razones, si frena hoy, el permiso del dueño y lo que pidió la agencia. Todo de una vez (la
     * lista de una agencia o la de todas).
     *
     * @param  list<array{key: string, agency_id: int, name: string, row: ?AgencyRider}>  $subjects
     * @return array<string, array>
     */
    public function evaluateMany(array $subjects, ?int $exceptOrderId = null): array
    {
        if ($subjects === []) {
            return [];
        }
        $on = self::on();
        $state = self::state();
        $identities = $this->identities($subjects);
        $agencies = collect($identities)->flatMap(fn ($i) => array_map(fn ($p) => (int) strstr($p, '|', true), array_keys($i['pairs'])))->unique()->values()->all();

        // Las piezas que pueden frenar: vencidas, lo que «Falta» y las perdidas en la calle de los últimos 30 días
        $since = now()->subDays(self::DAYS);
        $cases = CustodyCase::whereIn('agency_id', $agencies)->whereIn('kind', CustodyCases::RIDER_KINDS)
            ->where(fn ($q) => $q->where('status', 'late')->orWhere('owed_state', 'missing')
                ->orWhere(fn ($w) => $w->where('no_reason', 'lost_street')->where('answered_at', '>=', $since)))
            ->orderBy('id')->get();
        $sales = $this->chargedSales($agencies, $since);
        $orderNames = Order::whereIn('id', $cases->pluck('order_id')->concat($sales->pluck('order_id'))->filter()->unique()->all())->pluck('name', 'id');
        $agencyNames = User::whereIn('id', $agencies)->pluck('names', 'id');

        // El permiso de hoy del dueño y lo que pidió la agencia hoy
        $today = now()->toDateString();
        $rowIds = collect($identities)->flatMap(fn ($i) => array_map(fn ($k) => (int) substr($k, 3), array_keys($i['ids'])))->unique()->values()->all();
        $events = AgencyRiderList::ready() && $rowIds ? AgencyRiderEvent::whereIn('agency_rider_id', $rowIds)->whereIn('kind', ['ask', 'pass'])
            ->where(fn ($q) => $q->where('pass_date', $today)->orWhere(fn ($w) => $w->where('kind', 'ask')->where('created_at', '>=', now()->startOfDay())))
            ->orderBy('id')->get() : collect();

        $out = [];
        foreach ($subjects as $s) {
            $identity = $identities[$s['key']];
            $self = (int) $s['agency_id'];
            $mine = fn ($riderId, $agencyId, $riderName) => $riderId !== null ? isset($identity['ids']['id:' . $riderId])
                : ($riderName !== null && isset($identity['pairs'][$agencyId . '|' . AgencyRiders::key((string) $riderName)]));
            $myCases = $cases->filter(fn (CustodyCase $c) => $mine($c->getAttribute('agency_rider_id'), $c->agency_id, $c->rider_name)
                && ($exceptOrderId === null || (int) $c->order_id !== $exceptOrderId));
            $mySales = $sales->filter(fn ($x) => $mine($x->agency_rider_id ?? null, $x->agency_id, $x->rider_name));
            // Todo (para el dueño, con la agencia de cada pedido) y lo de esta agencia (lo que ella puede ver)
            $all = $this->reasons($s['name'], $myCases, $mySales, $orderNames, $agencyNames, $self);
            $own = $this->reasons($s['name'], $myCases->filter(fn (CustodyCase $c) => (int) $c->agency_id === $self),
                $mySales->filter(fn ($x) => (int) $x->agency_id === $self), $orderNames, $agencyNames, $self);
            $foreign = collect($all)->contains(fn (array $r) => collect($r['agencies'])->contains(fn ($a) => $a !== $self));
            $myIds = array_map(fn ($k) => (int) substr($k, 3), array_keys($identity['ids']));
            $pass = $events->where('kind', 'pass')->last(fn ($e) => in_array((int) $e->agency_rider_id, $myIds, true) && (string) $e->pass_date === $today);
            $ask = $events->where('kind', 'ask')->last(fn ($e) => $s['row'] && (int) $e->agency_rider_id === (int) $s['row']->id);
            $out[$s['key']] = $this->result($s, $all, $own, $foreign, $on, $state, $pass, $ask);
        }

        return $out;
    }

    /**
     * Quién es «el mismo» motorizado de cada uno: los ids de la lista (ids) y los pares «agencia|nombre» (pairs) con que se
     * reconocen las piezas de antes de la S6 (y los nombres de antes de corregirlos).
     *
     * @return array<string, array{ids: array<string, true>, pairs: array<string, true>}>
     */
    private function identities(array $subjects): array
    {
        $out = [];
        $rows = collect($subjects)->pluck('row')->filter();
        if (!AgencyRiderList::ready() || $rows->isEmpty()) {
            foreach ($subjects as $s) {
                $out[$s['key']] = ['ids' => [], 'pairs' => [$s['agency_id'] . '|' . AgencyRiders::key($s['name']) => true]];
            }

            return $out;
        }
        $edits = fn (array $ids) => $ids === [] ? collect() : AgencyRiderEvent::whereIn('agency_rider_id', $ids)->where('kind', 'edit')
            ->get(['agency_rider_id', 'data'])->groupBy('agency_rider_id');

        // 1. Los de su agencia con su mismo nombre (también los quitados) y sus teléfonos (el de antes, si se cambió siendo dudoso)
        $agencyRows = AgencyRider::whereIn('agency_id', $rows->pluck('agency_id')->unique()->all())->get();
        $agencyEdits = $edits($agencyRows->pluck('id')->all());
        $base = [];
        $phoneKeys = [];
        foreach ($subjects as $s) {
            if (!$s['row']) {
                continue;
            }
            $key = AgencyRiders::key($s['row']->name);
            $members = $agencyRows->filter(fn (AgencyRider $r) => (int) $r->agency_id === (int) $s['row']->agency_id
                && ((int) $r->id === (int) $s['row']->id || AgencyRiders::key($r->name) === $key))->values();
            if (!$members->contains(fn (AgencyRider $r) => (int) $r->id === (int) $s['row']->id)) {
                $members->push($s['row']);
            }
            $keys = [];
            foreach ($members as $r) {
                $keys[$r->phone_key] = true;
                foreach ($agencyEdits[$r->id] ?? [] as $e) {
                    if (!empty($e->data['keep_phone']) && ($k = AgencyRiderList::keyOf($e->data['phone'] ?? null)) !== null) {
                        $keys[$k] = true;
                    }
                }
            }
            $base[$s['key']] = $members;
            $phoneKeys[$s['key']] = array_map('strval', array_keys($keys));
        }

        // 2. Los que tienen esos teléfonos, en cualquier agencia (también los quitados), con sus nombres de antes
        $allKeys = array_values(array_unique(array_merge([], ...array_values($phoneKeys))));
        $siblings = $allKeys ? AgencyRider::whereIn('phone_key', $allKeys)->get() : collect();
        $otherEdits = $edits($siblings->pluck('id')->diff($agencyRows->pluck('id'))->values()->all());
        foreach ($subjects as $s) {
            $pairs = [$s['agency_id'] . '|' . AgencyRiders::key($s['name']) => true];
            $ids = [];
            $members = ($base[$s['key']] ?? collect())->concat($s['row'] ? $siblings->whereIn('phone_key', $phoneKeys[$s['key']])->all() : []);
            foreach ($members->unique('id') as $r) {
                $ids['id:' . $r->id] = true;
                $pairs[$r->agency_id . '|' . AgencyRiders::key($r->name)] = true;
                foreach ($agencyEdits[$r->id] ?? $otherEdits[$r->id] ?? [] as $e) {
                    if (!empty($e->data['name'])) {
                        $pairs[$r->agency_id . '|' . AgencyRiders::key((string) $e->data['name'])] = true;
                    }
                }
            }
            $out[$s['key']] = ['ids' => $ids, 'pairs' => $pairs];
        }

        return $out;
    }

    /**
     * La salida de cada motorizado: frenado o no, qué le dice a la agencia y cómo se destraba. «reasons» y «owner_short» son
     * para el dueño (todo, con la agencia de cada pedido); «short», «message», «how» y «warning», para la agencia: solo lo
     * suyo, y lo de otra agencia como «algo pendiente que tiene que resolver con el dueño».
     */
    private function result(array $s, array $all, array $own, bool $foreign, bool $on, array $state, ?AgencyRiderEvent $pass, ?AgencyRiderEvent $ask): array
    {
        $name = $s['name'];
        $blocked = $on && $all !== [] && $pass === null;
        $texts = trim(implode(' ', array_map(fn ($r) => $r['text'], $own)) . ($foreign ? " {$name} tiene algo pendiente que tiene que resolver con el dueño." : ''));
        $hasLate = collect($own)->contains('kind', 'late');
        $until = !$foreign && $own !== [] && collect($own)->every(fn ($r) => $r['until'] !== null)
            ? collect($own)->max(fn ($r) => $r['until']->timestamp) : null;
        $ending = match (true) {
            $hasLate && !$foreign => 'Hasta que vuelva, no puede llevar pedidos nuevos.',
            $until !== null => 'Hasta el ' . Carbon::createFromTimestamp($until, config('app.timezone'))->format('d/m') . ' no puede llevar pedidos nuevos.',
            default => 'Por ahora no puede llevar pedidos nuevos.',
        };
        $how = $hasLate
            ? 'Se destraba cuando la pieza llegue a tu bodega (tócala en «Por recibir») o cuando el dueño decida. Mientras tanto, elige a otro motorizado o pide permiso al dueño.'
            : 'Elige a otro motorizado o pide permiso al dueño para que salga hoy.';
        $shorts = array_map(fn ($r) => $r['short'], $own);
        if ($foreign) {
            $shorts[] = 'tiene que resolver algo con el dueño';
        }

        return [
            'blocked' => $blocked,
            'reasons' => $all,                            // para el dueño
            'owner_short' => $all === [] ? null : implode(' · ', array_map(fn ($r) => $r['short'], $all)),
            'short' => $all === [] ? null : ucfirst(implode(' · ', $shorts)), // «1 pieza sin devolver»
            'message' => $blocked ? "{$texts} {$ending}" : null, // lo que dice el cuadro (y el servidor) cuando frena
            'how' => $blocked ? $how : null,              // cómo se destraba
            // Con el freno todavía apagado: el aviso de lo que va a pasar desde su fecha
            'warning' => !$on && $all !== [] && $state['scheduled']
                ? "{$texts} Desde el {$state['date_text']}, mientras tenga eso, no podrá llevar pedidos nuevos." : null,
            'pass' => $pass ? ['reason' => $pass->reason, 'at' => $pass->created_at?->toIso8601String()] : null,
            'asked' => $ask ? ['reason' => $ask->reason, 'at' => $ask->created_at?->toIso8601String(), 'answered' => $ask->answered_at !== null] : null,
            'can_ask' => $blocked && $s['row'] !== null && ($ask === null || $ask->answered_at !== null),
            'rider_id' => $s['row']?->id,
            'name' => $name,
        ];
    }

    /**
     * Las razones (sin montos, sin decir cómo se comprobó nada): «Pedro tiene 1 pieza sin devolver desde el 12/12 (#55529).»
     * El pedido de otra agencia dice de cuál («#55529 de Rapidito»): eso lo lee solo el dueño (result()).
     */
    private function reasons(string $name, Collection $cases, Collection $sales, Collection $orderNames, Collection $agencyNames, int $self): array
    {
        $label = fn ($orderId, $agencyId) => '#' . ltrim((string) ($orderNames[$orderId] ?? $orderId), '#')
            . ((int) $agencyId !== $self ? ' de ' . ($agencyNames[$agencyId] ?? 'otra agencia') : '');
        $list = fn (Collection $items) => $items->filter(fn ($x) => $x->order_id)->unique('order_id')->take(3)
            ->map(fn ($x) => $label($x->order_id, $x->agency_id))->implode(', ');
        $agencies = fn (Collection $items) => $items->pluck('agency_id')->map(fn ($a) => (int) $a)->unique()->values()->all();
        $out = [];

        // 1. Lo vencido (y lo que «Falta»), salvo lo que la agencia le pasó al dueño y espera su decisión más de 48 horas
        $late = $cases->filter(fn (CustodyCase $c) => (($c->status === 'late' && $c->remaining() > 0)
                || ($c->owed_state === 'missing' && $c->no_reason !== 'lost_street' && (int) $c->owed_qty > 0))
            && !$this->ownerLapsed($c));
        if ($late->isNotEmpty()) {
            $pieces = $late->sum(fn (CustodyCase $c) => $c->status === 'late' ? $c->remaining() : (int) $c->owed_qty);
            $since = $late->map(fn (CustodyCase $c) => $c->status === 'late' ? ($c->late_at ?? $c->due_at) : $c->owed_missing_at)->filter()->min();
            $orders = $list($late);
            $out[] = ['kind' => 'late', 'until' => null, 'orders' => $orders, 'agencies' => $agencies($late),
                'short' => $pieces === 1 ? '1 pieza sin devolver' : "{$pieces} piezas sin devolver",
                'text' => "{$name} tiene " . ($pieces === 1 ? '1 pieza' : "{$pieces} piezas") . ' sin devolver'
                    . ($since ? ' desde el ' . Carbon::parse($since)->format('d/m') : '') . ($orders !== '' ? " ({$orders})." : '.')];
        }

        // 2. Una venta no reportada cobrada en 30 días (S5): «se comprobó la entrega» (la agencia no ve cómo)
        if ($sales->isNotEmpty()) {
            $last = $sales->sortByDesc('decided_at')->first();
            $until = Carbon::parse($last->decided_at)->addDays(self::DAYS);
            $orders = $list($sales);
            $out[] = ['kind' => 'sale', 'until' => $until, 'orders' => $orders, 'agencies' => $agencies($sales),
                'short' => $sales->count() === 1 ? '1 entrega no reportada' : $sales->count() . ' entregas no reportadas',
                'text' => "{$name} tiene " . ($sales->count() === 1 ? 'un pedido' : $sales->count() . ' pedidos') . ' que se comprobó entregado sin reportarlo ('
                    . $orders . ', ' . Carbon::parse($last->decided_at)->format('d/m') . ').'];
        }

        // 3. La segunda pérdida en la calle en 30 días (la primera no frena). Cierre de la .231 (con la P1S2, S2): la que después
        // llegó dañada (damaged_at) sí volvió: no es una pérdida en la calle, aunque la agencia la hubiera dado por perdida
        $lost = $cases->filter(fn (CustodyCase $c) => $c->no_reason === 'lost_street' && $c->answered_at !== null
            && $c->answered_at->gte(now()->subDays(self::DAYS)) && $c->decision !== 'found' && !in_array($c->status, ['returned', 'found'], true)
            && $c->getAttribute('damaged_at') === null)
            ->sortByDesc('answered_at')->values();
        if ($lost->count() >= self::LOSSES) {
            $until = $lost[self::LOSSES - 1]->answered_at->copy()->addDays(self::DAYS);
            $orders = $list($lost);
            $out[] = ['kind' => 'lost', 'until' => $until, 'orders' => $orders, 'agencies' => $agencies($lost),
                'short' => $lost->count() . ' perdidas en la calle',
                'text' => "{$name} perdió {$lost->count()} piezas en la calle en 30 días ({$orders})."];
        }

        return $out;
    }

    /**
     * La pieza que la agencia ya le pasó al dueño espera su decisión más de 48 horas: deja de frenar (su demora no castiga a la
     * agencia). Revisión de la S7 (fidelidad 1): solo «La tiene el cliente» (el motorizado no la puede traer; le llega al dueño
     * en el momento en que la agencia lo responde). Lo vencido sin respuesta, con el plazo extra vencido o lo que «Falta» lo
     * tiene el motorizado: frena hasta que llegue o el dueño decida. «Esperar» del dueño cuenta desde que vuelve a preguntarle.
     */
    public function ownerLapsed(CustodyCase $c): bool
    {
        $since = $this->waitsOwnerSince($c);

        return $since !== null && now()->gte($since->copy()->addHours(self::OWNER_HOURS));
    }

    public function waitsOwnerSince(CustodyCase $c): ?Carbon
    {
        if ($c->status !== 'late' || $c->no_reason !== 'client_has' || $c->answered_at === null) {
            return null;
        }
        $since = $c->answered_at->copy();
        if ($c->wait_until !== null && $c->wait_until->gt($since)) {
            $since = $c->wait_until->copy();
        }

        return $since;
    }

    /** Las ventas no reportadas que el dueño cobró en 30 días (S5). Sin la S5, ninguna. */
    private function chargedSales(array $agencies, Carbon $since): Collection
    {
        if (!Schema::hasTable('delivery_checks') || !Schema::hasColumn('delivery_checks', 'decision') || !Schema::hasColumn('delivery_checks', 'rider_name')) {
            return collect();
        }
        $columns = ['order_id', 'agency_id', 'rider_name', 'decided_at'];
        if (Schema::hasColumn('delivery_checks', 'agency_rider_id')) {
            $columns[] = 'agency_rider_id';
        }

        return DB::table('delivery_checks')->whereIn('agency_id', $agencies)->where('decision', 'charge')->where('decided_at', '>=', $since)
            ->orderBy('id')->get($columns);
    }

    private function sameRider(Order $order, string $name, ?AgencyRider $row): bool
    {
        $current = $order->getOriginal('agency_rider_id');
        if ($row && $current !== null) {
            return (int) $current === (int) $row->id;
        }
        $currentName = $order->getOriginal('rider_name');

        return $currentName !== null && AgencyRiders::key((string) $currentName) === AgencyRiders::key($name);
    }

    /** Revisión de la S7: el motorizado se anotó en este pedido hoy (hora de Venezuela). */
    private function notedToday(Order $order): bool
    {
        $at = $order->getOriginal('rider_at');

        return $at !== null && Carbon::parse($at)->isSameDay(now());
    }

    // ── Los permisos ───────────────────────────────────────────────────────────────────────────────────────────────

    /** La agencia: «Pedir permiso» para que el motorizado frenado salga hoy. Le llega al dueño. */
    public function ask(AgencyRider $rider, User $by, mixed $rawReason): array
    {
        $reason = trim((string) (is_scalar($rawReason) ? $rawReason : ''));
        if (mb_strlen($reason) < 3) {
            return ['ok' => false, 'message' => 'Escribe por qué lo necesitas hoy.'];
        }
        $eval = $this->forAgency((int) $rider->agency_id, collect([$rider]), [])['id:' . $rider->id];
        if (!$eval['blocked']) {
            return ['ok' => false, 'message' => "{$rider->name} puede salir: no hace falta pedir permiso."];
        }
        if ($eval['asked'] && !$eval['asked']['answered']) {
            return ['ok' => false, 'message' => 'Ya pediste permiso hoy. El dueño lo está revisando.'];
        }
        AgencyRiderEvent::create(['agency_rider_id' => $rider->id, 'agency_id' => $rider->agency_id, 'kind' => 'ask', 'reason' => mb_substr($reason, 0, 300),
            'user_id' => $by->id]);
        $agency = User::whereKey($rider->agency_id)->value('names') ?? 'Una agencia';
        AgencyRiderList::notifyOwner('Piden permiso para un motorizado frenado',
            "{$agency} pide que {$rider->name} salga hoy: «" . mb_substr($reason, 0, 160) . "». {$eval['owner_short']}. Decide en «Piezas en la calle».");

        return ['ok' => true, 'message' => 'Listo: le llegó al dueño. Mientras responde, elige a otro motorizado.'];
    }

    /** El dueño: «Dejar salir hoy», con su motivo (solo ese día). Le avisa a la agencia (sin el motivo: es del dueño). */
    public function pass(AgencyRider $rider, User $by, mixed $rawReason): array
    {
        $reason = trim((string) (is_scalar($rawReason) ? $rawReason : ''));
        if (mb_strlen($reason) < 3) {
            return ['ok' => false, 'message' => 'Escribe por qué lo dejas salir hoy.'];
        }
        $today = now()->toDateString();
        DB::transaction(function () use ($rider, $by, $reason, $today) {
            AgencyRiderEvent::create(['agency_rider_id' => $rider->id, 'agency_id' => $rider->agency_id, 'kind' => 'pass', 'reason' => mb_substr($reason, 0, 300),
                'user_id' => $by->id, 'pass_date' => $today]);
            AgencyRiderEvent::where('agency_rider_id', $rider->id)->where('kind', 'ask')->whereNull('answered_at')
                ->update(['answered_at' => now(), 'answered_by' => $by->id]);
        });
        try {
            // Revisión de la S7 (fidelidad 10): vale para cualquier razón del freno, no solo las piezas
            User::find($rider->agency_id)?->notify(new RiderNoticeNotification('Permiso del dueño',
                "El dueño dejó salir hoy a {$rider->name}. Mañana, si sigue con lo pendiente, otra vez no podrá llevar pedidos nuevos.", '/orders'));
        } catch (\Throwable $e) {
            report($e);
        }

        return ['ok' => true, 'message' => "{$rider->name} puede salir hoy."];
    }

    // ── Para el dueño ──────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * «Piezas en la calle» › «Motorizados»: el freno, los que piden permiso, los frenados (o los que se frenarían, con el freno
     * todavía apagado) y cuándo deja de frenar lo que espera tu decisión. Con nombre y teléfono (solo el dueño).
     */
    public function overview(): array
    {
        $rows = AgencyRiderList::ready() ? AgencyRider::active()->orderBy('agency_id')->orderBy('name')->get() : collect();
        $subjects = $rows->map(fn (AgencyRider $r) => ['key' => 'id:' . $r->id, 'agency_id' => (int) $r->agency_id, 'name' => $r->name, 'row' => $r])->values()->all();
        $eval = $this->evaluateMany($subjects);
        $agencies = User::whereIn('id', $rows->pluck('agency_id')->unique()->all())->pluck('names', 'id');

        $riders = [];
        foreach ($rows as $r) {
            $e = $eval['id:' . $r->id];
            if ($e['reasons'] === [] && $e['asked'] === null && $e['pass'] === null) {
                continue;
            }
            $riders[] = [
                'id' => (int) $r->id, 'name' => $r->name, 'phone' => $r->phone, 'agency_id' => (int) $r->agency_id,
                'agency' => $agencies[$r->agency_id] ?? '—',
                'blocked' => $e['blocked'], 'reasons' => array_map(fn ($x) => ['kind' => $x['kind'], 'text' => $x['text'], 'short' => $x['short']], $e['reasons']),
                'short' => $e['owner_short'], 'pass' => $e['pass'], 'asked' => $e['asked'],
            ];
        }
        usort($riders, fn ($a, $b) => [$b['asked'] !== null && !$b['asked']['answered'], $b['blocked'], $a['agency'], $a['name']]
            <=> [$a['asked'] !== null && !$a['asked']['answered'], $a['blocked'], $b['agency'], $b['name']]);

        return ['brake' => self::state(), 'riders' => $riders];
    }

    /**
     * Revisión de la S7 (fidelidad 5): para «Tu día» › «Seguridad del inventario: N por decidir» (la tarea de la S8, una sola
     * para todo, como dice el estudio): los permisos que piden hoy las agencias y que siguen sin respuesta, solo de los
     * motorizados que siguen frenados. Se deciden en «Piezas en la calle» › «Motorizados».
     *
     * @return array{count: int, items: list<array{rider_id: int, rider: string, agency: string, reason: string, short: ?string}>}
     */
    public static function forDay(): array
    {
        if (!AgencyRiderList::ready() || !self::on()) {
            return ['count' => 0, 'items' => []];
        }
        $asks = AgencyRiderEvent::where('kind', 'ask')->whereNull('answered_at')->where('created_at', '>=', now()->startOfDay())->orderBy('id')->get()
            ->unique('agency_rider_id')->values();
        $rows = $asks->isEmpty() ? collect() : AgencyRider::whereIn('id', $asks->pluck('agency_rider_id')->all())->get()->keyBy('id');
        if ($rows->isEmpty()) {
            return ['count' => 0, 'items' => []];
        }
        $eval = app(self::class)->evaluateMany($rows->map(fn (AgencyRider $r) => ['key' => 'id:' . $r->id, 'agency_id' => (int) $r->agency_id, 'name' => $r->name, 'row' => $r])
            ->values()->all());
        $agencies = User::whereIn('id', $rows->pluck('agency_id')->unique()->all())->pluck('names', 'id');
        $items = [];
        foreach ($asks as $a) {
            $r = $rows[$a->agency_rider_id] ?? null;
            if ($r === null || !($eval['id:' . $r->id]['blocked'] ?? false)) {
                continue; // ya volvió lo suyo o ya lo dejaste salir
            }
            $items[] = ['rider_id' => (int) $r->id, 'rider' => $r->name, 'agency' => (string) ($agencies[$r->agency_id] ?? '—'), 'reason' => (string) $a->reason,
                'short' => $eval['id:' . $r->id]['owner_short']];
        }

        return ['count' => count($items), 'items' => $items];
    }

    /**
     * Cada hora: la pieza que la agencia te pasó («La tiene el cliente») y espera tu decisión más de 48 horas deja de frenar a su
     * motorizado, y te avisa una vez («tu demora no castiga a la agencia»). Solo con el freno encendido. Revisión de la S7
     * (fidelidad 7 y regresiones 3): una sola campanita por pasada, con todas las piezas juntas (el día que se enciende el freno
     * no llegan de a una); cada pieza queda anotada igual (lapsed), para no avisarla otra vez.
     */
    public function tick(): int
    {
        if (!self::on()) {
            return 0;
        }
        $cases = CustodyCase::whereIn('kind', CustodyCases::RIDER_KINDS)->whereNotNull('rider_name')->where('status', 'late')->where('no_reason', 'client_has')
            ->get()->filter(fn (CustodyCase $c) => $this->ownerLapsed($c));
        if ($cases->isEmpty()) {
            return 0;
        }
        $done = AgencyRiderEvent::where('kind', 'lapsed')->whereIn('case_id', $cases->pluck('id')->all())->pluck('case_id')->map(fn ($id) => (int) $id)->flip();
        $new = $cases->reject(fn (CustodyCase $c) => isset($done[(int) $c->id]))->values();
        if ($new->isEmpty()) {
            return 0;
        }
        $orders = Order::whereIn('id', $new->pluck('order_id')->filter()->unique()->all())->pluck('name', 'id');
        $agencies = User::whereIn('id', $new->pluck('agency_id')->unique()->all())->pluck('names', 'id');
        $lines = [];
        foreach ($new as $c) {
            $line = '#' . ltrim((string) ($orders[$c->order_id] ?? $c->order_id), '#') . " ({$c->rider_name}, " . ($agencies[$c->agency_id] ?? 'la agencia') . ')';
            AgencyRiderEvent::create(['agency_rider_id' => $c->getAttribute('agency_rider_id'), 'agency_id' => $c->agency_id, 'kind' => 'lapsed',
                'reason' => mb_substr("La pieza del {$line} espera tu decisión hace más de 2 días: ya no frena a {$c->rider_name}.", 0, 300), 'case_id' => $c->id]);
            $lines[] = $line;
        }
        $n = count($lines);
        AgencyRiderList::notifyOwner($n === 1 ? 'Una pieza ya no frena a su motorizado' : "{$n} piezas ya no frenan a su motorizado",
            ($n === 1 ? 'La agencia te pasó esta pieza y espera tu decisión hace más de 2 días' : "La agencia te pasó estas {$n} piezas y esperan tu decisión hace más de 2 días")
            . ': ' . implode(', ', array_slice($lines, 0, 5)) . ($n > 5 ? ' y ' . ($n - 5) . ' más' : '')
            . '. Ya no frenan a su motorizado. Decídelas en «Piezas en la calle».');

        return $n;
    }
}
