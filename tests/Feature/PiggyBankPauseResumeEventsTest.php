<?php

use App\Enums\PiggyBankEventActor;
use App\Enums\PiggyBankEventType;
use App\Models\PiggyBank;
use App\Models\PiggyBankEvent;
use App\Models\ScheduledSaving;
use App\Models\User;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/*
 * Pause and resume write one event each (#472). A resume records whether its pending
 * savings moved and how many, and a refused pause or resume writes nothing.
 */

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * @param  array<int, string>  $pendingDates
 */
function pauseResumeEventPiggyBank(User $user, string $status, array $pendingDates = []): PiggyBank
{
    $piggyBank = PiggyBank::factory()->create([
        'user_id' => $user->id,
        'type' => 'scheduled',
        'selected_frequency' => 'months',
        'status' => $status,
    ]);

    foreach (array_values($pendingDates) as $offset => $date) {
        ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $offset + 1,
            'saving_date' => $date,
            'status' => 'pending',
            'amount' => 100.00,
            'archived' => false,
        ]);
    }

    return $piggyBank;
}

it('records a pause with the old status and the owner as actor', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = pauseResumeEventPiggyBank($user, 'active');

    actingAs($user)->patch("/en/piggy-banks/{$piggyBank->id}/pause")->assertOk();

    expect(PiggyBankEvent::sole())
        ->piggy_bank_id->toBe($piggyBank->id)
        ->event_type->toBe(PiggyBankEventType::Paused)
        ->actor_user_id->toBe($user->id)
        ->actor_type->toBe(PiggyBankEventActor::User)
        ->old_values->toBe(['status' => 'active'])
        ->new_values->toBe(['status' => 'paused']);
});

it('records nothing when a pause is refused', function (string $status) {
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = pauseResumeEventPiggyBank($user, $status);

    actingAs($user)->patch("/en/piggy-banks/{$piggyBank->id}/pause")->assertStatus(400);

    expect(PiggyBankEvent::count())->toBe(0);
})->with(['done', 'cancelled']);

it('records a resume that moved the overdue schedule, with the number moved', function () {
    Carbon::setTestNow(Carbon::parse('2026-08-30 12:00:00', 'UTC'));
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = pauseResumeEventPiggyBank($user, 'paused', ['2026-07-15', '2026-08-15', '2026-09-15']);

    actingAs($user)->patch("/en/piggy-banks/{$piggyBank->id}/resume")
        ->assertOk()
        ->assertJsonPath('scheduleUpdated', true);

    expect(PiggyBankEvent::sole())
        ->event_type->toBe(PiggyBankEventType::Resumed)
        ->actor_user_id->toBe($user->id)
        ->old_values->toBe(['status' => 'paused'])
        ->new_values->toBe(['status' => 'active'])
        ->context->toEqual(['schedule_moved' => true, 'moved_count' => 3]);
});

it('records a resume that left a future schedule where it was', function () {
    Carbon::setTestNow(Carbon::parse('2026-08-30 12:00:00', 'UTC'));
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = pauseResumeEventPiggyBank($user, 'paused', ['2026-09-15', '2026-10-15']);

    actingAs($user)->patch("/en/piggy-banks/{$piggyBank->id}/resume")
        ->assertOk()
        ->assertJsonPath('scheduleUpdated', false);

    expect(PiggyBankEvent::sole()->context)->toEqual(['schedule_moved' => false, 'moved_count' => 0]);
});

it('records a resume with no pending savings', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = pauseResumeEventPiggyBank($user, 'paused');

    actingAs($user)->patch("/en/piggy-banks/{$piggyBank->id}/resume")->assertOk();

    expect(PiggyBankEvent::sole()->context)->toEqual(['schedule_moved' => false, 'moved_count' => 0]);
});

it('records nothing when a resume is refused or forbidden', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $active = pauseResumeEventPiggyBank($user, 'active');
    $someoneElses = pauseResumeEventPiggyBank(User::factory()->create(), 'paused');

    actingAs($user)->patch("/en/piggy-banks/{$active->id}/resume")->assertStatus(400);
    actingAs($user)->patch("/en/piggy-banks/{$someoneElses->id}/resume")->assertForbidden();
    actingAs($user)->patch("/en/piggy-banks/{$someoneElses->id}/pause")->assertForbidden();

    expect(PiggyBankEvent::count())->toBe(0);
});
