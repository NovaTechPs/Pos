<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tells the store owner where a reply's time went: «Server-Timing» (shown in the browser's network panel) and
 * «X-Wasla-Timing» (JSON) with the framework start-up, the whole request, the database time and query count,
 * and the slowest queries without their values. Other users get no timing.
 */
class ServerTiming
{
    /** How many of the slowest queries are reported. */
    private const SLOWEST_QUERIES = 5;

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $startedAt = microtime(true);
        $queryCount = 0;
        $queryMilliseconds = 0.0;
        /** @var list<array{ms: float, sql: string}> $slowest */
        $slowest = [];
        DB::listen(function (QueryExecuted $query) use (&$queryCount, &$queryMilliseconds, &$slowest): void {
            $queryCount++;
            $queryMilliseconds += $query->time;
            $slowest[] = ['ms' => round($query->time, 1), 'sql' => mb_substr(preg_replace('/\s+/', ' ', $query->sql) ?? '', 0, 160)];
            usort($slowest, fn (array $first, array $second): int => $second['ms'] <=> $first['ms']);
            $slowest = array_slice($slowest, 0, self::SLOWEST_QUERIES);
        });

        $response = $next($request);

        $user = $request->user();
        if (! $user instanceof User || (! $user->isTenantOwner() && ! $user->isSaaSAdmin())) {
            return $response;
        }

        $finishedAt = microtime(true);
        $boot = defined('LARAVEL_START') ? ($startedAt - LARAVEL_START) * 1000 : 0.0;
        $total = defined('LARAVEL_START') ? ($finishedAt - LARAVEL_START) * 1000 : ($finishedAt - $startedAt) * 1000;
        $timing = [
            'total' => round($total, 1),
            'boot' => round($boot, 1),
            'db' => round($queryMilliseconds, 1),
            'queries' => $queryCount,
            'php' => round(max(0, $total - $boot - $queryMilliseconds), 1),
            'memory_mb' => round(memory_get_peak_usage(true) / 1048576, 1),
            'slowest' => $slowest,
        ];

        $response->headers->set('Server-Timing', sprintf(
            'boot;dur=%.1f, db;dur=%.1f;desc="%d queries", php;dur=%.1f, total;dur=%.1f',
            $timing['boot'], $timing['db'], $queryCount, $timing['php'], $timing['total'],
        ), false);
        $response->headers->set('X-Wasla-Timing', base64_encode((string) json_encode($timing, JSON_UNESCAPED_UNICODE)));
        $response->headers->set('Access-Control-Expose-Headers', 'X-Wasla-Timing', false);

        return $response;
    }
}
