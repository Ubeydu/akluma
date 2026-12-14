<?php

use App\Enums\PiggyBankEventType;
use App\Http\Controllers\PiggyBankShareController;
use App\Models\PiggyBank;
use App\Models\PiggyBankEvent;
use App\Models\PiggyBankInvite;
use App\Models\User;
use App\Services\AccountSignInService;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

use function Pest\Laravel\actingAs;

/*
 * Joining a shared piggy bank from an invite link (#576). The link opens the page at
 * /join/{token}, which names the owner in its preview tags, loads no analytics and swaps
 * its address for the clean /join. A signed-out visitor signs in or up by any route and
 * comes back to /join. Joining re-checks every refusal under a lock, saves the name the
 * others will see, sets shared_at once, uses up the link and logs the event.
 */

beforeEach(function () {
    app()->setLocale('en');
    config(['services.plausible.enabled' => true, 'services.plausible.script_id' => 'pa-test123']);
});

const KEY = PiggyBankShareController::PENDING_INVITE_SESSION_KEY;

function joinTestInvite(array $piggyBankAttributes = []): array
{
    $owner = User::factory()->create(['name' => 'Ayşe Demir', 'timezone' => 'UTC']);
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->withTarget(2000)
        ->create(['name' => 'Rome trip', 'currency' => 'EUR', ...$piggyBankAttributes]);
    $invite = PiggyBankInvite::factory()->for($piggyBank)->create();

    return [$owner, $piggyBank, $invite, $invite->token_encrypted];
}

// ──────────────────────────────────────────────────
// The page from a link
// ──────────────────────────────────────────────────

it('shows a signed-out visitor the invite, keeps it in the session and protects the address', function () {
    [, , $invite, $token] = joinTestInvite();

    $response = $this->get("/en/join/$token")
        ->assertOk()
        ->assertSee('Ayşe Demir')
        ->assertSee('Rome trip')
        ->assertSee(localizedRoute('localized.register'), false)
        ->assertSee(localizedRoute('localized.login'), false)
        ->assertSee("history.replaceState(null, '', ".json_encode(localizedRoute('localized.join')).')', false)
        ->assertDontSee('/stats/js', false)
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertSessionHas(KEY, $invite->id);

    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('names the owner in the preview tags and never the piggy bank', function () {
    [, , , $token] = joinTestInvite();

    $html = $this->get("/en/join/$token")->getContent();

    preg_match_all('/<meta (?:property|name)="(?:og|twitter):(?:title|description)" content="([^"]*)"/', $html, $matches);

    expect($matches[1])->not->toBeEmpty()
        ->and(implode(' ', $matches[1]))->toContain('Ayşe Demir')
        ->and(implode(' ', $matches[1]))->not->toContain('Rome trip');
});

it('shows the same invite at the clean address, with analytics back on for a guest', function () {
    [, , $invite, $token] = joinTestInvite();
    $this->get("/en/join/$token");

    $this->get('/en/join')
        ->assertOk()
        ->assertSee('Rome trip')
        ->assertSee('/stats/js', false)
        ->assertDontSee('history.replaceState', false);
});

it('opens a link at the Turkish address', function () {
    [, , , $token] = joinTestInvite();

    $this->get("/tr/katil/$token")->assertOk()->assertSee('Rome trip');
});

it('shows the not-working page for an unknown token or an empty session', function () {
    $this->get('/en/join/'.str_repeat('a', 22))->assertNotFound()->assertSee(__('join_invalid_title'));
    $this->get('/en/join')->assertNotFound()->assertSee(__('join_invalid_title'));
});

it('limits how often the page can be opened', function () {
    [, , , $token] = joinTestInvite();

    foreach (range(1, 30) as $ignored) {
        $this->get("/en/join/$token")->assertOk();
    }

    $this->get("/en/join/$token")->assertStatus(429);
});

// ──────────────────────────────────────────────────
// Coming back after signing in or up
// ──────────────────────────────────────────────────

it('brings a visitor back to the invite after a password login, in their language', function () {
    [, , , $token] = joinTestInvite();
    $user = User::factory()->create(['language' => 'tr']);
    $this->get("/en/join/$token");

    $this->post('/en/login', ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(localizedRoute('localized.join', [], 'tr'));
});

it('brings a visitor back to the invite after registering with a password', function () {
    [, , , $token] = joinTestInvite();
    $this->get("/en/join/$token");

    $this->post('/en/register', [
        'name' => 'Can Yılmaz',
        'email' => 'can@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => true,
        'privacy' => true,
    ])->assertRedirect(localizedRoute('localized.join', [], 'en'));
});

it('brings a visitor back to the invite after a google sign-in', function () {
    [, , , $token] = joinTestInvite();
    $this->get("/en/join/$token");

    $googleUser = new SocialiteUser;
    $googleUser->id = '576000001';
    $googleUser->name = 'Can Yılmaz';
    $googleUser->email = 'can-google@example.com';
    $googleUser->map(['id' => '576000001', 'name' => 'Can Yılmaz', 'email' => 'can-google@example.com']);

    $provider = $this->mock(Provider::class);
    $provider->shouldReceive('user')->andReturn($googleUser);
    Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

    $this->withSession(['google_language' => 'fr'])
        ->get(route('auth.google.callback'))
        ->assertRedirect(localizedRoute('localized.join', [], 'fr'));
});

it('brings a visitor back to the invite after an email code sign-in', function () {
    [, , $invite] = joinTestInvite();
    $user = User::factory()->create(['language' => 'en']);

    $this->withSession([KEY => $invite->id]);

    expect(app(AccountSignInService::class)->completeSignIn($user)->getTargetUrl())
        ->toBe(localizedRoute('localized.join', [], 'en'));
});

it('lets a guest\'s half-made classic piggy bank win over the invite, as the classic stash always does', function () {
    [, , $invite] = joinTestInvite();
    $user = User::factory()->create(['language' => 'en']);

    $this->withSession([KEY => $invite->id, 'pending_classic_piggy_bank' => ['name' => 'Bike', 'currency' => 'EUR']])
        ->post('/en/login', ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(localizedRoute('localized.piggy-banks.index', [], 'en'));
});

// ──────────────────────────────────────────────────
// Joining
// ──────────────────────────────────────────────────

it('shows a signed-in visitor the name field filled with their current name', function () {
    [, , , $token] = joinTestInvite();
    $user = User::factory()->create(['name' => 'can.yilmaz93']);

    actingAs($user)->get("/en/join/$token")
        ->assertOk()
        ->assertSee('value="can.yilmaz93"', false)
        ->assertSee(__('join_button', ['name' => 'Rome trip']))
        ->assertSee(__('join_name_hint'));
});

it('joins: adds the member, saves the name, sets shared_at, uses up the link and logs it', function () {
    [, $piggyBank, $invite, $token] = joinTestInvite();
    $user = User::factory()->create(['name' => 'can.yilmaz93']);

    actingAs($user)->get("/en/join/$token");

    actingAs($user)->post('/en/join', ['name' => 'Can Yılmaz'])
        ->assertRedirect(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]))
        ->assertSessionHas('success')
        ->assertSessionMissing(KEY);

    $piggyBank->refresh();
    $invite->refresh();
    $event = PiggyBankEvent::where('piggy_bank_id', $piggyBank->id)->where('event_type', PiggyBankEventType::MemberJoined)->sole();

    expect($piggyBank->hasMember($user))->toBeTrue()
        ->and($user->fresh()->name)->toBe('Can Yılmaz')
        ->and($piggyBank->shared_at)->not->toBeNull()
        ->and($invite->accepted_by_user_id)->toBe($user->id)
        ->and($invite->accepted_at)->not->toBeNull()
        ->and($invite->token_encrypted)->toBeNull()
        ->and($event->actor_user_id)->toBe($user->id)
        ->and($event->new_values)->toEqual(['member_user_id' => $user->id]);
});

it('keeps the first shared_at when a second person joins', function () {
    [, $piggyBank, $first] = joinTestInvite();
    $second = PiggyBankInvite::factory()->for($piggyBank)->create();
    [$userA, $userB] = User::factory()->count(2)->create();

    actingAs($userA)->withSession([KEY => $first->id])->post('/en/join', ['name' => 'A']);
    $sharedAt = $piggyBank->fresh()->shared_at;
    $this->travel(1)->hours();
    actingAs($userB)->withSession([KEY => $second->id])->post('/en/join', ['name' => 'B']);

    expect($piggyBank->fresh()->shared_at->equalTo($sharedAt))->toBeTrue()
        ->and($piggyBank->fresh()->members)->toHaveCount(2);
});

it('requires a name', function () {
    [, $piggyBank, $invite] = joinTestInvite();
    $user = User::factory()->create();

    actingAs($user)->withSession([KEY => $invite->id])
        ->post('/en/join', ['name' => ''])
        ->assertSessionHasErrors('name');

    expect($piggyBank->fresh()->members)->toBeEmpty();
});

it('sends a Join with no invite in the session back to the page', function () {
    $user = User::factory()->create();

    actingAs($user)->post('/en/join', ['name' => 'Can'])->assertRedirect(localizedRoute('localized.join'));
});

// ──────────────────────────────────────────────────
// Refusals
// ──────────────────────────────────────────────────

it('refuses, says why and writes nothing', function (Closure $arrange, string $reason) {
    [$owner, $piggyBank, $invite, $token] = joinTestInvite();
    $user = $arrange($owner, $piggyBank, $invite) ?? User::factory()->create();
    $membersBefore = $piggyBank->members()->count();

    actingAs($user)->get("/en/join/$token")
        ->assertSee('data-join-refusal="'.$reason.'"', false)
        ->assertSessionMissing(KEY);

    // A Join posted anyway, with the invite id still in the session, is refused too
    actingAs($user)->withSession([KEY => $invite->id])->post('/en/join', ['name' => 'Someone'])
        ->assertRedirect(localizedRoute('localized.join'));

    expect($piggyBank->members()->count())->toBe($membersBefore)
        ->and(PiggyBankEvent::where('event_type', PiggyBankEventType::MemberJoined)->count())->toBe(0);
})->with([
    'the owner' => [fn (User $owner) => $owner, 'owner'],
    'an existing member' => [function (User $owner, PiggyBank $piggyBank) {
        $member = User::factory()->create();
        $piggyBank->members()->attach($member->id, ['joined_at' => now()]);

        return $member;
    }, 'member'],
    'a used link' => [fn (User $owner, PiggyBank $piggyBank, PiggyBankInvite $invite) => tap(null, fn () => $invite->forceFill(['accepted_at' => now()])->save()), 'used'],
    'a cancelled link' => [fn (User $owner, PiggyBank $piggyBank, PiggyBankInvite $invite) => tap(null, fn () => $invite->forceFill(['revoked_at' => now()])->save()), 'cancelled'],
    'an expired link' => [fn (User $owner, PiggyBank $piggyBank, PiggyBankInvite $invite) => tap(null, fn () => $invite->forceFill(['expires_at' => now()->subMinute()])->save()), 'expired'],
    'a done piggy bank' => [fn (User $owner, PiggyBank $piggyBank) => tap(null, fn () => $piggyBank->update(['status' => 'done'])), 'closed'],
    'a cancelled piggy bank' => [fn (User $owner, PiggyBank $piggyBank) => tap(null, fn () => $piggyBank->update(['status' => 'cancelled'])), 'closed'],
    'a full piggy bank' => [function (User $owner, PiggyBank $piggyBank) {
        foreach (User::factory()->count(PiggyBank::MAX_MEMBERS)->create() as $member) {
            $piggyBank->members()->attach($member->id, ['joined_at' => now()]);
        }
    }, 'full'],
]);

it('tells a signed-out visitor about a used link before they sign up', function () {
    [, , $invite, $token] = joinTestInvite();
    $invite->forceFill(['accepted_at' => now()])->save();

    $this->get("/en/join/$token")
        ->assertOk()
        ->assertSee('data-join-refusal="used"', false)
        ->assertDontSee(localizedRoute('localized.register'), false)
        ->assertSessionMissing(KEY);
});
