<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\NullSessionHandler;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a request read the session without saving it back (#801).
 *
 * StartSession saves the whole session payload at the end of every web request, changed or
 * not, and nothing stops two requests from the same browser overlapping. The activity
 * heartbeat fires on every page load and pagehide, so on a slow phone connection it could
 * finish after another request and write an older copy of the session over that request's
 * changes. That restored a pick-date plan step 3 had just cleared, and Create saved it.
 *
 * By the time this runs, StartSession has loaded every session value into memory and auth has
 * identified the user, so later reads are unaffected. Swapping the handler for
 * NullSessionHandler turns the end-of-request save into a no-op. Swapping before $next also
 * covers responses built from exceptions, such as a 422 from validation.
 *
 * Store::setHandler() and NullSessionHandler are public but undocumented, so a Laravel upgrade
 * could change them without notice. ActivityHeartbeatTest guards this: it fails if a heartbeat
 * overwrites a session change made while it was in flight. Laravel's documented remedy,
 * ->block(), was considered and not adopted; see dev-notes/codebase-notes/session-write-races.md.
 */
class DoNotSaveSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->session()->setHandler(new NullSessionHandler);

        return $next($request);
    }
}
