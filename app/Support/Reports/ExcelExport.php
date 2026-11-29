<?php

namespace App\Support\Reports;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Writes a report to an .xlsx file: a title block, the header, the rows (numbers as numbers)
 * and the totals row. Labels are already translated by the caller.
 */
class ExcelExport
{
    /**
     * @param  list<string>  $heading  lines above the table (title, store, period)
     * @param  list<Column>  $columns
     * @param  list<string>  $labels  translated column labels
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, string>  $totals
     */
    public function write(string $path, array $heading, array $columns, array $labels, array $rows, array $totals, string $totalLabel): void
    {
        $writer = new Writer;
        $writer->openToFile($path);

        $bold = new Style(fontBold: true);
        foreach ($heading as $i => $line) {
            $writer->addRow(Row::fromValuesWithStyle([$line], $i === 0 ? new Style(fontBold: true, fontSize: 14) : new Style));
        }
        $writer->addRow(Row::fromValues([]));
        $writer->addRow(Row::fromValuesWithStyle($labels, $bold->withBackgroundColor('EFEBE0')));

        foreach ($rows as $row) {
            $writer->addRow(new Row(array_map(fn (Column $c) => $this->cell($c, $row[$c->key] ?? null), $columns)));
        }

        if ($totals !== []) {
            $cells = [];
            foreach ($columns as $i => $column) {
                $value = $totals[$column->key] ?? ($i === 0 ? $totalLabel : null);
                $cells[] = $this->cell($column, $value, $bold);
            }
            $writer->addRow(new Row($cells));
        }

        $writer->close();
    }

    private function cell(Column $column, mixed $value, ?Style $style = null): Cell
    {
        $format = match ($column->type) {
            'money' => '#,##0.00',
            'qty' => '#,##0.###',
            'pct' => '0.0',
            default => null,
        };

        if ($column->isNumeric() && is_numeric($value)) {
            $style = ($style ?? new Style);

            return Cell::fromValue((float) $value, $format ? $style->withFormat($format) : $style);
        }

        return Cell::fromValue($value === null ? '' : (string) $value, $style ?? new Style);
    }
}
