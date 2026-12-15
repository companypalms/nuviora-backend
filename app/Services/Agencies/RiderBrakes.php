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
 * - la pieza vencida espera la decisión del dueño más de 48 horas: su demora no castiga a la agencia (le avisa una vez);
 * - es el mismo pedido que ya lleva (de «Asignado a repartidor» a «En ruta», o la novedad que vuelve a salir con él) o la
 *   pieza que frena es de ese mismo pedido (la pregunta de la S1 «¿Está aquí?» la resuelve).
 * Se destraba solo cuando la pieza llega (la agencia toca «Llegó») o el dueño decide. La agencia puede «Pedir permiso», con un
 * motivo que le llega al dueño. Solo frena a la agencia (Admin, Gerente y Master no eligen motorizados de la lista). Frena una
 * salida, nunca a la agencia entera (recomendada de la pregunta 14: frenaría las ventas de todos los clientes).
 */
final class RiderBrakes
{
    /** Desde cuándo frena (vacío: apagado). La migración de la S7 lo pone 14 días después de publicar. */
    public const SETTING = 'riders.brake_from';

    /** La venta cobrada y las pérdidas se miran en estos días. */
    public const DAYS = 30;

    /** Lo que espera la decisión del dueño más de estas horas deja de frenar. */
    public const OWNER_HOURS = 48;

    /** La segunda pérdida en 30 días frena (la primera no). */
    public const LOSSES = 2;

    /** Los estados de donde sale el mismo pedido que el motorizado ya lleva (no es un pedido nuevo). */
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
     * con el freno encendido, y no si es el mismo pedido que ya lleva.
     */
    public function check(Order $order, ?string $from, ?int $agencyId, string $name, ?AgencyRider $row): ?array
    {
        if (!$agencyId || !self::on()) {
            return null;
        }
        if (in_array($from, self::SAME_OUTING, true) && $this->sameRider($order, $name, $row)) {
            return null; // el mismo pedido que ya lleva: no es un pedido nuevo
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

    /** Los nombres de los motorizados frenados de la agencia (menos uno), para marcar al nuevo como dudoso. */
    public function brakedIn(int $agencyId, int $exceptId): array
    {
        $rows = AgencyRider::active()->where('agency_id', $agencyId)->where('id', '!=', $exceptId)->get();
        $eval = $this->forAgency($agencyId, $rows, []);

        return $rows->filter(fn (AgencyRider $r) => $eval['id:' . $r->id]['blocked'])->pluck('name')->values()->all();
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
        $ready = AgencyRiderList::ready();

        // Quiénes son «el mismo»: el de la lista y los que tienen su teléfono (en cualquier agencia, también los quitados), con
        // sus nombres de ahora y los de antes de corregirlos. Las piezas de antes de la S6 no tienen el motorizado de la lista:
        // se reconocen por la agencia y el nombre
        $keys = collect($subjects)->map(fn ($s) => $s['row']?->phone_key)->filter()->unique()->values()->all();
        $siblings = $ready && $keys ? AgencyRider::whereIn('phone_key', $keys)->get()->groupBy('phone_key') : collect();
        $formerNames = $ready && $siblings->isNotEmpty()
            ? AgencyRiderEvent::whereIn('agency_rider_id', $siblings->flatten()->pluck('id')->all())->where('kind', 'edit')->get(['agency_rider_id', 'data'])
                ->groupBy('agency_rider_id')->map(fn ($g) => $g->map(fn ($e) => $e->data['name'] ?? null)->filter()->values()->all())
            : collect();
        $identities = [];
        foreach ($subjects as $s) {
            $ids = [];
            $pairs = [$s['agency_id'] . '|' . AgencyRiders::key($s['name']) => true];
            $rows = $s['row'] ? ($siblings[$s['row']->phone_key] ?? collect([$s['row']])) : collect();
            foreach ($rows as $r) {
                $ids['id:' . $r->id] = true;
                $pairs[$r->agency_id . '|' . AgencyRiders::key($r->name)] = true;
                foreach ($formerNames[$r->id] ?? [] as $former) {
                    $pairs[$r->agency_id . '|' . AgencyRiders::key((string) $former)] = true;
                }
            }
            $identities[$s['key']] = ['ids' => $ids, 'pairs' => $pairs];
        }
        $agencies = collect($identities)->flatMap(fn ($i) => array_map(fn ($p) => (int) strstr($p, '|', true), array_keys($i['pairs'])))->unique()->values()->all();

        // Las piezas que pueden frenar: vencidas, lo que «Falta» y las perdidas en la calle de los últimos 30 días
        $since = now()->subDays(self::DAYS);
        $cases = CustodyCase::whereIn('agency_id', $agencies)->whereIn('kind', CustodyCases::RIDER_KINDS)
            ->where(fn ($q) => $q->where('status', 'late')->orWhere('owed_state', 'missing')
                ->orWhere(fn ($w) => $w->where('no_reason', 'lost_street')->where('answered_at', '>=', $since)))
            ->orderBy('id')->get();
        $sales = $this->chargedSales($agencies, $since);
        $orderNames = Order::whereIn('id', $cases->pluck('order_id')->concat($sales->pluck('order_id'))->filter()->unique()->all())->pluck('name', 'id');

        // El permiso de hoy del dueño y lo que pidió la agencia hoy
        $today = now()->toDateString();
        $rowIds = collect($identities)->flatMap(fn ($i) => array_map(fn ($k) => (int) substr($k, 3), array_keys($i['ids'])))->unique()->values()->all();
        $events = $ready && $rowIds ? AgencyRiderEvent::whereIn('agency_rider_id', $rowIds)->whereIn('kind', ['ask', 'pass'])
            ->where(fn ($q) => $q->where('pass_date', $today)->orWhere(fn ($w) => $w->where('kind', 'ask')->where('created_at', '>=', now()->startOfDay())))
            ->orderBy('id')->get() : collect();

        $out = [];
        foreach ($subjects as $s) {
            $identity = $identities[$s['key']];
            $mine = fn ($riderId, $agencyId, $riderName) => $riderId !== null ? isset($identity['ids']['id:' . $riderId])
                : ($riderName !== null && isset($identity['pairs'][$agencyId . '|' . AgencyRiders::key((string) $riderName)]));
            $myCases = $cases->filter(fn (CustodyCase $c) => $mine($c->getAttribute('agency_rider_id'), $c->agency_id, $c->rider_name)
                && ($exceptOrderId === null || (int) $c->order_id !== $exceptOrderId));
            $mySales = $sales->filter(fn ($x) => $mine($x->agency_rider_id ?? null, $x->agency_id, $x->rider_name));
            $reasons = $this->reasons($s['name'], $myCases, $mySales, $orderNames);
            $myIds = array_map(fn ($k) => (int) substr($k, 3), array_keys($identity['ids']));
            $pass = $events->where('kind', 'pass')->last(fn ($e) => in_array((int) $e->agency_rider_id, $myIds, true) && (string) $e->pass_date === $today);
            $ask = $events->where('kind', 'ask')->last(fn ($e) => $s['row'] && (int) $e->agency_rider_id === (int) $s['row']->id);
            $out[$s['key']] = $this->result($s, $reasons, $on, $state, $pass, $ask);
        }

        return $out;
    }

    /** La salida de cada motorizado: frenado o no, qué le dice a la agencia y cómo se destraba. */
    private function result(array $s, array $reasons, bool $on, array $state, ?AgencyRiderEvent $pass, ?AgencyRiderEvent $ask): array
    {
        $name = $s['name'];
        $blocked = $on && $reasons !== [] && $pass === null;
        $short = $reasons === [] ? null : implode(' · ', array_map(fn ($r) => $r['short'], $reasons));
        $texts = implode(' ', array_map(fn ($r) => $r['text'], $reasons));
        $until = collect($reasons)->every(fn ($r) => $r['until'] !== null) && $reasons !== []
            ? collect($reasons)->max(fn ($r) => $r['until']->timestamp) : null;
        $untilText = $until ? Carbon::createFromTimestamp($until, config('app.timezone'))->format('d/m') : null;
        $hasLate = collect($reasons)->contains('kind', 'late');
        $message = $reasons === [] ? null
            : $texts . ' ' . ($hasLate ? 'Hasta que vuelva, no puede llevar pedidos nuevos.' : "Hasta el {$untilText} no puede llevar pedidos nuevos.");
        $how = $hasLate
            ? 'Se destraba solo cuando la pieza llegue a tu bodega (tócala en «Por recibir»). Mientras tanto, elige a otro motorizado o pide permiso al dueño.'
            : 'Elige a otro motorizado o pide permiso al dueño para que salga hoy.';

        return [
            'blocked' => $blocked,
            'reasons' => $reasons,
            'short' => $short,                            // «1 pieza sin devolver»
            'message' => $blocked ? $message : null,      // lo que dice el cuadro (y el servidor) cuando frena
            'how' => $blocked ? $how : null,              // cómo se destraba
            // Con el freno todavía apagado: el aviso de lo que va a pasar desde su fecha
            'warning' => !$on && $reasons !== [] && $state['scheduled']
                ? $texts . " Desde el {$state['date_text']}, mientras tenga eso, no podrá llevar pedidos nuevos." : null,
            'pass' => $pass ? ['reason' => $pass->reason, 'at' => $pass->created_at?->toIso8601String()] : null,
            'asked' => $ask ? ['reason' => $ask->reason, 'at' => $ask->created_at?->toIso8601String(), 'answered' => $ask->answered_at !== null] : null,
            'can_ask' => $blocked && $s['row'] !== null && ($ask === null || $ask->answered_at !== null),
            'rider_id' => $s['row']?->id,
            'name' => $name,
        ];
    }

    /**
     * Las razones, en palabras de la agencia (sin montos, sin decir cómo se comprobó nada): «Pedro tiene 1 pieza sin devolver
     * desde el 12/12 (#55529).»
     */
    private function reasons(string $name, Collection $cases, Collection $sales, Collection $orderNames): array
    {
        $label = fn ($orderId) => '#' . ltrim((string) ($orderNames[$orderId] ?? $orderId), '#');
        $out = [];

        // 1. Lo vencido (y lo que «Falta»), salvo lo que espera al dueño más de 48 horas
        $late = $cases->filter(fn (CustodyCase $c) => (($c->status === 'late' && $c->remaining() > 0)
                || ($c->owed_state === 'missing' && $c->no_reason !== 'lost_street' && (int) $c->owed_qty > 0))
            && !$this->ownerLapsed($c));
        if ($late->isNotEmpty()) {
            $pieces = $late->sum(fn (CustodyCase $c) => $c->status === 'late' ? $c->remaining() : (int) $c->owed_qty);
            $since = $late->map(fn (CustodyCase $c) => $c->status === 'late' ? ($c->late_at ?? $c->due_at) : $c->owed_missing_at)->filter()->min();
            $orders = $late->pluck('order_id')->filter()->unique()->take(3)->map($label)->implode(', ');
            $out[] = ['kind' => 'late', 'until' => null, 'orders' => $orders,
                'short' => $pieces === 1 ? '1 pieza sin devolver' : "{$pieces} piezas sin devolver",
                'text' => "{$name} tiene " . ($pieces === 1 ? '1 pieza' : "{$pieces} piezas") . ' sin devolver'
                    . ($since ? ' desde el ' . Carbon::parse($since)->format('d/m') : '') . ($orders !== '' ? " ({$orders})." : '.')];
        }

        // 2. Una venta no reportada cobrada en 30 días (S5): «se comprobó la entrega» (la agencia no ve cómo)
        if ($sales->isNotEmpty()) {
            $last = $sales->sortByDesc('decided_at')->first();
            $until = Carbon::parse($last->decided_at)->addDays(self::DAYS);
            $orders = $sales->pluck('order_id')->unique()->take(3)->map($label)->implode(', ');
            $out[] = ['kind' => 'sale', 'until' => $until, 'orders' => $orders,
                'short' => $sales->count() === 1 ? '1 entrega no reportada' : $sales->count() . ' entregas no reportadas',
                'text' => "{$name} tiene " . ($sales->count() === 1 ? 'un pedido' : $sales->count() . ' pedidos') . ' que se comprobó entregado sin reportarlo ('
                    . $orders . ', ' . Carbon::parse($last->decided_at)->format('d/m') . ').'];
        }

        // 3. La segunda pérdida en la calle en 30 días (la primera no frena)
        $lost = $cases->filter(fn (CustodyCase $c) => $c->no_reason === 'lost_street' && $c->answered_at !== null
            && $c->answered_at->gte(now()->subDays(self::DAYS)) && $c->decision !== 'found' && !in_array($c->status, ['returned', 'found'], true))
            ->sortByDesc('answered_at')->values();
        if ($lost->count() >= self::LOSSES) {
            $until = $lost[self::LOSSES - 1]->answered_at->copy()->addDays(self::DAYS);
            $orders = $lost->pluck('order_id')->filter()->unique()->take(3)->map($label)->implode(', ');
            $out[] = ['kind' => 'lost', 'until' => $until, 'orders' => $orders,
                'short' => $lost->count() . ' perdidas en la calle',
                'text' => "{$name} perdió {$lost->count()} piezas en la calle en 30 días ({$orders})."];
        }

        return $out;
    }

    /**
     * La pieza espera la decisión del dueño más de 48 horas: deja de frenar (su demora no castiga a la agencia). Le llega al
     * dueño al día siguiente de vencer (o en el momento, si la agencia dijo «La tiene el cliente» o si «Falta»); «Esperar»
     * cuenta desde que vuelve a preguntarle.
     */
    public function ownerLapsed(CustodyCase $c): bool
    {
        $since = $this->waitsOwnerSince($c);

        return $since !== null && now()->gte($since->copy()->addHours(self::OWNER_HOURS));
    }

    public function waitsOwnerSince(CustodyCase $c): ?Carbon
    {
        if ($c->status === 'late') {
            $since = $c->no_reason === 'client_has' && $c->answered_at ? $c->answered_at->copy()
                : ($c->late_at ? $c->late_at->copy()->startOfDay()->addDay() : null);
        } else {
            $since = $c->owed_missing_at?->copy();
        }
        if ($since !== null && $c->wait_until !== null && $c->wait_until->gt($since)) {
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
            "{$agency} pide que {$rider->name} salga hoy: «" . mb_substr($reason, 0, 160) . "». {$eval['short']}. Decide en «Piezas en la calle».");

        return ['ok' => true, 'message' => 'Listo: le llegó al dueño. Mientras responde, elige a otro motorizado.'];
    }

    /** El dueño: «Dejar salir hoy», con su motivo (solo ese día). Le avisa a la agencia. */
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
            User::find($rider->agency_id)?->notify(new RiderNoticeNotification('Permiso del dueño',
                "El dueño dejó salir hoy a {$rider->name}. Mañana, si sus piezas no volvieron, otra vez no podrá llevar pedidos nuevos.", '/orders'));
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
                'short' => $e['short'], 'pass' => $e['pass'], 'asked' => $e['asked'],
            ];
        }
        usort($riders, fn ($a, $b) => [$b['asked'] !== null && !$b['asked']['answered'], $b['blocked'], $a['agency'], $a['name']]
            <=> [$a['asked'] !== null && !$a['asked']['answered'], $a['blocked'], $b['agency'], $b['name']]);

        return ['brake' => self::state(), 'riders' => $riders];
    }

    /**
     * Cada hora: la pieza vencida que espera tu decisión más de 48 horas deja de frenar a su motorizado, y te avisa una vez
     * («tu demora no castiga a la agencia»). Solo con el freno encendido.
     */
    public function tick(): int
    {
        if (!self::on()) {
            return 0;
        }
        $cases = CustodyCase::whereIn('kind', CustodyCases::RIDER_KINDS)->whereNotNull('rider_name')
            ->where(fn ($q) => $q->where('status', 'late')->orWhere(fn ($w) => $w->where('owed_state', 'missing')->where(fn ($n) => $n->whereNull('no_reason')->orWhere('no_reason', '!=', 'lost_street'))))
            ->get()->filter(fn (CustodyCase $c) => $this->ownerLapsed($c));
        if ($cases->isEmpty()) {
            return 0;
        }
        $done = AgencyRiderEvent::where('kind', 'lapsed')->whereIn('case_id', $cases->pluck('id')->all())->pluck('case_id')->map(fn ($id) => (int) $id)->flip();
        $orders = Order::whereIn('id', $cases->pluck('order_id')->filter()->unique()->all())->pluck('name', 'id');
        $agencies = User::whereIn('id', $cases->pluck('agency_id')->unique()->all())->pluck('names', 'id');
        $n = 0;
        foreach ($cases as $c) {
            if (isset($done[(int) $c->id])) {
                continue;
            }
            $order = '#' . ltrim((string) ($orders[$c->order_id] ?? $c->order_id), '#');
            $text = "La pieza del {$order} ({$c->rider_name}, " . ($agencies[$c->agency_id] ?? 'la agencia') . ') espera tu decisión hace más de 2 días: '
                . "ya no frena a {$c->rider_name}. Decídela en «Piezas en la calle».";
            AgencyRiderEvent::create(['agency_rider_id' => $c->getAttribute('agency_rider_id'), 'agency_id' => $c->agency_id, 'kind' => 'lapsed',
                'reason' => mb_substr($text, 0, 300), 'case_id' => $c->id]);
            AgencyRiderList::notifyOwner('Una pieza ya no frena a su motorizado', $text);
            $n++;
        }

        return $n;
    }
}
