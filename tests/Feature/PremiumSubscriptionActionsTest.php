<?php

use App\Models\PremiumSubscription;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * The subscriber buttons (#985): each billing button opens Paddle's customer portal at its
 * page through a session made at click time, and Undo cancellation removes the scheduled
 * cancellation at Paddle. Both act only on the signed-in user's own running subscription.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-04 12:00:00', 'UTC'));
    config([
        'features.premium_enforced' => true,
        'services.paddle.sandbox' => true,
        'services.paddle.api_key' => 'test-api-key',
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
});

function subscriber(array $state = []): User
{
    $user = User::factory()->create(['language' => 'en', 'timezone' => 'UTC']);
    PremiumSubscription::factory()->for($user)->create([
        'provider_subscription_id' => 'sub_mine',
        'provider_customer_id' => 'ctm_mine',
        ...$state,
    ]);

    return $user;
}

function fakePortal(array $subscriptionLinks = ['cancel_subscription' => 'https://portal.test/cancel', 'update_subscription_payment_method' => 'https://portal.test/card']): void
{
    Http::fake(['sandbox-api.paddle.com/customers/*/portal-sessions' => Http::response(['data' => ['urls' => [
        'general' => ['overview' => 'https://portal.test/overview'],
        'subscriptions' => [['id' => 'sub_mine', ...$subscriptionLinks]],
    ]]], 201)]);
}

it('opens the portal page each button names', function (string $target, string $url) {
    fakePortal();

    $this->actingAs(subscriber())
        ->from('/en/pricing')
        ->post('/subscription/portal', ['target' => $target])
        ->assertRedirect($url);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://sandbox-api.paddle.com/customers/ctm_mine/portal-sessions'
        && $request['subscription_ids'] === ['sub_mine']);
})->with([
    'change card' => ['payment_method', 'https://portal.test/card'],
    'invoices' => ['invoices', 'https://portal.test/overview'],
    'cancel' => ['cancel', 'https://portal.test/cancel'],
]);

it('falls back to the portal overview when Paddle sends no link for the page', function () {
    fakePortal([]);

    $this->actingAs(subscriber())
        ->post('/subscription/portal', ['target' => 'cancel'])
        ->assertRedirect('https://portal.test/overview');
});

it('shows a message and goes back when Paddle cannot be reached', function () {
    Http::fake(['sandbox-api.paddle.com/*' => fn () => throw new ConnectionException('timed out')]);

    $this->actingAs(subscriber())
        ->from('/en/pricing')
        ->post('/subscription/portal', ['target' => 'invoices'])
        ->assertRedirect('/en/pricing')
        ->assertSessionHas('error', 'Paddle could not be reached. Please try again later.');
});

it('does nothing for someone with no running subscription', function () {
    Http::fake();
    $user = User::factory()->create();

    $this->actingAs($user)->from('/en/pricing')->post('/subscription/portal', ['target' => 'invoices'])->assertRedirect('/en/pricing');
    $this->actingAs($user)->from('/en/pricing')->post('/subscription/undo-cancellation')->assertRedirect('/en/pricing');

    Http::assertNothingSent();
});

it('acts on the signed-in user\'s own subscription only', function () {
    fakePortal();
    subscriber();
    $other = User::factory()->create(['language' => 'en']);
    PremiumSubscription::factory()->for($other)->create(['provider_customer_id' => 'ctm_other']);

    $this->actingAs($other)->post('/subscription/portal', ['target' => 'invoices']);

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/customers/ctm_other/'));
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'ctm_mine'));
});

it('refuses an unknown target, a guest and the switch off', function () {
    Http::fake();
    $user = subscriber();

    $this->actingAs($user)->post('/subscription/portal', ['target' => 'delete'])->assertSessionHasErrors('target');

    config(['features.premium_enforced' => false]);
    $this->actingAs($user)->post('/subscription/portal', ['target' => 'invoices'])->assertNotFound();
    $this->actingAs($user)->post('/subscription/undo-cancellation')->assertNotFound();

    auth()->logout();
    $this->post('/subscription/portal', ['target' => 'invoices'])->assertRedirect();
    Http::assertNothingSent();
});

it('undoes a cancellation at Paddle and on the row, and says when it renews', function () {
    Http::fake(['sandbox-api.paddle.com/subscriptions/sub_mine' => Http::response(['data' => [
        'id' => 'sub_mine', 'status' => 'active', 'scheduled_change' => null, 'next_billed_at' => '2026-12-04T12:00:00Z',
    ]])]);
    $user = subscriber([
        'next_billed_at' => null,
        'scheduled_cancel_at' => '2026-12-04 12:00:00',
        'cancel_requested_at' => '2026-11-03 09:00:00',
        'last_event_at' => '2026-11-03 09:00:00',
    ]);

    $this->actingAs($user)
        ->from('/en/pricing')
        ->post('/subscription/undo-cancellation')
        ->assertRedirect('/en/pricing')
        ->assertSessionHas('success', 'Cancellation undone. Your subscription renews on 4 December 2026.');

    $row = PremiumSubscription::query()->sole();
    expect($row->scheduled_cancel_at)->toBeNull()
        ->and($row->cancel_requested_at)->toBeNull()
        ->and($row->next_billed_at->toIso8601ZuluString())->toBe('2026-12-04T12:00:00Z')
        ->and($row->last_event_at->toIso8601ZuluString())->toBe('2026-11-03T09:00:00Z');

    Http::assertSent(fn (Request $request) => $request->method() === 'PATCH' && $request->body() === '{"scheduled_change":null}');
});

it('keeps the cancellation when Paddle cannot be reached', function () {
    Http::fake(['sandbox-api.paddle.com/*' => Http::response(['error' => []], 500)]);
    $user = subscriber(['scheduled_cancel_at' => '2026-12-04 12:00:00', 'cancel_requested_at' => '2026-11-03 09:00:00']);

    $this->actingAs($user)
        ->from('/en/pricing')
        ->post('/subscription/undo-cancellation')
        ->assertSessionHas('error', 'Paddle could not be reached. Please try again later.');

    expect(PremiumSubscription::query()->sole()->scheduled_cancel_at)->not->toBeNull();
});

it('does not call Paddle to undo a subscription that is not cancelled', function () {
    Http::fake();

    $this->actingAs(subscriber())->from('/en/pricing')->post('/subscription/undo-cancellation')->assertRedirect('/en/pricing');

    Http::assertNothingSent();
});

it('shows each subscriber the agreed buttons on the Pricing page', function (array $state, array $see, array $dontSee) {
    $content = html_entity_decode($this->actingAs(subscriber($state))->get('/en/pricing')->getContent(), ENT_QUOTES);

    foreach ($see as $text) {
        expect($content)->toContain($text);
    }
    foreach ($dontSee as $text) {
        expect($content)->not->toContain($text);
    }
})->with([
    'renewing' => [[], ['Change payment card', 'See invoices', 'Cancel subscription'], ['Undo cancellation', 'Buy monthly']],
    'cancelling' => [
        ['next_billed_at' => null, 'scheduled_cancel_at' => '2026-12-04 12:00:00', 'cancel_requested_at' => '2026-11-03 09:00:00'],
        ['Undo cancellation', 'If you undo it, your subscription renews on 4 December 2026.', 'See invoices'],
        ['Cancel subscription', 'Buy monthly'],
    ],
    'past due' => [
        ['status' => 'past_due', 'past_due_since' => '2026-12-04 12:05:00'],
        ['Update payment card', 'See invoices'],
        ['Cancel subscription', 'Undo cancellation', 'Buy monthly'],
    ],
    'paused' => [
        ['status' => 'paused', 'next_billed_at' => null],
        ['Write to me from the chat'],
        ['Update payment card', 'See invoices', 'Buy monthly'],
    ],
]);

it('keeps the subscriber buttons inside the data-purchase block', function () {
    $content = $this->actingAs(subscriber())->get('/en/pricing')->getContent();

    preg_match('#<div data-purchase data-pricing-standing="renewing".*?</section>#s', $content, $block);

    expect($block[0] ?? '')->toContain('data-subscription-actions="renewing"');
});

it('opens every trip to Paddle in a new tab, and keeps Undo on the page', function () {
    $renewing = $this->actingAs(subscriber())->get('/en/pricing')->getContent();

    expect(substr_count($renewing, 'action="'.route('subscription.portal').'" target="_blank" rel="noopener"'))->toBe(3);

    $cancelling = $this->actingAs(subscriber(['provider_subscription_id' => 'sub_other', 'scheduled_cancel_at' => '2026-12-04 12:00:00']))->get('/en/pricing')->getContent();

    expect($cancelling)->toContain('action="'.route('subscription.undo-cancellation').'" data-subscription-actions="cancelling"');
});

it('shows no Undo in the last 30 minutes, and refuses it there without calling Paddle', function () {
    Http::fake();
    $user = subscriber(['next_billed_at' => null, 'scheduled_cancel_at' => '2026-11-04 12:20:00', 'cancel_requested_at' => '2026-11-03 09:00:00']);

    $content = html_entity_decode($this->actingAs($user)->get('/en/pricing')->getContent(), ENT_QUOTES);

    expect($content)->toContain('You cancelled your subscription on 3 November 2026, so you will not be charged again.')
        ->and($content)->not->toContain('Undo cancellation')
        ->and($content)->not->toContain('If you undo it');

    $this->actingAs($user)->from('/en/pricing')->post('/subscription/undo-cancellation')->assertRedirect('/en/pricing');

    Http::assertNothingSent();
});

it('says the subscription has ended when Paddle refuses the undo', function () {
    Http::fake(['sandbox-api.paddle.com/*' => Http::response(['error' => ['code' => 'subscription_locked_pending_changes']], 400)]);
    $user = subscriber(['scheduled_cancel_at' => '2026-12-04 12:00:00', 'cancel_requested_at' => '2026-11-03 09:00:00']);

    $this->actingAs($user)
        ->from('/en/pricing')
        ->post('/subscription/undo-cancellation')
        ->assertSessionHas('error', "Your subscription has already ended, so it can't be renewed. You can subscribe again on the Pricing page.");

    expect(PremiumSubscription::query()->sole()->scheduled_cancel_at)->not->toBeNull();
});
