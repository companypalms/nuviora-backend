<?php

namespace App\Services\Replenishment;

use App\Models\InventoryAuditLog;
use App\Models\InventoryPurchase;
use App\Models\InventoryTransfer;
use App\Models\Warehouse;
use App\Services\Inventory\InventoryTransfers;
use App\Support\SchemaCheck;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ajuste del dueño 1 (15/12/2026, por el chat, sobre la pregunta 1 del plan de compras: «a o b, porque depende si el viaje a
 * Valencia se va a hacer ese mismo día o al día siguiente»; se programa la (B) con cuidado): los traslados de una compra
 * «Por conseguir» se crean solos cuando el dueño registra la compra.
 *
 * - Al aprobar un plan (PlanApproval), un producto sin proveedor queda «Por conseguir» (.217). Los traslados que repartían esa
 *   compra desde el almacén donde llega («Llega a», .235) ya no bajan a 0: quedan «por armar» (to_build_qty), con su destino,
 *   su talla y la cantidad que se aprobó (bajada en la misma proporción si se aprobó comprar menos de lo recomendado, .209).
 * - Cuando el dueño registra una compra de ese producto (Finance\InventoryPurchases: create, createPending y la que espera el
 *   conteo de una agencia; las usan «Compras», el «Ingreso con compra» de Inventario y el asistente), afterPurchase() crea
 *   esos traslados como «Pendiente», atados a esa compra, desde el almacén donde llega. Salen cuando el dueño toca «Salió»
 *   (Inventario › «En camino»): el mismo día o el siguiente, lo decide él; si la compra está por recibir, «Salió» espera a que
 *   llegue (§58, como siempre).
 * - Si compró menos piezas de las aprobadas de una talla, cada traslado de esa talla baja en la misma proporción (hacia abajo,
 *   como desde la .209); si compró más, no suben (lo de más se queda donde llega y lo reparte el plan siguiente).
 * Frenos:
 * - una sola vez: cada traslado «por armar» que se creó queda marcado (built_at) y no se vuelve a crear, aunque se cancele la
 *   compra. Revisión (15/12/2026): solo se marca lo que de verdad se creó; si la compra no dice de qué talla son sus piezas,
 *   los de esas tallas no se crean ni se marcan, y el aviso dice cómo arreglarlo;
 * - solo del ÚLTIMO plan aprobado y solo mientras el producto está en «Por conseguir» (ninguna otra compra suya desde que se
 *   aprobó): si ya se aprobó un plan más nuevo, ese plan ya los calcula y quedarían repetidos;
 * - si la compra llega a otro almacén distinto del «Llega a» aprobado, no se crea nada y se avisa (la que está por recibir se
 *   puede cancelar y registrar otra vez en el almacén del plan; la que ya entró al stock no se cancela: plan nuevo);
 * - nunca frena el registro de la compra: un destino que ya no está activo se salta y se avisa.
 * Al recibir la compra (afterReceive, revisión del 15/12/2026; Finance\InventoryPurchases::receiveCounted, también cuando la
 * agencia la cuenta), los traslados que creó y que todavía no salieron se corrigen con lo que llegó de verdad:
 * - si llegó menos de una talla, bajan en la misma proporción (la misma cuenta que al registrarla: da lo mismo registrar 15 o
 *   registrar 20 y recibir 15); nunca suben;
 * - si llegó a otro almacén que el de donde salen, se cancelan y se avisa (el mismo freno que al registrarla).
 * Además InventoryTransfers::dispatch no deja salir un traslado atado a una compra que llegó a otro almacén.
 * Lo que pasó queda en la auditoría del inventario (plan_transfers_built, plan_transfers_skipped, plan_transfers_lowered o
 * plan_transfers_cancelled) y el texto vuelve al que registró o recibió la compra (lastNote).
 *
 * El interruptor: «to_get_transfers» en la configuración de Reabastecimiento (ReplenishmentConfig, 1 = encendido), que la
 * migración 2026_12_15_170000 enciende al publicar; se apaga en Reabastecimiento › Configuración › «Traslados». Apagado (o
 * sin la migración), todo es como la (A): al aprobar esos traslados bajan a 0 y los arma el plan cuando llegue la compra.
 */
class ToGetTransfers
{
    public const SETTING = 'to_get_transfers';

    /** Lo que pasó con la última compra registrada (para el mensaje de la pantalla o del asistente). */
    private ?string $note = null;

    public function __construct(private InventoryTransfers $transfers)
    {
    }

    /** La columna existe (la migración corrió). */
    public static function ready(): bool
    {
        return SchemaCheck::hasColumn('forecast_transfer_recommendations', 'to_build_qty');
    }

    /** Encendido: con la migración y el interruptor de Reabastecimiento en 1. */
    public static function on(): bool
    {
        return self::ready() && (int) (app(ReplenishmentConfig::class)->settings()[self::SETTING] ?? 0) === 1;
    }

    public function lastNote(): ?string
    {
        return $this->note;
    }

    /** Olvida el texto de la compra anterior (antes de registrar o recibir otra). */
    public function forget(): void
    {
        $this->note = null;
    }

    /**
     * Recién registrada una compra (dentro de su misma transacción): si su producto estaba «Por conseguir» en el último plan
     * aprobado con traslados «por armar», los crea. $bought: lo comprado por talla (variant_id => piezas; sin talla, la
     * clave 0). Devuelve el texto para el dueño, o null si no había nada que hacer.
     *
     * @param array<int, int> $bought
     */
    public function afterPurchase(InventoryPurchase $purchase, array $bought): ?string
    {
        $this->note = null;
        if (!self::on() || $purchase->status === InventoryPurchase::CANCELLED) {
            return null;
        }
        $plan = DB::table('inventory_forecasts')->whereNotNull('approved_at')->orderByDesc('approved_at')->orderByDesc('id')->first(['id', 'approved_at']);
        if (!$plan) {
            return null;
        }
        $productId = (int) $purchase->product_id;
        $rows = DB::table('forecast_transfer_recommendations')->where('forecast_id', $plan->id)->where('product_id', $productId)
            ->where('to_build_qty', '>', 0)->orderBy('id')->lockForUpdate()->get();
        if ($rows->isEmpty()) {
            return null;
        }
        $label = $this->productName($productId);
        // Una sola vez: si ya se crearon (con otra compra), no se crean otra vez. Revisión: built_at solo lo tiene lo que de
        // verdad se creó (con su traslado), así este texto nunca dice «ya se habían creado» sin ningún traslado
        $built = $rows->first(fn ($r) => $r->built_at !== null && $r->inventory_transfer_id !== null);
        if ($built) {
            return $this->note = "Los traslados del plan #{$plan->id} para {$label} ya se habían creado con la compra #{$built->built_purchase_id}: no se crean otra vez.";
        }
        // Solo mientras está en «Por conseguir»: otra compra suya desde que se aprobó el plan ya lo sacó de ahí
        $other = DB::table('inventory_purchases')->where('product_id', $productId)->where('id', '<>', $purchase->id)
            ->where('status', '<>', InventoryPurchase::CANCELLED)->where('created_at', '>=', $plan->approved_at)->exists();
        if ($other) {
            return null;
        }
        $approved = DB::table('forecast_purchase_recommendations')->where('forecast_id', $plan->id)->where('product_id', $productId)
            ->where('approved_qty', '>', 0)->whereNull('approved_supplier_id')->whereNull('inventory_purchase_id')
            ->get(['variant_id', 'approved_qty', 'approved_receiving_warehouse_id']);
        $receiving = (int) ($approved->pluck('approved_receiving_warehouse_id')->filter()->first() ?? $rows->first()->approved_from_warehouse_id);
        $names = DB::table('warehouses')->pluck('name', 'id');
        $pieces = (int) $rows->sum('to_build_qty');

        // Llega a otro almacén: no se crea nada y se avisa
        if ((int) $purchase->warehouse_id !== $receiving) {
            InventoryAuditLog::record('plan_transfers_skipped', 'inventory_forecast', (int) $plan->id, null,
                ['purchase_id' => (int) $purchase->id, 'product_id' => $productId, 'arrives' => (int) $purchase->warehouse_id, 'planned' => $receiving, 'pieces' => $pieces],
                'La compra llega a otro almacén que el «Llega a» del plan');
            $arrives = $names[(int) $purchase->warehouse_id] ?? 'otro almacén';

            return $this->note = "Ojo: el plan #{$plan->id} esperaba {$label} en " . ($names[$receiving] ?? "el almacén #{$receiving}") . " y esta compra llega a {$arrives}"
                . ": sus traslados ({$pieces} " . ($pieces === 1 ? 'pieza' : 'piezas') . ') no se crearon. '
                // Revisión (15/12/2026): la que ya entró al stock no se puede cancelar, y registrarla otra vez la compraría dos veces
                . ($purchase->status === InventoryPurchase::PENDING
                    ? 'Si te equivocaste de almacén, cancela la compra y regístrala otra vez en el del plan; si no, genera un plan nuevo.'
                    : "Esta compra ya entró al stock de {$arrives}: no la registres otra vez. Genera un plan nuevo para repartirla desde ahí.");
        }

        $approvedBySize = [];
        foreach ($approved as $a) {
            $approvedBySize[(int) $a->variant_id] = ($approvedBySize[(int) $a->variant_id] ?? 0) + (int) $a->approved_qty;
        }
        $groups = [];
        $scaled = [];
        $skipped = [];
        $unsized = [];
        $loose = max(0, (int) ($bought[0] ?? 0)); // lo que la compra no dice de qué talla es
        foreach ($rows as $r) {
            $size = (int) $r->variant_id;
            $qty = (int) $r->to_build_qty;
            $want = $approvedBySize[$size] ?? 0;
            $got = max(0, (int) ($bought[$size] ?? 0));
            // Revisión (15/12/2026): una talla que no viene en la compra, con piezas sin talla: no se sabe si llegó. No se crea
            // ni se marca (se puede cancelar y registrar con sus tallas) y el aviso lo dice
            if ($size > 0 && $got === 0 && $loose > 0) {
                $unsized[] = ['rec' => (int) $r->id, 'size' => $size, 'qty' => $qty];
                continue;
            }
            if ($want > 0 && $got < $want) {
                $new = min($qty, intdiv($qty * $got, $want)); // .209: en la misma proporción, hacia abajo
                $scaled[] = ['rec' => (int) $r->id, 'from' => $qty, 'to' => $new];
                $qty = $new;
            }
            $to = (int) $r->approved_to_warehouse_id;
            if ($qty > 0 && !Warehouse::active()->whereKey($to)->exists()) {
                $skipped[] = ['rec' => (int) $r->id, 'to' => $to, 'qty' => $qty];
                $qty = 0;
            }
            if ($qty > 0) {
                $groups[$to][] = ['rec' => (int) $r->id, 'product_id' => $productId, 'variant_id' => $size ?: null, 'quantity' => $qty];
            }
        }

        $made = [];
        foreach ($groups as $to => $lines) {
            try {
                $transfer = $this->transfers->create($receiving, (int) $to, array_map(fn ($l) => array_diff_key($l, ['rec' => 1]), $lines),
                    "Plan de inventario #{$plan->id} · compra #{$purchase->id}", InventoryTransfer::PENDING, (int) $purchase->id);
            } catch (ValidationException|ModelNotFoundException) { // nunca frena la compra: se salta y se avisa
                foreach ($lines as $l) {
                    $skipped[] = ['rec' => $l['rec'], 'to' => (int) $to, 'qty' => $l['quantity']];
                }
                continue;
            }
            foreach ($lines as $l) {
                DB::table('forecast_transfer_recommendations')->where('id', $l['rec'])->update(['inventory_transfer_id' => $transfer->id, 'approved_qty' => $l['quantity']]);
            }
            $made[] = ['transfer_id' => (int) $transfer->id, 'to' => (int) $to, 'pieces' => array_sum(array_column($lines, 'quantity'))];
        }
        // Una sola vez: se marca lo que se creó (revisión: no lo que quedó en 0 ni lo que no se pudo crear)
        DB::table('forecast_transfer_recommendations')->whereIn('id', $rows->pluck('id')->all())->whereNotNull('inventory_transfer_id')
            ->update(['built_at' => now(), 'built_purchase_id' => $purchase->id, 'updated_at' => now()]);
        InventoryAuditLog::record($made === [] ? 'plan_transfers_skipped' : 'plan_transfers_built', 'inventory_forecast', (int) $plan->id, null,
            ['purchase_id' => (int) $purchase->id, 'product_id' => $productId, 'from' => $receiving, 'bought' => $bought, 'transfers' => $made, 'scaled' => $scaled,
                'skipped' => $skipped, 'unsized' => $unsized],
            $made === [] ? 'Los traslados de «Por conseguir» no se crearon al registrar la compra' : 'Los traslados de «Por conseguir» se crearon solos al registrar la compra');

        $text = $this->text((int) $plan->id, $label, $receiving, $made, $scaled, $skipped, $purchase, $names->all(), $unsized === []);
        if ($unsized !== []) {
            $sizes = DB::table('product_variants')->whereIn('id', array_unique(array_column($unsized, 'size')))->orderBy('id')->pluck('title')->implode(', ');
            $text .= " {$loose} " . ($loose === 1 ? 'pieza no dice su talla' : 'piezas no dicen su talla') . ": los traslados de {$sizes} no se crearon. "
                . ($purchase->status === InventoryPurchase::PENDING
                    ? 'Para que se creen, cancela la compra y regístrala otra vez con sus tallas.'
                    : 'Genera un plan nuevo para repartirlas.');
        }

        return $this->note = $text;
    }

    /**
     * Revisión (15/12/2026): recién recibida una compra (dentro de su misma transacción), sus traslados de «Por conseguir» que
     * todavía no salieron se corrigen con lo que llegó de verdad. $received: lo recibido por talla (sin talla, la clave 0).
     * - llegó a otro almacén que el de donde salen: se cancelan (el mismo freno que al registrarla);
     * - llegó menos de una talla: cada uno baja en la misma proporción (to_build_qty × lo que llegó ÷ lo aprobado, hacia abajo,
     *   la misma cuenta que al registrarla); nunca suben. Uno que queda sin piezas se cancela.
     * Corre aunque el interruptor esté apagado: los traslados ya existen y salen con lo que llegó. Devuelve el texto, o null.
     *
     * @param array<int, int> $received
     */
    public function afterReceive(InventoryPurchase $purchase, array $received): ?string
    {
        $this->note = null;
        if (!self::ready()) {
            return null;
        }
        $recs = DB::table('forecast_transfer_recommendations')->where('built_purchase_id', $purchase->id)->whereNotNull('inventory_transfer_id')
            ->orderBy('id')->get();
        if ($recs->isEmpty()) {
            return null;
        }
        $transfers = InventoryTransfer::whereIn('id', $recs->pluck('inventory_transfer_id')->unique()->all())
            ->whereIn('status', InventoryTransfer::NOT_DISPATCHED)->orderBy('id')->lockForUpdate()->with('lines')->get();
        if ($transfers->isEmpty()) {
            return null;
        }
        $planId = (int) $recs->first()->forecast_id;
        $productId = (int) $purchase->product_id;
        $label = $this->productName($productId);
        $names = DB::table('warehouses')->pluck('name', 'id');
        $where = fn (int $id) => $names[$id] ?? "el almacén #{$id}";
        $arrived = (int) $purchase->warehouse_id;

        // Llegó a otro almacén: lo que salía de donde se esperaba no puede salir con ella
        $away = $transfers->filter(fn (InventoryTransfer $t) => (int) $t->from_warehouse_id !== $arrived);
        if ($away->isNotEmpty()) {
            $planned = $where((int) $away->first()->from_warehouse_id);
            $cancelled = [];
            foreach ($away as $t) {
                $this->transfers->cancel($t, "La compra #{$purchase->id} llegó a {$where($arrived)}, no a {$planned}: este traslado salía con ella.");
                $cancelled[] = ['transfer_id' => (int) $t->id, 'to' => (int) $t->to_warehouse_id];
            }
            InventoryAuditLog::record('plan_transfers_cancelled', 'inventory_forecast', $planId, null,
                ['purchase_id' => (int) $purchase->id, 'product_id' => $productId, 'arrived' => $arrived, 'transfers' => $cancelled],
                'La compra llegó a otro almacén que el de donde salían sus traslados de «Por conseguir»');
            $n = count($cancelled);

            return $this->note = "Ojo: esta compra llegó a {$where($arrived)} y sus traslados del plan #{$planId} para {$label} salían de {$planned}: "
                . ($n === 1 ? 'se canceló' : "se cancelaron los {$n}") . '. Genera un plan nuevo para repartirla desde ahí.';
        }

        // Llegó menos: bajan en la misma proporción que al registrarla (con lo aprobado de cada talla en el plan)
        $approvedBySize = [];
        foreach (DB::table('forecast_purchase_recommendations')->where('forecast_id', $planId)->where('product_id', $productId)
            ->where('approved_qty', '>', 0)->whereNull('approved_supplier_id')->whereNull('inventory_purchase_id')->get(['variant_id', 'approved_qty']) as $a) {
            $approvedBySize[(int) $a->variant_id] = ($approvedBySize[(int) $a->variant_id] ?? 0) + (int) $a->approved_qty;
        }
        $open = $transfers->keyBy('id');
        $lower = [];   // traslado => [línea => piezas nuevas]
        $changed = []; // para la auditoría
        foreach ($recs as $r) {
            $transfer = $open->get((int) $r->inventory_transfer_id);
            if (!$transfer) {
                continue; // ya salió o se canceló: no se toca
            }
            $size = (int) $r->variant_id;
            $line = $transfer->lines->first(fn ($l) => (int) $l->product_id === (int) $r->product_id && (int) $l->variant_id === $size);
            $want = $approvedBySize[$size] ?? 0;
            $got = max(0, (int) ($received[$size] ?? 0));
            if (!$line || $want <= 0 || $got >= $want) {
                continue;
            }
            $new = min((int) $line->quantity, intdiv((int) $r->to_build_qty * $got, $want));
            if ($new < (int) $line->quantity) {
                $lower[(int) $transfer->id][(int) $line->id] = $new;
                $changed[] = ['rec' => (int) $r->id, 'transfer_id' => (int) $transfer->id, 'from' => (int) $line->quantity, 'to' => $new];
                DB::table('forecast_transfer_recommendations')->where('id', $r->id)->update(['approved_qty' => $new, 'updated_at' => now()]);
            }
        }
        if ($lower === []) {
            return null;
        }
        $left = [];
        $gone = [];
        foreach ($lower as $transferId => $lines) {
            $t = $this->transfers->lower($open->get($transferId), $lines, "Llegó menos de lo registrado en la compra #{$purchase->id}: baja en la misma proporción.");
            if ($t->status === InventoryTransfer::CANCELLED) {
                $gone[] = $where((int) $t->to_warehouse_id);
            } else {
                $left[] = $t->units() . ' a ' . $where((int) $t->to_warehouse_id);
            }
        }
        InventoryAuditLog::record('plan_transfers_lowered', 'inventory_forecast', $planId, null,
            ['purchase_id' => (int) $purchase->id, 'product_id' => $productId, 'received' => $received, 'lines' => $changed],
            'Llegó menos de lo registrado: los traslados de «Por conseguir» bajaron en la misma proporción');

        return $this->note = "Llegó menos de lo registrado: sus traslados del plan #{$planId} bajaron en la misma proporción"
            . ($left !== [] ? ': ' . implode(', ', $left) : '') . '.'
            . ($gone !== [] ? ' Se canceló el de ' . implode(', ', $gone) . ': no llegó nada para él.' : '');
    }

    private function text(int $planId, string $label, int $from, array $made, array $scaled, array $skipped, InventoryPurchase $purchase, array $names, bool $sized = true): string
    {
        $where = fn (int $id) => $names[$id] ?? "el almacén #{$id}";
        if ($made === []) {
            $out = "Los traslados del plan #{$planId} para {$label} no se crearon";
            $out .= $scaled !== [] && $skipped === [] && $sized ? ': la compra no trae piezas de las tallas que se iban a repartir.' : '.';
        } else {
            $n = count($made);
            $out = ($n === 1 ? 'Se creó solo 1 traslado «Pendiente»' : "Se crearon solos {$n} traslados «Pendiente»") . " del plan #{$planId} desde {$where($from)}: "
                . implode(', ', array_map(fn ($m) => $m['pieces'] . ' a ' . $where($m['to']), $made)) . '. '
                . ($purchase->status === InventoryPurchase::RECEIVED ? 'Salen cuando toques «Salió» en Inventario › «En camino».'
                    : 'Salen cuando llegue la compra y toques «Salió» en Inventario › «En camino».');
            if ($scaled !== []) {
                $out .= ' Compraste menos de lo aprobado: bajaron en la misma proporción.';
            }
        }
        if ($skipped !== []) {
            $out .= ' No se creó el de ' . implode(', ', array_unique(array_map(fn ($s) => $where($s['to']), $skipped))) . ': ese almacén ya no está activo.';
        }

        return $out;
    }

    private function productName(int $productId): string
    {
        $p = DB::table('products')->where('id', $productId)->first(['title', 'showable_name']);

        return (string) ($p ? ($p->showable_name ?: $p->title) : "el producto #{$productId}");
    }
}
