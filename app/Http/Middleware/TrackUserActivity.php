<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Models\UserActivityDay;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

class TrackUserActivity
{
    /**
     * The TWA launch navigation carries this referrer. It only appears on the
     * launch request, so the middleware can stamp via_app with certainty only
     * on that request. Ongoing app-vs-web attribution is tab-scoped on the
     * client (sessionStorage) and arrives through heartbeat pings, which fill
     * in the day-row flags for all other requests.
     */
    private const APP_REFERRER_PREFIX = 'android-app://com.akluma.app';

    private const LAST_SEEN_THROTTLE_SECONDS = 300;

    public function handle(Request $request, Closure $next): Response
    {
        $isAppLaunch = $this->isAppLaunch($request);

        if ($isAppLaunch) {
            $this->queueLaunchCookie();
        }

        $user = $request->user();

        if ($user !== null) {
            $this->touchLastSeen($user);
            $this->recordActivityDay($user, $isAppLaunch);
        }

        return $next($request);
    }

    /**
     * Bridge the launch signal across redirects to the client. The TWA opens
     * the root URL, which 302s to /{locale} and strips both the referrer and
     * any query string before a page ever renders, so the heartbeat script
     * cannot see the signal directly. A short-lived, JS-readable cookie
     * (excluded from cookie encryption in bootstrap/app.php) survives the
     * redirect; the script consumes it into tab-scoped sessionStorage and
     * deletes it.
     */
    private function queueLaunchCookie(): void
    {
        Cookie::queue(cookie('twa_launch', '1', 1, null, null, null, false));
    }

    private function isAppLaunch(Request $request): bool
    {
        $referrer = (string) $request->headers->get('referer', '');

        return str_starts_with($referrer, self::APP_REFERRER_PREFIX)
            || $request->query('source') === 'twa';
    }

    private function touchLastSeen(User $user): void
    {
        $key = "user-activity:last-seen:{$user->id}";

        if (! Cache::add($key, true, self::LAST_SEEN_THROTTLE_SECONDS)) {
            return;
        }

        User::withoutTimestamps(function () use ($user): void {
            $user->forceFill(['last_seen_at' => now()])->saveQuietly();
        });
    }

    private function recordActivityDay(User $user, bool $isAppLaunch): void
    {
        $date = $user->currentActivityDate();
        $rowKey = "user-activity:day:{$user->id}:{$date}";

        if (Cache::add($rowKey, true, now()->addDay())) {
            UserActivityDay::query()->upsert(
                [['user_id' => $user->id, 'date' => $date]],
                ['user_id', 'date'],
                ['user_id'],
            );
        }

        if ($isAppLaunch && Cache::add("{$rowKey}:app", true, now()->addDay())) {
            UserActivityDay::query()->upsert(
                [['user_id' => $user->id, 'date' => $date, 'via_app' => true]],
                ['user_id', 'date'],
                ['via_app'],
            );
        }
    }
}
