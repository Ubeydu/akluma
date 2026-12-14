<?php

use App\Http\Middleware\PaddleIpAllowlist;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 * app:refresh-paddle-ips (#985): caches Paddle's webhook addresses for the allowlist and
 * never replaces a cached list with nothing.
 */

beforeEach(function () {
    config(['services.paddle.sandbox' => true, 'services.paddle.api_key' => 'test-api-key']);
});

it('caches the address ranges Paddle returns', function () {
    Http::fake(['sandbox-api.paddle.com/ips' => Http::response(['data' => ['ipv4_cidrs' => ['34.194.127.46/32', '54.234.237.108/32']], 'meta' => []])]);

    $this->artisan('app:refresh-paddle-ips')->assertSuccessful();

    expect(Cache::get(PaddleIpAllowlist::CACHE_KEY))->toBe(['34.194.127.46/32', '54.234.237.108/32']);
});

it('keeps the cached list when Paddle cannot be reached', function () {
    Cache::put(PaddleIpAllowlist::CACHE_KEY, ['34.194.127.46/32'], now()->addDay());
    Http::fake(['sandbox-api.paddle.com/*' => fn () => throw new ConnectionException('timed out')]);

    $this->artisan('app:refresh-paddle-ips')->assertFailed();

    expect(Cache::get(PaddleIpAllowlist::CACHE_KEY))->toBe(['34.194.127.46/32']);
});

it('keeps the cached list when Paddle answers with an error', function () {
    Cache::put(PaddleIpAllowlist::CACHE_KEY, ['34.194.127.46/32'], now()->addDay());
    Http::fake(['sandbox-api.paddle.com/*' => Http::response(['error' => []], 403)]);

    $this->artisan('app:refresh-paddle-ips')->assertFailed();

    expect(Cache::get(PaddleIpAllowlist::CACHE_KEY))->toBe(['34.194.127.46/32']);
});

it('keeps the cached list when Paddle returns no addresses', function () {
    Cache::put(PaddleIpAllowlist::CACHE_KEY, ['34.194.127.46/32'], now()->addDay());
    Http::fake(['sandbox-api.paddle.com/ips' => Http::response(['data' => ['ipv4_cidrs' => []], 'meta' => []])]);

    $this->artisan('app:refresh-paddle-ips')->assertFailed();

    expect(Cache::get(PaddleIpAllowlist::CACHE_KEY))->toBe(['34.194.127.46/32']);
});

it('is scheduled daily', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains($event->command ?? '', 'app:refresh-paddle-ips'));

    expect($event)->not->toBeNull()
        ->and($event->expression)->toBe('0 0 * * *');
});
