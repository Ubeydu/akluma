<?php

use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Services\ScheduledSavingSkipService;
use Carbon\Carbon;

/**
 * The Skip dialog for one saving, for every due saving and for a picked set (#1048).
 * The cases are the frames in dev-notes/mockups/skip-several/.
 */
beforeEach(function () {
    app()->setLocale('en');
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * An active scheduled EUR piggy bank of daily savings of one amount, with a goal equal to their sum.
 *
 * Created on 1 July 2026 unless stated, so no saving is dated the creation day (#1033).
 * Helper names are prefixed because Pest loads every test file into one global scope.
 *
 * @param  array<string, mixed>  $attributes
 * @return array{0: PiggyBank, 1: array<int, ScheduledSaving>}
 */
function skipDialogPiggyBank(string $firstDate, int $count, string $amount = '50.00', array $attributes = []): array
{
    $user = User::factory()->create(['timezone' => 'UTC']);

    $piggyBank = PiggyBank::factory()->for($user)->create(array_merge([
        'type' => 'scheduled',
        'status' => 'active',
        'selected_frequency' => 'days',
        'currency' => 'EUR',
        'starting_amount' => null,
        'final_total' => $count * (float) $amount,
        'uptodate_final_total' => null,
        'created_at' => '2026-07-01 12:00:00',
    ], $attributes));

    $savings = [];
    for ($number = 1; $number <= $count; $number++) {
        $savings[$number] = ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $number,
            'saving_date' => Carbon::parse($firstDate)->addDays($number - 1)->toDateString(),
            'status' => 'pending',
            'amount' => $amount,
            'archived' => false,
        ]);
    }

    return [$piggyBank, $savings];
}

/**
 * The dialog as the page and the preview endpoint build it: both sets read once, then dialogFor().
 *
 * @param  array<int, ScheduledSaving>  $picked
 */
function skipDialogFor(PiggyBank $piggyBank, array $picked, ScheduledSaving $anchor, string $today, bool $withList = false, int $balanceMinor = 0): array
{
    $service = app(ScheduledSavingSkipService::class);
    $piggyBank = $piggyBank->fresh();
    $finalSaving = $piggyBank->finalSaving();

    return $service->dialogFor(
        $piggyBank,
        collect($picked)->map->fresh(),
        $anchor->fresh(),
        $service->notYetDue($piggyBank, $today),
        $service->skippableDue($piggyBank, $today),
        $today,
        $service->toMinor((string) $piggyBank->current_goal),
        $balanceMinor,
        $finalSaving && $finalSaving->saving_date->toDateString() > $today
            ? $finalSaving->saving_date->translatedFormat('j F Y')
            : null,
        $withList,
    );
}

it('opens on the tapped saving with a switch when four are due and eight are to come', function () {
    [$piggyBank, $savings] = skipDialogPiggyBank('2026-11-08', 12);

    $dialog = skipDialogFor($piggyBank, [$savings[1]], $savings[1], '2026-11-11');

    expect($dialog)->toBe([
        'ids' => [$savings[1]->id],
        'anchor_id' => $savings[1]->id,
        'title' => 'Skip saving 1?',
        'amount' => '€50.00',
        'confirm' => 'Yes, skip',
        'scope' => [
            'mode' => 'one',
            'all_label' => 'All 4 due',
            'chosen' => '1 of 4 chosen',
            'link' => 'Choose which',
            'hide' => 'Hide the list',
        ],
        'options' => [
            [
                'value' => 'spread',
                'label' => __('skip_choice_spread'),
                'detail' => [
                    'sentence' => '8 savings go up by €6.00 or €7.00.',
                    'show' => 'See the new amounts',
                    'hide' => 'Hide the new amounts',
                    'from' => 'From 12 November 2026',
                    'groups' => [
                        ['label' => '2 savings', 'now' => '€50.00', 'new' => '€57.00'],
                        ['label' => '6 savings', 'now' => '€50.00', 'new' => '€56.00'],
                    ],
                    'more' => null,
                ],
                'goal' => 'Goal €600.00',
                'ends' => 'Ends 19 November 2026',
            ],
            [
                'value' => 'lower_goal',
                'label' => 'Lower my goal',
                'goal' => 'New goal €550.00',
                'ends' => 'Ends 19 November 2026',
                'completes' => null,
            ],
        ],
        'list' => null,
    ]);
});

it('describes skipping every due saving', function () {
    [$piggyBank, $savings] = skipDialogPiggyBank('2026-11-08', 12);

    $dialog = skipDialogFor($piggyBank, [$savings[3], $savings[1], $savings[4], $savings[2]], $savings[1], '2026-11-11');

    expect($dialog['ids'])->toBe([$savings[1]->id, $savings[2]->id, $savings[3]->id, $savings[4]->id])
        ->and($dialog['title'])->toBe('Skip 4 savings?')
        ->and($dialog['amount'])->toBe('€200.00')
        ->and($dialog['confirm'])->toBe('Yes, skip 4 savings')
        ->and($dialog['scope']['mode'])->toBe('all')
        ->and($dialog['scope']['chosen'])->toBe('4 of 4 chosen')
        ->and($dialog['options'][0]['detail']['sentence'])->toBe('8 savings go up by €25.00.')
        ->and($dialog['options'][0]['detail']['groups'])->toBe([['label' => '8 savings', 'now' => '€50.00', 'new' => '€75.00']])
        ->and($dialog['options'][0]['goal'])->toBe('Goal €600.00')
        ->and($dialog['options'][1]['goal'])->toBe('New goal €400.00');
});

it('describes a picked set and lists every due saving, the tapped one fixed', function () {
    [$piggyBank, $savings] = skipDialogPiggyBank('2026-11-08', 12);

    $dialog = skipDialogFor($piggyBank, [$savings[1], $savings[2], $savings[3]], $savings[1], '2026-11-11', withList: true);

    expect($dialog['title'])->toBe('Skip 3 savings?')
        ->and($dialog['amount'])->toBe('€150.00')
        ->and($dialog['confirm'])->toBe('Yes, skip 3 savings')
        ->and($dialog['scope']['mode'])->toBe('custom')
        ->and($dialog['scope']['chosen'])->toBe('3 of 4 chosen')
        ->and($dialog['options'][0]['detail']['sentence'])->toBe('8 savings go up by €18.00 or €19.00.')
        ->and($dialog['list'])->toBe([
            ['id' => $savings[1]->id, 'label' => '1 · 8 November 2026', 'amount' => '€50.00', 'picked' => true, 'fixed' => true, 'addable' => true],
            ['id' => $savings[2]->id, 'label' => '2 · 9 November 2026', 'amount' => '€50.00', 'picked' => true, 'fixed' => false, 'addable' => true],
            ['id' => $savings[3]->id, 'label' => '3 · 10 November 2026', 'amount' => '€50.00', 'picked' => true, 'fixed' => false, 'addable' => true],
            ['id' => $savings[4]->id, 'label' => '4 · 11 November 2026', 'amount' => '€50.00', 'picked' => false, 'fixed' => false, 'addable' => true],
        ]);
});

it('keeps the tapped saving fixed when it is not the earliest', function () {
    [$piggyBank, $savings] = skipDialogPiggyBank('2026-11-08', 12);

    $dialog = skipDialogFor($piggyBank, [$savings[3]], $savings[3], '2026-11-11', withList: true);

    expect($dialog['title'])->toBe('Skip saving 3?')
        ->and($dialog['anchor_id'])->toBe($savings[3]->id)
        ->and(array_column($dialog['list'], 'fixed'))->toBe([false, false, true, false])
        ->and(array_column($dialog['list'], 'picked'))->toBe([false, false, true, false]);
});

it('shows no switch when one saving is due', function () {
    [$piggyBank, $savings] = skipDialogPiggyBank('2026-11-11', 12);

    $dialog = skipDialogFor($piggyBank, [$savings[1]], $savings[1], '2026-11-11');

    expect($dialog['scope'])->toBeNull()
        ->and($dialog['options'][0]['detail']['sentence'])->toBe('11 savings go up by €4.00 or €5.00.');
});

it('shows the pile-up when five are due and one is to come', function () {
    [$piggyBank, $savings] = skipDialogPiggyBank('2026-11-07', 6);

    $dialog = skipDialogFor($piggyBank, [$savings[1]], $savings[1], '2026-11-11');

    expect($dialog['scope']['all_label'])->toBe('All 5 due')
        ->and($dialog['options'][0]['detail'])->toBe([
            'sentence' => '1 saving goes up by €50.00.',
            'show' => 'See the new amount',
            'hide' => 'Hide the new amount',
            'from' => 'From 12 November 2026',
            'groups' => [['label' => '1 saving', 'now' => '€50.00', 'new' => '€100.00']],
            'more' => null,
        ])
        ->and($dialog['options'][0]['ends'])->toBe('Ends 12 November 2026')
        ->and($dialog['options'][1]['goal'])->toBe('New goal €250.00');
});

it('offers only Lower my goal, with no end date, when nothing is to come', function () {
    [$piggyBank, $savings] = skipDialogPiggyBank('2026-11-05', 4);
    $savings[1]->update(['status' => 'saved']);

    $dialog = skipDialogFor($piggyBank, [$savings[2]], $savings[2], '2026-11-11', balanceMinor: 5000);

    expect($dialog['title'])->toBe('Skip saving 2?')
        ->and($dialog['scope']['all_label'])->toBe('All 3 due')
        ->and($dialog['scope']['link'])->toBe('Choose which')
        ->and($dialog['options'])->toBe([
            ['value' => 'lower_goal', 'label' => 'Lower my goal', 'goal' => 'New goal €150.00', 'ends' => null, 'completes' => null],
        ]);
});

it('says a set completes the goal when the lower goal is at or below the balance', function () {
    [$piggyBank, $savings] = skipDialogPiggyBank('2026-11-05', 4);
    $savings[1]->update(['status' => 'saved']);

    $dialog = skipDialogFor($piggyBank, [$savings[2], $savings[3], $savings[4]], $savings[2], '2026-11-11', balanceMinor: 5000);

    expect($dialog['title'])->toBe('Skip 3 savings?')
        ->and($dialog['scope']['mode'])->toBe('all')
        ->and($dialog['options'])->toBe([
            ['value' => 'lower_goal', 'label' => 'Lower my goal', 'goal' => 'New goal €50.00', 'ends' => null, 'completes' => 'Completes your goal'],
        ]);
});

it('offers no "All" when skipping every due saving would leave a goal of 0', function () {
    [$piggyBank, $savings] = skipDialogPiggyBank('2026-11-05', 3);

    $dialog = skipDialogFor($piggyBank, [$savings[1]], $savings[1], '2026-11-11', withList: true);

    expect($dialog['scope'])->toBe([
        'mode' => 'one',
        'all_label' => null,
        'chosen' => '1 of 3 chosen',
        'link' => 'Choose more to skip',
        'hide' => 'Hide the list',
    ])
        ->and(array_column($dialog['list'], 'addable'))->toBe([true, true, true]);
});

it('marks the row that would bring the goal to 0 as not addable', function () {
    [$piggyBank, $savings] = skipDialogPiggyBank('2026-11-05', 3);

    $dialog = skipDialogFor($piggyBank, [$savings[1], $savings[2]], $savings[1], '2026-11-11', withList: true);

    expect($dialog['scope']['mode'])->toBe('custom')
        ->and($dialog['options'][0]['goal'])->toBe('New goal €50.00')
        ->and(array_column($dialog['list'], 'picked'))->toBe([true, true, false])
        ->and(array_column($dialog['list'], 'addable'))->toBe([true, true, false]);
});

it('shows no switch when the only other due saving would bring the goal to 0', function () {
    [$piggyBank, $savings] = skipDialogPiggyBank('2026-11-05', 2);

    expect(skipDialogFor($piggyBank, [$savings[1]], $savings[1], '2026-11-11')['scope'])->toBeNull();
});

it('leaves a saving dated the creation day out of the count and the list', function () {
    [$piggyBank, $savings] = skipDialogPiggyBank('2026-11-09', 5, '50.00', ['created_at' => '2026-11-11 08:00:00']);

    $dialog = skipDialogFor($piggyBank, [$savings[1]], $savings[1], '2026-11-11', withList: true);

    expect($dialog['scope']['all_label'])->toBe('All 2 due')
        ->and(array_column($dialog['list'], 'id'))->toBe([$savings[1]->id, $savings[2]->id]);
});

it('gives list dates their year across a new year', function () {
    [$piggyBank, $savings] = skipDialogPiggyBank('2026-12-31', 4);

    $dialog = skipDialogFor($piggyBank, [$savings[1]], $savings[1], '2027-01-01', withList: true);

    expect(array_column($dialog['list'], 'label'))->toBe(['1 · 31 December 2026', '2 · 1 January 2027']);
});

it('writes the dialog in French and in Turkish', function (string $locale, array $expected) {
    app()->setLocale($locale);
    [$piggyBank, $savings] = skipDialogPiggyBank('2026-11-08', 12);

    $dialog = skipDialogFor($piggyBank, [$savings[1], $savings[2]], $savings[1], '2026-11-11', withList: true);

    expect([
        $dialog['title'],
        $dialog['confirm'],
        $dialog['scope']['all_label'],
        $dialog['scope']['chosen'],
        $dialog['scope']['link'],
        $dialog['scope']['hide'],
        $dialog['options'][0]['detail']['sentence'],
        $dialog['options'][0]['detail']['show'],
        $dialog['options'][0]['detail']['from'],
        $dialog['options'][0]['detail']['groups'][0]['label'],
        $dialog['options'][0]['ends'],
        $dialog['list'][0]['label'],
    ])->toBe($expected);
})->with([
    'fr' => ['fr', [
        'Sauter 2 versements ?',
        'Oui, sauter 2 versements',
        'Les 4 en retard',
        '2 sur 4 choisis',
        'Choisir lesquels',
        'Masquer la liste',
        "8 versements augmentent de 12,00\u{00A0}€ ou 13,00\u{00A0}€.",
        'Voir les nouveaux montants',
        'À partir du 12 novembre 2026',
        '4 versements',
        'Fin le 19 novembre 2026',
        'n° 1 · 8 novembre 2026',
    ]],
    'tr' => ['tr', [
        '2 birikim atlansın mı?',
        'Evet, 2 birikimi atla',
        'Vadesi gelen 4 birikimin hepsi',
        '4 birikimden 2 tanesi seçildi',
        'Birden fazla seç',
        'Listeyi gizle',
        '8 birikim €12,00 veya €13,00 artar.',
        'Yeni tutarları gör',
        '12 Kasım 2026 tarihinden itibaren',
        '4 birikim',
        'Bitiş: 19 Kasım 2026',
        '1 · 8 Kasım 2026',
    ]],
]);

it('loads the picked savings in due-date order', function () {
    [$piggyBank, $savings] = skipDialogPiggyBank('2026-11-08', 12);

    $picked = app(ScheduledSavingSkipService::class)
        ->pickedForSkip($piggyBank, [$savings[3]->id, (string) $savings[1]->id, $savings[3]->id], $savings[1]->id, '2026-11-11', 8);

    expect($picked->pluck('id')->all())->toBe([$savings[1]->id, $savings[3]->id]);
});

it('refuses a picked set that cannot be skipped together', function (Closure $ids, Closure $anchor) {
    [$piggyBank, $savings] = skipDialogPiggyBank('2026-11-08', 12);
    [, $foreign] = skipDialogPiggyBank('2026-11-08', 2);
    $savings[2]->update(['status' => 'saved']);

    expect(fn () => app(ScheduledSavingSkipService::class)
        ->pickedForSkip($piggyBank, $ids($savings, $foreign), $anchor($savings), '2026-11-11', 8))
        ->toThrow(InvalidArgumentException::class, "This saving can't be skipped now.");
})->with([
    'no ids' => [fn () => [], fn ($savings) => $savings[1]->id],
    'another piggy bank\'s saving' => [fn ($savings, $foreign) => [$savings[1]->id, $foreign[1]->id], fn ($savings) => $savings[1]->id],
    'an unknown id' => [fn ($savings) => [$savings[1]->id, 999999], fn ($savings) => $savings[1]->id],
    'the anchor not among them' => [fn ($savings) => [$savings[3]->id], fn ($savings) => $savings[1]->id],
    'a saved saving' => [fn ($savings) => [$savings[1]->id, $savings[2]->id], fn ($savings) => $savings[1]->id],
    'a saving not yet due' => [fn ($savings) => [$savings[1]->id, $savings[5]->id], fn ($savings) => $savings[1]->id],
]);
