<?php

namespace App\Support\Catalogue;

use App\Models\Account;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Unit;
use App\Support\Business\BusinessType;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenSpout\Common\Exception\OpenSpoutException;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

/**
 * Bulk product upload from .xlsx or .csv.
 *
 * Step 1, preview(): read the file, match columns by header, check every row
 * and say what will happen (create / update / error) without saving anything.
 * Step 2, commit(): save the valid rows. Rows are matched to existing products
 * by code, then by barcode. Missing categories and brands are created; units
 * must already exist (by code or short name), so typos don't create junk units.
 */
class ProductImporter
{
    public const MAX_ROWS = 5000;

    /** Header aliases → field. Headers are compared lower-case with spaces/underscores removed. */
    public const COLUMNS = [
        'code' => ['code', 'productcode', 'itemcode', 'sku'],
        'name' => ['name', 'productname', 'itemname', 'product'],
        'name_ta' => ['nameta', 'tamilname', 'nameintamil'],
        'item_type' => ['type', 'itemtype', 'goodsorservice', 'kind'],
        'category' => ['category', 'categoryname'],
        'brand' => ['brand', 'brandname'],
        'unit' => ['unit', 'uom'],
        'purchase_price' => ['purchaseprice', 'cost', 'buyprice', 'purchaserate'],
        'selling_price' => ['sellingprice', 'price', 'salesprice', 'rate', 'salerate'],
        'mrp' => ['mrp'],
        'gst_rate' => ['gstrate', 'gst', 'tax', 'taxrate', 'gst%'],
        'hsn' => ['hsn', 'hsncode', 'sac', 'saccode', 'hsnsac', 'hsn/sac'],
        'barcode' => ['barcode', 'ean'],
        'min_stock' => ['minstock', 'minimumstock', 'reorderlevel'],
        'track_stock' => ['trackstock', 'maintainstock'],
        'highlighted' => ['highlighted', 'showinhighlights', 'quickbill'],
        'active' => ['active', 'isactive', 'status'],
        // Products with sizes (Phase 12F): rows with the same group are sizes of one product.
        'group' => ['group', 'productgroup', 'sizesof', 'productwithsizes'],
        'size' => ['size', 'variant', 'strength', 'packsize'],
        // Medicines (Phase 12G): empty cells leave what the product has.
        'schedule' => ['schedule', 'drugschedule'],
        'manufacturer' => ['manufacturer', 'maker', 'mfr', 'company', 'manufacturedby'],
        'composition' => ['composition', 'salt', 'generic', 'genericname', 'contents'],
        'narcotic' => ['narcotic', 'ndps'],
    ];

    /** What a row without a type becomes: the account's kind of business decides (BusinessType). */
    private string $defaultType = Product::GOODS;

    /** @var array<string, true> products that still have stock somewhere: they can't become services */
    private array $stocked = [];

    /** @var array<string, string> "group|size" (lower case) → product id, sizes already in the list */
    private array $sizes = [];

    /** @var array<string, string> product id → its group's name (lower case) */
    private array $groupOf = [];

    /** @var array<string, int> "group|size" → line, in this file */
    private array $seenSizes = [];

    public function __construct(private readonly PriceHistory $history) {}

    /**
     * @return array{rows: list<array<string, mixed>>, unknownHeaders: list<string>, summary: array<string, int>}
     */
    public function preview(UploadedFile $file, string $accountId): array
    {
        [$headers, $records] = $this->read($file);
        $map = $this->mapHeaders($headers);

        $units = Unit::query()->where('is_active', true)->get();
        $this->defaultType = BusinessType::defaultItemType(Account::query()->find($accountId));
        $this->stocked = array_fill_keys(DB::table('product_stocks')->where('qty', '<>', 0)->distinct()->pluck('product_id')->all(), true);
        $existingByCode = Product::query()->pluck('id', 'code')->all();
        $existingByBarcode = Product::query()->whereNotNull('barcode')->pluck('id', 'barcode')->all();
        $this->sizes = [];
        $this->groupOf = [];
        foreach (Product::query()->whereNotNull('group_id')->with('group:id,name')->get(['id', 'group_id', 'option1_value', 'option2_value']) as $p) {
            $this->groupOf[$p->id] = mb_strtolower((string) $p->group?->name);
            if ($p->option2_value === null) {
                $this->sizes[mb_strtolower($p->group?->name.'|'.$p->option1_value)] = $p->id;
            }
        }
        $seenCodes = [];
        $seenBarcodes = [];
        $this->seenSizes = [];

        $rows = [];
        foreach ($records as $index => $record) {
            $values = [];
            foreach ($map as $column => $field) {
                $values[$field] = trim((string) ($record[$column] ?? ''));
            }

            if (implode('', $values) === '') {
                continue; // blank line
            }

            $rows[] = $this->checkRow($index + 2, $values, $units, $existingByCode, $existingByBarcode, $seenCodes, $seenBarcodes);
        }

        return [
            'rows' => $rows,
            'unknownHeaders' => array_values(array_diff($headers, array_keys($map))),
            'summary' => [
                'create' => count(array_filter($rows, fn ($r) => $r['action'] === 'create')),
                'update' => count(array_filter($rows, fn ($r) => $r['action'] === 'update')),
                'error' => count(array_filter($rows, fn ($r) => $r['action'] === 'error')),
            ],
        ];
    }

    /**
     * Save the previewed rows. Things may have changed since the preview (someone added a product
     * with the same code, or deleted one being updated), so each row is checked again and saved on
     * its own: a row that now clashes is skipped and reported, the rest are saved.
     *
     * @param  list<array<string, mixed>>  $rows  rows from preview()
     * @return array{created: int, updated: int, skipped: int, problems: list<string>}
     */
    public function commit(array $rows, string $accountId, ?int $userId): array
    {
        $result = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'problems' => []];

        DB::transaction(function () use ($rows, $accountId, $userId, &$result): void {
            $categories = [];
            $brands = [];
            $groups = [];

            foreach ($rows as $row) {
                if ($row['action'] === 'error') {
                    $result['skipped']++;

                    continue;
                }

                $data = $row['data'];

                try {
                    // Each row in its own savepoint, so one clash doesn't undo the others.
                    $done = DB::transaction(function () use ($row, $data, $accountId, $userId, &$categories, &$brands, &$groups): string {
                        $categoryId = $data['category'] !== '' ? $this->named(Category::class, $data['category'], $accountId, $categories) : null;
                        $brandId = $data['brand'] !== '' ? $this->named(Brand::class, $data['brand'], $accountId, $brands) : null;
                        $attributes = $this->attributes($data, $categoryId, $brandId);
                        if (($data['group'] ?? '') !== '') {
                            $groupId = $this->namedGroup($data['group'], $accountId, $categoryId, $brandId, $groups, array_intersect_key($attributes, array_flip(DrugDetails::FIELDS)));
                            // The group gives the name, category and brand (the database copies them).
                            $attributes = [...$attributes, 'group_id' => $groupId, 'option1_value' => $data['size'], 'name' => $data['group']];
                        }

                        // A product with this code may have been added since the preview: update it instead.
                        $productId = $row['action'] === 'update'
                            ? $row['productId']
                            : ($data['code'] !== '' ? Product::query()->where('code', $data['code'])->value('id') : null);

                        if ($productId !== null) {
                            $product = Product::query()->whereKey($productId)->lockForUpdate()->firstOrFail();
                            $before = $product->only(PriceHistory::FIELDS);
                            $product->update($attributes);
                            $this->history->record($product->id, $before, $attributes, 'import', $userId);

                            return 'updated';
                        }

                        Product::query()->create([...$attributes, 'account_id' => $accountId, 'code' => $data['code']]);

                        return 'created';
                    });
                    $result[$done]++;
                } catch (UniqueConstraintViolationException) {
                    $result['skipped']++;
                    $result['problems'][] = __('Row :row: the code, barcode or size is now used by another product.', ['row' => $row['line']]);
                } catch (ModelNotFoundException) {
                    $result['skipped']++;
                    $result['problems'][] = __('Row :row: the product was deleted after the preview.', ['row' => $row['line']]);
                }
            }
        });

        return $result;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data, ?string $categoryId, ?string $brandId): array
    {
        return array_filter([
            'name' => $data['name'],
            'name_ta' => $data['name_ta'] ?: null,
            'category_id' => $categoryId,
            'brand_id' => $brandId,
            'unit_id' => $data['unit_id'],
            'item_type' => $data['item_type'] ?? null,
            'purchase_price' => $data['purchase_price'],
            'selling_price' => $data['selling_price'],
            'mrp' => $data['mrp'],
            'gst_rate' => $data['gst_rate'],
            'hsn' => $data['hsn'] ?: null,
            'barcode' => $data['barcode'] ?: null,
            'min_stock' => $data['min_stock'],
            'track_stock' => $data['track_stock'],
            'is_highlighted' => $data['highlighted'],
            'is_active' => $data['active'],
            'drug_schedule' => $data['drug_schedule'] ?? null,
            'manufacturer' => ($data['manufacturer'] ?? '') ?: null,
            'composition' => ($data['composition'] ?? '') ?: null,
            'is_narcotic' => ($data['narcotic'] ?? false) ?: null,
        ], fn ($value) => $value !== null);
    }

    /**
     * Id of the category / brand with this name, created if missing. Remembered per import, but only
     * once its row is saved (a skipped row's savepoint takes a new one back with it).
     *
     * @param  class-string<Category|Brand>  $model
     * @param  array<string, string>  $known
     */
    private function named(string $model, string $name, string $accountId, array &$known): string
    {
        $key = mb_strtolower($name);
        if (isset($known[$key]) && $model::query()->whereKey($known[$key])->exists()) {
            return $known[$key];
        }

        $id = $model::query()->whereRaw('lower(name) = ?', [$key])->value('id')
            ?? $model::query()->create(['account_id' => $accountId, 'name' => $name])->id;

        return $known[$key] = (string) $id;
    }

    /**
     * Id of the product group with this name, made if missing (sizes called "Size"). Remembered per
     * import like categories.
     *
     * @param  array<string, string>  $known
     * @param  array<string, mixed>  $drug  medicine details for a new group (an existing group keeps its own)
     */
    private function namedGroup(string $name, string $accountId, ?string $categoryId, ?string $brandId, array &$known, array $drug = []): string
    {
        $key = mb_strtolower($name);
        if (isset($known[$key]) && ProductGroup::query()->whereKey($known[$key])->exists()) {
            return $known[$key];
        }

        $id = ProductGroup::query()->whereRaw('lower(name) = ?', [$key])->value('id')
            ?? ProductGroup::query()->create([
                'account_id' => $accountId,
                'name' => $name,
                'category_id' => $categoryId,
                'brand_id' => $brandId,
                'option1_name' => 'Size',
                ...$drug,
            ])->id;

        return $known[$key] = (string) $id;
    }

    /** CSV template with the expected headers and a few example rows. */
    public function template(bool $medicines = false): string
    {
        $lines = [
            ['code', 'type', 'name', 'name_ta', 'category', 'brand', 'unit', 'purchase_price', 'selling_price', 'mrp', 'gst_rate', 'hsn', 'barcode', 'min_stock', 'track_stock', 'highlighted', 'active', 'group', 'size'],
            ['', 'goods', 'TOOR DAL', 'துவரம் பருப்பு', 'Pulses', '', 'KG', '140', '160', '', '0', '07136000', '', '5', 'yes', 'no', 'yes', '', ''],
            ['P-0101', 'goods', 'GINGELLY OIL 1L', 'நல்லெண்ணெய் 1 லி', 'Oils', 'Idhayam', 'PCS', '310', '340', '360', '5', '15155091', '8901234567897', '6', 'yes', 'yes', 'yes', '', ''],
            ['', 'goods', '', '', 'Masala', 'Sakthi', 'PCS', '18', '22', '24', '5', '09042211', '', '10', 'yes', 'no', 'yes', 'SAKTHI CHILLI POWDER', '50 g'],
            ['', 'goods', '', '', 'Masala', 'Sakthi', 'PCS', '34', '42', '45', '5', '09042211', '', '10', 'yes', 'no', 'yes', 'SAKTHI CHILLI POWDER', '100 g'],
            ['', 'service', 'DOOR DELIVERY', 'வீட்டு டெலிவரி', 'Services', '', 'PCS', '0', '30', '', '18', '996813', '', '', 'no', 'no', 'yes', '', ''],
        ];

        if ($medicines) {
            // Medicine businesses get the four medicine columns and an example (Phase 12G).
            $lines[0] = [...$lines[0], 'schedule', 'manufacturer', 'composition', 'narcotic'];
            foreach (array_keys($lines) as $i) {
                if ($i > 0) {
                    $lines[$i] = [...$lines[$i], '', '', '', ''];
                }
            }
            $lines[] = ['', 'goods', 'AMOXYCILLIN 500 CAP', '', 'Medicines', '', 'PCS', '62', '78', '82.50', '5', '30041030', '', '5', 'yes', 'no', 'yes', '', '', 'H', 'Cipla Ltd', 'Amoxycillin 500 mg', 'no'];
        }

        $out = fopen('php://temp', 'r+');
        if ($out === false) {
            return '';
        }
        fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows Tamil correctly
        foreach ($lines as $line) {
            fputcsv($out, $line, escape: '');
        }
        rewind($out);

        return (string) stream_get_contents($out);
    }

    /**
     * @param  array<string, string>  $values
     * @param  Collection<int, Unit>  $units
     * @param  array<string, string>  $existingByCode
     * @param  array<string, string>  $existingByBarcode
     * @param  array<string, int>  $seenCodes
     * @param  array<string, int>  $seenBarcodes
     * @return array<string, mixed>
     */
    private function checkRow(int $line, array $values, $units, array $existingByCode, array $existingByBarcode, array &$seenCodes, array &$seenBarcodes): array
    {
        $errors = [];
        $get = fn (string $field) => $values[$field] ?? '';

        $code = strtoupper($get('code'));
        $barcode = $get('barcode');
        $name = $get('name');

        $group = $get('group');
        $size = $get('size');
        if ($group === '' && $name === '') {
            $errors[] = __('Name is missing.');
        } elseif (mb_strlen($name) > 120) {
            $errors[] = __('Name is longer than 120 characters.');
        }
        if ($group !== '') {
            if (mb_strlen($group) > 80) {
                $errors[] = __('Group is longer than 80 characters.');
            }
            if ($size === '') {
                $errors[] = __('Size is missing (the row has a group).');
            } elseif (mb_strlen($size) > 18) {
                $errors[] = __('Size is longer than 18 characters.');
            }
        } elseif ($size !== '') {
            $errors[] = __('Size needs a group: the name of the product the sizes belong to.');
        }

        // Text that a spreadsheet would run as a formula (=, +, -, @ first) is refused rather than stored.
        foreach (['code', 'name', 'name_ta', 'category', 'brand', 'barcode', 'hsn', 'group', 'size', 'manufacturer', 'composition'] as $field) {
            if (preg_match('/^[=+\-@\t\r]/', $get($field))) {
                $errors[] = __(':field starts with :char, which spreadsheets treat as a formula. Remove it.', [
                    'field' => Str::headline($field), 'char' => mb_substr($get($field), 0, 1),
                ]);
            }
        }

        $unitText = mb_strtolower($get('unit'));
        $unit = $units->first(fn (Unit $u) => mb_strtolower($u->code) === $unitText || mb_strtolower($u->short_name) === $unitText || mb_strtolower($u->name) === $unitText);
        if (! $unit) {
            $errors[] = $unitText === ''
                ? __('Unit is missing.')
                : __('Unit ":unit" is not switched on. Add it under Units first.', ['unit' => $get('unit')]);
        }

        $number = function (string $field, bool $required = false) use ($get, &$errors): ?string {
            $raw = str_replace([',', '₹', ' '], '', $get($field));
            if ($raw === '') {
                if ($required) {
                    $errors[] = __(':field is missing.', ['field' => Str::headline($field)]);
                }

                return null;
            }
            if (! is_numeric($raw) || (float) $raw < 0) {
                $errors[] = __(':field ":value" is not a valid amount.', ['field' => Str::headline($field), 'value' => $get($field)]);

                return null;
            }

            return number_format((float) $raw, 2, '.', '');
        };

        $purchase = $number('purchase_price') ?? '0.00';
        $selling = $number('selling_price', true);
        $mrp = $number('mrp');
        $minStock = $get('min_stock') === '' ? '0' : (is_numeric($get('min_stock')) ? $get('min_stock') : null);
        if ($minStock === null) {
            $errors[] = __('Min stock ":value" is not a number.', ['value' => $get('min_stock')]);
        }

        $gstRaw = trim(str_replace('%', '', $get('gst_rate')));
        $gst = $gstRaw === '' ? '0' : (is_numeric($gstRaw) ? rtrim(rtrim(number_format((float) $gstRaw, 2, '.', ''), '0'), '.') : $gstRaw);
        if (! in_array($gst, Product::GST_RATES, true)) {
            $errors[] = __('GST rate ":value" must be one of :rates.', ['value' => $get('gst_rate'), 'rates' => implode(', ', Product::GST_RATES)]);
        }

        if ($selling !== null && $mrp !== null && (float) $mrp < (float) $selling) {
            $errors[] = __('MRP is lower than the selling price.');
        }
        if ($get('hsn') !== '' && ! preg_match('/^[0-9]{4,8}$/', $get('hsn'))) {
            $errors[] = __('HSN ":value" should be 4 to 8 digits.', ['value' => $get('hsn')]);
        }

        // Goods or service: said in the file, else a 99… code means a service, else the kind of business decides.
        $typeText = mb_strtolower(trim($get('item_type')));
        $isSac = str_starts_with($get('hsn'), '99');
        $type = match (true) {
            in_array($typeText, ['service', 'services', 's', 'sac', 'சேவை'], true) => Product::SERVICE,
            in_array($typeText, ['goods', 'good', 'g', 'product', 'item', 'hsn', 'பொருள்'], true) => Product::GOODS,
            $typeText === '' => $get('hsn') !== '' ? ($isSac ? Product::SERVICE : Product::GOODS) : $this->defaultType,
            default => null,
        };
        if ($type === null) {
            $errors[] = __('Type ":value" should be goods or service.', ['value' => $get('item_type')]);
        } elseif ($type === Product::SERVICE && $get('hsn') !== '' && ! $isSac) {
            $errors[] = __('A service code (SAC) starts with 99, like 998729 for repairs.');
        } elseif ($type === Product::GOODS && $isSac) {
            $errors[] = __('Codes starting with 99 are for services. Mark this item as a service, or use its HSN code.');
        }
        $isService = $type === Product::SERVICE;

        // Medicine details: "H", "h1" or "Schedule H" all read as the schedule.
        $scheduleText = strtoupper(trim((string) preg_replace('/^schedule\s*/i', '', $get('schedule'))));
        $schedule = in_array($scheduleText, ['', 'NONE', 'NO', '-'], true) ? null : $scheduleText;
        if ($schedule !== null && ! in_array($schedule, DrugDetails::SCHEDULES, true)) {
            $errors[] = __('Schedule ":value" should be H, H1, X or C (or empty).', ['value' => $get('schedule')]);
        } elseif ($isService && ($schedule !== null || self::yes($get('narcotic'), false))) {
            $errors[] = __('A service can\'t be a scheduled medicine.');
        }
        if (mb_strlen($get('manufacturer')) > 120) {
            $errors[] = __('Manufacturer is longer than 120 characters.');
        }
        if (mb_strlen($get('composition')) > 200) {
            $errors[] = __('Composition is longer than 200 characters.');
        }

        if ($code !== '') {
            if (isset($seenCodes[$code])) {
                $errors[] = __('Code :code also appears on line :line.', ['code' => $code, 'line' => $seenCodes[$code]]);
            }
            $seenCodes[$code] = $line;
        }
        if ($barcode !== '') {
            if (isset($seenBarcodes[$barcode])) {
                $errors[] = __('Barcode also appears on line :line.', ['line' => $seenBarcodes[$barcode]]);
            }
            $seenBarcodes[$barcode] = $line;
        }

        $productId = ($code !== '' ? ($existingByCode[$code] ?? null) : null)
            ?? ($barcode !== '' ? ($existingByBarcode[$barcode] ?? null) : null);

        if ($productId && $barcode !== '' && isset($existingByBarcode[$barcode]) && $existingByBarcode[$barcode] !== $productId) {
            $errors[] = __('Barcode is already used by another product.');
        }
        if ($group !== '' && $size !== '') {
            $sizeKey = mb_strtolower($group.'|'.$size);
            if (isset($this->seenSizes[$sizeKey])) {
                $errors[] = __(':size of :group also appears on line :line.', ['size' => $size, 'group' => $group, 'line' => $this->seenSizes[$sizeKey]]);
            }
            $this->seenSizes[$sizeKey] = $line;
            if (isset($this->sizes[$sizeKey]) && $this->sizes[$sizeKey] !== $productId) {
                $errors[] = __(':group already has a :size size.', ['group' => $group, 'size' => $size]);
            }
            if ($isService) {
                $errors[] = __('Services can\'t be sizes. Only goods can.');
            }
        }
        if ($productId && isset($this->groupOf[$productId]) && $this->groupOf[$productId] !== mb_strtolower($group)) {
            $errors[] = $group === ''
                ? __('This product is a size of a group: fill in its group and size, or take it out of the group first.')
                : __('This product is a size of another group. Take it out of that group first.');
        }
        if ($productId && $isService && isset($this->stocked[$productId])) {
            $errors[] = __('This item still has stock. Bring its stock to zero (stock count or wastage) before making it a service.');
        }

        return [
            'line' => $line,
            'action' => $errors ? 'error' : ($productId ? 'update' : 'create'),
            'productId' => $productId,
            'errors' => $errors,
            'data' => [
                'code' => $code,
                'name' => $name,
                'name_ta' => $get('name_ta'),
                'category' => $get('category'),
                'brand' => $get('brand'),
                'unit' => $unit->short_name ?? $get('unit'),
                'unit_id' => $unit?->id,
                'purchase_price' => $purchase,
                'selling_price' => $selling,
                'item_type' => $type ?? Product::GOODS,
                'mrp' => $isService ? null : $mrp,
                'gst_rate' => $gst,
                'hsn' => $get('hsn'),
                'barcode' => $isService ? '' : $barcode,
                'min_stock' => $isService ? '0' : ($minStock ?? '0'),
                'track_stock' => ! $isService && self::yes($get('track_stock'), true),
                'highlighted' => self::yes($get('highlighted'), false),
                'active' => self::yes($get('active'), true),
                'drug_schedule' => $schedule,
                'manufacturer' => $get('manufacturer'),
                'composition' => $get('composition'),
                'narcotic' => self::yes($get('narcotic'), false),
                'group' => $group,
                'size' => $group !== '' ? $size : '',
            ],
        ];
    }

    private static function yes(string $value, bool $default): bool
    {
        $value = mb_strtolower(trim($value));

        return $value === '' ? $default : in_array($value, ['1', 'yes', 'y', 'true', 'active', 'ஆம்'], true);
    }

    /**
     * @param  list<string>  $headers
     * @return array<string, string> header => field
     */
    private function mapHeaders(array $headers): array
    {
        $map = [];
        foreach ($headers as $header) {
            $normal = str_replace([' ', '_', '-', '.'], '', mb_strtolower($header));
            foreach (self::COLUMNS as $field => $aliases) {
                if (in_array($normal, $aliases, true) && ! in_array($field, $map, true)) {
                    $map[$header] = $field;
                    break;
                }
            }
        }

        return $map;
    }

    /** @return array{0: list<string>, 1: list<array<string, string>>} */
    private function read(UploadedFile $file): array
    {
        // Decide by what the file is, not its name: an .xlsx is a zip (starts with "PK").
        $path = $file->getRealPath();
        $start = $path !== false ? (string) file_get_contents($path, length: 4) : '';
        $reader = str_starts_with($start, "PK\x03\x04") ? new XlsxReader : new CsvReader;

        $headers = [];
        $records = [];

        try {
            $reader->open((string) $path);
        } catch (OpenSpoutException $e) {
            throw new UnreadableImportFile($e->getMessage(), previous: $e);
        }

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $cells = array_map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : (is_scalar($v) ? (string) $v : ''), $row->toArray());

                    if ($headers === []) {
                        $headers = array_values(array_map(fn ($h) => trim(preg_replace('/^\xEF\xBB\xBF/', '', $h) ?? ''), $cells));

                        continue;
                    }

                    if (count($records) >= self::MAX_ROWS) {
                        break 2;
                    }

                    /** @var array<string, string> $record */
                    $record = array_combine($headers, array_pad(array_slice($cells, 0, count($headers)), count($headers), ''));
                    $records[] = $record;
                }
                break; // first sheet only
            }
        } catch (OpenSpoutException|\ValueError $e) {
            throw new UnreadableImportFile($e->getMessage(), previous: $e);
        } finally {
            $reader->close();
        }

        return [$headers, $records];
    }
}
