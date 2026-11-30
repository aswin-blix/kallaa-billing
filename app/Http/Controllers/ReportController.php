<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\Store;
use App\Support\Reports\Column;
use App\Support\Reports\ExcelExport;
use App\Support\Reports\Report;
use App\Support\Reports\ReportFilters;
use App\Support\Reports\ReportRegistry;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** The Reports page, each report on screen, as Excel, and as a print / PDF page. */
class ReportController extends Controller
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly ReportRegistry $reports,
    ) {}

    public function index(): Response
    {
        return Inertia::render('reports/Index', [
            'reports' => array_values(array_map(fn (Report $r) => [
                'key' => $r->key(),
                'title' => $r->title(),
                'description' => $r->description(),
                'group' => $r->group(),
            ], $this->reports->all())),
        ]);
    }

    public function show(Request $request, string $report): Response
    {
        $definition = $this->reports->find($report);
        $filters = ReportFilters::fromRequest($request, $this->context);
        $result = $this->reports->run($definition, $filters);

        return Inertia::render('reports/Show', [
            'report' => [
                'key' => $definition->key(),
                'title' => $definition->title(),
                'description' => $definition->description(),
                'note' => $definition->note(),
                'filters' => $definition->filters(),
            ],
            'columns' => array_map(fn (Column $c) => $c->toArray(), $result['columns']),
            'rows' => $result['rows'],
            'totals' => $result['totals'],
            'truncated' => $result['truncated'],
            'filters' => $filters->toArray(),
            'stores' => $this->storeOptions(),
            'categories' => in_array('category', $definition->filters(), true)
                ? Category::query()->orderBy('sort')->orderBy('name')->get(['id', 'name', 'parent_id'])
                : [],
        ]);
    }

    public function excel(Request $request, ExcelExport $export, string $report): BinaryFileResponse
    {
        $definition = $this->reports->find($report);
        $filters = ReportFilters::fromRequest($request, $this->context);
        $result = $this->reports->run($definition, $filters);

        // One file per download, removed once sent (or straight away if writing it fails).
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'kallaa-report-'.Str::uuid()->toString().'.xlsx';
        try {
            $export->write(
                $path,
                $this->heading($definition, $filters),
                $result['columns'],
                array_map(fn (Column $c) => $this->t($c->label), $result['columns']),
                $result['rows'],
                $result['totals'],
                $this->t('Total'),
            );
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        }

        $name = 'kallaa-'.$definition->key().'-'.$filters->from.'-to-'.$filters->to.'.xlsx';

        return response()->download($path, $name)->deleteFileAfterSend();
    }

    public function print(Request $request, string $report): View
    {
        $definition = $this->reports->find($report);
        $filters = ReportFilters::fromRequest($request, $this->context);
        $result = $this->reports->run($definition, $filters);

        return view('reports.print', [
            'heading' => $this->heading($definition, $filters),
            'note' => $definition->note() ? $this->t($definition->note()) : null,
            'columns' => $result['columns'],
            'rows' => $result['rows'],
            'totals' => $result['totals'],
            'truncated' => $result['truncated'],
            'label' => fn (string $label) => $this->t($label),
        ]);
    }

    /**
     * Title, stores and period lines for exports.
     *
     * @return list<string>
     */
    private function heading(Report $report, ReportFilters $filters): array
    {
        $stores = implode(', ', $filters->storeNames());
        $dated = in_array('dates', $report->filters(), true);

        return array_values(array_filter([
            $this->t($report->title()),
            $stores,
            $dated
                ? $this->t('From').' '.date('d-m-Y', (int) strtotime($filters->from)).' '.$this->t('to').' '.date('d-m-Y', (int) strtotime($filters->to))
                : $this->t('As of').' '.now()->format('d-m-Y H:i'),
        ]));
    }

    /**
     * Store choices for the filter: only when the login covers more than one store.
     *
     * @return list<array{id: string, name: string}>
     */
    private function storeOptions(): array
    {
        $ids = $this->context->storeIds();
        if (count($ids) < 2) {
            return [];
        }

        return array_values(Store::query()->whereIn('id', $ids)->orderBy('name')->get(['id', 'name'])
            ->map(fn (Store $s) => ['id' => $s->id, 'name' => $s->name])->all());
    }

    private function t(string $key): string
    {
        $value = __($key);

        return is_string($value) ? $value : Str::of($key)->toString();
    }
}
