<?php

use App\Enums\PiggyBankEventType;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Services\ScheduleRecalculationService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

/**
 * The two endpoints of "Change Your Plan" (#573): the preview, which writes nothing and
 * answers with every line the page shows, and the write, which stores the plan the saver
 * confirmed or answers 409 when it is no longer the plan.
 *
 * The clock is frozen on Friday 13 November 2026 at noon UTC and the saver is on UTC. The
 * plan is the mockups' "New laptop": euros, monthly on the 7th, goal 3,000, five savings of
 * 250 saved, seven of 250 pending from 7 December 2026 to 7 June 2027. Premium is not
 * enforced unless a test turns it on, so the goal mode is open.
 */
beforeEach(function () {
    app()->setLocale('en');
    Carbon::setTestNow(Carbon::parse('2026-11-13 12:00:00', 'UTC'));
    config()->set('features.premium_enforced', false);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * @param  array<int, array{0: string, 1: int|float, 2?: string}>  $savings  Date, amount and status (pending when left out)
 * @param  array<string, mixed>  $attributes
 * @return array{0: User, 1: PiggyBank}
 */
function replanEndpointPiggyBank(array $savings, float $goal, array $attributes = [], ?User $owner = null): array
{
    $owner ??= User::factory()->create(['timezone' => 'UTC']);

    $piggyBank = PiggyBank::factory()->create(array_merge([
        'user_id' => $owner->id,
        'type' => 'scheduled',
        'status' => 'active',
        'currency' => 'EUR',
        'selected_frequency' => 'months',
        'starting_amount' => 0,
        'final_total' => $goal,
    ], $attributes));

    foreach (array_values($savings) as $offset => $saving) {
        $status = $saving[2] ?? ScheduledSaving::STATUS_PENDING;

        $row = ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $offset + 1,
            'amount' => $saving[1],
            'saving_date' => $saving[0],
            'status' => $status,
            'saved_amount' => $status === ScheduledSaving::STATUS_SAVED ? $saving[1] : null,
        ]);

        if ($status === ScheduledSaving::STATUS_SAVED) {
            $piggyBank->transactions()->create([
                'user_id' => $piggyBank->user_id,
                'scheduled_saving_id' => $row->id,
                'type' => 'scheduled_add',
                'amount' => $saving[1],
            ]);
        }
    }

    return [$owner, $piggyBank];
}

/**
 * @param  array<string, mixed>  $attributes
 * @return array{0: User, 1: PiggyBank}
 */
function replanEndpointLaptop(array $attributes = [], ?User $owner = null): array
{
    return replanEndpointPiggyBank([
        ['2026-07-07', 250, 'saved'], ['2026-08-07', 250, 'saved'], ['2026-09-07', 250, 'saved'],
        ['2026-10-07', 250, 'saved'], ['2026-11-07', 250, 'saved'],
        ['2026-12-07', 250], ['2027-01-07', 250], ['2027-02-07', 250], ['2027-03-07', 250],
        ['2027-04-07', 250], ['2027-05-07', 250], ['2027-06-07', 250],
    ], 3000, $attributes, $owner);
}

/**
 * @param  array<string, mixed>  $body
 */
function replanPreviewPost(User $user, PiggyBank $piggyBank, array $body, string $locale = 'en'): TestResponse
{
    return actingAs($user)->postJson(
        localizedRoute('localized.piggy-banks.replan-preview', ['piggy_id' => $piggyBank->id], $locale),
        $body
    );
}

/**
 * The write, with the fingerprint of a preview taken just before it unless one is given.
 *
 * @param  array<string, mixed>  $body
 */
function replanWritePost(User $user, PiggyBank $piggyBank, array $body, string $locale = 'en'): TestResponse
{
    $body['fingerprint'] ??= replanPreviewPost($user, $piggyBank, $body, $locale)->json('fingerprint');

    return actingAs($user)->postJson(
        localizedRoute('localized.piggy-banks.replan', ['piggy_id' => $piggyBank->id], $locale),
        $body
    );
}

/**
 * Everything a refused write must leave alone.
 *
 * @return array<int, mixed>
 */
function replanEndpointSnapshot(PiggyBank $piggyBank): array
{
    return [
        $piggyBank->scheduledSavings()->orderBy('id')->get()->toArray(),
        $piggyBank->fresh()->getAttributes(),
        $piggyBank->events()->count(),
    ];
}

/**
 * @return array<int, string> The pending savings' amounts, in due-date order
 */
function replanEndpointAmounts(PiggyBank $piggyBank): array
{
    return $piggyBank->scheduledSavings()->where('status', 'pending')->active()
        ->orderBy('saving_date')->orderBy('saving_number')->pluck('amount')->all();
}

/*
|--------------------------------------------------------------------------
| The preview
|--------------------------------------------------------------------------
*/

it('answers with every line of the amount preview and writes nothing', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();
    $before = replanEndpointSnapshot($piggyBank);

    $response = replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => '400']);

    $response->assertOk()->assertJson([
        'mode' => 'amount',
        'outcome' => 'replanned',
        'helper' => 'Now €250.00. You have €1,750.00 left to save.',
        'sentence' => '5 savings: 4 of €400.00 and a last one of €150.00.',
        'info' => 'Only €150.00 is left after 4 savings of €400.00, so the last one is smaller.',
        'finish' => ['text' => 'You finish on 7 Apr 2027,', 'change' => '2 months sooner than now.'],
        'list' => ['show' => 'See all 5 savings', 'hide' => 'Hide the 5 savings'],
        'notices' => [],
        'unchanged' => null,
        'button' => 'Update My Plan',
    ]);

    expect($response->json('confirm'))->toBe([
        'title' => 'Save €400.00 each time from now on?',
        'sentence' => '5 savings: 4 of €400.00 and a last one of €150.00.',
        'finish' => ['text' => 'You finish on 7 Apr 2027,', 'change' => '2 months sooner than now.'],
        'button' => 'Yes, update my plan',
    ]);

    expect($response->json('fingerprint'))->toMatch('/^[0-9a-f]{64}$/')
        ->and(replanEndpointSnapshot($piggyBank))->toBe($before);

    foreach (['heading', 'summary', 'next_label', 'next', 'more', 'last', 'keeps'] as $gone) {
        $response->assertJsonMissingPath($gone);
    }
});

it('says a lower amount ends later, and a higher one sooner', function (string $value, string $sentence, array $finish, string $show) {
    // The frames' plan: one saving of 400 saved, six of 400 and a last one of 200 pending to 9 July 2027
    [$owner, $piggyBank] = replanEndpointPiggyBank([
        ['2026-11-09', 400, 'saved'],
        ['2027-01-09', 400], ['2027-02-09', 400], ['2027-03-09', 400], ['2027-04-09', 400],
        ['2027-05-09', 400], ['2027-06-09', 400], ['2027-07-09', 200],
    ], 3000);

    replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => $value])->assertOk()->assertJson([
        'helper' => 'Now €400.00. You have €2,600.00 left to save.',
        'sentence' => $sentence,
        'finish' => $finish,
        'list' => ['show' => $show],
    ]);
})->with([
    'frame 1' => ['300', '9 savings: 8 of €300.00 and a last one of €200.00.',
        ['text' => 'You finish on 9 Sep 2027,', 'change' => '2 months later than now.'], 'See all 9 savings'],
    'frame 2' => ['1000', '3 savings: 2 of €1,000.00 and a last one of €600.00.',
        ['text' => 'You finish on 9 Mar 2027,', 'change' => '4 months sooner than now.'], 'See all 3 savings'],
    'frame 6' => ['5000', '1 saving of €2,600.00.',
        ['text' => 'You finish on 9 Jan 2027,', 'change' => '6 months sooner than now.'], 'See the saving'],
]);

it('answers with the goal preview, where a small leftover joins the last saving', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    $response = replanPreviewPost($owner, $piggyBank, ['mode' => 'goal', 'value' => '2800'])->assertOk()->assertJson([
        'outcome' => 'replanned',
        'helper' => 'Now €3,000.00. You have saved €1,250.00.',
        'sentence' => '6 savings: 5 of €250.00 and a last one of €300.00.',
        'info' => 'The €50.00 left over is added to the last saving, so there is no extra saving of only €50.00.',
        'finish' => ['text' => 'You finish on 7 May 2027,', 'change' => '1 month sooner than now.'],
        'list' => ['show' => 'See all 6 savings', 'hide' => 'Hide the 6 savings'],
    ]);

    expect($response->json('confirm'))->toBe([
        'title' => 'Change your goal to €2,800.00?',
        'sentence' => '6 savings: 5 of €250.00 and a last one of €300.00.',
        'finish' => ['text' => 'You finish on 7 May 2027,', 'change' => '1 month sooner than now.'],
        'button' => 'Yes, update my plan',
    ]);
});

it('says a lowered goal ends sooner, and a raised one later, with no info for an even plan', function (string $value, string $sentence, array $finish) {
    // The frames' plan: twelve savings of 250 from 7 January 2027, nothing saved
    [$owner, $piggyBank] = replanEndpointPiggyBank(
        array_map(fn (int $month) => [Carbon::parse('2027-01-07')->addMonthsNoOverflow($month)->toDateString(), 250], range(0, 11)),
        3000
    );

    replanPreviewPost($owner, $piggyBank, ['mode' => 'goal', 'value' => $value])->assertOk()->assertJson([
        'helper' => 'Now €3,000.00. You have saved €0.00.',
        'sentence' => $sentence,
        'info' => null,
        'finish' => $finish,
    ]);
})->with([
    'frame 7' => ['2500', '10 savings of €250.00.', ['text' => 'You finish on 7 Oct 2027,', 'change' => '2 months sooner than now.']],
    'frame 8' => ['3500', '14 savings of €250.00.', ['text' => 'You finish on 7 Feb 2028,', 'change' => '2 months later than now.']],
]);

it('ends the finish line with "the same as now." when the last date does not move', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    replanPreviewPost($owner, $piggyBank, ['mode' => 'goal', 'value' => '2950'])->assertOk()->assertJson([
        'sentence' => '7 savings: 6 of €250.00 and a last one of €200.00.',
        'info' => 'Only €200.00 is left after 6 savings of €250.00, so the last one is smaller.',
        'finish' => ['text' => 'You finish on 7 Jun 2027,', 'change' => 'the same as now.'],
    ]);
});

it('answers with the already-reached box for a goal at or below what is saved', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    $response = replanPreviewPost($owner, $piggyBank, ['mode' => 'goal', 'value' => '1200']);

    $response->assertOk()->assertJson([
        'outcome' => 'completes',
        'complete' => [
            'title' => 'You have already saved €1,250.00, more than a goal of €1,200.00.',
            'text' => 'Finishing marks this piggy bank done. Your €1,250.00 stays in it, and the 7 planned savings and their reminders stop.',
        ],
        'button' => 'Finish This Goal',
    ])->assertJsonMissingPath('sentence')->assertJsonMissingPath('complete.label')->assertJsonMissingPath('complete.lines');

    expect($response->json('confirm'))->toBe([
        'title' => 'Finish this goal now?',
        'sentence' => 'You have already saved €1,250.00, more than a goal of €1,200.00.',
        'text' => 'Finishing marks this piggy bank done. Your €1,250.00 stays in it, and the 7 planned savings and their reminders stop.',
        'button' => 'Yes, finish this goal',
    ]);
});

it('says the saved amount reaches the goal when the two are equal', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    replanPreviewPost($owner, $piggyBank, ['mode' => 'goal', 'value' => '1250'])->assertOk()
        ->assertJsonPath('complete.title', 'You have already saved €1,250.00, which reaches a goal of €1,250.00.');
});

it('names one planned saving, or none, in the already-reached box', function (array $pending, string $text) {
    [$owner, $piggyBank] = replanEndpointPiggyBank(
        [['2026-10-07', 250, 'saved'], ['2026-11-07', 250, 'saved'], ...$pending], 3000
    );

    replanPreviewPost($owner, $piggyBank, ['mode' => 'goal', 'value' => '400'])->assertOk()
        ->assertJsonPath('complete.text', $text);
})->with([
    'one pending saving' => [[['2026-12-07', 250]],
        'Finishing marks this piggy bank done. Your €500.00 stays in it, and the planned saving and its reminder stop.'],
    'no pending saving' => [[], 'Finishing marks this piggy bank done. Your €500.00 stays in it.'],
]);

it('answers with one saving of what is left for an amount at or above it, and refuses nothing', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => '5000'])->assertOk()->assertJson([
        'outcome' => 'replanned',
        'sentence' => '1 saving of €1,750.00.',
        'info' => null,
        'finish' => ['text' => 'You finish on 7 Dec 2026,', 'change' => '6 months sooner than now.'],
        'list' => ['show' => 'See the saving', 'hide' => 'Hide the saving'],
        'confirm' => ['title' => 'Save €5,000.00 each time from now on?', 'sentence' => '1 saving of €1,750.00.'],
    ]);
});

it('marks a plan that changes nothing', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => '250'])->assertOk()->assertJson([
        'outcome' => 'unchanged',
        'unchanged' => 'This is already your plan.',
    ]);
});

it('answers with the helper line alone when no value is typed', function (string $mode, string $helper) {
    [$owner, $piggyBank] = replanEndpointLaptop();

    replanPreviewPost($owner, $piggyBank, ['mode' => $mode, 'value' => ''])
        ->assertOk()->assertExactJson(['helper' => $helper]);

    replanPreviewPost($owner, $piggyBank, ['mode' => $mode])
        ->assertOk()->assertExactJson(['helper' => $helper]);
})->with([
    'amount' => ['amount', 'Now €250.00. You have €1,750.00 left to save.'],
    'goal' => ['goal', 'Now €3,000.00. You have saved €1,250.00.'],
]);

it('names the range under the amount field when the pending savings differ before the last one', function (string $locale, string $helper) {
    app()->setLocale($locale);
    // A spread skip's plan: four of 275, then three of 250
    [$owner, $piggyBank] = replanEndpointPiggyBank([
        ['2026-12-07', 275], ['2027-01-07', 275], ['2027-02-07', 275], ['2027-03-07', 275],
        ['2027-04-07', 250], ['2027-05-07', 250], ['2027-06-07', 250],
    ], 1850);

    replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => ''], $locale)
        ->assertOk()->assertExactJson(['helper' => $helper]);
})->with([
    'English' => ['en', 'Your savings are between €250.00 and €275.00 now. You have €1,850.00 left to save.'],
    'French' => ['fr', "Vos versements sont actuellement compris entre 250,00\u{a0}€ et 275,00\u{a0}€. Il vous reste 1\u{202f}850,00\u{a0}€ à épargner."],
    'Turkish' => ['tr', 'Birikimlerin şu an €250,00 ile €275,00 arasında. Biriktirmen gereken €1.850,00 kaldı.'],
]);

it('keeps one amount under the field when only the last saving differs, and in goal mode', function () {
    [$owner, $piggyBank] = replanEndpointPiggyBank([
        ['2026-12-07', 150], ['2027-01-07', 150], ['2027-02-07', 150], ['2027-03-07', 100],
    ], 550);

    replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => ''])
        ->assertOk()->assertExactJson(['helper' => 'Now €150.00. You have €550.00 left to save.']);

    replanPreviewPost($owner, $piggyBank, ['mode' => 'goal', 'value' => ''])
        ->assertOk()->assertExactJson(['helper' => 'Now €550.00. You have saved €0.00.']);
});

it('names uneven and overdue savings in a goal preview', function () {
    [$owner, $piggyBank] = replanEndpointPiggyBank([
        ['2026-10-07', 300], ['2026-11-07', 300], ['2026-12-07', 250], ['2027-01-07', 150],
    ], 1000);

    replanPreviewPost($owner, $piggyBank, ['mode' => 'goal', 'value' => '1300'])->assertOk()->assertJson([
        'helper' => 'Now €1,000.00. You have saved €0.00.',
        'sentence' => '5 savings: 4 of €300.00 and a last one of €100.00.',
        'info' => 'Only €100.00 is left after 4 savings of €300.00, so the last one is smaller.',
        'finish' => ['text' => 'You finish on 7 Apr 2027,', 'change' => '3 months later than now.'],
        'notices' => [
            'Your savings are not all the same today. The new plan evens them out.',
            'Your 2 overdue savings are part of the new plan, which starts on 7 Dec 2026.',
        ],
        'confirm' => [
            'title' => 'Change your goal to €1,300.00?',
            'sentence' => '5 savings: 4 of €300.00 and a last one of €100.00.',
            'finish' => ['change' => '3 months later than now.'],
        ],
    ]);
});

it('says nothing about uneven savings when only the last one differs', function () {
    // The owner's staging plan of 2026-12-09: 7 savings of 400 and a last one of 200, goal lowered to 2,500
    $savings = [];
    foreach (range(0, 7) as $offset) {
        $savings[] = [Carbon::parse('2026-12-09')->addMonthsNoOverflow($offset)->toDateString(), $offset < 7 ? 400 : 200];
    }
    [$owner, $piggyBank] = replanEndpointPiggyBank($savings, 3000);

    replanPreviewPost($owner, $piggyBank, ['mode' => 'goal', 'value' => '2500'])->assertOk()
        ->assertJsonPath('sentence', '7 savings: 6 of €400.00 and a last one of €100.00.')
        ->assertJsonPath('notices', []);
});

it('names an even plan without an info sentence', function () {
    [$owner, $piggyBank] = replanEndpointPiggyBank([['2026-12-07', 100], ['2027-01-07', 100], ['2027-02-07', 100]], 300);

    $response = replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => '150'])->assertOk();

    expect($response->json('sentence'))->toBe('2 savings of €150.00.')
        ->and($response->json('info'))->toBeNull()
        ->and($response->json('confirm.sentence'))->toBe('2 savings of €150.00.')
        ->and(array_keys($response->json('confirm')))->toBe(['title', 'sentence', 'finish', 'button']);
});

it('counts how far the finish moves in the plan\'s own period', function (string $frequency, array $pendingDates, string $change) {
    [$owner, $piggyBank] = replanEndpointPiggyBank(
        array_map(fn (string $date) => [$date, 100], $pendingDates),
        100 * count($pendingDates),
        ['selected_frequency' => $frequency],
    );

    replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => '120'])->assertOk()->assertJson([
        'sentence' => '5 savings of €120.00.',
        'finish' => ['change' => $change],
    ]);
})->with([
    'daily' => ['days', ['2026-11-14', '2026-11-15', '2026-11-16', '2026-11-17', '2026-11-18', '2026-11-19'], '1 day sooner than now.'],
    // 17 November 2026 is a Tuesday
    'weekly' => ['weeks', ['2026-11-17', '2026-11-24', '2026-12-01', '2026-12-08', '2026-12-15', '2026-12-22'], '1 week sooner than now.'],
    'every two weeks' => ['two_weeks', ['2026-11-17', '2026-12-01', '2026-12-15', '2026-12-29', '2027-01-12', '2027-01-26'], '2 weeks sooner than now.'],
    'monthly on the last day' => ['months', ['2026-11-30', '2026-12-31', '2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30'], '1 month sooner than now.'],
    'yearly' => ['years', ['2027-06-07', '2028-06-07', '2029-06-07', '2030-06-07', '2031-06-07', '2032-06-07'], '1 year sooner than now.'],
]);

it('moves a large count up a unit and says about when it is rounded', function (string $frequency, int $pending, string $amount, string $change, string $locale = 'en') {
    $step = match ($frequency) {
        'days' => fn (Carbon $date, int $offset) => $date->addDays($offset),
        'weeks' => fn (Carbon $date, int $offset) => $date->addWeeks($offset),
        default => fn (Carbon $date, int $offset) => $date->addMonthsNoOverflow($offset),
    };

    // Each plan has savings of 100; a smaller amount adds savings at the end, one period each
    $savings = [];
    foreach (range(0, $pending - 1) as $offset) {
        $savings[] = [$step(Carbon::parse('2026-11-17'), $offset)->toDateString(), 100];
    }
    [$owner, $piggyBank] = replanEndpointPiggyBank($savings, 100 * $pending, ['selected_frequency' => $frequency]);

    replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => $amount], $locale)->assertOk()
        ->assertJsonPath('finish.change', $change)
        ->assertJsonPath('confirm.finish.change', $change);
})->with([
    '45 days' => ['days', 45, '50', '45 days later than now.'],
    '60 days' => ['days', 60, '50', '60 days later than now.'],
    '61 days' => ['days', 61, '50', 'about 2 months later than now.'],
    '1,140 days' => ['days', 380, '25', 'about 3 years later than now.'],
    '12 weeks' => ['weeks', 12, '50', '12 weeks later than now.'],
    '13 weeks' => ['weeks', 13, '50', 'about 3 months later than now.'],
    '156 weeks' => ['weeks', 52, '25', 'about 3 years later than now.'],
    '14 months' => ['months', 14, '50', '14 months later than now.'],
    '24 months' => ['months', 24, '50', '24 months later than now.'],
    '30 months' => ['months', 30, '50', 'about 3 years later than now.'],
    '36 months' => ['months', 36, '50', '3 years later than now.'],
    '1,140 days in French' => ['days', 380, '25', 'environ 3 ans plus tard qu’actuellement.', 'fr'],
    '1,140 days in Turkish' => ['days', 380, '25', 'şimdikinden yaklaşık 3 yıl daha geç.', 'tr'],
]);

it('writes a count as the page\'s language does', function () {
    [$owner, $piggyBank] = replanEndpointPiggyBank(
        [['2026-11-14', 100], ['2026-11-15', 100], ['2026-11-16', 100]], 300, ['selected_frequency' => 'days', 'currency' => 'JPY', 'final_total' => 3000],
    );

    replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => '2'])->assertOk()->assertJson([
        'sentence' => '1,500 savings of ¥2.',
        'list' => ['show' => 'See all 1,500 savings', 'hide' => 'Hide the 1,500 savings'],
    ]);
});

it('answers in French and in Turkish', function (string $locale, array $expected) {
    app()->setLocale($locale);
    [$owner, $piggyBank] = replanEndpointLaptop();

    replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => '400'], $locale)->assertOk()->assertJson($expected);
})->with([
    'French' => ['fr', [
        'helper' => "Actuellement 250,00\u{a0}€. Il vous reste 1\u{202f}750,00\u{a0}€ à épargner.",
        'sentence' => "5 versements : 4 de 400,00\u{a0}€ et un dernier de 150,00\u{a0}€.",
        'info' => "Il ne reste que 150,00\u{a0}€ après 4 versements de 400,00\u{a0}€, le dernier est donc plus petit.",
        'finish' => ['text' => 'Vous terminez le 7 avr. 2027,', 'change' => '2 mois plus tôt qu’actuellement.'],
        'list' => ['show' => 'Voir les 5 versements', 'hide' => 'Masquer les 5 versements'],
        'button' => 'Mettre à jour mon plan',
        'confirm' => [
            'title' => "Épargner 400,00\u{a0}€ à chaque fois désormais ?",
            'sentence' => "5 versements : 4 de 400,00\u{a0}€ et un dernier de 150,00\u{a0}€.",
            'finish' => ['change' => '2 mois plus tôt qu’actuellement.'],
            'button' => 'Oui, mettre à jour mon plan',
        ],
    ]],
    'Turkish' => ['tr', [
        'helper' => 'Şu an €250,00. Biriktirmen gereken €1.750,00 kaldı.',
        'sentence' => '5 birikim: €400,00 tutarında 4 tane ve son olarak €150,00.',
        'info' => '€400,00 tutarında 4 birikimden sonra yalnızca €150,00 kalıyor, bu yüzden sonuncusu daha küçük.',
        'finish' => ['text' => 'Bitiş tarihin 7 Nis 2027,', 'change' => 'şimdikinden 2 ay daha erken.'],
        'list' => ['show' => '5 birikimi gör', 'hide' => '5 birikimi gizle'],
        'button' => 'Planımı güncelle',
        'confirm' => [
            'sentence' => '5 birikim: €400,00 tutarında 4 tane ve son olarak €150,00.',
            'finish' => ['change' => 'şimdikinden 2 ay daha erken.'],
            'button' => 'Evet, planımı güncelle',
        ],
    ]],
]);

it('answers with the already-reached box in French and in Turkish', function (string $locale, array $complete) {
    app()->setLocale($locale);
    [$owner, $piggyBank] = replanEndpointLaptop();

    replanPreviewPost($owner, $piggyBank, ['mode' => 'goal', 'value' => '1200'], $locale)->assertOk()->assertJson(['complete' => $complete]);
})->with([
    'French' => ['fr', [
        'title' => "Vous avez déjà épargné 1\u{202f}250,00\u{a0}€, plus qu’un objectif de 1\u{202f}200,00\u{a0}€.",
        'text' => "En terminant, vous marquez cette tirelire comme terminée. Vos 1\u{202f}250,00\u{a0}€ y restent, et les 7 versements prévus et leurs rappels s’arrêtent.",
    ]],
    'Turkish' => ['tr', [
        'title' => '€1.250,00 biriktirdin, bu €1.200,00 hedefinden fazla.',
        'text' => 'Bitirince bu kumbara tamamlandı olarak işaretlenir. €1.250,00 kumbarada kalır, planlı 7 birikim ve hatırlatmaları durur.',
    ]],
]);

/*
|--------------------------------------------------------------------------
| The list of the new savings, on request
|--------------------------------------------------------------------------
*/

it('leaves the list out of a preview that does not ask for it', function (array $body) {
    [$owner, $piggyBank] = replanEndpointLaptop();

    replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => '400'] + $body)->assertOk()
        ->assertJsonPath('sentence', '5 savings: 4 of €400.00 and a last one of €150.00.')
        ->assertJsonMissingPath('rows')
        ->assertJsonMissingPath('rows_more')
        ->assertJsonMissingPath('rows_hint');
})->with([
    'no flag' => [[]],
    'the flag turned off' => [['list' => false]],
]);

it('answers with every new saving when the list is asked for, beside the same preview', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();
    $before = replanEndpointSnapshot($piggyBank);
    $plain = replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => '400'])->json();

    $response = replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => '400', 'list' => true])->assertOk();

    $response->assertJson($plain)->assertJson([
        'rows_more' => null,
        'rows_hint' => null,
    ]);

    expect($response->json('rows'))->toBe([
        ['date' => '7 Dec 2026', 'amount' => '€400.00'],
        ['date' => '7 Jan 2027', 'amount' => '€400.00'],
        ['date' => '7 Feb 2027', 'amount' => '€400.00'],
        ['date' => '7 Mar 2027', 'amount' => '€400.00'],
        ['date' => '7 Apr 2027', 'amount' => '€150.00'],
    ])->and(replanEndpointSnapshot($piggyBank))->toBe($before);
});

it('lists the one saving of an amount at or above what is left', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => '5000', 'list' => true])->assertOk()
        ->assertJsonPath('rows', [['date' => '7 Dec 2026', 'amount' => '€1,750.00']])
        ->assertJsonPath('rows_hint', null);
});

it('adds the scroll hint only to a list of more than seven savings', function (string $mode, string $value, int $rows, ?string $hint) {
    [$owner, $piggyBank] = replanEndpointLaptop();

    $response = replanPreviewPost($owner, $piggyBank, ['mode' => $mode, 'value' => $value, 'list' => true])->assertOk();

    expect($response->json('rows'))->toHaveCount($rows)
        ->and($response->json('rows_hint'))->toBe($hint)
        ->and($response->json('rows_more'))->toBeNull();
})->with([
    'seven savings' => ['goal', '2950', 7, null],
    'eight savings' => ['goal', '3250', 8, 'Scroll the list to see all 8.'],
    'eighteen savings' => ['amount', '100', 18, 'Scroll the list to see all 18.'],
]);

it('lists the first 1,000 savings of a longer plan and says how many more follow', function () {
    [$owner, $piggyBank] = replanEndpointPiggyBank(
        [['2026-11-14', 100], ['2026-11-15', 100], ['2026-11-16', 100]], 300, ['selected_frequency' => 'days', 'currency' => 'JPY', 'final_total' => 3000],
    );

    $response = replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => '2', 'list' => true])->assertOk();

    expect($response->json('rows'))->toHaveCount(1000)
        ->and($response->json('rows.0'))->toBe(['date' => '14 Nov 2026', 'amount' => '¥2'])
        ->and($response->json('rows.999'))->toBe(['date' => '9 Aug 2029', 'amount' => '¥2'])
        ->and($response->json('rows_more'))->toBe('And 500 more, the last on 22 Dec 2030.')
        ->and($response->json('rows_hint'))->toBe('Scroll the list to see the first 1,000.');
});

it('still names the whole count in the hint for a plan of exactly 1,000 savings', function () {
    [$owner, $piggyBank] = replanEndpointPiggyBank(
        [['2026-11-14', 100], ['2026-11-15', 100], ['2026-11-16', 100]], 300, ['selected_frequency' => 'days', 'currency' => 'JPY', 'final_total' => 3000],
    );

    $response = replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => '3', 'list' => true])->assertOk();

    expect($response->json('rows'))->toHaveCount(1000)
        ->and($response->json('rows_more'))->toBeNull()
        ->and($response->json('rows_hint'))->toBe('Scroll the list to see all 1,000.');
});

it('words the hint of a list longer than its box in French and in Turkish', function (string $locale, string $hint) {
    [$owner, $piggyBank] = replanEndpointPiggyBank(
        [['2026-11-14', 100], ['2026-11-15', 100], ['2026-11-16', 100]], 300, ['selected_frequency' => 'days', 'currency' => 'JPY', 'final_total' => 3000],
    );

    replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => '2', 'list' => true], $locale)->assertOk()
        ->assertJsonPath('rows_hint', $hint);
})->with([
    'French' => ['fr', "Faites défiler la liste pour voir les 1\u{202f}000 premiers."],
    'Turkish' => ['tr', 'İlk 1.000 birikimi görmek için listeyi kaydır.'],
]);

it('words the list\'s two lines in French and in Turkish', function (string $locale, string $hint) {
    app()->setLocale($locale);
    [$owner, $piggyBank] = replanEndpointLaptop();

    replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => '100', 'list' => true], $locale)->assertOk()
        ->assertJsonPath('rows_hint', $hint);

    expect(__('replan.list.more', ['count' => '500', 'date' => 'X']))->not->toContain('replan.list.more');
})->with([
    'French' => ['fr', 'Faites défiler la liste pour voir les 18 versements.'],
    'Turkish' => ['tr', '18 birikimin tümünü görmek için listeyi kaydır.'],
]);

it('adds no list to a plan that completes the piggy bank', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    replanPreviewPost($owner, $piggyBank, ['mode' => 'goal', 'value' => '1200', 'list' => true])->assertOk()
        ->assertJsonPath('outcome', 'completes')
        ->assertJsonMissingPath('rows');
});

it('refuses a list as it refuses any preview', function () {
    config()->set('features.premium_enforced', true);
    [$owner, $piggyBank] = replanEndpointLaptop();

    replanPreviewPost($owner, $piggyBank, ['mode' => 'goal', 'value' => '2800', 'list' => true])
        ->assertForbidden()->assertJsonMissingPath('rows');

    replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => '0', 'list' => true])
        ->assertStatus(422)->assertJsonValidationErrors('value');

    replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => '400', 'list' => 'all'])
        ->assertStatus(422)->assertJsonValidationErrors('list');
});

it('accepts decimals up to the currency\'s places', function (string $currency, string $value, bool $accepted) {
    [$owner, $piggyBank] = replanEndpointPiggyBank(
        [['2026-12-07', 1000], ['2027-01-07', 1000], ['2027-02-07', 1000]], 3000, ['currency' => $currency]
    );

    $response = replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => $value]);

    $accepted
        ? $response->assertOk()->assertJsonPath('outcome', 'replanned')
        : $response->assertStatus(422)->assertJsonValidationErrors('value');
})->with([
    'two decimals in euros' => ['EUR', '400.55', true],
    'one decimal in euros' => ['EUR', '400.5', true],
    'three decimals in euros' => ['EUR', '400.555', false],
    'a whole number in yen' => ['JPY', '400', true],
    'a decimal in yen' => ['JPY', '400.5', false],
    'zero' => ['EUR', '0', false],
    'a negative number' => ['EUR', '-5', false],
    'not a number' => ['EUR', 'abc', false],
]);

it('refuses a request without a known mode', function (array $body) {
    [$owner, $piggyBank] = replanEndpointLaptop();

    replanPreviewPost($owner, $piggyBank, $body)->assertStatus(422)->assertJsonValidationErrors('mode');
})->with([
    'no mode' => [['value' => '400']],
    'an unknown mode' => [['mode' => 'date', 'value' => '400']],
]);

it('refuses a piggy bank that is not an active scheduled one, with or without a value', function (array $attributes, array $body) {
    [$owner, $piggyBank] = replanEndpointLaptop();
    $piggyBank->update($attributes);
    $before = replanEndpointSnapshot($piggyBank);

    replanPreviewPost($owner, $piggyBank, $body)
        ->assertStatus(422)->assertExactJson(['error' => __('piggy_bank_not_active')]);

    actingAs($owner)->postJson(
        localizedRoute('localized.piggy-banks.replan', ['piggy_id' => $piggyBank->id]),
        ['mode' => 'amount', 'value' => '400', 'fingerprint' => str_repeat('a', 64)]
    )->assertStatus(422)->assertExactJson(['error' => __('piggy_bank_not_active')]);

    expect(replanEndpointSnapshot($piggyBank))->toBe($before);
})->with([
    'paused' => [['status' => 'paused']],
    'done' => [['status' => 'done']],
    'cancelled' => [['status' => 'cancelled']],
    'classic' => [['type' => 'classic']],
])->with([
    'with a value' => [['mode' => 'amount', 'value' => '400']],
    'without a value' => [['mode' => 'amount']],
]);

it('refuses another user\'s piggy bank', function () {
    [, $piggyBank] = replanEndpointLaptop();
    $stranger = User::factory()->create();
    $before = replanEndpointSnapshot($piggyBank);

    replanPreviewPost($stranger, $piggyBank, ['mode' => 'amount', 'value' => '400'])->assertForbidden();

    actingAs($stranger)->postJson(
        localizedRoute('localized.piggy-banks.replan', ['piggy_id' => $piggyBank->id]),
        ['mode' => 'amount', 'value' => '400', 'fingerprint' => str_repeat('a', 64)]
    )->assertForbidden();

    expect(replanEndpointSnapshot($piggyBank))->toBe($before);
});

// A signed-out JSON request is redirected to the sign-in page here, as on the skip endpoints (#1048)
it('sends a guest to sign in', function () {
    [, $piggyBank] = replanEndpointLaptop();

    $this->postJson(localizedRoute('localized.piggy-banks.replan-preview', ['piggy_id' => $piggyBank->id]), ['mode' => 'amount', 'value' => '400'])
        ->assertRedirect();
    $this->postJson(localizedRoute('localized.piggy-banks.replan', ['piggy_id' => $piggyBank->id]), ['mode' => 'amount', 'value' => '400'])
        ->assertRedirect();
});

/*
|--------------------------------------------------------------------------
| The write
|--------------------------------------------------------------------------
*/

it('stores a new amount, flashes the message and answers with the page', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    $response = replanWritePost($owner, $piggyBank, ['mode' => 'amount', 'value' => '400']);

    $response->assertOk()->assertExactJson([
        'redirect' => localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]),
    ])->assertSessionHas('replan_result', [
        'heading' => 'Your plan is updated: €400.00 per saving.',
        'chips' => ['5 savings left', 'Last one €150.00 on 7 Apr 2027'],
        'text' => 'Your next saving is €400.00 on 7 December 2026. Your goal stays €3,000.00.',
        'link' => 'See your saving schedule',
    ]);

    $piggyBank = $piggyBank->fresh();

    expect(replanEndpointAmounts($piggyBank))->toBe(['400.00', '400.00', '400.00', '400.00', '150.00'])
        ->and($piggyBank->uptodate_final_total)->toBeNull()
        ->and($piggyBank->events()->count())->toBe(0);
});

it('stores a new goal with its event and leaves the original goal alone', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    replanWritePost($owner, $piggyBank, ['mode' => 'goal', 'value' => '2800'])
        ->assertOk()
        ->assertSessionHas('replan_result', [
            'heading' => 'Your plan is updated: your goal is now €2,800.00.',
            'chips' => ['6 savings left', 'Last one €300.00 on 7 May 2027'],
            'text' => 'Your next saving is €250.00 on 7 December 2026.',
            'link' => 'See your saving schedule',
        ]);

    $piggyBank = $piggyBank->fresh();
    $event = $piggyBank->events()->sole();

    expect(replanEndpointAmounts($piggyBank))->toBe(['250.00', '250.00', '250.00', '250.00', '250.00', '300.00'])
        ->and((float) $piggyBank->uptodate_final_total)->toBe(2800.0)
        ->and((float) $piggyBank->getRawOriginal('final_total'))->toBe(3000.0)
        ->and($event->event_type)->toBe(PiggyBankEventType::GoalChanged)
        ->and($event->context)->toBe(['reason' => 'user_edit'])
        ->and($event->actor_user_id)->toBe($owner->id);
});

it('finishes the piggy bank for a goal at or below what is saved', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    replanWritePost($owner, $piggyBank, ['mode' => 'goal', 'value' => '1200'])
        ->assertOk()
        ->assertSessionHas('replan_result', [
            'heading' => 'Your goal is reached, and your piggy bank is done.',
            'chips' => [],
            'text' => null,
            'link' => null,
        ]);

    $piggyBank = $piggyBank->fresh();

    expect($piggyBank->status)->toBe('done')
        ->and($piggyBank->scheduledSavings()->where('archived', true)->count())->toBe(0)
        ->and($piggyBank->events()->orderBy('id')->pluck('event_type')->all())
        ->toBe([PiggyBankEventType::GoalChanged, PiggyBankEventType::Completed]);
});

it('leaves out the last-saving chip when every new saving has the same amount', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    replanWritePost($owner, $piggyBank, ['mode' => 'amount', 'value' => '350'])
        ->assertOk()
        ->assertSessionHas('replan_result', fn (array $result) => $result['chips'] === ['5 savings left']);
});

it('writes nothing and answers 409 with the fresh preview when the plan changed', function (string $mode, string $value, Closure $change, ?string $now, array $freshPreview) {
    [$owner, $piggyBank] = $now === null
        ? replanEndpointLaptop()
        : replanEndpointPiggyBank([['2026-11-14', 100], ['2026-11-15', 100], ['2026-11-16', 100]], 300, ['selected_frequency' => 'days']);

    $fingerprint = replanPreviewPost($owner, $piggyBank, ['mode' => $mode, 'value' => $value])->json('fingerprint');

    $change($piggyBank);
    if ($now !== null) {
        Carbon::setTestNow(Carbon::parse($now, 'UTC'));
    }
    $before = replanEndpointSnapshot($piggyBank);

    $response = replanWritePost($owner, $piggyBank, ['mode' => $mode, 'value' => $value, 'fingerprint' => $fingerprint]);

    $response->assertStatus(409)
        ->assertJson($freshPreview + [
            'notice' => 'Your plan changed while you were looking at it. This is the new plan. Check it and confirm again.',
        ])
        ->assertJsonMissingPath('rows')
        ->assertSessionMissing('replan_result');

    expect($response->json('fingerprint'))->not->toBe($fingerprint)
        ->and($response->json('fingerprint'))->toBe(replanPreviewPost($owner, $piggyBank, ['mode' => $mode, 'value' => $value])->json('fingerprint'))
        ->and(replanEndpointSnapshot($piggyBank))->toBe($before);
})->with([
    'a saving was marked as saved' => ['amount', '400', function (PiggyBank $piggyBank) {
        $saving = $piggyBank->scheduledSavings()->where('saving_number', 6)->firstOrFail();
        $saving->update(['status' => 'saved', 'saved_amount' => 250]);
        $piggyBank->transactions()->create([
            'user_id' => $piggyBank->user_id, 'scheduled_saving_id' => $saving->id, 'type' => 'scheduled_add', 'amount' => 250,
        ]);
    }, null, ['helper' => 'Now €250.00. You have €1,500.00 left to save.', 'sentence' => '4 savings: 3 of €400.00 and a last one of €300.00.']],
    'money was added' => ['amount', '400', function (PiggyBank $piggyBank) {
        $piggyBank->transactions()->create(['user_id' => $piggyBank->user_id, 'type' => 'manual_add', 'amount' => 100]);
    }, null, ['helper' => 'Now €250.00. You have €1,650.00 left to save.', 'sentence' => '4 savings: 3 of €400.00 and a last one of €450.00.', 'finish' => ['text' => 'You finish on 7 Mar 2027,']]],
    'the saver\'s midnight passed' => ['amount', '150', fn (PiggyBank $piggyBank) => null, '2026-11-14 00:00:01',
        ['sentence' => '2 savings of €150.00.', 'finish' => ['text' => 'You finish on 16 Nov 2026,', 'change' => 'the same as now.']]],
    'money was added to a plan that completes' => ['goal', '1200', function (PiggyBank $piggyBank) {
        $piggyBank->transactions()->create(['user_id' => $piggyBank->user_id, 'type' => 'manual_add', 'amount' => 100]);
    }, null, ['outcome' => 'completes', 'complete' => ['title' => 'You have already saved €1,350.00, more than a goal of €1,200.00.']]],
]);

it('refuses to write a plan that changes nothing', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();
    $before = replanEndpointSnapshot($piggyBank);

    replanWritePost($owner, $piggyBank, ['mode' => 'amount', 'value' => '250'])
        ->assertStatus(422)->assertExactJson(['error' => 'This is already your plan.']);

    expect(replanEndpointSnapshot($piggyBank))->toBe($before);
});

it('refuses a write without a value or a fingerprint', function (array $body, string $field) {
    [$owner, $piggyBank] = replanEndpointLaptop();

    actingAs($owner)->postJson(localizedRoute('localized.piggy-banks.replan', ['piggy_id' => $piggyBank->id]), $body)
        ->assertStatus(422)->assertJsonValidationErrors($field);
})->with([
    'no value' => [['mode' => 'amount', 'fingerprint' => str_repeat('a', 64)], 'value'],
    'no fingerprint' => [['mode' => 'amount', 'value' => '400'], 'fingerprint'],
    'a short fingerprint' => [['mode' => 'amount', 'value' => '400', 'fingerprint' => 'abc'], 'fingerprint'],
]);

/*
|--------------------------------------------------------------------------
| Changing the goal is Premium, changing the amount stays free (Decision 17)
|--------------------------------------------------------------------------
*/

it('refuses the goal mode on both endpoints to a saver without Premium, and writes nothing', function () {
    config()->set('features.premium_enforced', true);
    [$owner, $piggyBank] = replanEndpointLaptop();
    $before = replanEndpointSnapshot($piggyBank);

    replanPreviewPost($owner, $piggyBank, ['mode' => 'goal', 'value' => '2800'])
        ->assertForbidden()->assertExactJson(['error' => 'Changing your goal is a Premium feature.']);

    replanPreviewPost($owner, $piggyBank, ['mode' => 'goal'])
        ->assertForbidden();

    actingAs($owner)->postJson(
        localizedRoute('localized.piggy-banks.replan', ['piggy_id' => $piggyBank->id]),
        ['mode' => 'goal', 'value' => '2800', 'fingerprint' => str_repeat('a', 64)]
    )->assertForbidden()->assertExactJson(['error' => 'Changing your goal is a Premium feature.']);

    expect(replanEndpointSnapshot($piggyBank))->toBe($before);
});

it('keeps the amount mode open to a saver without Premium', function () {
    config()->set('features.premium_enforced', true);
    [$owner, $piggyBank] = replanEndpointLaptop();

    replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => '400'])->assertOk();
    replanWritePost($owner, $piggyBank, ['mode' => 'amount', 'value' => '400'])->assertOk();

    expect(replanEndpointAmounts($piggyBank->fresh()))->toBe(['400.00', '400.00', '400.00', '400.00', '150.00']);
});

it('lets a saver with Premium change the goal', function () {
    config()->set('features.premium_enforced', true);
    [$owner, $piggyBank] = replanEndpointLaptop(owner: User::factory()->withPremium()->create(['timezone' => 'UTC']));

    replanPreviewPost($owner, $piggyBank, ['mode' => 'goal', 'value' => '2800'])->assertOk();
    replanWritePost($owner, $piggyBank, ['mode' => 'goal', 'value' => '2800'])->assertOk();

    expect((float) $piggyBank->fresh()->uptodate_final_total)->toBe(2800.0);
});

it('keeps the goal mode open to everyone while Premium is not enforced', function () {
    config()->set('features.premium_enforced', false);
    [$owner, $piggyBank] = replanEndpointLaptop();

    replanPreviewPost($owner, $piggyBank, ['mode' => 'goal', 'value' => '2800'])->assertOk();
    replanWritePost($owner, $piggyBank, ['mode' => 'goal', 'value' => '2800'])->assertOk();

    expect((float) $piggyBank->fresh()->uptodate_final_total)->toBe(2800.0);
});

/*
|--------------------------------------------------------------------------
| The preview's limiter
|--------------------------------------------------------------------------
*/

it('limits the preview to sixty a minute per user and leaves the write unthrottled', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    $first = replanPreviewPost($owner, $piggyBank, ['mode' => 'amount']);

    expect($first->headers->get('X-RateLimit-Limit'))->toBe('60');

    $write = replanWritePost($owner, $piggyBank, ['mode' => 'amount', 'value' => '400']);

    expect($write->headers->has('X-RateLimit-Limit'))->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| The form on the page
|--------------------------------------------------------------------------
*/

it('shows the form with its two modes in place of the old recalculation form', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    $html = actingAs($owner)->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]))
        ->assertOk()
        ->assertSee('Change Your Plan')
        ->assertSee('Change your goal or how much you put aside each time. You see the new plan before anything changes.')
        ->assertSee('What do you want to change?')
        ->assertSee('Amount per saving')
        ->assertSee('Update My Plan')
        ->assertDontSee('Recalculate Saving Schedule')
        ->assertDontSee('New Periodic Saving Amount')
        ->getContent();

    expect($html)->toContain('id="recalculate-section"')
        ->and($html)->toContain('id="toggle-recalculate"')
        ->and($html)->toContain('id="recalculate-collapsible"')
        ->and($html)->toContain('id="replan-value"')
        ->and($html)->toContain('x-data="replanForm(')
        ->and($html)->not->toContain('recalculate-schedule-form');
});

// The page's status handler enables every form button of the section on load, so the submit
// button opts out and its own component keeps it disabled until a plan can be confirmed
it('renders the submit button disabled, and out of the status handler\'s reach', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    $html = actingAs($owner)->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]))->assertOk()->getContent();
    $section = Str::between($html, 'id="recalculate-section"', 'id="reminder-day-section"');

    expect($section)->toMatch('/<button type="submit"[^>]*\sdata-own-disabled\s+disabled\s+:disabled="! canConfirm"/s')
        ->and(file_get_contents(resource_path('js/scheduled-savings.js')))->toContain("'form button:not([data-own-disabled])'");
});

it('lets the field take decimals only where the currency has them', function (string $currency, string $decimals, string $inputmode) {
    [$owner, $piggyBank] = replanEndpointLaptop(['currency' => $currency]);

    $html = actingAs($owner)->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]))->assertOk()->getContent();

    expect($html)->toMatch('/data-decimals="'.$decimals.'"\s+inputmode="'.$inputmode.'"[^>]*id="replan-value"/s');
})->with([
    'euros' => ['EUR', '1', 'decimal'],
    'yen' => ['JPY', '0', 'numeric'],
]);

it('shows the Premium pill and the lock panel to a saver without Premium', function () {
    config()->set('features.premium_enforced', true);
    [$owner, $piggyBank] = replanEndpointLaptop();

    $html = actingAs($owner)->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]))
        ->assertOk()
        ->assertSee('Changing your goal is a Premium feature')
        ->assertSee('Raise or lower the goal of a plan you have already started.')
        ->assertSee('See your new savings and your new last date before anything changes.')
        ->assertSee('Keep everything you have saved so far.')
        ->assertSee('Changing your amount per saving stays free.')
        ->getContent();

    $section = Str::between($html, 'id="recalculate-section"', 'id="reminder-day-section"');

    expect($section)->toMatch('/rounded-full bg-indigo-600[^>]*>\s*Premium\s*</')
        ->and($section)->toMatch('/<a data-purchase href="[^"]*\/en\/pricing"[^>]*>\s*See Premium\s*<\/a>/')
        ->and($section)->toContain('canChangeGoal\u0022:false')
        ->and($section)->not->toContain('In your Premium');
});

it('shows neither the pill nor the lock panel to a saver with Premium', function () {
    config()->set('features.premium_enforced', true);
    [$owner, $piggyBank] = replanEndpointLaptop(owner: User::factory()->withPremium()->create(['timezone' => 'UTC']));

    $html = actingAs($owner)->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]))
        ->assertOk()
        ->assertDontSee('Changing your goal is a Premium feature')
        ->assertDontSee('Changing your amount per saving stays free.')
        ->getContent();

    $section = Str::between($html, 'id="recalculate-section"', 'id="reminder-day-section"');

    expect($section)->not->toMatch('/rounded-full bg-indigo-600/')
        ->and($section)->not->toContain('data-purchase')
        ->and($section)->toContain('canChangeGoal\u0022:true')
        ->and($section)->toContain('In your Premium');
});

it('opens the goal mode to everyone with an Early access pill while Premium is not enforced', function () {
    config()->set('features.premium_enforced', false);
    [$owner, $piggyBank] = replanEndpointLaptop();

    $html = actingAs($owner)->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]))
        ->assertOk()
        ->assertDontSee('Changing your goal is a Premium feature')
        ->getContent();

    $section = Str::between($html, 'id="recalculate-section"', 'id="reminder-day-section"');

    expect($section)->toMatch('/rounded-full bg-indigo-600[^>]*>\s*Early access\s*</')
        ->and($section)->not->toContain('data-purchase')
        ->and($section)->toContain('canChangeGoal\u0022:true');
});

it('renders the form locked and closed on a piggy bank that is not active', function (string $status) {
    [$owner, $piggyBank] = replanEndpointLaptop(['status' => $status]);

    $html = actingAs($owner)->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]))->assertOk()->getContent();

    expect($html)->toMatch('/id="recalculate-section" class="[^"]*opacity-50/')
        ->and($html)->toMatch('/id="toggle-recalculate"[^>]*\sdisabled/s')
        ->and($html)->toMatch('/id="recalculate-collapsible" class="hidden/')
        ->and($html)->toMatch('/id="replan-value"[^>]*\sdisabled/s')
        ->and($html)->toContain('locked\u0022:true');
})->with(['paused', 'done', 'cancelled']);

it('carries the short preview box: the sentence, its info icon, the finish line and the notices', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    $html = actingAs($owner)->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]))->assertOk()->getContent();
    $section = Str::between($html, 'id="recalculate-section"', 'id="reminder-day-section"');

    expect($section)->toContain('x-text="preview.sentence"')
        ->and($section)->toMatch('/<template x-if="preview\.info">\s*<span x-data="\{ showTooltip: false \}"/s')
        ->and($section)->toContain('aria-label="Why the last saving is different"')
        ->and($section)->toContain('<span x-text="preview.info"></span>')
        ->and($section)->toContain('x-text="preview.finish.text"')
        ->and($section)->toContain('x-text="preview.finish.change"')
        ->and($section)->toContain('x-for="notice in preview.notices"')
        ->and($section)->toContain('x-text="preview.complete.title"')
        ->and($section)->toContain('x-text="preview.complete.text"')
        ->and($section)->not->toContain('preview.summary')
        ->and($section)->not->toContain('preview.next')
        ->and($section)->not->toContain('preview.last')
        ->and($section)->not->toContain('preview.keeps')
        ->and($section)->not->toContain('preview.complete.lines');
});

it('carries the link that opens the list of the new savings, and the box the list scrolls in', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    $html = actingAs($owner)->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]))->assertOk()->getContent();
    $section = Str::between($html, 'id="recalculate-section"', 'id="reminder-day-section"');

    expect($section)->toMatch('/<button type="button"\s+class="[^"]*min-h-11[^"]*text-orange-700[^"]*underline[^"]*"\s+:aria-expanded="listOpen\.toString\(\)"\s+aria-controls="replan-list"\s+@click="toggleList\(\)"/s')
        ->and($section)->toContain('x-text="listOpen ? preview.list.hide : preview.list.show"')
        ->and($section)->toContain(":class=\"{ 'rotate-180': listOpen }\"")
        ->and($section)->toMatch('/id="replan-list"[^>]*aria-live="off"[^>]*x-show="listOpen && preview\.rows"/')
        ->and($section)->toMatch('/class="max-h-\[308px\] overflow-y-auto"/')
        ->and($section)->toContain('x-text="preview.rows_more"')
        ->and($section)->toContain('x-text="preview.rows_hint"');

    // The rows are asked for with the flag, and only from the link
    $script = file_get_contents(resource_path('js/replan-form.js'));

    expect(substr_count($script, 'list: true'))->toBe(1)
        ->and($script)->toContain('async toggleList()');
});

it('carries a confirmation whose confirm button is the section\'s orange, not the dialogs\' red', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    $html = actingAs($owner)->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]))->assertOk()->getContent();
    $section = Str::between($html, 'id="recalculate-section"', 'id="reminder-day-section"');

    expect($section)->toContain('<template x-if="confirming">')
        ->and($section)->toContain('x-text="preview.confirm.title"')
        ->and($section)->toContain('x-text="preview.confirm.sentence"')
        ->and($section)->toContain('x-text="preview.confirm.finish.text"')
        ->and($section)->toContain('x-text="preview.confirm.finish.change"')
        ->and($section)->toContain('x-text="preview.confirm.text"')
        ->and(substr_count(Str::after($section, '<template x-if="confirming">'), 'text-balance'))->toBe(4)
        ->and($section)->not->toContain('preview.confirm.rows')
        ->and($section)->not->toContain('preview.confirm.closing')
        ->and($section)->toMatch('/<button type="button"\s+class="[^"]*w-\[240px\][^"]*bg-orange-700[^"]*"\s+:disabled="writing"\s+@click="write\(\)"/s')
        ->and($section)->toMatch('/class="[^"]*w-\[240px\][^"]*"[^>]*>\s*No, cancel\s*</s')
        ->and($section)->not->toContain('bg-red-600')
        ->and($section)->toContain('writeUrl');
});

it('keeps the tooltip out of a paragraph, the dialog\'s orange part whole and half a row in sight (#1139)', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    $html = actingAs($owner)->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]))->assertOk()->getContent();
    $section = Str::between($html, 'id="recalculate-section"', 'id="reminder-day-section"');
    $dialog = Str::after($section, '<template x-if="confirming">');

    // The bold line holds the info tooltip, whose bubble is a div, so it cannot be a p
    expect($section)->toMatch('/<div class="text-\[17px\] font-semibold leading-\[1\.4\] text-gray-900">\s*<span x-text="preview\.sentence"><\/span>/')
        ->and($section)->not->toMatch('/<p[^>]*>\s*<span x-text="preview\.sentence">/')
        // The orange part moves to the next line whole, in the preview box and in the dialog,
        // and in the dialog the part before it does too
        ->and($section)->toContain('<span class="inline-block font-semibold text-orange-800" x-text="preview.finish.change"></span>')
        ->and($dialog)->toContain('<span class="inline-block" x-text="preview.confirm.finish.text"></span>')
        ->and($dialog)->toContain('<span class="inline-block font-semibold text-orange-800" x-text="preview.confirm.finish.change"></span>')
        // Seven and a half rows of 41px
        ->and($section)->toContain('class="max-h-[308px] overflow-y-auto"')
        ->and($section)->not->toContain('max-h-[300px]');
});

it('keeps the plan on screen after a write the server failed, so it can be confirmed again (#1139)', function () {
    $script = file_get_contents(resource_path('js/replan-form.js'));
    $write = Str::between($script, 'async write() {', 'async post(url, body) {');

    expect($script)->toContain('&& (this.error === null || this.retry)')
        ->and($write)->toContain('if (response && response.status >= 500) {')
        ->and($write)->toContain('this.retry = true;')
        // The plan is cleared only after that branch has returned
        ->and(strpos($write, 'response.status >= 500'))->toBeLessThan(strpos($write, 'this.preview = null;'));
});

it('shows a fresh preview that came without rows in place of an error', function () {
    $script = file_get_contents(resource_path('js/replan-form.js'));
    $toggleList = Str::between($script, 'async toggleList() {', 'confirm() {');

    expect($toggleList)->toContain('if (response && response.ok && data.outcome) {')
        ->and(strpos($toggleList, 'data.outcome'))->toBeLessThan(strpos($toggleList, 'this.refusal(response, data)'));
});

/*
|--------------------------------------------------------------------------
| The message after a write
|--------------------------------------------------------------------------
*/

it('shows the message of a stored plan once, at the top of the page', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();
    $page = localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]);

    replanWritePost($owner, $piggyBank, ['mode' => 'amount', 'value' => '400'])->assertOk();

    $html = actingAs($owner)->get($page)
        ->assertOk()
        ->assertSeeInOrder([
            'Your plan is updated: €400.00 per saving.',
            '5 savings left',
            'Last one €150.00 on 7 Apr 2027',
            'Your next saving is €400.00 on 7 December 2026. Your goal stays €3,000.00.',
            'See your saving schedule',
            'Piggy Bank Details',
        ])
        ->getContent();

    expect($html)->toMatch('/role="status"\s+class="[^"]*border-green-300 bg-green-100/')
        ->and($html)->toMatch('/<a href="#schedule-container"[^>]*>See your saving schedule<\/a>/')
        ->and($html)->toContain('aria-label="Close"')
        ->and($html)->toContain('id="schedule-container"');

    actingAs($owner)->get($page)->assertOk()->assertDontSee('Your plan is updated');
});

it('shows a goal change\'s own message', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    replanWritePost($owner, $piggyBank, ['mode' => 'goal', 'value' => '2800'])->assertOk();

    actingAs($owner)->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]))
        ->assertOk()
        ->assertSeeInOrder([
            'Your plan is updated: your goal is now €2,800.00.',
            '6 savings left',
            'Last one €300.00 on 7 May 2027',
            'Your next saving is €250.00 on 7 December 2026.',
            'See your saving schedule',
        ])
        ->assertDontSee('Your goal stays');
});

it('shows the completion message alone, on the done piggy bank\'s page', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    replanWritePost($owner, $piggyBank, ['mode' => 'goal', 'value' => '1200'])->assertOk();

    actingAs($owner)->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]))
        ->assertOk()
        ->assertSee('Your goal is reached, and your piggy bank is done.')
        ->assertDontSee('See your saving schedule')
        ->assertDontSee('savings left');
});

it('shows the message in the page\'s language', function (string $locale, array $lines) {
    app()->setLocale($locale);
    [$owner, $piggyBank] = replanEndpointLaptop();

    replanWritePost($owner, $piggyBank, ['mode' => 'amount', 'value' => '400'], $locale)->assertOk();

    actingAs($owner)->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id], $locale))
        ->assertOk()
        ->assertSeeInOrder($lines);
})->with([
    'French' => ['fr', ['Votre plan est mis à jour', '5 versements restants', 'Le dernier,', 'Votre prochain versement est de', 'Voir votre programme d’épargne']],
    'Turkish' => ['tr', ['Planın güncellendi: birikim başına', '5 birikim kaldı', 'Sonuncusu 7 Nis 2027 tarihinde', 'Sıradaki birikimin 7 Aralık 2026 tarihinde', 'Birikim programını gör']],
]);

it('shows no message on a page that follows no write', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    actingAs($owner)->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]))
        ->assertOk()
        ->assertDontSee('Your plan is updated')
        ->assertDontSee('See your saving schedule');
});

/*
|--------------------------------------------------------------------------
| The old recalculation path is gone
|--------------------------------------------------------------------------
*/

it('no longer answers the old recalculation route', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();
    $before = replanEndpointSnapshot($piggyBank);

    // 405, not 404: the address still matches a route of another method, and none takes a POST
    actingAs($owner)
        ->post("/en/piggy-banks/{$piggyBank->id}/recalculate-schedule", ['new_periodic_amount' => 400])
        ->assertMethodNotAllowed();

    expect(Route::has('localized.piggy-banks.recalculate-schedule.en'))->toBeFalse()
        ->and(replanEndpointSnapshot($piggyBank))->toBe($before);
});

it('leaves plan() and apply() as the only ways the service changes or decides a schedule', function () {
    $methods = collect((new ReflectionClass(ScheduleRecalculationService::class))->getMethods(ReflectionMethod::IS_PUBLIC))
        ->reject(fn (ReflectionMethod $method) => $method->isConstructor())
        ->map->getName()
        ->sort()->values()->all();

    expect($methods)->toBe(['apply', 'plan']);
});

it('answers a value that is not an amount above zero with one sentence of its own', function (string $currency, string $mode, string $value, string $locale, string $sentence) {
    [$owner, $piggyBank] = replanEndpointLaptop(['currency' => $currency]);

    replanPreviewPost($owner, $piggyBank, ['mode' => $mode, 'value' => $value], $locale)
        ->assertStatus(422)
        ->assertJsonPath('errors.value', [$sentence]);

    replanWritePost($owner, $piggyBank, ['mode' => $mode, 'value' => $value, 'fingerprint' => str_repeat('a', 64)], $locale)
        ->assertStatus(422)
        ->assertJsonPath('errors.value.0', $sentence);
})->with([
    'zero as an amount in euros' => ['EUR', 'amount', '0', 'en', 'Type an amount above 0.'],
    'zero as a goal in euros' => ['EUR', 'goal', '0', 'en', 'Type an amount above 0.'],
    'zero as an amount in yen' => ['JPY', 'amount', '0', 'en', 'Type an amount above 0.'],
    'zero as a goal in yen' => ['JPY', 'goal', '0', 'en', 'Type an amount above 0.'],
    'three decimals' => ['EUR', 'amount', '400.555', 'en', 'Type an amount above 0.'],
    'letters' => ['EUR', 'amount', '12abc', 'en', 'Type an amount above 0.'],
    'French' => ['EUR', 'amount', '0', 'fr', 'Saisissez un montant supérieur à 0.'],
    'Turkish' => ['EUR', 'amount', '0', 'tr', "0'dan büyük bir tutar yaz."],
]);

it('answers a write with no value with the same sentence', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    replanWritePost($owner, $piggyBank, ['mode' => 'amount', 'fingerprint' => str_repeat('a', 64)])
        ->assertStatus(422)
        ->assertJsonPath('errors.value', ['Type an amount above 0.']);
});

/*
|--------------------------------------------------------------------------
| Who may ask, the list flag on the write, and a write that fails (#1139)
|--------------------------------------------------------------------------
*/

it('answers 403 for another user\'s piggy bank before it looks at the value', function (array $body) {
    [, $piggyBank] = replanEndpointLaptop();
    $stranger = User::factory()->create();

    replanPreviewPost($stranger, $piggyBank, $body)->assertForbidden()->assertJsonMissingValidationErrors('value');
    replanWritePost($stranger, $piggyBank, $body + ['fingerprint' => str_repeat('a', 64)])->assertForbidden()->assertJsonMissingValidationErrors('value');
})->with([
    'an invalid value' => [['mode' => 'amount', 'value' => '0']],
    'a valid value' => [['mode' => 'amount', 'value' => '400']],
    'no mode at all' => [['value' => 'abc']],
]);

it('still answers 404 for a piggy bank that does not exist', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();
    $piggyBank->delete();

    replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => '400'])->assertNotFound();
});

it('has no rule for the list flag on the write, which never reads it', function () {
    [$owner, $piggyBank] = replanEndpointLaptop();

    // The same flag on the preview is refused, as before
    replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => '400', 'list' => 'all'])
        ->assertStatus(422)->assertJsonValidationErrors('list');

    $fingerprint = replanPreviewPost($owner, $piggyBank, ['mode' => 'amount', 'value' => '400'])->assertOk()->json('fingerprint');

    replanWritePost($owner, $piggyBank, ['mode' => 'amount', 'value' => '400', 'fingerprint' => $fingerprint, 'list' => 'all'])
        ->assertOk()->assertJsonStructure(['redirect']);
});

it('logs a write that fails unexpectedly and answers with its own sentence', function (string $locale, string $sentence) {
    [$owner, $piggyBank] = replanEndpointLaptop();
    $before = replanEndpointSnapshot($piggyBank);

    Log::spy();
    $this->mock(ScheduleRecalculationService::class)->shouldReceive('apply')->once()->andThrow(new RuntimeException('The database went away'));

    replanWritePost($owner, $piggyBank, ['mode' => 'amount', 'value' => '400', 'fingerprint' => str_repeat('a', 64)], $locale)
        ->assertStatus(500)
        ->assertExactJson(['error' => $sentence]);

    Log::shouldHaveReceived('error')->once()->with('Re-plan failed', [
        'piggy_bank_id' => $piggyBank->id,
        'mode' => 'amount',
        'error' => 'The database went away',
    ]);

    expect(replanEndpointSnapshot($piggyBank))->toBe($before)
        ->and(session()->has('replan_result'))->toBeFalse();
})->with([
    'English' => ['en', 'Your plan was not changed. Please try again.'],
    'French' => ['fr', 'Votre plan n’a pas été modifié. Veuillez réessayer.'],
    'Turkish' => ['tr', 'Planın değişmedi. Lütfen tekrar dene.'],
]);
