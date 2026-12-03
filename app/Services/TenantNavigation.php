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
    /**
     * Every group with its pages, before permissions are checked. Labels are translation keys.
     *
     * @var list<array{label: string, icon: string, items: list<array{permission: string, route: string, label: string, icon: string, description: string}>}>
     */
    private const GROUPS = [
        [
            'label' => 'Home',
            'icon' => 'squares-2x2',
            'items' => [
                ['permission' => 'dashboard.view', 'route' => 'tenant.dashboard', 'label' => 'Dashboard', 'icon' => 'squares-2x2', 'description' => 'ملخص اليوم'],
            ],
        ],
        [
            'label' => 'People and Access',
            'icon' => 'shield-check',
            'items' => [
                ['permission' => 'branches.view', 'route' => 'tenant.branch', 'label' => 'Branches', 'icon' => 'building-office-2', 'description' => 'فروع المتجر'],
                ['permission' => 'roles.view', 'route' => 'tenant.role', 'label' => 'Roles', 'icon' => 'shield-check', 'description' => 'من يرى ماذا'],
                ['permission' => 'employees.view', 'route' => 'tenant.employees', 'label' => 'Employees', 'icon' => 'user-group', 'description' => 'الحسابات والدوام'],
            ],
        ],
        [
            'label' => 'Customers and Suppliers',
            'icon' => 'users',
            'items' => [
                ['permission' => 'customers.view', 'route' => 'tenant.customer', 'label' => 'Customers', 'icon' => 'users', 'description' => 'الأرصدة وكشوف الحساب'],
                ['permission' => 'customer_visits.manage', 'route' => 'tenant.customer-visits', 'label' => 'زيارات المندوبين', 'icon' => 'map', 'description' => 'خطوط سير المندوبين'],
            ],
        ],
        [
            'label' => 'Inventory and Products',
            'icon' => 'cube',
            'items' => [
                ['permission' => 'categories.view', 'route' => 'tenant.category', 'label' => 'Categories', 'icon' => 'tag', 'description' => 'تقسيم الأصناف'],
                ['permission' => 'products.view', 'route' => 'tenant.product', 'label' => 'Products', 'icon' => 'cube', 'description' => 'الأصناف والأسعار'],
                ['permission' => 'products.view', 'route' => 'tenant.offers', 'label' => 'Offers', 'icon' => 'tag', 'description' => 'الخصومات والعروض'],
                ['permission' => 'products.barcode.manage', 'route' => 'tenant.barcode.printer', 'label' => 'Barcode Printer', 'icon' => 'printer', 'description' => 'ملصقات الأصناف'],
                ['permission' => 'products.view', 'route' => 'tenant.stock-movements', 'label' => 'Stock Movements', 'icon' => 'arrows-right-left', 'description' => 'دخول وخروج كل صنف'],
                ['permission' => 'products.stock.adjust', 'route' => 'tenant.stock-vouchers', 'label' => 'Stock In / Out Vouchers', 'icon' => 'document-plus', 'description' => 'إدخال وإخراج يدوي'],
                ['permission' => 'products.stock.adjust', 'route' => 'tenant.stock-counts', 'label' => 'الجرد بالجوال', 'icon' => 'clipboard-document-check', 'description' => 'عدّ المخزون بالجوال'],
                ['permission' => 'stock_transfers.view', 'route' => 'tenant.tenant.stock-transfers', 'label' => 'Stock Transfers', 'icon' => 'arrows-right-left', 'description' => 'بين الفروع'],
            ],
        ],
        [
            'label' => 'Invoices',
            'icon' => 'document-text',
            'items' => [
                ['permission' => 'pos.view', 'route' => 'tenant.pos', 'label' => 'POS', 'icon' => 'calculator', 'description' => 'البيع السريع'],
                ['permission' => 'sales_invoices.view', 'route' => 'tenant.sale-invoices', 'label' => 'Sales Invoices', 'icon' => 'document-text', 'description' => 'فواتير الزبائن'],
                ['permission' => 'returns.view', 'route' => 'tenant.sales-returns', 'label' => 'Sales Returns', 'icon' => 'arrow-uturn-left', 'description' => 'إرجاع من الزبائن'],
                ['permission' => 'purchases.view', 'route' => 'tenant.purchase-invoices', 'label' => 'Purchase Invoices', 'icon' => 'arrow-down-tray', 'description' => 'فواتير الموردين'],
                ['permission' => 'returns.view', 'route' => 'tenant.purchase-returns', 'label' => 'Purchase Returns', 'icon' => 'arrow-uturn-left', 'description' => 'إرجاع للموردين'],
                ['permission' => 'store.orders.view', 'route' => 'tenant.online-orders', 'label' => 'Online Orders', 'icon' => 'shopping-cart', 'description' => 'طلبات المتجر الإلكتروني'],
            ],
        ],
        [
            'label' => 'Reports and Accounts',
            'icon' => 'chart-bar-square',
            'items' => [
                ['permission' => 'reports.analytics', 'route' => 'tenant.reports', 'label' => 'التقارير / Reports', 'icon' => 'chart-bar-square', 'description' => 'المبيعات والأرباح والكشوف'],
                ['permission' => 'reports.daily_settlement', 'route' => 'tenant.daily-settlement', 'label' => 'Daily Settlement', 'icon' => 'scale', 'description' => 'إغلاق الصندوق'],
                ['permission' => 'accounting.voucher.view', 'route' => 'tenant.payment', 'label' => 'Vouchers', 'icon' => 'banknotes', 'description' => 'الدفع للموردين والمصاريف'],
                ['permission' => 'currency_rates.manage', 'route' => 'tenant.currency-rates', 'label' => 'أسعار الصرف / Exchange Rates', 'icon' => 'currency-dollar', 'description' => 'الدولار والدينار'],
                ['permission' => 'accounting.receipt.view', 'route' => 'tenant.receipts', 'label' => 'Receipts', 'icon' => 'receipt-percent', 'description' => 'القبض من الزبائن'],
                ['permission' => 'payroll.view', 'route' => 'tenant.payroll-manager', 'label' => 'Payroll', 'icon' => 'banknotes', 'description' => 'رواتب الموظفين'],
                ['permission' => 'tasks.access', 'route' => 'tenant.employee-tasks', 'label' => 'Employee Tasks', 'icon' => 'clipboard-document-check', 'description' => 'المهام والمتابعة'],
            ],
        ],
        [
            'label' => 'Store and Tools',
            'icon' => 'cog',
            'items' => [
                ['permission' => 'store.view', 'route' => 'tenant.store', 'label' => 'Store', 'icon' => 'building-storefront', 'description' => 'المتجر الإلكتروني'],
                ['permission' => 'excel.manage', 'route' => 'tenant.excel', 'label' => 'Excel Import Export', 'icon' => 'document-arrow-up', 'description' => 'رفع وتنزيل البيانات'],
                ['permission' => 'backup.view', 'route' => 'tenant.tenant-backups', 'label' => 'نسخ المتجر واستعادته', 'icon' => 'server-stack', 'description' => 'نسخة من بيانات المتجر'],
                ['permission' => 'backup.view', 'route' => 'tenant.backup', 'label' => 'Backup', 'icon' => 'server-stack', 'description' => 'نسخ النظام'],
                ['permission' => 'logs.view', 'route' => 'tenant.logs', 'label' => 'Activity Log', 'icon' => 'clipboard-document-list', 'description' => 'من عمل ماذا ومتى'],
            ],
        ],
    ];

    /**
     * The groups and pages this user may open, each page with its address. Empty groups are left out.
     *
     * @return list<array{label: string, icon: string, items: list<array{route: string, url: string, label: string, icon: string, description: string}>}>
     */
    public static function groups(?User $user): array
    {
        if ($user === null) {
            return [];
        }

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
                    'url' => $item['route'] === 'tenant.store' ? route($item['route'], ['slug' => $storeDomain]) : route($item['route']),
                    'label' => __($item['label']),
                    'icon' => $item['icon'],
                    'description' => $item['description'],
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
        if (! $user->can($permission)) {
            return false;
        }

        return match ($route) {
            'tenant.payment' => app(PaymentVoucherAccess::class)->available(),
            'tenant.tenant-backups' => $user->isSaaSAdmin() || $user->isTenantOwner(),
            'tenant.backup' => $user->isSaaSAdmin(),
            'tenant.store' => filled($storeDomain),
            default => true,
        };
    }
}
