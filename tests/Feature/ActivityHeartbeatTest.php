<?php

use App\Models\User;
use App\Models\UserActivityDay;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;

// ──────────────────────────────────────────────────
// Authentication
// ──────────────────────────────────────────────────

it('refuses guests without a redirect', function () {
    $this->post('/activity/heartbeat', ['seconds' => 30, 'source' => 'web'])
        ->assertUnauthorized();

    expect(UserActivityDay::query()->count())->toBe(0);
});

// ──────────────────────────────────────────────────
// Accumulation
// ──────────────────────────────────────────────────

it('credits web seconds and stamps via_web', function () {
    $this->travelTo(Carbon::parse('2026-08-03 12:00:00', 'UTC'));

    $user = User::factory()->create(['timezone' => 'UTC']);

    $this->actingAs($user)
        ->postJson('/activity/heartbeat', ['seconds' => 30, 'source' => 'web'])
        ->assertNoContent();

    $this->assertDatabaseHas('user_activity_days', [
        'user_id' => $user->id,
        'date' => '2026-08-03',
        'via_web' => true,
        'via_app' => false,
        'seconds_via_web' => 30,
        'seconds_via_app' => 0,
    ]);
});

it('credits app seconds and stamps via_app', function () {
    $this->travelTo(Carbon::parse('2026-08-03 12:00:00', 'UTC'));

    $user = User::factory()->create(['timezone' => 'UTC']);

    $this->actingAs($user)
        ->postJson('/activity/heartbeat', ['seconds' => 20, 'source' => 'app'])
        ->assertNoContent();

    $this->assertDatabaseHas('user_activity_days', [
        'user_id' => $user->id,
        'date' => '2026-08-03',
        'via_app' => true,
        'via_web' => false,
        'seconds_via_app' => 20,
        'seconds_via_web' => 0,
    ]);
});

it('accumulates seconds across pings on one day row', function () {
    $this->travelTo(Carbon::parse('2026-08-03 12:00:00', 'UTC'));

    $user = User::factory()->create(['timezone' => 'UTC']);

    $this->actingAs($user)->postJson('/activity/heartbeat', ['seconds' => 45, 'source' => 'web'])->assertNoContent();
    $this->actingAs($user)->postJson('/activity/heartbeat', ['seconds' => 15, 'source' => 'web'])->assertNoContent();
    $this->actingAs($user)->postJson('/activity/heartbeat', ['seconds' => 20, 'source' => 'app'])->assertNoContent();

    $this->assertDatabaseHas('user_activity_days', [
        'user_id' => $user->id,
        'date' => '2026-08-03',
        'via_web' => true,
        'via_app' => true,
        'seconds_via_web' => 60,
        'seconds_via_app' => 20,
    ]);
    expect(UserActivityDay::query()->count())->toBe(1);
});

it('stamps the source flag on a zero-second ping', function () {
    $this->travelTo(Carbon::parse('2026-08-03 12:00:00', 'UTC'));

    $user = User::factory()->create(['timezone' => 'UTC']);

    $this->actingAs($user)
        ->postJson('/activity/heartbeat', ['seconds' => 0, 'source' => 'app'])
        ->assertNoContent();

    $this->assertDatabaseHas('user_activity_days', [
        'user_id' => $user->id,
        'date' => '2026-08-03',
        'via_app' => true,
        'seconds_via_app' => 0,
    ]);
});

it('buckets heartbeat seconds by the user timezone', function () {
    $this->travelTo(Carbon::parse('2026-08-03 20:00:00', 'UTC'));

    $user = User::factory()->create(['timezone' => 'Asia/Tokyo']);

    $this->actingAs($user)
        ->postJson('/activity/heartbeat', ['seconds' => 30, 'source' => 'web'])
        ->assertNoContent();

    $this->assertDatabaseHas('user_activity_days', [
        'user_id' => $user->id,
        'date' => '2026-08-04',
        'seconds_via_web' => 30,
    ]);
});

// ──────────────────────────────────────────────────
// Page wiring: where the TWA cold launch lands. Guests reach the welcome page,
// signed-in users the piggy banks index (#502). Both carry the heartbeat script,
// the welcome page through its own markup and the index through layouts/app.
// ──────────────────────────────────────────────────

it('loads the heartbeat script on the welcome page for guests', function () {
    $this->get('/en')
        ->assertOk()
        ->assertSee('activity-heartbeat', false)
        ->assertDontSee('heartbeat-url', false);
});

it('loads the heartbeat script and endpoint meta on the welcome page when authenticated', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);

    $this->actingAs($user)
        ->get('/en')
        ->assertOk()
        ->assertSee('activity-heartbeat', false)
        ->assertSee('heartbeat-url', false);
});

it('loads the heartbeat script and endpoint meta on the piggy banks index', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);

    $this->actingAs($user)
        ->get('/en/piggy-banks')
        ->assertOk()
        ->assertSee('activity-heartbeat', false)
        ->assertSee('heartbeat-url', false);
});

// ──────────────────────────────────────────────────
// Validation
// ──────────────────────────────────────────────────

it('rejects invalid payloads', function (array $payload) {
    $user = User::factory()->create(['timezone' => 'UTC']);

    $this->actingAs($user)
        ->postJson('/activity/heartbeat', $payload)
        ->assertUnprocessable();
})->with([
    'missing seconds' => [['source' => 'web']],
    'negative seconds' => [['seconds' => -5, 'source' => 'web']],
    'seconds above the interval ceiling' => [['seconds' => 300, 'source' => 'web']],
    'missing source' => [['seconds' => 30]],
    'unknown source' => [['seconds' => 30, 'source' => 'desktop']],
]);

// ──────────────────────────────────────────────────
// Session saving (#801): a heartbeat that overlaps another request must not
// write its older copy of the session over that request's change. This also
// guards DoNotSaveSession, which relies on Store::setHandler() and
// NullSessionHandler, neither of which Laravel documents.
// ──────────────────────────────────────────────────

/**
 * Stands in for an overlapping request (pick-date step 3 clearing the plan) that
 * saves its session while the request under test is still running: after the
 * request's own work, and before StartSession saves at the end of it.
 *
 * @return object{handler: SessionHandlerInterface, sessionId: ?string}
 */
function simulateOverlappingSessionWrite(): object
{
    $state = (object) [
        'handler' => app('session')->driver()->getHandler(),
        'sessionId' => null,
    ];

    app()->instance('test.overlapping-session-write', new class($state)
    {
        public function __construct(private object $state) {}

        public function handle(Request $request, Closure $next): mixed
        {
            $response = $next($request);

            $this->state->sessionId = $request->session()->getId();
            $this->state->handler->write($this->state->sessionId, 'written by the overlapping request');

            return $response;
        }
    });

    app(Kernel::class)->appendMiddlewareToGroup('web', 'test.overlapping-session-write');

    return $state;
}

it('leaves a session change made by an overlapping request in place', function () {
    $user = User::factory()->create(['timezone' => 'UTC']);
    $overlap = simulateOverlappingSessionWrite();

    $this->actingAs($user)
        ->withSession(['pick_date_plan' => 'monthly'])
        ->postJson('/activity/heartbeat', ['seconds' => 30, 'source' => 'web'])
        ->assertNoContent();

    expect($overlap->sessionId)->not->toBeNull()
        ->and($overlap->handler->read($overlap->sessionId))->toBe('written by the overlapping request');
});

it('overwrites an overlapping session change on a route that saves the session', function () {
    Route::middleware('web')->post('/__session-saving-probe', fn () => response()->noContent());
    $overlap = simulateOverlappingSessionWrite();

    $this->withSession(['pick_date_plan' => 'monthly'])
        ->post('/__session-saving-probe')
        ->assertNoContent();

    expect($overlap->sessionId)->not->toBeNull()
        ->and($overlap->handler->read($overlap->sessionId))->not->toBe('written by the overlapping request')
        ->toContain('pick_date_plan');
});

// ──────────────────────────────────────────────────
// Guest heartbeat (#1050): signing out unloads the page, and its last heartbeat
// arrives as a guest. The auth middleware answers a refused guest post by keeping
// the Referer as the page to open after the next sign-in. The heartbeat must not
// store that, or the next sign-in lands on the page the previous account left.
// Both tests read the stored session through the handler captured before
// DoNotSaveSession can swap it. The second is the control: the same post on a
// route behind auth does store the Referer.
// ──────────────────────────────────────────────────

it('stores no intended URL when a guest heartbeat is refused', function () {
    $handler = app('session')->driver()->getHandler();

    $this->withHeader('Referer', 'http://localhost/en/piggy-banks/11')
        ->post('/activity/heartbeat', ['seconds' => 3, 'source' => 'web'])
        ->assertUnauthorized();

    expect(session()->has('url.intended'))->toBeFalse();

    expect($handler->read(session()->getId()))->not->toContain('intended');
});

it('stores the Referer as the intended URL when a guest post is refused on a route that saves the session', function () {
    Route::middleware(['web', 'auth'])->post('/__guest-post-probe', fn () => response()->noContent());
    $handler = app('session')->driver()->getHandler();

    $this->withHeader('Referer', 'http://localhost/en/piggy-banks/11')
        ->post('/__guest-post-probe')
        ->assertRedirect();

    expect($handler->read(session()->getId()))
        ->toContain('intended')
        ->toContain('piggy-banks/11');
});
