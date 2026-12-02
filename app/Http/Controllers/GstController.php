<?php

namespace App\Http\Controllers;

use App\Models\Purchase;
use App\Models\Store;
use App\Models\User;
use App\Support\Einvoice\EinvoiceService;
use App\Support\Gst\Cmp08Builder;
use App\Support\Gst\GstIssues;
use App\Support\Gst\GstPeriod;
use App\Support\Gst\Gstr1Builder;
use App\Support\Gst\Gstr1Json;
use App\Support\Gst\Gstr2bImporter;
use App\Support\Gst\Gstr3bBuilder;
use App\Support\Gst\GstScope;
use App\Support\Gst\GstSheet;
use App\Support\Gst\GstSheets;
use App\Support\Gst\ItcMatcher;
use App\Support\Reports\Column;
use App\Support\Reports\ExcelExport;
use App\Support\Reports\ReportFilters;
use App\Support\Reports\ReportRegistry;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use ZipArchive;

/**
 * GST filing help: the figures for GSTR-1 and GSTR-3B (or CMP-08 for a composition shop), things to fix
 * before filing, input tax credit matched with the uploaded GSTR-2B, and the files to upload or hand
 * to an accountant. Kallaa prepares the figures; the return itself is filed on the GST portal.
 */
class GstController extends Controller
{
    /** Rows of one table sent to the screen; the downloads always carry everything. */
    private const SCREEN_ROWS = 500;

    public function __construct(
        private readonly TenantContext $context,
        private readonly Gstr1Builder $gstr1,
        private readonly Gstr3bBuilder $gstr3b,
        private readonly Cmp08Builder $cmp08,
        private readonly GstIssues $issues,
        private readonly ItcMatcher $matcher,
        private readonly GstSheets $sheets,
    ) {}

    public function index(Request $request): Response
    {
        [$scope, $period] = $this->scope($request);
        $status = $scope->store->gstStatus();
        $props = $this->common($request, $scope, $period);

        if ($status === Store::GST_REGULAR) {
            $g1 = $this->gstr1->build($scope, $period);
            $itc = $this->matcher->forPeriod($scope, $period);
            $props += [
                'totals' => $g1['totals'],
                'issues' => $this->issues->find($scope, $period, $g1),
                'gstr3b' => $this->gstr3b->build($g1, $itc['credit']),
                'itc' => ['counts' => $itc['counts'], 'missing_periods' => $itc['missing_periods'], 'unpaid' => count($itc['unpaid'])],
            ];
        } elseif ($status === Store::GST_COMPOSITION) {
            $props += ['cmp08' => $this->cmp08->build($scope, $period)];
        }

        return Inertia::render('gst/Index', $props);
    }

    public function gstr1(Request $request): Response|RedirectResponse
    {
        [$scope, $period] = $this->scope($request);
        if ($scope->store->gstStatus() !== Store::GST_REGULAR) {
            return to_route('gst.index');
        }

        return Inertia::render('gst/Gstr1', [
            ...$this->common($request, $scope, $period),
            'sheets' => array_map($this->screen(...), $this->sheets->gstr1($this->gstr1->build($scope, $period))),
        ]);
    }

    public function itc(Request $request): Response|RedirectResponse
    {
        [$scope, $period] = $this->scope($request);
        if ($scope->store->gstStatus() !== Store::GST_REGULAR) {
            return to_route('gst.index');
        }
        $itc = $this->matcher->forPeriod($scope, $period);

        return Inertia::render('gst/Itc', [
            ...$this->common($request, $scope, $period),
            'uploaded' => $itc['uploaded'],
            'missingPeriods' => $itc['missing_periods'],
            'rows' => array_slice($itc['rows'], 0, self::SCREEN_ROWS),
            'rowCount' => count($itc['rows']),
            'counts' => $itc['counts'],
            'credit' => $itc['credit'],
            'unpaid' => $itc['unpaid'],
            'warnDays' => ItcMatcher::WARN_DAYS,
        ]);
    }

    public function updateSetup(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'gst_scheme' => ['required', Rule::in([Store::GST_REGULAR, Store::GST_COMPOSITION])],
            'gst_filing' => ['required', Rule::in(['monthly', 'quarterly'])],
            'gst_turnover_above_5cr' => ['required', 'boolean'],
            'einvoice_enabled' => ['sometimes', 'boolean'],
            'gst_legal_name' => ['nullable', 'string', 'min:3', 'max:100'],
        ]);
        // E-invoicing is the law only above ₹5 crore turnover, and only for a regular registration.
        if (! empty($data['einvoice_enabled']) && (! $data['gst_turnover_above_5cr'] || $data['gst_scheme'] !== Store::GST_REGULAR)) {
            throw ValidationException::withMessages(['einvoice_enabled' => __('E-invoicing is only for a regular registration with turnover above ₹5 crore.')]);
        }
        $data['einvoice_enabled'] = ! empty($data['einvoice_enabled']);
        // Composition is only for turnover up to ₹1.5 crore, and quarterly GSTR-1 (QRMP) up to ₹5 crore.
        if ($data['gst_turnover_above_5cr']) {
            $request->validate([
                'gst_scheme' => [Rule::in([Store::GST_REGULAR])],
                'gst_filing' => [Rule::in(['monthly'])],
            ], [
                'gst_scheme.in' => __('The composition scheme is not allowed above ₹5 crore turnover.'),
                'gst_filing.in' => __('Quarterly filing is not allowed above ₹5 crore turnover.'),
            ]);
        }

        // One GSTIN, one registration: every store under it gets the same settings.
        $scope = GstScope::current($this->context);
        Store::query()->whereIn('id', $scope->storeIds)->update($data);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('GST settings saved.')]);

        return back();
    }

    public function upload2b(Request $request, Gstr2bImporter $importer): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:8192']], [
            'file.max' => __('The file is larger than 8 MB.'),
        ]);
        $scope = GstScope::current($this->context);
        abort_unless($scope->store->gstStatus() === Store::GST_REGULAR, 404);

        /** @var User $user */
        $user = $request->user();
        $file = $request->file('file');
        $result = $importer->import($scope, is_array($file) || $file === null ? '' : (string) $file->get(), $user->id);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('GSTR-2B loaded: :count lines.', ['count' => $result['rows']])]);

        return to_route('gst.itc', ['month' => $result['period']]);
    }

    /** Mark a supplier bill "do not claim credit" (or claim it again). */
    public function setCredit(Request $request, string $purchase): RedirectResponse
    {
        $data = $request->validate(['no_itc' => ['required', 'boolean']]);
        $scope = GstScope::current($this->context);

        Purchase::query()->whereIn('store_id', $scope->storeIds)->whereKey($purchase)->firstOrFail()
            ->forceFill(['no_itc' => (bool) $data['no_itc']])->save();

        return back();
    }

    /** GSTR-1 as the JSON file the GST portal takes ("Prepare offline" upload). */
    public function gstr1Json(Request $request, Gstr1Json $json): HttpResponse
    {
        [$scope, $period] = $this->scope($request);
        abort_unless($scope->store->gstStatus() === Store::GST_REGULAR, 404);

        $name = 'GSTR1_'.$scope->store->gstin.'_'.$period->portalCode().'.json';

        return response()->json($json->make($this->gstr1->build($scope, $period), $scope, $period), 200, [
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** Every GST table of the period in one Excel workbook. */
    public function excel(Request $request, ExcelExport $export): BinaryFileResponse
    {
        [$scope, $period] = $this->scope($request);
        abort_unless($scope->store->gstStatus() === Store::GST_REGULAR, 404);

        $path = $this->workbook($export, $scope, $period);

        return response()->download($path, 'kallaa-gst-'.$period->month.'.xlsx')->deleteFileAfterSend();
    }

    /** One zip for the accountant: the workbook, the GSTR-1 JSON, and the sales and purchase registers. */
    public function pack(Request $request, ExcelExport $export, Gstr1Json $json, ReportRegistry $reports): BinaryFileResponse
    {
        [$scope, $period] = $this->scope($request);
        abort_unless($scope->store->gstStatus() === Store::GST_REGULAR, 404);

        $temp = [];
        $zipPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'kallaa-gst-'.Str::uuid()->toString().'.zip';
        try {
            $zip = new ZipArchive;
            abort_unless($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 500);

            $temp[] = $workbook = $this->workbook($export, $scope, $period);
            $zip->addFile($workbook, 'gst-figures-'.$period->month.'.xlsx');
            $zip->addFromString(
                'GSTR1_'.$scope->store->gstin.'_'.$period->portalCode().'.json',
                (string) json_encode($json->make($this->gstr1->build($scope, $period), $scope, $period), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            );

            $filters = new ReportFilters($period->from, $period->to, 'gst', $scope->storeIds, false, null);
            foreach (['sales-register', 'purchase-register'] as $key) {
                $report = $reports->find($key);
                $result = $reports->run($report, $filters);
                $temp[] = $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'kallaa-gst-'.Str::uuid()->toString().'.xlsx';
                $export->write($path, [$this->t($report->title()), implode(', ', $scope->storeNames()), $period->label()], $result['columns'], array_map(fn (Column $c) => $this->t($c->label), $result['columns']), $result['rows'], $result['totals'], $this->t('Total'));
                $zip->addFile($path, $key.'-'.$period->month.'.xlsx');
            }
            $zip->close();
        } catch (\Throwable $e) {
            @unlink($zipPath);
            throw $e;
        } finally {
            array_map(fn (string $p) => @unlink($p), $temp);
        }

        return response()->download($zipPath, 'kallaa-gst-pack-'.$period->month.'.zip')->deleteFileAfterSend();
    }

    private function workbook(ExcelExport $export, GstScope $scope, GstPeriod $period): string
    {
        $g1 = $this->gstr1->build($scope, $period);
        $itc = $this->matcher->forPeriod($scope, $period);
        $heading = [implode(', ', $scope->storeNames()).' · GSTIN '.$scope->store->gstin, $period->label()];

        $sheets = [];
        foreach ([$this->sheets->gstr3b($this->gstr3b->build($g1, $itc['credit'])), ...$this->sheets->gstr1($g1), ...$this->sheets->itc($itc)] as $sheet) {
            $sheets[] = [
                'name' => $sheet->key,
                'heading' => [$this->t($sheet->title), ...$heading, ...($sheet->note !== null ? [$this->t($sheet->note)] : [])],
                'columns' => $sheet->columns,
                'labels' => array_map(fn (Column $c) => $this->t($c->label), $sheet->columns),
                'rows' => $sheet->rows,
                'totals' => $sheet->totals,
            ];
        }

        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'kallaa-gst-'.Str::uuid()->toString().'.xlsx';
        try {
            $export->writeBook($path, $sheets, $this->t('Total'));
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        }

        return $path;
    }

    /** @return array{0: GstScope, 1: GstPeriod} */
    private function scope(Request $request): array
    {
        $scope = GstScope::current($this->context);
        $month = $request->query('month');

        return [$scope, GstPeriod::for($scope->store, is_string($month) ? $month : null)];
    }

    /**
     * What every GST page shows: whose return, which period, and the settings.
     *
     * @return array<string, mixed>
     */
    private function common(Request $request, GstScope $scope, GstPeriod $period): array
    {
        /** @var User $user */
        $user = $request->user();
        $store = $scope->store;

        return [
            'gst' => [
                'status' => $store->gstStatus(),
                'gstin' => $store->gstin,
                'scheme' => $store->gst_scheme,
                'filing' => $store->gst_filing,
                'above_5cr' => $store->gst_turnover_above_5cr,
                'stores' => $scope->storeNames(),
                'hidden_stores' => $scope->hiddenStores,
                'einvoice_enabled' => $store->einvoice_enabled,
                'legal_name' => $store->gst_legal_name,
                'einvoice_live' => app(EinvoiceService::class)->provider()->isLive(),
            ],
            'period' => $period->toArray(),
            'periods' => GstPeriod::choices($store),
            'canEdit' => $user->can('settings.store'),
        ];
    }

    /**
     * A table for the screen: columns as arrays and at most SCREEN_ROWS rows.
     *
     * @return array<string, mixed>
     */
    private function screen(GstSheet $sheet): array
    {
        return [
            'key' => $sheet->key,
            'title' => $sheet->title,
            'note' => $sheet->note,
            'columns' => array_map(fn (Column $c) => $c->toArray(), $sheet->columns),
            'rows' => array_slice($sheet->rows, 0, self::SCREEN_ROWS),
            'row_count' => count($sheet->rows),
            'totals' => $sheet->totals,
        ];
    }

    private function t(string $key): string
    {
        $value = __($key);

        return is_string($value) ? $value : $key;
    }
}
