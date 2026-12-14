<?php

use App\Enums\PiggyBankEventActor;
use App\Enums\PiggyBankEventType;
use App\Models\PiggyBank;
use App\Models\PiggyBankDeletion;
use App\Models\PiggyBankEvent;
use App\Models\User;

/*
 * The event log's tables (#472): events cast their enums and JSON columns, keep no
 * updated_at, cascade with their piggy bank and with the account, and outlive an admin
 * actor. A deletion row has no link to anything, so it survives every delete.
 */

it('stores an event with its enums and JSON columns and no updated_at', function () {
    $event = PiggyBankEvent::factory()->create([
        'context' => ['moved_count' => 3],
    ])->fresh();

    expect($event->event_type)->toBe(PiggyBankEventType::Paused)
        ->and($event->actor_type)->toBe(PiggyBankEventActor::User)
        ->and($event->old_values)->toBe(['status' => 'active'])
        ->and($event->new_values)->toBe(['status' => 'paused'])
        ->and($event->context)->toBe(['moved_count' => 3])
        ->and($event->created_at)->not->toBeNull()
        ->and($event->actor->id)->toBe($event->piggyBank->user_id)
        ->and(array_key_exists('updated_at', $event->getAttributes()))->toBeFalse();
});

it('lists a piggy bank\'s events through the relation', function () {
    $piggyBank = PiggyBank::factory()->create();
    PiggyBankEvent::factory()->count(2)->create(['piggy_bank_id' => $piggyBank->id]);
    PiggyBankEvent::factory()->create();

    expect($piggyBank->events)->toHaveCount(2);
});

it('deletes the events with their piggy bank', function () {
    $event = PiggyBankEvent::factory()->create();

    $event->piggyBank->delete();

    expect(PiggyBankEvent::count())->toBe(0);
});

it('deletes the events with the account that owns the piggy bank', function () {
    $event = PiggyBankEvent::factory()->create();

    $event->piggyBank->user->delete();

    expect(PiggyBankEvent::count())->toBe(0);
});

it('keeps an event when the admin who caused it is deleted', function () {
    $admin = User::factory()->create();
    $event = PiggyBankEvent::factory()->create([
        'actor_user_id' => $admin->id,
        'actor_type' => PiggyBankEventActor::Admin,
    ]);

    $admin->delete();

    expect($event->fresh())->not->toBeNull()
        ->and($event->fresh()->actor_user_id)->toBeNull();
});

it('keeps a deletion row when piggy banks and accounts are deleted', function () {
    $piggyBank = PiggyBank::factory()->create();
    PiggyBankDeletion::create([
        'deleted_on' => '2026-10-21',
        'type' => 'scheduled',
        'status_at_deletion' => 'done',
        'age_days' => 40,
    ]);

    $piggyBank->user->delete();

    expect(PiggyBankDeletion::sole())
        ->deleted_on->toDateString()->toBe('2026-10-21')
        ->type->toBe('scheduled')
        ->status_at_deletion->toBe('done')
        ->age_days->toBe(40);
});
