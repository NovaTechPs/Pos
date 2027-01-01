<?php

use App\Http\Controllers\ReportPrintController;
use App\Http\Controllers\ShopInvoiceController;
use App\Http\Controllers\SystemErrorLogController;
use App\Http\Controllers\TakenBarcodesController;
use App\Http\Controllers\TenantBackupController;
use App\Http\Controllers\TenantDashboardController;
use App\Http\Controllers\TenantInvoicePdfController;
use App\Http\Middleware\BlockComingSoonPages;
use App\Http\Middleware\EnsureStoreCustomer;
use App\Services\OnlineShop;
use Illuminate\Support\Facades\Route;

// الصفحة الرئيسية
Route::view('/', 'welcome')->name('home');

// Standalone desktop mode: the store is created on the device, and its subscription is activated by code.
Route::livewire('/standalone/setup', 'pages::standalone.setup')->middleware('guest')->name('standalone.setup');
Route::livewire('/standalone/license', 'pages::standalone.license')->middleware('auth')->name('standalone.license');

// --------------------------------------------------------------------------
// مسارات لوحة تحكم الأدمن (Admin Routes)
// --------------------------------------------------------------------------
Route::middleware(['auth', 'verified', 'is_admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::view('/dashboard', 'pages.admin.dashboard')->name('dashboard');
        Route::get('/system-errors', SystemErrorLogController::class)
            ->middleware('throttle:30,1,system-errors')->name('system-errors');
        Route::livewire('/plan', 'pages::admin.plans')->name('plan');
        Route::livewire('/user', 'pages::admin.users')->name('user');
    });

// --------------------------------------------------------------------------
// مسارات المستخدم / المتجر (Tenant Routes)
// --------------------------------------------------------------------------
Route::middleware(['auth', 'verified', BlockComingSoonPages::class])
    ->prefix('dashboard')
    ->name('tenant.')
    ->group(function () {

        // Dashboard
        Route::get('/', TenantDashboardController::class)
            ->name('dashboard');

        // WaslaPOS Professional ERP Theme: the shared design system shown for review.
        Route::view('/style-guide', 'pages.tenant.style-guide')->name('style-guide');

        // Wasla UI: the proposed WaslaPOS identity and design system, shown for approval before it reaches the pages.
        Route::view('/design-system', 'pages.tenant.design-system')->name('design-system');

        // Branches / Employees / Roles / Customers
        Route::livewire('/branch', 'pages::tenant.branches.index')
            ->middleware('can:branches.view')
            ->name('branch');

        Route::livewire('/role', 'pages::tenant.roles.index')
            ->middleware('can:roles.view')
            ->name('role');

        Route::livewire('/employees', 'pages::tenant.employees.index')
            ->middleware('can:employees.view')
            ->name('employees');

        Route::livewire('/customer', 'pages::tenant.customers.index')
            ->middleware('can:customers.view')
            ->name('customer');

        // Categories / Products
        Route::livewire('/stock-movements', 'pages::tenant.stock-movements.index')
            ->middleware('can:products.view')->name('stock-movements');
        Route::livewire('/deleted-invoices', 'pages::tenant.deleted-invoices.index')
            ->name('deleted-invoices');
        Route::livewire('/stock-vouchers', 'pages::tenant.stock-vouchers.index')
            ->middleware('can:products.stock.adjust')->name('stock-vouchers');
        Route::livewire('/customer-visits', 'pages::tenant.customer-visits.index')
            ->middleware('can:customer_visits.manage')->name('customer-visits');
        Route::livewire('/stock-counts', 'pages::tenant.stock-counts.index')
            ->middleware('can:products.stock.adjust')->name('stock-counts');
        Route::livewire('/category', 'pages::tenant.categories.index')
            ->middleware('can:categories.view')
            ->name('category');

        Route::livewire('/product', 'pages::tenant.products.index')
            ->middleware('can:products.view')
            ->name('product');
        Route::get('/product/taken-barcodes', TakenBarcodesController::class)->name('product.taken-barcodes');

        Route::livewire('/offers', 'pages::tenant.offers.index')
            ->middleware('can:products.view')
            ->name('offers');

        Route::livewire('/barcode/printer', 'pages::tenant.products.printer')
            ->middleware('can:products.barcode.manage')
            ->name('barcode.printer');

        // POS
        Route::livewire('/pos', 'pages::tenant.pos.sales')
            ->middleware('can:pos.view')
            ->name('pos');

        // Desktop app: what was saved on the device and whether it reached the server.
        Route::livewire('/device-upload', 'pages::tenant.device-upload.index')
            ->middleware('can:pos.view')
            ->name('device-upload');

        // Sales
        Route::livewire('/sale-invoices', 'pages::tenant.sales.invoices')
            ->middleware('can:sales_invoices.view')
            ->name('sale-invoices');
        Route::get('/sale-invoices/{orderId}/pdf', [TenantInvoicePdfController::class, 'sales'])
            ->name('sale-invoices.pdf');

        // Wholesale
        Route::livewire('/wholesale-sales', 'pages::tenant.wholesale.sales')
            ->middleware('can:wholesale_sales.view')
            ->name('wholesale-sales');

        Route::livewire('/wholesale-invoices', 'pages::tenant.wholesale.invoices')
            ->middleware('can:van_sales.view')
            ->name('wholesale-invoices');

        Route::livewire('/stock-transfers', 'pages::tenant.stock-transfers.index')
            ->middleware('can:stock_transfers.view')
            ->name('tenant.stock-transfers');
        // Purchases
        Route::livewire('/purchase-invoices', 'pages::tenant.purchases.invoices')
            ->middleware('can:purchases.view')
            ->name('purchase-invoices');
        Route::get('/purchase-invoices/{purchaseId}/pdf', [TenantInvoicePdfController::class, 'purchase'])
            ->middleware('can:purchases.view')
            ->name('purchase-invoices.pdf');

        Route::get('/returns/{kind}/{returnId}/pdf', [TenantInvoicePdfController::class, 'returns'])
            ->middleware('can:returns.view')->whereIn('kind', ['sale', 'purchase'])->whereNumber('returnId')->name('returns.pdf');

        Route::livewire('/returns', 'pages::tenant.returns.index')
            ->middleware('can:returns.view')
            ->name('returns');

        Route::livewire('/sales-returns', 'pages::tenant.returns.index')
            ->middleware('can:returns.view')
            ->name('sales-returns');

        Route::livewire('/purchase-returns', 'pages::tenant.returns.index')
            ->middleware('can:returns.view')
            ->name('purchase-returns');

        // Online Store
        Route::livewire('/store/{slug}', 'pages::tenant.stores.index')
            ->middleware('can:store.view')
            ->name('store');

        // Orders staff take for a customer's next visit («الطلبيات»).
        Route::livewire('/sales-orders', 'pages::tenant.sales-orders.index')
            ->middleware('can:sales_invoices.view')
            ->name('sales-orders');
        Route::livewire('/sales-orders/create', 'pages::tenant.sales-orders.edit')
            ->middleware('can:sales_invoices.create')
            ->name('sales-orders.create');
        Route::livewire('/sales-orders/{order}/edit', 'pages::tenant.sales-orders.edit')
            ->whereNumber('order')
            ->middleware('can:sales_invoices.create')
            ->name('sales-orders.edit');
        // «عرض سعر»: an order's PDF, as the POS saves, downloads and sends it.
        Route::get('/sales-orders/{orderId}/pdf', [TenantInvoicePdfController::class, 'quote'])
            ->whereNumber('orderId')
            ->middleware('can:sales_invoices.view')
            ->name('sales-orders.pdf');

        Route::livewire('/customer-orders', 'pages::tenant.customer-orders.index')
            ->middleware('can:store.orders.view')
            ->name('customer-orders');

        Route::livewire('/online-orders', 'pages::tenant.stores.online')
            ->middleware('can:store.orders.view')
            ->name('online-orders');

        // Reports
        Route::livewire('/reports', 'pages::tenant.reports.center')
            ->middleware('can:reports.analytics')->name('reports');
        Route::livewire('/balance-check', 'pages::tenant.reports.balance-check')
            ->middleware('can:reports.analytics')->name('balance-check');
        Route::get('/reports/print', ReportPrintController::class)
            ->middleware('can:reports.analytics')->name('reports.print');
        Route::livewire('/analytics', 'pages::tenant.reports.analytics')
            ->middleware('can:reports.analytics')
            ->name('analytics');

        // Accounting
        Route::livewire('/daily-settlement', 'pages::tenant.accounting.daily-settlement')
            ->middleware('can:reports.daily_settlement')
            ->name('daily-settlement');
        Route::livewire('/payment', 'pages::tenant.accounting.payment')
            ->middleware('can:accounting.voucher.view')
            ->name('payment');

        Route::livewire('/exchange-rates', 'pages::tenant.accounting.exchange-rates')
            ->middleware('can:currency_rates.manage')
            ->name('currency-rates');
        Route::get('/vouchers/{type}/{paymentId}/pdf', [TenantInvoicePdfController::class, 'voucher'])
            ->whereIn('type', ['receipt', 'payment'])->whereNumber('paymentId')->name('vouchers.pdf');

        Route::livewire('/receipts', 'pages::tenant.accounting.receipts')
            ->middleware('can:accounting.receipt.view')
            ->name('receipts');

        Route::livewire('/account-notes', 'pages::tenant.accounting.notes')
            ->middleware('can:accounting.notes.view')
            ->name('account-notes');
        Route::get('/account-notes/{noteId}/pdf', [TenantInvoicePdfController::class, 'accountNote'])
            ->middleware('can:accounting.notes.view')->whereNumber('noteId')->name('account-notes.pdf');

        // System
        Route::livewire('/excel', 'pages::tenant.system.excel')
            ->middleware('can:excel.manage')
            ->name('excel');

        Route::get('/tenant-backups', [TenantBackupController::class, 'index'])->middleware('can:backup.view')->name('tenant-backups');
        Route::post('/tenant-backups/{tenant}/create', [TenantBackupController::class, 'create'])->middleware('throttle:5,1,tenant-backups-create')->name('tenant-backups.create');
        Route::get('/tenant-backups/{tenant}/download/{backup}', [TenantBackupController::class, 'download'])->whereUuid('backup')->name('tenant-backups.download');
        Route::post('/tenant-backups/{tenant}/preview', [TenantBackupController::class, 'preview'])->middleware('throttle:5,1,tenant-backups-preview')->name('tenant-backups.preview');
        Route::post('/tenant-backups/{tenant}/restore', [TenantBackupController::class, 'restore'])->middleware('throttle:2,1,tenant-backups-restore')->name('tenant-backups.restore');

        Route::livewire('/backup', 'pages::tenant.system.backup')
            ->middleware(['is_admin', 'can:backup.view'])
            ->name('backup');

        Route::livewire('/logs', 'pages::tenant.system.logs')
            ->middleware('can:logs.view')
            ->name('logs');
        Route::livewire('/payroll-manager', 'pages::tenant.hr.payroll-manager')
            ->middleware('can:payroll.view')
            ->name('payroll-manager');
        Route::livewire('/employee-tasks', 'pages::tenant.hr.tasks')
            ->middleware('can:tasks.access')
            ->name('employee-tasks');
    });
require __DIR__.'/settings.php';

// A store's public online shop, opened through a branch's domain name.
Route::prefix('shop/{shop}')->name('shop.')->group(function (): void {
    Route::livewire('/', 'pages::shop.index')->name('home');
    Route::livewire('/login', 'pages::shop.retail-login')->name('login');
    Route::livewire('/wholesale/login', 'pages::shop.login')->name('wholesale.login');
    Route::livewire('/my-account', 'pages::shop.retail-account')->middleware(EnsureStoreCustomer::class)->name('retail.account');
    Route::post('/retail/logout', function (string $shop) {
        $branch = app(OnlineShop::class)->branch($shop);
        if (app(OnlineShop::class)->storeCustomer($branch)) {
            auth('store_customer')->logout();
            request()->session()->forget('shop_cart.'.$branch->id);
            request()->session()->regenerate();
        }

        return redirect()->route('shop.home', ['shop' => $shop]);
    })->name('retail.logout');
    Route::livewire('/register', 'pages::shop.register')->name('register');
    Route::livewire('/track/{token}', 'pages::shop.track')->name('track');
    Route::livewire('/account', 'pages::shop.account')->middleware('shop.customer')->name('account');
    Route::get('/account/invoices/{order}/pdf', ShopInvoiceController::class)->middleware('shop.customer')->name('invoice.pdf');
    Route::post('/logout', function (string $shop) {
        auth('customer')->logout();
        request()->session()->regenerateToken();

        return redirect()->route('shop.home', ['shop' => $shop]);
    })->name('logout');
});
