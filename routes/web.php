<?php

use App\Http\Controllers\Admin\AccountController as AdminAccountController;
use App\Http\Controllers\Admin\OverviewController as AdminOverviewController;
use App\Http\Controllers\Admin\StoreController as AdminStoreController;
use App\Http\Controllers\Auth\OwnPasswordController;
use App\Http\Controllers\Auth\StoreLoginController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\BillSettingsController;
use App\Http\Controllers\BusinessTypeController;
use App\Http\Controllers\CounterController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DayClosingController;
use App\Http\Controllers\EinvoiceController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\GstController;
use App\Http\Controllers\MasterController;
use App\Http\Controllers\OfflineBillingController;
use App\Http\Controllers\PriceListController;
use App\Http\Controllers\ProcessingController;
use App\Http\Controllers\ProductBulkController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProductGroupController;
use App\Http\Controllers\ProductLookupController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\PurchaseReturnController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\ReorderController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\SaleDocumentController;
use App\Http\Controllers\SaleReturnController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\StockAdjustmentController;
use App\Http\Controllers\StockController;
use App\Http\Controllers\StockExpiryController;
use App\Http\Controllers\StockTransferController;
use App\Http\Controllers\SyncReviewController;
use App\Http\Controllers\WorkspaceController;
use App\Support\Masters\MasterResources;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard')->name('home');

Route::post('locale', [WorkspaceController::class, 'setLocale'])->name('locale.update');

// Bill link shared with the customer on WhatsApp (signed, no login).
Route::get('b/{sale}', [SaleController::class, 'public'])
    ->whereUuid('sale')
    ->middleware(['signed', 'throttle:60,1'])
    ->name('bills.public');

// Store-side logins (owners use Fortify's POST /login with email or mobile).
Route::middleware('guest')->group(function () {
    Route::post('login/staff', [StoreLoginController::class, 'staff'])->name('login.staff');
    Route::post('login/passcode', [StoreLoginController::class, 'passcode'])->name('login.passcode');
    Route::post('counter-requests', [StoreLoginController::class, 'requestCounter'])
        ->middleware('throttle:counter-requests')
        ->name('counter-requests.store');
});

// After Kallaa support set a password: choose your own before anything else (EnsureOwnPassword).
Route::middleware('auth')->group(function () {
    Route::get('own-password', [OwnPasswordController::class, 'edit'])->name('own-password.edit');
    Route::put('own-password', [OwnPasswordController::class, 'update'])->name('own-password.update');
});

// Platform admin area (accounts, stores, licences). Runs as system; asks for the password again.
Route::prefix('admin')->name('admin.')->middleware(['auth', 'platform.admin', RequirePassword::class])->group(function () {
    Route::get('/', AdminOverviewController::class)->name('dashboard');
    Route::get('accounts', [AdminAccountController::class, 'index'])->name('accounts.index');
    Route::get('accounts/create', [AdminAccountController::class, 'create'])->name('accounts.create');
    Route::post('accounts', [AdminAccountController::class, 'store'])->name('accounts.store');
    Route::get('accounts/{account}', [AdminAccountController::class, 'show'])->whereUuid('account')->name('accounts.show');
    Route::put('accounts/{account}', [AdminAccountController::class, 'update'])->whereUuid('account')->name('accounts.update');
    Route::post('accounts/{account}/status', [AdminAccountController::class, 'status'])->whereUuid('account')->name('accounts.status');
    Route::post('accounts/{account}/owners/{user}/password', [AdminAccountController::class, 'resetOwnerPassword'])->whereUuid('account')->whereNumber('user')->name('accounts.owners.password');
    Route::post('accounts/{account}/stores', [AdminStoreController::class, 'store'])->whereUuid('account')->name('accounts.stores.store');
    Route::get('stores/{store}', [AdminStoreController::class, 'show'])->whereUuid('store')->name('stores.show');
    Route::put('stores/{store}', [AdminStoreController::class, 'update'])->whereUuid('store')->name('stores.update');
    Route::post('stores/{store}/renew', [AdminStoreController::class, 'renew'])->whereUuid('store')->name('stores.renew');
    Route::put('stores/{store}/licence', [AdminStoreController::class, 'updateLicence'])->whereUuid('store')->name('stores.licence');
    Route::post('stores/{store}/devices/{device}/revoke', [AdminStoreController::class, 'revokeDevice'])->whereUuid('store')->whereUuid('device')->name('stores.devices.revoke');
});

Route::middleware(['auth', 'shop'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::inertia('licence-inactive', 'LicenceInactive')->name('licence.inactive');

    Route::post('stores/{store}/switch', [WorkspaceController::class, 'switchStore'])
        ->whereUuid('store')
        ->name('stores.switch');

    Route::middleware('can:staff.manage')->group(function () {
        Route::get('staff', [StaffController::class, 'index'])->name('staff.index');
        Route::post('staff', [StaffController::class, 'store'])->name('staff.store');
        Route::put('staff/{user}', [StaffController::class, 'update'])->name('staff.update');
    });

    Route::middleware('can:counters.manage')->group(function () {
        Route::get('counters', [CounterController::class, 'index'])->name('counters.index');
        Route::post('counters/this-browser', [CounterController::class, 'registerThisBrowser'])->name('counters.register-this-browser');
        Route::post('counters/{device}/approve', [CounterController::class, 'approve'])->whereUuid('device')->name('counters.approve');
        Route::put('counters/{device}', [CounterController::class, 'rename'])->whereUuid('device')->name('counters.rename');
        Route::delete('counters/{device}', [CounterController::class, 'destroy'])->whereUuid('device')->name('counters.destroy');
    });

    Route::middleware('can:masters.manage')->group(function () {
        Route::get('products', [ProductController::class, 'index'])->name('products.index');
        Route::get('products/create', [ProductController::class, 'create'])->name('products.create');
        Route::post('products', [ProductController::class, 'store'])->name('products.store');
        Route::get('products/bulk-edit', [ProductBulkController::class, 'edit'])->name('products.bulk-edit');
        Route::put('products/bulk-edit', [ProductBulkController::class, 'update'])->name('products.bulk-update');
        Route::get('products/import', [ProductBulkController::class, 'import'])->name('products.import');
        Route::get('products/import/template', [ProductBulkController::class, 'template'])->name('products.import-template');
        Route::post('products/import', [ProductBulkController::class, 'preview'])->name('products.import-preview');
        Route::post('products/import/{token}', [ProductBulkController::class, 'commit'])->where('token', '[A-Za-z0-9]{32}')->name('products.import-commit');
        Route::get('products/{product}/edit', [ProductController::class, 'edit'])->whereUuid('product')->name('products.edit');
        // POST so the form can carry an image file (multipart).
        Route::post('products/{product}', [ProductController::class, 'update'])->whereUuid('product')->name('products.update');
        Route::put('products/{product}/store-settings', [ProductController::class, 'updateStoreSettings'])->whereUuid('product')->name('products.store-settings');
        // Products with sizes (Phase 12F).
        Route::get('product-groups/create', [ProductGroupController::class, 'create'])->name('product-groups.create');
        Route::post('product-groups', [ProductGroupController::class, 'store'])->name('product-groups.store');
        Route::get('product-groups/{productGroup}/edit', [ProductGroupController::class, 'edit'])->whereUuid('productGroup')->name('product-groups.edit');
        // POST so the form can carry an image file (multipart).
        Route::post('product-groups/{productGroup}', [ProductGroupController::class, 'update'])->whereUuid('productGroup')->name('product-groups.update');
        Route::post('product-groups/{productGroup}/attach', [ProductGroupController::class, 'attach'])->whereUuid('productGroup')->name('product-groups.attach');
        Route::delete('product-groups/{productGroup}', [ProductGroupController::class, 'destroy'])->whereUuid('productGroup')->name('product-groups.destroy');
        Route::post('products/{product}/leave-group', [ProductGroupController::class, 'detach'])->whereUuid('product')->name('products.leave-group');

        $resources = implode('|', MasterResources::keys());
        Route::get('masters/{resource}', [MasterController::class, 'index'])->where('resource', $resources)->name('masters.index');
        Route::post('masters/{resource}', [MasterController::class, 'store'])->where('resource', $resources)->name('masters.store');
        Route::put('masters/{resource}/{id}', [MasterController::class, 'update'])->where('resource', $resources)->whereUuid('id')->name('masters.update');
        Route::delete('masters/{resource}/{id}', [MasterController::class, 'destroy'])->where('resource', $resources)->whereUuid('id')->name('masters.destroy');
        Route::post('masters/units/system/{systemUnit}', [MasterController::class, 'enableSystemUnit'])->whereNumber('systemUnit')->name('masters.units.enable-system');

        Route::get('price-lists', [PriceListController::class, 'index'])->name('price-lists.index');
        Route::post('price-lists', [PriceListController::class, 'store'])->name('price-lists.store');
        Route::get('price-lists/{priceList}', [PriceListController::class, 'show'])->whereUuid('priceList')->name('price-lists.show');
        Route::put('price-lists/{priceList}', [PriceListController::class, 'update'])->whereUuid('priceList')->name('price-lists.update');
        Route::delete('price-lists/{priceList}', [PriceListController::class, 'destroy'])->whereUuid('priceList')->name('price-lists.destroy');
        Route::put('price-lists/{priceList}/items', [PriceListController::class, 'saveItems'])->whereUuid('priceList')->name('price-lists.items');
    });

    Route::middleware('can:settings.store')->group(function () {
        Route::get('bill-settings', [BillSettingsController::class, 'edit'])->name('bill-settings.edit');
        Route::put('bill-settings', [BillSettingsController::class, 'update'])->name('bill-settings.update');
        Route::get('business-type', [BusinessTypeController::class, 'edit'])->name('business-type.edit');
        Route::put('business-type', [BusinessTypeController::class, 'update'])->name('business-type.update');
    });

    // Bills made offline are sent even if the licence ran out since: the sale already happened.
    // Bills dated after the licence ended are held for review instead.
    Route::post('billing/sync', [OfflineBillingController::class, 'sync'])->middleware(['can:billing.use', 'throttle:120,1'])->name('billing.sync');

    // Store work that needs a live licence (billing, stock, purchases).
    Route::middleware('licence.active')->group(function () {
        Route::middleware('can:billing.use')->group(function () {
            Route::get('billing', [BillingController::class, 'create'])->name('billing.create');
            Route::post('billing', [BillingController::class, 'store'])->name('billing.store');
            Route::get('billing/lookup', [BillingController::class, 'lookup'])->name('billing.lookup');
            Route::get('billing/catalogue', [OfflineBillingController::class, 'catalogue'])->name('billing.catalogue');
            Route::get('billing/customers', [BillingController::class, 'customers'])->name('billing.customers');
            Route::get('billing/price-lists/{priceList}', [BillingController::class, 'priceList'])->whereUuid('priceList')->name('billing.price-list');
            Route::get('billing/upi-qr', [BillingController::class, 'upiQr'])->name('billing.upi-qr');

            Route::get('sales', [SaleController::class, 'index'])->name('sales.index');
            Route::get('sales/{sale}', [SaleController::class, 'show'])->whereUuid('sale')->name('sales.show');
            Route::get('sales/{sale}/print', [SaleController::class, 'print'])->whereUuid('sale')->name('sales.print');
            Route::get('sales/{sale}/credit-note', [SaleController::class, 'creditNote'])->whereUuid('sale')->name('sales.credit-note');
            Route::post('sales/{sale}/cancel', [SaleController::class, 'cancel'])->whereUuid('sale')->middleware('can:billing.cancel')->name('sales.cancel');
            Route::middleware('can:billing.cancel')->group(function () {
                Route::get('sales/{sale}/return', [SaleReturnController::class, 'create'])->whereUuid('sale')->name('sales.return');
                Route::post('sales/{sale}/return', [SaleReturnController::class, 'store'])->whereUuid('sale')->name('sales.return.store');
            });
            Route::get('sale-returns/{saleReturn}/print', [SaleReturnController::class, 'print'])->whereUuid('saleReturn')->name('sale-returns.print');

            Route::get('receipts', [ReceiptController::class, 'index'])->name('receipts.index');
            Route::post('receipts', [ReceiptController::class, 'store'])->name('receipts.store');
            Route::post('receipts/{receipt}/cancel', [ReceiptController::class, 'cancel'])->whereUuid('receipt')->middleware('can:billing.cancel')->name('receipts.cancel');
        });

        // Office invoices, quotations, sales orders and delivery challans (Phase 12C).
        Route::middleware(['can:documents.manage', 'can:billing.use'])->group(function () {
            Route::get('invoices/create', [SaleDocumentController::class, 'createInvoice'])->name('invoices.create');
            Route::post('invoices', [SaleDocumentController::class, 'storeInvoice'])->name('invoices.store');
            Route::get('documents', [SaleDocumentController::class, 'index'])->name('documents.index');
            Route::get('documents/create', [SaleDocumentController::class, 'create'])->name('documents.create');
            Route::post('documents', [SaleDocumentController::class, 'store'])->name('documents.store');
            Route::get('documents/{document}', [SaleDocumentController::class, 'show'])->whereUuid('document')->name('documents.show');
            Route::get('documents/{document}/edit', [SaleDocumentController::class, 'edit'])->whereUuid('document')->name('documents.edit');
            Route::put('documents/{document}', [SaleDocumentController::class, 'update'])->whereUuid('document')->name('documents.update');
            Route::post('documents/{document}/cancel', [SaleDocumentController::class, 'cancel'])->whereUuid('document')->name('documents.cancel');
            Route::get('documents/{document}/print', [SaleDocumentController::class, 'print'])->whereUuid('document')->name('documents.print');
        });

        Route::middleware('can:cash.manage')->group(function () {
            Route::get('expenses', [ExpenseController::class, 'index'])->name('expenses.index');
            Route::post('expenses', [ExpenseController::class, 'store'])->name('expenses.store');
            Route::post('expenses/{expense}/cancel', [ExpenseController::class, 'cancel'])->whereUuid('expense')->name('expenses.cancel');

            Route::get('day-closing', [DayClosingController::class, 'index'])->name('day-closing.index');
            Route::post('day-closing', [DayClosingController::class, 'store'])->name('day-closing.store');
            Route::get('day-closing/{closing}', [DayClosingController::class, 'show'])->whereUuid('closing')->name('day-closing.show');
            Route::delete('day-closing/{closing}', [DayClosingController::class, 'destroy'])->whereUuid('closing')->name('day-closing.destroy');
        });

        Route::middleware('can:reports.view')->group(function () {
            Route::get('reports', [ReportController::class, 'index'])->name('reports.index');
            Route::get('reports/{report}', [ReportController::class, 'show'])->where('report', '[a-z0-9-]+')->name('reports.show');
            Route::get('reports/{report}/excel', [ReportController::class, 'excel'])->where('report', '[a-z0-9-]+')->name('reports.excel');
            Route::get('reports/{report}/print', [ReportController::class, 'print'])->where('report', '[a-z0-9-]+')->name('reports.print');
        });

        // GST filing help: figures for the returns, input credit matching, files for the portal.
        Route::middleware('can:reports.view')->group(function () {
            Route::get('gst', [GstController::class, 'index'])->name('gst.index');
            Route::get('gst/gstr1', [GstController::class, 'gstr1'])->name('gst.gstr1');
            Route::get('gst/input-credit', [GstController::class, 'itc'])->name('gst.itc');
            Route::get('gst/gstr1.json', [GstController::class, 'gstr1Json'])->name('gst.gstr1-json');
            Route::get('gst/excel', [GstController::class, 'excel'])->name('gst.excel');
            Route::get('gst/pack', [GstController::class, 'pack'])->name('gst.pack');

            Route::middleware('can:settings.store')->group(function () {
                Route::put('gst/setup', [GstController::class, 'updateSetup'])->name('gst.setup');
                Route::post('gst/input-credit/gstr2b', [GstController::class, 'upload2b'])->name('gst.gstr2b');
                Route::post('gst/input-credit/purchases/{purchase}', [GstController::class, 'setCredit'])->whereUuid('purchase')->name('gst.purchase-credit');
            });
        });

        Route::middleware('can:billing.review')->group(function () {
            Route::get('billing/review', [SyncReviewController::class, 'index'])->name('billing.review');
            Route::post('billing/review/held/{failure}/accept', [SyncReviewController::class, 'accept'])->whereUuid('failure')->name('billing.review.accept');
            Route::post('billing/review/held/{failure}/discard', [SyncReviewController::class, 'discard'])->whereUuid('failure')->name('billing.review.discard');
            Route::get('einvoices', [EinvoiceController::class, 'index'])->name('einvoices.index');
            Route::post('einvoices/send', [EinvoiceController::class, 'sendWaiting'])->name('einvoices.send-waiting');
            Route::post('einvoices/{einvoice}/send', [EinvoiceController::class, 'send'])->whereUuid('einvoice')->name('einvoices.send');
            Route::post('billing/review/bills/{sale}/checked', [SyncReviewController::class, 'checked'])->whereUuid('sale')->name('billing.review.checked');
        });

        Route::middleware('can:stock.manage')->group(function () {
            Route::get('product-lookup', ProductLookupController::class)->name('products.lookup');

            Route::get('stock', [StockController::class, 'index'])->name('stock.index');
            Route::get('stock/movements', [StockController::class, 'movements'])->name('stock.movements');
            Route::get('stock/expiry', [StockExpiryController::class, 'index'])->name('stock.expiry');
            Route::put('stock/batches/{batch}', [StockExpiryController::class, 'update'])->whereUuid('batch')->name('stock.batches.update');
            Route::get('stock/opening', [StockController::class, 'opening'])->name('stock.opening');
            Route::post('stock/opening', [StockController::class, 'storeOpening'])->name('stock.opening.store');
            Route::get('stock/adjustments', [StockAdjustmentController::class, 'index'])->name('stock.adjustments.index');
            Route::get('stock/adjustments/create', [StockAdjustmentController::class, 'create'])->name('stock.adjustments.create');
            Route::post('stock/adjustments', [StockAdjustmentController::class, 'store'])->name('stock.adjustments.store');
            Route::get('stock/adjustments/{adjustment}', [StockAdjustmentController::class, 'show'])->whereUuid('adjustment')->name('stock.adjustments.show');

            Route::get('processing', [ProcessingController::class, 'index'])->name('processing.index');
            Route::get('processing/create', [ProcessingController::class, 'create'])->name('processing.create');
            Route::post('processing', [ProcessingController::class, 'store'])->name('processing.store');
            Route::get('processing/{processing}', [ProcessingController::class, 'show'])->whereUuid('processing')->name('processing.show');

            Route::get('reorder', [ReorderController::class, 'index'])->name('reorder.index');
            Route::post('reorder/drafts', [ReorderController::class, 'drafts'])->name('reorder.drafts');

            Route::get('transfers', [StockTransferController::class, 'index'])->name('transfers.index');
            Route::get('transfers/create', [StockTransferController::class, 'create'])->name('transfers.create');
            Route::post('transfers', [StockTransferController::class, 'store'])->name('transfers.store');
            Route::get('transfers/{transfer}', [StockTransferController::class, 'show'])->whereUuid('transfer')->name('transfers.show');
            Route::post('transfers/{transfer}/receive', [StockTransferController::class, 'receive'])->whereUuid('transfer')->name('transfers.receive');
            Route::post('transfers/{transfer}/cancel', [StockTransferController::class, 'cancel'])->whereUuid('transfer')->name('transfers.cancel');

            Route::get('purchases', [PurchaseController::class, 'index'])->name('purchases.index');
            Route::get('purchases/create', [PurchaseController::class, 'create'])->name('purchases.create');
            Route::post('purchases', [PurchaseController::class, 'store'])->name('purchases.store');
            Route::get('purchases/{purchase}', [PurchaseController::class, 'show'])->whereUuid('purchase')->name('purchases.show');
            Route::get('purchases/{purchase}/edit', [PurchaseController::class, 'edit'])->whereUuid('purchase')->name('purchases.edit');
            Route::put('purchases/{purchase}', [PurchaseController::class, 'update'])->whereUuid('purchase')->name('purchases.update');
            Route::delete('purchases/{purchase}', [PurchaseController::class, 'destroy'])->whereUuid('purchase')->name('purchases.destroy');
            Route::post('purchases/{purchase}/cancel', [PurchaseController::class, 'cancel'])->whereUuid('purchase')->name('purchases.cancel');
            Route::post('purchases/{purchase}/payments', [PurchaseController::class, 'addPayment'])->whereUuid('purchase')->name('purchases.payments.store');
            Route::get('purchases/{purchase}/return', [PurchaseReturnController::class, 'create'])->whereUuid('purchase')->name('purchases.return');
            Route::post('purchases/{purchase}/return', [PurchaseReturnController::class, 'store'])->whereUuid('purchase')->name('purchases.return.store');
            Route::get('purchase-returns/{purchaseReturn}/print', [PurchaseReturnController::class, 'print'])->whereUuid('purchaseReturn')->name('purchase-returns.print');
        });
    });
});

require __DIR__.'/settings.php';
