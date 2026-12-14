<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

// ──────────────────────────────────────────────────
// Every write path goes through the mutator
// ──────────────────────────────────────────────────

test('email registration stores the canonical name when the browser reports an alias', function () {
    $this->post('/en/register', [
        'name' => 'Test User',
        'email' => 'alias@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'timezone' => 'Asia/Calcutta',
        'terms' => true,
        'privacy' => true,
    ]);

    $this->assertDatabaseHas('users', [
        'email' => 'alias@example.com',
        'timezone' => 'Asia/Kolkata',
    ]);
});

test('email registration falls back to UTC when the browser reports nonsense', function () {
    $this->post('/en/register', [
        'name' => 'Test User',
        'email' => 'nonsense@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'timezone' => 'Not/A/Zone',
        'terms' => true,
        'privacy' => true,
    ]);

    $this->assertDatabaseHas('users', [
        'email' => 'nonsense@example.com',
        'timezone' => 'UTC',
    ]);
});

test('google signup stores the canonical name when the session carries an alias', function () {
    $googleUser = new SocialiteUser;
    $googleUser->id = '987654321';
    $googleUser->name = 'Alias User';
    $googleUser->email = 'googlealias@example.com';
    $googleUser->map(['id' => '987654321', 'name' => 'Alias User', 'email' => 'googlealias@example.com']);

    $provider = $this->mock(Provider::class);
    $provider->shouldReceive('user')->andReturn($googleUser);
    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

    $this->withSession([
        'google_timezone' => 'America/Buenos_Aires',
        'google_language' => 'en',
    ])->get(route('auth.google.callback'));

    $this->assertDatabaseHas('users', [
        'email' => 'googlealias@example.com',
        'timezone' => 'America/Argentina/Buenos_Aires',
    ]);
});

test('the update-timezone endpoint cannot store a value that would break the account', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    $this->actingAs($user)
        ->post(route('localized.update-timezone', ['locale' => 'en']), ['timezone' => 'Not/A/Zone'])
        ->assertSessionHasErrors('timezone');

    expect($user->fresh()->timezone)->toBe('Europe/Paris');
});

test('the update-timezone endpoint canonicalises a deprecated alias', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    $this->actingAs($user)
        ->post(route('localized.update-timezone', ['locale' => 'en']), ['timezone' => 'Asia/Katmandu']);

    expect($user->fresh()->timezone)->toBe('Asia/Kathmandu');
});

// ──────────────────────────────────────────────────
// The mutator itself, independent of any route
// ──────────────────────────────────────────────────

test('the model normalises on create and on update', function () {
    $user = User::factory()->create(['timezone' => 'America/Indianapolis']);

    expect($user->timezone)->toBe('America/Indiana/Indianapolis');

    $user->update(['timezone' => 'US/Eastern']);

    expect($user->fresh()->timezone)->toBe('America/New_York');
});

test('a canonical timezone is stored unchanged', function () {
    $user = User::factory()->create(['timezone' => 'Pacific/Auckland']);

    expect($user->fresh()->timezone)->toBe('Pacific/Auckland');
});

// ──────────────────────────────────────────────────
// The regression this issue is really about
// ──────────────────────────────────────────────────

test('an authenticated request succeeds for a user whose browser reported an alias', function () {
    $user = User::factory()->create(['timezone' => 'Asia/Calcutta']);

    $response = $this->actingAs($user)->get('/en/dashboard');

    $response->assertSuccessful();
});

// ──────────────────────────────────────────────────
// Rows written before the mutator existed
// ──────────────────────────────────────────────────

/**
 * These use a string no host can resolve rather than one of the four real production
 * aliases. Whether Asia/Calcutta throws depends on the machine (Ubuntu 22.04 resolves it,
 * the Sail container does not), so asserting on it would make the suite pass or fail by
 * environment. 'Not/A/Zone' fails everywhere and exercises the same code path.
 */
function legacyTimezoneRow(string $timezone): User
{
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    DB::table('users')->where('id', $user->id)->update(['timezone' => $timezone]);

    return $user->fresh();
}

function runTimezoneBackfill(): void
{
    $migration = require database_path('migrations/2026_08_20_145000_normalize_existing_user_timezones.php');

    $migration->up();
}

/**
 * Before #480 the dashboard handed the raw stored value to Carbon and threw for such a
 * row. It now resolves "today" through TimezoneHelper::localNow(), which falls back to
 * UTC. The piggy bank views still read the raw value, so the backfill below is still
 * what makes such an account usable everywhere.
 */
test('the dashboard loads for a row written outside Eloquent with an unusable timezone', function () {
    $user = legacyTimezoneRow('Not/A/Zone');

    $this->actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful();
});

test('the backfill repairs a row that would otherwise break the account', function () {
    $user = legacyTimezoneRow('Not/A/Zone');

    runTimezoneBackfill();

    expect($user->fresh()->timezone)->toBe('UTC');

    $this->actingAs($user->fresh())
        ->get('/en/dashboard')
        ->assertSuccessful();
});

test('the backfill rewrites a deprecated alias to its canonical name', function () {
    $user = legacyTimezoneRow('Asia/Calcutta');

    runTimezoneBackfill();

    expect($user->fresh()->timezone)->toBe('Asia/Kolkata');
});

test('the backfill leaves canonical rows untouched and is safe to run twice', function () {
    $user = User::factory()->create(['timezone' => 'Pacific/Auckland']);

    runTimezoneBackfill();
    runTimezoneBackfill();

    expect($user->fresh()->timezone)->toBe('Pacific/Auckland');
});

test('the backfill ignores rows with no timezone at all', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    DB::table('users')->where('id', $user->id)->update(['timezone' => null]);

    runTimezoneBackfill();

    expect($user->fresh()->timezone)->toBeNull();
});

/**
 * The migration pages with chunk(), which is OFFSET/LIMIT based. That skips records when
 * the callback makes rows stop matching the WHERE clause. It does not here, because the
 * filter is whereNotNull('timezone') and every update writes a non-null value, but this
 * runs against production so the guarantee is asserted rather than argued.
 */
test('the backfill repairs every row across a chunk boundary', function () {
    $ids = [];

    for ($i = 0; $i < 250; $i++) {
        $ids[] = User::factory()->create()->id;
    }

    DB::table('users')->whereIn('id', $ids)->update(['timezone' => 'Not/A/Zone']);

    expect(DB::table('users')->whereIn('id', $ids)->where('timezone', 'Not/A/Zone')->count())->toBe(250);

    runTimezoneBackfill();

    expect(DB::table('users')->whereIn('id', $ids)->where('timezone', 'Not/A/Zone')->count())->toBe(0)
        ->and(DB::table('users')->whereIn('id', $ids)->where('timezone', 'UTC')->count())->toBe(250);
});

// ──────────────────────────────────────────────────
// A fallback to UTC must never be silent
// ──────────────────────────────────────────────────

test('the mutator logs when it cannot resolve a reported timezone', function () {
    Log::spy();

    User::factory()->create(['timezone' => 'Not/A/Zone']);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'Unresolvable timezone')
            && $context['reported'] === 'Not/A/Zone')
        ->once();
});

test('the mutator stays quiet for a timezone it can resolve', function () {
    Log::spy();

    User::factory()->create(['timezone' => 'Asia/Calcutta']);

    Log::shouldNotHaveReceived('warning');
});
