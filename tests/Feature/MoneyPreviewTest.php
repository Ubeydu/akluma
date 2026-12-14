<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\ScheduledSaving;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

/**
 * What the page asks before money moves (#847): the "What is this money for?" dialog or a
 * short confirmation, built on the server so the page does no money arithmetic.
 *
 * The example from the issue: five monthly savings, Nr 1 saved with $150, Nr 2 skipped, so
 * Nr 3 to 5 grew to $267, $267 and $266, and today is 19 October 2026, so Nr 3 is overdue.
 * Helper names are prefixed because Pest loads every test file into one global scope.
 *
 * @return array{0: User, 1: PiggyBank, 2: array<int, ScheduledSaving>}
 */
function moneyPreviewPiggyBank(string $status = 'active'): array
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
function moneyPreviewPost(User $user, PiggyBank $piggyBank, array $body, string $locale = 'en'): TestResponse
{
    $url = localizedRoute('localized.piggy-banks.add-remove-money.preview', ['piggy_id' => $piggyBank->id], $locale);

    return actingAs($user)->postJson($url, $body);
}

beforeEach(function () {
    app()->setLocale('en');
    // An explicit UTC instant: the test environment's clock is Istanbul's
    Carbon::setTestNow(Carbon::parse('2026-10-19 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

it('lists the covered savings and offers both choices for the money left over (frames 6 and 7)', function () {
    [$owner, $piggyBank, $savings] = moneyPreviewPiggyBank();

    moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_add', 'amount' => '600'])
        ->assertOk()
        ->assertExactJson([
            'mode' => 'question',
            'button' => 'Add $600.00',
            'rows' => [
                ['date' => '20 September 2026', 'amount' => '$267.00', 'overdue' => true],
                ['date' => '20 October 2026', 'amount' => '$267.00', 'overdue' => false],
            ],
            'leftover' => [
                'heading' => '$66.00 left over',
                'toward_label' => 'Put it toward 20 November',
                'toward_text' => '$66.00 of $266.00',
            ],
            'all_covered' => null,
            'completes_goal' => false,
            'saving_ids' => [$savings[3]->id, $savings[4]->id],
            'next_saving_id' => $savings[5]->id,
            // As extra money, $600 would end the plan $550 over the goal (#1105)
            'plan' => [
                'keep' => ['label' => 'Keep my plan as it is', 'result' => 'You end $550.00 over your goal'],
                'change' => [
                    'value' => 'lower',
                    'label' => 'Lower my savings',
                    'result' => 'You end exactly at your goal',
                    'detail' => [
                        'sentence' => '3 savings go down by $183.00 or $184.00.',
                        'show' => 'See the new amounts',
                        'hide' => 'Hide the new amounts',
                        'from' => 'From 20 September 2026',
                        'groups' => [
                            ['label' => '1 saving', 'now' => '$267.00', 'new' => '$83.00'],
                            ['label' => '1 saving', 'now' => '$267.00', 'new' => '$84.00'],
                            ['label' => '1 saving', 'now' => '$266.00', 'new' => '$83.00'],
                        ],
                        'more' => null,
                        'count' => 3,
                    ],
                ],
            ],
        ]);
});

it('offers to put money less than the next saving toward it, with no list (frame 9)', function () {
    [$owner, $piggyBank, $savings] = moneyPreviewPiggyBank();

    moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_add', 'amount' => '100'])
        ->assertOk()
        ->assertJson([
            'mode' => 'question',
            'button' => 'Add $100.00',
            'rows' => [],
            'leftover' => [
                'heading' => null,
                'toward_label' => 'Put it toward 20 September',
                'toward_text' => '$100.00 of $267.00',
            ],
            'all_covered' => null,
            'saving_ids' => [],
            'next_saving_id' => $savings[3]->id,
        ]);
});

it('lists every pending saving and puts the rest in as extra with no choice (frame 10)', function () {
    [$owner, $piggyBank, $savings] = moneyPreviewPiggyBank();

    moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_add', 'amount' => '1000'])
        ->assertOk()
        ->assertJson([
            'mode' => 'question',
            'button' => 'Add $1,000.00',
            'leftover' => null,
            'all_covered' => '+ $200.00 as extra',
            'completes_goal' => true,
            'saving_ids' => [$savings[3]->id, $savings[4]->id, $savings[5]->id],
            'next_saving_id' => null,
        ])
        ->assertJsonCount(3, 'rows');
});

it('offers no choice when the money covers savings exactly', function () {
    [$owner, $piggyBank, $savings] = moneyPreviewPiggyBank();

    moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_add', 'amount' => '534'])
        ->assertOk()
        ->assertJson([
            'mode' => 'question',
            'leftover' => null,
            'all_covered' => null,
            'saving_ids' => [$savings[3]->id, $savings[4]->id],
            'next_saving_id' => $savings[5]->id,
        ]);
});

it('does not call a saving due today overdue', function () {
    [$owner, $piggyBank, $savings] = moneyPreviewPiggyBank();
    $savings[4]->update(['saving_date' => '2026-10-19']);

    moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_add', 'amount' => '534'])
        ->assertOk()
        ->assertJsonPath('rows.0.overdue', true)
        ->assertJsonPath('rows.1.overdue', false);
});

it('formats dates and amounts in the page language', function () {
    [$owner, $piggyBank] = moneyPreviewPiggyBank();

    moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_add', 'amount' => '600'], 'fr')
        ->assertOk()
        ->assertJsonPath('rows.0.date', '20 septembre 2026')
        ->assertJsonPath('leftover.toward_label', "L'affecter au 20 novembre");
});

it('asks the short confirmation instead of the question', function (string $case) {
    [$owner, $piggyBank, $savings] = moneyPreviewPiggyBank();

    $body = ['type' => 'manual_add', 'amount' => '600'];
    $expected = ['mode' => 'confirm', 'title' => 'Add $600.00 to your piggy bank?', 'button' => 'Add $600.00'];

    match ($case) {
        'no pending savings' => collect([3, 4, 5])->each(fn ($number) => $savings[$number]->update(['status' => 'saved'])),
        'unchanged Add money now fill' => [
            $body['from_forecast'] = true,
            $expected['title'] = 'Add $600.00 to close the gap?',
        ],
        'take out' => [
            $body['type'] = 'manual_withdraw',
            $expected = ['mode' => 'confirm', 'title' => 'Take out $600.00 from your piggy bank?', 'button' => 'Take out $600.00'],
        ],
    };

    moneyPreviewPost($owner, $piggyBank, $body)
        ->assertOk()
        ->assertExactJson($expected);
})->with(['no pending savings', 'unchanged Add money now fill', 'take out']);

it('asks the short confirmation on a classic piggy bank, adding and taking out', function (string $type, string $title, string $button) {
    $owner = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    $piggyBank = PiggyBank::factory()->create([
        'user_id' => $owner->id,
        'type' => 'classic',
        'status' => 'active',
        'currency' => 'USD',
    ]);

    moneyPreviewPost($owner, $piggyBank, ['type' => $type, 'amount' => '25.50'])
        ->assertOk()
        ->assertExactJson(['mode' => 'confirm', 'title' => $title, 'button' => $button]);
})->with([
    'add' => ['manual_add', 'Add $25.50 to your piggy bank?', 'Add $25.50'],
    'take out' => ['manual_withdraw', 'Take out $25.50 from your piggy bank?', 'Take out $25.50'],
]);

it('moves no money and changes no saving', function () {
    [$owner, $piggyBank, $savings] = moneyPreviewPiggyBank();
    $before = PiggyBankTransaction::count();

    moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_add', 'amount' => '1000'])->assertOk();

    expect(PiggyBankTransaction::count())->toBe($before)
        ->and($savings[3]->fresh()->status)->toBe('pending')
        ->and($piggyBank->fresh()->status)->toBe('active');
});

it('refuses a scheduled piggy bank that is not active', function (string $status) {
    [$owner, $piggyBank] = moneyPreviewPiggyBank($status);

    moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_add', 'amount' => '100'])
        ->assertUnprocessable()
        ->assertJson(['status' => 'error', 'message' => __('piggy_bank_not_active')]);
})->with(['paused', 'cancelled', 'done']);

it('refuses a done classic piggy bank', function () {
    $owner = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    $piggyBank = PiggyBank::factory()->create([
        'user_id' => $owner->id,
        'type' => 'classic',
        'status' => 'done',
        'currency' => 'USD',
    ]);

    moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_add', 'amount' => '10'])
        ->assertUnprocessable()
        ->assertJson(['message' => __('classic_money_locked_status')]);
});

it('refuses an amount the save would refuse', function (mixed $amount) {
    [$owner, $piggyBank] = moneyPreviewPiggyBank();

    moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_add', 'amount' => $amount])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('amount');
})->with(['zero' => '0', 'three decimals' => '10.123', 'missing' => '']);

it('refuses someone else\'s piggy bank', function () {
    [, $piggyBank] = moneyPreviewPiggyBank();

    moneyPreviewPost(User::factory()->create(), $piggyBank, ['type' => 'manual_add', 'amount' => '100'])
        ->assertForbidden();
});

it('puts the dialog and the preview address on the scheduled page', function (string $locale) {
    [$owner, $piggyBank] = moneyPreviewPiggyBank();
    $owner->update(['language' => $locale]);
    app()->setLocale($locale);

    actingAs($owner)
        ->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id], $locale))
        ->assertOk()
        ->assertSee('data-preview-url="'.localizedRoute('localized.piggy-banks.add-remove-money.preview', ['piggy_id' => $piggyBank->id], $locale).'"', false)
        ->assertSee('@money-question.window="open($event.detail)"', false)
        ->assertSee(__('add_money_question_title'))
        ->assertSee(__('add_money_option_savings'))
        ->assertSee(__('add_money_option_extra'));
})->with(['en', 'tr', 'fr']);

it('sends the "Add money now" fill to the preview as from_forecast and clears it with the hint', function () {
    $script = file_get_contents(resource_path('js/scheduled-savings.js'));

    expect($script)->toContain("amountInput.dataset.forecastFill = 'true';")
        ->and($script)->toContain('delete amountInput.dataset.forecastFill;')
        ->and($script)->toContain('from_forecast: fromForecast,');
});

it('writes the day in the choices without a leading zero, and keeps the schedule\'s date in the list', function () {
    [$owner, $piggyBank, $savings] = moneyPreviewPiggyBank();
    $savings[4]->update(['saving_date' => '2026-10-03']);
    $savings[5]->update(['saving_date' => '2026-11-03']);

    moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_add', 'amount' => '600'])
        ->assertOk()
        ->assertJsonPath('rows.1.date', '03 October 2026')
        ->assertJsonPath('leftover.toward_label', 'Put it toward 3 November');
});

it('shows the two choices without a list when no saving is paid in full', function () {
    [$owner, $piggyBank] = moneyPreviewPiggyBank();

    actingAs($owner)
        ->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id], 'en'))
        ->assertOk()
        ->assertSee('<template x-if="question.rows.length === 0">', false)
        ->assertSee("@change=\"purpose = 'savings'; leftover = 'toward_next'\"", false)
        ->assertSee('<template x-if="question.rows.length > 0">', false);
});

it('offers "Put it toward" first and selects it by default', function () {
    [$owner, $piggyBank] = moneyPreviewPiggyBank();

    actingAs($owner)
        ->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id], 'en'))
        ->assertOk()
        ->assertSeeInOrder(['x-text="question.leftover.toward_label"', __('add_money_keep_extra')], false)
        ->assertSee("this.leftover = 'toward_next';", false)
        ->assertDontSee("this.leftover = 'extra';", false);
});

it('puts the short confirmation on the scheduled page, and the form never moves money without a question', function () {
    [$owner, $piggyBank] = moneyPreviewPiggyBank();

    actingAs($owner)
        ->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id], 'en'))
        ->assertOk()
        ->assertSee('@money-confirm.window="openConfirm($event.detail)"', false)
        ->assertSee('<template x-if="showMoneyConfirm">', false)
        ->assertSee('@click="confirmMove()"', false);

    $script = file_get_contents(resource_path('js/scheduled-savings.js'));

    expect($script)->toContain("const eventName = preview.mode === 'question' ? 'money-question' : 'money-confirm';")
        ->and($script)->not->toContain('await performAddRemoveMoney(manualForm.action');
});

it('puts the short confirmation on the classic page, and its form never moves money without it', function () {
    $owner = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    $piggyBank = PiggyBank::factory()->create([
        'user_id' => $owner->id,
        'type' => 'classic',
        'status' => 'active',
        'currency' => 'USD',
    ]);

    actingAs($owner)
        ->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id], 'en'))
        ->assertOk()
        ->assertSee('data-preview-url="'.localizedRoute('localized.piggy-banks.add-remove-money.preview', ['piggy_id' => $piggyBank->id], 'en').'"', false)
        ->assertSee('@classic-money-confirm.window="confirmation = $event.detail; showMoneyConfirm = true"', false)
        ->assertSee('<template x-if="showMoneyConfirm">', false)
        ->assertSee('window.confirmClassicMoney(confirmation.type)', false);

    $script = file_get_contents(resource_path('js/classic-piggy-bank.js'));

    expect($script)->toContain('window.confirmClassicMoney = submitMoney;')
        ->and($script)->toContain('askBeforeMoney(type);')
        ->and(substr_count($script, 'submitMoney(type);'))->toBe(0);
});

it('titles the scheduled money card for adding and taking out, without "manually"', function (string $locale, string $title, string $manually) {
    [$owner, $piggyBank] = moneyPreviewPiggyBank();
    $owner->update(['language' => $locale]);
    app()->setLocale($locale);

    actingAs($owner)
        ->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id], $locale))
        ->assertOk()
        ->assertSee($title)
        ->assertSee(__('money_card_any_amount_note'))
        ->assertDontSee($manually);
})->with([
    'en' => ['en', 'Add or take out money', 'manually'],
    'tr' => ['tr', 'Para ekle veya çıkar', 'nasıl ekstra para'],
    'fr' => ['fr', 'Ajouter ou retirer de l’argent', 'manuellement'],
]);

/*
 * The plan choices under "Extra money" (#1105). The example plan is $50 behind: $850 is left
 * to save and the three pending savings bring in $800. So an add leaves a surplus of the
 * amount minus $50.
 */

it('carries the two plan choices when the add would end the plan above the goal', function () {
    [$owner, $piggyBank] = moneyPreviewPiggyBank();

    $plan = moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_add', 'amount' => '300'])
        ->assertOk()
        ->assertJsonPath('mode', 'question')
        ->json('plan');

    expect($plan['keep'])->toBe(['label' => 'Keep my plan as it is', 'result' => 'You end $250.00 over your goal'])
        ->and($plan['change']['value'])->toBe('lower')
        ->and($plan['change']['label'])->toBe('Lower my savings')
        ->and($plan['change']['result'])->toBe('You end exactly at your goal')
        ->and($plan['change']['detail']['sentence'])->toBe('3 savings go down by $83.00 or $84.00.')
        ->and($plan['change']['detail']['from'])->toBe('From 20 September 2026')
        ->and($plan['change']['detail']['groups'])->toBe([
            ['label' => '1 saving', 'now' => '$267.00', 'new' => '$183.00'],
            ['label' => '1 saving', 'now' => '$267.00', 'new' => '$184.00'],
            ['label' => '1 saving', 'now' => '$266.00', 'new' => '$183.00'],
        ]);
});

it('carries the plan choices for an amount smaller than the next saving too', function () {
    [$owner, $piggyBank] = moneyPreviewPiggyBank();

    moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_add', 'amount' => '150'])
        ->assertOk()
        ->assertJsonPath('rows', [])
        ->assertJsonPath('plan.keep.result', 'You end $100.00 over your goal')
        ->assertJsonPath('plan.change.detail.count', 3);
});

it('carries no plan choices when the add leaves no surplus of a whole unit', function (string $amount) {
    [$owner, $piggyBank] = moneyPreviewPiggyBank();

    moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_add', 'amount' => $amount])
        ->assertOk()
        ->assertJsonPath('mode', 'question')
        ->assertJsonMissingPath('plan');
})->with([
    'it only closes part of the gap' => ['40'],
    'it closes the gap exactly' => ['50'],
    'the surplus is 50 cents' => ['50.50'],
]);

it('carries the plan choices from a surplus of one whole unit', function () {
    [$owner, $piggyBank] = moneyPreviewPiggyBank();

    moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_add', 'amount' => '51'])
        ->assertOk()
        ->assertJsonPath('plan.keep.result', 'You end $1.00 over your goal')
        ->assertJsonPath('plan.change.detail.sentence', '1 saving goes down by $1.00.');
});

it('carries no plan choices when the add completes the goal', function (string $amount) {
    [$owner, $piggyBank] = moneyPreviewPiggyBank();

    moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_add', 'amount' => $amount])
        ->assertOk()
        ->assertJsonPath('mode', 'question')
        ->assertJsonPath('completes_goal', true)
        ->assertJsonMissingPath('plan');
})->with(['850', '900']);

it('carries no plan choices when lowering would leave a saving under one unit', function () {
    [$owner, $piggyBank] = moneyPreviewPiggyBank();

    // $849 leaves $1 to save over three savings
    moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_add', 'amount' => '849'])
        ->assertOk()
        ->assertJsonPath('mode', 'question')
        ->assertJsonPath('completes_goal', false)
        ->assertJsonMissingPath('plan');
});

it('carries no plan choices on the short confirmations', function (array $body, bool $classic) {
    [$owner, $piggyBank] = moneyPreviewPiggyBank();

    if ($classic) {
        $piggyBank = PiggyBank::factory()->classic()->create(['user_id' => $owner->id, 'status' => 'active', 'currency' => 'USD']);
    }

    moneyPreviewPost($owner, $piggyBank, $body)
        ->assertOk()
        ->assertJsonPath('mode', 'confirm')
        ->assertJsonMissingPath('plan');
})->with([
    'an "Add money now" fill' => [['type' => 'manual_add', 'amount' => '300', 'from_forecast' => true], false],
    'an add on a classic piggy bank' => [['type' => 'manual_add', 'amount' => '300'], true],
]);

it('writes the plan choices in the page language', function (string $locale, string $keep, string $lower) {
    [$owner, $piggyBank] = moneyPreviewPiggyBank();

    moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_add', 'amount' => '300'], $locale)
        ->assertOk()
        ->assertJsonPath('plan.keep.label', $keep)
        ->assertJsonPath('plan.change.label', $lower);
})->with([
    ['fr', 'Garder mon plan tel quel', 'Baisser mes versements'],
    ['tr', 'Planım olduğu gibi kalsın', 'Birikimlerimi düşür'],
]);

/*
 * The plan choices on the take-out confirmation (#1105). The example plan is $50 behind and
 * holds $150, and on 19 October two pending savings are due after today, $267 and $266.
 */

it('carries the two plan choices when the take out would leave the plan short', function () {
    [$owner, $piggyBank] = moneyPreviewPiggyBank();

    moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_withdraw', 'amount' => '100'])
        ->assertOk()
        ->assertExactJson([
            'mode' => 'confirm',
            'title' => 'Take out $100.00 from your piggy bank?',
            'button' => 'Take out $100.00',
            'plan' => [
                'keep' => ['label' => 'Keep my plan as it is', 'result' => 'You end $150.00 short of your goal'],
                'change' => [
                    'value' => 'raise',
                    'label' => 'Raise my next savings',
                    'result' => 'You still reach your goal',
                    'detail' => [
                        'sentence' => '2 savings go up by $75.00.',
                        'show' => 'See the new amounts',
                        'hide' => 'Hide the new amounts',
                        'from' => 'From 20 October 2026',
                        'groups' => [
                            ['label' => '1 saving', 'now' => '$267.00', 'new' => '$342.00'],
                            ['label' => '1 saving', 'now' => '$266.00', 'new' => '$341.00'],
                        ],
                        'more' => null,
                    ],
                ],
            ],
        ]);
});

it('carries no plan choices on a take out when no saving is due after today', function () {
    [$owner, $piggyBank] = moneyPreviewPiggyBank();
    Carbon::setTestNow(Carbon::parse('2026-11-20 12:00:00', 'UTC'));

    moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_withdraw', 'amount' => '100'])
        ->assertOk()
        ->assertExactJson(['mode' => 'confirm', 'title' => 'Take out $100.00 from your piggy bank?', 'button' => 'Take out $100.00']);
});

it('carries no plan choices on a take out that leaves no gap of a whole unit', function (string $extra, string $takeOut) {
    [$owner, $piggyBank] = moneyPreviewPiggyBank();
    $piggyBank->transactions()->create(['user_id' => $owner->id, 'type' => 'manual_add', 'amount' => $extra]);

    moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_withdraw', 'amount' => $takeOut])
        ->assertOk()
        ->assertJsonPath('mode', 'confirm')
        ->assertJsonMissingPath('plan');
})->with([
    'it takes out part of a surplus' => ['500', '100'],
    'it takes out the whole surplus' => ['500', '450'],
    'the gap would be 50 cents' => ['50', '0.50'],
]);

it('carries the plan choices on a take out from a gap of one whole unit', function () {
    [$owner, $piggyBank] = moneyPreviewPiggyBank();
    $piggyBank->transactions()->create(['user_id' => $owner->id, 'type' => 'manual_add', 'amount' => '50']);

    moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_withdraw', 'amount' => '1'])
        ->assertOk()
        ->assertJsonPath('plan.keep.result', 'You end $1.00 short of your goal')
        ->assertJsonPath('plan.change.detail.sentence', '1 saving goes up by $1.00.');
});

it('carries no plan choices on a take out from a classic piggy bank', function () {
    $owner = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    $piggyBank = PiggyBank::factory()->classic()->create(['user_id' => $owner->id, 'status' => 'active', 'currency' => 'USD']);
    $piggyBank->transactions()->create(['user_id' => $owner->id, 'type' => 'manual_add', 'amount' => '300']);

    moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_withdraw', 'amount' => '100'])
        ->assertOk()
        ->assertJsonPath('mode', 'confirm')
        ->assertJsonMissingPath('plan');
});

it('writes the take-out plan choices in the page language', function (string $locale, string $keep, string $raise, string $result) {
    [$owner, $piggyBank] = moneyPreviewPiggyBank();

    moneyPreviewPost($owner, $piggyBank, ['type' => 'manual_withdraw', 'amount' => '100'], $locale)
        ->assertOk()
        ->assertJsonPath('plan.keep.label', $keep)
        ->assertJsonPath('plan.change.label', $raise)
        ->assertJsonPath('plan.change.result', $result);
})->with([
    ['fr', 'Garder mon plan tel quel', 'Augmenter mes prochains versements', 'Vous atteignez quand même votre objectif'],
    ['tr', 'Planım olduğu gibi kalsın', 'Sonraki birikimlerimi artır', 'Yine de hedefine ulaşırsın'],
]);
