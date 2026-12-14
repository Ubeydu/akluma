<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a Paddle webhook through only when its Paddle-Signature header proves Paddle sent
 * it (#985). The header reads ts=<unix time>;h1=<hex>, and h1 is the HMAC-SHA256 of
 * "<ts>:<raw body>" keyed with the notification destination's secret. Paddle may send
 * more than one h1 while a secret is being rotated, so any matching one is enough.
 *
 * A signature older than five seconds is refused, as Paddle's own SDKs do, so a captured
 * request cannot be replayed later; Paddle signs each retry afresh. A missing secret
 * refuses everything rather than accepting unsigned calls.
 */
class VerifyPaddleSignature
{
    public const TOLERANCE_SECONDS = 5;

    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('services.paddle.webhook_secret');

        if ($secret === '') {
            Log::warning('Paddle webhook refused: no webhook secret is configured.');

            return response('', 401);
        }

        [$timestamp, $signatures] = $this->parseHeader((string) $request->header('Paddle-Signature'));

        if ($timestamp === null || $signatures === [] || abs(now()->timestamp - $timestamp) > self::TOLERANCE_SECONDS) {
            return response('', 401);
        }

        $expected = hash_hmac('sha256', $timestamp.':'.$request->getContent(), $secret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return $next($request);
            }
        }

        return response('', 401);
    }

    /**
     * @return array{0: ?int, 1: list<string>}
     */
    private function parseHeader(string $header): array
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(';', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');

            if ($key === 'ts' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'h1' && $value !== '') {
                $signatures[] = $value;
            }
        }

        return [$timestamp, $signatures];
    }
}
