# Architecture and conventions

> Update this file when you add a new subsystem, change a convention, or find a gotcha the next agent should know.

![Kallaa Billing system architecture: people, browser, Laravel app, PostgreSQL](diagrams/kallaa-architecture.svg)

Every runtime part and who calls whom, traced from the code at commit `ddde8dd`. The green path is one bill: cashier → web app → request gate → billing → stock ledger and numbering → PostgreSQL. The app connects as `kallaa_app`, which doesn't own the tables, so row-level security decides what every query can see. Not drawn: hosting (nothing is deployed), sessions / cache / jobs tables (same PostgreSQL by default), Redis (installed, no code calls it), mail, tests and CI. Source and rebuild steps: [System diagram](#system-diagram).

## System diagram

- Source: `docs/diagrams/kallaa-architecture.json` ([Archify](https://github.com/tt-a1i/archify) architecture JSON). Picture: `docs/diagrams/kallaa-architecture.svg` (follows the reader's light / dark theme). Both are in git; the interactive HTML and Archify's build receipts in the same folder are ignored.
- Every box lists the files and line ranges it was drawn from (`sources`), checked against the commit in `meta.repository.revision`. Never draw something the code doesn't show.
- **Update it in the same commit** as any change to a service, store, boundary or call path. The pin can only name a commit that already exists, so when cited lines have moved: commit the code and the redrawn diagram together, then set `revision` to that new commit, fix the line ranges, rebuild and commit again.
- Archify needs the repo to have an `origin`. This repo has no remote yet, so the JSON names a placeholder (`git@example.invalid:kallaa/kallaa-billing.git`) and the build checks sources against a throwaway clone that is given that origin. When a real remote exists, put its URL in `meta.repository.url` and use `--repo-root .` instead of the clone.
- The interactive page also has four cards (core idea, the bill journey, who may write what, what is not drawn); they are in the JSON under `cards`, not in the SVG.

Rebuild (from the repo root; needs Node, Chrome and the Archify skill, here in `~/.claude/skills/archify`):

```bash
ARCHIFY=~/.claude/skills/archify/bin
SNAP="$(mktemp -d)/kallaa-billing"
git clone -q . "$SNAP" && git -C "$SNAP" remote set-url origin git@example.invalid:kallaa/kallaa-billing.git

# Validates the JSON, checks every cited line range at the pinned commit, builds the HTML, runs the browser checks.
node $ARCHIFY/archify.mjs finalize architecture docs/diagrams/kallaa-architecture.json \
  docs/diagrams/kallaa-architecture.html --repo-root "$SNAP" --quality showcase --json

# Look at the result before committing (screenshots land in the ignored folder), then export the picture.
node $ARCHIFY/archify.mjs visual-check docs/diagrams/kallaa-architecture.html --summary --require-provenance --out-dir docs/diagrams/visual-check
node $ARCHIFY/export-svg.mjs docs/diagrams/kallaa-architecture.html docs/diagrams/kallaa-architecture.svg auto
open docs/diagrams/kallaa-architecture.html
```

If `finalize` has already run once on the same HTML, add `--out-dir docs/diagrams/review-2` (then `review-3`, …) so the new browser receipts don't clash with the old ones. Boxes are placed by hand (`pos` / `size`): keep each service level with its arrow into the request gate and PostgreSQL so the lines stay straight.

## Tenancy model

```
Account (a business)  ──<  Store (a shop, login_code e.g. SKS1, invoice_prefix e.g. SK1)
   │                           ├──< Device (counter browser; status pending/approved/revoked; counter_code A..Z,1..9)
   │                           ├──< DocumentSequence (doc_type + series + fiscal_year → last number)
   │                           └──< store_products (per-store price, min stock, active)
   ├──< User (role owner/manager/cashier; store_user pivot = which stores they may use)
   ├──< Licence (per store: expiry, device limit)
   └──< Masters (products, categories, brands, units, customers, suppliers, payment methods, expense categories)
```

- **Account tables** have `account_id`. **Store tables** have `account_id` and `store_id`.
- Primary keys are UUIDv7 (`HasUuids`). Child tables use composite FKs `(account_id, x_id) → x(account_id, id)` so a row can never point into another account.

### Row-level security (the core safety net)

- Two Postgres roles: `kallaa_owner` owns the schema and runs migrations (`--database=pgsql_owner`); the app runs as `kallaa_app`, which is not the owner and has NOBYPASSRLS.
- Every tenant table gets `ENABLE` + `FORCE ROW LEVEL SECURITY` and one policy `tenant_isolation`, created by `App\Support\Tenancy\Rls::forAccountTable()` / `forStoreTable()` in the migration. Transfer tables use `forTwoStoreTable()` (visible to sender `store_id` and receiver `to_store_id`) with an extra restrictive policy `sender_inserts` so only the sender can insert.
- Policies read `app_bypass()`, `app_account_id()`, `app_store_ids()` (migration `000100`). Unset values mean **no rows** (fail closed).
- `App\Support\Tenancy\TenantContext` sets those values with `set_config(..., false)` on the connection:
    - `SetTenantContext` middleware sets it from the logged-in user (account, allowed stores, current store from the session) and clears it after the request.
    - Re-applied on reconnect (`ConnectionEstablished`) and cleared around queue jobs (`AppServiceProvider`).
    - `runAsSystem(fn)` sets `app.bypass = on` for login lookups, seeding, uniqueness checks across accounts. Use it sparingly and never around user-controlled queries.
    - `runAs(account, stores, current, fn)` for jobs/commands acting for one tenant.
- Models also have global scopes (`BelongsToAccount`, `BelongsToStore`) that filter and auto-fill `account_id` / `store_id`. RLS is the backstop if a scope is skipped.

## Auth and roles

- Owners: Fortify `POST /login` with email or mobile (last 10 digits) — `FortifyServiceProvider::authenticateUsing`.
- Managers: `POST /login/staff` with store code + username + password — `StoreLoginController::staff`, `App\Support\Auth\StoreLogin`.
- Cashiers: `POST /login/passcode` with a 4-character passcode, only from a browser whose `kallaa_device` cookie belongs to an approved device of that store (`EnsureDeviceKey`, `CounterDevices`). 5 wrong tries on a counter, or 20 across a store, lock it for 5 minutes.
- A passcode session (`SetTenantContext::SESSION_COUNTER`) is limited for that request: `User::limitToCounter()` keeps only cashier abilities and only the counter's store, whatever the role. It ends when the request's device cookie isn't the counter's, or when the counter was removed and approved again (`SESSION_COUNTER_APPROVED_AT`).
- Staff login always runs one hash check (a fixed dummy hash when the store or username doesn't exist).
- User lookups go through the `tenant-eloquent` provider (`TenantAwareUserProvider`) because RLS hides users before login.
- Permissions: `config/permissions.php` maps roles → abilities (`billing.use`, `staff.manage`, `staff.manage-managers`, `counters.manage`, `masters.manage`, `stock.manage`, `reports.view`, `settings.store`). Each ability becomes a Gate; routes use `can:<ability>`; the frontend gets `auth.permissions`.
- An admin-set password (`users.password_reset_by_admin_at`) sends the user to `own-password.edit` until they choose their own (`EnsureOwnPassword`, web group after `SetTenantContext`). There is no self-service account deletion.
- `POST /counter-requests` is limited per IP and per store code (`counter-requests` limiter) and always answers with the same message; pending requests expire after 24 hours.
- Licences: `licence.active` middleware sends expired stores to `/licence-inactive`. Put all store work (billing, stock, purchases) inside that route group.

## Numbering

- Business dates are IST: `App\Support\BusinessTime::ZONE` (PHP, plus `SQL_LOCAL_DATE`) and `BUSINESS_TIME_ZONE` in `resources/js/lib/format.ts`. `FiscalYear::code()` and the browser's `fiscalYearCode()` convert to IST first. Documents are numbered in the FY of their own date (sold_at, purchase_date, received_on, spent_on…).
- Documents: `App\Support\Numbering\DocumentNumber` — atomic upsert on `document_sequences`, per store + doc type + series (counter code) + FY. Format `{prefix}{series}/{FY}/{n}` e.g. `SK1A/2627/0123` (≤16 chars for invoices; documents with a mark letter may use 17). `FiscalYear` handles April–March.
- Master codes: `AccountCodes` — `P-0001`, `CAT-001`, `BR-001`, `C-0001`, `S-0001`, skips codes already taken; `peek()` shows the next code in forms. `HasAccountCode` trait fills them.

## Stock and purchases

- All stock changes go through `App\Support\Stock\StockLedger::move()` inside a transaction; it locks the `product_stocks` row, updates qty + weighted average cost and appends a `stock_movements` row. Never write those tables directly; corrections are new movements.
- Every service that moves stock calls `StockLedger::lock($productIds)` first: it creates missing rows and locks them all `FOR UPDATE` in id order, so two documents can't deadlock. Lock order is customer → document (sale / receipt / purchase) → stock.
- Purchase totals: `PurchaseCalculator` (server, authoritative) and `resources/js/lib/purchase.ts` (preview) must stay in sync.
- Money maths: server uses bcmath (scale 8, truncating `mul`/`div`, `bcround` half away from zero); the browser mirrors it with BigInt in `resources/js/lib/decimal.ts`. A price is kept with what it is for (decision #108): `products.prices_per_pack` makes the selling price, MRP, purchase price, store price, list rates and batch MRPs per pack, `products.price_per` (generated) says how many stock units that is, and every bill, document, purchase and return line stores its `rate_per`. A line's gross is `App\Support\Money\LineAmount` / `lineAmount()`: qty × rate ÷ rate_per, half away from zero for a rate per unit, rounded down for a rate per pack (DPCO 2013 para 29). Costs stay per stock unit (`Product::perStockUnit`). Quantities are always kept in stock units: a purchase, bill or office-document line typed in packs is multiplied out by `App\Support\Stock\PackQty` (JS mirror `resources/js/lib/packs.ts`) and keeps `unit_factor`; prints, show pages and returns read it back as "2 strip + 6 pcs" through `App\Models\Concerns\ShowsPackQty` (typed unit, labels, returns in the line's own pack size); the switch is `QtyUnitSwitch.vue`; decisions #111–113. Once a product has stock, `products_pack_locked` refuses changes to its unit, pack size and price basis. Spreading a discount or charge over lines is `App\Support\Money\Spread` / `spread()` (shares rounded, leftover paise to the biggest lines, never past zero). `tests/fixtures/calculator-parity.json` is checked by both PHPUnit and Vitest; regenerate with `UPDATE_PARITY_FIXTURE=1 php artisan test --filter=CalculatorParity` when the rules change on purpose.
- Supplier payments on a closed day are refused (`ClosedDays`).
- Store-scoped documents must bind to the **current** store (see `Purchase::resolveRouteBinding`; also Sale, Receipt, DayClosing, Device and the stock documents), since numbers and stock are written for the current store.

## Billing (Phase 5)

- Bills are made only on an **approved counter** of the current store: `BillingController::counterFor()` reads the browser's device cookie (`CounterDevices::forRequest`). The counter code is the bill series (`SK1A/…`). Managers on a registered browser can bill too.
- `App\Support\Sales\SaleService::create()` — the bill id (UUIDv7) is made in the browser; a repeated submit with the same id returns the existing bill (also on a unique-key race). Stock out through `StockLedger` at average cost (`sale` movements), cost stored on lines for profit.
- `SaleCalculator` (server, authoritative) and `resources/js/lib/sale.ts` (preview) must stay in sync. Bill discount is spread over lines by net value (`Spread`); IGST applies only when the customer has a GSTIN from another state (`SaleService::isInterstate`); stores without GSTIN issue a **bill of supply** (no tax).
- Prices: `SaleService::sellable($storeId)` joins `store_products` (store price/MRP/active) and `product_stocks`. Without `billing.change-price` the rate must equal the store price and discounts must be 0 (rejected, not silently changed).
- Payments: change can only come out of cash; cash rows are stored net of change. Unpaid balance needs a customer, respects `credit_limit` (0 = no limit) and adds to `customers.due_amount` (account-wide).
- Cancel (`billing.cancel`): `sale_cancel` movements at the original cost, customer due reduced by the bill's balance, `refunded_amount` = what had been paid.
- Receive (`ReceiptService`): pays the current store's open credit bills oldest first (by `sold_at`, then number) as `sale_payments` with `receipt_id`, then the customer's `opening_due` (`receipts.opening_paid`); closed days are refused. `cancel()` (`billing.cancel`) reverses a receipt and its payments; cancelled receipts are left out of day cash and the collections report. `App\Support\Sales\CustomerDues` keeps `customers.due_amount` = bills + opening due; receipt numbers use series `0` plus the mark `R` (`SK10/2627/R0001`). Any new back-office document type should get its own mark letter.
- Weighing-scale EAN-13 labels: `ScaleBarcode` (store settings prefix / item digits / weight-or-price, check digit verified); products match on the generated column `products.scale_key` (code without leading zeros, unique per account).
- Receipt: Blade view `resources/views/receipts/bill.blade.php` (thermal 58/80 mm or A4). Public WhatsApp link `/b/{sale}` is a signed URL with no login; it looks the bill up as system, then renders inside that store's tenant context.
- Held bills and the bill in progress live in the browser's `localStorage` per store (`kallaa.billing.*`); nothing is saved on the server until Pay.

## Cash & stock operations (Phase 6)

- Services: `App\Support\Stock\StockAdjustmentService` (counts + wastage), `ProcessingService`, `StockTransferService`; `App\Support\Cash\DayCash` (expected cash for a day) and `ClosedDays` (guard for closed dates). All stock changes still go through `StockLedger`.
- Movement types: `adjustment` (count), `wastage`, `processing_out` / `processing_in`, `transfer_out` / `transfer_in` (a cancelled transfer comes back as `transfer_in` with a note). Movements carry `source_type` (`stock_adjustment`, `processing`, `stock_transfer`) and link from the movements page.
- Transfers: `StockTransfer` uses `BelongsToTwoStores`; receive runs in the receiving store's context and cancel in the sender's, each with a `FOR UPDATE` lock on the transfer row so it happens once.
- Day closing dates are Asia/Kolkata: `sales.sold_at` / `cancelled_at` are converted with `AT TIME ZONE 'Asia/Kolkata'`; payments use their `paid_on` / `received_on` / `spent_on` dates. "Changed since closing" = live expected cash ≠ stored expected cash.
- Opening cash = previous closing's float + net cash of any days in between nobody closed (`summary.carried` says which), so a skipped day's cash isn't lost.
- Reorder (`ReorderController`): min stock = `coalesce(store_products.min_stock, products.min_stock)`; last purchase via `DISTINCT ON (product_id)` over posted purchases; drafts made with `PurchaseService::saveDraft`.

## Dashboard and reports (Phase 7)

- Each report is a class in `app/Support/Reports/Reports/` extending `Report`: `key()`, `title()`, `group()`, `filters()` (dates / category / by_store), `columns()` (`Column::money()` etc.) and `rows()` (a query builder, numbers rounded in SQL and kept as strings). `ReportRegistry::REPORTS` lists them in page order; the totals row adds up every column marked as a total.
- `ReportFilters::fromRequest()` reads from / to (max 400 days), store (`current`, `all` or an id — only stores in the login), `by_store` and category. Reports filter with `inStores()`; summaries call `splitByStore()` to group per store.
- One controller (`ReportController`) serves the screen (`reports/Show.vue`, generic table), Excel (`ExcelExport`, openspout) and the print page (`resources/views/reports/print.blade.php`). Adding a report = one class + one line in the registry + Tamil strings.
- Raw SQL fragments are `literal-string` (phpstan checks it), so no user input can reach them; values always go in as bindings.
- `DashboardController` builds the home page figures for the current store; `SalesTrendChart.vue` draws the 14-day bars at the card's real width.

## GST filing (Phase 10A)

- Code: `app/Support/Gst/*`, `GstController`, pages `resources/js/pages/gst/*`. Everything is worked out from bills and purchases on request; nothing is cached or "filed" in Kallaa.
- `GstScope`: the current store plus the account's other stores with the same GSTIN that the login can reach (`hiddenStores` counts the rest). `GstPeriod`: a month, or the financial-year quarter for quarterly filers and composition shops.
- `Store::gstStatus()` (regular / composition / unregistered) and `Store::chargesGst()` decide tax invoice vs bill of supply and whether purchases earn credit. Use them, never test `gstin` directly.
- Which bills count for a period (`Gstr1Builder::invoicesIn` / `creditNotesIn`): tax invoices dated in it that are completed **or** carry a credit note; credit notes by `credit_note_date`. The older "GST on sales" and "HSN summary" reports leave cancelled bills out and so differ when credit notes exist.
- `Gstr1Builder` → plain arrays; `GstSheets` turns them into tables for the screen and the Excel workbook; `Gstr1Json` into the portal file; `GstIssues` lists what to fix; `Gstr3bBuilder` does the credit set-off; `Cmp08Builder` the composition figures.
- `gstr2b_entries` (store table, RLS): lines of an uploaded GSTR-2B, replaced per month. `ItcMatcher` matches them with posted purchases by supplier GSTIN + `Gstr2bImporter::key()`. `purchases.no_itc` is the owner's "do not claim" mark.
- Money maths in this folder goes through `Gst\Num` (bc functions on values read with `StockLedger::dec`).

## E-invoices (Phase 10B)

- Code: `app/Support/Einvoice/*`, `EinvoiceController`, `resources/js/pages/einvoices/Index.vue`, panel in `sales/Show.vue`, block in `receipts/bill.blade.php`.
- `einvoices` (store table, RLS, DELETE revoked from `kallaa_app`): one row per document (`INV` bill / `CRN` credit note) with status pending → generated | failed → cancelled, IRN, ack and the signed QR text.
- `EinvoiceService::queue()` runs inside `SaleService::store()` (and `onCancel()` inside `cancel()`); `sendFor()` / `send()` run after the transaction. Never call a provider inside a database transaction that also writes the bill.
- `EinvoicePayload` builds the INV-01 v1.1 JSON and `check()` turns what the portal would refuse into plain messages (`EinvoiceNotReady`). Provider errors are `EinvoiceRejected`.
- `EinvoiceProvider` interface; `config/einvoice.php` picks one (`EINVOICE_PROVIDER`, default `practice`). `PracticeProvider` computes the IRN (`Irn::compute`, SHA-256 of GSTIN + FY + type + number) and sends nothing.
- `Einvoice::canCancelOnPortal()`: until the end of the day after the acknowledgement, IST.

## Business type and services (Phase 12A)

- `App\Support\Business\BusinessType`: the six presets (label, hint, default item type, features `stock` / `scale` / `processing`, units). `present()` goes to every page as `tenant.business`; `apply()` saves the answer and adds units. `BusinessTypeController` (owner, `settings.store`), dashboard question (`businessTypeOptions`), admin account create / edit.
- Frontend: `useBusiness()` (`has(feature)`, `itemType`); `navigation.ts` items may carry `feature`, and `visibleNavigation(permissions, isAdmin, features)` hides them. Features only hide things: routes stay open.
- `products.item_type` goods | service (`Product::isService()`); check constraint `item_type = 'goods' OR track_stock = false`. `ProductController::validated()` clears stock, MRP, barcode, scale code and second unit for services and checks SAC (99…) vs HSN. Every stock path already skips `track_stock = false`, so services need no special case there.
- `sale_items.is_service` (set in `SaleService::store`) drives `Gstr1Builder::SERVICE_UQC` ("NA", quantity 0) and the e-invoice `IsServc`.

## Price lists (Phase 12B)

- Tables: `price_lists` (account, name unique per account, `discount_pct` 0–90, `is_active`) and `price_list_items` (one fixed `price` per list and product); both account RLS with composite FKs. `customers.price_list_id` (FK restrict, so a list in use can't be deleted); `sales.price_list_name` snapshot.
- Rule: `App\Support\Sales\PriceLists::price(storePrice, pct, fixed)`, mirrored by `listPrice()` / `priceFor()` in `resources/js/lib/priceList.ts`; `tests/fixtures/price-list-parity.json` is checked by `PriceListParityTest` and `priceList.test.ts`. `PriceLists::of($customer)` returns the active list or null.
- `SaleService::store` loads and locks the customer before the lines loop (nothing before it locks, so the order stays customer → document → stock), works out each line's expected rate from the list, and compares a cashier's rate with that. Offline: `offlineRateWasRight()` = `wasPriceDuring()` on the normal price, or on the list rule applied to that time's price (`$asBilled` callback).
- Billing screen: customers carry `price_list_id`; the list comes from the offline catalogue (`priceLists`) or `GET billing/price-lists/{priceList}` (`billing.price-list`). `Bill.priceList` is kept in localStorage with the cart; `reprice()` moves lines still at the old rate.
- Back office: `PriceListController` (`price-lists.*` under `masters.manage`): index, show (sellable products of the current store with rule and fixed rate, 50 a page), update, destroy, `saveItems` (up to 200 rows, empty = remove, MRP check). Customer field in `MasterResources::party()`.

## Desk documents and office invoices (Phase 12C)

- Tables: `sale_documents` (kind quotation / order / challan, status open / done / cancelled, customer snapshot, totals like `sales`, `source_document_id`, `next_document_id`, `sale_id`) and `sale_document_items` (lines like `sale_items`, `unit_cost` = challan cost); both store RLS, composite FKs, no DELETE for the app role except lines of an open quotation or order (restrictive policy). `sales.due_date`, `sales.source_document_id`; `sales_mode_check` allows `office`, `sales_office_check` ties mode `office` to counter code `0` and no device. Movement types `challan`, `challan_cancel`. Migration `2026_12_03_000100`.
- `App\Support\Sales\SaleDocumentService`: create (optionally from a source document, locked, must be open and allowed by `SaleDocument::NEXT`), update (open quotation / order), cancel (challan stock back through `StockLedger`, source reopened). Lines priced like a bill (`PriceLists`, `SaleCalculator`); numbers from `DocumentNumber` with marks Q / O / D.
- `SaleService::createInOffice` → `store()` with `$counter = null`: number `next('sale', '0')`, mode `office`, optional source document locked after the customer (customer → document → stock); from a challan the lines must match it, stock is not moved and `unit_cost` comes from the challan. `cancel()` reopens the source document.
- `SaleDocumentController` (`documents.*`, `invoices.create/store`, under `documents.manage` + `billing.use`): pages `documents/Index`, `Form` (one form for all four kinds, uses `billing.lookup`, `billing.customers`, `billing.price-list`), `Show`; A4 print `resources/views/receipts/document.blade.php`. Helpers `resources/js/lib/documents.ts`.

## Returns (Phase 12D)

- Tables: `sale_returns` / `sale_return_items` (lines point at `sale_items` and keep the name, HSN, GST rate, their share of taxable / tax / total, `unit_cost`, `restock`) and `purchase_returns` / `purchase_return_items` (point at `purchase_items`, keep the batch). Store RLS, composite FKs, no DELETE for the app role. `sales.returned_amount`, `purchases.returned_amount` with checks `paid_amount + returned_amount <= grand_total`; each return has `due_reduced + refund_amount = grand_total`. `einvoices.sale_return_id` (CRN rows only). Migration `2026_12_03_000200`.
- **Money model**: due = `grand_total - paid_amount - returned_amount`. Every due query subtracts `returned_amount` (receipts, dashboard, controllers, CustomerDues, SupplierDues, registers, ItcMatcher). A refund is money out recorded on the return (method, reference); it does not change `paid_amount`.
- `App\Support\Returns\LineShare::of()` gives a line's share for a quantity; the return that finishes a line takes the remainder. The same rule is in `resources/js/lib/returns.ts` for the on-screen preview.
- `SaleReturnService::create` locks customer → sale → stock, checks quantities against `returnedByLine`, numbers with `DocumentNumber::next('credit_note', '0', date, 'C')`, moves stock back (`sale_return`, at the line's cost) for restocked lines, lowers the customer's due by `due_reduced`, and calls `EinvoiceService::onReturn` (queues a CRN when the bill's e-invoice exists and is not cancelled; the controller sends it after the commit). `PurchaseReturnService::create` does the same for purchases with mark `P` and movement `purchase_return` (stock out, cost reversed).
- GST: `Gstr1Builder::returnsIn()` adds returns to cdnr / b2cs / hsn (negative) and table 13; `Cmp08Builder` subtracts returns on bills of supply; `ItcMatcher` subtracts purchase-return tax from the books. Line reports read `Report::saleLines()` (sale lines minus return lines, each on its own date).
- `SaleReturnController` / `PurchaseReturnController`: pages `sales/Return`, `purchases/Return` (shared `ReturnItemsForm.vue`), A4 print `resources/views/receipts/return.blade.php` (credit and debit notes).

## Products with sizes (Phase 12F)

- Table `product_groups` (account RLS): name, name_ta, category_id, brand_id, image_path, option1_name, option2_name. `products.group_id` (composite FK, restrict) + `option1_value` / `option2_value`; check: values only with a group; unique `(group_id, lower(option1_value), lower(coalesce(option2_value, '')))`. Migration `2026_12_03_000300`.
- **Shared fields live in the database, not the app**: trigger `products_group_fields` (BEFORE INSERT OR UPDATE on products) writes a grouped product's name (`group name + values`), name_ta, category_id, brand_id, image_path and, since 12G, the medicine details (drug_schedule, manufacturer, composition, is_narcotic; migration `2026_12_05_000200` replaces the function) from its group; trigger `product_groups_push_down` (AFTER UPDATE on product_groups) touches the group's products so the first trigger runs for each. Whatever the app sends for those columns of a size is replaced. A product that leaves the group keeps the values it had.
- A size is an ordinary product, so nothing that reads `product_id` changed. `Product::GROUP_FIELDS`; `ProductController::validated` drops them for a size and refuses making it a service.
- `App\Support\Catalogue\ProductGroups`: `save` (group + size rows in one transaction, price history per size), `attach`, `detach`, `deleteImageIfUnused` (a photo file can be shared by a group, its sizes and products that left it). `ProductGroupController` (`product-groups.*`, `products.leave-group`, under `masters.manage`), page `products/Group.vue`.
- Billing: `SaleService::priced` / `sellableRows` join `product_groups` for `group_name`; `BillingController::groupFields` adds `group_id`, `group_name`, `group_name_ta`, `size` to lookup results and the offline catalogue. `resources/js/lib/sizes.ts` (`groupBySize`, `flattenSizes`) groups search results and tiles in `billing/Pos.vue`.
- Reports: `ReportFilters::$sizesTogether` (`sizes_together`), used by `ItemSales`. Import: `ProductImporter` columns `group`, `size` (group made if missing, sizes called "Size").

## Batches (Phase 12E)

_Built 2026-12-03, awaiting owner check._

- `products.track_batches` (goods with stock only). `stock_batches`: per store, product and batch number; expiry, MRP, qty. One `batch_no NULL` row per product and store holds stock of unknown age and is the only row that may go negative. Store RLS, no DELETE.
- Only `StockLedger` changes batches, under the product's `product_stocks` lock. `moveAll()` returns one movement per batch: `batch_id` given → that batch; `batch` spec → that number (created coming in); neither coming in → no-batch row; neither going out → first expiry first (`Batches::fefoRows`: no-batch row, then unexpired by expiry). `move()` returns the last movement.
- Database rules: `stock_movements_batch_required` (BEFORE INSERT) and `stock_batches_total` / `product_stocks_batches_total` (deferred constraint triggers: batches add up to stock at commit). Tests never commit, so batch tests run `SET CONSTRAINTS ALL IMMEDIATE` in `tearDown`.
- Movements carry `source_line_id` (sale item, challan item, purchase item, transfer item). Sale returns use it to go back into the batches sold from (`SaleReturnService::soldBatches`).
- MRP: `BatchMrpCap` caps the expected rate (SaleService, SaleDocumentService); after the move `Batches::lowestMrp` checks the rate and sets the line MRP. Counter: `resources/js/lib/batches.ts`.
- Switching on/off: `BatchTracking` (stock on hand → no-batch row in every store; off only when no named batch has stock).
- Transfers: `stock_transfer_batches` (two-store RLS) records what was sent; receive and cancel bring each batch in by number. The transfer page lists them.
- A bill from a delivery challan moves no stock: its expected rate and MRP check come from the challan line's batches (`SaleService`, the challan movements by `source_line_id`). The form sends those batches with the line; `capBatchRates` uses a line's own `batches` instead of the shelf's.
- Showing what was sold: `App\Support\Sales\SoldBatches` reads the batches a bill or challan line went out of from its movements (a bill from a challan uses the challan line with the same `line_no`; returns use the same rule). Bill and challan pages, thermal and A4 prints.
- Reading stock: `Batches::onHand` (every batch row with stock, expired too; counts, write-offs, `GET product-lookup?batches=1`) and `Batches::forProducts` (what can be sold today; counter, office form).
- Stock > Expiry (`StockExpiryController`, nav item behind the `batches` feature): batches on hand nearest expiry first, days left, value at average cost, expired / 30 / 60 / 90 days; dashboard "Needs attention" uses the same `summary()`. Correcting a batch's expiry or MRP goes through `BatchCorrection` and is kept in `stock_batch_changes` (store RLS, app role has no UPDATE / DELETE). Quantity is never changed there: that is a stock count.
- Counts and write-offs: a batch product gets one line per batch the store holds; a line with `batch_id` counts or writes off that batch (an expired one too). Opening stock takes batch, expiry and MRP per entry, several entries per product.

## Admin panel (Phase 8)

- Routes `/admin/*` (`admin.` names) use `auth`, `platform.admin` (`EnsurePlatformAdmin`: 403 unless `is_platform_admin`, then runs the request inside `TenantContext::runAsSystem`) and `RequirePassword`. `EnsurePlatformAdmin` is in the middleware priority list before `SubstituteBindings`, so `{account}` / `{store}` bind inside the system context.
- The main shop route group has `shop` (`KeepPlatformAdminOut`), which sends the platform admin to `/admin`. `SetTenantContext` logs out users whose account is `suspended`.
- Services: `App\Support\Admin\AccountProvisioner` (account + first store + licence + owner + `AccountDefaults`), `LicenceManager` (renew / expiry / counters / plan / status), `Audit` (writes `platform_audit_logs`), `StoreRules` (validation, prefix lock).
- Pages: `admin/Overview`, `admin/accounts/{Index,Create,Show}`, `admin/stores/Show`; the sidebar, Ctrl+K and phone tabs show `adminNavigation` for the platform admin.

## Offline billing (Phase 9)

- Device side (`resources/js/lib/offline/`): `db.ts` (IndexedDB `kallaa-billing`: `kv` for catalogue / numbering, `outbox` for waiting bills), `catalogue.ts` (download `GET billing/catalogue`, local search incl. scale labels — mirrors `ScaleBarcode`), `outbox.ts` (number series: adopt from the server unless bills are waiting, take next, note online numbers; `sendOutbox` posts batches of 25 to `POST billing/sync`), `receipt.ts` (browser receipt), `serviceWorker.ts` (register + ask the worker to keep the billing page). State lives in `useOfflineBilling`; `billing/Pos.vue` uses the queue when offline / unreachable / bills waiting, and on an Inertia `onNetworkError`.
- Service worker `public/sw.js` (only in the built app): `/billing` network-first with a cached copy, `/build/*` and icons cache-first, other navigations get an offline notice; catalogue / sync / Inertia requests are never cached. Bump `VERSION` when its rules change.
- Cache names are `kallaa-pages` and `kallaa-assets` whatever `VERSION` is; a new worker adopts older caches. Once a fresh billing page is saved, build files missing from `/build/manifest.json` are pruned. `resources/js/lib/offline/sw.test.ts` runs sw.js against a fake CacheStorage.
- Sync answers carry `index` (place in the batch); the counter drops queue entries by index, so even a bill with a broken id leaves.
- Logout, the login page and a 401/419 on sync call `forgetOfflineData()` (`serviceWorker.ts`): the cached billing page and `catalogue:*` entries (customers) are deleted; the outbox and number series stay.
- Catalogue is built from `SaleService::sellableRows()` (plain rows, encoded one by one) and sent with an ETag; a current copy gets 304. The counter stores its own `downloadedAt`.
- Sync never fails a whole batch: any exception for one bill holds it for review (an id used elsewhere is held under a new id with `original_id` in the payload); if even that fails the bill is answered `error` and stays queued. The counter backs off up to 5 minutes and shows a notice.
- Sync rules before saving: a bill already in `sync_failures` (by id or `payload.original_id`) follows the review decision (open → held again, accepted → duplicate, discarded → `discarded`, dropped by the counter); bills are held when the licence is missing, not `active`, or ended more than `LICENCE_GRACE_DAYS` (7) ago, whatever `sold_at` says.
- Offline bills carry `user_id` (who made them). If that user belongs to the store, they are `created_by` and their permissions are used for price checks; the sending login is `sales.synced_by`. Otherwise the sender is used and the bill gets an `unknown_cashier` issue.
- Offline bills carry `catalogue_at` (when the counter's catalogue was downloaded). A rate that differs from today's price is accepted only if `price_changes` show it was the price at some point between then (max 30 days back) and `sold_at`; otherwise the bill gets a `price_changed` issue.
- In the browser, number-series updates are single IndexedDB transactions (`kvUpdate`) and `sendOutbox` holds the Web Lock `kallaa-outbox:{store}`, so two tabs never print the same number or send the same batch. A synced bill for a closed day gets a `closed_day` issue.
- `DocumentNumber::claim()` renumbers a printed number more than `MAX_GAP` (500) ahead; `next()` gives a validation error once a series passes `MAX_NUMBER`.
- Server: `OfflineBillingController` (catalogue, sync), `SaleService::createOffline()` (same id twice returns the bill; counter time with a future clamp; `DocumentNumber::claim()` for the printed number; issues collected in `sales.sync_issues`), `SyncReviewController` + `billing/Review.vue` (`billing.review`). `sync_failures` holds bills that need a decision (store RLS).
- Testing offline in a browser needs the built app (`npm run build`), not the Vite dev server.

## Database grants

- `kallaa_app` has no DELETE on sales, sale_items, receipts, purchase_payments, stock_movements, expenses, the stock documents and price_changes, and no writes on `migrations` (migration `2026_11_30_000300`). Restrictive policies allow deleting only draft purchases (and their lines) and sale payments that came from a receipt. `ALTER DEFAULT PRIVILEGES` still grants DELETE on new tables: decide for each new document table.
- `TenantContext::apply()` throws on a non-PostgreSQL connection: without RLS there is no tenant isolation.

## Shared props and exports

- Shared Inertia props carry no store login codes (the billing page is cached on counters); the dashboard sends `storeLoginCode` to `staff.manage` users.
- `translations` is an Inertia once-prop keyed `translations-{locale}-{mtime}-{size}`: sent on a full load or when the key changes, not on every visit.
- `ExcelExport` writes all text as `StringCell` (never `Cell::fromValue` for strings, which turns "=…" into a formula). The product import refuses text starting with = + - @.
- Payment methods that are switched off are refused for new bills, receipts, expenses and supplier payments; offline bills made with them are still accepted.

## Code map

| Area                 | Where                                                                                                                                                                                                                    |
| -------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Tenancy              | `app/Support/Tenancy/*`, `app/Models/Concerns/BelongsTo*.php`, `app/Http/Middleware/SetTenantContext.php`                                                                                                                |
| Auth / counters      | `app/Support/Auth/StoreLogin.php`, `app/Support/Counters/CounterDevices.php`, `app/Http/Controllers/Auth/StoreLoginController.php`, `CounterController`, `StaffController`                                               |
| Catalogue            | `app/Support/Catalogue/*` (defaults, price history, importer), `ProductController`, `ProductBulkController`                                                                                                              |
| Simple masters       | `app/Support/Masters/MasterResources.php` (definitions + rules) + `MasterController` + `resources/js/pages/masters/Index.vue`                                                                                            |
| Shared Inertia props | `app/Http/Middleware/HandleInertiaRequests.php` (`auth`, `tenant`, `locale`, `translations`)                                                                                                                             |
| Navigation           | `resources/js/lib/navigation.ts` (items, permission filter, "Soon" badges)                                                                                                                                               |
| Translations         | `lang/ta.json` (English is the key); `useTrans()` in Vue, `__()` in PHP                                                                                                                                                  |
| Formatting           | `resources/js/lib/format.ts` (₹, dates in Asia/Kolkata)                                                                                                                                                                  |
| Billing              | `app/Support/Sales/*`, `BillingController`, `SaleController`, `ReceiptController`, `BillSettingsController`, `resources/js/pages/billing/Pos.vue`, `resources/js/lib/sale.ts`, `resources/views/receipts/bill.blade.php` |
| Seed data            | `database/seeders/DatabaseSeeder.php`, `CatalogueSeeder.php`                                                                                                                                                             |
| Tests                | `tests/Feature/**`, helpers in `tests/Concerns/` (`RefreshDatabase` migrates as owner, `BuildsStores`), `TestCase::asSystem()`                                                                                           |

## How to add things

**A new tenant table**

1. Migration with `uuid('id')->primary()`, `account_id` (+ `store_id` for store data), composite FKs, `unique(['account_id', 'id'])` if others will reference it.
2. Call `Rls::forAccountTable('table')` or `Rls::forStoreTable('table')` in `up()`, `Rls::drop()` in `down()`.
3. Model uses `HasUuids` + `BelongsToAccount` (and `BelongsToStore`).
4. Add an isolation test: data of account/store A is invisible to B.
5. Run `php artisan migrate --database=pgsql_owner`.

**A new page**

- Controller returns `Inertia::render('folder/Page', [...])`; the Vue file must exist (tests use `ensure_pages_exist`).
- Breadcrumbs: `setLayoutProps({ breadcrumbs })` in the page.
- Toasts: `Inertia::flash('toast', ['type' => 'success', 'message' => __('...')])` (not `session()->with`).
- Add the nav item in `navigation.ts` with its permission; add Tamil strings to `lang/ta.json`.
- Use Wayfinder route helpers (`@/routes/...`, `@/actions/...`), regenerated by the Vite plugin.

## Gotchas found so far

- Tenant middleware must run **before** `SubstituteBindings` (set in `bootstrap/app.php` via `prependToPriorityList`), or route model binding 404s.
- Anything that runs before login (user lookup, 2FA, password reset save, unique email across accounts) needs `runAsSystem` or the tenant-aware provider; otherwise RLS silently returns nothing / updates nothing.
- Inertia 3: no layout functions with props — use `setLayoutProps()`.
- Homebrew's default `php` is 8.6; always put `php@8.4` first in PATH.
- `migrate:fresh --seed` wipes approved counters; register the browser again afterwards.
- Number parsing of GST strings: normalise with `number_format`, never `rtrim('0')` alone ("40" → "4").
- Wayfinder: regenerate with `php artisan wayfinder:generate --with-form` (the Vite plugin uses form variants; without the flag `vue-tsc` fails on `.form`).
- A stale `public/hot` file makes pages load from a Vite dev server that isn't running (blank page). Delete it when not running `npm run dev`.
- A freshly created model doesn't have database column defaults loaded (e.g. `Store::factory()->create()->scale_prefix` is null); call `->fresh()` when you need them.
- Under RLS, Postgres only uses index conditions made of leakproof functions. `lower()`, `ltrim()` and `LIKE` are not leakproof, so expression or trigram indexes on them are never used by the app (they are by a superuser, which is misleading in EXPLAIN). Match on stored or generated columns with `=` instead (e.g. `products.scale_key`). "Contains" name searches scan one account's rows.
- Port 8000 on the owner's Mac may be used by another app; serve Kallaa on another port (`php artisan serve --port=8010`) when it is.
- phpstan wants raw SQL as literal strings: keep fixed SQL fragments in constants (see `MasterController::SEARCH_SQL`).
