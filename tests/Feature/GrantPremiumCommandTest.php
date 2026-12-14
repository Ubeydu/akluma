<?php

use App\Mail\PremiumGiftMail;
use App\Models\PiggyBank;
use App\Models\PremiumGrant;
use App\Models\ScheduledSaving;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;

use function Pest\Laravel\actingAs;

/*
 * app:grant-premium (#984): gifts Premium to every account created before a cutoff,
 * once per campaign. Its first run is the launch free year (#968). Times are in the app
 * timezone, which the command names in its output.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-03 12:00:00'));
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * A user whose plans ask for a saving in the month the test later checks, so the saving
 * load has figures to show.
 */
function grantPremiumSavingUser(string $savingDate): User
{
    $user = User::factory()->create(['language' => 'en', 'timezone' => 'UTC']);
    $piggyBank = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR', 'selected_frequency' => 'months']);
    ScheduledSaving::factory()->for($piggyBank)->create(['saving_date' => $savingDate, 'amount' => 100]);

    return $user;
}

it('grants every account created before now, admins, suspended and excluded included', function () {
    $users = collect([
        User::factory()->create(),
        User::factory()->admin()->create(),
        User::factory()->suspended()->create(),
        User::factory()->excluded()->create(),
    ]);
    Carbon::setTestNow(now()->addMinute());

    $this->artisan('app:grant-premium', ['--campaign' => 'launch-2026', '--months' => 12])
        ->expectsOutput('Accounts created before 2026-11-03 12:01:00 '.config('app.timezone').': 4')
        ->expectsOutput('Gifts end: 2027-11-03 12:01:00 '.config('app.timezone'))
        ->expectsOutput('Granted: 4')
        ->assertSuccessful();

    expect($users->every(fn (User $user) => $user->hasPremium()))->toBeTrue()
        ->and(PremiumGrant::query()->where('campaign', 'launch-2026')->count())->toBe(4);
});

it('leaves out accounts created at or after the cutoff', function () {
    $before = User::factory()->create(['created_at' => '2026-11-01 09:59:59']);
    $atCutoff = User::factory()->create(['created_at' => '2026-11-01 10:00:00']);

    $this->artisan('app:grant-premium', ['--campaign' => 'x', '--months' => 1, '--created-before' => '2026-11-01 10:00:00'])
        ->expectsOutput('Granted: 1')
        ->assertSuccessful();

    expect($before->hasPremium())->toBeTrue()
        ->and($atCutoff->hasPremium())->toBeFalse();
});

it('grants nothing on a second run of the same campaign, even after a revoke', function () {
    $user = User::factory()->create();
    Carbon::setTestNow(now()->addMinute());
    $this->artisan('app:grant-premium', ['--campaign' => 'launch-2026', '--months' => 12])->assertSuccessful();
    $user->premiumGrants()->sole()->update(['revoked_at' => now()]);

    $this->artisan('app:grant-premium', ['--campaign' => 'launch-2026', '--months' => 12])
        ->expectsOutput('Already hold a launch-2026 grant: 1')
        ->expectsOutput('Granted: 0')
        ->assertSuccessful();

    expect(PremiumGrant::count())->toBe(1);
});

it('grants a user who holds a grant of another campaign', function () {
    $user = User::factory()->create();
    PremiumGrant::factory()->for($user)->create(['campaign' => 'x-thread-oct']);
    Carbon::setTestNow(now()->addMinute());

    $this->artisan('app:grant-premium', ['--campaign' => 'launch-2026', '--months' => 12])
        ->expectsOutput('Granted: 1')
        ->assertSuccessful();
});

it('writes nothing on a dry run', function () {
    User::factory()->count(2)->create();
    Carbon::setTestNow(now()->addMinute());

    $this->artisan('app:grant-premium', ['--campaign' => 'launch-2026', '--months' => 12, '--dry-run' => true])
        ->expectsOutput('Would grant: 2')
        ->assertSuccessful();

    expect(PremiumGrant::count())->toBe(0);
});

it('emails each user only with --notify', function (bool $notify, int $sent) {
    Mail::fake();
    User::factory()->count(2)->create();
    Carbon::setTestNow(now()->addMinute());

    $this->artisan('app:grant-premium', ['--campaign' => 'x', '--months' => 1, '--notify' => $notify])
        ->expectsOutput('Email to each user: '.($notify ? 'yes' : 'no'))
        ->assertSuccessful();

    Mail::assertSentCount($sent);
})->with([
    'with --notify' => [true, 2],
    'without' => [false, 0],
]);

it('grants gifts with no end with --lifetime', function () {
    User::factory()->create();
    Carbon::setTestNow(now()->addMinute());

    $this->artisan('app:grant-premium', ['--campaign' => 'friends', '--lifetime' => true])
        ->expectsOutput('Gifts end: never')
        ->assertSuccessful();

    expect(PremiumGrant::sole()->ends_at)->toBeNull();
});

it('ends a gift on the last day of a shorter month', function () {
    Carbon::setTestNow(Carbon::parse('2027-01-31 12:00:00'));
    User::factory()->create(['created_at' => '2026-12-01']);

    $this->artisan('app:grant-premium', ['--campaign' => 'x', '--months' => 1])
        ->expectsOutput('Gifts end: 2027-02-28 12:00:00 '.config('app.timezone'))
        ->assertSuccessful();
});

it('refuses bad options and writes nothing', function (array $options, string $error) {
    User::factory()->create();
    Carbon::setTestNow(now()->addMinute());

    $this->artisan('app:grant-premium', $options)
        ->expectsOutput($error)
        ->assertFailed();

    expect(PremiumGrant::count())->toBe(0);
})->with([
    'no campaign' => [['--months' => 12], '--campaign is required.'],
    'no length' => [['--campaign' => 'x'], 'Pass either --months or --lifetime.'],
    'both lengths' => [['--campaign' => 'x', '--months' => 1, '--lifetime' => true], 'Pass either --months or --lifetime.'],
    'zero months' => [['--campaign' => 'x', '--months' => 0], '--months must be a whole number of at least 1.'],
    'bad date' => [['--campaign' => 'x', '--months' => 1, '--created-before' => 'soon-ish'], '--created-before is not a date.'],
]);

it('gifts only the accounts named by --only (#1015)', function () {
    [$first, $second, $third] = User::factory()->count(3)->create()->all();
    Carbon::setTestNow(now()->addMinute());

    $this->artisan('app:grant-premium', ['--campaign' => 'launch-2026', '--months' => 12, '--only' => "$first->id,$third->id"])
        ->expectsOutput('Accounts created before 2026-11-03 12:01:00 '.config('app.timezone').': 3')
        ->expectsOutput('Picked by --only: 2')
        ->expectsOutput('Already hold a launch-2026 grant: 0')
        ->expectsOutput('Granted: 2')
        ->assertSuccessful();

    expect($first->hasPremium())->toBeTrue()
        ->and($second->hasPremium())->toBeFalse()
        ->and($third->hasPremium())->toBeTrue();
});

it('never gifts the accounts named by --except, and skips a holder without naming it (#1016)', function () {
    [$owner, $pilot, $third, $fourth] = User::factory()->count(4)->create()->all();
    PremiumGrant::factory()->for($pilot)->create(['campaign' => 'launch-2026']);
    Carbon::setTestNow(now()->addMinute());

    $this->artisan('app:grant-premium', ['--campaign' => 'launch-2026', '--months' => 12, '--except' => (string) $owner->id])
        ->expectsOutput('Accounts created before 2026-11-03 12:01:00 '.config('app.timezone').': 4')
        ->expectsOutput('Left out by --except: 1')
        ->expectsOutput('Already hold a launch-2026 grant: 1')
        ->expectsOutput('Granted: 2')
        ->assertSuccessful();

    expect($owner->hasPremium())->toBeFalse()
        ->and($third->hasPremium())->toBeTrue()
        ->and($fourth->hasPremium())->toBeTrue()
        ->and(PremiumGrant::query()->where('campaign', 'launch-2026')->count())->toBe(3);
});

it('leaves out an id that is in both --only and --except', function () {
    [$first, $second, $third, $fourth] = User::factory()->count(4)->create()->all();
    Carbon::setTestNow(now()->addMinute());

    $this->artisan('app:grant-premium', [
        '--campaign' => 'x', '--months' => 1,
        '--only' => "$first->id,$second->id,$third->id", '--except' => (string) $second->id,
    ])
        ->expectsOutput('Picked by --only: 3')
        ->expectsOutput('Left out by --except: 1')
        ->expectsOutput('Granted: 2')
        ->assertSuccessful();

    expect($first->hasPremium())->toBeTrue()
        ->and($second->hasPremium())->toBeFalse()
        ->and($third->hasPremium())->toBeTrue()
        ->and($fourth->hasPremium())->toBeFalse();
});

it('counts a dry run with --only and writes nothing', function () {
    $users = User::factory()->count(3)->create();
    Carbon::setTestNow(now()->addMinute());

    $this->artisan('app:grant-premium', ['--campaign' => 'launch-2026', '--months' => 12, '--only' => (string) $users[1]->id, '--dry-run' => true])
        ->expectsOutput('Picked by --only: 1')
        ->expectsOutput('Would grant: 1')
        ->assertSuccessful();

    expect(PremiumGrant::count())->toBe(0);
});

it('emails only the picked account with --only and --notify', function () {
    Mail::fake();
    [$picked, $other] = User::factory()->count(2)->create()->all();
    Carbon::setTestNow(now()->addMinute());

    $this->artisan('app:grant-premium', ['--campaign' => 'launch-2026', '--months' => 12, '--only' => (string) $picked->id, '--notify' => true])
        ->expectsOutput('Email to each user: yes')
        ->expectsOutput('Granted: 1')
        ->assertSuccessful();

    Mail::assertSentCount(1);
    Mail::assertSent(PremiumGiftMail::class, fn (PremiumGiftMail $mail) => $mail->hasTo($picked->email));
    Mail::assertNotSent(PremiumGiftMail::class, fn (PremiumGiftMail $mail) => $mail->hasTo($other->email));
});

it('reports a picked account that already holds the campaign grant', function () {
    $user = User::factory()->create();
    User::factory()->create();
    PremiumGrant::factory()->for($user)->create(['campaign' => 'launch-2026']);
    Carbon::setTestNow(now()->addMinute());

    $this->artisan('app:grant-premium', ['--campaign' => 'launch-2026', '--months' => 12, '--only' => (string) $user->id])
        ->expectsOutput('Already hold a launch-2026 grant: 1')
        ->expectsOutput('Granted: 0')
        ->assertSuccessful();

    expect(PremiumGrant::count())->toBe(1);
});

it('stops on an id no account created before the cutoff has, on a dry run too', function (string $flag, bool $dryRun) {
    $user = User::factory()->create(['created_at' => '2026-11-01 09:00:00']);
    $late = User::factory()->create(['created_at' => '2026-11-02 09:00:00']);
    $missing = $late->id + 1000;

    $this->artisan('app:grant-premium', [
        '--campaign' => 'x', '--months' => 1, '--created-before' => '2026-11-01 10:00:00',
        $flag => "$user->id,$late->id,$missing", '--dry-run' => $dryRun,
    ])
        ->expectsOutput("No account created before the cutoff has id: $late->id, $missing.")
        ->assertFailed();

    expect(PremiumGrant::count())->toBe(0);
})->with([
    '--only' => ['--only', false],
    '--except' => ['--except', false],
    '--only, dry run' => ['--only', true],
    '--except, dry run' => ['--except', true],
]);

it('refuses a value that is not a list of ids and writes nothing', function (string $flag, string $value) {
    User::factory()->count(2)->create();
    Carbon::setTestNow(now()->addMinute());

    $this->artisan('app:grant-premium', ['--campaign' => 'x', '--months' => 1, $flag => $value])
        ->expectsOutput('--only and --except take user ids separated by commas, e.g. 2,15.')
        ->assertFailed();

    expect(PremiumGrant::count())->toBe(0);
})->with(['--only', '--except'])->with([
    'empty' => '',
    'zero' => '0',
    'trailing comma' => '2,',
    'a word' => 'abc',
    'a space' => '1, 2',
    'negative' => '-1',
]);

it('refuses --only passed with no value instead of gifting everyone', function () {
    User::factory()->count(2)->create();
    Carbon::setTestNow(now()->addMinute());

    $this->artisan('app:grant-premium --campaign=x --months=1 --only')
        ->expectsOutput('--only and --except take user ids separated by commas, e.g. 2,15.')
        ->assertFailed();

    expect(PremiumGrant::count())->toBe(0);
});

it('keeps the launch year open for accounts from before it and locks later accounts (#968)', function () {
    config()->set('features.premium_enforced', true);
    $existing = grantPremiumSavingUser('2027-11-20');
    $existingBank = PiggyBank::factory()->for($existing)->classic()->create();
    Carbon::setTestNow(now()->addMinute());

    $this->artisan('app:grant-premium', ['--campaign' => 'launch-2026', '--months' => 12])->assertSuccessful();

    Carbon::setTestNow(now()->addMinute());
    $newcomer = grantPremiumSavingUser('2027-11-20');

    Carbon::setTestNow(now()->addMonthsNoOverflow(12)->subDay());

    actingAs($existing)->get('/en/statistics')->assertOk()
        ->assertDontSee('data-feature-locked', false)
        ->assertSee('data-saving-load-currency="EUR"', false);
    actingAs($existing)->post("/en/piggy-banks/$existingBank->id/invites")->assertSessionHas('new_invite_id');

    actingAs($newcomer)->get('/en/statistics')->assertForbidden()
        ->assertSee('data-feature-locked', false);

    Carbon::setTestNow(now()->addDays(2));

    actingAs($existing)->get('/en/statistics')->assertForbidden();
});
