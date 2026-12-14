<?php

namespace App\Http\Middleware;

use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies the local-only Test Tools date override to Carbon's idea of "now".
 *
 * This logic used to sit in AppServiceProvider::boot(), where it could never fire:
 * Kernel::sendRequestThroughRouter() calls bootstrap() before it builds the middleware
 * pipeline, so StartSession has not run and the session is always empty when providers
 * boot. Only code that read session('test_date') directly, such as
 * ScheduledSavingController::resumePiggyBank(), ever saw the override, which made the
 * Test Tools panel look like a working harness while silently doing nothing for
 * Carbon::now() and Carbon::tomorrow().
 *
 * Registered at the END of the web group, so it runs after TrackUserActivity and
 * engagement rows keep being stamped with the real date rather than the simulated one.
 * One consequence of that placement: Laravel priority-sorts the auth middleware ahead of
 * appended group middleware, so a guest who gets redirected never reaches this. That only
 * affects pages a signed-out user cannot see anyway.
 */
class SetTestDate
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! app()->environment('local')) {
            return $next($request);
        }

        if (! $request->hasSession() || ! $request->session()->has('test_date')) {
            return $next($request);
        }

        Carbon::setTestNow(Carbon::parse($request->session()->get('test_date')));

        try {
            return $next($request);
        } finally {
            // Restore real time before the response unwinds. StartSession stamps the session
            // cookie as Carbon::now() plus the session lifetime on its way out, so leaving a
            // backdated clock in force issues a cookie that has already expired: the browser
            // discards it, the user is logged out, and the test_date that caused it is lost
            // along with the session.
            Carbon::setTestNow();
        }
    }
}
