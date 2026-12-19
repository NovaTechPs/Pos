<?php

namespace App\Http\Middleware;

use App\Services\StandaloneLicense;
use App\Services\StandaloneStore;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * In the standalone desktop mode, opens the store setup until the store exists, and the activation page
 * instead of the store's pages once its subscription has ended. Its data stays on the device meanwhile.
 */
class EnsureStandaloneStoreReady
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $store = app(StandaloneStore::class);
        if (! $store->enabled()) {
            return $next($request);
        }

        $routeName = (string) $request->route()?->getName();
        $opensPage = $request->isMethod('GET') && ! $request->expectsJson();
        if (str_starts_with($routeName, 'standalone.')) {
            return $next($request);
        }
        if ($store->needsSetup()) {
            return $opensPage ? redirect()->route('standalone.setup') : $next($request);
        }
        if (! str_starts_with($routeName, 'tenant.') || ! $request->user()) {
            return $next($request);
        }

        $status = app(StandaloneLicense::class)->status();
        if ($status['state'] === 'expired' && $opensPage) {
            return redirect()->route('standalone.license');
        }
        if ($status['warning']) {
            view()->share('standaloneLicenseNotice', $status);
        }

        return $next($request);
    }
}
