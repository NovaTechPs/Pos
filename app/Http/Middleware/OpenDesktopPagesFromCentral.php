<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\DesktopPosConnection;
use App\Services\DeviceRecords;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * In the desktop app only the point of sale and its offline companions run on the device's own database.
 * Every other store page opens from the central server, so it always shows and saves live data; while the
 * device is offline the page explains that and offers the local equivalent where one exists.
 */
class OpenDesktopPagesFromCentral
{
    /** Pages that always run on the device, online or offline. */
    private const LOCAL_PAGES = [
        'tenant.dashboard',
        'tenant.pos',
        'tenant.barcode.printer',
        'tenant.sale-invoices.pdf',
        'tenant.returns.pdf',
        'tenant.vouchers.pdf',
        'tenant.sales-orders.edit',
        'tenant.sales-orders.pdf',
        'tenant.device-upload',
        // Printed from the device's own reports page; the central reports page prints from the server.
        'tenant.reports.print',
    ];

    /** Pages that open from the server when online and have a local, device-only version for offline use. */
    private const LOCAL_FALLBACK_PAGES = [
        'tenant.sale-invoices' => 'فواتير مبيعات هذا الجهاز',
        'tenant.customer' => 'الزبائن على هذا الجهاز',
        'tenant.receipts' => 'سندات القبض على هذا الجهاز',
        'tenant.payment' => 'سندات الصرف على هذا الجهاز',
        'tenant.sales-orders' => 'الطلبيات على هذا الجهاز',
        'tenant.sales-orders.create' => 'طلبية جديدة على هذا الجهاز',
        'tenant.sales-returns' => 'مردود المبيعات على هذا الجهاز',
        'tenant.returns' => 'مردود المبيعات على هذا الجهاز',
        'tenant.purchase-invoices' => 'فواتير المشتريات على هذا الجهاز',
        'tenant.product' => 'الأصناف والأسعار على هذا الجهاز',
        'tenant.stock-vouchers' => 'سندات المخزون على هذا الجهاز',
        'tenant.stock-counts' => 'الجرد على هذا الجهاز',
        'tenant.purchase-returns' => 'مردود المشتريات على هذا الجهاز',
        'tenant.reports' => 'تقارير بيانات هذا الجهاز',
    ];

    /** Fallback pages whose new records are saved on the device and uploaded later; offline they open by themselves. */
    private const DEVICE_WORK_PAGES = ['tenant.customer', 'tenant.receipts', 'tenant.payment', 'tenant.sales-orders', 'tenant.sales-orders.create',
        'tenant.sales-returns', 'tenant.returns', 'tenant.purchase-invoices', 'tenant.product',
        'tenant.stock-vouchers', 'tenant.stock-counts', 'tenant.purchase-returns', 'tenant.reports'];

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $routeName = (string) $request->route()?->getName();
        if (! config('app.desktop') || config('branch-sync.mode') !== 'edge' || ! $request->user()
            || ! str_starts_with($routeName, 'tenant.') || in_array($routeName, self::LOCAL_PAGES, true)
            || ! $request->isMethod('GET') || $request->expectsJson()) {
            return $next($request);
        }

        $localFallback = self::LOCAL_FALLBACK_PAGES[$routeName] ?? null;
        $worksOnDevice = in_array($routeName, self::DEVICE_WORK_PAGES, true);
        if ($localFallback !== null && ! $request->boolean('central')
            && ($request->boolean('local') || ($worksOnDevice && $this->choseToWorkOffline($request)))) {
            view()->share('deviceLocalPage', $request->fullUrlWithQuery(['central' => 1, 'local' => null]));

            return $next($request);
        }

        $path = '/'.ltrim($request->path(), '/');
        $query = collect($request->query())->except(['_workspace', 'local', 'central'])->all();

        return response()->view('desktop.central-page', [
            'centralPath' => $path.($query !== [] ? '?'.http_build_query($query) : ''),
            'localFallbackLabel' => $localFallback,
            'localFallbackUrl' => $localFallback !== null ? $request->fullUrlWithQuery(['local' => 1, 'central' => null]) : null,
            'openLocalWhenOffline' => $worksOnDevice,
        ]);
    }

    /** The store uploads only on request, or the cashier switched this device to working offline. */
    private function choseToWorkOffline(Request $request): bool
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return false;
        }
        $tenantId = (int) (session('active_tenant_id') ?: $user->tenant_id);

        return app(DeviceRecords::class)->uploadsManually($tenantId)
            || app(DesktopPosConnection::class)->isManuallyOffline($tenantId, (int) ($user->activeBranchId() ?: $user->branch_id));
    }
}
