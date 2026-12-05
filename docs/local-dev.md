# Kallaa Billing — local development

Everything runs on this Mac first. Nothing is deployed until each phase is confirmed.

## Tools (match the Hostinger server)

- PHP 8.4 — `/opt/homebrew/opt/php@8.4/bin/php` (Homebrew's default `php` is 8.6; put 8.4 first in PATH)
- PostgreSQL 17 and Redis — `brew services start postgresql@17 redis`
- Node 22+ for building the front end

```bash
export PATH="/opt/homebrew/opt/php@8.4/bin:/opt/homebrew/opt/postgresql@17/bin:$PATH"
```

## First-time setup

```bash
composer install && npm install
./scripts/db-setup-local.sh            # creates roles kallaa_owner / kallaa_app and DBs kallaa / kallaa_test, writes .env
php artisan key:generate
php artisan migrate:fresh --database=pgsql_owner --seed
npm run build
php artisan serve
```

Migrations must always run as the schema owner: `php artisan migrate --database=pgsql_owner`.
The app itself connects as `kallaa_app`, which is not the table owner, so PostgreSQL row-level security applies to every query.

## Checks

```bash
php artisan test                                   # includes cross-account / cross-store isolation tests
vendor/bin/phpstan analyse --memory-limit=1G
vendor/bin/pint --test
npm run types:check && npm run check
npm test                                           # browser maths vs server (tests/fixtures/calculator-parity.json)
npm run build
```

After a deliberate change to the bill or purchase maths, regenerate the shared fixture from the PHP calculators and re-run both sides:

```bash
UPDATE_PARITY_FIXTURE=1 php artisan test --filter=CalculatorParity && npm test
```

## Live demo link (tunnel from this Mac)

A free Cloudflare quick tunnel gives the local app a public HTTPS address. Nothing is deployed: the app and its data stay on this Mac, and the link works only while both commands below are running.

```bash
brew install cloudflared               # once
npm run build
TRUSTED_PROXIES=127.0.0.1 PHP_CLI_SERVER_WORKERS=4 php artisan serve --no-reload --host=127.0.0.1 --port=8000
cloudflared tunnel --no-autoupdate --url http://127.0.0.1:8000    # second terminal; prints https://….trycloudflare.com
```

- `TRUSTED_PROXIES=127.0.0.1` lets Laravel believe the tunnel's "this came over HTTPS" header (`config/trustedproxy.php`); without it the page loads with no styles. `--no-reload` is needed so `artisan serve` passes that setting on.
- The address is random and changes every time the tunnel starts. Stop both commands (Ctrl+C) to take the demo offline.
- Anyone with the link reaches the login page, and the demo logins below all use one simple password: share the link only with the people you are showing, and stop the tunnel afterwards.
- Counters are per browser: on the visitor's device a manager must **Register this browser** before billing works there.

## Demo logins (local only — password for all: `password`)

| Who                                     | Login              | Sees                           |
| --------------------------------------- | ------------------ | ------------------------------ |
| Platform admin                          | admin@kallaa.test  | Admin area `/admin`            |
| SK Group owner (chain, 2 stores)        | owner@sk.test      | Both SK stores, store switcher |
| Murugan Stores owner (independent shop) | owner@murugan.test | Only Murugan Stores            |

Owners can also log in with their mobile number (SK Group owner: 98400 12345).

Store staff log in from the **Store staff** tab (store code + username + password) or the **Counter** tab (passcode).
A passcode only works on a browser that a manager has approved as a counter: log in as a manager, open **Counters**, and click **Register this browser**.
Re-running `migrate:fresh --seed` wipes counters, so register the browser again after a reset.

Demo catalogue: SK Group has 8 grocery products (the 5 seen in HSBill plus 3 more), 2 customers, 2 suppliers; SK Fresh sells Sunland oil at its own price (₹199 vs ₹195).
Excel upload template: Products → Upload Excel → Download template. Homebrew PHP allows 2 MB uploads by default; see [SIZING.md](SIZING.md#local-machine) to try a 5 MB file.

| Store (login code)          | Manager username | Cashier passcode |
| --------------------------- | ---------------- | ---------------- |
| SK Supermarket (SKS1)       | ravi             | kumar · K7P4     |
| SK Fresh, Anna Nagar (SKF2) | meena            | selvi · S3L5     |
| Murugan Stores (MUR1)       | —                | anbu · A9B2      |

## Trying billing (Phase 5)

1. Log in as manager SKS1 / ravi, open **Counters** → **Register this browser** (billing only works on an approved counter).
2. **New bill**: scan or type a barcode (Sunland oil `8901234500045`, Arokya milk `8901234500038`), type `3*P-0002` for 3 of an item, or scan a weighing-scale label.
3. Weighing-scale labels: loose (kg) demo items have scale codes `00001`, `00005`, `00006`, `00007` (P-0001 → 00001). With the default settings a label is `2` + 5-digit item code + 6-digit grams + check digit, e.g. Ponni rice 1.250 kg = `2000070012505`.
4. **Pay** (F12) → cash / UPI / card, split, or leave part unpaid for a customer's credit. **Receive payment** pays credit bills off, oldest first.
5. UPI QR needs the store's UPI ID: log in as the owner → **Bill settings**.
6. Receipts print from the bill (`/sales/{id}/print`, 58/80 mm, `?paper=a4` for A4); the WhatsApp link opens a signed public bill page.

Note: the local DB has test data from the 2026-11-29 browser checks: bills SK1A/2627/0001–0003 (0001 cancelled), receipts R0001–R0002, purchase SK10/2627/0002 (cancelled), Curd opening stock 30.

## Trying cash & stock operations (Phase 6)

Logged in as manager SKS1 / ravi:

1. **Stock counts** → New stock count → load a category, type what is on the shelf, save. **Wastage** → add items with a reason.
2. **Processing / yield** → add what was used and what was made; the cost share and yield show before saving.
3. **Transfers** → Send stock to SK Fresh. To receive, log in to SK Fresh (or as the owner and switch store) and open the transfer.
4. **Reorder** → tick products, pick suppliers, Create draft purchases → finish them under Purchases.
5. **Expenses** → add a cash expense. **Day closing** → count the drawer and close the day; reopen the latest day to redo it.

Local test data from the 2026-11-29 check: wastage A0001 (curd −2), stock count A0002 (rice −1), transfer T0001 to SK Fresh (cancelled).

## Trying dashboard and reports (Phase 7)

1. Log in as manager SKS1 / ravi: the **Dashboard** shows today's figures from the local test bills.
2. **Reports** → pick one → change dates (or a quick range) → **Excel** downloads an .xlsx, **Print / PDF** opens a print page (use "Save as PDF").
3. As the owner (several stores), each report has a store picker: this store, one store, or all stores together, with "Show each store separately".

## Trying the admin panel (Phase 8)

1. Log in as admin@kallaa.test (Owner tab). You land on `/admin` after confirming the password again.
2. **New account** → fill the business, first store (login code and prefix are suggested from the name), owner and licence → the owner can log in at once with that email and password.
3. Open a store → renew, change counters allowed, suspend the licence (its staff see the licence page), remove counters.
4. Suspend an account → its users are logged out on their next click; reactivate to undo.

Local test data from the 2026-11-29 check: account Lakshmi Traders (store LT1, owner lakshmi@example.com).

## Trying offline billing (Phase 9)

1. Build the app (`npm run build`; the dev server doesn't run the service worker) and open **New bill** on a registered counter (e.g. ravi on this browser) while online. The chip next to the counter letter says **Online**.
2. Turn the network off (browser DevTools → Network → Offline, or unplug). Reload: the billing page still opens and the chip says **Offline**.
3. Scan / search and **Pay**: the bill gets the counter's next number, prints from the browser and shows "Saved on this counter". The chip counts bills waiting.
4. Turn the network on: within ~20 seconds the bills are sent (chip back to **Online**) and appear under **Bills**.
5. Managers: **Offline bills to check** lists bills the server held back (accept / discard) and saved bills with something to check.

Local test data from the 2026-11-29 check: offline bills SK1A/2627/0004–0005, online 0006, a flagged test bill 0008 (cancelled) and a discarded held bill.

## Trying GST filing (Phase 10A)

1. Log in as the SK Group owner and switch to **SK Supermarket** (the demo store with a GSTIN; SK Fresh and Murugan Stores have none, so they show "no GSTIN").
2. **Reports → GST filing**: pick the return period (last month by default). The page shows what to fix, the GSTR-1 totals, input credit and the GSTR-3B worksheet. **File for the GST portal** downloads the GSTR-1 JSON; **Accountant pack** a zip.
3. **Sales return (GSTR-1)** shows each table. To see B2B rows, add a customer with a GSTIN under Customers and bill them (a GSTIN of another state gives IGST).
4. **Input credit** → load a GSTR-2B JSON. A real one comes from gst.gov.in; for a trial, save a file like this and load it (the GSTIN must be the store's, `rtnprd` is MMYYYY):
   `{"data":{"gstin":"33ABCDE1234F1Z7","rtnprd":"112026","docdata":{"b2b":[{"ctin":"33AAAFS1234K1ZI","trdnm":"SRI MURUGAN TRADERS","inv":[{"inum":"SMT/2627/412","dt":"27-11-2026","val":8760,"itcavl":"Y","items":[{"txval":5771.52,"cgst":144.29,"sgst":144.29,"igst":0}]}]}]}}}`
5. Credit note: cancel a bill dated in an earlier month → the bill page offers **Print credit note**. Composition: in **GST settings** choose Composition scheme → new bills are bills of supply and the page shows CMP-08 (switch back to Regular afterwards).

Demo GSTINs were changed on 2026-12-02 to ones with a correct check character (store `33ABCDE1234F1Z7`, supplier `33AAAFS1234K1ZI`); the local database was updated by hand, a fresh seed has them already.
Local test data from the 2026-12-02 check: a trial GSTR-2B for November 2026 with two lines (one matches purchase SK10/2627/0001, one is not in purchases).

## Trying e-invoices (Phase 10B, practice mode)

1. As the SK Group owner in **SK Supermarket**: **Reports → GST filing → GST settings**, tick "Turnover was above ₹5 crore" and **E-invoicing (IRN)**, save. (Already switched on in the local database since the 2026-12-02 check.)
2. Make a bill to **Lakshmi Mess** (demo customer with a GSTIN and address). The bill page shows the e-invoice as Registered · practice; **Print** shows the IRN, Ack no and QR marked "PRACTICE".
3. Bill a customer without an address, or an item with a 4-digit HSN: the bill saves and the e-invoice says what to fix. Fix it, then **Send again** (bill page) or **E-invoices → Send all waiting**.
4. Cancel a bill the same or next day → its IRN is cancelled. Later → a credit note is made and registered.

Nothing is sent anywhere: `EINVOICE_PROVIDER=practice` (the default).
Local test data from the 2026-12-02 check: bills SK1A/2627/0009 and 0010 to Lakshmi Mess with practice IRNs.

## Trying business type and services (Phase 12A)

1. Log in as the **Murugan Stores owner**. The dashboard asks "What kind of business is this?" (only owners see it, only until it is answered).
2. Pick **Services** → stock pages leave the menu; **Products → New** starts as a Service with unit Job and asks for a SAC code (try 1006 to see the message, then 999721).
3. Pick **Goods and services** under **Store → Business type** → stock pages come back; nothing entered is lost.
4. On a counter, bill a service with a goods item: only the goods item leaves stock. With a GSTIN, **GST filing** shows the service in the HSN summary with unit NA.

Local data: Murugan Stores is back to "not answered" after the 2026-12-02 check. Port 8000 may be taken by another app on this Mac; use `php artisan serve --port=8010`.

## Trying price lists (Phase 12B)

1. Log in as a store owner or manager → **Billing → Price lists** → add "Wholesale" at 5% below the selling price. The rates page shows every item's rate by the rule; type your own rate for one item and **Save rates** (a rate above the MRP is refused).
2. **Customers** → edit a customer → **Price list: Wholesale**.
3. On a counter, add items, then choose that customer: the rates change and "Wholesale prices" shows under the name. Remove the customer and they go back.
4. Log in as a cashier: bills for that customer can only be made at the list rate; a walk-in can't get it.

Local data: no price list is set up in the demo data (the test list from the 2026-12-02 check was removed).

## Trying quotations, challans and office invoices (Phase 12C)

1. Log in as an owner and set **Store → Business type** to Wholesale (or Services, Goods and services, Other shop): **Billing** now shows **New invoice** and **Quotes, orders & challans**. (The pages open by URL for any type.)
2. **Quotes, orders & challans → New quotation**: pick a customer (or type a name), add items, **Save**. On the quotation: **Make order**, **Make delivery challan** or **Make bill**.
3. A delivery challan takes the goods out of stock (see **Stock movements**). **Make bill** from it: items and quantities are fixed, rates can change; pick a "to be paid by" date and save. The bill opens with "Made from" and "To be paid by"; Lakshmi Mess's due goes up.
4. Cancel the bill: the challan is open again with the goods still out. Cancel the challan: stock comes back and the quotation or order is open again.
5. **Print / PDF** on any document gives the A4 page.

Local data: no documents are left from the 2026-12-03 check (everything made was cancelled: quotations SK10/2627/Q0001 and SK20/2627/Q0001, challan SK10/2627/D0001, office invoice SK10/2627/0001, so the next numbers are 0002); SK Group is back to "not answered".

## Trying returns (Phase 12D)

1. Log in as an owner (or manager), open a bill from **Bills** and press **Return items**.
2. Enter how many came back (or **Return everything**), keep **Put back in stock** ticked for goods that can be sold again, pick how the money is paid back, then **Save credit note**. On a credit bill the amount comes off what the customer owes first.
3. The bill shows the returned quantities and a Returns list; **Print** gives the A4 credit note. If the bill had an e-invoice, a practice credit note e-invoice is registered too.
4. For a supplier: open a posted purchase, **Return items**, save the debit note; stock goes down and so does what the store owes the supplier.
5. See it in **Reports** (sales summary, item sales, GST), **GST filing** (GSTR-1 credit notes) and **Day closing** (cash given back).

Local data: returns are final, so the 2026-12-03 check left credit note SK10/2627/C0001 (1 oil from bill SK1A/2627/0010, ₹195 paid back in cash, practice e-invoice) and debit note SK10/2627/P0001 (2 oil from purchase SK10/2627/0001, ₹362 off what SK Supermarket owes) in SK Supermarket.

## Trying products with sizes (Phase 12F)

1. **Products → New product with sizes**: type the name once, pick what the sizes are called (Size, Strength…), fill one row per size (price, MRP, GST, HSN, barcode), **Save**. Or open an existing product and press **Add sizes**.
2. Each size appears in **Products** with an "All sizes" link; its own page shows that name, category, brand and photo are set on the group.
3. On the billing screen type the name: one row with a button per size (arrow keys + Enter work). In Simple mode, tick "Show as a tile" on the group and tap the tile to pick a size.
4. **Reports → Item-wise sales**: tick **Add up the sizes of each product**.

Local data: the 2026-12-03 check left the group SAKTHI CHILLI POWDER (50 g P-0009, 100 g P-0010, 1 kg P-0011, no stock) in the SK Group account. It can be switched off or its sizes taken out; products can't be deleted.

## Trying batch and expiry (Phase 12E)

1. Log in as the **Murugan Stores owner** (owner@murugan.test). It is set up as a **Medical store** (Store → Business type), so **Expiry** shows under Stock and new products have **Keep batch and expiry** ticked.
2. **Purchases → New purchase**: add a batch product; the Batch / Expiry / MRP columns open and are required. Post it.
3. **Stock → Expiry**: batches nearest expiry first, days left, value. Press the pencil to correct an expiry or MRP; the bin on an expired batch opens the wastage form with one line per batch.
4. **New bill** (register this browser under **Counters** first): the line shows "Batch … · Exp MM/YY" and the rate stops at the batch MRP. The bill page and both prints show which batches were sold.
5. **Stock counts**, **Wastage**, **Opening stock** (**Another batch**) and **Transfers** all work batch by batch.

Local data: the 2026-12-03 check set Murugan Stores to Medical store and left supplier "Sri Pharma (test)", products "Dolo 650 (test)" (P-0004: B1 expired 30 Nov 2026, 5 left; B2 31 Jan 2027, MRP corrected 28 → 27, sold out; B3 31 Dec 2027, 8 left) and "DOLO 650 TEST" (P-0005, no stock), purchases MS0/2627/0001–0003, bill MSA/2627/0001 (6 strips: 4 from B2, 2 from B3) and counter "Test counter" on that browser. Business type can be changed back under Store → Business type; batches kept on a product stay.

## Trying medical store rules (Phase 12G, steps G1, G2 and G5)

1. Log in as owner@murugan.test (set to Medical store since the 12E check).
2. **Store → Bill settings → Drug licence**: type the licence number(s), a "valid until" date and the pharmacist. The 2026-12-05 check left `TN-05-20-00123, TN-05-21-00123`, valid until 15 Jan 2027, pharmacist R. Kavitha.
3. **Dashboard → Needs attention** shows "Drug licence runs out soon" while the date is within 60 days.
4. Print any bill: "D.L. No" is under the shop's address.
5. **Customers** / **Suppliers** → open one: "Drug licence no." is on the form. A grocery account (SK Group) does not show it.
6. **Store → Business type** has the new "Medicine wholesale / distributor" tile.
7. **Products → Dolo 650 (test)** (P-0004): **Medicine details** shows Schedule H, Micro Labs Ltd, Paracetamol 650 mg (left by the 2026-12-05 check). The product list filters by schedule; the bill search finds it by typing "paracetamol".
8. **Products → Upload Excel → template** has the `schedule`, `manufacturer`, `composition`, `narcotic` columns for a medical store.
9. **Prices per strip (G5b)**: **Products → AMOXYCILLIN 500 (test)** (P-0007, left by the 2026-12-05 check): sold in pcs, also bought in strip, 1 strip = 15 pcs, "Prices are for: 1 strip", purchase ₹36, selling ₹50, MRP ₹50 per strip. The list shows "₹50.00 per strip". On **New bill** (this browser needs the "Test counter" cookie, see the testing tips in memory or make one under Store → Counters) 5 pcs come to ₹16.66 at "₹50.00 / strip"; it has no stock, so the check didn't save a bill. Buy some first to bill it; after that its unit, pack size and price basis are fixed.
10. **Purchases in strips (G5c)**: **Purchases → New purchase**, pick AMOXYCILLIN 500 (test). The line starts on "strip": type 10 and free 1, at ₹36; it shows "= 150 + 15 pcs" and ₹360.00. Tap "pcs" and the same 10 is ₹24.00. Try 1.5 strips and save: it says tablets are counted whole. The 2026-12-05 check didn't save a purchase.
11. **Counter in strips (G5d)**: on **New bill** (Test counter cookie), add AMOXYCILLIN 500 (test): the line starts on "strip" at ₹50.00 / strip; 2 strips = ₹100.00; tap "pcs" and the same 2 are tablets, ₹6.66. To print one, buy some first (step 10), then a bill of 2 strips and 5 pcs prints "2 strip" and "5 pcs" with "50.00 / strip" on A4. The check cleared the bill without saving.
12. **Documents, returns and stock in strips (G5e)**: **Quotations → New**, add AMOXYCILLIN 500 (test): strip first, "per strip" under the rate, 3 strips = ₹150.00, 3 pcs = ₹10.00 (not saved in the check). Once there is stock and a bill in strips: the bill page shows "2 strip" and "/ strip", **Return items** offers strip / pcs, and **Stock balance** shows "7 strip + 10 pcs" under the count.

On 2026-12-05 port 8010 on this Mac was serving another app, so Kallaa ran on `php artisan serve --port=8011`. If the page is blank, delete a left-over `public/hot` file (it points the page at a dev server that is not running).

## Bill numbers

`{store prefix}{counter}/{financial year}/{number}`, e.g. `SK1A/2627/0123` — store SK1, counter A, FY 2026-27, bill 123.
Each counter has its own series, so offline counters never clash, and numbers never exceed GST's 16-character limit.
Back-office documents use series `0`: purchases `SK10/2627/0001`, office invoices (a separate list) `SK10/2627/0001`, quotations `Q0001`, sales orders `O0001`, delivery challans `D0001`, receipts `R0001`, credit notes `C0001`, expenses `E0001`, stock counts / wastage `A0001`, processing `Y0001`, transfers `T0001` (the letter keeps them apart).
