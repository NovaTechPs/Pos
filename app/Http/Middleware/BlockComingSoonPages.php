<?php

namespace App\Http\Middleware;

use App\Services\TenantNavigation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a page the menu lists as coming soon closed to everyone, also by its direct address or a saved tab.
 * Only the browser pages use it: the phone app's API and the sync of offline devices work as before.
 */
class BlockComingSoonPages
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (TenantNavigation::isComingSoon((string) $request->route()?->getName())) {
            return response()->view('pages.tenant.coming-soon', status: 403);
        }

        return $next($request);
    }
}
