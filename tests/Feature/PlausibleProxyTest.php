<?php

use App\Http\Controllers\PlausibleProxyController;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'services.plausible.enabled' => true,
        'services.plausible.script_id' => 'pa-test123',
    ]);
});

// ──────────────────────────────────────────────────
// Script
// ──────────────────────────────────────────────────

it('serves the site script from plausible as javascript', function () {
    Http::fake(['plausible.io/js/pa-test123.js' => Http::response('/* plausible */', 200)]);

    $this->get('/stats/js')
        ->assertOk()
        ->assertHeader('Content-Type', 'application/javascript; charset=utf-8')
        ->assertSee('/* plausible */', false);
});

it('fetches the script once and serves later requests from the cache', function () {
    Http::fake(['plausible.io/*' => Http::response('/* plausible */', 200)]);

    $this->get('/stats/js')->assertOk();
    $this->get('/stats/js')->assertOk()->assertSee('/* plausible */', false);

    Http::assertSentCount(1);
});

it('serves an empty script and caches nothing when plausible is down', function () {
    Http::fake(['plausible.io/*' => Http::failedConnection()]);

    $this->get('/stats/js')->assertOk()->assertContent('');

    expect(Cache::has(PlausibleProxyController::SCRIPT_CACHE_KEY))->toBeFalse();
});

it('serves an empty script when plausible answers with an error', function () {
    Http::fake(['plausible.io/*' => Http::response('oops', 500)]);

    $this->get('/stats/js')->assertOk()->assertContent('');
});

// ──────────────────────────────────────────────────
// Event
// ──────────────────────────────────────────────────

it('forwards the event with the visitor ip from Fly-Client-IP and the visitor user agent', function () {
    Http::fake(['plausible.io/api/event' => Http::response('ok', 202)]);

    $body = '{"n":"pageview","u":"https://akluma.com/en","d":"akluma.com"}';

    $this->call('POST', '/stats/event', [], [], [], [
        'HTTP_FLY_CLIENT_IP' => '203.0.113.7',
        'HTTP_USER_AGENT' => 'Mozilla/5.0 (Visitor)',
        'CONTENT_TYPE' => 'text/plain',
    ], $body)->assertStatus(202);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://plausible.io/api/event'
        && $request->method() === 'POST'
        && $request->header('X-Forwarded-For') === ['203.0.113.7']
        && $request->header('User-Agent') === ['Mozilla/5.0 (Visitor)']
        && str_starts_with($request->header('Content-Type')[0], 'text/plain')
        && $request->body() === $body);
});

it('falls back to the request ip when Fly-Client-IP is missing', function () {
    Http::fake(['plausible.io/api/event' => Http::response('ok', 202)]);

    $this->call('POST', '/stats/event', [], [], [], [
        'REMOTE_ADDR' => '198.51.100.4',
        'CONTENT_TYPE' => 'text/plain',
    ], '{}');

    Http::assertSent(fn (Request $request) => $request->header('X-Forwarded-For') === ['198.51.100.4']);
});

it('passes the dropped header back to the browser', function () {
    Http::fake(['plausible.io/api/event' => Http::response('ok', 202, ['x-plausible-dropped' => '1'])]);

    $this->call('POST', '/stats/event', [], [], [], ['CONTENT_TYPE' => 'text/plain'], '{}')
        ->assertStatus(202)
        ->assertHeader('x-plausible-dropped', '1');
});

it('forwards a debug probe and returns what plausible answers', function () {
    Http::fake(['plausible.io/api/event' => Http::response('{"ip":"203.0.113.7"}', 200)]);

    $this->call('POST', '/stats/event', [], [], [], [
        'HTTP_FLY_CLIENT_IP' => '203.0.113.7',
        'HTTP_X_DEBUG_REQUEST' => 'true',
        'CONTENT_TYPE' => 'application/json',
    ], '{}')->assertOk()->assertSee('203.0.113.7');

    Http::assertSent(fn (Request $request) => $request->header('X-Debug-Request') === ['true']);
});

it('answers 202 when plausible cannot be reached', function () {
    Http::fake(['plausible.io/*' => fn () => throw new ConnectionException('down')]);

    $this->call('POST', '/stats/event', [], [], [], ['CONTENT_TYPE' => 'text/plain'], '{}')
        ->assertStatus(202);
});

// ──────────────────────────────────────────────────
// Disabled
// ──────────────────────────────────────────────────

it('returns 404 on both routes and calls nothing when disabled', function () {
    config(['services.plausible.enabled' => false]);
    Http::fake();

    $this->get('/stats/js')->assertNotFound();
    $this->call('POST', '/stats/event', [], [], [], ['CONTENT_TYPE' => 'text/plain'], '{}')->assertNotFound();

    Http::assertNothingSent();
});
