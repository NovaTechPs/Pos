<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class IsAdmin
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = auth()->user();
        if ($user instanceof User && $user->isSaaSAdmin()) {
            return $next($request);
        }

        // إذا لم يكن أدمن، يتم تحويله للداشبورد العادية
        return redirect()->route('tenant.dashboard');
    }
}
