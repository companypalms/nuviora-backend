<?php

namespace App\Services\Inventory;

use App\Models\AgencyCharge;
use App\Models\AgencyWeeklyClosure;
use App\Models\CustodyCase;
use App\Models\DeliveryCheck;
use App\Models\User;
use App\Services\Clients\UnreportedSales;
use App\Support\SchemaCheck;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * CLIENTE · S5, «Lo retenido» (estudio de la seguridad del inventario, pregunta 12: «¿Lo retenido en el cierre? Sí, con
 * Soltar»). Mientras el dueño no decide, el cierre de la agencia no paga lo que podría tener que descontarle:
 * - lo que está en duda: cada posible venta no reportada (el cliente tocó «Sí, me lo entregaron») sin decidir o en «Esperar»,
 *   al precio de venta del pedido menos lo que ya se le cobró por su pieza, y cada pieza que no volvió y ya venció su plazo
 *   (vencida desde antes de hoy, perdida en la calle o que «la tiene el cliente») sin decidir, al precio de venta de la pieza;
 * - se guarda como un descuento de clase «hold» (agency_charges.kind) y se reserva en su cierre listo como cualquier descuento
 *   (AgencyCharges::assign): se paga el resto. Revisión 2: lo que nace después de aprobarse ese cierre espera al siguiente que
 *   se apruebe (AgencyCharges::waitsNextClosure): la agencia lo ve cambiar una vez por semana, no a la mañana siguiente;
 * - cuando el dueño decide (o toca «Soltar»), lo retenido se suelta: si el cierre todavía no se pagó, desaparece; si ya se pagó
 *   con eso retenido, se le devuelve en el siguiente cierre (un «release», con monto negativo). Si decide cobrar, el cobro va
 *   aparte (su propio descuento), así que nunca se cobra dos veces;
 * - «Soltar» paga lo retenido sin decidir y no se vuelve a retener esa misma cosa.
 *
 * Revisión (15/12/2026): lo NUEVO retenido se calcula una sola vez al día (`clientes:mensajes --retener`, 5:00 a. m.), no en el
 * momento en que el cliente toca el botón: si la línea apareciera minutos después, la agencia (y su motorizado, que sabe dónde
 * vive el cliente) sabría qué cliente habló. Soltar lo ya decidido sí pasa en el momento. La agencia ve una sola línea
 * «Retenido hasta que el dueño decida» por cierre, sin fecha, sin pedido y sin de dónde salió la duda
 * (AgencyCharges::forAgencyView), y solo cuando ya está reservada en su cierre listo para pago.
 */
class AgencyHolds
{
    public const KIND_HOLD = 'hold';
    public const KIND_RELEASE = 'release';
    public const DESCRIPTION = 'Retenido hasta que el dueño decida';
    public const RELEASE_DESCRIPTION = 'Se devuelve lo retenido en un cierre anterior';

    /** Funciona cuando su migración ya corrió (si el código llega antes, no hace nada). */
    public static function enabled(): bool
    {
        return SchemaCheck::hasColumn('agency_charges', 'kind') && SchemaCheck::hasColumn('agency_charges', 'hold_key');
    }

    /**
     * Si una pieza que no volvió ya venció su plazo: perdida en la calle, «la tiene el cliente» o vencida desde antes de hoy
     * (la agencia tiene el día en que venció para traerla). La pieza que todavía está en su plazo no cuenta: puede venir en
     * camino. Es el mismo criterio para lo retenido y para la «segunda señal» de una venta no reportada.
     */
    public static function isOverdue(CustodyCase $c): bool
    {
        if (!in_array($c->status, CustodyCases::OPEN, true)) {
            return false;
        }
        // Cierre de la .230 (con la P1S2, S2): la que llegó dañada sí volvió (está en la bodega, en revisión, con su foto) y la
        // decide el dueño aparte. Sigue abierta («missing», con damaged_at), pero no es una pieza que no volvió: no se retiene,
        // no es la segunda señal de una venta no reportada y el cobro de esa venta no la cierra
        if ($c->damaged_at !== null) {
            return false;
        }

        return $c->status === 'missing' || $c->no_reason === 'client_has'
            || ($c->status === 'late' && $c->late_at && Carbon::parse($c->late_at)->lt(now()->startOfDay()));
    }

    /**
     * Lo que tiene que quedar retenido de una agencia ahora: clave => monto.
     * @return array<string, array{amount: float, check_id: ?int, case_id: ?int}>
     */
    public function desired(int $agencyId): array
    {
        $out = [];
        $orders = []; // los pedidos ya retenidos (o cobrados) por su venta no reportada: su pieza no se retiene otra vez
        if (SchemaCheck::hasTable('delivery_checks')) {
            $checks = DeliveryCheck::where('agency_id', $agencyId)->whereNotNull('alarm_at')
                ->where(fn ($q) => $q->whereNull('decision')->orWhere('decision', 'wait'))->get();
            foreach ($checks as $c) {
                $orders[(int) $c->order_id] = true;
                // Revisión: menos lo que ya se le cobró por la pieza de ese pedido (no se retiene dos veces lo mismo)
                $amount = round(UnreportedSales::salePrice((int) $c->order_id) - UnreportedSales::alreadyCharged((int) $c->order_id), 2);
                if ($amount > 0) {
                    $out["check:{$c->id}"] = ['amount' => $amount, 'check_id' => (int) $c->id, 'case_id' => null];
                }
            }
            // la venta ya cobrada incluye su pieza (CustodyCases::decide la cierra con ese mismo cobro)
            foreach (DeliveryCheck::where('agency_id', $agencyId)->where('decision', 'charge')->pluck('order_id') as $orderId) {
                $orders[(int) $orderId] = true;
            }
        }
        if (SchemaCheck::hasTable('custody_cases')) {
            $cases = CustodyCase::where('agency_id', $agencyId)->whereIn('kind', CustodyCases::RETURN_KINDS)->whereIn('status', CustodyCases::OPEN)
                ->where(fn ($q) => $q->whereIn('status', ['late', 'missing'])->orWhere('no_reason', 'client_has'))->get()
                ->filter(fn (CustodyCase $c) => self::isOverdue($c));
            foreach ($cases as $c) {
                if (isset($orders[(int) $c->order_id])) {
                    continue;
                }
                $out["case:{$c->id}"] = ['amount' => round(max(1, $c->remaining()) * AgencyCharges::salePrice($c), 2), 'check_id' => null, 'case_id' => (int) $c->id];
            }
        }

        return $out;
    }

    /**
     * Pone al día lo retenido de una agencia: suelta lo que ya se decidió y, con $create, retiene lo nuevo en duda. Devuelve si
     * cambió algo (para no volver a calcular el cierre si no hace falta).
     */
    public function sync(int $agencyId, bool $create = true): bool
    {
        if (!$agencyId || !self::enabled()) {
            return false;
        }

        return DB::transaction(function () use ($agencyId, $create) {
            [$new, $settle] = $this->plan($agencyId);
            if ($create) {
                foreach ($new as $key => $item) {
                    AgencyCharge::create([
                        'agency_id' => $agencyId, 'kind' => self::KIND_HOLD, 'hold_key' => $key, 'delivery_check_id' => $item['check_id'],
                        'custody_case_id' => $item['case_id'], 'quantity' => 1, 'amount_usd' => $item['amount'], 'description' => self::DESCRIPTION,
                        'status' => 'pending',
                    ]);
                }
            }
            foreach ($settle as $hold) {
                $this->settle($hold, null);
            }

            return ($create && $new !== []) || $settle !== [];
        });
    }

    /**
     * Lo que haría sync(): [lo nuevo por retener (clave => item), lo retenido que hay que soltar (AgencyCharge)].
     * @return array{0: array<string, array{amount: float, check_id: ?int, case_id: ?int}>, 1: list<AgencyCharge>}
     */
    private function plan(int $agencyId): array
    {
        $desired = $this->desired($agencyId);
        $open = AgencyCharge::where('agency_id', $agencyId)->where('kind', self::KIND_HOLD)->whereNull('settled_at')
            ->whereIn('status', ['pending', 'applied'])->get()->keyBy('hold_key');
        $released = AgencyCharge::where('agency_id', $agencyId)->where('kind', self::KIND_HOLD)->whereNotNull('released_at')->pluck('hold_key')->flip();
        $new = array_filter($desired, fn ($item, $key) => !isset($open[$key]) && !isset($released[$key]) && $item['amount'] > 0, ARRAY_FILTER_USE_BOTH);
        $settle = $open->filter(fn (AgencyCharge $hold, $key) => !isset($desired[$key]))->values()->all();

        return [$new, $settle];
    }

    /**
     * Suelta (y, con $create, retiene lo nuevo) de una agencia y, si algo cambió, pone al día la deuda de su cierre listo para
     * pago. Lo llaman las decisiones del dueño (solo sueltan) y el cálculo de cada día (retiene).
     */
    public function syncAgency(int $agencyId, bool $create = false): void
    {
        if (!$agencyId) {
            return;
        }
        try {
            // Un candado por agencia: el cálculo del día, una decisión y «Soltar» no reparten los descuentos a la vez. El pago del
            // cierre no lo usa: lo cuida assign(), que reserva cada descuento solo si nadie lo tomó en el medio
            Cache::lock("agency-charges:{$agencyId}", 30)->block(10, function () use ($agencyId, $create) {
                if (!$this->sync($agencyId, $create)) {
                    return;
                }
                $closure = AgencyWeeklyClosure::where('agency_id', $agencyId)->where('status', AgencyWeeklyClosure::READY)->orderBy('period_start')->first();
                if ($closure) {
                    app(\App\Services\Finance\AgencyCash::class)->syncClosure($closure);
                }
            });
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Las agencias con algo retenido o en duda. */
    private function agencies()
    {
        $agencies = AgencyCharge::where('kind', self::KIND_HOLD)->whereNull('settled_at')->whereIn('status', ['pending', 'applied'])->pluck('agency_id');
        if (SchemaCheck::hasTable('delivery_checks')) {
            $agencies = $agencies->concat(DeliveryCheck::whereNotNull('alarm_at')->where(fn ($q) => $q->whereNull('decision')->orWhere('decision', 'wait'))
                ->whereNotNull('agency_id')->pluck('agency_id'));
        }
        if (SchemaCheck::hasTable('custody_cases')) {
            $agencies = $agencies->concat(CustodyCase::whereIn('kind', CustodyCases::RETURN_KINDS)->whereIn('status', CustodyCases::OPEN)
                ->where(fn ($q) => $q->whereIn('status', ['late', 'missing'])->orWhere('no_reason', 'client_has'))->pluck('agency_id'));
        }

        return $agencies->map(fn ($id) => (int) $id)->unique()->filter()->values();
    }

    /**
     * Una vez al día (`clientes:mensajes --retener`): retiene lo nuevo en duda de cada agencia y suelta lo decidido. Con $dryRun
     * solo dice cuánto retendría y soltaría por agencia, sin cambiar nada.
     * @return list<array{agency: string, hold: float, holds: int, release: float, releases: int}>
     */
    public function syncAll(bool $dryRun = false): array
    {
        if (!self::enabled()) {
            return [];
        }
        $out = [];
        $names = User::whereIn('id', $agencies = $this->agencies())->pluck('names', 'id');
        foreach ($agencies as $agencyId) {
            [$new, $settle] = $this->plan($agencyId);
            if ($new === [] && $settle === []) {
                continue;
            }
            $out[] = ['agency' => (string) ($names[$agencyId] ?? "Agencia {$agencyId}"), 'hold' => round(array_sum(array_column($new, 'amount')), 2),
                'holds' => count($new), 'release' => round(collect($settle)->sum(fn ($h) => (float) $h->amount_usd), 2), 'releases' => count($settle)];
            if (!$dryRun) {
                $this->syncAgency($agencyId, true);
            }
        }

        return $out;
    }

    /**
     * Lo retenido se resuelve: si su cierre todavía no se pagó, se quita; si ya se pagó con eso retenido, se le devuelve en el
     * siguiente cierre. Con $released, fue «Soltar» del dueño: esa cosa no se vuelve a retener.
     */
    public function settle(AgencyCharge $hold, ?int $by, bool $released = false): void
    {
        $release = $released ? ['released_at' => now(), 'released_by' => $by] : [];
        if ($hold->status === 'pending') {
            $hold->update(['status' => 'cancelled', 'closure_id' => null, 'cancelled_at' => now(), 'cancelled_by' => $by,
                'cancel_reason' => $released ? 'El dueño lo soltó' : 'Ya se decidió', 'settled_at' => now()] + $release);

            return;
        }
        if ($hold->status === 'applied') {
            AgencyCharge::create([
                'agency_id' => $hold->agency_id, 'kind' => self::KIND_RELEASE, 'hold_key' => $hold->hold_key, 'delivery_check_id' => $hold->delivery_check_id,
                'custody_case_id' => $hold->custody_case_id, 'quantity' => 1, 'amount_usd' => -abs((float) $hold->amount_usd),
                'description' => self::RELEASE_DESCRIPTION, 'status' => 'pending', 'created_by' => $by,
            ]);
            $hold->update(['settled_at' => now()] + $release);
        }
    }

    /** «Soltar»: el dueño paga lo retenido sin decidir. */
    public function release(AgencyCharge $hold, int $by): array
    {
        if (($hold->kind ?? 'charge') !== self::KIND_HOLD || $hold->settled_at || !in_array($hold->status, ['pending', 'applied'], true)) {
            return ['ok' => false, 'message' => 'Eso no está retenido.'];
        }
        $agencyId = (int) $hold->agency_id;
        // CLIENTE (revisión 2): con el mismo candado que el cálculo de las 5:00 y las decisiones (syncAgency)
        Cache::lock("agency-charges:{$agencyId}", 30)->block(10, function () use ($hold, $by, $agencyId) {
            DB::transaction(fn () => $this->settle($hold, $by, true));
            $closure = AgencyWeeklyClosure::where('agency_id', $agencyId)->where('status', AgencyWeeklyClosure::READY)->orderBy('period_start')->first();
            if ($closure) {
                app(\App\Services\Finance\AgencyCash::class)->syncClosure($closure);
            }
        });

        return ['ok' => true, 'message' => $hold->fresh()->status === 'cancelled'
            ? 'Listo: se paga en este cierre.' : 'Listo: se le devuelve en el próximo cierre.'];
    }
}
