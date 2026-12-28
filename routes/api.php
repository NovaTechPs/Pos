<?php

use App\Http\Controllers\Api\AccountNoteController;
use App\Http\Controllers\Api\AccountNoteEditController;
use App\Http\Controllers\Api\AppUpdateController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BranchController;
use App\Http\Controllers\Api\BranchSyncCatalogController;
use App\Http\Controllers\Api\BranchSyncOperationController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\CustomerOrderController;
use App\Http\Controllers\Api\CustomerVisitController;
use App\Http\Controllers\Api\DailySettlementController;
use App\Http\Controllers\Api\DeletedInvoiceController;
use App\Http\Controllers\Api\EmployeeApiController;
use App\Http\Controllers\Api\EmployeeTaskController;
use App\Http\Controllers\Api\ExchangeRateController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\OfferController;
use App\Http\Controllers\Api\PartyStatementController;
use App\Http\Controllers\Api\PayrollController;
use App\Http\Controllers\Api\PosController;
use App\Http\Controllers\Api\PosProductController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\PurchaseInvoiceController;
use App\Http\Controllers\Api\PurchaseReturnController;
use App\Http\Controllers\Api\ReportCenterController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\ReturnController;
use App\Http\Controllers\Api\SaleOperationController;
use App\Http\Controllers\Api\SalesInvoiceController;
use App\Http\Controllers\Api\ShiftController;
use App\Http\Controllers\Api\StockController;
use App\Http\Controllers\Api\StockCountController;
use App\Http\Controllers\Api\StockMovementController;
use App\Http\Controllers\Api\StockVoucherController;
use App\Http\Controllers\Api\ThemeController;
use App\Http\Controllers\Api\VoucherController;
use App\Http\Controllers\Api\VoucherEditController;
use App\Http\Controllers\Api\WholesaleWorkspaceController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Middleware\AddProductRanking;
use App\Http\Middleware\EnsureSaleIdempotency;
use App\Services\DeletedInvoiceBin;
use Illuminate\Support\Facades\Route;

// Each limit is named (throttle:max,minutes,name): unnamed limits share one counter per user or IP,
// so PIN lookups or attendance scans used up the update check and download.
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1,api-login')->name('api.login');

Route::middleware(['auth:sanctum', 'api.tenant'])->group(function (): void {
    Route::post('/logout', [AuthController::class, 'logout'])->name('api.logout');
    Route::get('/invoice-pin', [AuthController::class, 'invoicePin'])->middleware('throttle:60,1,invoice-pin');
    Route::get('/theme', [ThemeController::class, 'show'])->name('api.theme');
    Route::get('/app-update', [AppUpdateController::class, 'latest'])->middleware('throttle:30,1,app-update');
    Route::get('/app-update/download', [AppUpdateController::class, 'download'])->middleware('throttle:6,1,app-update-download');
    Route::get('/branches', [BranchController::class, 'index'])->middleware('can:branches.view');

    Route::get('/pos/invoices/recent', [PosController::class, 'recentInvoices'])->middleware('can:pos.invoice.search');
    Route::get('/pos/invoices', [PosController::class, 'invoice'])->middleware('can:pos.invoice.search');
    Route::patch('/pos/invoices/{order}/receipt', [WholesaleWorkspaceController::class, 'updateInvoiceReceipt'])->middleware('can:sales_invoices.edit');
    Route::delete('/pos/invoices/{order}', [PosController::class, 'deleteInvoice'])->middleware('can:sales_invoices.delete');
    Route::get('/pos/products', [PosController::class, 'index'])->middleware(['can:pos.view', AddProductRanking::class]);
    Route::post('/pos/products', [PosProductController::class, 'store'])->middleware(['can:pos.view', 'can:products.view', 'can:products.create', EnsureSaleIdempotency::class]);
    Route::get('/pos/products/{product}/movement', [SalesInvoiceController::class, 'movement'])->whereNumber('product');
    Route::get('/pos/products/{product}/edit', [PosProductController::class, 'edit'])->whereNumber('product')->middleware(['can:pos.view', 'can:products.edit']);
    Route::put('/pos/products/{product}', [PosProductController::class, 'update'])->whereNumber('product')->middleware(['can:pos.view', 'can:products.edit', EnsureSaleIdempotency::class]);
    Route::post('/pos/product-barcodes', [PosProductController::class, 'attach'])->middleware(['can:pos.view', 'can:products.barcode.manage', EnsureSaleIdempotency::class]);
    Route::get('/wholesale/parties', [WholesaleWorkspaceController::class, 'parties'])->middleware('can:wholesale_sales.view');
    Route::get('/wholesale/products', [WholesaleWorkspaceController::class, 'products'])->middleware(['can:wholesale_sales.view', AddProductRanking::class]);
    Route::post('/wholesale/orders', [WholesaleWorkspaceController::class, 'store'])->middleware(['can:wholesale_sales.create', EnsureSaleIdempotency::class]);
    Route::get('/wholesale/orders', [PosController::class, 'wholesaleOrders'])->middleware('can:wholesale_sales.view');
    Route::get('/wholesale/invoice', [WholesaleWorkspaceController::class, 'invoice'])->middleware('can:wholesale_sales.view');
    Route::patch('/wholesale/invoice/{order}/receipt', [WholesaleWorkspaceController::class, 'updateInvoiceReceipt']);
    Route::get('/wholesale/price-history', [WholesaleWorkspaceController::class, 'priceHistory'])->middleware('can:wholesale_sales.view');
    Route::get('/wholesale/receipts', [WholesaleWorkspaceController::class, 'receipts'])->middleware('can:accounting.receipt.view');
    Route::post('/wholesale/receipts', [WholesaleWorkspaceController::class, 'storeReceipt'])->middleware(['can:accounting.receipt.create', EnsureSaleIdempotency::class]);

    Route::get('/sales/orders', [PosController::class, 'salesOrders'])->middleware('can:sales_invoices.view');
    // The cashier app's «فاتورة مشتريات»: browse one invoice, or save a new or edited one.
    Route::get('/pos/purchases', [PurchaseInvoiceController::class, 'show'])->middleware('can:purchases.view');
    Route::post('/pos/purchases', [PurchaseInvoiceController::class, 'store'])->middleware(EnsureSaleIdempotency::class);
    Route::get('/pos/purchases/search', [PurchaseInvoiceController::class, 'search'])->middleware('can:purchases.view');
    Route::get('/pos/purchases/{purchase}/pdf', [PurchaseInvoiceController::class, 'pdf'])
        ->whereNumber('purchase')->middleware('can:purchases.view');
    Route::delete('/pos/purchases/{purchase}', [PurchaseInvoiceController::class, 'destroy'])
        ->whereNumber('purchase')->middleware('can:purchases.delete');
    Route::get('/pos/sales-invoices', [SalesInvoiceController::class, 'show'])->middleware('can:sales_invoices.view');
    Route::post('/pos/sales-invoices', [SalesInvoiceController::class, 'store'])->middleware(EnsureSaleIdempotency::class);
    Route::get('/pos/sales-invoices/search', [SalesInvoiceController::class, 'search'])->middleware('can:sales_invoices.view');
    Route::get('/pos/sales-invoices/setup', [SalesInvoiceController::class, 'setup'])->middleware('can:sales_invoices.view');
    Route::get('/pos/sales-invoices/deleted', [DeletedInvoiceController::class, 'sales'])->middleware('can:sales_invoices.create');
    Route::get('/pos/sales-invoices/deleted/{order}', [DeletedInvoiceController::class, 'sale'])
        ->whereNumber('order')->middleware('can:sales_invoices.create');
    Route::get('/deleted-invoices', [DeletedInvoiceController::class, 'index']);
    Route::get('/deleted-invoices/{kind}/{id}', [DeletedInvoiceController::class, 'show'])
        ->whereIn('kind', array_keys(DeletedInvoiceBin::KINDS))->whereNumber('id');
    Route::post('/deleted-invoices/{kind}/{id}', [DeletedInvoiceController::class, 'store'])
        ->whereIn('kind', array_keys(DeletedInvoiceBin::KINDS))->whereNumber('id')->middleware(EnsureSaleIdempotency::class);
    Route::get('/pos/sales-invoices/{order}/pdf', [SalesInvoiceController::class, 'pdf'])
        ->whereNumber('order')->middleware('can:sales_invoices.view');
    Route::post('/pos/sales-invoices/{order}/receipts', [SalesInvoiceController::class, 'settle'])->whereNumber('order')
        ->middleware(EnsureSaleIdempotency::class);
    Route::delete('/pos/sales-invoices/{order}', [SalesInvoiceController::class, 'destroy'])
        ->whereNumber('order')->middleware('can:sales_invoices.delete');
    Route::get('/pos/customer-orders', [CustomerOrderController::class, 'index'])->middleware('can:sales_invoices.view');
    Route::post('/pos/customer-orders', [CustomerOrderController::class, 'store'])
        ->middleware(['can:sales_invoices.create', EnsureSaleIdempotency::class]);
    Route::get('/pos/customer-orders/{order}', [CustomerOrderController::class, 'show'])
        ->whereNumber('order')->middleware('can:sales_invoices.view');
    Route::post('/pos/customer-orders/{order}/status', [CustomerOrderController::class, 'status'])
        ->whereNumber('order')->middleware(['can:sales_invoices.create', EnsureSaleIdempotency::class]);
    Route::post('/pos/orders', [PosController::class, 'storeOrder'])->middleware(['can:pos.sale.checkout', EnsureSaleIdempotency::class]);
    Route::get('/sale-operations/{operationUuid}', [SaleOperationController::class, 'show'])->whereUuid('operationUuid');
    Route::get('/pos/held', [PosController::class, 'held'])->middleware('can:pos.invoice.search');
    Route::post('/pos/held', [PosController::class, 'hold'])->middleware(['can:pos.invoice.hold', EnsureSaleIdempotency::class]);
    Route::delete('/pos/held/{order}', [PosController::class, 'deleteHeld'])->middleware('can:pos.invoice.hold');

    Route::get('/shifts/active', [ShiftController::class, 'active'])->middleware('can:pos.view');
    Route::post('/shifts/open', [ShiftController::class, 'open'])->middleware(['can:pos.shift.open', EnsureSaleIdempotency::class]);
    Route::post('/shifts/close', [ShiftController::class, 'close'])->middleware(['can:pos.shift.close', EnsureSaleIdempotency::class]);

    Route::get('/customer-visits', [CustomerVisitController::class, 'index'])->middleware('can:wholesale_sales.view');
    Route::post('/customer-visits', [CustomerVisitController::class, 'store'])->middleware('can:wholesale_sales.view');
    // One customer's visit by day, so a visit made without internet needs no number from the server first.
    Route::post('/customer-visits/record', [CustomerVisitController::class, 'record'])->middleware(['can:wholesale_sales.view', EnsureSaleIdempotency::class]);
    Route::patch('/customer-visits/{visit}', [CustomerVisitController::class, 'update'])->middleware('can:wholesale_sales.view');
    Route::delete('/customer-visits/{visit}', [CustomerVisitController::class, 'destroy'])->middleware('can:wholesale_sales.view');

    Route::get('/customers', [CustomerController::class, 'index'])->middleware('can:customers.view');
    Route::post('/customers', [CustomerController::class, 'store'])->middleware(['can:customers.create', EnsureSaleIdempotency::class]);
    Route::get('/suppliers', [CustomerController::class, 'suppliers'])->middleware('can:suppliers.view');
    Route::post('/suppliers', [CustomerController::class, 'storeSupplier'])->middleware(['can:suppliers.create', EnsureSaleIdempotency::class]);
    Route::get('/parties/{party}/statement', [PartyStatementController::class, 'show']);

    Route::get('/orders/invoice/{invoiceNumber}', [ReturnController::class, 'findInvoice'])->middleware('can:returns.view');
    Route::post('/orders/returns', [ReturnController::class, 'storeReturn'])->middleware(['can:returns.create', EnsureSaleIdempotency::class]);

    Route::get('/purchase-returns', [PurchaseReturnController::class, 'index'])->middleware('can:returns.view');
    Route::get('/purchase-returns/returnable', [PurchaseReturnController::class, 'returnable'])->middleware('can:returns.create');
    Route::post('/purchase-returns', [PurchaseReturnController::class, 'store'])->middleware(['can:returns.create', EnsureSaleIdempotency::class]);
    Route::put('/purchase-returns/{return}', [PurchaseReturnController::class, 'update'])->whereNumber('return')->middleware('can:returns.create');
    Route::delete('/purchase-returns/{return}', [PurchaseReturnController::class, 'destroy'])->whereNumber('return')->middleware('can:returns.create');

    Route::middleware('can:reports.daily_settlement')->group(function (): void {
        Route::get('/daily-settlement', [DailySettlementController::class, 'show']);
        Route::post('/daily-settlement', [DailySettlementController::class, 'store']);
    });
    Route::middleware('can:currency_rates.manage')->group(function (): void {
        Route::get('/exchange-rates', [ExchangeRateController::class, 'show']);
        Route::put('/exchange-rates', [ExchangeRateController::class, 'update']);
        Route::post('/exchange-rates/refresh', [ExchangeRateController::class, 'refresh'])->middleware('throttle:6,1,exchange-rates');
    });

    Route::get('/expenses', [ExpenseController::class, 'index'])->middleware('can:accounting.voucher.view');
    Route::post('/expenses', [ExpenseController::class, 'store'])->middleware(['can:accounting.voucher.create', EnsureSaleIdempotency::class]);
    Route::post('/vouchers/receipts', [VoucherController::class, 'storeReceipt'])->middleware(['can:accounting.receipt.create', EnsureSaleIdempotency::class]);
    Route::get('/vouchers', [VoucherController::class, 'index']);
    // A receipt or payment voucher opened from a report or statement, and changed there.
    Route::get('/vouchers/{voucher}', [VoucherEditController::class, 'show'])->whereNumber('voucher');
    Route::put('/vouchers/{voucher}', [VoucherEditController::class, 'update'])->whereNumber('voucher');
    Route::get('/account-notes', [AccountNoteController::class, 'index'])->middleware('can:accounting.notes.view');
    Route::post('/account-notes', [AccountNoteController::class, 'store'])->middleware(['can:accounting.notes.create', EnsureSaleIdempotency::class]);
    Route::delete('/account-notes/{note}', [AccountNoteController::class, 'destroy'])->whereNumber('note')->middleware('can:accounting.notes.delete');
    // A debit or credit note opened from a report or statement, and changed there.
    Route::get('/account-notes/parties', [AccountNoteEditController::class, 'parties']);
    Route::get('/account-notes/{note}', [AccountNoteEditController::class, 'show'])->whereNumber('note');
    Route::put('/account-notes/{note}', [AccountNoteEditController::class, 'update'])->whereNumber('note');
    Route::post('/vouchers/payments', [VoucherController::class, 'storePayment'])->middleware(['can:accounting.payments.create', EnsureSaleIdempotency::class]);

    Route::get('/stock/transfers', [StockController::class, 'transfers'])->middleware('can:stock_transfers.view');
    Route::post('/stock/transfers', [StockController::class, 'storeTransfer'])->middleware(['can:stock_transfers.create', EnsureSaleIdempotency::class]);
    Route::post('/stock/transfers/{transfer}/approve', [StockController::class, 'approveTransfer'])
        ->whereNumber('transfer')->middleware(['can:stock_transfers.edit', EnsureSaleIdempotency::class]);
    Route::post('/stock/transfers/{transfer}/cancel', [StockController::class, 'cancelTransfer'])
        ->whereNumber('transfer')->middleware(['can:stock_transfers.delete', EnsureSaleIdempotency::class]);

    Route::middleware('can:products.stock.adjust')->group(function (): void {
        Route::get('/stock/vouchers', [StockVoucherController::class, 'index']);
        Route::post('/stock/vouchers', [StockVoucherController::class, 'store'])->middleware(EnsureSaleIdempotency::class);
        Route::put('/stock/vouchers/{voucher}', [StockVoucherController::class, 'update'])->whereNumber('voucher')->middleware(EnsureSaleIdempotency::class);
        Route::delete('/stock/vouchers/{voucher}', [StockVoucherController::class, 'destroy'])->whereNumber('voucher')->middleware(EnsureSaleIdempotency::class);
        Route::get('/stock/counts', [StockCountController::class, 'index']);
        Route::post('/stock/counts', [StockCountController::class, 'store'])->middleware(EnsureSaleIdempotency::class);
        Route::get('/stock/counts/{count}', [StockCountController::class, 'show'])->whereNumber('count');
        Route::put('/stock/counts/{count}', [StockCountController::class, 'update'])->whereNumber('count')->middleware(EnsureSaleIdempotency::class);
        Route::post('/stock/counts/{count}/approve', [StockCountController::class, 'approve'])->whereNumber('count')->middleware(EnsureSaleIdempotency::class);
        Route::delete('/stock/counts/{count}', [StockCountController::class, 'destroy'])->whereNumber('count')->middleware(EnsureSaleIdempotency::class);
    });

    Route::get('/products', [ProductController::class, 'index'])->middleware('can:products.view');
    Route::delete('/products/{product}', [ProductController::class, 'destroy'])
        ->whereNumber('product')->middleware(['can:products.delete', EnsureSaleIdempotency::class]);
    Route::get('/stock/movements', [StockMovementController::class, 'index'])->middleware('can:products.view');
    // As on the web, whoever sets a branch's prices manages its offers.
    Route::get('/offers', [OfferController::class, 'index'])->middleware('can:products.view');
    Route::post('/offers', [OfferController::class, 'store'])->middleware(['can:products.view', EnsureSaleIdempotency::class]);
    Route::put('/offers/{offer}', [OfferController::class, 'update'])->whereNumber('offer')->middleware(['can:products.view', EnsureSaleIdempotency::class]);
    Route::delete('/offers/{offer}', [OfferController::class, 'destroy'])->whereNumber('offer')->middleware(['can:products.view', EnsureSaleIdempotency::class]);
    Route::get('/categories', [CategoryController::class, 'index'])->middleware('can:categories.view');
    Route::post('/categories', [CategoryController::class, 'store'])->middleware(['can:categories.create', EnsureSaleIdempotency::class]);
    Route::put('/categories/{category}', [CategoryController::class, 'update'])
        ->whereNumber('category')->middleware(['can:categories.edit', EnsureSaleIdempotency::class]);
    Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])
        ->whereNumber('category')->middleware(['can:categories.delete', EnsureSaleIdempotency::class]);

    Route::get('/reports/summary', [ReportController::class, 'summary'])->middleware('can:reports.analytics');
    Route::get('/reports', [ReportCenterController::class, 'index'])->middleware('can:reports.analytics');
    Route::get('/reports/parties', [ReportCenterController::class, 'parties'])->middleware('can:reports.analytics');
    Route::get('/reports/products', [ReportCenterController::class, 'products'])->middleware('can:reports.analytics');
    Route::get('/reports/statement/document', [ReportCenterController::class, 'statementDocument'])->middleware('can:reports.analytics');
    Route::get('/reports/{report}', [ReportCenterController::class, 'show'])->middleware('can:reports.analytics');

    Route::controller(EmployeeTaskController::class)->prefix('employee-tasks')->middleware('can:tasks.access')->group(function (): void {
        Route::get('/', 'index');
        Route::post('/{task}/status', 'status')->whereNumber('task')->middleware(EnsureSaleIdempotency::class);
        Route::post('/{task}/steps/{step}', 'step')->whereNumber(['task', 'step'])->middleware(EnsureSaleIdempotency::class);
        Route::middleware('can:tasks.manage')->group(function (): void {
            Route::post('/', 'store')->middleware(EnsureSaleIdempotency::class);
            Route::put('/{task}', 'update')->whereNumber('task');
            Route::delete('/{task}', 'destroy')->whereNumber('task');
            Route::get('/recurring', 'recurring');
            Route::post('/recurring', 'storeRecurring')->middleware(EnsureSaleIdempotency::class);
            Route::put('/recurring/{recurring}', 'updateRecurring')->whereNumber('recurring');
            Route::post('/recurring/{recurring}/active', 'activateRecurring')->whereNumber('recurring');
            Route::delete('/recurring/{recurring}', 'destroyRecurring')->whereNumber('recurring');
        });
    });

    Route::controller(PayrollController::class)->prefix('payroll')->middleware('can:payroll.view')->group(function (): void {
        Route::get('/employees', 'employees');
        Route::get('/ledger', 'ledger');
        Route::get('/periods', 'periods');
        Route::get('/periods/{period}', 'period')->whereNumber('period');
        Route::post('/periods', 'storePeriod')->middleware(['can:payroll.create', EnsureSaleIdempotency::class]);
        Route::post('/periods/{period}/calculate', 'calculate')->whereNumber('period')->middleware('can:payroll.edit');
        Route::post('/periods/{period}/approve', 'approve')->whereNumber('period')->middleware('can:payroll.edit');
        Route::post('/periods/{period}/payments', 'pay')->whereNumber('period')->middleware(['can:payroll.pay', EnsureSaleIdempotency::class]);
        Route::get('/adjustments', 'adjustments');
        Route::post('/adjustments', 'storeAdjustment')->middleware(['can:payroll.edit', EnsureSaleIdempotency::class]);
        Route::delete('/adjustments/{kind}/{id}', 'destroyAdjustment')->whereIn('kind', ['bonus', 'deduction'])->whereNumber('id')->middleware('can:payroll.edit');
        Route::get('/requests/{type}', 'requests')->whereIn('type', ['leave', 'departure']);
        Route::post('/requests/{type}', 'storeRequest')->whereIn('type', ['leave', 'departure'])->middleware(['can:payroll.edit', EnsureSaleIdempotency::class]);
        Route::post('/requests/{type}/{id}', 'review')->whereIn('type', ['leave', 'departure'])->whereNumber('id')->middleware('can:payroll.edit');
        Route::get('/casual-jobs', 'casualJobs');
        Route::post('/casual-jobs', 'storeCasualJob')->middleware(['can:payroll.pay', EnsureSaleIdempotency::class]);
        Route::delete('/casual-jobs/{job}', 'destroyCasualJob')->whereNumber('job')->middleware('can:payroll.edit');
    });

    Route::get('/employee/profile', [EmployeeApiController::class, 'profile']);
    Route::get('/employees', [EmployeeApiController::class, 'index'])->middleware('can:employees.view');
    Route::get('/employee/attendance', [EmployeeApiController::class, 'attendanceIndex'])->middleware('can:employees.view');
    Route::post('/employees', [EmployeeApiController::class, 'store'])->middleware(['can:employees.create', EnsureSaleIdempotency::class]);
    Route::patch('/employees/{employee}', [EmployeeApiController::class, 'update'])->middleware('can:employees.edit');
    Route::get('/employee/advances/requests', [EmployeeApiController::class, 'advanceRequests'])->middleware('can:employees.advances.view');
    Route::patch('/employee/advances/{advance}', [EmployeeApiController::class, 'updateAdvance'])->middleware(['can:employees.advances.manage', EnsureSaleIdempotency::class]);
    Route::post('/employee/advances/{advance}/pay', [EmployeeApiController::class, 'payAdvance'])->middleware(['can:employees.advances.manage', EnsureSaleIdempotency::class]);
    Route::post('/employee/attendance/clock', [EmployeeApiController::class, 'clock'])->middleware(EnsureSaleIdempotency::class);
    Route::post('/employee/attendance/scan', [EmployeeApiController::class, 'scanAttendance'])->middleware(['can:employees.view', 'throttle:30,1,attendance-scan']);
    Route::get('/employee/finances', [EmployeeApiController::class, 'finances']);
    Route::post('/employee/advances', [EmployeeApiController::class, 'requestAdvance'])->middleware(EnsureSaleIdempotency::class);
    Route::post('/employee/leaves', [EmployeeApiController::class, 'requestLeave'])->middleware(EnsureSaleIdempotency::class);
    Route::post('/employee/departures', [EmployeeApiController::class, 'requestDeparture']);
});

Route::middleware(['branch.sync', 'throttle:120,1,branch-sync-catalog'])
    ->get('/branch-sync/catalog', [BranchSyncCatalogController::class, 'index'])
    ->name('api.branch-sync.catalog');

Route::middleware(['branch.sync', 'throttle:240,1,branch-sync-pos-catalog'])
    ->get('/branch-sync/pos-catalog', [BranchSyncCatalogController::class, 'live'])
    ->name('api.branch-sync.pos-catalog');

Route::middleware(['branch.sync', 'throttle:120,1,branch-sync-operations'])
    ->post('/branch-sync/operations', [BranchSyncOperationController::class, 'store'])
    ->name('api.branch-sync.operations.store');

// Messages for the shared WaslaPOS Telegram bot (checked by its secret header).
Route::post('/telegram/webhook', TelegramWebhookController::class)->middleware('throttle:120,1,telegram-webhook')->name('telegram.webhook');
