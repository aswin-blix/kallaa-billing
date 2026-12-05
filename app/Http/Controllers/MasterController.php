<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Category;
use App\Models\Customer;
use App\Models\SystemUnit;
use App\Models\Unit;
use App\Support\Business\BusinessType;
use App\Support\Catalogue\AccountDefaults;
use App\Support\Masters\MasterResources;
use App\Support\Numbering\AccountCodes;
use App\Support\Sales\CustomerDues;
use App\Support\Stock\StockLedger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * One controller for the simple master lists (categories, brands, units,
 * customers, suppliers, payment methods, expense categories).
 * Records belong to the account and are shared by its stores.
 */
class MasterController extends Controller
{
    /** Searchable columns, as fixed SQL (never built from input). */
    private const SEARCH_SQL = [
        'name' => "lower(coalesce(name, '')) like ?",
        'name_ta' => "lower(coalesce(name_ta, '')) like ?",
        'code' => "lower(coalesce(code, '')) like ?",
        'short_name' => "lower(coalesce(short_name, '')) like ?",
        'phone' => "coalesce(phone, '') like ?",
        'city' => "lower(coalesce(city, '')) like ?",
        'gstin' => "lower(coalesce(gstin, '')) like ?",
    ];

    public function __construct(
        private readonly MasterResources $resources,
        private readonly TenantContext $context,
        private readonly CustomerDues $dues,
    ) {}

    public function index(Request $request, string $resource): Response
    {
        $definition = $this->resources->get($resource);
        $search = trim((string) $request->query('search', ''));
        $status = $request->query('status', 'active');

        /** @var Builder<Model> $query */
        $query = $definition['model']::query();

        if ($search !== '') {
            $like = '%'.mb_strtolower(str_replace(['%', '_'], ['\%', '\_'], $search)).'%';
            $query->where(function (Builder $q) use ($definition, $like) {
                foreach ($definition['searchable'] as $column) {
                    $q->orWhereRaw(self::SEARCH_SQL[$column], [$like]);
                }
            });
        }

        if ($status === 'active') {
            $query->where('is_active', true);
        } elseif ($status === 'inactive') {
            $query->where('is_active', false);
        }

        foreach ($definition['order'] as $column) {
            $query->orderBy($column);
        }

        if ($resource === 'categories') {
            $query->with('parent:id,name');
        }
        if ($resource === 'customers') {
            $query->with('priceList:id,name');
        }

        $page = $query->paginate(50)->withQueryString()->through(fn (Model $row) => $this->present($resource, $row));

        return Inertia::render('masters/Index', [
            'resource' => $resource,
            'definition' => [
                ...collect($definition)->except(['model', 'searchable', 'order'])->all(),
                'fields' => $this->fieldsShown($definition['fields']),
            ],
            'rows' => $page,
            'filters' => ['search' => $search, 'status' => $status],
            'nextCode' => $definition['codeKind'] ? app(AccountCodes::class)->peek($definition['codeKind'], $this->context->requireAccountId()) : null,
            'systemUnits' => $resource === 'units' ? $this->availableSystemUnits() : [],
        ]);
    }

    public function store(Request $request, string $resource): RedirectResponse
    {
        $definition = $this->resources->get($resource);
        $data = $this->prepare($resource, $request->validate($this->resources->rules($resource)));

        DB::transaction(function () use ($definition, $data): void {
            $record = $definition['model']::query()->create($data);
            if ($record instanceof Customer) {
                $this->dues->openingBalanceChanged($record, null);
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':thing added.', ['thing' => __($definition['singular'])])]);

        return back();
    }

    public function update(Request $request, string $resource, string $id): RedirectResponse
    {
        $definition = $this->resources->get($resource);
        $record = $definition['model']::query()->findOrFail($id);
        $data = $this->prepare($resource, $request->validate($this->resources->rules($resource, $record)), $record);

        if ($resource === 'categories' && ($data['parent_id'] ?? null) && $this->wouldLoop($record->getKey(), $data['parent_id'])) {
            return back()->withErrors(['parent_id' => __('A category cannot sit inside one of its own sub-categories.')]);
        }

        DB::transaction(function () use ($record, $data): void {
            $before = $record instanceof Customer ? StockLedger::dec((string) $record->opening_balance, 2) : null;
            $record->update($data);
            if ($record instanceof Customer) {
                $this->dues->openingBalanceChanged($record, $before);
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Saved.')]);

        return back();
    }

    /** Only unused records can be deleted; anything in use should be switched off instead. */
    public function destroy(string $resource, string $id): RedirectResponse
    {
        $definition = $this->resources->get($resource);
        $record = $definition['model']::query()->findOrFail($id);

        try {
            $record->getConnection()->transaction(fn () => $record->delete());
        } catch (QueryException) {
            return back()->withErrors(['delete' => __('This is in use, so it can\'t be deleted. Untick "Active" to hide it instead.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Deleted.')]);

        return back();
    }

    public function enableSystemUnit(SystemUnit $systemUnit, AccountDefaults $defaults): RedirectResponse
    {
        $accountId = $this->context->requireAccountId();

        if (Unit::query()->where('code', $systemUnit->code)->whereNull('system_unit_id')->exists()) {
            return back()->withErrors(['system_unit' => __('You already have your own unit with code :code.', ['code' => $systemUnit->code])]);
        }

        $defaults->enableSystemUnit($accountId, $systemUnit);
        Inertia::flash('toast', ['type' => 'success', 'message' => __(':unit is now available for products.', ['unit' => $systemUnit->name])]);

        return back();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function prepare(string $resource, array $data, ?Model $existing = null): array
    {
        $data['is_active'] = (bool) ($data['is_active'] ?? false);

        if (array_key_exists('drug_licence_no', $data)) {
            $data['drug_licence_no'] = trim((string) $data['drug_licence_no']) ?: null;
        }

        foreach (['code', 'gstin'] as $upper) {
            if (array_key_exists($upper, $data) && is_string($data[$upper])) {
                $data[$upper] = strtoupper(trim($data[$upper])) ?: null;
            }
        }

        if (in_array($resource, ['customers', 'suppliers'], true)) {
            $data['state_code'] = isset($data['gstin']) ? substr((string) $data['gstin'], 0, 2) : ($existing?->getAttribute('state_code'));
            $data['opening_balance'] ??= 0;
            if ($resource === 'customers') {
                $data['credit_limit'] ??= 0;
            }
        }

        if (array_key_exists('code', $data) && $data['code'] === null) {
            if ($existing) {
                unset($data['code']); // keep the current code
            } else {
                $data['code'] = ''; // HasAccountCode fills it
            }
        }

        if (array_key_exists('sort', $data)) {
            $data['sort'] ??= 0;
        }

        return $data;
    }

    /**
     * Fields meant for one kind of business (a drug licence number) are left out for the others.
     * Only the form changes: a value sent anyway is still saved.
     *
     * @param  array<int, array<string, mixed>>  $fields
     * @return array<int, array<string, mixed>>
     */
    private function fieldsShown(array $fields): array
    {
        $account = Account::query()->find($this->context->requireAccountId());

        return array_values(array_filter(
            $fields,
            fn (array $field) => ! isset($field['feature']) || BusinessType::has($account, (string) $field['feature']),
        ));
    }

    /** Would putting $id inside $parentId create a loop? */
    private function wouldLoop(string $id, string $parentId): bool
    {
        $seen = [];
        $current = $parentId;

        while ($current && ! in_array($current, $seen, true)) {
            if ($current === $id) {
                return true;
            }
            $seen[] = $current;
            $current = Category::query()->whereKey($current)->value('parent_id');
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function present(string $resource, Model $row): array
    {
        $data = $row->toArray();

        if ($resource === 'categories') {
            $data['parent_name'] = $row->getRelation('parent')?->getAttribute('name');
            unset($data['parent']);
        }

        if ($resource === 'customers') {
            $data['price_list_name'] = $row->getRelation('priceList')?->getAttribute('name');
            unset($data['price_list']);
        }

        if ($resource === 'units') {
            $data['scope'] = $row->getAttribute('system_unit_id') ? __('Ready-made') : __('Your own');
        }

        return $data;
    }

    /** @return array<int, array<string, mixed>> */
    private function availableSystemUnits(): array
    {
        $enabled = Unit::query()->whereNotNull('system_unit_id')->pluck('system_unit_id')->all();

        return SystemUnit::query()
            ->whereNotIn('id', $enabled)
            ->orderBy('sort')
            ->get(['id', 'name', 'name_ta', 'short_name', 'code'])
            ->map(fn (SystemUnit $u) => $u->only(['id', 'name', 'name_ta', 'short_name', 'code']))
            ->values()
            ->all();
    }
}
