<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\ScheduledSaving;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

/**
 * Marking several savings as saved at once (#846).
 *
 * The example from the issue: five monthly savings, Nr 1 saved with $150, Nr 2 skipped, so
 * Nr 3 to 5 grew to $267, $267 and $266, and today is 19 October 2026, so Nr 3 is overdue.
 * Helper names are prefixed because Pest loads every test file into one global scope.
 *
 * @return array{0: User, 1: PiggyBank, 2: array<int, ScheduledSaving>}
 */
function markSeveralPiggyBank(string $status = 'active', string $timezone = 'UTC'): array
{
    $owner = User::factory()->create(['timezone' => $timezone, 'language' => 'en']);

    $piggyBank = PiggyBank::factory()->create([
        'user_id' => $owner->id,
        'type' => 'scheduled',
        'selected_frequency' => 'months',
        'status' => $status,
        'currency' => 'USD',
        'starting_amount' => 0,
        'final_total' => 1000,
    ]);

    $rows = [
        1 => ['2026-07-20', 200, 'saved'],
        2 => ['2026-08-20', 200, 'skipped'],
        3 => ['2026-09-20', 267, 'pending'],
        4 => ['2026-10-20', 267, 'pending'],
        5 => ['2026-11-20', 266, 'pending'],
    ];

    $savings = [];
    foreach ($rows as $number => [$date, $amount, $savingStatus]) {
        $savings[$number] = ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $number,
            'saving_date' => $date,
            'amount' => $amount,
            'status' => $savingStatus,
            'saved_amount' => $number === 1 ? 150 : null,
        ]);
    }

    $piggyBank->transactions()->create([
        'scheduled_saving_id' => $savings[1]->id,
        'user_id' => $owner->id,
        'type' => 'scheduled_add',
        'amount' => 150,
    ]);

    return [$owner, $piggyBank, $savings];
}

/**
 * @param  array<string, mixed>  $body
 */
function markSeveralPost(User $user, PiggyBank $piggyBank, array $body, bool $preview = false): TestResponse
{
    $path = $preview ? 'mark-several-saved/preview' : 'mark-several-saved';

    return actingAs($user)->postJson("/en/piggy-banks/{$piggyBank->id}/{$path}", $body);
}

beforeEach(function () {
    app()->setLocale('en');
    // An explicit UTC instant: the test environment's clock is Istanbul's
    Carbon::setTestNow(Carbon::parse('2026-10-19 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('marks each picked saving with its planned amount and one linked transaction', function () {
    [$owner, $piggyBank, $savings] = markSeveralPiggyBank();

    markSeveralPost($owner, $piggyBank, ['saving_ids' => [$savings[3]->id, $savings[4]->id]])
        ->assertOk()
        ->assertJson([
            'piggy_bank_status' => 'active',
            'new_balance' => 684,
            'message' => '2 savings marked as saved. Completed items are shown at the bottom of your schedule.',
        ]);

    foreach ([3, 4] as $number) {
        $saving = $savings[$number]->fresh();
        $transactions = PiggyBankTransaction::where('scheduled_saving_id', $saving->id)->get();

        expect($saving->status)->toBe('saved')
            ->and($saving->saved_amount)->toBeNull()
            ->and($transactions)->toHaveCount(1)
            ->and($transactions[0]->type)->toBe('scheduled_add')
            ->and((float) $transactions[0]->amount)->toBe((float) $saving->amount);
    }

    expect($savings[5]->fresh()->status)->toBe('pending');
});

it('uses the singular when one saving is marked', function () {
    [$owner, $piggyBank, $savings] = markSeveralPiggyBank();

    markSeveralPost($owner, $piggyBank, ['saving_ids' => [$savings[3]->id]])
        ->assertOk()
        ->assertJson(['message' => '1 saving marked as saved. Completed items are shown at the bottom of your schedule.']);
});

it('marks a saving that is not yet due', function () {
    [$owner, $piggyBank, $savings] = markSeveralPiggyBank();

    markSeveralPost($owner, $piggyBank, ['saving_ids' => [$savings[5]->id]])->assertOk();

    expect($savings[5]->fresh()->status)->toBe('saved')
        ->and($piggyBank->fresh()->status)->toBe('active');
});

it('refuses the whole request and changes nothing when one picked saving cannot be marked', function (string $case) {
    [$owner, $piggyBank, $savings] = markSeveralPiggyBank();

    $badId = match ($case) {
        'saved' => $savings[1]->id,
        'skipped' => $savings[2]->id,
        'archived' => tap($savings[5])->update(['archived' => true])->id,
        'foreign' => ScheduledSaving::factory()->create()->id,
        'missing' => 999999,
    };

    foreach ([false, true] as $preview) {
        markSeveralPost($owner, $piggyBank, ['saving_ids' => [$savings[3]->id, $badId]], $preview)
            ->assertUnprocessable()
            ->assertJson(['error' => __('mark_several_refused')]);
    }

    expect(PiggyBankTransaction::count())->toBe(1)
        ->and($savings[3]->fresh()->status)->toBe('pending')
        ->and($piggyBank->fresh()->status)->toBe('active');
})->with(['saved', 'skipped', 'archived', 'foreign', 'missing']);

it('refuses a piggy bank that is not active', function (string $status) {
    [$owner, $piggyBank, $savings] = markSeveralPiggyBank($status);

    foreach ([false, true] as $preview) {
        markSeveralPost($owner, $piggyBank, ['saving_ids' => [$savings[3]->id]], $preview)
            ->assertUnprocessable()
            ->assertJson(['error' => __('piggy_bank_not_active')]);
    }

    expect(PiggyBankTransaction::count())->toBe(1)
        ->and($savings[3]->fresh()->status)->toBe('pending')
        ->and($piggyBank->fresh()->status)->toBe($status);
})->with(['paused', 'cancelled', 'done']);

it('forbids another user', function (bool $preview) {
    [, $piggyBank, $savings] = markSeveralPiggyBank();

    markSeveralPost(User::factory()->create(), $piggyBank, ['saving_ids' => [$savings[3]->id]], $preview)
        ->assertForbidden();

    expect(PiggyBankTransaction::count())->toBe(1);
})->with(['save' => false, 'preview' => true]);

it('refuses an empty list', function () {
    [$owner, $piggyBank] = markSeveralPiggyBank();

    markSeveralPost($owner, $piggyBank, ['saving_ids' => []])->assertUnprocessable();

    expect(PiggyBankTransaction::count())->toBe(1);
});

it('sets the piggy bank done once when the picked savings complete the goal', function () {
    [$owner, $piggyBank, $savings] = markSeveralPiggyBank();
    $piggyBank->update(['uptodate_final_total' => 950]);

    markSeveralPost($owner, $piggyBank, ['saving_ids' => [$savings[3]->id, $savings[4]->id, $savings[5]->id]])
        ->assertOk()
        ->assertJson(['piggy_bank_status' => 'done', 'remaining_amount' => 0]);

    $piggyBank->refresh();
    expect($piggyBank->status)->toBe('done')
        ->and($piggyBank->actual_completed_at)->not->toBeNull()
        ->and(PiggyBankTransaction::count())->toBe(4);
});

it('previews the count, the total and one row per saving in due-date order', function () {
    [$owner, $piggyBank, $savings] = markSeveralPiggyBank();

    markSeveralPost($owner, $piggyBank, ['saving_ids' => [$savings[5]->id, $savings[3]->id, $savings[4]->id]], true)
        ->assertOk()
        ->assertExactJson([
            'ids' => [$savings[3]->id, $savings[4]->id, $savings[5]->id],
            'count' => 3,
            'selected' => '3 selected',
            'total' => '$800.00 in total',
            'title' => 'Mark 3 savings as saved?',
            'rows' => [
                ['20 September 2026', '$267.00'],
                ['20 October 2026', '$267.00'],
                ['20 November 2026', '$266.00'],
            ],
            'total_row' => ['Total', '$800.00'],
        ]);

    expect(PiggyBankTransaction::count())->toBe(1);
});

it('picks every pending saving due by the saver\'s today', function (string $timezone, array $expected) {
    [$owner, $piggyBank, $savings] = markSeveralPiggyBank(timezone: $timezone);

    $response = markSeveralPost($owner, $piggyBank, ['up_to_today' => true], true)->assertOk();

    expect($response->json('ids'))->toBe(array_map(fn (int $number) => $savings[$number]->id, $expected));
})->with([
    // 12:00 UTC on 19 October is already 20 October in Kiritimati, so Nr 4 is due there
    'UTC' => ['UTC', [3]],
    'Kiritimati' => ['Pacific/Kiritimati', [3, 4]],
]);

it('picks due savings beyond the first page of the schedule', function () {
    [$owner, $piggyBank] = markSeveralPiggyBank();

    ScheduledSaving::factory()->count(55)->sequence(fn ($sequence) => [
        'saving_number' => 10 + $sequence->index,
        'saving_date' => Carbon::parse('2026-01-01')->addDays($sequence->index),
    ])->create(['piggy_bank_id' => $piggyBank->id, 'status' => 'pending', 'amount' => 1]);

    $response = markSeveralPost($owner, $piggyBank, ['up_to_today' => true], true)->assertOk();

    expect($response->json('count'))->toBe(56);
});

it('previews nothing when no saving is due', function () {
    [$owner, $piggyBank, $savings] = markSeveralPiggyBank();
    $savings[3]->update(['status' => 'saved']);

    markSeveralPost($owner, $piggyBank, ['up_to_today' => true], true)
        ->assertOk()
        ->assertJson(['ids' => [], 'count' => 0]);
});

it('offers the button on an active piggy bank with at least two pending savings', function () {
    [$owner, $piggyBank] = markSeveralPiggyBank();

    actingAs($owner)->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSee('@click="selecting = true"', false)
        ->assertSee('\/en\/piggy-banks\/'.$piggyBank->id.'\/mark-several-saved\/preview', false);
});

it('hides the button when fewer than two savings are pending', function () {
    [$owner, $piggyBank, $savings] = markSeveralPiggyBank();
    $savings[4]->update(['status' => 'saved']);
    $savings[5]->update(['status' => 'saved']);

    actingAs($owner)->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertDontSee('@click="selecting = true"', false);
});

it('hides the button on a piggy bank that is not active', function (string $status) {
    [$owner, $piggyBank] = markSeveralPiggyBank($status);

    actingAs($owner)->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertDontSee('@click="selecting = true"', false);
})->with(['paused', 'cancelled', 'done']);

it('carries every mark several string in every locale', function (string $locale) {
    $keys = collect(json_decode(file_get_contents(lang_path("{$locale}.json")), true))
        ->keys()
        ->filter(fn (string $key) => str_starts_with($key, 'mark_several_'));

    expect($keys)->toHaveCount(15);
})->with(['en', 'tr', 'fr']);

it('adds the due savings to the savings already picked', function () {
    [$owner, $piggyBank, $savings] = markSeveralPiggyBank();

    $response = markSeveralPost($owner, $piggyBank, ['up_to_today' => true, 'saving_ids' => [$savings[5]->id]], true)
        ->assertOk();

    expect($response->json('ids'))->toBe([$savings[3]->id, $savings[5]->id]);
});

it('keeps the picks when nothing is due', function () {
    [$owner, $piggyBank, $savings] = markSeveralPiggyBank();
    $savings[3]->update(['status' => 'saved']);

    $response = markSeveralPost($owner, $piggyBank, ['up_to_today' => true, 'saving_ids' => [$savings[5]->id]], true)
        ->assertOk();

    expect($response->json('ids'))->toBe([$savings[5]->id]);
});

it('offers "Select all up to today" only when a saving is due', function (bool $due) {
    [$owner, $piggyBank, $savings] = markSeveralPiggyBank();
    if (! $due) {
        $savings[3]->update(['saving_date' => '2026-12-20']);
    }

    $response = actingAs($owner)->get("/en/piggy-banks/{$piggyBank->id}")->assertOk();

    $due
        ? $response->assertSee('refresh({ up_to_today: true', false)
        : $response->assertDontSee('refresh({ up_to_today: true', false);
})->with(['due' => true, 'none due' => false]);

it('shows each saving\'s number under its date for selection mode', function () {
    [$owner, $piggyBank] = markSeveralPiggyBank();

    actingAs($owner)->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSee('<span x-show="selecting" x-cloak>Nr 3 · </span>Sunday', false);
});
