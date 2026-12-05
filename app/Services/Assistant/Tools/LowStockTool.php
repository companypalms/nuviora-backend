<?php

namespace App\Services\Assistant\Tools;

use App\Services\Replenishment\Coverage;

/**
 * Lo que se está acabando. .214 (dueño, 05/12/2026, «apruebo»): con el número único de días de stock (Coverage), el mismo
 * del plan, del aviso de Stock bajo del Dashboard y de «Tu día». Rojo: se acaba antes de que pueda llegar una compra;
 * naranja: no llega a la cobertura.
 */
class LowStockTool implements Tool
{
    public function __construct(private Coverage $coverage)
    {
    }

    public function name(): string
    {
        return 'stock_bajo';
    }

    public function description(): string
    {
        return 'Los productos que se están acabando, con su color (rojo: se acaba antes de que pueda llegar una compra; naranja: no llega a la cobertura): por almacén y talla, cuánto queda disponible, cuánto se vende por día y para cuántos días alcanza. Es el mismo número del plan de Reabastecimiento y del aviso de Stock bajo.';
    }

    public function parameters(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass(), 'required' => [], 'additionalProperties' => false];
    }

    public function working(array $args): string
    {
        return 'Revisando qué se está acabando…';
    }

    public function run(array $args): ToolResult
    {
        $low = array_values(array_filter($this->coverage->rows(), fn ($r) => $r['light'] !== 'green'));
        if ($low === []) {
            return new ToolResult(['resumen' => 'Nada se está acabando: todos los productos tienen cobertura suficiente.']);
        }
        $counts = Coverage::counts($low);
        $name = fn ($r) => $r['product'] . ($r['variant'] ? " {$r['variant']}" : '');

        return new ToolResult([
            'cuantos' => array_filter(['rojo' => $counts['red'] ?: null, 'naranja' => $counts['orange'] ?: null]),
            'productos' => array_map(fn ($r) => array_filter([
                'producto' => $name($r),
                'almacen' => $r['warehouse'],
                'nivel' => ($r['light'] === 'red' ? 'rojo: ' : 'naranja: ') . Coverage::LIGHT_TEXT[$r['light']],
                'disponible' => $r['available'],
                'alcanza_para_dias' => $r['days'],
                'se_vende_por_dia' => $r['per_day'],
                'tarda_en_llegar_una_compra_dias' => $r['lead_days'],
            ], fn ($v) => $v !== null), array_slice($low, 0, 40)),
        ], [
            ['type' => 'list', 'title' => 'Lo que se está acabando', 'items' => array_map(fn ($r) => [
                'text' => "{$name($r)} ({$r['warehouse']}): quedan {$r['available']}, alcanza para {$r['days']} días",
                'level' => $r['light'],
            ], array_slice($low, 0, 30))],
            ['type' => 'link', 'label' => 'Abrir reabastecimiento', 'to' => '/reabastecimiento'],
        ]);
    }
}
