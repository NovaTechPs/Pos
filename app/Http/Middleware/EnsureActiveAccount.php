<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureActiveAccount
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Staff accounts only; shop customers sign in through their own guard.
        $user = auth('web')->user();

        if ($user && ! $user->canAccessApplication()) {
            auth('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            abort(403, __('Your account or tenant is inactive.'));
        }

        // An employee who switched to another of their branches works in it, with their role there, for the whole request.
        if ($user && $request->hasSession() && $request->session()->has('active_branch_id')) {
            $user->workInBranch((int) $request->session()->get('active_branch_id'));
        }

        $user?->loadRolePermissions();

        return $next($request);
    }
}
