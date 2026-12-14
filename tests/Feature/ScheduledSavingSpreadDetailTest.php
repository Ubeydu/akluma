<?php

use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Services\ScheduledSavingSkipService;
use Carbon\Carbon;

/**
 * The two sets the Skip dialog reads and a spread put into words and rows (#1048).
 */
beforeEach(function () {
    app()->setLocale('en');
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * An active scheduled piggy bank with one pending saving per amount, dated daily from the first date.
 *
 * Created on 1 July 2026 unless stated, so no saving is dated the creation day (#1033).
 * Helper names are prefixed because Pest loads every test file into one global scope.
 *
 * @param  array<int, string>  $amounts  One per saving, numbered 1..n in this order
 * @param  array<string, mixed>  $attributes
 * @return array{0: PiggyBank, 1: array<int, ScheduledSaving>}
 */
function spreadDetailPiggyBank(string $firstDate, array $amounts, array $attributes = []): array
{
    $user = User::factory()->create(['timezone' => 'UTC']);

    $piggyBank = PiggyBank::factory()->for($user)->create(array_merge([
        'type' => 'scheduled',
        'status' => 'active',
        'selected_frequency' => 'days',
        'currency' => 'EUR',
        'starting_amount' => null,
        'final_total' => array_sum(array_map('floatval', $amounts)),
        'uptodate_final_total' => null,
        'created_at' => '2026-07-01 12:00:00',
    ], $attributes));

    $savings = [];
    foreach ($amounts as $offset => $amount) {
        $savings[$offset + 1] = ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $offset + 1,
            'saving_date' => Carbon::parse($firstDate)->addDays($offset)->toDateString(),
            'status' => 'pending',
            'amount' => $amount,
            'archived' => false,
        ]);
    }

    return [$piggyBank, $savings];
}

/**
 * The spread detail for an amount over the savings not yet due on the given day.
 */
function spreadDetailFor(PiggyBank $piggyBank, string $amount, string $today): ?array
{
    $service = app(ScheduledSavingSkipService::class);

    return $service->spreadDetail($amount, $service->notYetDue($piggyBank, $today), $piggyBank->currency);
}

it('reads the savings not yet due in due-date order, whatever their numbers', function () {
    [$piggyBank, $savings] = spreadDetailPiggyBank('2026-11-10', ['50.00', '50.00', '50.00', '50.00']);
    $savings[4]->update(['saving_date' => '2026-11-12']);
    $savings[3]->update(['saving_date' => '2026-11-13']);
    $savings[2]->update(['status' => 'saved']);

    $notYetDue = app(ScheduledSavingSkipService::class)->notYetDue($piggyBank, '2026-11-10');

    expect($notYetDue->pluck('id')->all())->toBe([$savings[4]->id, $savings[3]->id]);
});

it('reads the due savings that can be skipped, leaving out saved, skipped, archived and future ones', function () {
    [$piggyBank, $savings] = spreadDetailPiggyBank('2026-11-07', ['50.00', '50.00', '50.00', '50.00', '50.00', '50.00']);
    $savings[2]->update(['status' => 'saved']);
    $savings[3]->update(['status' => 'skipped']);
    $savings[4]->update(['archived' => true]);

    $due = app(ScheduledSavingSkipService::class)->skippableDue($piggyBank, '2026-11-11');

    expect($due->pluck('id')->all())->toBe([$savings[1]->id, $savings[5]->id]);
});

it('leaves a saving dated the creation day out of the due savings while that day lasts', function () {
    [$piggyBank, $savings] = spreadDetailPiggyBank('2026-11-10', ['50.00', '50.00', '50.00'], ['created_at' => '2026-11-11 08:00:00']);
    $service = app(ScheduledSavingSkipService::class);

    expect($service->skippableDue($piggyBank, '2026-11-11')->pluck('id')->all())->toBe([$savings[1]->id])
        ->and($service->skippableDue($piggyBank, '2026-11-12')->pluck('id')->all())
        ->toBe([$savings[1]->id, $savings[2]->id, $savings[3]->id]);
});

it('says one saving goes up when a single saving takes the amount', function () {
    [$piggyBank] = spreadDetailPiggyBank('2026-11-11', ['50.00', '50.00']);

    expect(spreadDetailFor($piggyBank, '50.00', '2026-11-11'))->toBe([
        'sentence' => '1 saving goes up by €50.00.',
        'show' => 'See the new amount',
        'hide' => 'Hide the new amount',
        'from' => 'From 12 November 2026',
        'groups' => [['label' => '1 saving', 'now' => '€50.00', 'new' => '€100.00']],
        'more' => null,
    ]);
});

it('names one increase when every saving grows by the same amount', function () {
    [$piggyBank] = spreadDetailPiggyBank('2026-11-11', array_fill(0, 9, '50.00'));

    expect(spreadDetailFor($piggyBank, '200.00', '2026-11-11'))->toBe([
        'sentence' => '8 savings go up by €25.00.',
        'show' => 'See the new amounts',
        'hide' => 'Hide the new amounts',
        'from' => 'From 12 November 2026',
        'groups' => [['label' => '8 savings', 'now' => '€50.00', 'new' => '€75.00']],
        'more' => null,
    ]);
});

it('says "or" for two different increases, lower first', function () {
    [$piggyBank] = spreadDetailPiggyBank('2026-11-11', array_fill(0, 9, '50.00'));

    $detail = spreadDetailFor($piggyBank, '50.00', '2026-11-11');

    expect($detail['sentence'])->toBe('8 savings go up by €6.00 or €7.00.')
        ->and($detail['groups'])->toBe([
            ['label' => '2 savings', 'now' => '€50.00', 'new' => '€57.00'],
            ['label' => '6 savings', 'now' => '€50.00', 'new' => '€56.00'],
        ]);
});

it('gives a range for three different increases, which the cents of the amount cause', function () {
    [$piggyBank] = spreadDetailPiggyBank('2026-11-11', array_fill(0, 9, '50.00'));

    $detail = spreadDetailFor($piggyBank, '50.50', '2026-11-11');

    expect($detail['sentence'])->toBe('8 savings go up by €6.00 to €7.00.')
        ->and($detail['groups'])->toBe([
            ['label' => '2 savings', 'now' => '€50.00', 'new' => '€57.00'],
            ['label' => '5 savings', 'now' => '€50.00', 'new' => '€56.00'],
            ['label' => '1 saving', 'now' => '€50.00', 'new' => '€56.50'],
        ])
        ->and($detail['more'])->toBeNull();
});

it('counts only the savings that grow when the amount has fewer units than there are savings', function () {
    [$piggyBank] = spreadDetailPiggyBank('2026-11-11', array_fill(0, 85, '1000.00'));

    $detail = spreadDetailFor($piggyBank, '50.00', '2026-11-11');

    expect($detail['sentence'])->toBe('50 savings go up by €1.00.')
        ->and($detail['groups'])->toBe([['label' => '50 savings', 'now' => '€1,000.00', 'new' => '€1,001.00']])
        ->and($detail['more'])->toBeNull();
});

it('starts from the first saving that grows, not the first not yet due', function () {
    [$piggyBank] = spreadDetailPiggyBank('2026-11-11', array_fill(0, 4, '50.00'));

    $detail = spreadDetailFor($piggyBank, '0.50', '2026-11-11');

    expect($detail['sentence'])->toBe('1 saving goes up by €0.50.')
        ->and($detail['from'])->toBe('From 14 November 2026')
        ->and($detail['groups'])->toBe([['label' => '1 saving', 'now' => '€50.00', 'new' => '€50.50']]);
});

it('splits the groups by current amount and stops at three', function () {
    [$piggyBank] = spreadDetailPiggyBank('2026-11-11', [
        '50.00',
        '100.00', '100.00', '100.00', '100.00',
        '110.00', '110.00', '110.00',
        '120.00', '120.00', '120.00', '120.00', '120.00',
        '130.00', '130.00', '130.00', '130.00', '130.00', '130.00', '130.00',
        '140.00', '140.00', '140.00', '140.00', '140.00',
    ]);

    $detail = spreadDetailFor($piggyBank, '120.00', '2026-11-11');

    expect($detail['sentence'])->toBe('24 savings go up by €5.00.')
        ->and($detail['groups'])->toBe([
            ['label' => '4 savings', 'now' => '€100.00', 'new' => '€105.00'],
            ['label' => '3 savings', 'now' => '€110.00', 'new' => '€115.00'],
            ['label' => '5 savings', 'now' => '€120.00', 'new' => '€125.00'],
        ])
        ->and($detail['more'])->toBe('And 12 more savings.');
});

it('says one more saving when a single saving is left out of the three groups', function () {
    [$piggyBank] = spreadDetailPiggyBank('2026-11-11', ['50.00', '100.00', '110.00', '120.00', '130.00']);

    expect(spreadDetailFor($piggyBank, '40.00', '2026-11-11')['more'])->toBe('And 1 more saving.');
});

it('formats a currency without decimals with no cents and no break inside an amount', function () {
    [$piggyBank] = spreadDetailPiggyBank('2026-11-11', array_fill(0, 5, '15000000.00'), ['currency' => 'IDR']);

    $detail = spreadDetailFor($piggyBank, '15000000.00', '2026-11-11');

    expect($detail['sentence'])->toBe("4 savings go up by IDR\u{00A0}3,750,000.")
        ->and($detail['groups'])->toBe([
            ['label' => '4 savings', 'now' => "IDR\u{00A0}15,000,000", 'new' => "IDR\u{00A0}18,750,000"],
        ]);
});

it('returns nothing when no saving is left to grow', function () {
    [$piggyBank] = spreadDetailPiggyBank('2026-11-09', ['50.00', '50.00']);

    expect(spreadDetailFor($piggyBank, '50.00', '2026-11-11'))->toBeNull()
        ->and(app(ScheduledSavingSkipService::class)->spreadDetail('0.00', collect([new ScheduledSaving(['amount' => '50.00'])]), 'EUR'))->toBeNull();
});
