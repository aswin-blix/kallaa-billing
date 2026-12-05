<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Category;
use App\Models\Product;
use App\Support\Business\BusinessType;
use App\Support\Catalogue\PriceHistory;
use App\Support\Catalogue\ProductImporter;
use App\Support\Catalogue\UnreadableImportFile;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** Product bulk edit (prices, GST, flags) and bulk upload from Excel / CSV. */
class ProductBulkController extends Controller
{
    private const PREVIEW_TTL_MINUTES = 30;

    /** Preview rows sent to the page at a time; the whole file stays in the cache for the commit. */
    public const PREVIEW_PAGE_ROWS = 200;

    public const MAX_EDIT_ROWS = 300;

    public function __construct(
        private readonly TenantContext $context,
        private readonly PriceHistory $history,
    ) {}

    public function edit(Request $request, ProductController $products): Response
    {
        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'category' => $request->query('category'),
            'status' => $request->query('status', 'active'),
        ];

        $rows = $products->listQuery($filters)->limit(self::MAX_EDIT_ROWS)->get()->map(fn (Product $p) => [
            'id' => $p->id,
            'code' => $p->code,
            'name' => $p->name,
            'unit' => $p->unit?->short_name,
            'category' => $p->category?->name,
            'purchase_price' => $p->purchase_price,
            'selling_price' => $p->selling_price,
            'mrp' => $p->mrp,
            'gst_rate' => rtrim(rtrim($p->gst_rate, '0'), '.') ?: '0',
            'min_stock' => $p->min_stock,
            'is_highlighted' => $p->is_highlighted,
            'is_active' => $p->is_active,
        ]);

        return Inertia::render('products/BulkEdit', [
            'rows' => $rows,
            'limit' => self::MAX_EDIT_ROWS,
            'filters' => $filters,
            'categories' => Category::query()->orderBy('sort')->orderBy('name')->get(['id', 'name']),
            'gstRates' => Product::GST_RATES,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $accountId = $this->context->requireAccountId();

        $data = $request->validate([
            'rows' => ['required', 'array', 'max:'.self::MAX_EDIT_ROWS],
            'rows.*.id' => ['required', 'uuid', Rule::exists('products', 'id')->where('account_id', $accountId)],
            'rows.*.purchase_price' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'rows.*.selling_price' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'rows.*.mrp' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'rows.*.gst_rate' => ['required', Rule::in(Product::GST_RATES)],
            'rows.*.min_stock' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'rows.*.is_highlighted' => ['required', 'boolean'],
            'rows.*.is_active' => ['required', 'boolean'],
        ]);

        $errors = [];
        foreach ($data['rows'] as $i => $row) {
            if ($row['mrp'] !== null && (float) $row['mrp'] < (float) $row['selling_price']) {
                $errors["rows.{$i}.mrp"] = __('MRP can\'t be lower than the selling price.');
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $changed = DB::transaction(function () use ($data, $request): int {
            $products = Product::query()->whereIn('id', array_column($data['rows'], 'id'))->get()->keyBy('id');
            $count = 0;

            foreach ($data['rows'] as $row) {
                $product = $products[$row['id']];
                $before = $product->only(PriceHistory::FIELDS);
                $product->fill(array_diff_key($row, ['id' => true]));

                if ($product->isDirty()) {
                    $product->save();
                    $this->history->record($product->id, $before, $row, 'bulk_edit', $request->user()?->id);
                    $count++;
                }
            }

            return $count;
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice('{0} Nothing changed.|{1} Saved 1 product.|[2,*] Saved :count products.', $changed, ['count' => $changed])]);

        return back();
    }

    public function import(Request $request): Response
    {
        $token = (string) $request->query('token', '');
        $preview = $token !== '' ? Cache::get($this->cacheKey($token)) : null;
        $show = $request->query('show') === 'error' ? 'error' : 'all';

        $rows = null;
        if ($preview) {
            $matching = array_values(array_filter($preview['rows'], fn (array $r) => $show === 'all' || $r['action'] === 'error'));
            $page = max(1, (int) $request->query('page', '1'));
            $rows = (new LengthAwarePaginator(
                array_slice($matching, ($page - 1) * self::PREVIEW_PAGE_ROWS, self::PREVIEW_PAGE_ROWS),
                count($matching),
                self::PREVIEW_PAGE_ROWS,
                $page,
                ['path' => route('products.import')],
            ))->withQueryString();
            unset($preview['rows']);
        }

        return Inertia::render('products/Import', [
            'token' => $preview ? $token : null,
            'preview' => $preview,
            'rows' => $rows,
            'show' => $show,
            'columns' => array_keys(ProductImporter::COLUMNS),
        ]);
    }

    public function preview(Request $request, ProductImporter $importer): RedirectResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'max:5120', 'mimes:csv,txt,xlsx'],
        ], ['file.mimes' => __('Upload an Excel (.xlsx) or CSV file.')]);

        try {
            $preview = $importer->preview($request->file('file'), $this->context->requireAccountId());
        } catch (UnreadableImportFile $e) {
            report($e);

            return back()->withErrors(['file' => __('This file could not be read. Save it again from Excel as .xlsx or CSV and upload that.')]);
        }

        if ($preview['rows'] === []) {
            return back()->withErrors(['file' => __('No product rows found. Check that the first row has the column names.')]);
        }

        $token = Str::random(32);
        Cache::put($this->cacheKey($token), $preview + ['fileName' => $request->file('file')->getClientOriginalName()], now()->addMinutes(self::PREVIEW_TTL_MINUTES));

        return redirect()->route('products.import', ['token' => $token]);
    }

    public function commit(Request $request, string $token, ProductImporter $importer): RedirectResponse
    {
        $preview = Cache::pull($this->cacheKey($token));

        if (! $preview) {
            return redirect()->route('products.import')->withErrors(['file' => __('That preview has expired. Upload the file again.')]);
        }

        $result = $importer->commit($preview['rows'], $this->context->requireAccountId(), $request->user()?->id);
        $message = __('Imported: :created new, :updated updated, :skipped skipped.', ['created' => $result['created'], 'updated' => $result['updated'], 'skipped' => $result['skipped']]);

        // Rows that changed since the preview are skipped and named, so they can be fixed and uploaded again.
        Inertia::flash('toast', $result['problems'] === []
            ? ['type' => 'success', 'message' => $message]
            : ['type' => 'warning', 'message' => $message.' '.implode(' ', array_slice($result['problems'], 0, 5))]);

        return redirect()->route('products.index');
    }

    public function template(ProductImporter $importer): HttpResponse
    {
        $medicines = BusinessType::has(Account::query()->find($this->context->requireAccountId()), 'drugs');

        return response($importer->template($medicines), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="kallaa-products-template.csv"',
        ]);
    }

    /** Previews are per account and per user, so nobody else can commit them. */
    private function cacheKey(string $token): string
    {
        return 'product-import:'.$this->context->requireAccountId().':'.auth()->id().':'.$token;
    }
}
