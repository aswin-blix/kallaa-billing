# Work log

> Append-only, newest entry at the top. One entry per working session or phase step: what was done, checks run, problems hit and how they were fixed, what is left.
> Format: `## YYYY-MM-DD — short title`.

## 2026-12-05 — Products page "overflow" report; session handoff

- The owner sent a screenshot of the Products page cut off on the right. Checked the page at 12 widths (360–1900 px): the page never overflows; under ~1200 px the table scrolls inside its own box. The header layout in the screenshot only appears when the content is wider than ~1,350 px, and the top bar (which always keeps its right end) was cut too, so the browser window was likely wider than the visible screen. Asked the owner to maximise the window / Cmd+0, or send `innerWidth` with a new screenshot. No code change.
- End of session: PROGRESS handoff notes and "Next up" updated; memory updated. Next: owner's check of G5, then G3 when asked.

## 2026-12-05 — 12G step G5e built: documents, returns and stock pages in strips (G5 complete)

- Owner said "go ahead" after "what next?".
- Built (5a52c23): `ShowsPackQty` gains `typedUnit()`, `inTypedUnit()`, `labelOf()`, `fromTypedUnit()` and `typedPack()` (the purchase draft uses them instead of its own copy); `QtyUnitSwitch.vue` replaces the three copies of the switch; office document form with the switch and "per strip", opened again in strips; document show page and A4 print; bill and purchase pages show pack quantities (free and returned too) and "/ strip"; returns typed in strips in the line's own pack size (sale and purchase), with the "only … left" message in strips; stock balance pack label.
- Tests: 3 more in `PackQuantitiesTest` (document edit / show / print in strips; bill, purchase and stock pages; a sale return of 1 strip, the over-return message, a purchase return of 2 strips). 331 PHP and 310 Vitest; phpstan, pint, types, lint and build pass.
- Browser check (Murugan Stores owner): new quotation with AMOXYCILLIN 500 (test): strip first, "per strip" under the rate, 3 strips ₹150.00, 3 pcs ₹10.00; stock balance opens. Not saved. Returns and the show pages were checked by tests (the test product has no stock in the local data).
- Problems hit: my own sum in a test (115 tablets is 7 strips + 10, not 13).
- Not done (decision #113): stock counts, opening stock, wastage and transfers are still typed in tablets.
- Diagram: no new service, store or call path, unchanged. Decision #113. **G5 is complete.** Next: G3.

## 2026-12-05 — 12G step G5d built: the counter sells by the strip or by the tablet

- Owner said "go ahead" after the G5c report.
- Built (a409963): migration `2026_12_05_000500` (`unit_factor` on `sale_items` and `sale_document_items`); `App\Support\Stock\PackQty` (strips → tablets, whole-tablet and ceiling checks, "2 strip + 6 pcs" text) now used by purchases, bills (online and offline sync) and office documents; `ShowsPackQty` on bill, document and purchase lines; billing lookup and offline catalogue carry `pack_unit` / `pack_size`; counter "strip / pcs" switch (strips first, not for scale or typed quantities), stock warning, batch pick and batch MRP cap in tablets (`capBatchRates` takes the stock quantity); `resources/js/lib/packs.ts` (the purchase form uses it too, no more floats); bill print and offline receipt show the pack quantity and "/ strip"; Tamil text for the changed ceiling message.
- The e-invoice already sent each line in stock units at taxable ÷ qty (3 decimals), which is what decision #110 wanted for loose lines; kept for strip lines too so the HSN summary matches (decision #112) and now tested.
- Tests: `PackQuantitiesTest` (6: strips and tablets on one bill, part strip / ceiling / bad unit refused, both prints, offline sync and catalogue, e-invoice items, quotation in strips) and `packs.test.ts` (3). 328 PHP and 310 Vitest; phpstan, pint, types, lint and build pass.
- Browser check (Murugan Stores owner, Test counter cookie): AMOXYCILLIN 500 (test) starts on strip at ₹50.00 / strip, 2 strips ₹100.00, switched to pcs ₹6.66; phone width. The bill was cleared, not saved.
- Problems hit: the e-invoice expectation first used the price with tax (the unit price is before GST); a helper defined after an immediate watcher would have failed at load (moved up); plain prettier changed quotes in `.ts` files (re-formatted with `vp check --fix`).
- Diagram: no new service, store or call path, unchanged. Decision #112. Next: G5e.

## 2026-12-05 — 12G step G5c built: purchases typed in strips

- Owner said "go ahead" after the G5b report.
- Built (cb43d5c): migration `2026_12_05_000400` (`purchase_items.unit_factor`, > 0); `PurchaseService` multiplies a line typed in packs by the pack size and refuses a part pack that isn't whole tablets or goes over 9,999,999; `PurchaseController` takes `items.*.unit` (pack / base) and opens a draft in strips while the pack size is the same; purchase lookup carries `pack_unit` / `pack_size`; purchase form "strip / pcs" switch (strip first), "= 150 + 15 pcs" hint, totals from the converted quantities; Tamil texts.
- Tests: 3 more in `PackPricesTest` (10 strips + 1 free = 150 + 15 tablets at ₹360.00 and ₹2.1818 landed; 1.5 strips refused with the message, part free strip, ceiling, 2.4 strips fine, item without a pack, bad unit; draft opens in strips and saves the same). 322 PHP and 307 Vitest; phpstan, pint, types, lint and build pass.
- Browser check (Murugan Stores owner): new purchase with AMOXYCILLIN 500 (test): 10 + 1 strips shows "= 150 + 15 pcs" and ₹360.00; switching to pcs gives ₹24.00. Not saved.
- Found and fixed on the way: the error message trimmed "10" to "1" (trailing zeros cut from a whole number).
- Diagram: no new service, store or call path (a column only), so unchanged. Decision #111. Next: G5d (counter in strips or tablets).

## 2026-12-05 — 12G step G5b built: prices per pack (after a change of design)

- Owner answered the G5 questions (exact share for loose tablets; counter starts in strips). A first part, G5a, kept per-tablet prices to 6 decimals (a3a066d). The owner asked for a standard solution and to check it on the internet: SAP (price unit), Tally (rate per unit), Odoo (more price decimals, the G5a way), Indian pharmacy apps, DPCO 2013 para 29 (no loose sale above the pro-rata price) and the GST e-invoice schema. Agreed: keep each price with the pack it is for and round loose lines down. G5a was undone (a6cf1b7, a90daa8; migration rolled back).
- Built: migration `2026_12_05_000300` (`products.prices_per_pack`, generated `products.price_per`, `rate_per` on sale, document, purchase and return lines, index on `product_stocks.product_id`, trigger `products_pack_locked`); `App\Support\Money\LineAmount` and `lineAmount()` in `decimal.ts`; both calculators take `rate_per`; bills, documents and challan bills keep it; purchases take it from the product and post the purchase price per pack; costs, opening stock, counts, processing weights and the stock value report work per tablet; product form "Prices are for", "per strip" labels, lock once stocked; billing lookup, offline catalogue and purchase lookup carry `price_per` / `price_unit`; counter, office and purchase forms show "/ strip"; Tamil texts.
- Tests: `PackPricesTest` (7: form and database rule, purchase per strip with cost per tablet, 15 tablets = ₹50.00 and 5 = ₹16.66, MRP cap, lookups, quotation, lock, stock value), JS `decimal.test.ts`, pack cases in the calculator fixture (only additions). 319 PHP and 307 Vitest; phpstan, pint, types, lint and build pass.
- Browser check (Murugan Stores owner): made AMOXYCILLIN 500 (test) with prices per strip (stays in the local data), list shows "per strip", edit page at phone width in Tamil, counter (with the left-over Test counter's cookie) shows 5 pcs at ₹50.00 / strip = ₹16.66; the bill was cleared, not saved. Found and fixed: the profit line said "per pcs".
- Diagram: the "who may write what" card names the new lock (card not in the SVG, no rebuild); ARCHITECTURE updated. Decisions #108–110. Next: G5c (purchases in strips).

## 2026-12-05 — 12G step G2 built: what kind of medicine

- Owner said "continue".
- Built (e9ef487): migration `2026_12_05_000200` (`drug_schedule`, `manufacturer`, `composition`, `is_narcotic` on products and product_groups; schedule check; services can't have them; `products_take_group_fields` replaced so sizes take the four from their group); `App\Support\Catalogue\DrugDetails`; product and group controllers; search by composition in `Product::scopeSearch` and the offline catalogue; billing lookup and offline catalogue carry the details; product list badge and filter; importer columns and a template that shows them only to medicine businesses; shared `MedicineFields.vue`; Tamil texts.
- Tests: `MedicineDetailsTest` (6, including the database rule for sizes and services). 312 PHP and 302 Vitest; phpstan, pint, types, lint and build pass.
- Browser check (Murugan Stores owner): set Schedule H, maker and salt on Dolo 650 (test), list filter and badge, phone width in Tamil. Tried it on Chilli Powder first and cleared it again. The bill search by salt was checked by tests, not in the browser (this browser isn't a registered counter).
- Problems hit: a test counter key that wasn't a valid id broke every test's setup; phpstan wanted the SQL built from fixed text only (marked `literal-string`).
- Diagram: the "who may write what" card now names the medicine details among the fields the database copies to sizes (the card is not in the SVG, so no rebuild); ARCHITECTURE updated.
- Decisions #106–107. Next: G5 (buy by the strip, sell by the tablet).

## 2026-12-05 — 12G step G1 built: drug licence numbers

- Owner said "go ahead" after the second check of the plan.
- Built (10a9622): migration `2026_12_05_000100` (store licence number, valid-until date, pharmacist; `drug_licence_no` on customers and suppliers; `customer_drug_licence_no` on sales and sale documents; business type column widened, `medical_wholesale` added); `drugs` business feature; Bill settings section; party form field shown by feature (`MasterController::fieldsShown`); "D.L. No" on the three print templates; bill, document and purchase pages; dashboard reminder from 60 days before; Tamil texts.
- Tests: `DrugLicencesTest` (6). 306 PHP and 302 Vitest; phpstan, pint, types, lint and build pass.
- Browser check (Murugan Stores owner): saved the licence details, dashboard shows "Drug licence runs out soon · 15 Jan 2027", supplier form at phone width in Tamil. The details stay in the local data.
- Problems hit: port 8010 now serves another app on this Mac, so Kallaa ran on 8011; a left-over `public/hot` file made every page blank (deleted; it is ignored by git).
- Noticed, not changed: some party form labels (Mobile, Email, Address, City, PIN code) show in English on the Tamil page.
- No change to services, stores or call paths, so the system diagram stands.
- Decisions #103–105. Next: G2.

## 2026-12-05 — 12G proposal checked a second time

- Owner asked to verify the plan again before starting: government rules, GST rules, competitors, the internet.
- Government: Rule 65 matches in a second copy; 2026 changes (Schedule K syrups, drafts on CCTV and advertising, a planned reporting portal) do not change the plan.
- GST: read CBIC Circular 72/46/2018-GST (expired medicines back to the supplier); medicine rates since 22 Sep 2025 are nil / 5% / 18%, already in the rate list.
- Competitors (Marg, Gofrugal, eVitalRx, Vyapar): all do G1–G4; all also search by salt and sell loose tablets from a strip.
- Checked in the code: a product's second unit is only shown on the product form, never used by purchases or bills; the GSTR-3B worksheet does not count write-offs; a purchase return is per purchase.
- PLAN.md updated: corrections to G1–G4 (licence expiry date, composition, narcotic tick and register, Schedule C buyer details, Schedule X prescription number) and new steps G5–G7. Still plan only.
- No code changed.

## 2026-12-05 — 12G proposal: medical store rules (plan only)

- Owner said "continue"; all agreed Phase 12 work was done and everything else waits on the owner, so asked what next. Owner chose medical store legal needs (the open question from the Phase 12 proposal).
- Read Rule 65 of the Drugs and Cosmetics Rules, 1945 (indiankanoon.org reproduction) and compared it with the code: bills lack the drug licence number; products have no schedule or maker; no doctor / patient details; no H1 or X register; parties have no drug licence number.
- Wrote the 12G proposal in PLAN.md (G1 licence numbers, G2 schedule and maker, G3 prescription on the bill incl. offline, G4 registers). Owner's answers: prescription details required for H, H1 and X; add a Medicine wholesale / distributor business type. Owner said plan only for now.
- Not checked: state rules, NDPS registers, recent amendments. A pharmacist should confirm.
- No code changed; check results from the 12E build stand.

## 2026-12-03 — Owner confirmed Phase 12E locally

- Owner checked Phase 12E on the local server and said "12E check done, looks fine". Status updated in PROGRESS and PLAN; nothing deployed.
- The local server stopped once during the check (stopped from outside the app, cause unknown) and was restarted on port 8010.
- Owner asked how to add sizes of one product (chilli powder 50 g / 100 g); pointed to Products → New product with sizes (Phase 12F) and the SAKTHI CHILLI POWDER example in SK Group.
- No code changed; check results from the 12E build stand.

## 2026-12-03 — Phase 12E finished: screens, Expiry page, browser check

- Owner said "continue 12E". Built and committed, one step at a time with all checks green:
    - 437b8d3: purchase form opens batch / expiry columns by itself for batch products and marks them required; the refusal lands on the line's field; lookup sends `track_batches`.
    - 1e262ea: `SoldBatches` reads which batches a line went out of; bill page, thermal / A4 prints, challan page and print show batch and expiry. Returns share the challan-line rule.
    - f80983c: Stock → Expiry (days left, value, expired / 30 / 60 / 90), `BatchCorrection` + `stock_batch_changes` (migration `000500`, RLS, append-only, isolation test), dashboard "Expired / expiring in 30 days", nav item behind `batches`.
    - 853de14: counts and wastage list one line per batch (`Batches::onHand`, `product-lookup?batches=1`), "Write off" from the Expiry page, opening stock with batch / expiry / MRP and "Another batch", saved counts and transfers show their batches.
    - fcad76e: office invoice / quotation / order / challan form caps rates like the counter. **Gap found and fixed:** a bill made from a challan was never checked against any batch MRP; now its expected rate and check come from the challan's batches (fail-before verified).
    - 59a2d01: browser-check fixes. **Pre-existing bug fixed:** "Save & enter another" on purchases kept the saved lines on the form (same page stays mounted), so they could be bought twice. Error said once; placeholder case; Expiry cards side by side on phones.
    - ecffccb: diagram (ledger box "StockLedger by batch", arrow carries batches, cards), moved citations, re-pinned.
- Browser check as the Murugan Stores owner, set to Medical store: product switch on by default, purchases B1 (expired) / B2 / B3, Expiry page desktop + phone + Tamil, MRP correction, write-off form, counter bill of 6 split 4 + 2 at the corrected MRP, bill page and prints, opening stock, dashboard. Test data left in place (local-dev).
- Also fixed: a doc comment in `SaleService` sat above the wrong method.
- Checks: 300 PHP tests, 302 Vitest, phpstan 0, pint, types, lint, build.
- Decisions #100–102.

## 2026-12-03 — Phase 12E started: stock per batch (paused mid-phase)

- Owner said "go ahead with 12E"; ease-of-use rule: the batch with the nearest expiry is picked by itself.
- Built and committed (eeba569): migration `000400` (`products.track_batches`, `stock_batches` with a "no batch" row per product and store, store RLS, no delete; `stock_transfer_batches`; `stock_movements.batch_id` / `source_line_id`; `stock_adjustment_items.batch_id`; trigger that a batch product's movement names its batch; deferred trigger that batches add up to stock). `StockLedger::moveAll()` with first expiry first, expired batches skipped, negatives only on the "no batch" row. Purchases need batch + expiry (same batch number with another expiry refused); purchase cancel / return, sale and challan out and cancel, sale return (back into the batches sold from), transfers (batches carried with the same expiry and MRP), counts and wastage by batch, opening stock by batch. Bills never above the batch MRP (`BatchMrpCap`; the line keeps the batch's MRP). Product / group switch with `BatchTracking` (stock on hand becomes "no batch" stock; switching off refused while a batch has stock). Medical stores get the `batches` feature. Decisions #95–99.
- Committed (263ba8b): billing lookup, tiles and offline catalogue carry sellable batches; `lib/batches.ts` (`coverMrp`, `nextBatch`, `capBatchRates`, `expiryText`) with 6 Vitest; POS rate follows the batch MRP, line shows batch and expiry; product and group forms show "Keep batch and expiry".
- Tests: `BatchesTest` (11). Checked fail-before: with the batch update removed from the ledger, 10 of 11 fail. 297 PHP and 300 Vitest; all six checks pass.
- Problems hit: the add-up trigger is deferred and tests never commit, so it never ran; each batch test now ends with `SET CONSTRAINTS ALL IMMEDIATE`. A factory product had `allow_negative_stock` null (now cast). Test lookups by `latest()` under a frozen clock picked the wrong transfer.
- Left: purchase form fields, batch on bill and prints, Stock > Expiry page and dashboard alert, batch pickers on count / wastage / opening / transfer pages, document form rate cap, browser check, diagram, PLAN / local-dev. List in PROGRESS "Handoff notes (Phase 12E)".

## 2026-12-03 — Phase 12F built: products with sizes

- Owner asked how to handle one item in several sizes (chilli powder 50 g / 100 g / 1 kg; tablets 500 mg / 650 mg) without duplication, asked for the right solution and no patch-work, then "add it to the plan and go ahead". Checked the proposal against the code (81 files, 13 tables point at a product) and against ERPNext / Odoo / Shopify; two corrections made before building: GST rate and HSN stay per size, and the shared fields are kept by the database, not by app code.
- Built: `product_groups` (account RLS), `products.group_id` + option values, triggers `products_group_fields` and `product_groups_push_down`, unique size per group (migration `000300`); `ProductGroup`, `ProductGroups` service, `ProductGroupController`, page `products/Group.vue`, size banner and "Add sizes" on the product page, "All sizes" in the list; billing lookup and offline catalogue carry the group; `lib/sizes.ts` groups search results and tiles; item sales "add up the sizes"; import `group` / `size` columns. Tamil texts. Decisions #91–94.
- Tests: `ProductSizesTest` (11, including the database rule, isolation and import), `sizes.test.ts` (3). 286 PHP and 294 Vitest in all; all six checks pass.
- Problems hit: a test helper named `size()` clashed with PHPUnit's final method; the first test bills had no stock; in the browser, saving failed because number inputs give numbers (the save code now accepts any value); the stored word "Size" showed in English on the Tamil page (now translated where shown); the "switch them off" hint on deleting a group was wrong (switched-off sizes still count) and was removed.
- Browser check (SK Group owner, port 8010): made SAKTHI CHILLI POWDER (50 g, 100 g, 1 kg) with "same GST and HSN for all", saved a price change, billing search with one row and size buttons, arrow + Enter added 100 g (not saved), tiles at phone width in Tamil, a size's own page, report option. The group stays in the local data.
- Diagram: rule for sizes added, citations moved; re-pinned to fdde58a.

## 2026-12-03 — Phase 12D built: sale returns and purchase returns

- Owner said "go ahead with 12D".
- Settled the open question: the money from a return comes off what is still owed on the bill first; the rest is paid back by a chosen method (DECISIONS #87).
- Built: `sale_returns` / `sale_return_items`, `purchase_returns` / `purchase_return_items` (store RLS, no DELETE), `sales/purchases.returned_amount`, `einvoices.sale_return_id` (migration `000200`); `LineShare`, `SaleReturnService`, `PurchaseReturnService`, `SaleReturnController`, `PurchaseReturnController`, pages `sales/Return`, `purchases/Return`, shared `ReturnItemsForm.vue`, A4 credit / debit note print. Due queries everywhere subtract `returned_amount`. GSTR-1 (cdnr, b2cs, hsn, table 13), CMP-08, ITC books, reports (`Report::saleLines`, sales summary, registers, profit), day closing and e-invoices (CRN per return) count returns. Cancelling a bill / purchase with returns, or a receipt whose bill had a refund, is blocked. Tamil texts. Decisions #86–90.
- Tests: `ReturnsTest` (7 PHP tests, including isolation and no-delete), `returns.test.ts` (8 Vitest). 275 PHP and 291 Vitest in all; all six checks pass.
- Problems hit: an empty refund method reached the database as an invalid uuid (now a form error); a Blade variable clashed with a data key; a test ordered rows by `created_at` under a frozen clock (now by number); tinker as the owner role saw no rows because of FORCE RLS (use `runAsSystem`).
- Browser check (SK Group owner, SK Supermarket): returned 1 oil from SK1A/2627/0010 → credit note SK10/2627/C0001, ₹195 cash back, practice CRN e-invoice; phone width in Tamil: 2 oil back to the supplier from purchase SK10/2627/0001 → debit note SK10/2627/P0001, ₹362 off the due. Both prints checked. Returns are final, so both stay in the local data.
- Diagram: billing box "bills, quotes, returns" (SaleReturnService), back office cites PurchaseReturnService, store arrows mention returns; re-pinned to e0593d3.

## 2026-12-03 — Phase 12C built: office invoice, quotation, sales order, delivery challan

- Owner said "continue" in a new chat after 12B; taken as the go-ahead for 12C (next in the agreed order).
- Built: `sale_documents` / `sale_document_items` (store RLS, no DELETE except lines of an open quotation or order), `SaleDocumentService` (create from scratch or from an earlier document, change open quotations / orders, cancel), `SaleService::createInOffice` (no counter, store's 0 series, part unpaid with a due date, from a challan without a second stock out), `SaleDocumentController`, pages `documents/Index`, `Form`, `Show`, `SellItemPicker`, A4 print, `documents.manage` ability, `documents` business feature, menu items, bills list / page / print showing office invoices, due dates and the source. Migration `000100` (2026-12-03). Tamil texts. Decisions #81–85.
- Answered the open question from the Phase 12 proposal: a delivery challan takes stock out; the bill from it must keep its items, quantities and customer.
- Tests: 7 new PHP tests (`SaleDocumentsTest`), 4 Vitest (`documents.test.ts`); two 12A tests updated (services now have the `documents` feature). 268 PHP and 283 Vitest in all; all six checks pass.
- Problems hit: `sales_mode_check` only allowed the counter screens (found by the tests; the migration now widens it and adds `sales_office_check`). The local database had run the first version of the migration and a rollback was not possible once a challan had moved stock, so the two constraint statements were applied to the local database by hand; `down()` now uses IF EXISTS. In the browser the "saved" pop-up covered the Save button (buttons moved to the left, as on the 12B price list page), the CGST/SGST note showed for a store without a GSTIN, and print column headings were left-aligned; all fixed.
- Browser check (SK Group owner, port 8010, account set to Wholesale for the check): quotation → challan → office invoice SK10/2627/0001 with "to be paid by", practice e-invoice registered, "Made from" link; SK Fresh challan refused for lack of stock; phone width, Tamil, A4 challan print. Afterwards the invoice, challan and both quotations were cancelled (stock and Lakshmi Mess's due back) and SK Group set back to "not answered".
- Diagram: billing box now "Billing + documents" (SaleService, SaleDocumentService, EinvoiceService); re-pinned to 85e4ce9.
- Left: owner check of 12A, 12B and 12C; then 12D (returns) when asked.

## 2026-12-02 — Phase 12B built: price lists

- Owner said "go ahead with 12B".
- Built: `price_lists` and `price_list_items` (account tables with RLS), a price list on the customer, the list's name on the bill. One rule on the server and the browser (fixed rate, else X% below the selling price, rounded half up to the paisa, else the selling price), checked by a shared fixture. Migration `000500`.
- Billing: the customer is now loaded (and locked) before the lines, so their rate is what a cashier must bill; offline bills accept that time's normal price (flagged) or that time's price under the list rule. Lists go into the offline catalogue; `GET billing/price-lists/{id}` for counters without one. The billing screen re-prices lines when the customer changes and shows "Wholesale prices".
- Back office: **Billing → Price lists** (list rule, per-item rates with MRP cap, search, "only items with their own rate"), Price list field on the customer form and column in the list. Tamil texts.
- Tests: 8 new PHP tests (`PriceListsTest`, `PriceListParityTest`), 16 Vitest (`priceList.test.ts`). 261 PHP and 279 Vitest in all; all six checks pass.
- Problem hit: a first version accepted any offline rate when the customer record had changed since the catalogue download, but a customer's "last changed" moves with every credit bill. Dropped: a rate from a list that changed while offline is held for a manager instead.
- Browser check (Murugan Stores owner, port 8010): list made, rates saved, customer put on it, bill line moved ₹46 → ₹44 with the label; phone width and Tamil. Fixed two layout problems the check found (pop-up over the Save button; save bar under the phone menu and over the sidebar). Test list, counter and customer setting removed afterwards.
- Left: owner check of 12A and 12B; then 12C when asked.
- Session ended here; the owner will continue in a new chat.

## 2026-12-02 — Phase 12A built: business type and service items

- Owner said "go ahead with 12A, keep your order".
- Checked the GST rules first: the official e-invoice schema makes `IsServc` mandatory and quantity / unit optional for services; SAP's GST compliance notes (secondary) report service lines in the GSTR-1 HSN summary with UQC "NA" and quantity 0.
- Built: `BusinessType` presets (features, default item type, units), owner page and one-time dashboard question, admin field, menu filtering by feature, Goods / Service on the product form, list and import, SAC rules, no stock for services (also a database check), `sale_items.is_service`, GSTR-1 and e-invoice handling, HSN/SAC labels, Tamil texts. Migration `000400`.
- Tests: 10 new PHP tests (`BusinessTypeAndServicesTest`), 3 Vitest (`navigation.test.ts`). 253 PHP and 263 Vitest tests in all; all six checks pass.
- Problems hit: product update is a POST route (form uploads); the test GSTIN must pass the check character for e-invoices; port 8000 was taken by another app, so the browser check ran on 8010.
- Browser check as the Murugan Stores owner: question on the dashboard, Services chosen, stock menus gone, service form (unit Job, SAC label, SAC check message), Service badge in the list, phone width, Tamil. Demo account reset to "not answered" and the test item removed afterwards.
- Left: owner check of 12A; then 12B (price lists) when asked.

## 2026-12-02 — Phase 12 proposal checked against the code

- Owner chose India only, wholesale and services first (medical store as an example), then asked to confirm the plan works before starting and to keep it easy to use. No app code written.
- Read the billing, product, stock, purchase, GST and offline code. All five steps are possible on the present core; three are large (office invoice and quotations, returns, batch and expiry). Findings and sizes are in PLAN "Phase 12 proposal".
- Main findings: services mostly work already through `track_stock`; bills can only be made at a counter and paid on the spot; only whole bills can be cancelled; batch and expiry are stored but stock is not kept per batch.
- Waiting for the owner's go-ahead and the order of steps.

## 2026-12-02 — Research: making Kallaa work for any kind of business

- Owner asked whether the invoicing can be made universal, and what existing systems get wrong. Research only: no code, no migrations, no phase started.
- Looked at review sites and vendor pages for Vyapar, myBillBook, TallyPrime, Zoho Books, Odoo, ERPNext and Petpooja. Findings were given to the owner in chat: generic apps are shallow and slow at the counter, ERPs need an implementer, single-trade apps stop at their trade.
- Proposed direction (not agreed yet): keep one core and add switchable capabilities chosen by a business-type preset (services, document chain, returns, batch + expiry, serial numbers, variants, price lists, custom fields, print templates). Restaurants (tables / KOT) and other countries are separate, larger steps.
- Today's gaps for other trades: one price and at most two units per product, no variants, no serial numbers, batch and expiry stored on purchases but not tracked in stock or sales, no quotation / order / challan, no sale returns, India GST only.
- Waiting for the owner: which trades come first, and whether it stays India-only.

## 2026-12-02 — Phase 10B built: e-invoices in practice mode

- Owner said "start 10B". Read the IRIS IRP public pages: sign-up as API Integrator, dummy GSTIN allowed on the sandbox, core APIs free, encrypted payloads, 6-hour token, IRN cancel until the end of the next day, error codes, production needs GST certificate + OTP + 1–4 Indian static IPs. Endpoint paths, headers and the encryption scheme are only inside the sandbox, so the real client was not written.
- Built: `einvoices` table (RLS, no delete), store e-invoice switch and legal name, INV-01 JSON builder with plain-language checks, queue-in-transaction / send-after flow with retry, cancel-or-credit-note rule, IRN + QR on printed bills and credit notes, bill-page panel, E-invoices page, GST filing warnings, practice provider, Tamil texts. 10 new tests (`EinvoiceTest`), 243 PHP tests in all.
- Browser check as the owner: switched e-invoicing on, billed Lakshmi Mess, saw the panel, the list and the printed IRN/QR. Demo customer Lakshmi Mess got a GSTIN and address.
- System diagram: billing box now covers e-invoices; re-pinned and rebuilt.
- All six checks pass. Left: owner check; IRIS sandbox sign-up by the owner; the real provider.
- End of session: owner asked to close the demo link; tunnel and local server stopped.

## 2026-12-02 — Phase 10A built: GST filing pack

- Owner said yes to all three choices (10A first, IRIS IRP for 10B, credit notes) and "go ahead with 10A".
- Built: GST settings per GSTIN, composition handling, credit notes for bills cancelled after their month, GSTR-1 builder with portal JSON and Excel workbook, checks before filing, GSTR-3B worksheet with credit set-off, CMP-08 figures, GSTR-2B upload and matching with purchases, "do not claim" mark, unpaid-180-days list, accountant pack, menu entry, Tamil texts. Two migrations. 15 new tests (`GstFilingTest`), 233 PHP tests in all.
- Problems hit: BSD `sed` has no `\b` (used perl); `wayfinder:generate` without `--with-form` broke type-check; new Inertia pages need a build before feature tests; a prop named `itc` hid the route helper of the same name.
- Browser check found a real bug: `SMT/2627/0412` did not match `SMT/2627/412` because punctuation was removed before the zeros. Fixed (zeros are dropped per number part first) and tested.
- Demo GSTINs had wrong check characters; seeders and the local rows were corrected.
- System diagram: "Reports + GST filing" box, re-pinned to the current commit, rebuilt and exported.
- Official GST pages (statute, notifications, advisories) would not open from here; only the composition bill wording was confirmed at source (DECISIONS #66).
- All six checks pass. Left: owner check; a real portal upload and a real GSTR-2B; Phase 10B.

## 2026-12-02 — Phase 10 started: GST rules and provider research

- Owner said "Start Phase 10", asked to follow official GST rules and to add features so owners can file GST and claim input credit easily.
- Looked up: e-invoice threshold (₹5 crore, Rule 48(4), Notification 10/2023-CT) and the 30-day reporting limit (₹10 crore and above); GSTR-1 Table 12 / 13 changes (May 2025); GSTR-3B sales tax locked to GSTR-1 from the July 2025 period (GSTN advisory 606); input credit limited to GSTR-2B (s.16(2)(aa)), 180-day payment rule (Rule 37), exempt-sales reversal (Rule 42); composition scheme (₹1.5 crore, CMP-08, GSTR-4). Most pages found were secondary; the primary text of each rule is to be read and cited in DECISIONS as that part is built.
- E-invoice providers: IRIS IRP (government-authorised portal) says its core APIs are free after sandbox testing; Adaequare publishes low per-IRN prices; ClearTax, Masters India and Cygnet publish none. Prices are unconfirmed.
- Checked the app's data: stores, customers and suppliers hold GSTIN and state code; products hold HSN and GST rate; purchases hold supplier invoice number, date and tax split. No composition setting and no credit notes yet.
- Proposed scope written into PLAN.md. No code. Waiting for the owner's choices.

## 2026-12-02 — Live demo link through a tunnel

- Owner asked whether the app can be shown live for free "like Vercel". Vercel does not fit (no proper PHP, no PostgreSQL); offered a tunnel from the Mac or a free cloud host. Owner chose the tunnel.
- Installed `cloudflared` (Homebrew). Added `config/trustedproxy.php` so the app trusts the tunnel's HTTPS header only when `TRUSTED_PROXIES` is set; noted it in `.env.example`; steps and cautions in local-dev.md.
- Checked through the public address: `/up` 200, login page assets and redirects are https, cookies are `secure`, `sw.js` served.
- Nothing deployed; the link lives only while the tunnel runs.

## 2026-12-01 — L1 and M8 settled, Phases 4–9 smoke-checked

- Owner confirmed L1 (passcode login = billing only). For M8 the owner asked what is right and how other apps do it: looked up IGST Act s.10(1)(a) / (ca), an advance ruling on ex-factory sales, and Vyapar / Tally / GoFrugal help pages. The built rule stands (DECISIONS #59); no code change. Open point for an accountant: a registered out-of-state buyer who collects at the counter.
- Ran all six checks (all pass) and opened every Phase 4–9 page over HTTP as manager (SKS1 / ravi), owner and platform admin, plus all 13 reports as screen, print and Excel: 118 requests, no errors. Read-only: nothing was saved.
- Owner: not starting Phase 10 yet.

## 2026-12-01 — System architecture diagram

- Drew a one-page system diagram with Archify from the code at `ddde8dd`: 21 boxes (people, browser, Laravel app, PostgreSQL, public disk), 27 labelled arrows, two boundaries. Every box cites files and line ranges; Archify verified all 55 against that commit.
- Source `docs/diagrams/kallaa-architecture.json` and exported `kallaa-architecture.svg` are in git; the interactive HTML and build receipts are ignored. Shown at the top of ARCHITECTURE.md and in docs/README.md. Rebuild steps are in ARCHITECTURE.md → System diagram.
- New rule in AGENTS.md: the diagram changes in the same commit as any service, store, boundary or call path.
- Problem: Archify refuses a repo with no `origin`. The JSON names a placeholder origin and the build checks sources against a throwaway clone. Replace it when the repo gets a real remote.
- Also ran Archify's code analysis once, outside the repo: it reads only the 54 TypeScript files (no PHP, no Vue). No cycles; three complexity notes (`receiptHtml` 31, `send` 19, `spread` 18). Nothing changed for it.
- Checks: docs only, so only `npm run check` was run (pass). No app code changed.

## 2026-11-30 — Audit L1–L21, docs and test gaps fixed

- Continued down the audit list after M19. One commit per finding (d68286e..e01207e), then docs (641f80d) and gap tests (63d320e). Each fix has a test that fails on the old code, or a browser check where layout was the issue.
- Security: a passcode session gets cashier abilities and its counter's store only (L1), plus a store-wide passcode limit. Bill links expire after 90 days and hide phone/staff (L2). Staff login always runs a hash check (L3). Counter sessions are bound to the device cookie and the approval time (L4). Store login codes are no longer in shared props (L14). The app refuses non-PostgreSQL connections (L17). `kallaa_app` can't DELETE money documents; restrictive RLS policies allow only draft purchases and receipt allocations (L18).
- Found while fixing L19: openspout's `Cell::fromValue` turns any string starting with "=" into a live formula, so a product name could run in an exported report. All export text is now written as string cells, and formula-like import cells are refused.
- Money / numbers: `BusinessTime::ZONE` and `BUSINESS_TIME_ZONE` make the FY and business dates IST everywhere (L6). Marked documents may use 17 characters (L7). Receipts and expenses are numbered by their own date (L20). `dec()` rounds floats once (L9). Stock screens validate `decimal:0,3` (L8). Inactive payment methods are refused for new money (L11).
- Offline: sync results echo the batch index (L12). The worker keeps the saved page across versions and prunes old build files (L13, `sw.test.ts` runs sw.js against a fake CacheStorage).
- Performance: review lists capped at 100 with totals; dashboard dues use partial indexes, checked to be used under RLS (L15). Translations are an Inertia once-prop (L16): in-app visits went from ~75 KB to 5–6 KB in Chrome.
- Docs: new [SIZING.md](SIZING.md); `stores.view-all` removed. False positive: SalesTrendChart's table is screen-reader only (L21).
- Checks: tests 218 passed, phpstan 0 errors, pint pass, types/lint pass, Vitest 260 passed, build pass.
- Left: owner to confirm M8 and L1 behaviour, then check Phases 4–9.

## 2026-11-30 — Audit M4–M19 fixed

- Owner said "continue" after M1–M3. One commit per finding, each with a test that fails on the old code (fix log in [AUDIT-2026-11-29.md](AUDIT-2026-11-29.md) §6).
- Money: browser maths now use exact decimals (`resources/js/lib/decimal.ts`) checked against the server through a shared fixture (M5); discount/charge spreading is one shared rule, `App\Support\Money\Spread` (M6); receipts can be cancelled and a customer's opening due counts as owed (M9, migration `001300`); closed days refuse supplier payments and receipts (M9/M10).
- Stock: every stock document locks its `product_stocks` rows in one order via `StockLedger::lock()` (M7, also L10).
- Offline: old prices count only within the counter's catalogue time (M4); two tabs can't take the same number (M13, `navigator.locks` + single IndexedDB transaction).
- Security: counter requests are rate-limited with one neutral message (M11); an admin-set password must be replaced (M12, migration `001400`, `EnsureOwnPassword`); self-delete removed (M18).
- Performance: hot-path indexes and `products.scale_key` (M14, migration `001500`). Found that trigram / `lower()` / `ltrim()` indexes are never used under RLS (non-leakproof functions); noted in ARCHITECTURE gotchas.
- Imports and exports: damaged files are a form error (M15); no temp file left per Excel export (M16); preview sent 200 rows at a time (M19, checked in Chrome with 450 rows).
- Tamil: 332 shop-facing strings added; `TamilCoverageTest` keeps it complete (M17).
- New: `npm test` (Vitest, 256 tests) added to the required checks. Migrations `001200`–`001500` ran locally as owner.
- Checks: tests 188 passed, phpstan 0 errors, pint pass, types/lint pass, Vitest 256 passed, build pass.
- Left: Low items L1–L21 and docs/hygiene items; owner to confirm the M8 IGST rule.

## 2026-11-29 — Audit M1–M3 fixed

- Owner asked to fix M1, M2 and M3. One commit each with a test (fix log in [AUDIT-2026-11-29.md](AUDIT-2026-11-29.md) §6).
- M1: sync holds bills when the licence is missing, paused, or ended more than 7 days ago. M2: re-sent held bills follow the manager's decision. M3: offline bills carry the maker's user id; new migration `001200` adds `sales.synced_by` (run as owner locally).
- M3 also closes a gap the audit didn't list: price checks on synced bills used the sending login's permissions, so a manager's login could approve a cashier's offline discount just by syncing it. They now use the maker's.
- Checks: tests 172 passed, phpstan 0 errors, pint pass, types/lint pass, build pass.
- Left: remaining Medium/Low audit items (M4 onwards).

## 2026-11-29 — Audit High findings H1–H7 fixed

- Owner asked to fix H1–H7 first. One commit per finding (see the fix log in [AUDIT-2026-11-29.md](AUDIT-2026-11-29.md) §6), each with tests; 7 new PHP tests.
- H2 and H5 were checked in headless Chrome (playwright-core from the npx cache with the installed Chrome, because the Playwright MCP browser was locked by another session). H4 was measured with a throwaway 20,000-product test (not committed).
- Checks: tests 169 passed, phpstan 0 errors, pint pass, types/lint pass, build pass. Service worker version is now `kallaa-v3`.
- Left: Medium/Low items from the audit (M1 licence status on sync, M2 discarded bills re-syncing and M3 outbox user are the closest follow-ups). No JS unit-test runner exists yet.

## 2026-11-29 — Full-codebase audit (read-only)

- Owner asked for a security / RLS / financial / offline / performance audit. No application code changed. Report: [AUDIT-2026-11-29.md](AUDIT-2026-11-29.md).
- Checks run: tests 162 passed, phpstan 0 errors, pint pass, types/lint pass, build pass; live DB roles, grants, RLS policies and FKs verified with psql.
- Result: no cross-tenant (Critical) finding. 7 High (offline number series can be bricked, SW cache + IndexedDB survive logout, day closing skips un-closed days, unbounded catalogue endpoint, POS bricked by bad localStorage, sync 500 on non-validation errors, import race), 19 Medium, 21 Low, docs gaps. Top 10 action plan in the report.
- Left: owner decides which fixes to make before Phase 10; the audit report's §5 is the suggested order.

## 2026-11-29 — Session wrap-up

- Phase 9 report sent to the owner. No code changes. Added handoff notes to PROGRESS.md (local data and browser state) for the next session.

## 2026-11-29 — Phase 9: offline billing built

- Owner sent "Start Phase 9". Commits: server side (`020321d`), device side + service worker + review page (`bf2b7f5`).
- Design: counters number offline bills from their own series; the server accepts-and-flags what already happened and holds only what needs a manager (decisions #47–53).
- Bugs found by tests: Eloquent `Collection::merge()` re-indexes (used `union()`); `now()` is immutable here (`CarbonInterface`); JSON test requests need `withCredentials()` to send cookies.
- Browser check (ravi, counter A): service worker active, billing page + 44 files cached; network off → reload still opens billing, two offline bills (oil by barcode, rice by scale label) numbered 0004 / 0005 with browser receipts; network on → both sent automatically; next online bill 0006. Held + flagged bills via the sync endpoint, review: accept shows the reason, discard with note, mark checked. Fixed: GST half rounding on the browser receipt (paise), "1 items", chip shows "Sending…".
- Checks: 162 tests, phpstan 0, pint, types, lint, build pass.

## 2026-11-29 — Phase 8: admin panel built

- Owner sent "Start Phase 8". Built the admin area, the audit log (migration `001000`), account suspension at login, and kept the platform admin out of shop pages. Commit `6dd43ed`.
- Route-model binding runs before route middleware, so `EnsurePlatformAdmin` was added to the priority list before `SubstituteBindings`; otherwise RLS hid `{account}` / `{store}` and admin pages 404'd.
- Browser check as admin@kallaa.test: password re-confirm, overview, created Lakshmi Traders (codes suggested from the name, owner + licence), renewed 6 months, changed counters, suspended and reactivated the account.
- Fixed from the click-through: saving licence settings after a renewal put the old expiry back (stale form) — the form now refreshes and the expiry is only sent when changed (test added); validation messages showed raw keys ("store.name"); "1 stores".
- Checks: 154 tests, phpstan 0, pint, types, lint, build pass.

## 2026-11-29 — Owner's combined-stores view checked

- Logged in as owner@sk.test: the dashboard lists both stores (SK Fresh current, SK Supermarket ₹804 today); stock valuation for SK Fresh alone ₹344.80, all stores ₹21,022.90 combined and split (same total); sales, purchase register and customer dues work with "All stores".
- Fixed: "Show each store separately" mixed the stores' rows when sorted by value; rows are now grouped per store, keeping the report's order inside each store. Test added (fails without the fix).

## 2026-11-29 — Phase 7: dashboard & reports built

- Owner sent "Start Phase 7". The docs never named HSBill's 13 reports, so a standard retail set was chosen (decision #35) for the owner to confirm.
- Commits: reports framework + 13 reports + Excel + print (`5f35630`), dashboard (`d95b7a5`).
- PDF is the browser's "Save as PDF" from a print page, because DomPDF can't shape Tamil (decision #36).
- phpstan requires raw SQL to be `literal-string`; report helpers are typed that way so no request value can reach SQL text.
- Browser check (manager ravi): item-wise sales with totals, GST print page, Excel download (valid .xlsx), dashboard at desktop and 390 px; fixed the phone layout (two KPI cards per row, chart drawn at the card's width with spaced date labels, tooltip kept inside the card).
- Checks: 147 tests, phpstan 0, pint, types, lint, build pass.
- Left: owner check of Phases 4–7 and of the report list; consolidated view click-through with an owner login.

## 2026-11-29 — Phase 6: cash & stock operations built

- Owner sent "Start Phase 6". Built in committed steps: database (`443c970`), expenses (`0b4ea77`), stock counts + wastage (`c60a6eb`), processing / yield (`6696987`), transfers (`252c7e0`), reorder (`9bacf7c`), day closing (`ff84341`).
- Found by a test: the two-store RLS policy let a receiving store insert a transfer "from" another store. Added a restrictive `sender_inserts` policy (`Rls::forTwoStoreTable`, migration `000910`).
- Browser check (manager ravi): wastage A0001 and category stock count A0002 saved and shown in movements with links; transfer T0001 to SK Fresh sent then cancelled (stock back); reorder lists low items; day closing preview matches the local bills, receipts and the cancelled purchase's ₹650 payment; all new pages return 200.
- Checks: 141 tests, phpstan 0, pint, types, lint, build pass.
- Left: owner check of Phases 4–6; receiving a transfer in the browser needs a SK Fresh login.

## 2026-11-29 — Phase 4 click-through, receipt numbering fix

- Browser check of Phase 4 (manager ravi): purchases list, post the draft with ₹500 paid (SK10/2627/0002), record ₹150 payment, cancel (stock removed, ₹650 stays as supplier credit), stock balance totals match every action, movements, opening stock (Curd 30 → value +₹840).
- Re-checked Receive with a part payment in the browser (₹150 of ₹454): works; the earlier miss was the test script not waiting for the dialog.
- Fixed: receipts and purchases could both be numbered `SK10/2627/0001` → receipts now `SK10/2627/R0001` (optional mark letter in `DocumentNumber`); local receipts renumbered. Stock movements showed raw `sale_cancel` → "Bill cancelled".
- Checks: 119 tests, phpstan 0, pint, types, lint, build pass. Commits `493e468` (track AGENTS/CLAUDE), `e20b0b3` (fixes).

## 2026-11-29 — First commits

- Owner asked to commit everything in batches and to commit regularly from now on. The folder already had `git init` (branch `main`, no commits, no remote).
- Six commits by area: scaffold/config, database, backend, UI, tests, docs. Checked first: `.env` and `.claude/` are ignored; only the documented local demo password is in the seeder.
- Rule changed in AGENTS.md / PLAN.md: commit regularly; push only when asked. `AGENTS.md` and `CLAUDE.md` were in `.gitignore` (Laravel Boost default); at the owner's request they are now tracked.

## 2026-11-29 — Phase 5: billing built

- Ran migration `000800`. Added models `Sale`, `SaleItem`, `SalePayment`, `Receipt`; `SaleCalculator`, `ScaleBarcode`, `UpiQr`, `SaleService`, `ReceiptService`; controllers `BillingController`, `SaleController`, `ReceiptController`, `BillSettingsController`; pages `billing/Pos`, `sales/Index`, `sales/Show`, `receipts/Index`, `store/BillSettings`; receipt Blade view; `lib/sale.ts`. Scale code field on the product form; scale codes on the demo kg items (seeder + local DB).
- New abilities `billing.change-price`, `billing.cancel`. Navigation: New bill, Bills, Receive payment, Bill settings; mobile tabs New bill / Bills.
- Fixes along the way: method name clash `BillingController::store()`; wayfinder must be generated `--with-form`; stale `public/hot` blanked pages; phpstan numeric-string fixes; phone layout (bill table overflow, Pay button under the tab bar); "Customer:Walk-in" spacing; cancelled bills showed "Fully paid"; "1 bills"; receipt header wrapping.
- Browser check (manager ravi, counter A registered): not-a-counter screen, barcode / `3*code` / scale label entry, cash with change (bill SK1A/2627/0001), credit bill for Lakshmi Mess (0002), Receive (receipt SK10/2627/0001), cancel 0001, thermal receipt, Expert mode with discounts, hold, Simple tiles at 390 px. Playwright's key/mouse input didn't reach the page, so actions were driven with in-page events.
- Checks: 118 tests, phpstan 0, pint, types, lint, build all pass.
- Left: owner check; returns/exchanges and opening balances later.

## 2026-11-29 — Phase 5 started; folder renamed

- Owner sent "Start Phase 5" (Phase 4 browser click-through still not done; owner chose to move on).
- Written so far: migration `2026_11_29_000800_create_sales_tables.php` (sales, sale_items, sale_payments, receipts with store RLS; `customers.due_amount`; `products.scale_code`; store bill settings: UPI ID, receipt width/footer, scale label format; `sale_cancel` movement type). Not migrated yet. Nothing else built.
- Planned design: billing only on an approved counter (bill series = counter code); bill id made in the browser so a double submit can't create two bills; price/discount changes need a new ability; stores without GSTIN issue a bill of supply; cancel reverses stock and customer due; Receive pays off the current store's credit bills oldest first; thermal/A4 receipt as a Blade view; signed public bill link for WhatsApp; UPI QR via bacon/bacon-qr-code (already installed).
- Project folder renamed `hsbill-replica` → `kallaa-billing` at the owner's request; Claude Code memory copied to the new project path; `public/storage` link recreated.

## 2026-11-29 — Session handover

- Session closed by the owner; work continues in a new chat. No code changes since the Phase 4 entry below.
- Start the next session by reading `docs/README.md` → `PROGRESS.md` → `PLAN.md`. First task: the Phase 4 browser click-through (PROGRESS.md "Next up").
- The local server (`php artisan serve`) may have been left running on port 8000; check it before starting another one.

## 2026-11-29 — Phase 4: purchases & stock core

- Added stock ledger, purchases (draft/post/cancel, payments), stock balance, movements and opening stock screens, product lookup, demo `StockSeeder`. See PROGRESS.md for the file list.
- Fixes along the way: form field `post` clashed with Inertia's `form.post()` (renamed `post_now`); save + post now run in one transaction so a failed post leaves no stray draft; purchases bound to the current store via `Purchase::resolveRouteBinding` and service guards; summary aggregate split from `products.*` select; decimals typed as `numeric-string` for phpstan (bcmath, PHP 8.4 `bcround`).
- Checks: 100 tests, phpstan 0, pint, types, lint, build all pass. DB re-seeded (`migrate:fresh --seed`), so counters must be registered again.
- Left: browser click-through of Phase 4 (usage limit reached before it).

## 2026-11-29 — Agent handover docs

- Added `docs/README.md`, `PLAN.md`, `PROGRESS.md`, `WORKLOG.md`, `ARCHITECTURE.md`, `DECISIONS.md`, and root `AGENTS.md` / `CLAUDE.md` so any coding agent can pick the project up.
- Rule added to `AGENTS.md`: update PROGRESS and WORKLOG at the end of every session, and PLAN / DECISIONS / ARCHITECTURE when those change.

## 2026-11-29 — Phase 4 requested, then paused

- Owner sent "Start Phase 4" and interrupted the run before any code was written. Waiting for their go-ahead.

## 2026-11-29 — Phase 3: masters

- Built masters tables (migration `000600`), system units seed (`000610`), Product / StoreProduct / PriceChange and the other master models, `AccountCodes`, `AccountDefaults`, `PriceHistory`, `ProductImporter`, `MasterResources`.
- Pages: `masters/Index` (generic), `products/Index`, `Form`, `BulkEdit`, `Import`.
- Fixes along the way: GST "40" was parsed as "4" (now `number_format` based; 40% slab added); masters page breadcrumbs use `setLayoutProps()`; import test failed because the Vue page did not exist (`ensure_pages_exist`); phpstan raw-SQL warnings fixed with the `SEARCH_SQL` constant.
- Checks: 85 tests, phpstan 0, pint, types, lint, build all pass. Browser: products list with SK Fresh store price ₹199, product edit with store card, units page, upload page.

## 2026-11-29 — Phase 2: auth, roles, devices, licences

- Store staff and passcode logins, counter registration/approval, staff page, licences, permissions config and Gates.
- Fixes: route model binding 404s (tenant middleware now runs before `SubstituteBindings`); toasts use `Inertia::flash`; Fortify 2FA lookup needed `TenantAwareTwoFactorLoginRequest`; password reset save ran under RLS and silently did nothing (now `runAsSystem`); email uniqueness across accounts (`UniqueLoginEmail` runs as system); bill numbers capped to 16 chars (prefix ≤ 3 + 1-char counter + FY `2627`).
- Browser: manager login SKS1/ravi, register counter, wrong passcode message, cashier login, cashier 403 on /staff, owner mobile login.

## 2026-11-29 — Phase 1: foundation

- Local PHP 8.4, PostgreSQL 17, Redis; DB roles and RLS; tenancy context; app shell; theme; i18n; numbering; seeders; isolation tests.
- Fix: seeding the platform admin needs `forceFill(['is_platform_admin' => true])`.

## 2026-11-29 — Research and planning

- Studied HSBill screens (owner signed in themselves; device limit respected), competitors, stacks and hosting.
- Decisions: Laravel + Vue + PostgreSQL, shared schema with RLS, independent shops and chains, Hostinger KVM 1, no data migration, GST e-invoice in scope, name "Kallaa Billing". Blueprint written to `docs/hsbill-blueprint.html`.
