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

| #   | Phase                    | Status                                                                                                                                                 | Scope                                                                                                                                                                                          |
| --- | ------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 1   | Foundation               | ✅ Done                                                                                                                                                | Postgres + RLS, tenancy (accounts → stores), app shell (sidebar, mobile tabs, Ctrl+K), Kallaa theme, en/ta i18n, numbering, seed data, isolation tests                                         |
| 2   | Auth, roles, devices     | ✅ Done                                                                                                                                                | Owner email/mobile login, manager store-code login, cashier passcode on approved counters, roles & permissions, staff page, counters page, licences                                            |
| 3   | Masters                  | ✅ Done                                                                                                                                                | Products (shared catalogue + per-store price/stock settings), categories, brands, units, customers, suppliers, payment methods, expense categories, bulk edit, Excel/CSV import, price history |
| 4   | Purchases & stock core   | 🔍 Awaiting owner check                                                                                                                                | See "Phase 4 scope" below                                                                                                                                                                      |
| 5   | Billing                  | 🔍 Awaiting owner check                                                                                                                                | Simple / Quick / Expert billing screens, weighing-scale barcodes, split & UPI payments, Receive (customer payments), receipts, thermal print, WhatsApp share                                   |
| 6   | Cash & stock operations  | 🔍 Awaiting owner check                                                                                                                                | See "Phase 6 scope" below                                                                                                                                                                      |
| 7   | Dashboard & reports      | 🔍 Awaiting owner check                                                                                                                                | See "Phase 7 scope" below                                                                                                                                                                      |
| 8   | Admin panel              | 🔍 Awaiting owner check                                                                                                                                | See "Phase 8 scope" below                                                                                                                                                                      |
| 9   | Offline PWA              | 🔍 Awaiting owner check                                                                                                                                | See "Phase 9 scope" below                                                                                                                                                                      |
| 10  | GST filing and e-invoice | 🔍 10A awaiting owner check · 10B built in practice mode, IRIS connection waits for credentials                                                        | See "Phase 10 scope" below                                                                                                                                                                     |
| 11  | Launch                   | Not started                                                                                                                                            | Hostinger KVM 1 setup, CloudPanel, Postgres/Redis tuning for 4 GB ([SIZING.md](SIZING.md)), backups, domain kallaa.in — only after the owner confirms                                          |
| 12  | Other trades (India)     | ✅ 12E confirmed by owner · 🔍 12A–12D, 12F awaiting owner check · 12G (medical rules) 🚧 G1, G2 built, G5 under way (G5b built); G3, G4, G6, G7 to do | Wholesale, services and medical stores on the same core. See "Phase 12 proposal" below                                                                                                         |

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

### Phase 10 scope (GST filing help and e-invoice)

Owner's choices (2026-12-02): build 10A first, then 10B; plan 10B for the IRIS IRP sandbox with Adaequare as fallback; add credit notes in 10A.

**10A — GST filing pack — as built** (menu: Reports → GST filing; `reports.view` to see, owner to change settings or load files):

- **GST settings per GSTIN**: regular or composition scheme, GSTR-1 monthly or quarterly (QRMP), turnover above ₹5 crore (6-digit HSN). A store without a GSTIN is unregistered. Stores of one account with the same GSTIN go into one return.
- **Composition shops** give bills of supply with the wording the rules ask for, earn no input credit, and get the CMP-08 figures for the quarter (1% of taxable sales).
- **Credit notes**: a bill cancelled in a later month than its date gets a credit note (`SK10/2627/C0001`), printable from the bill. The bill stays in its own month's return; the credit note goes into the month of cancellation.
- **GSTR-1** for the period: B2B bills, B2C by rate, credit notes to GST customers, sales without GST, HSN summary split B2B / B2C, documents issued. Download as the JSON file for the GST portal and as an Excel workbook.
- **Check before filing**: missing or short HSN codes, GSTINs that fail the check character, held offline bills, cancelled or unused bill numbers, stores of the GSTIN that the login can't see.
- **GSTR-3B worksheet**: tax on sales, input credit, tax to pay after using credit in the legal order, credit left over.
- **Input credit**: upload the GSTR-2B JSON from the portal; each line is matched with purchases (matched, tax differs, not in purchases, not in GSTR-2B, supplier without GSTIN); a purchase can be marked "do not claim"; supplier bills unpaid for 150 days or more are listed with the credit at risk.
- **Accountant pack**: one zip with the workbook, the portal JSON and the sales and purchase registers.
- Not in 10A: filing straight to the portal, GSTR-2B from Excel (JSON only), partial credit notes / sale returns, purchase returns (debit notes), amendments of earlier periods (GSTR-1 tables 9A / 10), inter-state B2C tables, tax on transfers between stores with different GSTINs, reverse charge, cess, GSTR-9, e-way bills.
- **Not yet proven on the portal**: the JSON layouts (GSTR-1 upload, GSTR-2B download) follow published descriptions and other software, not a file from a real GSTIN. The first real upload and the first real GSTR-2B must be tried with the owner or an accountant.

**10B — E-invoice (IRN + QR) — built in practice mode (2026-12-02)**:

- **Switch** in GST filing → GST settings, only for a regular registration with turnover above ₹5 crore (the legal threshold), plus the legal name as on the GST registration.
- **Which documents**: tax invoices to customers with a GSTIN, and credit notes of such bills. Walk-in and B2C bills never get an IRN.
- **Flow**: the bill saves first; its e-invoice row is made in the same transaction and sent straight after. If details are missing (customer address / city / PIN, HSN of 6–8 digits, a valid GSTIN) the bill is kept and the e-invoice shows the reason in plain words; **Send again** on the bill or **Send all waiting** on the E-invoices page retries.
- **Cancel**: until the end of the next day the IRN is cancelled on the portal; after that (even in the same month) the bill gets a credit note, which is registered as its own e-invoice.
- **Print**: IRN, acknowledgement number and date, and the signed QR code on the bill and credit note.
- **GST filing** warns about bills without an IRN and that the portal fills e-invoiced B2B bills into GSTR-1 by itself.
- **Practice mode only**: Kallaa works the IRN out with the official formula and prints "PRACTICE E-INVOICE · NOT REGISTERED WITH GST"; nothing is sent. IRIS IRP publishes its API paths, headers and encryption only inside its sandbox, so the real client is written once the owner has sandbox access.
- **To go live**: (1) the owner signs up at sandbox.einvoice6.gst.gov.in as "API Integrator" (a dummy GSTIN is allowed on the sandbox) and shares the API documentation and sandbox client ID / secret (in `.env`, never in the repo or chat); (2) Kallaa adds the IRIS provider and passes the sandbox test cases; (3) production access needs the business's GST certificate, an authorised signatory's OTP and 1–4 Indian static IP addresses of the server, so it comes with Phase 11 (hosting).
- Not in 10B: e-way bills, offline bills getting an IRN at the counter (they are registered when they reach the server), B2C dynamic QR (only above ₹500 crore), export / SEZ invoices, reverse charge.

### Phase 12 proposal (wholesale, services, medical stores)

Owner's choices (2026-12-02): India only; wholesale and services first, medical stores as an example customer. Order agreed: 12A → 12B → 12C → 12D → 12E; on 2026-12-03 the owner added 12F (products with sizes) before 12E. 12A and 12B built 2026-12-02, 12C, 12D, 12F and 12E built 2026-12-03 (see "as built" below). The owner asked for the plan to be confirmed against the code before any building, and for it to stay easy to use. Checked by reading the code, not by building; sizes are rough.

| Step | What                                                       | Checked against the code                                                                                                                                                                                                  | Size   |
| ---- | ---------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------ |
| 12A  | Business type and service items                            | Items without stock already bill correctly (`products.track_stock`). Missing: an item type, SAC wording, units such as hour / visit / job, the e-invoice service flag (fixed to "N" today).                               | Small  |
| 12B  | Price lists (wholesale and dealer rates per customer)      | One price per store today. The cashier price lock compares with the store price, so it must compare with the customer's price; offline counters must download the lists.                                                  | Medium |
| 12C  | Office invoice, quotation, order, delivery challan         | Bills can only be made at an approved counter and are paid on the spot. `SaleService` and numbering (mark letters) can be reused for an office invoice form with a due date.                                              | Large  |
| 12D  | Sale returns (part of a bill) and purchase returns         | Only a whole bill can be cancelled; the credit note is two columns on the bill. Returns need their own document with lines, and reports, GSTR-1 and e-invoices must count them.                                           | Large  |
| 12F  | Products with sizes (50 g / 100 g / 1 kg; 500 mg / 650 mg) | Each size had to be typed as a separate product with the same name, category, brand, HSN and GST. Every bill, stock, GST and offline path points at a product, so a size must stay a product; only a group on top is new. | Medium |
| 12E  | Batch and expiry (medical stores)                          | Batch and expiry are already saved on purchase lines and stock movements, but stock is one quantity per product. Needs stock per batch, oldest expiry sold first, expiry alerts, batch on the bill.                       | Large  |

Ease-of-use rules for every step:

- One question at setup ("What kind of business is this?") switches the right things on; a grocery shop sees nothing new.
- Nothing extra for the cashier: the customer's price is filled in by itself, and the batch with the nearest expiry is picked by itself.
- Follow-on documents start from the earlier one: "Make bill" on a quotation, "Return items" on a bill.
- Plain words, English and Tamil, checked at phone width.

Open questions: refunds on a return (cash back or reduce the due); medical-store legal needs (drug licence number on bills, Schedule H register) need checking with a pharmacist or accountant; returns, quotations and batch choice stay online-only at first.

**12A — business type and service items — as built (2026-12-02)**:

- **"What kind of business is this?"**: grocery / supermarket, other shop, wholesale / distributor, medical store, services, goods and services. Asked once on the owner's dashboard; changed any time under **Store → Business type** (owner only); the platform admin can set it when making or editing an account. Unanswered accounts work as a grocery shop, exactly as before.
- **What it changes** (only what is shown, never what is allowed): menu items for stock pages (hidden for services), processing (grocery and wholesale only), weighing-scale settings and scale codes (grocery only), what a new product starts as (service for a services business), and the units switched on for that trade (hour, visit, job, session, numbers for services; strip and bottle for medical; bag and dozen for wholesale). Units are only ever added.
- **Service items**: a Goods / Service choice at the top of the product form. A service keeps no stock (also refused by the database), has no MRP, barcode, scale code or second unit, an optional cost, and a SAC code that must start with 99 (goods codes may not). An item that still has stock can't be turned into a service.
- **Bills and GST**: bill lines remember whether they were a service. GSTR-1 HSN summary reports services with unit "NA" and quantity 0; e-invoices send `IsServc = Y`. A4 bills and the HSN report say "HSN/SAC".
- **Product list and import**: Service badge and a goods / services filter; the import reads a `type` column (or a 99… code, or the business type when both are empty) and a `sac` header.
- Not in 12A: a separate billing screen layout for services, appointment booking, staff commission, recurring bills, a SAC code list to pick from.

**12B — price lists (wholesale and dealer rates per customer) — as built (2026-12-02)**:

- **Billing → Price lists** (anyone who manages masters): a list has a name ("Wholesale", "Dealer") and one simple rule, "X% below the selling price" (0–90%). Any item can have its own fixed rate in the list instead; a fixed rate can't be above the item's MRP. Lists are shared by all stores of the account; the rule works on each store's own selling price.
- **Customers**: a "Price list" choice on the customer form ("Normal prices" by default). The customers list shows each customer's list.
- **At the counter nothing extra to do**: choosing the customer moves the bill's lines to their rates (rates a manager typed by hand stay), new items come in at their rate, and a "Wholesale prices" label shows under the customer. Taking the customer off moves the lines back.
- **Cashier price lock**: a cashier's rate must be the customer's rate (or the normal price for a walk-in), so a cashier can neither give the wholesale rate to someone else nor charge a list customer the normal price. Managers can still type any rate.
- **Offline**: lists come down with the catalogue. A bill made offline is kept when its rate was that time's normal price (the counter may not have known about the list yet, flagged) or that time's price under the list rule; a rate from a list that changed while the counter was offline is held for a manager.
- **Bill**: remembers which list was used (`sales.price_list_name`) and shows it on the bill page.
- A switched-off list means normal prices. A list that customers are on can't be deleted, only switched off.
- Not in 12B: quantity breaks (cheaper from 10 pieces), lists with start / end dates, per-store fixed rates, a list per store or counter, putting many customers on a list at once, printing a rate card. Weighing-scale labels that carry a price still divide by the normal price.

**12C — office invoice, quotation, sales order, delivery challan — as built (2026-12-03)**:

- **Who and where**: owners and managers (`documents.manage`), from the back office, no counter needed. Menu items **Billing → New invoice** and **Billing → Quotes, orders & challans** show for other shops, wholesale, services, and goods and services; a grocery shop or medical store (and an unanswered account) sees nothing new, though the pages still open.
- **One form for all four**: customer from the list (their price list applies by itself) or a typed name and phone; items from this store's catalogue at the customer's rate; rate, discount % and a discount on the total for anyone allowed to change prices. Amounts are worked out exactly as on a bill, so the bill made later has the same total.
- **Quotation** (`SK10/2627/Q0001`): "offer valid until" (15 days by default); shown as Expired after that. Changes nothing in stock or accounts; can be changed while open.
- **Sales order** (`O0001`): the customer agreed; no stock reserved; can be changed while open.
- **Delivery challan** (`D0001`): the goods leave, so stock goes down when it is saved (at average cost) and comes back if it is cancelled. Can't be changed, only cancelled. Prints "Not a tax invoice" and a receiver's signature line.
- **Office invoice** (`SK10/2627/0001`, the store's "0" series; counters never use 0): a normal tax invoice / bill of supply in Bills, GST returns and e-invoices. "Received now" is optional (one payment, never more than the invoice); the rest goes on the customer's account with a "to be paid by" date (7 / 15 / 30 days buttons). Unpaid money needs a customer from the list and respects their credit limit. Bills list shows "Office" and the due date (red once overdue); the bill page says "To be paid by" / "Overdue since" and "Made from".
- **One click to the next step**: quotation → order, challan or bill; order → challan or bill; challan → bill. The earlier document becomes Done and links both ways. A document can be used once; cancelling what was made from it opens it again (cancelling a bill made from a challan leaves the goods out, so the challan is open to bill again or cancel).
- **Bill from a challan**: same customer, same items and quantities in the same order (only rates and discounts may change); no second stock out; profit uses the challan's cost.
- **Print / PDF**: an A4 page for each document (WhatsApp sends the lines and total as text); the invoice uses the existing bill print with due date and reference.
- Not in 12C: part deliveries or part billing of an order (whole documents only), editing a challan, backdating, quotation PDFs sent as files, terms-and-conditions templates, stock reserved by orders, overdue reminders, a dues-by-age report, sale returns (12D). Documents are online-only.

### 12D as built (2026-12-03)

- **Return items on a bill** (owners and managers, `billing.cancel`): the bill page has **Return items**. Enter how many of each line came back (− / + buttons or typing, or **Return everything**), keep **Put back in stock** ticked for goods that can be sold again (on by default for stock items), add a reason. The screen shows the credit note total, how much comes off what the customer still owes and how much is paid back, exactly as the server saves it.
- **Credit note** `SK10/2627/C0001`: the store's C series, shared with whole-bill credit notes. A4 print (CREDIT NOTE, with the e-invoice QR when there is one). The bill shows the returned quantities, a Returns list and "Returned" in its totals.
- **Money**: the return first comes off what is still owed on the bill; the rest is paid back by a chosen method (cash, UPI, card…, with a reference). A cash refund on a closed day is refused. A return can bring back no more than was sold, and only whole numbers for whole-number units.
- **Amounts**: each line gives back its share of what was charged (after line and bill discounts); the last return of a line takes exactly what is left of it, and bringing everything back takes exactly what is left of the bill. The total is rounded to the rupee.
- **Return goods to a supplier** (stock managers): **Return items** on a posted purchase makes a **debit note** `SK10/2627/P0001`. Stock goes out at once (refused if there isn't enough). The money comes off what the store owes the supplier first; the rest the supplier pays back. Free goods sent back carry no value.
- **Counted everywhere**: dues (bills, customers, suppliers, dashboard, receipts), GSTR-1 (credit notes in cdnr / b2cs / HSN, numbers in table 13), CMP-08, ITC from the books, item / category / GST / HSN / profit / sales summary reports and the sales and purchase registers (dated by the return date), day closing ("cash given back") and e-invoices (a credit note e-invoice per return when the bill has one).
- **Final**: a return can't be changed or cancelled. A bill or purchase with returns can't be cancelled; a receipt can't be cancelled once a return on its bill paid money back.
- Not in 12D: returns without the original bill, exchanges in one step, changing or cancelling a return, a returns report of its own. Returns are online-only.

### 12F as built (2026-12-03)

The owner asked how to sell one item in several sizes (chilli powder 50 g / 100 g / 1 kg, a tablet in 500 mg / 650 mg) without typing it again for each size, and asked for the right solution, not a patch. Checked against the code and against how ERPNext, Odoo and Shopify do it (a shared template on top, each variant the thing that is stocked and sold).

- **A product with sizes** (Products → **New product with sizes**): name, Tamil name, category, brand and photo are typed once; one row per size with its own price, MRP, purchase price, GST rate, HSN, unit, barcode, code (automatic if left empty), minimum stock and on / off. "What are the sizes called?" (Size, Weight, Volume, Strength, Pack, Colour or any word) and an optional second choice (e.g. Colour).
- **Each size is a product**: own code, barcode, prices, GST rate, HSN and stock, so billing, stock, purchases, GST returns, returns, price lists and offline billing work unchanged. Its name is the group's name plus the size ("SAKTHI CHILLI POWDER 100 g").
- **One source of truth**: the database writes each size's name, Tamil name, category, brand and photo from its group, and passes a change on the group to every size at once; it refuses the same size twice in a group (100 g and 100 G count as the same). GST rate and HSN stay per size, because packs of one item can be taxed differently; **Same GST and HSN for all sizes** copies the first size's to every size.
- **Existing products**: **Add sizes** on a product starts a group with it as one size; on a group, **Already have this size as a product?** adds one. Stock, codes and history stay; bills already made keep the name they printed. **Take out of group** makes a size a product on its own again, with its full name. Only an empty group can be deleted.
- **Billing**: search shows the sizes of one product in one row with a button per size (arrow keys and Enter work); a barcode still goes straight to its size; quick-bill tiles show one tile per product with sizes and then the sizes to pick. Works offline (the catalogue carries the group).
- **Reports**: item-wise sales has **Add up the sizes of each product** (quantities are added only when every size is sold in the same unit).
- **Import**: optional `group` and `size` columns; rows with the same group become its sizes.
- Loose goods sold by weight stay one product in kg; a strip of 10 tablets versus one tablet stays the second unit on one product; repacking a bag into packets uses Processing.
- Not in 12F: services with sizes, sizes in the purchase entry picker shown together (each size is picked by its full name), a separate photo per size, generating every size-and-colour combination at once.

### 12E as built (2026-12-03)

The owner's rule: the batch with the nearest expiry is picked by itself; the cashier never chooses one.

- **Switch**: a product's **Keep batch and expiry** (product and size-group forms). On by default for new products of a medical store (**Store → Business type → Medical store**), which also shows the **Expiry** menu item. Turning it on keeps the stock already on hand as "no batch" stock (unknown age, sold first); turning it off is refused while a named batch has stock.
- **Purchases**: batch number and expiry date are required for these products; the columns open by themselves. A blank MRP takes the product's. The same batch number again adds to that batch; with another expiry it is refused as a typing mistake.
- **Selling**: every stock-out (bill, challan, transfer, write-off without a batch) takes the "no batch" stock first, then the nearest expiry. Expired stock is never sold by itself; the refusal says how much has expired. The rate can't pass the lowest MRP of the batches being sold (the counter and office forms bring it down by themselves; a typed rate above it is refused; an offline bill is kept and marked for review). A bill made from a challan uses the challan's batches.
- **On the bill**: the counter line shows the batch it will come from; the bill page, thermal and A4 prints and the challan show batch and expiry (and quantity per batch when one line spans two).
- **Stock > Expiry**: batches on hand, nearest expiry first, with days left and value; Expired / 30 / 60 / 90 days; **Write off** on an expired batch opens the wastage form with that product; **Correct expiry or MRP** for a typing mistake (kept with who and when). The dashboard's "Needs attention" shows expired / expiring in 30 days.
- **Counts, write-offs, opening stock, transfers**: one line per batch on counts and write-offs (expired batches too); opening stock takes batch, expiry and MRP per entry with **Another batch**; transfers carry the batches to the other store and list them.
- **Returns and cancels** put goods back into the batches they came from.
- Cost stays the weighted average per product, not per batch.
- Not in 12E: choosing a batch by hand at the counter, batch-wise cost or profit, near-expiry returns to the supplier as their own flow, Schedule H / prescription registers, batch on GST returns (not required).

### 12G: medical store rules (agreed 2026-12-05; G1 and G2 built, G5 under way, G3, G4, G6, G7 to do)

The owner picked this after Phase 12 was finished, answered the two open questions below, asked for a second check, then said **go ahead** (2026-12-05). Built one step at a time in the order G1 → G2 → G5 → G3 → G4 → G6 → G7. **G1 and G2 are built and G5 is under way; the rest is not.** The source is Rule 65 of the Drugs and Cosmetics Rules, 1945 (the central rule text as reproduced on indiankanoon.org, which may be behind recent amendments). State rules, NDPS (narcotics) registers and how inspectors read the rules in practice have not been checked. **A pharmacist or the drugs inspector's office should confirm before a real store relies on this.**

What the rule asks of a shop selling by retail, and what Kallaa has today:

| Rule 65                                                                                                                                                                                                                                                                                                                           | Kallaa today                                                                                                                  |
| --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------- |
| (4)(3) Every retail sale needs a cash or credit memo with the shop's name, address and **drug licence number**, a serial number, and the drug's name and quantity. The shop keeps copies.                                                                                                                                         | All of it except the licence number. Bills are kept for good.                                                                 |
| (9), (10) Schedule H, H1 and X medicines are sold only on a doctor's prescription.                                                                                                                                                                                                                                                | Products have no schedule, so the bill can't tell.                                                                            |
| (3) A sale on prescription goes in a prescription register, **or** (for medicines sold in the maker's pack) in a serially numbered cash memo carrying: date, doctor's name and address, patient's name and address, medicine and quantity; for Schedule C, H and H1 also the **maker**, batch and expiry; pharmacist's signature. | Date, number, medicine, quantity, batch and expiry are on the bill. Doctor, patient address, maker and signature are missing. |
| (3)(h) Schedule H1: a **separate register** of doctor's name and address, patient's name, medicine and quantity, kept 3 years.                                                                                                                                                                                                    | Missing.                                                                                                                      |
| (21) Schedule X: a register with **a page for each medicine**: stock received (supplier, their licence number, bill), stock given out (patient, prescription number, bill), maker, batch, signature.                                                                                                                              | Missing.                                                                                                                      |
| (4)(4) Purchase records: date, supplier's name, address and **licence number**, medicine, quantity, batch, **maker**.                                                                                                                                                                                                             | Missing the supplier's licence number and the maker.                                                                          |
| (5) Wholesale: the buyer's **licence number**, maker, batch, signature; copies kept 3 years.                                                                                                                                                                                                                                      | Missing the buyer's licence number and the maker.                                                                             |
| (17) Nothing is sold after its expiry date.                                                                                                                                                                                                                                                                                       | Done in 12E: expired stock is never sold by itself.                                                                           |

Proposed steps:

| Step | What                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                      | Size   |
| ---- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------ |
| G1   | **Licence numbers.** The store's drug licence number(s) and its registered pharmacist (name and registration number) under Store settings, printed on thermal and A4 bills, challans and credit notes. A drug licence number on customers and suppliers, printed on wholesale invoices and shown on purchases.                                                                                                                                                                                                                            | Small  |
| G2   | **What kind of medicine.** On the product: schedule (none, H, H1, X, C) and maker. Both are shared by all sizes of a group (kept by the database, like brand). Badge and filter in the product list, columns in the import.                                                                                                                                                                                                                                                                                                               | Small  |
| G3   | **Prescription on the bill.** When a bill has a Schedule H, H1 or X item, the counter asks for the doctor (picked from a short doctors list or typed; new names are remembered) and the patient's name and address (filled from the customer when one is chosen), plus an optional prescription number. Works offline too. The bill page and prints show the prescription details, the maker beside batch and expiry on scheduled lines, and a pharmacist's signature line, so the numbered bill itself is the cash memo the rule allows. | Large  |
| G4   | **Registers.** Three new reports with print and Excel: **Prescription register** (every scheduled line sold), **Schedule H1 register**, and **Schedule X register** (one page per medicine: received from purchases, given out on bills, running balance). Records are never deleted, so the 2- and 3-year keeping rules are met.                                                                                                                                                                                                         | Medium |

How it stays easy to use:

- Only medical stores see any of it. A grocery shop sees nothing new.
- A bill with no scheduled item looks exactly as it does today.
- The doctor is one pick from a list of the store's regular doctors; the patient comes from the customer.

Owner's answers (2026-12-05):

1. Prescription details (doctor, patient name and address) are **required** on any bill with a Schedule H, H1 or X item, as the law reads.
2. Add a **Medicine wholesale / distributor** business type (stock, office documents, batches and these rules together), as part of G1.

**Checked again on 2026-12-05** (owner asked for a second check against government rules, GST rules, competitors and the internet before any building).

What held:

- Rule 65 reads the same in a second copy of the Drugs Rules (drugscontrol.org), so the table above stands.
- Marg, Gofrugal, eVitalRx and Vyapar all do G1–G4: licence number on every bill, schedule per item, a prompt for doctor and patient, separate H and H1 registers. Vyapar's own buyer's guide lists these as what the law needs.
- 2026 changes do not touch the plan. The Drugs (Fifth Amendment) Rules, 2026 (G.S.R. 477(E), June 2026) only took syrups out of Schedule K. Two **drafts** (September 2026) are not law yet and are not software: CCTV in shops selling H / H1 / X medicines, and no advertising of them. The Centre also plans a portal or app where shops report these sales; nothing to connect to yet, so the registers will export to Excel.

Corrections to the steps:

- **G1** adds the licence's "valid until" date with a reminder on the dashboard.
- **G2** adds **composition (salt)** with search by it (every competitor's main selling point: find the same medicine from another maker) and a **Narcotic (NDPS)** tick (a medicine can be H1 and narcotic).
- **G3**: a **Schedule C** item sold without a prescription needs the buyer's name and address, not a doctor (Rule 65(4)(1)). A **Schedule X** item also needs the prescription number (Rule 65(21)).
- **G4** adds a **Narcotic register** (same shape as the X register). Its legal form is set by state NDPS rules and is not checked.

Gaps found that the first proposal missed:

| Step | What                                                                                                                                                                                                                                                                                                                                                                                                                         | Size   |
| ---- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------ |
| G5   | **Buy by the strip, sell by the tablet.** A product's second unit ("1 strip = 10 tablets") is only a label today: purchases and bills use one unit. A medical store would have to type 15 strips as 150 tablets and work out the price of one tablet. Every competitor does this by itself. Purchases in the pack, bills in either, MRP per pack kept per batch.                                                             | Large  |
| G6   | **Expired goods back to the supplier.** Today a return is made against one purchase (12D). Shops send back expired batches from many purchases at once. CBIC Circular 72/46/2018-GST allows two ways: (A) as a fresh sale back (tax invoice; a composition shop a bill of supply; an unregistered shop any document without tax), or (B) on a delivery challan, with the supplier's credit note and the shop's ITC reversed. | Medium |
| G7   | **GST on stock written off.** ITC on goods destroyed or written off has to be reversed (CGST Act section 17(5)(h)). The GSTR-3B worksheet does not count write-offs today. This is true for every trade, not only medical. An accountant should confirm how it is worked out.                                                                                                                                                | Small  |

GST facts checked: since 22 September 2025 medicines are at nil, 5% or 18% (most went from 12% to 5%; 33 life-saving medicines to nil). Kallaa's rate list already has these. Batch and expiry are not needed on a GST invoice; the HSN code is.

Suggested order when the owner says go ahead: G1 → G2 → G5 → G3 → G4 → G6 → G7 (G5 before G3 because a shop cannot bill tablets properly without it).

Still not checked: Tamil Nadu's own rules, the NDPS register forms, whether the local drugs inspector accepts printed registers and bills in place of handwritten ones (competitors sell them as accepted). **A pharmacist should confirm these three.**

Sources: Rule 65 at [indiankanoon.org](https://indiankanoon.org/doc/147665881/) and [drugscontrol.org](https://drugscontrol.org/pdf/licence_sales_allopathic.pdf); [CBIC Circular 72/46/2018-GST](https://cbic-gst.gov.in/pdf/Circular-72-46-EXPIRED-DRUGS.pdf); [PIB on the 2026 Schedule K change](https://www.pib.gov.in/PressReleaseDetail.aspx?PRID=2273373&reg=48&lang=1); [Indian Express on the CCTV draft](https://indianexpress.com/article/explained/explained-health/cctv-medical-stores-prescription-drugs-health-ministry-rule-explained-10885074/); [Tally on HSN 3004 rates](https://tallysolutions.com/gst/hsn-code-3004-product-classification-gst-rate-business-filing-guide/); [Vyapar's pharmacy guide](https://vyaparapp.in/blog/choose-right-pharmacy-billing-software/); [Marg](https://care.margcompusoft.com/margerp/inventory-master/43185/utils/common); [Gofrugal](https://www.gofrugal.com/retail/pharmacy-software/); [eVitalRx](https://www.evitalrx.in/).

**G1 as built (2026-12-05)**:

- **Store → Bill settings → Drug licence** (medical stores and medicine wholesalers only): the licence number(s) typed as they should print, the date the licence runs out, the registered pharmacist's name and registration number.
- **On paper**: "D.L. No" under the shop's GSTIN on thermal and A4 bills, quotations, orders, challans, credit notes and debit notes.
- **Customers and suppliers** have a "Drug licence no." field (shown only to medicine businesses). A bill or office document remembers the buyer's number as it was that day and prints it; the purchase page and debit note show the supplier's.
- **Reminder**: from 60 days before the licence runs out, the dashboard's "Needs attention" says so and opens Bill settings; after the date it says the licence has run out. It never blocks billing.
- **New business type "Medicine wholesale / distributor"**: stock, office documents, batch and expiry, and these rules together.
- Not in G1: the pharmacist's name and signature line on the bill (comes with the prescription details in G3); checking the format of a licence number (states write them differently).

**G2 as built (2026-12-05)**:

- **Product form → Medicine details** (medicine businesses, or any product that already has some): schedule (none, H, H1, X, C, with a plain-words hint for each), "Made by", composition (salt), and a "Narcotic or psychotropic (NDPS)" tick. Services can't have them (also refused by the database).
- **Products with sizes**: the four details are set once on the group page and the database copies them onto every size, like the name and brand. A size's own form shows them greyed out.
- **Search by salt**: typing "paracetamol" in the bill search (online and offline), the product list, stock pages and the expiry page finds every medicine with that composition. The bill search shows the salt under the name and the schedule beside the stock.
- **Product list**: "Schedule H" and "Narcotic" badges; a filter by schedule or narcotic.
- **Import**: columns `schedule` (H, h1 or "Schedule H"), `manufacturer` (or maker, company), `composition` (or salt, generic) and `narcotic` (yes / no); an empty cell leaves what the product has. A new group made by the import takes the details. The downloaded template has these columns and an example only for medicine businesses.
- Not in G2: a list of salts to pick from, suggesting cheaper medicines with the same salt, checking that the schedule matches an official list (the shop types what is printed on the pack).

**G5 as agreed and checked (2026-12-05)**: the owner chose an **exact share** for loose tablets and that a new counter line starts **in strips**. A first build kept per-tablet prices to 6 decimals (G5a); the owner asked for a standard solution, checked on the internet, and it was undone the same day in favour of keeping each price with the pack it is for (SAP "price unit", Tally "rate per"). Checked: DPCO 2013 para 29 (no loose quantity above the pro-rata price, so loose lines round down), the GST e-invoice schema (unit price and quantity up to 3 decimals, so a loose line can be sent as tablets at a per-tablet price), Odoo (raises price decimals instead, the approach dropped). Not found: Marg's own description of how it stores loose rates. Decisions #108–110. Built in parts:

- **G5b (built 2026-12-05): prices per pack.** Product form: "Prices are for: 1 strip (as printed on the pack) / 1 pcs" once a pack is set (strip first for medicine businesses); purchase, selling price and MRP say "per strip"; the profit line too. Every bill, office document, purchase and return line keeps `rate_per`; a line is qty × rate ÷ rate_per, loose parts rounded down. The counter, office forms and purchase form show "₹50.00 / strip" and work out the same amounts as the server (offline too). Batch MRP and the MRP cap stay per strip; costs, opening stock and stock value are per tablet. Once an item has stock its unit, pack size and price basis are fixed (form and database). Quantities are still typed in tablets.
- **G5c (built 2026-12-05): purchases typed in strips.** A purchase line of an item with a pack has a "strip / pcs" switch under the quantity, on strip for a new line. Quantity and free quantity are typed in strips and shown as tablets underneath ("= 150 + 15 pcs"); the totals match the server. The server multiplies them by the pack size and keeps the line in tablets, as every other line, with `purchase_items.unit_factor` (15, or 1) saying how it was typed. A part strip must come to whole tablets (1.5 strips of 15 is refused with a plain message; 2.4 strips = 36 is fine), and a line can't go over 9,999,999 tablets. A draft opens again in strips while the item's pack size is the same. Items without a pack ignore the switch.
- **G5d (built 2026-12-05): the counter sells by the strip or by the tablet.** A bill line of an item with a pack starts on "strip", with a "strip / pcs" switch under the quantity (online and offline); a weighed item or a typed quantity stays in stock units. Stock warnings, the batch picked and the batch MRP cap count tablets. The server multiplies a line typed in strips in one shared helper (`App\Support\Stock\PackQty`, also used by purchases and office documents) and keeps `unit_factor` on bill and office-document lines; a part strip must be whole tablets. The bill print and the offline receipt read "2 strip", "2 strip + 6 pcs" or "5 pcs", and the rate "50.00 / strip". The e-invoice already sends every line in tablets at a per-tablet price to 3 decimals (taxable value ÷ tablets), the same unit as the GSTR-1 HSN summary; now tested. Office documents accept the unit on the server; their form comes in G5e.
- **G5e (built 2026-12-05): documents, returns and stock pages in strips.** Quotations, orders, challans and office invoices have the same "strip / pcs" switch (one component, `QtyUnitSwitch`) and "per strip" under the rate; a document opens again, or turns into the next one, in the unit it was typed in; the A4 print says "3 strip" and "50.00 / strip". The bill, purchase and document pages show "2 strip + 6 pcs" (free and returned quantities too) and "/ strip". A return of a line sold or bought in strips can be typed in strips, counted in that line's own pack size; "Only 1 strip of … can still be returned". Stock balance shows "7 strip + 10 pcs" under the tablet count. Not done: typing stock counts, opening stock, wastage and transfers in strips (they stay in tablets).
- **G5 is complete** (G5b–G5e), waiting for the owner's check.

Not in 12G: a photo of the prescription, repeat prescriptions (dispense count), refill reminders, rack / shelf location, reading a distributor's bill file into a purchase, scanning the pack's QR code for batch and expiry, TB (Nikshay) reporting, substitution checks, Schedule G warning labels.

## Verification for every phase

- `php artisan test` (all green, including isolation tests), phpstan 0 errors, pint, `npm run types:check && npm run check`, `npm run build`.
- Click through the new screens in the browser pane at desktop and mobile width, logged in as each relevant role.
- Update [PROGRESS.md](PROGRESS.md) and [WORKLOG.md](WORKLOG.md), then ask the owner to check.
