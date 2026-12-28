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
 * Both pages open on the main device only; the shop's other devices are told to finish the step there.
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
        $onMainDevice = $store->onMainDevice($request);
        if (str_starts_with($routeName, 'standalone.')) {
            return $onMainDevice ? $next($request) : $this->openOnMainDevice($store->needsSetup());
        }
        if ($store->needsSetup()) {
            if ($opensPage && ! $onMainDevice) {
                return $this->openOnMainDevice(true);
            }

            return $opensPage ? redirect()->route('standalone.setup') : $next($request);
        }
        if (! str_starts_with($routeName, 'tenant.') || ! $request->user()) {
            return $next($request);
        }

        $status = app(StandaloneLicense::class)->status();
        if ($status['state'] === 'expired' && $opensPage) {
            return $onMainDevice ? redirect()->route('standalone.license') : $this->openOnMainDevice(false);
        }
        if ($status['warning']) {
            view()->share('standaloneLicenseNotice', [...$status, 'can_activate' => $onMainDevice]);
        }

        return $next($request);
    }

    private function openOnMainDevice(bool $needsSetup): Response
    {
        return response()->view('pages::standalone.main-device', ['needsSetup' => $needsSetup], 403);
    }
}
