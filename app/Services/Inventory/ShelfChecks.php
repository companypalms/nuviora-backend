<?php

namespace App\Services\Inventory;

use App\Constants\OrderStatus;
use App\Models\CustodyCase;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\ShelfCheck;
use App\Models\StockCount;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Lottery;

/**
 * S10, la pregunta de un número (estudio de seguridad, S10 punto 3: «algunos «Llegó» (1 de cada 5 en Caracas, y siempre en los
 * dos productos nuevos) piden «¿Cuántas Wake Easy M tienes ahora en el estante?», sin mostrar el número del sistema. Si no
 * cuadra, se abre un conteo corto»; dueño, 15/12/2026: «vamos a hacerlo ya»):
 * - Solo en las agencias con la recepción firmada encendida (Receipts::switchOn), y solo cuando confirma la agencia (no el
 *   dueño por ella). El «1 de cada 5» vale en toda agencia encendida: el dueño elige cuáles (empezando por PYP, en Caracas).
 * - Un producto nuevo (su primer movimiento en el sistema fue hace menos de NEW_DAYS días: Wake Easy y la tabla Push Up)
 *   pregunta siempre; los demás, 1 de cada ODDS piezas confirmadas, al azar.
 * - Una pregunta a la vez por agencia. Mientras no la responde, ese producto va a ciegas (Blind).
 * - Se compara con lo que debería haber en el estante al responder (StockCounts::expected: lo del almacén, más lo apartado por
 *   pedidos que siguen en la bodega, menos lo que todavía no volvió). Si no cuadra, o la agencia toca «No puedo contar ahora»,
 *   se abre un conteo corto de ese producto (StockCounts::openCheck), que el dueño revisa como cualquier conteo. La agencia
 *   nunca ve el número del sistema.
 *
 * Revisión de la S10 (los revisores, 15/12/2026):
 * - El sorteo es por pieza: si la agencia confirma varias juntas, cada una tiene su 1 de cada 5.
 * - No pregunta por un producto con una recepción sin firmar hacia esa agencia (Blind::receiving): la caja puede estar en el
 *   estante y todavía no está en el stock. Si llegó mientras tanto, una respuesta que no cuadra no abre el conteo («unsure»),
 *   porque aceptar ese conteo sumaría dos veces lo que después firme.
 * - Lo que puede andar en la calle (maybeOnStreet): lo apartado por pedidos de esa bodega que salieron con el motorizado y
 *   están en «Novedades», reprogramados o por aprobar. El sistema lo cuenta en el estante, pero la ayuda dice «las que andan
 *   en la calle, no». Si la respuesta queda entre «lo que debería haber menos esas» y «lo que debería haber», no se sabe si
 *   falta: queda «unsure», con la nota para el dueño, y no se abre conteo. Si falta más, el conteo lleva la nota de las dudosas.
 *   Con la S1 (.226), las dudosas de un pedido con «Por confirmar» abierta de ese producto son las que su tarjeta todavía no
 *   confirmó (CustodyCases::HOLD: lo que ya llegó de ella no es dudoso); los demás pedidos que salieron con el motorizado
 *   (sin tarjeta, por ejemplo con «Por devolver» apagado o de antes de la S1), como antes.
 * - «Deshacer» el «Llegó» y apagar la agencia quitan la pregunta sin responder (cancelled).
 */
final class ShelfChecks
{
    /** 1 de cada 5 piezas confirmadas. */
    public const ODDS = 5;

    /** Un producto es nuevo durante 3 semanas desde su primer movimiento (lo que dura el seguimiento de los productos nuevos). */
    public const NEW_DAYS = 21;

    /** La tabla existe (si el código llega antes que su migración, no pregunta y nada se rompe). */
    public static function ready(): bool
    {
        return Schema::hasTable('shelf_checks');
    }

    /** ¿El primer movimiento de este producto en el sistema fue hace menos de NEW_DAYS días? */
    public static function isNew(int $productId): bool
    {
        $first = InventoryMovement::where('product_id', $productId)->min('created_at');

        return $first !== null && Carbon::parse($first)->gte(now()->subDays(self::NEW_DAYS));
    }

    /**
     * Después de un «Llegó» de la agencia: si toca, la pregunta (del primer producto nuevo que llegó; si no hay, 1 de cada 5
     * piezas, cada una con su sorteo). Nunca de un producto que tiene una recepción sin firmar hacia esa agencia.
     *
     * @param  iterable<CustodyCase>  $cases  lo que la agencia acaba de confirmar
     */
    public function afterArrival(int $agencyId, iterable $cases): ?ShelfCheck
    {
        if (!self::ready() || !Receipts::switchOn($agencyId)) {
            return null;
        }
        $receiving = Blind::receiving($agencyId);
        $cases = collect($cases)->filter(fn ($c) => $c instanceof CustodyCase && (int) $c->agency_id === $agencyId
            && !isset($receiving[(int) $c->product_id]))->values();
        if ($cases->isEmpty()) {
            return null;
        }
        $new = $cases->first(fn (CustodyCase $c) => self::isNew((int) $c->product_id));
        $case = $new ?? $cases->first(fn () => Lottery::odds(1, self::ODDS)->choose());
        if (!$case) {
            return null;
        }

        return DB::transaction(function () use ($agencyId, $case, $new) {
            // Una pregunta a la vez, también si llegan dos «Llegó» al mismo tiempo
            User::whereKey($agencyId)->lockForUpdate()->first();
            if (ShelfCheck::where('agency_id', $agencyId)->where('status', 'pending')->exists()) {
                return null;
            }

            return ShelfCheck::create([
                'agency_id' => $agencyId,
                'warehouse_id' => (int) $case->warehouse_id,
                'product_id' => (int) $case->product_id,
                'variant_id' => $case->variant_id ? (int) $case->variant_id : null,
                'case_id' => (int) $case->id,
                'reason' => $new ? 'new' : 'random',
                'status' => 'pending',
            ]);
        });
    }

    /** La pregunta que la agencia todavía no respondió, como la lee el panel (sin el número del sistema). */
    public function pendingFor(int $agencyId): ?array
    {
        if (!self::ready()) {
            return null;
        }
        $check = ShelfCheck::where('agency_id', $agencyId)->where('status', 'pending')->orderBy('id')->first();

        return $check ? $this->present($check) : null;
    }

    /** Los productos de las preguntas sin responder de esa agencia (van a ciegas). */
    public static function pendingProducts(int $agencyId): array
    {
        return self::ready() ? ShelfCheck::where('agency_id', $agencyId)->where('status', 'pending')->pluck('product_id')->all() : [];
    }

    /** Revisión de la S10: se deshizo el «Llegó» de esas piezas: su pregunta sin responder se quita. */
    public static function cancelForCases(array $caseIds): int
    {
        return self::ready() && $caseIds
            ? ShelfCheck::whereIn('case_id', array_map('intval', $caseIds))->where('status', 'pending')->update(['status' => 'cancelled'])
            : 0;
    }

    /** Revisión de la S10: el dueño apagó la agencia: su pregunta sin responder se quita. */
    public static function cancelForAgency(int $agencyId): int
    {
        return self::ready() ? ShelfCheck::where('agency_id', $agencyId)->where('status', 'pending')->update(['status' => 'cancelled']) : 0;
    }

    /** Revisión de la S10: el conteo corto pasó a otro conteo (el dueño pidió uno nuevo y vale el nuevo, con ese producto). */
    public static function moveCount(array $fromCountIds, int $toCountId): void
    {
        if (self::ready() && $fromCountIds) {
            ShelfCheck::whereIn('count_id', $fromCountIds)->update(['count_id' => $toCountId]);
        }
    }

    /**
     * Para «Conteos de las agencias»: las preguntas de este mes por agencia, cuántas cuadraron, cuántas no se pudo saber
     * («unsure») y lo último que se anotó de esas (para el dueño).
     */
    public static function monthByAgency(): array
    {
        if (!self::ready()) {
            return [];
        }
        $out = [];
        $notes = [];
        foreach (ShelfCheck::where('created_at', '>=', now()->startOfMonth())->whereNotIn('status', ['pending', 'cancelled'])->orderBy('id')
            ->get(['agency_id', 'status', 'note']) as $c) {
            $out[$c->agency_id] ??= ['asked' => 0, 'matched' => 0, 'unsure' => 0];
            $out[$c->agency_id]['asked']++;
            $out[$c->agency_id]['matched'] += $c->status === 'ok' ? 1 : 0;
            $out[$c->agency_id]['unsure'] += $c->status === 'unsure' ? 1 : 0;
            if ($c->status === 'unsure' && $c->note) {
                $notes[$c->agency_id][] = (string) $c->note;
            }
        }
        foreach ($out as $agencyId => $row) {
            $out[$agencyId] = ['checks' => $row, 'unsure_notes' => array_slice(array_reverse($notes[$agencyId] ?? []), 0, 3)];
        }

        return $out;
    }

    /** La pregunta, en palabras: «¿Cuántas Wake Easy tienes ahora en el estante?». */
    public function present(ShelfCheck $check): array
    {
        [$name, $size] = $this->names($check);

        return [
            'id' => (int) $check->id,
            'product' => $name,
            'size' => $size,
            'question' => '¿Cuántas ' . $name . ($size ? " {$size}" : '') . ' tienes ahora en el estante?',
            // Revisión de la S10: tampoco lo que llegó sin firmar (no está en el stock hasta que lo firma)
            'help' => 'Cuenta todas las que están en tu bodega' . ($size ? " de la talla {$size}" : '')
                . ': también las separadas para pedidos y las dañadas. No cuentes las que andan en la calle con un motorizado ni lo que te llegó y todavía no has firmado.',
        ];
    }

    /**
     * La agencia responde ($qty) o toca «No puedo contar ahora» ($qty null). Si cuadra, queda anotado; si no, se abre el conteo
     * corto. Lo que debería haber lo ve solo el dueño (en la nota del conteo).
     *
     * @return array{ok: bool, message: string, done?: bool}
     */
    public function answer(ShelfCheck $check, ?int $qty, int $by, ?string $ip): array
    {
        return DB::transaction(function () use ($check, $qty, $by, $ip) {
            $check = ShelfCheck::lockForUpdate()->findOrFail($check->id);
            if ($check->status !== 'pending') {
                // done: el panel la quita (ya respondida, deshecha o la agencia se apagó)
                return ['ok' => false, 'message' => 'Esa pregunta ya tiene respuesta.', 'done' => true];
            }
            $expected = $this->expected($check);
            $check->fill(['answer' => $qty, 'expected' => $expected, 'answered_at' => now(), 'answered_by' => $by, 'answer_ip' => $ip]);
            if ($qty !== null && $qty === $expected) {
                $check->status = 'ok';
                $check->save();

                return ['ok' => true, 'message' => 'Gracias: quedó anotado.'];
            }
            [$name, $size] = $this->names($check);
            $what = $name . ($size ? " talla {$size}" : '');
            $where = $this->source($check);
            [$street, $streetLabels] = $this->maybeOnStreet($check);
            $unsigned = Blind::receiving((int) $check->agency_id)[(int) $check->product_id] ?? [];
            $doubts = array_values(array_filter([
                $streetLabels ? 'pueden andar en la calle ' . implode(', ', $streetLabels) : null,
                $unsigned ? 'tiene sin firmar ' . implode(', ', $unsigned) . ' con este producto (pudo contar esas piezas)' : null,
            ]));
            $doubtText = $doubts ? ' Dudosas: ' . implode('; ', $doubts) . '.' : '';

            // No se sabe si falta: lo que dijo cabe con lo que puede andar en la calle, o le llegó una caja sin firmar
            if ($unsigned || ($qty !== null && $street > 0 && $qty < $expected && $qty >= $expected - $street)) {
                $check->status = $qty === null ? 'skipped' : 'unsure';
                $check->note = mb_substr("Pregunta de un número ({$where}): la agencia " . ($qty === null ? 'no pudo contar' : "dijo {$qty} de")
                    . " {$what} y debería haber {$expected}; no se sabe si falta.{$doubtText}", 0, 500);
                $check->save();

                return ['ok' => true, 'message' => $qty === null ? 'Anotado.' : 'Gracias: quedó anotado.'];
            }

            $check->status = $qty === null ? 'skipped' : 'off';
            $note = ($qty === null
                ? "Pregunta de un número ({$where}): la agencia no pudo contar {$what} en el momento; debería haber {$expected}."
                : "Pregunta de un número ({$where}): la agencia dijo {$qty} de {$what} y debería haber {$expected}.") . $doubtText;
            $check->note = $doubtText !== '' ? mb_substr(trim($doubtText), 0, 500) : null;
            $count = app(StockCounts::class)->openCheck((int) $check->warehouse_id, (int) $check->product_id, $note);
            $check->count_id = (int) $count->id;
            $check->save();
            // Revisión de la S10: si está contando otra vez otro conteo, el corto sale después (StockCounts::openCheck)
            $after = StockCount::where('warehouse_id', $count->warehouse_id)->whereIn('status', ['open', 'recount'])->where('opens_at', '<=', now())
                ->where('id', '<', $count->id)->exists();

            return ['ok' => true, 'message' => $after
                ? "Anotado. Te queda un conteo corto de {$name}: te sale en «Por recibir» cuando termines el que estás contando otra vez. Cuéntalo y fírmalo hoy."
                : "Anotado. Te queda un conteo corto de {$name} en «Por recibir»: cuéntalo y fírmalo hoy."];
        });
    }

    /** Lo que debería haber en el estante ahora: de esa talla, o del producto entero si la pieza no tenía talla. */
    private function expected(ShelfCheck $check): int
    {
        $all = app(StockCounts::class)->expected((int) $check->warehouse_id);
        if ($check->variant_id) {
            return (int) ($all["{$check->product_id}|{$check->variant_id}"] ?? 0);
        }
        $sum = 0;
        foreach ($all as $key => $n) {
            if (str_starts_with($key, "{$check->product_id}|")) {
                $sum += (int) $n;
            }
        }

        return $sum;
    }

    /**
     * Revisión de la S10: las piezas de ese producto (y talla) que el sistema cuenta en el estante de esa bodega pero pueden
     * andar en la calle: apartadas por pedidos que salieron con el motorizado (CustodyCases::leftWithRiderMany) y que no están
     * en «Asignado a repartidor» ni en «En ruta» ni entregados («Novedades», reprogramados, por aprobar…).
     *
     * S10 unida a la S1 (.226): si el pedido tiene «Por confirmar» abierta de ese producto (y talla) en esa bodega, las dudosas
     * son las que esa tarjeta todavía no confirmó (lo que la agencia ya marcó «Llegó» está en el estante), y nunca más de lo
     * que el pedido aparta ahí. Los pedidos sin tarjeta (con «Por devolver» apagado, o que salieron antes de la S1) siguen como
     * antes: todo lo que apartan, si salieron con el motorizado.
     *
     * @return array{0: int, 1: list<string>}  [cuántas, «#55600 en Novedades»]
     */
    private function maybeOnStreet(ShelfCheck $check): array
    {
        $skip = DB::table('statuses')->whereIn('description', [...HoldRelease::STREET, OrderStatus::ENTREGADO])->pluck('id')
            ->map(fn ($id) => (int) $id)->all();
        $warehouse = "CASE WHEN m.movement_type = 'out' THEN m.from_warehouse_id ELSE m.to_warehouse_id END";
        $net = "SUM(CASE WHEN m.movement_type = 'out' THEN m.quantity ELSE -m.quantity END)";
        $held = DB::table('inventory_movements as m')->join('orders as o', 'o.id', '=', 'm.reference_id')
            ->where('m.reference_type', OrderStock::REFERENCE)->where('m.status', 'completed')->whereIn('m.movement_type', ['out', 'in'])
            ->where('m.product_id', (int) $check->product_id)
            ->when($check->variant_id, fn ($q) => $q->where('m.variant_id', (int) $check->variant_id))
            ->whereRaw("{$warehouse} = ?", [(int) $check->warehouse_id])
            ->whereNotNull('o.status_id')->whereNotIn('o.status_id', $skip ?: [0])
            ->groupBy('o.id')->havingRaw("{$net} > 0")
            ->selectRaw("o.id AS order_id, {$net} AS held")->get()
            ->mapWithKeys(fn ($r) => [(int) $r->order_id => (int) $r->held]);
        if ($held->isEmpty()) {
            return [0, []];
        }
        // S1: lo que sus tarjetas «Por confirmar» abiertas todavía no confirmaron, por pedido
        $toConfirm = [];
        foreach (CustodyCase::where('kind', CustodyCases::HOLD)->whereIn('status', CustodyCases::OPEN)
            ->whereIn('order_id', $held->keys()->all())->where('warehouse_id', (int) $check->warehouse_id)->where('product_id', (int) $check->product_id)
            ->when($check->variant_id, fn ($q) => $q->where('variant_id', (int) $check->variant_id))
            ->get(['order_id', 'quantity', 'quantity_back']) as $c) {
            $toConfirm[(int) $c->order_id] = ($toConfirm[(int) $c->order_id] ?? 0) + $c->remaining();
        }
        $left = array_keys(array_filter(app(CustodyCases::class)->leftWithRiderMany(array_values(array_diff($held->keys()->all(), array_keys($toConfirm))))));
        $doubts = [];
        foreach ($toConfirm as $orderId => $n) {
            if (min($n, $held[$orderId]) > 0) {
                $doubts[$orderId] = [min($n, $held[$orderId]), true];
            }
        }
        foreach ($left as $orderId) {
            $doubts[(int) $orderId] = [$held[(int) $orderId], false];
        }
        if ($doubts === []) {
            return [0, []];
        }
        ksort($doubts);
        $n = 0;
        $labels = [];
        foreach (Order::with('status')->whereIn('id', array_keys($doubts))->orderBy('id')->get() as $order) {
            [$pieces, $hold] = $doubts[(int) $order->id];
            $n += $pieces;
            $labels[] = $order->number_label . ' en ' . ($order->status?->description ?? 'otro estado') . ($hold ? ' («Por confirmar»)' : '');
        }

        return [$n, $labels];
    }

    /** [nombre corto del producto, talla o null]. */
    private function names(ShelfCheck $check): array
    {
        $p = DB::table('products')->where('id', $check->product_id)->first(['title', 'showable_name']);
        $name = trim(preg_replace('/\p{Cf}/u', '', (string) ($p ? ($p->title ?: $p->showable_name) : "producto {$check->product_id}")));
        $size = $check->variant_id ? ProductVariant::whereKey($check->variant_id)->value('title') : null;

        return [$name, $size !== null ? (string) $size : null];
    }

    /** De dónde salió: «al confirmar la devolución de #1240» (S1: «al confirmar que volvió la pieza «Por confirmar» de #55600»). */
    private function source(ShelfCheck $check): string
    {
        $case = $check->case_id ? CustodyCase::find($check->case_id, ['id', 'order_id', 'kind']) : null;
        $orderId = $case?->order_id;
        $order = $orderId ? Order::find($orderId) : null;
        $label = $order?->number_label ?? ($orderId ? "#{$orderId}" : 'un pedido');

        return $case?->kind === CustodyCases::HOLD ? "al confirmar que volvió la pieza «Por confirmar» de {$label}" : "al confirmar la devolución de {$label}";
    }
}
