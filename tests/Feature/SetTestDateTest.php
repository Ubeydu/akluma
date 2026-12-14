<?php

use App\Http\Middleware\SetTestDate;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Route;

use function Pest\Laravel\actingAs;

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * Build a request carrying a started session, which is the state the web group
 * guarantees by the time this middleware runs.
 *
 * @param  array<string, mixed>  $sessionData
 */
function setTestDateRequest(array $sessionData = []): Request
{
    $request = Request::create('/en/dashboard', 'GET');
    $session = new Store('test-session', new ArraySessionHandler(120));
    $session->start();

    foreach ($sessionData as $key => $value) {
        $session->put($key, $value);
    }

    $request->setLaravelSession($session);

    return $request;
}

it('overrides carbon for the rest of the request when a test date is set', function () {
    app()['env'] = 'local';

    $seenNow = null;
    $seenTomorrow = null;

    (new SetTestDate)->handle(
        setTestDateRequest(['test_date' => '2026-01-30']),
        function () use (&$seenNow, &$seenTomorrow) {
            $seenNow = Carbon::now()->toDateString();
            $seenTomorrow = Carbon::tomorrow()->toDateString();

            return new Response;
        }
    );

    // 2026-01-31 is the month-end case that makes the schedule bug visible.
    expect($seenNow)->toBe('2026-01-30')
        ->and($seenTomorrow)->toBe('2026-01-31');
});

it('leaves carbon alone when no test date is set', function () {
    app()['env'] = 'local';

    $hadTestNow = null;

    (new SetTestDate)->handle(setTestDateRequest(), function () use (&$hadTestNow) {
        $hadTestNow = Carbon::hasTestNow();

        return new Response;
    });

    expect($hadTestNow)->toBeFalse();
});

it('ignores the override outside the local environment', function (string $environment) {
    app()['env'] = $environment;

    $hadTestNow = null;

    (new SetTestDate)->handle(
        setTestDateRequest(['test_date' => '2026-01-30']),
        function () use (&$hadTestNow) {
            $hadTestNow = Carbon::hasTestNow();

            return new Response;
        }
    );

    expect($hadTestNow)->toBeFalse();
})->with(['production', 'staging', 'testing']);

it('reaches carbon inside a real web request and restores it afterwards', function () {
    app()['env'] = 'local';

    Route::middleware('web')->get('/__set-test-date-probe', fn () => response(
        Carbon::now()->toDateString().'|'.Carbon::tomorrow()->toDateString()
    ));

    // 2026-01-31 is the month-end case the Test Tools panel exists to reproduce.
    $this->withSession(['test_date' => '2026-01-30'])
        ->get('/__set-test-date-probe')
        ->assertOk()
        ->assertSee('2026-01-30|2026-01-31');

    expect(Carbon::hasTestNow())->toBeFalse();
});

it('does not stamp an already expired session cookie when the clock moves back', function () {
    app()['env'] = 'local';
    $user = User::factory()->create();

    $response = actingAs($user)->withSession(['test_date' => '2026-01-30'])->get('/en/dashboard');

    $sessionCookie = collect($response->headers->getCookies())
        ->first(fn ($cookie) => $cookie->getName() === config('session.cookie'));

    // StartSession stamps the cookie as Carbon::now() plus the session lifetime, on the way
    // out. If the simulated clock is still in force at that point the cookie is issued
    // already expired, the browser discards it, and the user is silently logged out.
    expect($sessionCookie)->not->toBeNull()
        ->and($sessionCookie->getExpiresTime())->toBeGreaterThan(time());
});
