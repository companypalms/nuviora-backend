<?php

namespace App\Services\Inventory;

use App\Models\CustodyCase;
use App\Models\DriverTrip;
use App\Models\InventoryTransfer;
use App\Services\Metrics\Period;
use Illuminate\Support\Facades\DB;

/** .298: lo que se lee de los viajes del chofer para sus indicadores (las cuentas, en Metrics\Team\DriverKpis). Solo lee. */
class DriverTripFacts
{
    /**
     * @return array{trips: list<array{driver_id: int, pieces: int, delivered: int, counted: int, steps: int, own: int}>,
     *   cases: list<array{driver_id: int, open: int, his: int}>, bad: list<array{driver_id: int, checked: int, bad: int}>}
     */
    public function read(Period $period): array
    {
        if (!DriverTrips::ready()) {
            return ['trips' => [], 'cases' => [], 'bad' => []];
        }
        $between = [$period->start->format('Y-m-d H:i:s'), $period->end->format('Y-m-d H:i:s')];
        $trips = DriverTrip::where('status', DriverTrip::DONE)->whereBetween('finished_at', $between)->get(['id', 'driver_id']);
        $out = [];
        foreach ($trips as $trip) {
            $lines = DB::table('driver_trip_lines as d')->join('inventory_transfers as t', 't.id', '=', 'd.transfer_id')
                ->where('d.trip_id', $trip->id)->whereNotNull('d.left_at')->where('t.status', '!=', InventoryTransfer::CANCELLED)
                ->get(['d.transfer_id', 'd.product_id', 'd.variant_id', 'd.taken', 't.counted_at', 't.status']);
            $counted = DB::table('inventory_transfer_lines')->whereIn('transfer_id', $lines->pluck('transfer_id')->unique()->all() ?: [0])->get()
                ->mapWithKeys(fn ($l) => ["{$l->transfer_id}|{$l->product_id}|" . (int) $l->variant_id => $l->counted_quantity]);
            // Entregado completo: solo lo que alguien ya recibió (lo que espera la firma todavía no dice nada)
            $done = $lines->where('status', InventoryTransfer::RECEIVED);
            $events = DB::table('driver_trip_events')->where('trip_id', $trip->id)->whereNull('undone_at')->whereNotIn('action', DriverTrips::NOT_STEPS)->pluck('on_behalf');
            $out[] = [
                'driver_id' => (int) $trip->driver_id,
                'pieces' => (int) $lines->sum('taken'),
                'delivered' => (int) $done->sum('taken'),
                'counted' => (int) $done->sum(fn ($l) => $l->counted_at === null ? (int) $l->taken
                    : min((int) $l->taken, (int) ($counted["{$l->transfer_id}|{$l->product_id}|" . (int) $l->variant_id] ?? 0))),
                'steps' => $events->count(),
                'own' => $events->filter(fn ($b) => !$b)->count(),
            ];
        }
        $cases = CustodyCase::whereNotNull('driver_id')->whereBetween('created_at', $between)->get()
            ->map(fn (CustodyCase $c) => ['driver_id' => (int) $c->driver_id, 'open' => in_array($c->status, CustodyCases::OPEN, true) ? $c->remaining() : 0,
                'his' => $c->status === 'driver' ? (int) $c->quantity : 0])->values()->all();

        // Las piezas malas que miró (lo que dijo de cada una; «No me la dieron» no es revisarla)
        $bad = !BadPieces::ready() ? [] : DB::table('bad_pieces')->where('product_id', '>', 0)->whereNotNull('driver_id')->whereIn('driver_said', ['bad', 'good'])->whereBetween('handled_at', $between)
            ->get(['driver_id', 'driver_said'])->map(fn ($b) => ['driver_id' => (int) $b->driver_id, 'checked' => 1, 'bad' => $b->driver_said === 'bad' ? 1 : 0])->all();

        return ['trips' => $out, 'cases' => $cases, 'bad' => $bad];
    }
}
