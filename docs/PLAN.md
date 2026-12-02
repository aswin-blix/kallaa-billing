# Kallaa Billing — project plan

> Living document. Update the **Status** column and phase notes whenever a phase starts, changes scope or finishes.
> Day-to-day progress goes in [PROGRESS.md](PROGRESS.md); dated history in [WORKLOG.md](WORKLOG.md); the reasons behind choices in [DECISIONS.md](DECISIONS.md).

## What we are building

A multi-store billing, stock and accounts web app for Indian retail shops (grocery, supermarket, fresh produce).
It uses the old HSBill app (https://sivatask.free.nf) as a **functional reference only**: keep all of its business logic, but redesign every screen to be simpler and friendlier. No data is migrated from HSBill.

- Name: **Kallaa Billing** (brand "Kallaa", logo shows கல்லா). Tagline: "Billing · Stock · Accounts". Started life as "AIO Invoicing". The project folder is `kallaa-billing` (renamed from `hsbill-replica` on 2026-11-29).
- Customers: independent shops (1 account = 1 store) and multi-store owners (1 account, many stores).
- Each store has its own logins; staff only ever see their own store's data. Owners can see and switch between all their stores.
- Languages: English and Tamil.
- Full research, competitor review, stack rationale and hosting check: `docs/hsbill-blueprint.html` (published as the "Kallaa Billing Blueprint" artifact).

## Ground rules (from the project owner)

1. **Local first.** Build and test every phase on the Mac. Deploy to Hostinger only after the owner confirms the phase locally.
2. **One phase at a time.** The owner says "Start Phase N"; do not start the next phase unasked.
3. **Hosting as cheap as possible** — everything must fit on one Hostinger KVM 1 (1 vCPU, 4 GB RAM).
4. Commit regularly: small, logical commits on `main` after each working step that passes the checks (owner's standing request, 2026-11-29). No remote yet; push only when the owner asks.
5. Never put real credentials in docs or chat. Local demo logins live only in [local-dev.md](local-dev.md).

## Stack

| Layer    | Choice                                                                                                |
| -------- | ----------------------------------------------------------------------------------------------------- |
| Backend  | Laravel 13, PHP 8.4, Fortify auth, Redis (cache, queue, session)                                      |
| Frontend | Inertia 3 + Vue 3.5 + TypeScript, Tailwind 4, shadcn-vue (reka-ui), Wayfinder routes                  |
| Database | PostgreSQL 17, shared schema, row-level security (RLS)                                                |
| Tests    | PHPUnit feature tests (incl. tenant isolation), phpstan, pint, vue-tsc, eslint                        |
| Later    | Pinia + Dexie + vite-plugin-pwa (offline billing, phase 9), Playwright end-to-end                     |
| Hosting  | Hostinger KVM 1 Mumbai (₹599/mo on 24 months), CloudPanel, Postgres via apt, nightly pg_dump to R2/B2 |

## Phases

| #   | Phase                    | Status                                                             | Scope                                                                                                                                                                                          |
| --- | ------------------------ | ------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1   | Foundation               | ✅ Done                                                            | Postgres + RLS, tenancy (accounts → stores), app shell (sidebar, mobile tabs, Ctrl+K), Kallaa theme, en/ta i18n, numbering, seed data, isolation tests                                         |
| 2   | Auth, roles, devices     | ✅ Done                                                            | Owner email/mobile login, manager store-code login, cashier passcode on approved counters, roles & permissions, staff page, counters page, licences                                            |
| 3   | Masters                  | ✅ Done                                                            | Products (shared catalogue + per-store price/stock settings), categories, brands, units, customers, suppliers, payment methods, expense categories, bulk edit, Excel/CSV import, price history |
| 4   | Purchases & stock core   | 🔍 Awaiting owner check                                            | See "Phase 4 scope" below                                                                                                                                                                      |
| 5   | Billing                  | 🔍 Awaiting owner check                                            | Simple / Quick / Expert billing screens, weighing-scale barcodes, split & UPI payments, Receive (customer payments), receipts, thermal print, WhatsApp share                                   |
| 6   | Cash & stock operations  | 🔍 Awaiting owner check                                            | See "Phase 6 scope" below                                                                                                                                                                      |
| 7   | Dashboard & reports      | 🔍 Awaiting owner check                                            | See "Phase 7 scope" below                                                                                                                                                                      |
| 8   | Admin panel              | 🔍 Awaiting owner check                                            | See "Phase 8 scope" below                                                                                                                                                                      |
| 9   | Offline PWA              | 🔍 Awaiting owner check                                            | See "Phase 9 scope" below                                                                                                                                                                      |
| 10  | GST e-invoice and filing | 🚧 In progress (research done, owner to choose scope and provider) | See "Phase 10 scope" below                                                                                                                                                                     |
| 11  | Launch                   | Not started                                                        | Hostinger KVM 1 setup, CloudPanel, Postgres/Redis tuning for 4 GB ([SIZING.md](SIZING.md)), backups, domain kallaa.in — only after the owner confirms                                          |

Status values: `Not started`, `⏭ Next`, `🚧 In progress`, `🔍 Awaiting owner check`, `✅ Done`.

### Phase 4 scope (purchases & stock core)

- `stock_movements` ledger (store table, RLS): every stock change is one immutable row (type, qty in base unit, unit cost, reference to source document, batch, expiry, user).
- `product_stock` cache per store + product: on-hand qty and weighted average cost, updated in the same transaction as the movement.
- Opening stock entry per store.
- Purchases: supplier, invoice no/date, lines (product, qty, free qty, rate, discount, GST, batch, expiry), totals with GST split (CGST/SGST vs IGST from supplier state), Draft → Posted. Posting writes stock movements and updates purchase price / average cost. Partial payments and supplier balance.
- Purchase number from `DocumentNumber` (per store, per FY).
- Pages: Purchases list + form, Stock balance (filter by category, low stock vs `min_stock`), Stock movements (per product history).
- Routes go inside the `licence.active` middleware group in `routes/web.php`; permission `stock.manage`.
- Tests: average cost maths, posting idempotency, cross-store isolation of stock and purchases.

### Phase 5 scope (billing) — as built

- One billing screen with three modes: **Simple** (big tiles of favourite items by category, for touch), **Quick** (scan / search then pay), **Expert** (edit rate, item discount %, bill discount, see GST per line).
- Barcode scan, `3*code` quantity entry, weighing-scale EAN-13 labels (weight or price).
- Hold / resume bills on the counter; the open bill survives a page reload.
- Payment dialog: cash note shortcuts and change, split cash / UPI / card / bank, UPI QR for the amount, part-paid credit for a named customer with credit limit.
- Bills list (today's sales, credit outstanding, filters), bill detail, cancel with stock and credit reversal, reprint.
- Receive payment: customers who owe, receipts paying oldest bills first.
- Receipt: thermal 58/80 mm or A4, tax invoice vs bill of supply, GST summary by rate; WhatsApp share with a signed public bill link.
- Bill settings page (owner): UPI ID, receipt paper and footer, scale label format; scale code on products.
- Not in this phase: sale returns / exchange (only full cancel), loyalty points, offline billing (phase 9), customer opening balances in dues.

### Phase 6 scope (cash & stock operations) — as built

- **Expenses** (`cash.manage`): add / cancel, list by period and category, numbers `SK10/2627/E0001`.
- **Day closing** (`cash.manage`): expected cash = opening float + cash bills + cash receipts − cash refunds − cash expenses − cash supplier payments; record counted cash, taken out and float for tomorrow; days close in order; closed days lock expenses; the latest closing can be reopened; days whose cash changed after closing are flagged.
- **Stock counts** (`stock.manage`, `SK10/2627/A0001`): type what is on the shelf (or load a whole category); stock is set to the count at cost.
- **Wastage** (same numbering): remove stock with a reason (expired, damaged, spoiled, theft, sample, other); totals by reason.
- **Processing / yield** (`SK10/2627/Y0001`): raw items out at average cost, finished items in sharing that cost by sales value; yield %.
- **Transfers** (`SK10/2627/T0001`): send to another store of the account (stock out now), receiving store receives (stock in at the same cost), sender can cancel while in transit.
- **Reorder**: products at or below min stock with a suggested quantity from recent sales, last supplier and rate; ticked lines become draft purchases per supplier.
- Not in this phase: partial receipt of a transfer (receive all, then fix with a stock count), recipes / saved processing templates, cash denominations count, cashier-wise (per counter) closing.

### Phase 7 scope (dashboard & reports) — as built

- **Dashboard** (figures for `reports.view`): sales, bills, average bill and gross profit today vs yesterday; month to date; 14-day sales chart; how customers paid today; needs attention (out / low stock, transfers to receive, customer and supplier dues, expected cash); best sellers of 7 days; per-store table for owners with several stores.
- **13 reports** (`reports.view`): Sales summary, Bill-wise sales, Item-wise sales and profit, Category-wise sales, Collections by payment mode, GST on sales (B2B / B2C by rate), HSN summary, Purchase register, Supplier dues, Customer dues (both with 0–30 / 31–60 / 61–90 / 90+ ageing), Profit and loss, Stock valuation, Wastage and stock loss.
- **Consolidated**: owners choose this store, any one store, or all stores together, optionally split per store. Managers always get their own store.
- **Export**: Excel (.xlsx) for every report; a print page for paper or "Save as PDF".
- Not in this phase: GSTR-1 JSON / Tally export, scheduled e-mail reports, cached dashboard figures, comparison against last year.

### Phase 8 scope (admin panel) — as built

- Admin area `/admin` for the platform admin only (asks for the password again; the admin never sees shop pages).
- **Overview**: totals, licences expiring in 14 days / expired / suspended with quick renew, per-store usage (bills in 30 days, last bill, counters used / allowed, licence), latest admin actions.
- **Accounts**: search, set up a new customer in one step (business, first store with login code and bill prefix, owner login with a first password, licence), edit details, suspend / reactivate (suspended accounts can't log in), set a new owner password, add stores.
- **Store page**: edit details (bill prefix locked once bills are numbered), renew the licence (from the expiry date, or today if expired), plan / counters allowed / expiry / suspend, remove counters, history.
- **Audit log** of every admin action, append-only and invisible to shops.
- Not in this phase: payments / invoices for licences, e-mail or SMS reminders before expiry, "support access" to look inside a shop, deleting accounts, admin 2FA enforcement, Tamil for the admin pages.

### Phase 9 scope (offline billing) — as built

- The **billing screen keeps working without internet** on an approved counter that has opened it online once: item search (incl. barcodes and weighing-scale labels), customers, payments, credit, printing.
- Offline bills get the **counter's own next number** (e.g. SK1A/2627/0004) and print a receipt in the browser; they wait in the counter's queue and are **sent by themselves** when the connection is back (every 20 s and on reconnect), in order.
- The server **keeps what already happened** and flags it for a manager (stock below zero, a price that changed since, credit over the limit, a switched-off item, a clock running ahead, a number already used → new number, numbers missing before). It **holds back** only what needs a decision (a price or discount the cashier wasn't allowed to give, a removed counter, a bill after the licence ended).
- **Offline bills to check** page (owner / manager): accept or discard held bills, mark flagged bills as checked.
- Installable app (manifest) with a service worker: the billing page and its files are cached; other pages show an offline notice.
- Not in this phase: logging in while offline (a cashier must be logged in before the internet goes), UPI QR on offline receipts, offline cancel / receive / purchases, WhatsApp share of offline bills, iPhone/iPad as counters (Safari may clear offline data).

### Phase 10 scope (GST filing help and e-invoice) — proposed 2026-12-02, not yet agreed

Owner asked (2026-12-02) to start Phase 10, to follow the official GST rules, and to add features that make GST filing and input tax credit claims easy for store owners. Nothing is built until the owner picks the scope and the provider.

- **10A — GST filing pack (needs no outside provider):**
    - GST setup per store: regular, composition or unregistered; monthly or quarterly (QRMP) filing; HSN digits by turnover.
    - GSTR-1 for a period: B2B invoices, B2C by state and rate, exempt / nil sales, HSN summary split B2B / B2C (Table 12), documents issued with number ranges and cancelled counts (Table 13); a "fix these first" list (missing HSN, wrong GSTIN, missing state); Excel and a portal-ready JSON file.
    - GSTR-3B worksheet: sales tax by type, input tax credit, tax to pay.
    - Input tax credit: upload the GSTR-2B file from the GST portal and match it with purchases (matched, in books but not in 2B, in 2B but not in books, amounts differ); flags for supplier bills unpaid near 180 days, credit to reverse for exempt sales, and purchases with no credit allowed.
    - Composition shops: quarterly turnover figure for CMP-08; no input credit.
    - One "accountant pack" download per month.
- **10B — E-invoice (IRN + QR) for B2B invoices:** sandbox first, then live. Required by law only for a business whose turnover crossed ₹5 crore in any year since 2017-18, so many small shops will never need it.
- Open points: credit notes (today a bill can only be cancelled in full; a bill cancelled after its month was filed needs a credit note in GSTR-1); filing straight to the GST portal from Kallaa (needs a paid GSP and OTP login) is not proposed for now; e-way bills are not proposed.

## Verification for every phase

- `php artisan test` (all green, including isolation tests), phpstan 0 errors, pint, `npm run types:check && npm run check`, `npm run build`.
- Click through the new screens in the browser pane at desktop and mobile width, logged in as each relevant role.
- Update [PROGRESS.md](PROGRESS.md) and [WORKLOG.md](WORKLOG.md), then ask the owner to check.
