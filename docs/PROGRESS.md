# Progress tracker

> Update this file at the end of every working session and whenever a phase changes status.
> Keep it short and current: it is the first thing the next agent reads after [README.md](README.md).

_Last updated: 2026-12-05 (12G medical store rules: G1 and G2 built, G5 built (G5b–G5e), G3, G4, G6, G7 to do; 12E confirmed; 12A–12D, 12F, 10A / 10B awaiting owner check; nothing deployed)_

## Where we are

- **Phases 1–9 are built locally.** Phase 9 (offline billing) passes all automated checks and was tested in the browser with the network switched off. Waiting for the owner to check Phases 4–9.
- Phase 4 was clicked through too (purchases list, post draft with payment, record payment, cancel, stock balance, movements, opening stock).
- Local server: `php artisan serve --port=8011` (ports 8000 and, since 2026-12-05, 8010 on this Mac are used by other apps; see [local-dev.md](local-dev.md)). A browser needs to be registered as a counter (Store → Counters) before it can bill.
- Git repo on `main` (first commits 2026-11-29, no remote). Commit regularly. Nothing deployed.
- A one-page system diagram is at the top of [ARCHITECTURE.md](ARCHITECTURE.md); it must be updated with any change to a service, store, boundary or call path.

- **Live demo link (2026-12-02):** the owner asked for a free way to show the app live. Chosen: a Cloudflare quick tunnel from this Mac (steps in [local-dev.md](local-dev.md#live-demo-link-tunnel-from-this-mac)). Added `config/trustedproxy.php` (reads `TRUSTED_PROXIES`, empty by default). Not a deployment; Phase 11 is untouched.

- **Phase 10A (GST filing pack) is built (2026-12-02), awaiting owner check.** Owner agreed: 10A first, IRIS IRP planned for 10B, credit notes included. Scope as built and what is left out: [PLAN.md](PLAN.md). How to try it: [local-dev.md](local-dev.md#trying-gst-filing-phase-10a). Opened in the browser at desktop and phone width as the SK Group owner (overview, GSTR-1 tables, GSTR-2B upload and match).
- **Not proven yet:** the GSTR-1 JSON has not been uploaded to the real GST portal and no real GSTR-2B file has been loaded (no GSTIN login here). Most GST rules were taken from secondary sources (DECISIONS #66). An accountant should check before the first real filing.
- **Phase 10B (e-invoice) is built in practice mode (2026-12-02), awaiting owner check.** Bills and credit notes to GST customers get an e-invoice row, IRN, acknowledgement and QR (worked out locally, printed as "practice"); retry, cancel and credit-note rules are in place. **Not connected to IRIS IRP**: its API paths, headers and encryption are only shown inside the sandbox. Next step is the owner's sandbox sign-up (see [PLAN.md](PLAN.md) "To go live").

- **Phase 12A (business type and service items) is built (2026-12-02), awaiting owner check.** Owner chose India only, wholesale and services first, and the order 12A → 12E. How to try it: [local-dev.md](local-dev.md#trying-business-type-and-services-phase-12a). Clicked through as the Murugan Stores owner at desktop and phone width, in English and Tamil; the demo account was then put back to "not answered".
- **Phase 12B (price lists: wholesale and dealer rates per customer) is built (2026-12-02), awaiting owner check.** What it does: [PLAN.md](PLAN.md) "12B as built". How to try it: [local-dev.md](local-dev.md#trying-price-lists-phase-12b). Clicked through as the Murugan Stores owner at desktop and phone width, in English and Tamil (list, rates, customer, bill screen); the test list, test counter and customer setting were removed afterwards.
- **Phase 12C (office invoice, quotation, sales order, delivery challan) is built (2026-12-03), awaiting owner check.** The owner said "continue" after 12B; taken as the go-ahead for 12C, the next step of the agreed order. What it does: [PLAN.md](PLAN.md) "12C as built"; decisions #81–85 (the delivery challan takes stock out). How to try it: [local-dev.md](local-dev.md#trying-quotations-challans-and-office-invoices-phase-12c). Clicked through as the SK Group owner (account set to Wholesale for the check, then back to "not answered"): quotation → challan → office invoice with a due date and practice e-invoice in SK Supermarket; a challan refused for lack of stock in SK Fresh; phone width; Tamil; A4 challan print. Everything made in the check was cancelled afterwards.
- **Phase 12D (sale returns and purchase returns) is built (2026-12-03), awaiting owner check.** "Return items" on a bill makes a credit note (C series); the money comes off what is still owed first, the rest is paid back. "Return items" on a purchase makes a debit note (P series). Dues, GSTR-1, CMP-08, ITC, reports, day closing and e-invoices count them. What it does: [PLAN.md](PLAN.md) "12D as built"; decisions #86–90. How to try it: [local-dev.md](local-dev.md#trying-returns-phase-12d). Clicked through as the SK Group owner in SK Supermarket: a part return with a cash refund and practice e-invoice (desktop), a purchase return at phone width in Tamil, both A4 prints. **Returns are final, so the check left credit note SK10/2627/C0001 and debit note SK10/2627/P0001 in the local data.**
- **Phase 12F (products with sizes) is built (2026-12-03), awaiting owner check.** The owner asked how to handle one item in several sizes without typing it again, asked for the right solution rather than a patch, then said "add it to the plan and go ahead". A group holds the shared details; each size stays a product; the database keeps the shared details the same on every size. What it does: [PLAN.md](PLAN.md) "12F as built"; decisions #91–94. How to try it: [local-dev.md](local-dev.md#trying-products-with-sizes-phase-12f). Clicked through as the SK Group owner: made SAKTHI CHILLI POWDER with three sizes, changed a price, billing search and keyboard, tiles at phone width in Tamil, a size's own page, the report option. **The group and its three sizes stay in the local data** (products can't be deleted).

- **Phase 12G (medical store rules): G1, G2 and G5 are built (2026-12-05) and wait for the owner's check; G3, G4, G6, G7 to do.** G5 (buy by the strip, sell by the tablet): prices are kept per strip as printed, each line says what its rate is for, loose tablets round down (DPCO 2013); chosen after the owner asked for a standard solution and it was checked on the internet (decisions #108–110; a first 6-decimal build was undone). G5b is built: prices per pack on products, bills, documents and purchases, lock once stocked. G5c is built: purchases typed in strips (decision #111). G5d is built: the counter sells by the strip or the tablet, online and offline, prints "2 strip + 6 pcs", e-invoice in tablets (decision #112). G5e is built: office documents, returns and stock balance in strips, "/ strip" on the bill, purchase and document pages (decision #113). **G5 is complete and waits for the owner's check.** Next G3 (doctor and patient details on Schedule H / H1 / X bills). G2: schedule, maker, composition (salt) and narcotic tick on products and size groups (kept the same on every size by the database), search by salt, schedule badge and filter, import columns. Worked out from Rule 65 of the Drugs Rules and checked twice (government rules, GST, competitors); the owner said "go ahead". G1: drug licence number, valid-until date and pharmacist on the store; licence number on customers and suppliers; "D.L. No" on every print; dashboard reminder; the Medicine wholesale business type. What it does: [PLAN.md](PLAN.md) "G1 as built"; decisions #103–107. How to try it: [local-dev.md](local-dev.md#trying-medical-store-rules-phase-12g-steps-g1-g2-and-g5). Checked in the browser as the Murugan Stores owner (settings saved, dashboard reminder, supplier form at phone width in Tamil). **The licence details stay in the local data.**
- **Phase 12E (batch and expiry, medical stores) is built and confirmed locally by the owner (2026-12-03: "12E check done, looks fine").** The owner said "go ahead with 12E" (rule: the batch with the nearest expiry is picked by itself), paused half-way, then said "continue 12E". Stock per batch kept honest by the database, first expiry first, expired stock never sold by itself, never above the batch MRP, batch and expiry on bills and prints, Stock → Expiry with corrections and write-off, dashboard alert, batch lines on counts / wastage / opening stock / transfers. What it does: [PLAN.md](PLAN.md) "12E as built"; decisions #95–102. How to try it: [local-dev.md](local-dev.md#trying-batch-and-expiry-phase-12e). Clicked through as the Murugan Stores owner (set to Medical store): product, three purchases, Expiry page (desktop, phone, Tamil), MRP correction, write-off form, counter bill across two batches, bill page and both prints, opening stock, dashboard. **The test data stays in the local data** (see local-dev). Found and fixed on the way: a bill from a challan was not checked against the batch MRP; "Save & enter another" on purchases kept the saved lines on the form (from Phase 4).

## Last check results (12G step G5e, 2026-12-05)

| Check                                  | Result     |
| -------------------------------------- | ---------- |
| `php artisan test`                     | 331 passed |
| `npm test` (Vitest)                    | 310 passed |
| `vendor/bin/phpstan analyse`           | 0 errors   |
| `vendor/bin/pint --test`               | pass       |
| `npm run types:check && npm run check` | pass       |
| `npm run build`                        | pass       |

## Done, by phase

### Phase 1 — Foundation

- PostgreSQL 17 with two roles: `kallaa_owner` (migrations) and `kallaa_app` (runtime, not owner, so RLS applies). `scripts/db-setup-local.sh` creates both and writes `.env`.
- RLS on every tenant table (`App\Support\Tenancy\Rls`), fail-closed SQL helpers `app_bypass()`, `app_account_id()`, `app_store_ids()`.
- `TenantContext` sets the session values per request / job; `BelongsToAccount` / `BelongsToStore` model traits.
- Accounts, stores, users tenancy columns, licences, devices, document sequences. UUIDv7 keys.
- Bill numbers `SK1A/2627/0123` via `DocumentNumber` (atomic, per store + counter series + FY).
- App shell: sidebar with store switcher, mobile tab bar, Ctrl+K palette, EN/த switch, Kallaa theme, logo.
- Isolation and numbering tests.

### Phase 2 — Auth, roles, devices, licences

- Login page tabs: Counter (passcode), Store staff (store code + username + password), Owner (email or mobile + password).
- Cashier passcode works only on a counter browser a manager approved; 5 wrong tries → 5-minute lockout.
- Roles owner / manager / cashier with abilities in `config/permissions.php`; Gates are generated from it.
- Staff page (add/edit staff, passcodes), Counters page (register this browser, approve, rename, revoke; licence device limit; counter codes A–Z then 1–9, never reused).
- Licence expiry → `licence.inactive` page via `licence.active` middleware.
- Public registration and email verification removed (accounts are created by the platform admin later).

### Phase 3 — Masters

- Generic masters screen for categories (with parents), brands, units (own + ready-made system units), customers, suppliers, payment methods, expense categories.
- Products: shared account catalogue with auto codes (P-0001), image, GST slabs incl. 40%, MRP check, per-store overrides (price, min stock, active) in `store_products`.
- Price change history (`price_changes`) from edit, bulk edit and import.
- Bulk edit grid (up to 300 rows) and Excel / CSV import with preview → commit, downloadable template.
- Default units, payment methods and expense categories are created for each new account.
- Demo catalogue seeded (`CatalogueSeeder`).

### Phase 4 — Purchases & stock core

- Migration `000700`: `product_stocks` (qty + weighted average cost per store), append-only `stock_movements` (app role has no UPDATE/DELETE), `purchases`, `purchase_items`, `purchase_payments`; all with store RLS.
- `App\Support\Stock\StockLedger` (only writer of stock; row lock; weighted average; blocks negative stock unless the product allows it).
- `App\Support\Purchases\PurchaseCalculator` (discount, GST incl./excl., CGST+SGST vs IGST by state, free qty, freight spread, rounding; cost excludes GST only if the store has a GSTIN) mirrored in `resources/js/lib/purchase.ts`.
- `PurchaseService`: draft → post (number `SK10/2627/0001`, stock in, catalogue purchase price/MRP/sell price updated with price history, optional payment) → cancel (reversing movements; payments stay as supplier credit). Purchases only open in the store they belong to.
- Pages: Purchases list / form / detail (record payment, cancel), Stock balance (value, low, out), Stock movements, Opening stock. JSON product lookup `/product-lookup`. Nav items live.
- `StockSeeder`: SK Supermarket opening stock, one posted part-paid purchase, one draft.

### Phase 5 — Billing

- Migration `000800`: `sales`, `sale_items`, `sale_payments`, `receipts` (store RLS), `customers.due_amount`, `products.scale_code`, store bill settings, `sale_cancel` movement type.
- `SaleCalculator` + `resources/js/lib/sale.ts`, `ScaleBarcode`, `UpiQr`, `SaleService` (create / cancel), `ReceiptService` (Receive).
- Pages: New bill (`billing/Pos` — Simple / Quick / Expert, hold/resume, split pay, UPI QR, credit), Bills list + detail (cancel, print, A4, WhatsApp), Receive payment, Bill settings. Printable receipt Blade view and signed public bill link `/b/{sale}`.
- New abilities `billing.change-price`, `billing.cancel` (owner, manager). Nav items and mobile tabs live; Tamil strings added.
- 18 new tests in `tests/Feature/BillingTest.php` (maths, scale labels, idempotency, counter rule, split/overpay, credit limit, cashier price lock, store price, stock guard, cancel, receive, lookup, print + signed link, store isolation, licence, settings).

### Phase 6 — Cash & stock operations

- Migrations `000900` (expenses, stock adjustments, processing, transfers, day closings; store RLS, two-store RLS for transfers) and `000910` (only the sending store may insert transfers).
- New ability `cash.manage` (owner, manager). Expenses (`E0001`) with a closed-day lock; Day closing (expected vs counted cash, float carried forward, reopen latest, "changed since closing" flag).
- Stock counts and wastage (`A0001`), Processing / yield (`Y0001`, cost shared by sales value), store-to-store Transfers (`T0001`, send → receive / cancel), Reorder suggestions → draft purchases per supplier.
- All Phase 6 nav items live (Stock counts, Reorder, Wastage, Processing / yield, Transfers, Expenses, Day closing); movements link to their documents; Tamil strings added.
- Tests: `ExpensesTest`, `StockAdjustmentsTest`, `ProcessingTest`, `StockTransfersTest` (incl. two-store RLS), `ReorderTest`, `DayClosingTest`; shared helpers in `tests/Concerns/BuildsShop.php`.

### Phase 7 — Dashboard & reports

- Dashboard (`DashboardController`, `SalesTrendChart.vue`): today vs yesterday, month to date, 14-day chart, payment mix, needs attention, best sellers, per-store table for owners. Figures only for `reports.view`.
- Report framework in `app/Support/Reports` and 13 reports (see PLAN "Phase 7 scope"), consolidated across stores for owners, Excel export and print / PDF page. Reports nav item and phone tab live; Tamil strings added.
- Tests: `ReportsTest` (every report opens / exports / prints, figures add up, consolidated vs manager), `DashboardFiguresTest`.

### Phase 8 — Admin panel

- Migration `001000`: `platform_audit_logs` (platform-only RLS, append-only for the app role).
- Admin area `/admin`: overview, accounts (create in one step, edit, suspend, owner password, add store), store page (details, renew, licence settings, counters, history). Middleware `platform.admin` (runs as system) and `shop` (keeps the admin out of shop pages); suspended accounts are logged out.
- Tests: `AdminTest` (access, setup + owner login, unique codes, renewals and counter limit, licence suspension, account suspension, prefix lock, device revoke, audit log hidden from shops and append-only).

### Phase 9 — Offline billing

- Migration `001100`: offline fields on `sales` (`origin`, `synced_at`, `printed_number`, `sync_issues`, `reviewed_*`) and `sync_failures` (store RLS). New ability `billing.review` (owner, manager).
- `GET billing/catalogue`, `POST billing/sync`, `SaleService::createOffline()`, `DocumentNumber::claim()/peek()`; review page **Offline bills to check**.
- Device side: IndexedDB catalogue + queue + number series, browser receipt, `useOfflineBilling`, POS status chip and notices; service worker `public/sw.js` and `manifest.webmanifest`.
- Tests: `OfflineBillingTest` (catalogue, time + number kept, duplicates, renumber / gap, accepted-and-flagged cases, held cases, removed counter / licence, review accept / discard / checked, store isolation).

## Deferred / known gaps

- HSBill's "Item type" grouping on products is not built yet (decide in phase 5 or 7).
- 403 pages are Laravel's default, not styled.
- Laravel Boost interactive install was not run.
- Phase 3 save / upload flows were covered by tests but not all clicked through in the browser.
- Phase 4: buying in a secondary unit (box → pcs) and batch-wise stock/expiry alerts are not built (batch + expiry are stored on purchase lines and movements).
- Phase 5: no sale returns / exchanges yet (only full cancel); held bills are per browser only; the Simple-mode tiles show only "Highlight" products unless a category is picked.
- Browser automation (Playwright MCP) did not deliver real key/mouse events this session; the click-through used in-page events. Worth one manual pass with a real keyboard + barcode scanner.
- Folder renamed from `hsbill-replica` to `kallaa-billing` on 2026-11-29.
- Phase 6: transfers are received in full (no partial receipt); no recipes / saved processing templates; day closing is per store, not per counter, and has no denomination count; receiving a transfer was tested automatically but not clicked through (needs a login at SK Fresh).
- Phase 7: the 13 report names are our choice (HSBill's list wasn't in the docs) — owner to confirm; no GSTR-1 JSON / Tally export yet; dashboard figures are not cached;.
- Phase 8: no licence payments / invoices, no expiry reminders by SMS or e-mail, no "support access", no account deletion (self-delete was removed in audit M18; closing an account is manual), admin 2FA not enforced, admin pages English-only.
- Phase 9: no offline login (log in before the internet goes), no UPI QR / WhatsApp for offline bills, no offline cancel / receive; iPhones/iPads are not recommended as counters.
- `.claude/launch.json` exists but the preview tool did not pick it up; the server is started with `php artisan serve` instead.

## Next up

1. Owner tries Phase 10A (GST filing), 10B (e-invoices, practice mode) and Phases 4–9 locally or through the demo link, and confirms or changes the list of 13 reports.
2. Owner signs up on the IRIS IRP sandbox (sandbox.einvoice6.gst.gov.in, user type "API Integrator") and shares the API documentation and sandbox credentials (in `.env`, not in chat). Then: write the IRIS provider and pass the sandbox test cases.
3. With an accountant or a real GSTIN: upload one GSTR-1 JSON on the portal and load one real GSTR-2B. Ask the accountant about DECISIONS #59 and #64.
4. Production e-invoicing needs 1–4 Indian static server IPs, so it goes with Phase 11 (hosting). Do not start Phase 11 unasked.

5. Phase 12: 12E is confirmed by the owner (2026-12-03). 12A–12D and 12F are built and wait for the owner's check. See [PLAN.md](PLAN.md) "Phase 12 proposal" and the "as built" notes.
6. **12G (medical store rules) is in progress.** G1, G2 and G5 (G5b–G5e) are built and wait for the owner's check (how to try: [local-dev.md](local-dev.md#trying-medical-store-rules-phase-12g-steps-g1-g2-and-g5), steps 9–12 for G5). Next, in this order and only when the owner says go ahead: G3 (doctor and patient details required on Schedule H / H1 / X bills, offline too; pharmacist's name on the bill), G4 (Prescription, H1 and X registers), G6 (expired goods back to the supplier), G7 (ITC on write-offs). See [PLAN.md](PLAN.md) "12G". A pharmacist should still confirm the three open points listed there.

### Handoff notes (2026-12-05, end of session: 12G G5 complete)

- Tree clean on `main`, last commits 5a52c23 (G5e code) and 30c0ecd (docs). Migrations up to `2026_12_05_000500` have run locally. 331 PHP + 310 Vitest; all six checks pass.
- G5 design in one line: prices stay per pack as printed (`products.prices_per_pack`, generated `price_per`, `rate_per` on lines, `LineAmount` rounds loose parts down); quantities are always kept in stock units, with `unit_factor` saying how a line was typed (`App\Support\Stock\PackQty`, `resources/js/lib/packs.ts`, `App\Models\Concerns\ShowsPackQty`, `QtyUnitSwitch.vue`). Decisions #108–113.
- Not done in G5: typing stock counts, opening stock, wastage and transfers in strips (decision #113); ask the owner if wanted.
- Local data from the checks: AMOXYCILLIN 500 (test) (P-0007, prices per strip of 15, no stock); Murugan "Test counter" (device key in memory; make the `kallaa_device` cookie in tinker).
- The owner reported the Products page "overflowing" in a screenshot; nothing overflows at any width from 360 to 1900 px (the window seemed wider than the screen). They were asked to maximise the window or send `innerWidth` if it still happens. No code change.
- Next: the owner's check of G5 (and the older list), then G3 when they say go ahead.

### Handoff notes (2026-12-03, Phase 12E)

- Migrations `2026_12_03_000400_create_stock_batches` and `2026_12_03_000500_create_stock_batch_changes` ran locally as owner. How it works: [ARCHITECTURE.md](ARCHITECTURE.md#batches-phase-12e).
- Batch tests end with `SET CONSTRAINTS ALL IMMEDIATE` (tests never commit, so the deferred add-up check would never run otherwise).
- Diagram updated and pinned to 59a2d01 (ledger box: stock by batch).
- Murugan Stores is left as a Medical store with test data (local-dev lists it); change it back under Store → Business type if wanted.
- Owner checked 12E and said it looks fine (2026-12-03). Next is the owner's check of 12A–12D and 12F.

### Handoff notes (2026-12-03, Phase 12F)

- Migration `2026_12_03_000300` (product_groups, products.group_id, two triggers) ran locally as owner. A size's shared fields are written by the database; don't copy them in code.
- Next is the owner's check of 12A–12D and 12F; 12E only when the owner asks.

### Handoff notes (2026-12-03, Phase 12D)

- Working tree clean after the 12D commits; all six checks green. Migration `2026_12_03_000200` (returns tables, `returned_amount` columns, `einvoices.sale_return_id`) ran locally as owner.
- Any new query for "what is still owed" must subtract `returned_amount` (see ARCHITECTURE "Returns").
- Next is the owner's check of 12A–12D; 12E only when the owner asks.

### Handoff notes (2026-12-02, Phase 12B)

- **Session ended 2026-12-02; the owner continues in a new chat.** Start by reading README → PROGRESS → PLAN. Nothing is half-done: working tree clean, all six checks green. Next is the owner's check of 12A / 12B; 12C only when the owner asks.

- Migration `2026_12_02_000500` (price_lists, price_list_items with RLS; customers.price_list_id; sales.price_list_name) ran locally as owner.
- The rule lives in `App\Support\Sales\PriceLists::price` and `resources/js/lib/priceList.ts`; `tests/fixtures/price-list-parity.json` keeps the two in step.
- The browser check found the "Rates saved" pop-up covering the Save button and the phone menu covering the save bar; both fixed (sticky bar inside the page, buttons on the left).
- The system diagram was not changed: price lists sit inside the existing masters, billing and database boxes; the new `GET billing/price-lists/{id}` is on the existing billing path.

### Handoff notes (2026-12-02, Phase 12A)

- Migration `2026_12_02_000400` (accounts.business_type, products.item_type, sale_items.is_service, five new system units) ran locally as owner.
- Port 8000 on this Mac is taken by another app (an "Internship Portal"); Kallaa was served on `php artisan serve --port=8010` for the browser check.
- The system diagram was not changed: 12A adds a settings page and columns inside the existing back-office path, no new service, store or call path.

### Handoff notes (2026-12-02)

- Phase 10B: migration `2026_12_02_000300` (einvoices, store e-invoice settings) ran locally; SK Supermarket has e-invoicing switched on and "above ₹5 crore" ticked; Lakshmi Mess got a GSTIN and address (also in the seeder).
- `php artisan tinker <file>` opens an interactive shell and hangs; use `--execute="$(tail -n +2 file)" < /dev/null`.

- Migrations `2026_12_02_000100` (stores GST settings, sales credit notes) and `000200` (`gstr2b_entries`, `purchases.no_itc`) ran locally as owner.
- `php artisan wayfinder:generate` needs `--with-form`, or every `.form` route helper disappears and type-check fails. The Vite build generates them correctly by itself.
- Feature tests that render a new Inertia page need `npm run build` first (Vite manifest).
- The system diagram was rebuilt for the GST box; a box may cite at most 3 sources and long sublabels fail the readability check.
- End of session (2026-12-02): the demo tunnel and the local server were stopped at the owner's request, so the old trycloudflare links no longer work. To show the app again, follow local-dev → "Live demo link"; it gives a new address each time.
- Possible follow-ups the owner has not asked for: sale returns / partial credit notes, purchase returns, GSTR-2B from Excel, amendments tables, a GST rate-slab review of the catalogue (rates 12% and 28% were withdrawn for most goods in 2025).

### Handoff notes (2026-12-01)

- Later the same day: all six checks were run again (218 PHP, 260 Vitest, phpstan, pint, types + check, build: all pass) and every Phase 4–9 page was opened over HTTP as manager, owner and platform admin (40 pages, plus all 13 reports as screen / print / Excel for one store and for all stores): no errors. This does not replace the owner's own click-through; no forms were submitted.
- Owner said "not yet" to Phase 10. When it does start, the owner wants a comparison of GSP providers (price, sandbox access, API) and a recommendation before any code is written.
- This session only added the system diagram (commit `2982001`); no app code changed, so the check results above still stand. Work continues in a new chat from "Next up". Working tree clean, nothing pushed.
- Open: the diagram's JSON names a placeholder origin because the repo has no remote. When the owner gives the real remote URL, put it in `meta.repository.url` and switch the rebuild to `--repo-root .` (see [ARCHITECTURE.md → System diagram](ARCHITECTURE.md#system-diagram)).
- Archify's code analysis reads only the TypeScript here (no PHP, no Vue), so it says nothing about the server.

### Handoff notes (2026-11-30)

- Session ended after the full audit was fixed; work continues in a new chat from "Next up" above. Working tree clean, nothing pushed.
- New migrations ran locally as owner: `2026_11_30_000100` (17-character marked numbers), `000200` (unpaid-document indexes), `000300` (no DELETE on money documents for `kallaa_app`; draft-only purchase deletes).
- Counter sessions now remember the counter's approval time (L4), so the browser that was logged in on counter A before this session has to log in again once.
- Worker is `kallaa-v4`; a counter keeps its saved billing page through the update (L13).

### Handoff notes (end of 2026-11-29 session)

- Local data, SK Supermarket counter A: offline bills SK1A/2627/0004–0005, online 0006, test bill 0008 cancelled (it had taken rice stock negative), one held test bill discarded on the review page.
- Browser (Playwright profile) is logged in as ravi (manager, SK Supermarket) on counter A.
- Offline mode only works on the built app (`npm run build`), not the Vite dev server.
