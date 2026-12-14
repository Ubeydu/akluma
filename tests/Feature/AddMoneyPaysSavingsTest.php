<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\ScheduledSaving;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

/**
 * Add Money paying pending savings, oldest first (#847).
 *
 * The example from the issue: five monthly savings, Nr 1 saved with $150, Nr 2 skipped, so
 * Nr 3 to 5 grew to $267, $267 and $266, and today is 19 October 2026, so Nr 3 is overdue.
 * Helper names are prefixed because Pest loads every test file into one global scope.
 *
 * @return array{0: User, 1: PiggyBank, 2: array<int, ScheduledSaving>}
 */
function payingPiggyBank(string $status = 'active'): array
{
    $owner = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);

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
function payingPost(User $user, PiggyBank $piggyBank, array $body): TestResponse
{
    return actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/en/piggy-banks/{$piggyBank->id}/add-remove-money", $body + ['type' => 'manual_add']);
}

/**
 * The ledger rows written after the setup's own Nr 1 row, as [type, amount, saving id].
 *
 * @return array<int, array{0: string, 1: float, 2: ?int}>
 */
function payingNewRows(PiggyBank $piggyBank, int $afterId): array
{
    return PiggyBankTransaction::where('piggy_bank_id', $piggyBank->id)
        ->where('id', '>', $afterId)
        ->orderBy('id')
        ->get()
        ->map(fn (PiggyBankTransaction $row) => [$row->type, (float) $row->amount, $row->scheduled_saving_id])
        ->all();
}

beforeEach(function () {
    app()->setLocale('en');
    // An explicit UTC instant: the test environment's clock is Istanbul's
    Carbon::setTestNow(Carbon::parse('2026-10-19 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('marks the covered savings and keeps the rest as extra (frame 6)', function () {
    [$owner, $piggyBank, $savings] = payingPiggyBank();
    $lastId = PiggyBankTransaction::max('id');

    payingPost($owner, $piggyBank, [
        'amount' => '600',
        'note' => 'Bonus',
        'purpose' => 'savings',
        'leftover' => 'extra',
        'saving_ids' => [$savings[3]->id, $savings[4]->id],
        'next_saving_id' => $savings[5]->id,
    ])
        ->assertOk()
        ->assertJson([
            'status' => 'success',
            'message' => 'Money added. 2 savings marked as saved.',
            'piggy_bank_status' => 'active',
            'marked_count' => 2,
            'new_total' => '$750.00',
        ]);

    expect(payingNewRows($piggyBank, $lastId))->toBe([
        ['scheduled_add', 267.0, $savings[3]->id],
        ['scheduled_add', 267.0, $savings[4]->id],
        ['manual_add', 66.0, null],
    ])
        ->and(PiggyBankTransaction::where('type', 'manual_add')->sole()->note)->toBe('Bonus')
        ->and($savings[3]->fresh()->status)->toBe('saved')
        ->and($savings[3]->fresh()->saved_amount)->toBeNull()
        ->and($savings[4]->fresh()->status)->toBe('saved')
        ->and($savings[5]->fresh()->status)->toBe('pending')
        ->and((float) $savings[5]->fresh()->amount)->toBe(266.0);
});

it('marks the next saving with the smaller amount when the rest goes toward it (frame 7)', function () {
    [$owner, $piggyBank, $savings] = payingPiggyBank();
    $lastId = PiggyBankTransaction::max('id');

    payingPost($owner, $piggyBank, [
        'amount' => '600',
        'purpose' => 'savings',
        'leftover' => 'toward_next',
        'saving_ids' => [$savings[3]->id, $savings[4]->id],
        'next_saving_id' => $savings[5]->id,
    ])
        ->assertOk()
        ->assertJson(['message' => 'Money added. 3 savings marked as saved.', 'piggy_bank_status' => 'active']);

    expect(payingNewRows($piggyBank, $lastId))->toBe([
        ['scheduled_add', 267.0, $savings[3]->id],
        ['scheduled_add', 267.0, $savings[4]->id],
        ['scheduled_add', 66.0, $savings[5]->id],
    ])
        ->and($savings[5]->fresh()->status)->toBe('saved')
        ->and((float) $savings[5]->fresh()->saved_amount)->toBe(66.0);
});

it('keeps money less than the next saving as extra (frame 9)', function () {
    [$owner, $piggyBank, $savings] = payingPiggyBank();
    $lastId = PiggyBankTransaction::max('id');

    payingPost($owner, $piggyBank, [
        'amount' => '100',
        'purpose' => 'savings',
        'leftover' => 'extra',
        'saving_ids' => [],
        'next_saving_id' => $savings[3]->id,
    ])
        ->assertOk()
        ->assertJson(['message' => 'You successfully added money to your piggy bank', 'marked_count' => 0]);

    expect(payingNewRows($piggyBank, $lastId))->toBe([['manual_add', 100.0, null]])
        ->and($savings[3]->fresh()->status)->toBe('pending');
});

it('puts money less than the next saving toward it (frame 9)', function () {
    [$owner, $piggyBank, $savings] = payingPiggyBank();
    $lastId = PiggyBankTransaction::max('id');

    payingPost($owner, $piggyBank, [
        'amount' => '100',
        'purpose' => 'savings',
        'leftover' => 'toward_next',
        'next_saving_id' => $savings[3]->id,
    ])
        ->assertOk()
        ->assertJson(['message' => 'Money added. 1 saving marked as saved.']);

    expect(payingNewRows($piggyBank, $lastId))->toBe([['scheduled_add', 100.0, $savings[3]->id]])
        ->and((float) $savings[3]->fresh()->saved_amount)->toBe(100.0);
});

it('marks every pending saving, keeps the rest as extra and completes the goal (frame 10)', function () {
    [$owner, $piggyBank, $savings] = payingPiggyBank();
    $lastId = PiggyBankTransaction::max('id');

    payingPost($owner, $piggyBank, [
        'amount' => '1000',
        'purpose' => 'savings',
        'leftover' => 'toward_next',
        'saving_ids' => [$savings[5]->id, $savings[3]->id, $savings[4]->id],
    ])
        ->assertOk()
        ->assertJson([
            'message' => 'You have successfully completed your savings goal.',
            'piggy_bank_status' => 'done',
            'marked_count' => 3,
        ]);

    expect(payingNewRows($piggyBank, $lastId))->toBe([
        ['scheduled_add', 267.0, $savings[3]->id],
        ['scheduled_add', 267.0, $savings[4]->id],
        ['scheduled_add', 266.0, $savings[5]->id],
        ['manual_add', 200.0, null],
    ])
        ->and($piggyBank->fresh()->status)->toBe('done')
        ->and($piggyBank->fresh()->actual_completed_at)->not->toBeNull();
});

it('stores cents exactly on the next saving', function () {
    [$owner, $piggyBank, $savings] = payingPiggyBank();
    $savings[3]->update(['amount' => '10.10']);
    $savings[4]->update(['amount' => '20.05']);

    payingPost($owner, $piggyBank, [
        'amount' => '31',
        'purpose' => 'savings',
        'leftover' => 'toward_next',
        'saving_ids' => [$savings[3]->id, $savings[4]->id],
        'next_saving_id' => $savings[5]->id,
    ])->assertOk();

    expect($savings[5]->fresh()->saved_amount)->toBe('0.85');
});

it('adds extra money as today when the purpose is extra or missing', function (?string $purpose) {
    [$owner, $piggyBank, $savings] = payingPiggyBank();
    $lastId = PiggyBankTransaction::max('id');

    payingPost($owner, $piggyBank, array_filter(['amount' => '600', 'purpose' => $purpose]))
        ->assertOk()
        ->assertJson(['message' => 'You successfully added money to your piggy bank']);

    expect(payingNewRows($piggyBank, $lastId))->toBe([['manual_add', 600.0, null]])
        ->and($savings[3]->fresh()->status)->toBe('pending');
})->with(['extra' => 'extra', 'missing' => null]);

it('refuses and changes nothing when the pending savings changed since the dialog opened', function (string $change) {
    [$owner, $piggyBank, $savings] = payingPiggyBank();

    $body = [
        'amount' => '600',
        'purpose' => 'savings',
        'leftover' => 'toward_next',
        'saving_ids' => [$savings[3]->id, $savings[4]->id],
        'next_saving_id' => $savings[5]->id,
    ];

    match ($change) {
        'a covered saving was ticked' => $savings[3]->update(['status' => 'saved']),
        'a covered saving was skipped' => $savings[4]->update(['status' => 'skipped']),
        'a covered saving grew' => $savings[4]->update(['amount' => 400]),
        'a new saving comes first' => ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => 6,
            'saving_date' => '2026-09-01',
            'amount' => 10,
            'status' => 'pending',
        ]),
        'the next saving differs' => $body['next_saving_id'] = $savings[4]->id,
    };

    $before = PiggyBankTransaction::count();
    $statuses = ScheduledSaving::orderBy('id')->pluck('status', 'id')->all();

    payingPost($owner, $piggyBank, $body)
        ->assertUnprocessable()
        ->assertJson(['status' => 'error', 'message' => __('add_money_savings_changed')]);

    expect(PiggyBankTransaction::count())->toBe($before)
        ->and(ScheduledSaving::orderBy('id')->pluck('status', 'id')->all())->toBe($statuses)
        ->and($savings[5]->fresh()->saved_amount)->toBeNull();
})->with([
    'a covered saving was ticked',
    'a covered saving was skipped',
    'a covered saving grew',
    'a new saving comes first',
    'the next saving differs',
]);

it('refuses a second submit of the same dialog', function () {
    [$owner, $piggyBank, $savings] = payingPiggyBank();

    $body = [
        'amount' => '300',
        'purpose' => 'savings',
        'leftover' => 'extra',
        'saving_ids' => [$savings[3]->id],
        'next_saving_id' => $savings[4]->id,
    ];

    payingPost($owner, $piggyBank, $body)->assertOk();
    $before = PiggyBankTransaction::count();

    payingPost($owner, $piggyBank, $body)->assertUnprocessable();

    expect(PiggyBankTransaction::count())->toBe($before);
});

it('refuses a scheduled piggy bank that is not active', function (string $status) {
    [$owner, $piggyBank, $savings] = payingPiggyBank($status);
    $before = PiggyBankTransaction::count();

    payingPost($owner, $piggyBank, [
        'amount' => '600',
        'purpose' => 'savings',
        'saving_ids' => [$savings[3]->id, $savings[4]->id],
        'next_saving_id' => $savings[5]->id,
    ])
        ->assertUnprocessable()
        ->assertJson(['message' => __('piggy_bank_not_active')]);

    expect(PiggyBankTransaction::count())->toBe($before);
})->with(['paused', 'cancelled', 'done']);

it('refuses paying savings on a take out or a classic piggy bank', function (string $case) {
    [$owner, $piggyBank] = payingPiggyBank();

    $body = ['amount' => '10', 'purpose' => 'savings'];
    if ($case === 'take out') {
        $body['type'] = 'manual_withdraw';
    } else {
        $piggyBank = PiggyBank::factory()->create(['user_id' => $owner->id, 'type' => 'classic', 'status' => 'active', 'currency' => 'USD']);
    }
    $before = PiggyBankTransaction::count();

    payingPost($owner, $piggyBank, $body)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('purpose');

    expect(PiggyBankTransaction::count())->toBe($before);
})->with(['take out', 'classic']);
