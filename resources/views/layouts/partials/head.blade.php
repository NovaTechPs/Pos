<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover" />

@php
    $appName = config('app.name', 'WaslaPOS');
    $activeRouteName = request()->route()?->getName();
    $routeTitles = [
        'admin.dashboard' => ['ar' => 'لوحة الإدارة', 'en' => 'Admin Dashboard'],
        'admin.plan' => ['ar' => 'الخطط', 'en' => 'Plans'],
        'admin.user' => ['ar' => 'المستخدمون', 'en' => 'Users'],
        'admin.system-errors' => ['ar' => 'أخطاء النظام', 'en' => 'System Errors'],
        'appearance.edit' => ['ar' => 'المظهر', 'en' => 'Appearance'],
        'login' => ['ar' => 'تسجيل الدخول', 'en' => 'Login'],
        'password.request' => ['ar' => 'استعادة كلمة المرور', 'en' => 'Reset Password'],
        'profile.edit' => ['ar' => 'الملف الشخصي', 'en' => 'Profile'],
        'register' => ['ar' => 'إنشاء حساب', 'en' => 'Register'],
        'security.edit' => ['ar' => 'الأمان', 'en' => 'Security'],
        'store.settings' => ['ar' => 'إعدادات المتجر', 'en' => 'Store Settings'],
        'tenant.reports' => ['ar' => 'مركز التقارير', 'en' => 'Reports'],
        'tenant.reports.print' => ['ar' => 'طباعة التقرير', 'en' => 'Print Report'],
        'tenant.analytics' => ['ar' => 'التحليلات', 'en' => 'Analytics'],
        'tenant.backup' => ['ar' => 'النسخ الاحتياطي', 'en' => 'Backups'],
        'tenant.barcode.printer' => ['ar' => 'طباعة الباركود', 'en' => 'Barcode Printing'],
        'tenant.branch' => ['ar' => 'الفروع', 'en' => 'Branches'],
        'tenant.category' => ['ar' => 'التصنيفات', 'en' => 'Categories'],
        'tenant.customer' => ['ar' => 'الزبائن', 'en' => 'Customers'],
        'tenant.currency-rates' => ['ar' => 'أسعار الصرف', 'en' => 'Exchange Rates'],
        'tenant.daily-settlement' => ['ar' => 'التسوية اليومية', 'en' => 'Daily Settlement'],
        'tenant.dashboard' => ['ar' => 'لوحة التحكم', 'en' => 'Dashboard'],
        'tenant.employees' => ['ar' => 'الموظفون', 'en' => 'Employees'],
        'tenant.excel' => ['ar' => 'إدارة ملفات Excel', 'en' => 'Excel Tools'],
        'tenant.logs' => ['ar' => 'سجل النشاط', 'en' => 'Activity Log'],
        'tenant.online-orders' => ['ar' => 'الطلبات الإلكترونية', 'en' => 'Online Orders'],
        'tenant.payment' => ['ar' => 'سندات صرف', 'en' => 'Payments'],
        'tenant.payroll-manager' => ['ar' => 'مسير الرواتب', 'en' => 'Payroll'],
        'tenant.employee-tasks' => ['ar' => 'مهام الموظفين', 'en' => 'Employee Tasks'],
        'tenant.pos' => ['ar' => 'نقطة البيع', 'en' => 'Point of Sale'],
        'tenant.product' => ['ar' => 'المنتجات', 'en' => 'Products'],
        'tenant.returns' => ['ar' => 'المردودات', 'en' => 'Returns'],
        'tenant.sales-returns' => ['ar' => 'مردود المبيعات', 'en' => 'Sales Returns'],
        'tenant.purchase-returns' => ['ar' => 'مردود المشتريات', 'en' => 'Purchase Returns'],
        'tenant.purchase-invoices' => ['ar' => 'فواتير المشتريات', 'en' => 'Purchase Invoices'],
        'tenant.receipts' => ['ar' => 'سند دفع', 'en' => 'Payment Voucher'],
        'tenant.role' => ['ar' => 'الأدوار والصلاحيات', 'en' => 'Roles and Permissions'],
        'tenant.sale-invoices' => ['ar' => 'فواتير المبيعات', 'en' => 'Sales Invoices'],
        'tenant.sales-orders' => ['ar' => 'الطلبيات', 'en' => 'Customer Orders'],
        'tenant.sales-orders.create' => ['ar' => 'طلبية جديدة', 'en' => 'New Order'],
        'tenant.sales-orders.edit' => ['ar' => 'تعديل الطلبية', 'en' => 'Edit Order'],
        'tenant.store' => ['ar' => 'المتجر', 'en' => 'Store'],
        'tenant.tenant.stock-transfers' => ['ar' => 'تحويلات المخزون', 'en' => 'Stock Transfers'],
        'tenant.stock-movements' => ['ar' => 'حركات المخزون', 'en' => 'Stock Movements'],
        'tenant.wholesale-invoices' => ['ar' => 'فواتير الجملة', 'en' => 'Wholesale Invoices'],
        'tenant.wholesale-sales' => ['ar' => 'مبيعات الجملة', 'en' => 'Wholesale Sales'],
    ];
    $locale = app()->getLocale() === 'ar' ? 'ar' : 'en';
    $fallbackTitle = filled($activeRouteName)
        ? \Illuminate\Support\Str::headline(str_replace('.', ' ', preg_replace('/^(tenant|admin)\\./', '', $activeRouteName)))
        : $appName;
    $pageTitle = $routeTitles[$activeRouteName][$locale] ?? $title ?? $fallbackTitle;
    if ($activeRouteName === 'tenant.wholesale-sales' && str_contains((string) request()->userAgent(), 'Android')) {
        $pageTitle = $locale === 'ar' ? 'مبيعات' : 'Sales';
    }
@endphp

<title>{{ $pageTitle === $appName ? $appName : $pageTitle.' - '.$appName }}</title>
<script data-workspace-frame-bootstrap>
    if (window.self !== window.top) document.documentElement.setAttribute('data-workspace-frame', 'true');
</script>

<link rel="icon" href="{{ asset('favicon.ico') }}?v=waslapos-1" sizes="any">
<link rel="icon" href="{{ asset('favicon.svg') }}?v=waslapos-2" type="image/svg+xml">
<link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}?v=waslapos-1">

@include('layouts.partials.pwa')

@fonts

@vite(['resources/css/app.css', 'resources/js/app.js'])
@fluxAppearance
