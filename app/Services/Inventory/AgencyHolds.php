<?php

namespace App\Services\Inventory;

use App\Models\AgencyCharge;
use App\Models\AgencyWeeklyClosure;
use App\Models\CustodyCase;
use App\Models\DeliveryCheck;
use App\Services\Clients\UnreportedSales;
use App\Support\SchemaCheck;
use Illuminate\Support\Facades\DB;

/**
 * CLIENTE · S5, «Lo retenido» (estudio de la seguridad del inventario, pregunta 12: «¿Lo retenido en el cierre? Sí, con
 * Soltar»). Mientras el dueño no decide, el cierre de la agencia no paga lo que podría tener que descontarle:
 * - lo que está en duda: cada posible venta no reportada (el cliente tocó «Sí, me lo entregaron») sin decidir o en «Esperar»,
 *   al precio de venta del pedido, y cada pieza que no volvió (vencida, perdida en la calle o que «la tiene el cliente») sin
 *   decidir, al precio de venta de la pieza;
 * - se guarda como un descuento de clase «hold» (agency_charges.kind) y se reserva en su cierre listo como cualquier descuento
 *   (AgencyCharges::assign): se paga el resto;
 * - cuando el dueño decide (o toca «Soltar»), lo retenido se suelta: si el cierre todavía no se pagó, desaparece; si ya se pagó
 *   con eso retenido, se le devuelve en el siguiente cierre (un «release», con monto negativo). Si decide cobrar, el cobro va
 *   aparte (su propio descuento), así que nunca se cobra dos veces;
 * - «Soltar» paga lo retenido sin decidir y no se vuelve a retener esa misma cosa.
 * La agencia ve una línea «Retenido hasta que el dueño decida», sin el pedido ni de dónde salió la duda.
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
     * Lo que tiene que quedar retenido de una agencia ahora: clave => monto.
     * @return array<string, array{amount: float, check_id: ?int, case_id: ?int}>
     */
    public function desired(int $agencyId): array
    {
        $out = [];
        $orders = []; // los pedidos ya retenidos por su venta no reportada: su pieza no se retiene otra vez (la venta ya la incluye)
        if (SchemaCheck::hasTable('delivery_checks')) {
            $checks = DeliveryCheck::where('agency_id', $agencyId)->whereNotNull('alarm_at')
                ->where(fn ($q) => $q->whereNull('decision')->orWhere('decision', 'wait'))->get();
            foreach ($checks as $c) {
                $out["check:{$c->id}"] = ['amount' => UnreportedSales::salePrice((int) $c->order_id), 'check_id' => (int) $c->id, 'case_id' => null];
                $orders[(int) $c->order_id] = true;
            }
        }
        if (SchemaCheck::hasTable('custody_cases')) {
            $today = now()->startOfDay();
            $cases = CustodyCase::where('agency_id', $agencyId)->whereIn('kind', CustodyCases::RETURN_KINDS)->whereIn('status', CustodyCases::OPEN)
                ->where(fn ($q) => $q->where('status', 'missing')->orWhere('no_reason', 'client_has')
                    ->orWhere(fn ($w) => $w->where('status', 'late')->where('late_at', '<', $today)))->get();
            foreach ($cases as $c) {
                if (isset($orders[(int) $c->order_id])) {
                    continue;
                }
                $out["case:{$c->id}"] = ['amount' => round(max(1, $c->remaining()) * AgencyCharges::salePrice($c), 2), 'check_id' => null, 'case_id' => (int) $c->id];
            }
        }

        return $out;
    }

    /** Pone al día lo retenido de una agencia: retiene lo nuevo en duda y suelta lo que ya se decidió. */
    public function sync(int $agencyId): void
    {
        if (!$agencyId || !self::enabled()) {
            return;
        }
        DB::transaction(function () use ($agencyId) {
            $desired = $this->desired($agencyId);
            $open = AgencyCharge::where('agency_id', $agencyId)->where('kind', self::KIND_HOLD)->whereNull('settled_at')
                ->whereIn('status', ['pending', 'applied'])->get()->keyBy('hold_key');
            $released = AgencyCharge::where('agency_id', $agencyId)->where('kind', self::KIND_HOLD)->whereNotNull('released_at')->pluck('hold_key')->flip();
            foreach ($desired as $key => $item) {
                if (isset($open[$key]) || isset($released[$key]) || $item['amount'] <= 0) {
                    continue;
                }
                AgencyCharge::create([
                    'agency_id' => $agencyId, 'kind' => self::KIND_HOLD, 'hold_key' => $key, 'delivery_check_id' => $item['check_id'],
                    'custody_case_id' => $item['case_id'], 'quantity' => 1, 'amount_usd' => $item['amount'], 'description' => self::DESCRIPTION,
                    'status' => 'pending',
                ]);
            }
            foreach ($open as $key => $hold) {
                if (!isset($desired[$key])) {
                    $this->settle($hold, null);
                }
            }
        });
    }

    /** La sincroniza y pone al día la deuda de su cierre listo para pago (si lo hay). Lo llaman las decisiones. */
    public function syncAgency(int $agencyId): void
    {
        if (!$agencyId) {
            return;
        }
        try {
            $this->sync($agencyId);
            $closure = AgencyWeeklyClosure::where('agency_id', $agencyId)->where('status', AgencyWeeklyClosure::READY)->orderBy('period_start')->first();
            if ($closure) {
                app(\App\Services\Finance\AgencyCash::class)->syncClosure($closure);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Todas las agencias con algo retenido o en duda (el comando de cada minuto). */
    public function syncAll(): void
    {
        if (!self::enabled()) {
            return;
        }
        $agencies = AgencyCharge::where('kind', self::KIND_HOLD)->whereNull('settled_at')->pluck('agency_id');
        if (SchemaCheck::hasTable('delivery_checks')) {
            $agencies = $agencies->concat(DeliveryCheck::whereNotNull('alarm_at')->whereNull('decision')->whereNotNull('agency_id')->pluck('agency_id'));
        }
        $agencies = $agencies->concat(AgencyWeeklyClosure::where('status', AgencyWeeklyClosure::READY)->pluck('agency_id'));
        foreach ($agencies->map(fn ($id) => (int) $id)->unique()->filter() as $agencyId) {
            $this->syncAgency($agencyId);
        }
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
        DB::transaction(fn () => $this->settle($hold, $by, true));
        $this->syncAgency((int) $hold->agency_id);

        return ['ok' => true, 'message' => $hold->fresh()->status === 'cancelled'
            ? 'Listo: se paga en este cierre.' : 'Listo: se le devuelve en el próximo cierre.'];
    }
}
