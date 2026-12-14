<?php

use App\Enums\PiggyBankEventType;
use App\Models\PiggyBank;
use App\Models\PiggyBankEvent;
use App\Models\ScheduledSaving;
use App\Models\User;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/*
 * Skipping a saving writes one event (#472) linked to that saving, with its amount and due
 * date and the number of savings that absorbed it. A skip writes no ledger row, so this
 * event is the only record of when it happened. A refused skip writes nothing.
 */

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * @param  array<int, string>  $dates
 * @return array{0: PiggyBank, 1: array<int, ScheduledSaving>}
 */
function skipEventPiggyBank(User $user, array $dates, string $status = 'active'): array
{
    $piggyBank = PiggyBank::factory()->create([
        'user_id' => $user->id,
        'type' => 'scheduled',
        'selected_frequency' => 'months',
        'status' => $status,
        'currency' => 'EUR',
        // Before "today", so no saving is dated the creation day (#1033)
        'created_at' => '2026-07-01 12:00:00',
    ]);

    $savings = [];
    foreach ($dates as $offset => $date) {
        $savings[$offset + 1] = ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $offset + 1,
            'saving_date' => $date,
            'status' => 'pending',
            'amount' => '250.00',
            'archived' => false,
        ]);
    }

    return [$piggyBank, $savings];
}

it('records a skip with the saving, its amount and due date, and how far it spread', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-23 12:00:00', 'UTC'));
    $user = User::factory()->create(['timezone' => 'UTC']);
    [$piggyBank, $savings] = skipEventPiggyBank($user, ['2026-10-23', '2026-11-23', '2026-12-23', '2027-01-23']);

    actingAs($user)->patchJson("/en/scheduled-savings/{$savings[1]->id}/skip")->assertOk();

    expect(PiggyBankEvent::sole())
        ->piggy_bank_id->toBe($piggyBank->id)
        ->scheduled_saving_id->toBe($savings[1]->id)
        ->event_type->toBe(PiggyBankEventType::SavingSkipped)
        ->actor_user_id->toBe($user->id)
        ->old_values->toEqual(['status' => 'pending', 'amount' => 250, 'saving_date' => '2026-10-23'])
        ->new_values->toEqual(['status' => 'skipped'])
        ->context->toEqual(['choice' => 'spread', 'spread_over' => 3]);
});

it('records nothing when a skip is refused or forbidden', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-23 12:00:00', 'UTC'));
    $user = User::factory()->create(['timezone' => 'UTC']);
    [, $notDue] = skipEventPiggyBank($user, ['2026-11-23', '2026-12-23']);
    [, $paused] = skipEventPiggyBank($user, ['2026-10-23', '2026-11-23'], 'paused');
    [, $someoneElses] = skipEventPiggyBank(User::factory()->create(['timezone' => 'UTC']), ['2026-10-23', '2026-11-23']);

    actingAs($user)->patchJson("/en/scheduled-savings/{$notDue[1]->id}/skip")->assertStatus(422);
    actingAs($user)->patchJson("/en/scheduled-savings/{$paused[1]->id}/skip")->assertStatus(422);
    actingAs($user)->patchJson("/en/scheduled-savings/{$someoneElses[1]->id}/skip")->assertForbidden();

    expect(PiggyBankEvent::count())->toBe(0);
});
