<?php

use App\Models\PremiumGrant;
use App\Models\PremiumSubscription;
use App\Models\User;
use Carbon\Carbon;

/*
 * The Pricing page while Premium is on sale (#985): each viewer sees the sentence for their
 * standing, Buy only when buying would not charge them twice, and every selling element
 * hidden inside the Play app through data-purchase.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-04 12:00:00', 'UTC'));
    config(['features.premium_enforced' => true]);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * The selling block of the page: the element marked with data-pricing-standing.
 */
function sellingBlock(string $content): string
{
    preg_match('#<div data-purchase data-pricing-standing="[^"]*".*?</section>#s', $content, $match);

    return $match[0] ?? '';
}

it('sends a signed-out visitor to sign in, with no Buy', function () {
    $content = $this->get('/en/pricing')->assertOk()->getContent();
    $block = sellingBlock($content);

    expect($block)->toContain('data-pricing-standing="guest"')
        ->and($block)->toContain('Sign in to subscribe')
        ->and($block)->toContain('href="'.url('/en/pricing/sign-in').'"')
        ->and($block)->not->toContain('Buy monthly');
});

it('offers both prices to a signed-in user with no Premium', function () {
    $content = $this->actingAs(User::factory()->create(['timezone' => 'UTC']))->get('/en/pricing')->getContent();
    $block = html_entity_decode(sellingBlock($content), ENT_QUOTES);

    expect($block)->toContain('Buy monthly')
        ->and($block)->toContain('Buy yearly')
        ->and($block)->toContain("You pay on Paddle's secure checkout.")
        ->and($block)->not->toContain('Sign in to subscribe');
});

it('shows each standing its sentence and Buy only where it cannot charge twice', function (Closure $arrange, string $sentence, bool $buy) {
    $user = User::factory()->create(['timezone' => 'UTC']);
    $arrange($user);

    $block = sellingBlock($this->actingAs($user)->get('/en/pricing')->getContent());

    expect(html_entity_decode($block, ENT_QUOTES))->toContain($sentence)
        ->and(str_contains($block, 'Buy monthly'))->toBe($buy);
})->with([
    'dated gift' => [
        fn (User $user) => PremiumGrant::factory()->gift()->for($user)->create(['ends_at' => '2027-11-04 12:00:00']),
        'You have Premium free until 4 November 2027. If you subscribe now, billing starts today and the free months are not added on.',
        true,
    ],
    'gift with no end' => [
        fn (User $user) => PremiumGrant::factory()->gift()->lifetime()->for($user)->create(),
        "You already have Premium with no end date. You don't need to subscribe.",
        false,
    ],
    'paid, no running subscription' => [
        fn (User $user) => PremiumGrant::factory()->purchase()->for($user)->create(['ends_at' => '2026-12-04 12:00:00']),
        'You have Premium until 4 December 2026. If you subscribe now, billing starts today.',
        true,
    ],
    'renewing' => [
        fn (User $user) => PremiumSubscription::factory()->for($user)->create(['next_billed_at' => '2026-12-04 12:00:00']),
        'You have Premium. It renews automatically on 4 December 2026.',
        false,
    ],
    'cancelling' => [
        fn (User $user) => PremiumSubscription::factory()->cancelling()->for($user)->create([
            'scheduled_cancel_at' => '2026-12-04 12:00:00',
            'cancel_requested_at' => '2026-11-03 09:00:00',
        ]),
        'You have Premium until 4 December 2026. You cancelled your subscription on 3 November 2026, so you will not be charged again.',
        false,
    ],
    'past due' => [
        fn (User $user) => PremiumSubscription::factory()->pastDue()->for($user)->create(['past_due_since' => '2026-11-01 12:05:00']),
        'Premium is on hold. Your payment on 1 November 2026 did not go through.',
        false,
    ],
    'paused' => [
        fn (User $user) => PremiumSubscription::factory()->paused()->for($user)->create(),
        "Your subscription is on hold. Write to me from the chat and I'll sort it out.",
        false,
    ],
]);

it('writes dates in the viewer\'s timezone', function () {
    $user = User::factory()->create(['timezone' => 'Pacific/Auckland']);
    PremiumSubscription::factory()->for($user)->create(['next_billed_at' => '2026-12-04 13:00:00']);

    $block = sellingBlock($this->actingAs($user)->get('/en/pricing')->getContent());

    expect($block)->toContain('5 December 2026');
});

it('shows the sentences in Turkish and French', function (string $path, string $sentence) {
    $user = User::factory()->create(['timezone' => 'UTC']);
    PremiumSubscription::factory()->for($user)->create(['next_billed_at' => '2026-12-04 12:00:00']);

    $block = sellingBlock($this->actingAs($user)->get($path)->getContent());

    expect(html_entity_decode($block, ENT_QUOTES))->toContain($sentence);
})->with([
    'tr' => ['/tr/fiyatlar', "Premium'un var. 4 Aralık 2026 tarihinde kendiliğinden yenilenir."],
    'fr' => ['/fr/tarifs', 'Vous avez Premium. Il se renouvelle automatiquement le 4 décembre 2026.'],
]);

it('hides the not-on-sale line while selling', function () {
    $this->get('/en/pricing')->assertOk()->assertDontSee('Premium is not on sale yet.');
});

it('sells nothing while the launch switch is off', function () {
    config(['features.premium_enforced' => false]);
    $user = User::factory()->create();

    $content = $this->actingAs($user)->get('/en/pricing')->assertOk()->getContent();

    expect($content)->not->toContain('data-pricing-standing')
        ->and($content)->not->toContain('Buy monthly')
        ->and($content)->toContain('Premium is not on sale yet.');
});

it('keeps the whole selling block behind data-purchase', function () {
    $content = $this->actingAs(User::factory()->create())->get('/en/pricing')->getContent();

    expect($content)->toContain('<div data-purchase data-pricing-standing="none"');
});

it('renders no card field on the page', function () {
    $content = $this->actingAs(User::factory()->create())->get('/en/pricing')->getContent();

    expect($content)->not->toMatch('/autocomplete="cc-|name="card|cardnumber/i');
});

it('returns a visitor to the Pricing page after signing in', function () {
    $this->get('/en/pricing/sign-in')->assertRedirect(url('/en/login'));

    expect(session('url.intended'))->toBe(url('/en/pricing'));
});

it('returns a new user to the Pricing page after registering', function () {
    $this->get('/fr/tarifs/connexion');

    $this->post('/fr/inscription', [
        'name' => 'New Saver',
        'email' => 'new-saver@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => true,
        'privacy' => true,
    ])->assertRedirect(url('/fr/tarifs'));

    $this->assertAuthenticated();
});

it('sends a signed-in user straight back to Pricing', function () {
    $this->actingAs(User::factory()->create())
        ->get('/tr/fiyatlar/giris')
        ->assertRedirect(url('/tr/fiyatlar'));
});
