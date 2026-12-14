<?php

namespace Tests\Unit;

use App\Enums\PiggyBankEventActor;
use App\Enums\PiggyBankEventType;
use App\Models\PiggyBank;
use App\Models\PiggyBankDeletion;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Services\PiggyBankEventService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

afterEach(function () {
    Carbon::setTestNow();
});

/*
 * PiggyBankEventService (#472): record() writes one event with the signed-in user as actor,
 * and recordDeletion() writes one unlinked row dated and aged by the saver's own calendar.
 */

it('records an event with the signed-in user as actor', function () {
    $piggyBank = PiggyBank::factory()->create(['status' => 'active']);
    $this->actingAs($piggyBank->user);

    $event = app(PiggyBankEventService::class)->record(
        $piggyBank,
        PiggyBankEventType::Paused,
        ['status' => 'active'],
        ['status' => 'paused'],
    );

    expect($event->fresh())
        ->piggy_bank_id->toBe($piggyBank->id)
        ->event_type->toBe(PiggyBankEventType::Paused)
        ->actor_user_id->toBe($piggyBank->user_id)
        ->actor_type->toBe(PiggyBankEventActor::User)
        ->old_values->toBe(['status' => 'active'])
        ->new_values->toBe(['status' => 'paused'])
        ->context->toBeNull()
        ->scheduled_saving_id->toBeNull();
});

it('records the saving, the context and a system actor when given', function () {
    $saving = ScheduledSaving::factory()->create();
    $this->actingAs($saving->piggyBank->user);

    $event = app(PiggyBankEventService::class)->record(
        $saving->piggyBank,
        PiggyBankEventType::SavingSkipped,
        context: ['spread_over' => 4],
        saving: $saving,
        actorType: PiggyBankEventActor::System,
    );

    expect($event->fresh())
        ->scheduled_saving_id->toBe($saving->id)
        ->context->toBe(['spread_over' => 4])
        ->actor_type->toBe(PiggyBankEventActor::System);
});

it('records no actor outside a request', function () {
    $piggyBank = PiggyBank::factory()->create();

    $event = app(PiggyBankEventService::class)->record($piggyBank, PiggyBankEventType::Completed);

    expect($event->fresh()->actor_user_id)->toBeNull();
});

it('records a deletion by the saver\'s local date and calendar age, with no link', function () {
    // 23:30 UTC on 21 October is already 22 October in Istanbul. A Carbon instance, because a
    // string test clock is read in whichever timezone now() is asked for
    Carbon::setTestNow(Carbon::parse('2026-10-21 23:30:00', 'UTC'));
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['status' => 'done']);
    // 12 October in Istanbul; converted because Eloquent stores the wall time in the app timezone
    $piggyBank->forceFill([
        'created_at' => Carbon::parse('2026-10-11 22:00:00', 'UTC')->setTimezone(config('app.timezone')),
    ])->save();

    app(PiggyBankEventService::class)->recordDeletion($piggyBank->fresh());
    $piggyBank->delete();

    expect(PiggyBankDeletion::sole())
        ->deleted_on->toDateString()->toBe('2026-10-22')
        ->type->toBe('classic')
        ->status_at_deletion->toBe('done')
        ->age_days->toBe(10);
});

it('ages a piggy bank deleted on the day it was created as zero days', function () {
    Carbon::setTestNow('2026-10-21 12:00:00');
    $user = User::factory()->create(['timezone' => 'UTC']);
    $piggyBank = PiggyBank::factory()->for($user)->create(['status' => 'active']);

    $deletion = app(PiggyBankEventService::class)->recordDeletion($piggyBank);

    expect($deletion->age_days)->toBe(0)
        ->and($deletion->type)->toBe('scheduled');
});
