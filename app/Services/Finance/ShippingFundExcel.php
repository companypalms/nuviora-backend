<?php

namespace App\Services\Finance;

use App\Models\ShippingFund;
use App\Models\ShippingFundGuide as Guide;
use App\Models\ShippingFundTopup as Topup;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * El Excel del fondo de envíos: el mismo para el dueño y para la agencia (dueño, 30/12/2026: «lo más transparente para ambas partes»).
 * Todo desde que empezó: el resumen, los movimientos con lo que quedó después de cada uno, las guías y las cargas. Sin clientes ni ventas.
 */
class ShippingFundExcel
{
    private const MONEY = '#,##0.00;[Red]-#,##0.00';

    private const STATES = [Guide::CHARGED => 'Descontada', Guide::READING => 'Leyendo la guía', Guide::REVIEW => 'En revisión', Guide::COLLECT => 'Cobro a destino'];

    public function __construct(private ShippingFunds $funds)
    {
    }

    /** Lo deja en un archivo temporal y devuelve su ruta. */
    public function export(ShippingFund $fund): string
    {
        $balance = ShippingFunds::balance($fund->id);
        $entries = array_reverse($this->funds->entries($fund, $balance)); // de lo más viejo a lo más nuevo, como una libreta
        $guides = array_column(array_filter($entries, fn ($e) => $e['kind'] === 'guide'), 'row');
        $topups = array_column(array_filter($entries, fn ($e) => $e['kind'] === 'topup'), 'row');
        $live = array_filter($guides, fn (Guide $g) => $g->voided_at === null);
        $count = fn (string $company) => count(array_filter($live, fn (Guide $g) => $g->company === $company && $g->amount > 0));
        $sum = fn (string $company) => round(array_sum(array_map(fn (Guide $g) => $g->company === $company ? (float) $g->amount : 0, $live)), 2);

        $book = new Spreadsheet();
        $book->getProperties()->setCreator('Nuviora')->setTitle("Fondo de envíos de {$fund->agency?->names}");
        $book->removeSheetByIndex(0);
        $this->sheet($book, 'Resumen', [
            ["Fondo de envíos de {$fund->agency?->names}", ''],
            ['Hecho el', now()->format('d/m/Y H:i') . ' (hora de Venezuela)'],
            ['Desde', $fund->started_on?->format('d/m/Y')],
            ['Cargado (Bs)', round(array_sum(array_map(fn (Topup $t) => $t->voided_at ? 0 : $t->amount, $topups)), 2)],
            ['Descontado en guías (Bs)', round(array_sum(array_map(fn (Guide $g) => (float) $g->amount, $live)), 2)],
            ['Queda (Bs)', $balance],
            ['Guías de MRW descontadas', $count('MRW')], ['Guías de MRW (Bs)', $sum('MRW')],
            ['Guías de Zoom descontadas', $count('Zoom')], ['Guías de Zoom (Bs)', $sum('Zoom')],
            ['Guías sin descontar todavía', count(array_filter($live, fn (Guide $g) => $g->amount === null))],
        ], ['B4:B6', 'B8', 'B10']);
        $this->sheet($book, 'Movimientos', [['Fecha y hora', 'Qué fue', 'Detalle', 'Entró (Bs)', 'Salió (Bs)', 'Quedó (Bs)'], ...array_map(fn ($e) => [
            $e['moment']->format('d/m/Y H:i'),
            $e['kind'] === 'topup' ? ($e['row']->voided_at ? 'Carga anulada' : 'Carga del dueño') : ($e['row']->voided_at ? 'Guía anulada' : ($e['row']->amount === null ? 'Guía sin descontar' : 'Guía')),
            $e['kind'] === 'topup' ? "Pago móvil, referencia {$e['row']->reference}" . ($e['row']->voided_at ? ": {$e['row']->void_reason}" : '')
                : trim("{$e['row']->order_name} · {$e['row']->company} {$e['row']->guide_number}") . ($e['row']->voided_at ? ": {$e['row']->void_reason}" : ''),
            $e['change'] > 0 ? $e['change'] : null, $e['change'] < 0 ? -$e['change'] : null, $e['after'],
        ], $entries)], ['D:F']);
        $this->sheet($book, 'Guías', [['Día', 'Pedido', 'Empresa', 'N.º de guía', 'Motorizado', 'Monto (Bs)', 'Estado', 'Antes decía (Bs)', 'Nota'], ...array_map(fn (Guide $g) => [
            $g->guide_day->format('d/m/Y'), $g->order_name, $g->company, $g->guide_number, $g->rider, $g->amount,
            $g->voided_at ? 'Anulada' : self::STATES[ShippingFunds::stateOf($g)] . ($g->corrected && $g->amount !== null ? ' (corregida)' : ''), $g->previous_amount,
            $g->voided_at ? $g->void_reason : ShippingFunds::noteOf($g, false),
        ], $guides)], ['F', 'H']);
        $this->sheet($book, 'Cargas', [['Fecha del pago', 'Referencia', 'Monto (Bs)', '¿Le llegó a la agencia?', 'Anulada'], ...array_map(fn (Topup $t) => [
            $t->paid_on->format('d/m/Y'), $t->reference, $t->amount, [Topup::RECEIVED => 'Sí', Topup::MISSING => 'Dice que no'][$t->answer] ?? 'Sin contestar', $t->voided_at ? $t->void_reason : null,
        ], $topups)], ['C']);
        $book->setActiveSheetIndex(0);

        $path = tempnam(sys_get_temp_dir(), 'fondo') . '.xlsx';
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return $path;
    }

    /** @param list<string> $money las columnas o celdas con montos */
    private function sheet(Spreadsheet $book, string $title, array $rows, array $money): void
    {
        $sheet = $book->createSheet();
        $sheet->setTitle($title);
        foreach ($rows as $r => $row) {
            foreach (array_values($row) as $c => $value) {
                // lo escrito va como texto: una referencia no pierde sus ceros ni se vuelve una fórmula
                is_string($value) ? $sheet->setCellValueExplicit([$c + 1, $r + 1], $value, DataType::TYPE_STRING) : $sheet->setCellValue([$c + 1, $r + 1], $value);
            }
        }
        $width = $sheet->getHighestColumn();
        $sheet->getStyle($title === 'Resumen' ? 'A1:A' . count($rows) : "A1:{$width}1")->getFont()->setBold(true);
        foreach ($money as $range) {
            [$a, $b] = array_pad(explode(':', $range), 2, $range);
            $range = ctype_alpha($a) ? "{$a}2:{$b}" . max(2, count($rows)) : $range;
            $sheet->getStyle($range)->getNumberFormat()->setFormatCode(self::MONEY);
        }
        if ($title !== 'Resumen') {
            $sheet->freezePane('A2');
            $sheet->setAutoFilter("A1:{$width}" . max(1, count($rows)));
        }
        foreach (range('A', $width) as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
    }

    public static function filename(ShippingFund $fund): string
    {
        return 'Fondo de envios - ' . trim((string) preg_replace('/[^\pL\pN ]+/u', '', (string) $fund->agency?->names)) . ' - ' . now()->format('Y-m-d') . '.xlsx';
    }
}
