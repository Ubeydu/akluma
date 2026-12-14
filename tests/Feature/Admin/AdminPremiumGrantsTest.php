<?php

use App\Mail\PremiumGiftMail;
use App\Models\PremiumGrant;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;

use function Pest\Laravel\actingAs;

/*
 * The Premium card on the admin user page (#984): grant history, gifting with or without
 * an email, starting a gift when current Premium ends, and revoking gifts (never purchases).
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-03 12:00:00'));
    Mail::fake();
    $this->admin = User::factory()->admin()->create(['name' => 'Owner']);
});

afterEach(function () {
    Carbon::setTestNow();
});

function giftForm(array $overrides = []): array
{
    return array_merge(['months' => 1, 'starts' => 'now', 'campaign' => 'x-thread-nov', 'note' => 'Thanks', 'notify' => '1'], $overrides);
}

it('refuses non-admins', function () {
    $user = User::factory()->create();
    $grant = PremiumGrant::factory()->for($user)->create();

    actingAs($user)->post("/admin/users/{$user->id}/premium-grants", giftForm())->assertForbidden();
    actingAs($user)->patch("/admin/users/{$user->id}/premium-grants/{$grant->id}/revoke", ['reason' => 'x'])->assertForbidden();

    expect(PremiumGrant::count())->toBe(1);
});

it('shows no premium and no grants for a user without any', function () {
    $user = User::factory()->create();

    actingAs($this->admin)->get("/admin/users/{$user->id}")->assertOk()
        ->assertSee('No Premium')
        ->assertSee('No grants yet.')
        ->assertDontSee('When current Premium ends');
});

it('lists every grant with its source, dates and giver', function () {
    $user = User::factory()->create();
    PremiumGrant::factory()->for($user)->create(['campaign' => 'launch-2026', 'starts_at' => now()->subDay(), 'ends_at' => now()->addYear()]);
    PremiumGrant::factory()->for($user)->purchase()->create(['provider_reference' => 'txn_abc', 'starts_at' => now()->subDays(2), 'ends_at' => now()->addMonth()]);
    PremiumGrant::factory()->for($user)->revoked()->create(['campaign' => 'x-old', 'granted_by' => $this->admin->id, 'note' => 'Bug report', 'revoke_reason' => 'Wrong user']);

    actingAs($this->admin)->get("/admin/users/{$user->id}")->assertOk()
        ->assertSee('Active until Nov 3, 2027')
        ->assertSee('launch-2026')
        ->assertSee('by command')
        ->assertSee('txn_abc')
        ->assertSee('refund via provider')
        ->assertSee('by Owner')
        ->assertSee('Bug report')
        ->assertSee('Wrong user')
        ->assertSee('When current Premium ends (Nov 3, 2027)');
});

it('shows the premium card on the admin\'s own account', function () {
    actingAs($this->admin)->get("/admin/users/{$this->admin->id}")->assertOk()
        ->assertSee('Gift Premium')
        ->assertSee('You cannot modify your own account.');
});

it('gifts premium from now and emails the user', function () {
    $user = User::factory()->create(['language' => 'tr']);

    actingAs($this->admin)->from("/admin/users/{$user->id}")
        ->post("/admin/users/{$user->id}/premium-grants", giftForm(['months' => 3]))
        ->assertRedirect("/admin/users/{$user->id}")
        ->assertSessionHas('success');

    $grant = $user->premiumGrants()->sole();

    expect($grant->campaign)->toBe('x-thread-nov')
        ->and($grant->granted_by)->toBe($this->admin->id)
        ->and($grant->note)->toBe('Thanks')
        ->and($grant->starts_at->equalTo(now()))->toBeTrue()
        ->and($grant->ends_at->equalTo(now()->addMonthsNoOverflow(3)))->toBeTrue()
        ->and($user->hasPremium())->toBeTrue();

    Mail::assertSent(PremiumGiftMail::class, fn (PremiumGiftMail $mail) => $mail->hasTo($user->email) && $mail->locale === 'tr');
});

it('gifts without an email when the box is unticked', function () {
    $user = User::factory()->create();

    actingAs($this->admin)->post("/admin/users/{$user->id}/premium-grants", giftForm(['notify' => null]));

    expect($user->hasPremium())->toBeTrue();
    Mail::assertNothingSent();
});

it('starts a gift when current premium ends', function () {
    $user = User::factory()->create();
    PremiumGrant::factory()->for($user)->create(['starts_at' => now()->subMonth(), 'ends_at' => now()->addMonth()]);

    actingAs($this->admin)->post("/admin/users/{$user->id}/premium-grants", giftForm(['starts' => 'after_current', 'months' => 2]));

    $gift = $user->premiumGrants()->where('campaign', 'x-thread-nov')->sole();

    expect($gift->starts_at->equalTo(now()->addMonth()))->toBeTrue()
        ->and($gift->ends_at->equalTo(now()->addMonth()->addMonthsNoOverflow(2)))->toBeTrue();
});

it('refuses to start after current premium when there is no end to start from', function (bool $lifetime) {
    $user = User::factory()->create();
    if ($lifetime) {
        PremiumGrant::factory()->for($user)->lifetime()->create();
    }

    actingAs($this->admin)->post("/admin/users/{$user->id}/premium-grants", giftForm(['starts' => 'after_current']))
        ->assertSessionHas('error');

    expect($user->premiumGrants()->where('campaign', 'x-thread-nov')->exists())->toBeFalse();
})->with(['no premium' => false, 'lifetime grant' => true]);

it('hides the follow-on option for a user with a lifetime grant', function () {
    $user = User::factory()->create();
    PremiumGrant::factory()->for($user)->lifetime()->create();

    actingAs($this->admin)->get("/admin/users/{$user->id}")
        ->assertSee('Active, no end date')
        ->assertDontSee('When current Premium ends');
});

it('validates the gift form', function (array $overrides, string $field) {
    $user = User::factory()->create();

    actingAs($this->admin)->post("/admin/users/{$user->id}/premium-grants", giftForm($overrides))
        ->assertSessionHasErrors($field);

    expect(PremiumGrant::count())->toBe(0);
})->with([
    'no campaign' => [['campaign' => ''], 'campaign'],
    'zero months' => [['months' => 0], 'months'],
    'unknown start' => [['starts' => 'later'], 'starts'],
]);

it('revokes a gift with a reason', function () {
    $user = User::factory()->create();
    $grant = PremiumGrant::factory()->for($user)->create();

    actingAs($this->admin)->patch("/admin/users/{$user->id}/premium-grants/{$grant->id}/revoke", ['reason' => 'Sent to the wrong account'])
        ->assertSessionHas('success');

    expect($grant->fresh()->revoked_at)->not->toBeNull()
        ->and($grant->fresh()->revoke_reason)->toBe('Sent to the wrong account')
        ->and($user->hasPremium())->toBeFalse();
});

it('needs a reason to revoke', function () {
    $user = User::factory()->create();
    $grant = PremiumGrant::factory()->for($user)->create();

    actingAs($this->admin)->patch("/admin/users/{$user->id}/premium-grants/{$grant->id}/revoke", ['reason' => ''])
        ->assertSessionHasErrors('reason');

    expect($grant->fresh()->revoked_at)->toBeNull();
});

it('refuses to revoke a purchase', function () {
    $user = User::factory()->create();
    $grant = PremiumGrant::factory()->for($user)->purchase()->create();

    actingAs($this->admin)->patch("/admin/users/{$user->id}/premium-grants/{$grant->id}/revoke", ['reason' => 'x'])
        ->assertSessionHas('error');

    expect($grant->fresh()->revoked_at)->toBeNull();
});

it('refuses a grant that belongs to another user', function () {
    $user = User::factory()->create();
    $grant = PremiumGrant::factory()->create();

    actingAs($this->admin)->patch("/admin/users/{$user->id}/premium-grants/{$grant->id}/revoke", ['reason' => 'x'])
        ->assertNotFound();

    expect($grant->fresh()->revoked_at)->toBeNull();
});
