<?php

namespace App\Services\Inventory;

use App\Models\CustodyCase;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\ShelfCheck;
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
 *   pregunta siempre; los demás, 1 de cada ODDS «Llegó», al azar.
 * - Una pregunta a la vez por agencia. Mientras no la responde, ese producto va a ciegas (Blind).
 * - Se compara con lo que debería haber en el estante al responder (StockCounts::expected: lo del almacén, más lo apartado por
 *   pedidos que siguen en la bodega, menos lo que todavía no volvió). Si no cuadra, o la agencia toca «No puedo contar ahora»,
 *   se abre un conteo corto de ese producto (StockCounts::openCheck), que el dueño revisa como cualquier conteo. La agencia
 *   nunca ve el número del sistema.
 */
final class ShelfChecks
{
    /** 1 de cada 5 «Llegó». */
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
     * Después de un «Llegó» de la agencia: si toca, la pregunta (del primer producto nuevo que llegó; si no hay, 1 de cada 5).
     *
     * @param  iterable<CustodyCase>  $cases  lo que la agencia acaba de confirmar
     */
    public function afterArrival(int $agencyId, iterable $cases): ?ShelfCheck
    {
        if (!self::ready() || !Receipts::switchOn($agencyId)
            || ShelfCheck::where('agency_id', $agencyId)->where('status', 'pending')->exists()) {
            return null;
        }
        $cases = collect($cases)->filter(fn ($c) => $c instanceof CustodyCase && (int) $c->agency_id === $agencyId)->values();
        if ($cases->isEmpty()) {
            return null;
        }
        $new = $cases->first(fn (CustodyCase $c) => self::isNew((int) $c->product_id));
        $case = $new ?? (Lottery::odds(1, self::ODDS)->choose() ? $cases->first() : null);
        if (!$case) {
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

    /** Para «Conteos de las agencias»: las preguntas de este mes por agencia y cuántas cuadraron. */
    public static function monthByAgency(): array
    {
        if (!self::ready()) {
            return [];
        }
        $out = [];
        foreach (ShelfCheck::where('created_at', '>=', now()->startOfMonth())->get(['agency_id', 'status']) as $c) {
            $out[$c->agency_id] ??= ['asked' => 0, 'matched' => 0];
            $out[$c->agency_id]['asked']++;
            $out[$c->agency_id]['matched'] += $c->status === 'ok' ? 1 : 0;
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
            'help' => 'Cuenta todas las que están en tu bodega' . ($size ? " de la talla {$size}" : '')
                . ': también las separadas para pedidos y las dañadas. Las que andan en la calle con un motorizado, no.',
        ];
    }

    /**
     * La agencia responde ($qty) o toca «No puedo contar ahora» ($qty null). Si cuadra, queda anotado; si no, se abre el conteo
     * corto. Lo que debería haber lo ve solo el dueño (en la nota del conteo).
     *
     * @return array{ok: bool, message: string}
     */
    public function answer(ShelfCheck $check, ?int $qty, int $by, ?string $ip): array
    {
        return DB::transaction(function () use ($check, $qty, $by, $ip) {
            $check = ShelfCheck::lockForUpdate()->findOrFail($check->id);
            if ($check->status !== 'pending') {
                return ['ok' => false, 'message' => 'Esa pregunta ya tiene respuesta.'];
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
            $check->status = $qty === null ? 'skipped' : 'off';
            $note = $qty === null
                ? "Pregunta de un número ({$where}): la agencia no pudo contar {$what} en el momento; debería haber {$expected}."
                : "Pregunta de un número ({$where}): la agencia dijo {$qty} de {$what} y debería haber {$expected}.";
            $count = app(StockCounts::class)->openCheck((int) $check->warehouse_id, (int) $check->product_id, $note);
            $check->count_id = (int) $count->id;
            $check->save();

            return ['ok' => true, 'message' => "Anotado. Te queda un conteo corto de {$name} en «Por recibir»: cuéntalo y fírmalo hoy."];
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

    /** [nombre corto del producto, talla o null]. */
    private function names(ShelfCheck $check): array
    {
        $p = DB::table('products')->where('id', $check->product_id)->first(['title', 'showable_name']);
        $name = trim(preg_replace('/\p{Cf}/u', '', (string) ($p ? ($p->title ?: $p->showable_name) : "producto {$check->product_id}")));
        $size = $check->variant_id ? ProductVariant::whereKey($check->variant_id)->value('title') : null;

        return [$name, $size !== null ? (string) $size : null];
    }

    /** De dónde salió: «al confirmar la devolución de #1240». */
    private function source(ShelfCheck $check): string
    {
        $orderId = $check->case_id ? CustodyCase::whereKey($check->case_id)->value('order_id') : null;
        $order = $orderId ? Order::find($orderId) : null;

        return 'al confirmar la devolución de ' . ($order?->number_label ?? ($orderId ? "#{$orderId}" : 'un pedido'));
    }
}
