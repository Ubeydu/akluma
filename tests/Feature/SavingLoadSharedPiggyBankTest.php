<?php

use App\Models\PiggyBank;
use App\Models\User;
use App\Services\SavingLoadService;
use Carbon\Carbon;

/*
 * "What your plans ask for" leaves a shared piggy bank out (#576, Decision 4): its reminder
 * is a household amount, not one person's commitment. A member never owned it, and the
 * owner stops counting it once someone joins, even after everyone has left.
 */

beforeEach(fn () => Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00', 'UTC')));
afterEach(fn () => Carbon::setTestNow());

function sharedLoadReminder(User $owner, string $currency): PiggyBank
{
    return PiggyBank::factory()->for($owner)->classic()->withClassicReminder('50.00', 'weeks', 5)
        ->create(['currency' => $currency, 'classic_reminder_changed_at' => '2026-06-01 00:00:00']);
}

it('counts a classic reminder nobody shares and leaves a shared one out', function () {
    $owner = User::factory()->create(['timezone' => 'UTC']);
    $member = User::factory()->create(['timezone' => 'UTC']);
    sharedLoadReminder($owner, 'EUR');
    $shared = sharedLoadReminder($owner, 'USD');
    $shared->members()->attach($member->id, ['joined_at' => now()]);
    $shared->forceFill(['shared_at' => now()])->save();

    $ownerLoad = app(SavingLoadService::class)->forUser($owner);

    expect($ownerLoad->pluck('currency')->all())->toBe(['EUR'])
        ->and(app(SavingLoadService::class)->forUser($member))->toBeEmpty();
});

it('keeps a shared piggy bank out after every member has left', function () {
    $owner = User::factory()->create(['timezone' => 'UTC']);
    $shared = sharedLoadReminder($owner, 'EUR');
    $shared->forceFill(['shared_at' => now()])->save();

    expect(app(SavingLoadService::class)->forUser($owner))->toBeEmpty();
});
