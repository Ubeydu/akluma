<?php

namespace App\Http\Controllers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Serves Plausible's script and event endpoint through akluma.com (#740), so ad blockers
 * that list plausible.io do not drop visitors.
 *
 * The event is forwarded with the visitor's own IP address and user agent. Fly sends the
 * client address as Fly-Client-IP and the app trusts no proxy, so request()->ip() is Fly's
 * edge; without the header every visitor would hash to one address and Plausible's bot
 * filter would drop the events.
 */
class PlausibleProxyController extends Controller
{
    public const SCRIPT_CACHE_KEY = 'plausible.script';

    /**
     * Put in the session by every path that creates an account, and pulled by the first
     * page that renders, which fires the Signup event. A flash would not do: the Google and
     * email-code paths pass through more than one redirect.
     */
    public const SIGNUP_SESSION_KEY = 'plausible_signup';

    private const EVENT_URL = 'https://plausible.io/api/event';

    /**
     * The site's script, cached for five minutes as Plausible's proxy guides do. A failed
     * fetch returns an empty script so no public page breaks, and is not cached.
     */
    public function script(): Response
    {
        abort_unless(config('services.plausible.enabled'), 404);

        $script = Cache::get(self::SCRIPT_CACHE_KEY);

        if ($script === null) {
            try {
                $upstream = Http::timeout(5)
                    ->get('https://plausible.io/js/'.config('services.plausible.script_id').'.js');

                if ($upstream->successful()) {
                    $script = $upstream->body();
                    Cache::put(self::SCRIPT_CACHE_KEY, $script, now()->addMinutes(5));
                }
            } catch (ConnectionException) {
            }
        }

        return response($script ?? '', 200, [
            'Content-Type' => 'application/javascript; charset=utf-8',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }

    /**
     * Forwards one event. Plausible's answer is passed back as is, with its
     * x-plausible-dropped header, so a dropped event is visible in the browser's devtools
     * and an X-Debug-Request probe returns the IP address Plausible saw.
     */
    public function event(Request $request): Response
    {
        abort_unless(config('services.plausible.enabled'), 404);

        $headers = [
            'User-Agent' => (string) $request->userAgent(),
            'X-Forwarded-For' => $request->header('Fly-Client-IP') ?: (string) $request->ip(),
        ];

        if ($request->hasHeader('X-Debug-Request')) {
            $headers['X-Debug-Request'] = $request->header('X-Debug-Request');
        }

        try {
            $upstream = Http::timeout(5)
                ->withHeaders($headers)
                ->withBody($request->getContent(), $request->header('Content-Type') ?: 'text/plain')
                ->post(self::EVENT_URL);
        } catch (ConnectionException) {
            return response('', 202);
        }

        $response = response($upstream->body(), $upstream->status());

        if ($upstream->header('x-plausible-dropped') !== '') {
            $response->header('x-plausible-dropped', $upstream->header('x-plausible-dropped'));
        }

        return $response;
    }

    /**
     * The hidden page that stops Plausible counting the browser that opens it (#776), for
     * devices without a developer console. It sets the flag the script checks before every
     * event, which lives in the browser's storage for akluma.com. Open to anyone and linked
     * from nowhere: it only changes the visitor's own browser. It works while Plausible is
     * off, so it can be tried on staging and locally.
     */
    public function ignore(): Response
    {
        return response()
            ->view('plausible-ignore')
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
