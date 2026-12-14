<?php

use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

/*
 * #944 guard. Every throttle in the application must be a named limiter, because a plain
 * throttle:N,M shares one counter per user (or per IP) with every other plain one.
 */

/**
 * @return array{offenders: list<string>, throttled: int}
 */
function throttleGuardReport(): array
{
    $router = app('router');
    $offenders = [];
    $throttled = 0;

    foreach (Route::getRoutes() as $route) {
        foreach ($router->gatherRouteMiddleware($route) as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }

            [$class, $parameters] = array_pad(explode(':', $middleware, 2), 2, '');

            if (! in_array($class, ['throttle', ThrottleRequests::class, ThrottleRequestsWithRedis::class], true)) {
                continue;
            }

            $throttled++;
            $label = implode('|', $route->methods()).' '.$route->uri();
            $name = explode(',', $parameters)[0];

            if ($name === '' || is_numeric($name) || str_contains($name, '|')) {
                $offenders[] = "{$label} uses a plain throttle ({$middleware}). Register a named limiter in AppServiceProvider and use throttle:<name>.";

                continue;
            }

            if (RateLimiter::limiter($name) === null) {
                $offenders[] = "{$label} names the limiter [{$name}], which is not registered in AppServiceProvider.";
            }
        }
    }

    return ['offenders' => $offenders, 'throttled' => $throttled];
}

test('every throttled route uses a registered named limiter', function () {
    $report = throttleGuardReport();

    expect($report['offenders'])->toBe([], implode("\n", $report['offenders']));
    expect($report['throttled'])->toBeGreaterThan(0);
});
