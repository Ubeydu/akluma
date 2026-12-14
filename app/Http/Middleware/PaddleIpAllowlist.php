<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

use function Illuminate\Support\defer;

/**
 * Accepts Paddle webhooks only from Paddle's addresses (#985), as defence in depth behind
 * the signature check. The app trusts no proxy, so request()->ip() is Fly's proxy and the
 * caller is in Fly-Client-IP; without that header (not on Fly) the connection's address
 * is used.
 *
 * The CIDR list comes from the cache that app:refresh-paddle-ips fills every day. When
 * the cache is empty the request goes through and a refresh runs after the response,
 * because fetching the list here could take longer than the five seconds Paddle waits.
 */
class PaddleIpAllowlist
{
    public const CACHE_KEY = 'paddle:ip-cidrs';

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('services.paddle.check_ips')) {
            return $next($request);
        }

        $cidrs = Cache::get(self::CACHE_KEY);

        if (! is_array($cidrs) || $cidrs === []) {
            Log::warning('Paddle webhook let through unchecked: the Paddle IP list is not cached. Refreshing it.');
            defer(fn () => Artisan::call('app:refresh-paddle-ips'));

            return $next($request);
        }

        $callerIp = $request->header('Fly-Client-IP') ?: (string) $request->ip();

        if (! IpUtils::checkIp($callerIp, $cidrs)) {
            Log::warning('Paddle webhook refused: the caller is not a Paddle address.');

            return response('', 403);
        }

        return $next($request);
    }
}
