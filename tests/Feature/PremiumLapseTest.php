<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankInvite;
use App\Models\PremiumGrant;
use App\Models\User;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/*
 * A user whose Premium has run out (#984, Decision 4 of #41) loses the premium features
 * only. Their piggy banks, the shared piggy banks they own or joined, and their saved
 * Statistics preferences stay exactly as they were.
 */

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-03 12:00:00'));
    config()->set('features.premium_enforced', true);
});

afterEach(function () {
    Carbon::setTestNow();
});

it('locks the premium features and keeps everything the user stored', function () {
    $user = User::factory()->create(['language' => 'en', 'timezone' => 'UTC']);
    $grant = PremiumGrant::factory()->for($user)->create(['starts_at' => now()->subYear(), 'ends_at' => now()->addDay()]);
    $own = PiggyBank::factory()->for($user)->classic()->create();
    $joined = PiggyBank::factory()->classic()->create();
    $joined->members()->attach($user->id, ['joined_at' => now()]);
    $own->members()->attach(User::factory()->create()->id, ['joined_at' => now()]);
    $user->update([
        'statistics_period' => 'year',
        'statistics_hidden_piggy_banks' => [$own->id],
        'statistics_hidden_series' => ['net'],
    ]);
    $before = $user->fresh()->only(['statistics_period', 'statistics_hidden_piggy_banks', 'statistics_hidden_series']);

    actingAs($user)->get('/en/statistics')->assertOk();

    Carbon::setTestNow(now()->addDays(2));

    expect($user->hasPremium())->toBeFalse()
        ->and($grant->fresh())->not->toBeNull();

    actingAs($user)->get('/en/statistics')->assertForbidden()->assertSee('data-feature-locked', false);
    actingAs($user)->post("/en/piggy-banks/$own->id/invites")
        ->assertSessionHas('error', 'Inviting people is a Premium feature.');
    actingAs($user)->get('/en/profile')->assertOk()->assertDontSee('data-premium-status', false);

    $user->refresh();

    expect(PiggyBankInvite::count())->toBe(0)
        ->and($user->piggyBanks()->pluck('id')->all())->toBe([$own->id])
        ->and($user->sharedPiggyBanks()->pluck('piggy_banks.id')->all())->toBe([$joined->id])
        ->and($own->members()->count())->toBe(1)
        ->and($user->only(['statistics_period', 'statistics_hidden_piggy_banks', 'statistics_hidden_series']))->toEqual($before);
});
