<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\User;

/**
 * The store's main menu, shared by the side menu (phones and smaller screens) and the top bar
 * (computer screens), so both always list the same pages for the same permissions.
 */
class TenantNavigation
{
    private const COMING_SOON = 'Coming Soon';

    /**
     * Every group with its pages, before permissions are checked. Labels are translation keys.
     * Each page keeps its own tile colour (tone), so it looks the same whatever pages a role hides.
     *
     * @var list<array{label: string, icon: string, items: list<array{permission: string, route: string, label: string, icon: string, description: string, tone: string}>}>
     */
    private const GROUPS = [
        [
            'label' => 'Home',
            'icon' => 'squares-2x2',
            'items' => [
                ['permission' => 'dashboard.view', 'route' => 'tenant.dashboard', 'label' => 'Dashboard', 'icon' => 'squares-2x2', 'description' => 'ملخص اليوم', 'tone' => 'blue'],
                ['permission' => 'pos.view', 'route' => 'tenant.device-upload', 'label' => 'ترحيل العمليات', 'icon' => 'cloud-arrow-up', 'description' => 'رفع ما سُجل على الجهاز', 'tone' => 'teal'],
            ],
        ],
        [
            'label' => 'People and Access',
            'icon' => 'shield-check',
            'items' => [
                ['permission' => 'branches.view', 'route' => 'tenant.branch', 'label' => 'Branches', 'icon' => 'building-office-2', 'description' => 'فروع المتجر', 'tone' => 'blue'],
                ['permission' => 'roles.view', 'route' => 'tenant.role', 'label' => 'Roles', 'icon' => 'shield-check', 'description' => 'من يرى ماذا', 'tone' => 'violet'],
                ['permission' => 'employees.view', 'route' => 'tenant.employees', 'label' => 'Employees', 'icon' => 'user-group', 'description' => 'الحسابات والدوام', 'tone' => 'emerald'],
            ],
        ],
        [
            'label' => 'Customers and Suppliers',
            'icon' => 'users',
            'items' => [
                ['permission' => 'customers.view', 'route' => 'tenant.customer', 'label' => 'Customers', 'icon' => 'users', 'description' => 'الأرصدة وكشوف الحساب', 'tone' => 'blue'],
            ],
        ],
        [
            'label' => 'Inventory and Products',
            'icon' => 'cube',
            'items' => [
                ['permission' => 'categories.view', 'route' => 'tenant.category', 'label' => 'Categories', 'icon' => 'tag', 'description' => 'تقسيم الأصناف', 'tone' => 'blue'],
                ['permission' => 'products.view', 'route' => 'tenant.product', 'label' => 'Products', 'icon' => 'cube', 'description' => 'الأصناف والأسعار', 'tone' => 'violet'],
                ['permission' => 'products.view', 'route' => 'tenant.offers', 'label' => 'Offers', 'icon' => 'tag', 'description' => 'الخصومات والعروض', 'tone' => 'emerald'],
                ['permission' => 'products.barcode.manage', 'route' => 'tenant.barcode.printer', 'label' => 'Barcode Printer', 'icon' => 'printer', 'description' => 'ملصقات الأصناف', 'tone' => 'orange'],
                ['permission' => 'products.view', 'route' => 'tenant.stock-movements', 'label' => 'Stock Movements', 'icon' => 'arrows-right-left', 'description' => 'دخول وخروج كل صنف', 'tone' => 'sky'],
                ['permission' => 'products.stock.adjust', 'route' => 'tenant.stock-vouchers', 'label' => 'Stock In / Out Vouchers', 'icon' => 'document-plus', 'description' => 'إدخال وإخراج يدوي', 'tone' => 'rose'],
            ],
        ],
        [
            'label' => 'Invoices',
            'icon' => 'document-text',
            'items' => [
                ['permission' => 'pos.view', 'route' => 'tenant.pos', 'label' => 'POS', 'icon' => 'calculator', 'description' => 'البيع السريع', 'tone' => 'blue'],
                ['permission' => 'sales_invoices.view', 'route' => 'tenant.sale-invoices', 'label' => 'Sales Invoices', 'icon' => 'document-text', 'description' => 'فواتير الزبائن', 'tone' => 'violet'],
                ['permission' => 'sales_invoices.create', 'route' => 'tenant.sales-orders.create', 'label' => 'طلبية جديدة', 'icon' => 'clipboard-document-list', 'description' => 'طلب زبون للزيارة القادمة', 'tone' => 'teal'],
                ['permission' => 'sales_invoices.view', 'route' => 'tenant.sales-orders', 'label' => 'الطلبيات', 'icon' => 'queue-list', 'description' => 'بانتظار البضاعة والجاهزة', 'tone' => 'amber'],
                ['permission' => 'returns.view', 'route' => 'tenant.sales-returns', 'label' => 'Sales Returns', 'icon' => 'arrow-uturn-left', 'description' => 'إرجاع من الزبائن', 'tone' => 'emerald'],
                ['permission' => 'purchases.view', 'route' => 'tenant.purchase-invoices', 'label' => 'Purchase Invoices', 'icon' => 'arrow-down-tray', 'description' => 'فواتير الموردين', 'tone' => 'orange'],
                ['permission' => 'returns.view', 'route' => 'tenant.purchase-returns', 'label' => 'Purchase Returns', 'icon' => 'arrow-uturn-left', 'description' => 'إرجاع للموردين', 'tone' => 'sky'],
                ['permission' => 'sales_invoices.view', 'route' => 'tenant.deleted-invoices', 'label' => 'الفواتير المحذوفة', 'icon' => 'trash', 'description' => 'استرجاع أو نسخ فاتورة محذوفة', 'tone' => 'rose'],
                ['permission' => 'accounting.receipt.view', 'route' => 'tenant.receipts', 'label' => 'Receipts', 'icon' => 'receipt-percent', 'description' => 'القبض من الزبائن', 'tone' => 'amber'],
                ['permission' => 'accounting.voucher.view', 'route' => 'tenant.payment', 'label' => 'Vouchers', 'icon' => 'banknotes', 'description' => 'الدفع للموردين والمصاريف', 'tone' => 'teal'],
                ['permission' => 'accounting.notes.view', 'route' => 'tenant.account-notes', 'label' => 'إشعار دائن ومدين / Credit & Debit Notes', 'icon' => 'document-minus', 'description' => 'تسوية الحسابات بلا نقد', 'tone' => 'rose'],
            ],
        ],
        [
            'label' => 'Reports and Accounts',
            'icon' => 'chart-bar-square',
            'items' => [
                ['permission' => 'reports.analytics', 'route' => 'tenant.reports', 'label' => 'التقارير / Reports', 'icon' => 'chart-bar-square', 'description' => 'المبيعات والأرباح والكشوف', 'tone' => 'blue'],
                ['permission' => 'reports.analytics', 'route' => 'tenant.balance-check', 'label' => 'مطابقة الأرصدة', 'icon' => 'scale', 'description' => 'أرصدة لا تطابق كشف الحساب', 'tone' => 'amber'],
                ['permission' => 'reports.daily_settlement', 'route' => 'tenant.daily-settlement', 'label' => 'Daily Settlement', 'icon' => 'scale', 'description' => 'إغلاق الصندوق', 'tone' => 'violet'],
                ['permission' => 'currency_rates.manage', 'route' => 'tenant.currency-rates', 'label' => 'أسعار الصرف / Exchange Rates', 'icon' => 'currency-dollar', 'description' => 'الدولار والدينار', 'tone' => 'emerald'],
                ['permission' => 'payroll.view', 'route' => 'tenant.payroll-manager', 'label' => 'Payroll', 'icon' => 'banknotes', 'description' => 'رواتب الموظفين', 'tone' => 'orange'],
                ['permission' => 'tasks.access', 'route' => 'tenant.employee-tasks', 'label' => 'Employee Tasks', 'icon' => 'clipboard-document-check', 'description' => 'المهام والمتابعة', 'tone' => 'sky'],
            ],
        ],
        [
            'label' => 'Store and Tools',
            'icon' => 'cog',
            'items' => [
                ['permission' => 'store.view', 'route' => 'tenant.store', 'label' => 'Store', 'icon' => 'building-storefront', 'description' => 'المتجر الإلكتروني', 'tone' => 'blue'],
                ['permission' => 'excel.manage', 'route' => 'tenant.excel', 'label' => 'Excel Import Export', 'icon' => 'document-arrow-up', 'description' => 'رفع وتنزيل البيانات', 'tone' => 'violet'],
                ['permission' => 'backup.view', 'route' => 'tenant.tenant-backups', 'label' => 'نسخ المتجر واستعادته', 'icon' => 'server-stack', 'description' => 'نسخة من بيانات المتجر', 'tone' => 'emerald'],
                ['permission' => 'backup.view', 'route' => 'tenant.backup', 'label' => 'Backup', 'icon' => 'server-stack', 'description' => 'نسخ النظام', 'tone' => 'orange'],
                ['permission' => 'logs.view', 'route' => 'tenant.logs', 'label' => 'Activity Log', 'icon' => 'clipboard-document-list', 'description' => 'من عمل ماذا ومتى', 'tone' => 'sky'],
            ],
        ],
        // Not offered yet: listed by name only, with no address to open. To launch a page, move its line to a group above.
        [
            'label' => self::COMING_SOON,
            'icon' => 'clock',
            'items' => [
                ['permission' => 'products.stock.adjust', 'route' => 'tenant.stock-counts', 'label' => 'الجرد بالجوال', 'icon' => 'clipboard-document-check', 'description' => 'عدّ المخزون بالجوال', 'tone' => 'amber'],
                ['permission' => 'customer_visits.manage', 'route' => 'tenant.customer-visits', 'label' => 'زيارات المندوبين', 'icon' => 'map', 'description' => 'خطوط سير المندوبين', 'tone' => 'violet'],
                ['permission' => 'stock_transfers.view', 'route' => 'tenant.tenant.stock-transfers', 'label' => 'Stock Transfers', 'icon' => 'arrows-right-left', 'description' => 'بين الفروع', 'tone' => 'teal'],
                ['permission' => 'store.orders.view', 'route' => 'tenant.online-orders', 'label' => 'Online Orders', 'icon' => 'shopping-cart', 'description' => 'طلبات المتجر الإلكتروني', 'tone' => 'rose'],
            ],
        ],
    ];

    /** Whether the page is only announced in the menu, so nothing should link to it yet. */
    public static function isComingSoon(string $route): bool
    {
        foreach (self::GROUPS as $group) {
            if ($group['label'] === self::COMING_SOON) {
                return in_array($route, array_column($group['items'], 'route'), true);
            }
        }

        return false;
    }

    /**
     * The groups and pages this user may open, each page with its address (none while it is coming soon). Empty groups are left out.
     *
     * @return list<array{label: string, icon: string, items: list<array{route: string, url: ?string, label: string, icon: string, description: string, tone: string}>}>
     */
    public static function groups(?User $user): array
    {
        if ($user === null) {
            return [];
        }

        // The side menu, the «فتح قسم» panel and the top bar all ask for the menu on every page: build it once per request.
        $cacheKey = 'tenant_navigation.'.implode('.', [$user->getKey(), session('active_tenant_id'), session('active_branch_id'), app()->getLocale()]);
        if (! request()->attributes->has($cacheKey)) {
            request()->attributes->set($cacheKey, self::buildGroups($user));
        }

        return request()->attributes->get($cacheKey);
    }

    /**
     * @return list<array{label: string, icon: string, items: list<array{route: string, url: ?string, label: string, icon: string, description: string, tone: string}>}>
     */
    private static function buildGroups(User $user): array
    {
        $storeDomain = Branch::query()->where('id', session('active_branch_id'))
            ->where('tenant_id', session('active_tenant_id'))->value('domain');
        $groups = [];

        foreach (self::GROUPS as $group) {
            $items = [];
            foreach ($group['items'] as $item) {
                if (! self::isVisible($user, $item['permission'], $item['route'], $storeDomain)) {
                    continue;
                }

                $items[] = [
                    'route' => $item['route'],
                    'url' => match (true) {
                        $group['label'] === self::COMING_SOON => null,
                        $item['route'] === 'tenant.store' => route($item['route'], ['slug' => $storeDomain]),
                        default => route($item['route']),
                    },
                    'label' => __($item['label']),
                    'icon' => $item['icon'],
                    'description' => $item['description'],
                    'tone' => $item['tone'],
                ];
            }

            if ($items !== []) {
                $groups[] = ['label' => __($group['label']), 'icon' => $group['icon'], 'items' => $items];
            }
        }

        return $groups;
    }

    private static function isVisible(User $user, string $permission, string $route, ?string $storeDomain): bool
    {
        // The bin shows each kind of invoice the user may bring back, whatever page they work on.
        if ($route === 'tenant.deleted-invoices') {
            return app(DeletedInvoiceBin::class)->kindsFor($user) !== [];
        }

        if (! $user->can($permission)) {
            return false;
        }

        return match ($route) {
            'tenant.device-upload' => app(DeviceRecords::class)->enabled(),
            'tenant.payment' => app(PaymentVoucherAccess::class)->available(),
            'tenant.tenant-backups' => $user->isSaaSAdmin() || $user->isTenantOwner(),
            'tenant.backup' => $user->isSaaSAdmin(),
            'tenant.store' => filled($storeDomain),
            default => true,
        };
    }
}
