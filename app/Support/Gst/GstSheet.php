<?php

namespace App\Support\Gst;

use App\Support\Reports\Column;
use App\Support\Stock\StockLedger;

/** One GST table: a key, a title, an optional note, columns, rows and the totals of the summed columns. */
final readonly class GstSheet
{
    /** @var array<string, string> */
    public array $totals;

    /**
     * @param  list<Column>  $columns
     * @param  list<array<string, mixed>>  $rows
     */
    public function __construct(
        public string $key,
        public string $title,
        public ?string $note,
        public array $columns,
        public array $rows,
        bool $withTotals = true,
    ) {
        $totals = [];
        foreach ($withTotals && $rows !== [] ? $columns : [] as $column) {
            if (! $column->total) {
                continue;
            }
            $scale = $column->type === 'qty' ? 3 : ($column->type === 'int' ? 0 : 2);
            $sum = '0';
            foreach ($rows as $row) {
                $value = $row[$column->key] ?? null;
                if (is_numeric($value)) {
                    $sum = bcadd($sum, StockLedger::dec($value, $scale), $scale);
                }
            }
            $totals[$column->key] = $sum;
        }
        $this->totals = $totals;
    }
}
