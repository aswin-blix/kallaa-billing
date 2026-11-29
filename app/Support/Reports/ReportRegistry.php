<?php

namespace App\Support\Reports;

use App\Support\Reports\Reports\CategorySales;
use App\Support\Reports\Reports\Collections;
use App\Support\Reports\Reports\CustomerDues;
use App\Support\Reports\Reports\GstSales;
use App\Support\Reports\Reports\HsnSummary;
use App\Support\Reports\Reports\ItemSales;
use App\Support\Reports\Reports\Profit;
use App\Support\Reports\Reports\PurchaseRegister;
use App\Support\Reports\Reports\SalesRegister;
use App\Support\Reports\Reports\SalesSummary;
use App\Support\Reports\Reports\StockLoss;
use App\Support\Reports\Reports\StockValuation;
use App\Support\Reports\Reports\SupplierDues;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The 13 reports, in the order the Reports page lists them. */
class ReportRegistry
{
    /** @var list<class-string<Report>> */
    public const REPORTS = [
        SalesSummary::class,
        SalesRegister::class,
        ItemSales::class,
        CategorySales::class,
        Collections::class,
        GstSales::class,
        HsnSummary::class,
        PurchaseRegister::class,
        SupplierDues::class,
        CustomerDues::class,
        Profit::class,
        StockValuation::class,
        StockLoss::class,
    ];

    /** @return array<string, Report> */
    public function all(): array
    {
        $reports = [];
        foreach (self::REPORTS as $class) {
            $report = app($class);
            $reports[$report->key()] = $report;
        }

        return $reports;
    }

    public function find(string $key): Report
    {
        return $this->all()[$key] ?? throw new NotFoundHttpException;
    }

    /**
     * Run a report and return everything a screen or export needs.
     *
     * @return array{columns: list<Column>, rows: list<array<string, mixed>>, totals: array<string, string>, truncated: bool}
     */
    public function run(Report $report, ReportFilters $filters): array
    {
        $columns = $report->columns($filters);
        $rows = $report->rows($filters);

        return [
            'columns' => $columns,
            'rows' => $rows,
            'totals' => $report->totals($rows, $columns),
            'truncated' => count($rows) >= Report::MAX_ROWS,
        ];
    }
}
