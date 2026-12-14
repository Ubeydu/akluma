<?php

use App\Models\PremiumGrant;
use App\Models\PremiumSubscription;
use App\Models\User;
use Illuminate\Support\Carbon;

/*
 * The Premium card on Profile (#984): first on the page while the user has Premium,
 * with the end date in their timezone and language, a Gift badge for a gift, the premium
 * features from the catalogue, and no purchase wording.
 */

/**
 * A UTC moment in the app timezone, the way Eloquent needs it to store the same moment.
 */
function premiumCardUtc(string $time): Carbon
{
    return Carbon::parse($time, 'UTC')->setTimezone(config('app.timezone'));
}

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-03 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('shows a gift with its end date in the user\'s timezone, first on the page', function () {
    $user = User::factory()->create(['timezone' => 'Pacific/Auckland', 'language' => 'en']);
    PremiumGrant::factory()->for($user)->create(['ends_at' => premiumCardUtc('2027-11-03 12:00:00')]);

    $this->actingAs($user)->get('/en/profile')->assertOk()
        ->assertSee('data-premium-status', false)
        ->assertSee('You have Premium until 4 November 2027.')
        ->assertSee('>Gift</span>', false)
        ->assertSeeInOrder(['data-premium-status', 'New piggy banks start in this currency.'], false);
});

it('shows a paid period without the Gift badge', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    PremiumGrant::factory()->for($user)->purchase()->create(['ends_at' => premiumCardUtc('2026-12-03 12:00:00')]);

    $this->actingAs($user)->get('/en/profile')->assertOk()
        ->assertSee('You have Premium until 3 December 2026.')
        ->assertDontSee('>Gift</span>', false);
});

it('shows a gift with no end', function () {
    $user = User::factory()->create(['language' => 'en']);
    PremiumGrant::factory()->for($user)->lifetime()->create();

    $this->actingAs($user)->get('/en/profile')->assertOk()
        ->assertSee('You have Premium with no end date.');
});

it('lists the premium features, linking those with a page, and sells nothing', function () {
    $user = User::factory()->withPremium()->create(['language' => 'en']);

    $html = $this->actingAs($user)->get('/en/profile')->assertOk()->getContent();
    $card = str($html)->after('data-premium-status')->before('</section>')->toString();

    expect($card)
        ->toContain('href="'.localizedRoute('localized.statistics', [], 'en').'"')
        ->toContain('href="'.localizedRoute('localized.statistics', [], 'en').'#saving-load"')
        ->toContain('Inviting people into a shared piggy bank, on each piggy bank&#039;s page')
        ->not->toContain('pricing')
        ->not->toContain('$');
});

it('is hidden without premium', function (string $state) {
    $user = User::factory()->create(['language' => 'en']);
    if ($state !== 'none') {
        PremiumGrant::factory()->for($user)->{$state}()->create();
    }

    $this->actingAs($user)->get('/en/profile')->assertOk()
        ->assertDontSee('data-premium-status', false);
})->with(['none', 'expired', 'revoked']);

it('words a subscription as the Pricing page does, without the Gift badge', function (array $state, string $sentence) {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    PremiumGrant::factory()->for($user)->purchase()->create(['ends_at' => premiumCardUtc('2026-12-03 12:00:00')]);
    PremiumSubscription::factory()->for($user)->create(array_map(
        fn ($value) => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2} /', $value) ? premiumCardUtc($value) : $value,
        $state,
    ));

    $card = str($this->actingAs($user)->get('/en/profile')->assertOk()->getContent())->after('data-premium-status')->before('</section>')->toString();

    expect(html_entity_decode($card, ENT_QUOTES))->toContain($sentence)
        ->and($card)->not->toContain('>Gift</span>');
})->with([
    'renewing' => [['next_billed_at' => '2026-12-03 12:00:00'], 'You have Premium. It renews automatically on 3 December 2026.'],
    'cancelling' => [
        ['next_billed_at' => null, 'scheduled_cancel_at' => '2026-12-03 12:00:00', 'cancel_requested_at' => '2026-11-02 09:00:00'],
        'You have Premium until 3 December 2026. You cancelled your subscription on 2 November 2026, so you will not be charged again.',
    ],
    'paused' => [['status' => 'paused', 'next_billed_at' => null], "Your subscription is on hold. Write to me from the chat and I'll sort it out."],
]);

it('shows a past-due subscriber why Premium is on hold, even with no grant today', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    PremiumGrant::factory()->for($user)->purchase()->expired()->create();
    PremiumSubscription::factory()->pastDue()->for($user)->create(['past_due_since' => premiumCardUtc('2026-11-01 12:05:00')]);

    $this->actingAs($user)->get('/en/profile')->assertOk()
        ->assertSee('data-premium-standing="past_due"', false)
        ->assertSee('Premium is on hold. Your payment on 1 November 2026 did not go through.');
});

it('shows the subscriber buttons behind data-purchase only while selling', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    PremiumSubscription::factory()->for($user)->create();

    config(['features.premium_enforced' => true]);
    $selling = $this->actingAs($user)->get('/en/profile')->getContent();

    expect($selling)->toContain('<div data-purchase class="mt-4 flex flex-col gap-3">')
        ->and($selling)->toContain('data-subscription-actions="renewing"')
        ->and($selling)->toContain('Change payment card');

    config(['features.premium_enforced' => false]);
    $notSelling = $this->actingAs($user)->get('/en/profile')->getContent();

    expect($notSelling)->toContain('You have Premium. It renews automatically on')
        ->and($notSelling)->not->toContain('data-subscription-actions');
});

it('is translated', function (string $locale, string $path, string $until, string $badge) {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => $locale]);
    PremiumGrant::factory()->for($user)->create(['ends_at' => premiumCardUtc('2027-11-03 12:00:00')]);

    $this->actingAs($user)->get($path)->assertOk()
        ->assertSee($until)
        ->assertSee(">{$badge}</span>", false);
})->with([
    'fr' => ['fr', '/fr/profil', "Vous avez Premium jusqu'au 3 novembre 2027.", 'Cadeau'],
    'tr' => ['tr', '/tr/profilim', "3 Kasım 2027 tarihine kadar Premium'un var.", 'Hediye'],
]);

/*
 * The free-plan card (#1031, #1017): for a user who never had Premium or whose Premium ended,
 * while selling is on. Its text shows in the Play app too; only the button is a purchase element.
 */
it('shows a user without Premium the free plan, what Premium adds and a way to Pricing', function () {
    config()->set('features.premium_enforced', true);
    $user = User::factory()->create(['language' => 'en']);

    $content = $this->actingAs($user)->get('/en/profile')->assertOk()->getContent();
    $card = substr($content, strpos($content, 'data-premium-free-plan'));

    expect($card)->toContain('Free plan')
        ->toContain('You&#039;re on the free plan. Premium adds:')
        ->toContain('Statistics: the money you put in and took out each week, month and year')
        ->toContain('Inviting people into a shared piggy bank')
        ->toMatch('#<a data-purchase href="'.preg_quote(localizedRoute('localized.pricing'), '#').'"[^>]*>\s*See Premium\s*</a>#')
        ->and($content)->toContain('<section data-premium-free-plan>')
        ->and($content)->not->toContain('data-premium-status');
});

it('shows the free-plan card to a user whose Premium ended', function () {
    config()->set('features.premium_enforced', true);
    $user = User::factory()->has(PremiumGrant::factory()->expired(), 'premiumGrants')->create(['language' => 'en']);

    $this->actingAs($user)->get('/en/profile')->assertOk()
        ->assertSee('data-premium-free-plan', false)
        ->assertDontSee('data-premium-status', false);
});

it('shows no free-plan card while selling is off, or to a user with Premium', function () {
    $this->actingAs(User::factory()->create(['language' => 'en']))->get('/en/profile')->assertOk()
        ->assertDontSee('data-premium-free-plan', false);

    config()->set('features.premium_enforced', true);
    $this->actingAs(User::factory()->withPremium()->create(['language' => 'en']))->get('/en/profile')->assertOk()
        ->assertDontSee('data-premium-free-plan', false)
        ->assertSee('data-premium-status', false);
});
