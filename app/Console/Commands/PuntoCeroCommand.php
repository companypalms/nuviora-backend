<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\Inventory\HoldRelease;
use App\Services\Inventory\PuntoCero;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * .201 (dueño, 05/12/2026): la limpieza del punto cero, una sola vez, después del conteo de las agencias. Sin --hacer solo
 * dice lo que haría; con --hacer guarda un respaldo, lo hace y enciende las reglas nuevas del apartado. --sin-sumar son los
 * pedidos que la agencia dijo que no tiene separados, o cuya pieza ya contó en su bodega. Las reglas, en
 * Inventory\PuntoCero y Inventory\HoldRelease.
 */
class PuntoCeroCommand extends Command
{
    protected $signature = 'inventory:punto-cero {--hacer : Lo hace (sin esto, solo mira)} {--sin-sumar= : Números de pedido separados por coma: los que la agencia no tiene separados o ya contó}';
    protected $description = 'Punto cero del inventario: cierra lo apartado de más sin sumar piezas, cancela los olvidados y enciende las reglas del apartado';

    public function handle(PuntoCero $puntoCero): int
    {
        $hacer = (bool) $this->option('hacer');
        $sinSumar = array_values(array_filter(preg_split('/[\s,;]+/', (string) $this->option('sin-sumar')) ?: []));

        $this->line('== PUNTO CERO (' . ($hacer ? 'LO HACE' : 'SOLO MIRA: no cambia nada') . ') ==');
        $plan = $hacer ? null : $puntoCero->plan($sinSumar);
        $result = $hacer ? $puntoCero->run($sinSumar) : null;
        $plan ??= $result['plan'];

        $statuses = DB::table('statuses')->pluck('description', 'id');
        $warehouses = DB::table('warehouses')->pluck('name', 'id');
        $products = DB::table('products')->get(['id', 'title', 'showable_name'])->keyBy('id');
        $variants = DB::table('product_variants')->pluck('title', 'id');
        $product = fn ($id) => trim(preg_replace('/\p{Cf}/u', '', (string) (isset($products[$id]) ? ($products[$id]->title ?: $products[$id]->showable_name) : "producto {$id}")));
        $pieces = fn ($held) => collect($held)->map(fn ($r) => $product($r['product_id']) . ($r['variant_id'] ? ' (' . ($variants[$r['variant_id']] ?? '') . ')' : '') . ' x' . $r['quantity'])->implode(', ');
        $where = fn ($held) => collect($held)->pluck('warehouse_id')->unique()->map(fn ($w) => $warehouses[$w] ?? "almacén {$w}")->implode(', ');
        $line = fn (Order $o, $held, string $extra = '') => '   ' . $o->number_label . ' · ' . ($statuses[$o->status_id] ?? '') . ' · ' . $where($held) . ' · ' . $pieces($held) . $extra;

        if ($plan['done_at']) {
            $this->line("El punto cero ya se hizo el {$plan['done_at']}. Esto es lo que queda.");
        }

        $this->line('1) LO QUE DIJO LA AGENCIA (se cierra sin sumarle nada): ' . ($plan['sin_sumar']->isEmpty() && !$plan['missing'] ? 'nada.' : ''));
        foreach ($plan['sin_sumar'] as $h) {
            $this->line($line($h['order'], $h['held']));
        }
        if ($plan['missing']) {
            $this->line('   !! No encontré (o hay más de uno): ' . implode(', ', array_map(fn ($n) => '#' . ltrim($n, '#'), $plan['missing'])) . '. Revisa los números.');
        }

        $this->line('2) PEDIDOS CERRADOS QUE EL SISTEMA CREE QUE APARTAN (se cierran sin sumarle nada): ' . ($plan['ghosts']->isEmpty() ? 'ninguno.' : $plan['ghosts']->count() . ' pedidos.'));
        $rows = $plan['ghosts']->flatMap(fn ($h) => collect($h['held']));
        foreach ($rows->groupBy('warehouse_id') as $w => $g) {
            $this->line('   - ' . ($warehouses[$w] ?? "almacén {$w}") . ': ' . $plan['ghosts']->filter(fn ($h) => collect($h['held'])->contains('warehouse_id', $w))->count()
                . ' pedidos (' . $g->where('quantity', '>', 0)->sum('quantity') . ' piezas apartadas y ' . abs($g->where('quantity', '<', 0)->sum('quantity')) . ' devueltas de más)');
        }

        $this->line('3) OLVIDADOS: nadie los tocó en ' . PuntoCero::FORGOTTEN_DAYS . ' días (se cancelan; al cliente no se le escribe; su pieza vuelve a la venta): '
            . ($plan['forgotten']->isEmpty() ? 'ninguno.' : $plan['forgotten']->count() . '.'));
        foreach ($plan['forgotten'] as $h) {
            $this->line($line($h['order'], collect($h['held'])->where('quantity', '>', 0), ' · ' . ($h['days'] ?? '?') . ' días sin tocar'));
        }
        if ($plan['kept']->isNotEmpty()) {
            $this->line('   No se tocan (' . $plan['kept']->count() . '):');
            foreach ($plan['kept'] as $h) {
                $this->line($line($h['order'], collect($h['held'])->where('quantity', '>', 0), ' · ' . $h['why']));
            }
        }

        $this->line('4) AL ENCENDER LAS REGLAS SE SUELTAN (vuelven a la venta; el pedido sigue en su estado): ' . (count($plan['release']) ? count($plan['release']) . '.' : 'nada.'));
        foreach ($plan['release'] as $d) {
            $held = app(\App\Services\Inventory\OrderStock::class)->held($d['order'])->where('quantity', '>', 0)->values();
            if ($held->isNotEmpty()) {
                $this->line($line($d['order'], $held, ' · ' . $d['why']));
            }
        }

        $this->line('5) SIGUEN EN LA CALLE DESPUÉS DEL CIERRE (no se tocan; salen en «Tu día»): ' . (count($plan['street']) ?: 'ninguno.'));
        foreach (array_slice($plan['street'], 0, 40) as $s) {
            $this->line('   #' . ltrim($s['name'], '#') . ' · ' . $s['status'] . ' · ' . $s['agency'] . ' · desde el ' . $s['since']);
        }

        if ($result) {
            $this->info("LISTO: {$result['closed']} pedidos cerrados sin sumar, {$result['cancelled']} olvidados cancelados y {$result['released']} piezas soltadas. "
                . 'Las reglas nuevas del apartado quedan encendidas (Programado no guarda pieza; en la bodega, máximo ' . HoldRelease::HOURS . ' horas).');
            $this->line("Respaldo: {$result['backup']}");
        } else {
            $this->line('No se cambió nada. Para hacerlo, pega el mismo comando con --hacer.');
        }

        return self::SUCCESS;
    }
}
