<?php

namespace App\Http\Middleware;

use App\Services\LeaveEscalation;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The daily overdue-leave check, without a scheduler: the first API request of each day runs
 * LeaveEscalation once; every later request that day only sees "already done" in the cache.
 * If nobody uses the app on a day, the next day's first request catches up (nothing is missed,
 * because the check looks for everything overdue, not just today's).
 *
 * Turned off with LEAVE_AUTO_ESCALATE=false (e.g. when a real scheduler runs leave:escalate).
 */
class EscalateOverdueLeave
{
    public function __construct(private LeaveEscalation $escalation)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (config('app.leave_auto_escalate')) {
            $key = 'leave-escalation:' . today()->toDateString();

            // add() only succeeds for the first request of the day.
            if (Cache::add($key, true, now()->endOfDay())) {
                try {
                    $this->escalation->run();
                } catch (Throwable $e) {
                    Cache::forget($key); // try again on the next request
                    report($e);
                }
            }
        }

        return $next($request);
    }
}
