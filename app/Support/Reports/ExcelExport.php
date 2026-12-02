<?php

namespace App\Support\Reports;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\StringCell;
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
        $this->table($writer, $heading, $columns, $labels, $rows, $totals, $totalLabel);
        $writer->close();
    }

    /**
     * Several tables in one workbook, one sheet each.
     *
     * @param  list<array{name: string, heading: list<string>, columns: list<Column>, labels: list<string>, rows: list<array<string, mixed>>, totals: array<string, string>}>  $sheets
     */
    public function writeBook(string $path, array $sheets, string $totalLabel): void
    {
        $writer = new Writer;
        $writer->openToFile($path);
        foreach ($sheets as $i => $sheet) {
            $current = $i === 0 ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            // Excel sheet names: at most 31 characters, none of \ / ? * [ ] :
            $current->setName(mb_substr((string) preg_replace('#[\\\\/?*\\[\\]:]#', ' ', $sheet['name']), 0, 31));
            $this->table($writer, $sheet['heading'], $sheet['columns'], $sheet['labels'], $sheet['rows'], $sheet['totals'], $totalLabel);
        }
        $writer->close();
    }

    /**
     * @param  list<string>  $heading
     * @param  list<Column>  $columns
     * @param  list<string>  $labels
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, string>  $totals
     */
    private function table(Writer $writer, array $heading, array $columns, array $labels, array $rows, array $totals, string $totalLabel): void
    {
        $bold = new Style(fontBold: true);
        foreach ($heading as $i => $line) {
            $writer->addRow(new Row([self::text($line, $i === 0 ? new Style(fontBold: true, fontSize: 14) : new Style)]));
        }
        $writer->addRow(Row::fromValues([]));
        $labelStyle = $bold->withBackgroundColor('EFEBE0');
        $writer->addRow(new Row(array_map(fn (string $label) => self::text($label, $labelStyle), $labels)));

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

        return self::text($value === null ? '' : (string) $value, $style ?? new Style);
    }

    /**
     * Text is always written as text. Cell::fromValue() turns a string starting with "=" into a live
     * formula, so a product or customer named "=HYPERLINK(...)" would run in the owner's Excel.
     */
    private static function text(string $value, Style $style): Cell
    {
        return $value === '' ? Cell::fromValue('', $style) : new StringCell($value, $style);
    }
}
