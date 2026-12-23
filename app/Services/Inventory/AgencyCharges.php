<?php

namespace App\Services\Inventory;

use App\Models\AgencyCharge;
use App\Models\AgencyWeeklyClosure;
use App\Models\CustodyCase;
use App\Models\User;
use App\Support\DbRetry;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * .206 El descuento a la agencia (dueño, 05/12/2026: "precio de venta. apruebo"): cuando el dueño decide «Descontar a la
 * agencia» en un faltante, el monto (al precio de venta; lo puede cambiar) queda por descontar. Se reserva en el cierre
 * semanal de esa agencia que está listo para pago (la deuda con la agencia baja), en orden, mientras alcance; lo que no
 * alcanza pasa a la semana siguiente. Al pagar el cierre queda descontado. Mientras no se pague, se puede deshacer.
 */
class AgencyCharges
{
    /** El precio de venta de las piezas de un caso: el del pedido si lo hay; si no, el del producto. */
    public static function salePrice(CustodyCase $case): float
    {
        if ($case->order_id) {
            $line = DB::table('order_products')->where('order_id', $case->order_id)->where('product_id', $case->product_id)
                ->when($case->variant_id, fn ($q) => $q->where('variant_id', $case->variant_id))->first();
            if ($line && isset($line->price) && (float) $line->price > 0) {
                return (float) $line->price;
            }
        }
        return (float) DB::table('products')->where('id', $case->product_id)->value('price');
    }

    /** El dueño decidió «Descontar a la agencia»: queda por descontar (y se reserva en su cierre listo, si lo hay). */
    public function create(CustodyCase $case, int $qty, ?float $amount, ?int $by, string $source): AgencyCharge
    {
        $amount = round($amount ?? $qty * self::salePrice($case), 2);
        if ($amount < 0) {
            throw ValidationException::withMessages(['amount' => 'El monto no puede ser negativo.']);
        }
        $charge = AgencyCharge::create([
            'agency_id' => $case->agency_id,
            'custody_case_id' => $case->id,
            'product_id' => $case->product_id,
            'variant_id' => $case->variant_id,
            'quantity' => $qty,
            'amount_usd' => $amount,
            'description' => mb_substr("{$qty} × " . self::pieceName($case) . " · {$source}", 0, 300),
            'status' => 'pending',
            'created_by' => $by,
        ]);
        $this->resync((int) $case->agency_id);

        return $charge;
    }

    /** Deshacer un descuento que todavía no se pagó. */
    public function cancel(AgencyCharge $charge, int $by, ?string $reason = null): void
    {
        // CLIENTE (S5): lo retenido se suelta con «Soltar» (AgencyHolds) y lo devuelto de lo retenido no se deshace
        if (($charge->kind ?? 'charge') === AgencyHolds::KIND_HOLD) {
            throw ValidationException::withMessages(['charge' => 'Eso está retenido hasta que decidas: usa «Soltar» para pagarlo.']);
        }
        if (($charge->kind ?? 'charge') === AgencyHolds::KIND_RELEASE) {
            throw ValidationException::withMessages(['charge' => 'Eso es lo retenido que se le devuelve a la agencia: no se deshace.']);
        }
        if ($charge->status !== 'pending') {
            throw ValidationException::withMessages(['charge' => $charge->status === 'applied' ? 'Ese descuento ya se hizo: el cierre está pagado.' : 'Ese descuento ya estaba deshecho.']);
        }
        // CLIENTE (revisión): el cobro de una venta que también cerró la pieza que no volvió (salió del stock con ese cobro) no se
        // deshace: la pieza quedaría fuera del stock sin que nadie la pague
        if (($charge->delivery_check_id ?? null) && \App\Services\Clients\UnreportedSales::closedPieces((int) $charge->id)->isNotEmpty()) {
            throw ValidationException::withMessages(['charge' => 'Ese cobro también cerró la pieza que no volvió (salió del stock con él): no se puede deshacer.']);
        }
        // Todo junto o nada: si el cierre de esa semana cambia justo en ese instante, se intenta otra vez, y el cobro no queda deshecho a medias
        try {
            retry(3, fn () => $this->cancelNow($charge, $by, $reason), 150, fn (\Throwable $e) => self::retriable($e));
        } catch (\Throwable $e) {
            if (!self::retriable($e)) {
                throw $e;
            }
            report($e);
            throw ValidationException::withMessages(['charge' => 'El cierre de esa semana cambió mientras tanto: intenta otra vez.']);
        }
        $this->resync((int) $charge->agency_id);
    }

    private static function retriable(\Throwable $e): bool
    {
        // Laravel envuelve el choque en DeadlockException cuando la transacción era de adentro
        return $e instanceof DomainException || DbRetry::isConflict($e) || ($e->getPrevious() && DbRetry::isConflict($e->getPrevious()));
    }

    private function cancelNow(AgencyCharge $charge, int $by, ?string $reason): void
    {
        $sales = ($charge->delivery_check_id ?? null) ? app(\App\Services\Clients\UnreportedSales::class) : null;
        $closureIds = $sales?->closuresToUndo((int) $charge->delivery_check_id) ?? [];
        DB::transaction(function () use ($charge, $by, $reason, $sales, $closureIds) {
            // Primero los cierres (AgencyTrips), después el cobro, que se vuelve a leer
            if ($closureIds !== []) {
                AgencyWeeklyClosure::whereIn('id', $closureIds)->orderBy('id')->lockForUpdate()->get(['id']);
            }
            $charge->setRawAttributes(AgencyCharge::whereKey($charge->id)->lockForUpdate()->firstOrFail()->getAttributes(), true);
            if ($charge->status !== 'pending') {
                throw ValidationException::withMessages(['charge' => $charge->status === 'applied' ? 'Ese descuento ya se hizo: el cierre está pagado.' : 'Ese descuento ya estaba deshecho.']);
            }
            $charge->update(['status' => 'cancelled', 'closure_id' => null, 'cancelled_at' => now(), 'cancelled_by' => $by, 'cancel_reason' => $reason ? mb_substr($reason, 0, 300) : null]);
            // CLIENTE (S5): deshacer el cobro de una venta no reportada la vuelve a «por decidir» (y sus carreras vuelven a pagarse)
            $sales?->undo((int) $charge->delivery_check_id, $by);
        });
    }

    /**
     * Reserva en este cierre (listo para pago, sin pagar) los descuentos de su agencia, del más viejo al más nuevo, mientras
     * quepan en su monto final. Devuelve el total reservado. Un cierre que no está listo suelta lo suyo.
     */
    public function assign(AgencyWeeklyClosure $closure): float
    {
        if ($closure->status === AgencyWeeklyClosure::PAID) {
            return (float) AgencyCharge::where('closure_id', $closure->id)->where('status', 'applied')->sum('amount_usd');
        }
        $ready = $closure->status === AgencyWeeklyClosure::READY && $closure->final_approved_total !== null;
        AgencyCharge::where('closure_id', $closure->id)->where('status', 'pending')->update(['closure_id' => null]);
        if (!$ready) {
            return 0.0;
        }
        // Lo reservado en otro cierre listo de la misma agencia se queda allá. CLIENTE (revisión): cabe lo que falta por pagar del
        // cierre: si una parte ya se le pagó (con el efectivo que entregó, «Liquidar efectivo»), no se le reserva más que el resto
        $paid = (float) \App\Models\AccountPayable::where('source_type', \App\Services\Finance\AgencyCash::SOURCE_CLOSURE)->where('source_id', $closure->id)
            ->whereNull('voided_at')->value('paid_amount');
        $room = (float) $closure->final_approved_total - $paid;
        $total = 0.0;
        // CLIENTE (revisión 2): primero lo que se le devuelve (los montos negativos: siempre caben y le dejan más lugar al resto);
        // después los descuentos, del más viejo al más nuevo, mientras quepan (.206). Lo nuevo retenido que nació después de
        // aprobar este cierre espera al siguiente: si apareciera en un cierre ya aprobado la mañana siguiente, la agencia sabría
        // qué cliente habló (waitsNextClosure)
        $pending = AgencyCharge::where('agency_id', $closure->agency_id)->where('status', 'pending')->whereNull('closure_id')->orderBy('id')->get()
            ->reject(fn (AgencyCharge $c) => self::waitsNextClosure($c, $closure))
            ->sortBy(fn (AgencyCharge $c) => [(float) $c->amount_usd < 0 ? 0 : 1, (int) $c->id]);
        foreach ($pending as $charge) {
            if ((float) $charge->amount_usd > 0 && $total + $charge->amount_usd > $room + 0.004) {
                break;
            }
            // solo si nadie lo tomó en el medio (otro cierre, el pago)
            if (AgencyCharge::whereKey($charge->id)->where('status', 'pending')->whereNull('closure_id')->update(['closure_id' => $closure->id]) === 1) {
                $total += $charge->amount_usd;
            }
        }

        return round($total, 2);
    }

    /**
     * CLIENTE (revisión 2): lo retenido que nació después de que se aprobó este cierre no se reserva en él: espera al siguiente
     * (que se aprueba después). Así la agencia solo ve cambiar lo retenido al aprobarse un cierre, una vez por semana, y no a la
     * mañana siguiente de que un cliente tocó «Sí, me lo entregaron».
     */
    public static function waitsNextClosure(AgencyCharge $charge, ?AgencyWeeklyClosure $closure): bool
    {
        return ($charge->kind ?? 'charge') === AgencyHolds::KIND_HOLD && $closure?->approved_at !== null
            && $charge->created_at !== null && $charge->created_at->gt($closure->approved_at);
    }

    /** Al pagar el cierre: lo reservado queda descontado. Devuelve el total. */
    public function applyOnPay(AgencyWeeklyClosure $closure): float
    {
        $charges = AgencyCharge::where('closure_id', $closure->id)->where('status', 'pending')->get();
        foreach ($charges as $charge) {
            $charge->update(['status' => 'applied', 'applied_at' => now()]);
        }
        $total = round((float) AgencyCharge::where('closure_id', $closure->id)->where('status', 'applied')->sum('amount_usd'), 2);
        $closure->update(['charges_total' => $total ?: null]);

        return $total;
    }

    /** Lo que se descuenta (o se descontó) de un cierre, como lo leen las pantallas. */
    public function forClosure(AgencyWeeklyClosure $closure): array
    {
        return AgencyCharge::where('closure_id', $closure->id)->whereIn('status', ['pending', 'applied'])->orderBy('id')->get()
            ->map(fn (AgencyCharge $c) => $this->present($c))->values()->all();
    }

    /** Los descuentos de una agencia (los de los últimos 60 días y todo lo pendiente). */
    public function forAgency(int $agencyId): array
    {
        return AgencyCharge::where('agency_id', $agencyId)
            ->where(fn ($q) => $q->where('status', 'pending')->orWhere('updated_at', '>=', now()->subDays(60)))
            ->orderByDesc('id')->get()->map(fn (AgencyCharge $c) => $this->present($c))->values()->all();
    }

    /**
     * CLIENTE (revisión): lo que ve la AGENCIA de sus descuentos («Cierres / Servicios»). Los faltantes y las ventas no
     * reportadas, uno por uno con su justificante (como hasta ahora). Lo retenido y lo que se le devuelve de lo retenido, en una
     * sola línea por cierre, sin fecha, sin pedido y sin de dónde salió la duda; y lo retenido solo cuando ya está reservado en
     * su cierre listo para pago (antes, nada). Así no puede saber qué cliente habló ni cuándo.
     */
    public function forAgencyView(int $agencyId): array
    {
        $rows = AgencyCharge::where('agency_id', $agencyId)
            ->where(fn ($q) => $q->where('status', 'pending')->orWhere('updated_at', '>=', now()->subDays(60)))
            ->orderByDesc('id')->get();
        $out = [];
        $grouped = [];
        foreach ($rows as $c) {
            $kind = $c->kind ?? 'charge';
            if ($kind === 'charge') {
                $out[] = $this->present($c);
                continue;
            }
            // lo retenido: solo lo que está en un cierre (reservado o ya pagado); lo soltado antes de pagarse no existió para ella
            if ($c->status === 'cancelled' || ($kind === AgencyHolds::KIND_HOLD && !$c->closure_id)) {
                continue;
            }
            $key = $kind . ':' . ($c->closure_id ?: 'next');
            $grouped[$key] ??= ['kind' => $kind, 'closure_id' => $c->closure_id ? (int) $c->closure_id : null, 'amount' => 0.0, 'applied' => true, 'id' => (int) $c->id];
            $grouped[$key]['amount'] += (float) $c->amount_usd;
            $grouped[$key]['applied'] = $grouped[$key]['applied'] && $c->status === 'applied';
        }
        $weeks = AgencyWeeklyClosure::whereIn('id', array_filter(array_column($grouped, 'closure_id')))->get()->keyBy('id');
        foreach ($grouped as $g) {
            $week = $g['closure_id'] && isset($weeks[$g['closure_id']])
                ? 'Semana del ' . $weeks[$g['closure_id']]->period_start->format('d/m') . ' al ' . $weeks[$g['closure_id']]->period_end->format('d/m') : 'Próximo cierre';
            $hold = $g['kind'] === AgencyHolds::KIND_HOLD;
            $out[] = [
                // un número propio (negativo) para la línea: no es el de ningún descuento
                'id' => -$g['id'], 'case_id' => null, 'kind' => $g['kind'], 'sale' => false,
                'description' => $hold ? AgencyHolds::DESCRIPTION : AgencyHolds::RELEASE_DESCRIPTION,
                'quantity' => 1, 'amount' => round($g['amount'], 2), 'status' => $g['applied'] ? 'applied' : 'pending',
                'status_label' => $hold ? ($g['applied'] ? 'Retenido al pagar' : 'Retenido en este cierre') : ($g['applied'] ? 'Pagado' : 'Se paga en el próximo cierre'),
                'releasable' => false, 'closure_id' => $g['closure_id'], 'created' => $week,
            ];
        }

        return $out;
    }

    /**
     * Por agencia: lo que falta por descontar. CLIENTE (revisión 2): solo los descuentos (faltantes y ventas no reportadas): lo
     * retenido no es un descuento y lo que se le devuelve de lo retenido es un monto negativo; sumados inflaban o rebajaban la
     * cifra «Por descontar» de «Conteos de agencias».
     */
    public static function pendingByAgency(): array
    {
        return AgencyCharge::where('status', 'pending')
            ->when(\App\Support\SchemaCheck::hasColumn('agency_charges', 'kind'), fn ($q) => $q->where(fn ($w) => $w->whereNull('kind')->orWhere('kind', 'charge')))
            ->groupBy('agency_id')->selectRaw('agency_id, SUM(amount_usd) AS total, COUNT(*) AS n')->get()
            ->mapWithKeys(fn ($r) => [(int) $r->agency_id => ['total' => round((float) $r->total, 2), 'count' => (int) $r->n]])->all();
    }

    public function present(AgencyCharge $c): array
    {
        // CLIENTE (S5): la clase del descuento: un faltante o una venta no reportada (charge), lo retenido (hold) o lo que se
        // devuelve de lo retenido (release)
        $kind = $c->kind ?? 'charge';

        return [
            'id' => (int) $c->id,
            'case_id' => $c->custody_case_id ? (int) $c->custody_case_id : null,
            'kind' => $kind,
            'sale' => ($c->delivery_check_id ?? null) !== null && $kind === 'charge', // una venta no reportada
            'description' => $c->description,
            'quantity' => (int) $c->quantity,
            'amount' => (float) $c->amount_usd,
            'status' => $c->status,
            'status_label' => match (true) {
                $kind === AgencyHolds::KIND_HOLD && $c->status === 'pending' => $c->closure_id ? 'Retenido en este cierre' : 'Retenido',
                $kind === AgencyHolds::KIND_HOLD && $c->status === 'applied' => ($c->settled_at ?? null) ? 'Retenido (ya se devolvió)' : 'Retenido al pagar',
                $kind === AgencyHolds::KIND_RELEASE && $c->status === 'pending' => $c->closure_id ? 'Se paga en este cierre' : 'Se paga en el próximo cierre',
                $kind === AgencyHolds::KIND_RELEASE && $c->status === 'applied' => 'Pagado',
                $c->status === 'pending' => $c->closure_id ? 'Se descuenta al pagar este cierre' : 'Por descontar',
                $c->status === 'applied' => 'Descontado',
                default => 'Deshecho',
            },
            // «Soltar» (el dueño): lo retenido que todavía no se resolvió
            'releasable' => $kind === AgencyHolds::KIND_HOLD && !($c->settled_at ?? null) && in_array($c->status, ['pending', 'applied'], true),
            'closure_id' => $c->closure_id ? (int) $c->closure_id : null,
            'created' => $c->created_at?->copy()->setTimezone(config('app.timezone'))->format('d/m/Y'),
        ];
    }

    /** Vuelve a calcular la deuda del cierre listo de esa agencia (con lo que hay que descontar ahora). */
    public function resync(int $agencyId): void
    {
        $closure = AgencyWeeklyClosure::where('agency_id', $agencyId)->where('status', AgencyWeeklyClosure::READY)->orderBy('period_start')->first();
        if ($closure) {
            app(\App\Services\Finance\AgencyCash::class)->syncClosure($closure);
        }
    }

    private static function pieceName(CustodyCase $case): string
    {
        $p = DB::table('products')->where('id', $case->product_id)->first(['title', 'showable_name']);
        $name = trim(preg_replace('/\p{Cf}/u', '', (string) ($p ? ($p->title ?: $p->showable_name) : "producto {$case->product_id}")));
        $size = $case->variant_id ? DB::table('product_variants')->where('id', $case->variant_id)->value('title') : null;

        return $name . ($size ? " (talla {$size})" : '');
    }
}
