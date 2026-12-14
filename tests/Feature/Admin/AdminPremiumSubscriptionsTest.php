<?php

use App\Models\PremiumSubscription;
use App\Models\User;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/*
 * The Subscriptions list in the admin user page's Premium card (#985): each paid
 * subscription as Paddle last described it, with its state, dates and Paddle ids. Wording
 * only, and no buttons; refunds and cancellations stay in the Paddle dashboard.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-04 12:00:00', 'UTC'));
    $this->admin = User::factory()->admin()->create();
});

afterEach(function () {
    Carbon::setTestNow();
});

it('shows each subscription state with its pill and dates', function (array $state, array $see) {
    $user = User::factory()->create();
    PremiumSubscription::factory()->for($user)->create([
        'provider_subscription_id' => 'sub_shown',
        'provider_customer_id' => 'ctm_shown',
        'last_event_at' => '2026-11-04 10:02:00',
        ...$state,
    ]);

    $list = str(actingAs($this->admin)->get("/admin/users/{$user->id}")->assertOk()->getContent())
        ->after('data-premium-subscriptions')->before('</ul>')->toString();

    expect($list)->toContain('sub_shown · ctm_shown')
        ->and($list)->toContain('last event Nov 4, 2026 10:02');
    foreach ($see as $text) {
        expect($list)->toContain($text);
    }
})->with([
    'renewing' => [['next_billed_at' => '2026-12-04 12:00:00'], ['>Active</span>', 'Renews Dec 4, 2026']],
    'cancelling' => [
        ['next_billed_at' => null, 'scheduled_cancel_at' => '2026-12-04 12:00:00', 'cancel_requested_at' => '2026-11-03 09:00:00'],
        ['Cancels Dec 4, 2026', 'Cancelled Nov 3, 2026'],
    ],
    'past due' => [['status' => 'past_due', 'past_due_since' => '2026-11-01 12:05:00'], ['>Past due</span>', 'Since Nov 1, 2026']],
    'paused' => [['status' => 'paused', 'next_billed_at' => null], ['>Paused</span>']],
    'ended' => [['status' => 'canceled', 'next_billed_at' => null], ['>Canceled</span>', 'opacity-70']],
]);

it('lists the newest subscription first', function () {
    $user = User::factory()->create();
    PremiumSubscription::factory()->canceled()->for($user)->create(['provider_subscription_id' => 'sub_old', 'last_event_at' => '2026-10-04 08:15:00']);
    PremiumSubscription::factory()->for($user)->create(['provider_subscription_id' => 'sub_new', 'last_event_at' => '2026-11-04 10:02:00']);

    actingAs($this->admin)->get("/admin/users/{$user->id}")->assertOk()
        ->assertSeeInOrder(['data-premium-subscriptions', 'sub_new', 'sub_old'], false);
});

it('shows no list for a user without subscriptions, and no buttons in it', function () {
    $without = User::factory()->create();
    $with = User::factory()->create();
    PremiumSubscription::factory()->for($with)->create();

    actingAs($this->admin)->get("/admin/users/{$without->id}")->assertOk()->assertDontSee('data-premium-subscriptions', false);

    $list = str(actingAs($this->admin)->get("/admin/users/{$with->id}")->getContent())
        ->after('data-premium-subscriptions')->before('</ul>')->toString();

    expect($list)->not->toContain('<button')->and($list)->not->toContain('<form');
});

it('stays closed to non-admins', function () {
    $user = User::factory()->create();
    PremiumSubscription::factory()->for($user)->create();

    actingAs($user)->get("/admin/users/{$user->id}")->assertForbidden();
});
