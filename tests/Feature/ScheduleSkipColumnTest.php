<?php

use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/**
 * The Skip column and its dialog in partials/schedule.blade.php (#572, #1034).
 *
 * Assertions anchor on the button's class and its data-saving-id attribute rather than a
 * whole tag, because a dev-mode tool injects data-source into rendered elements
 * (dev-notes/testing-reference.md).
 */
afterEach(function () {
    Carbon::setTestNow();
});

/**
 * An active monthly piggy bank with savings due 23 Oct, 23 Nov and 23 Dec 2026.
 *
 * @return array{0: User, 1: PiggyBank, 2: array<int, ScheduledSaving>}
 */
function skipColumnPiggyBank(string $status = 'active'): array
{
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);

    $piggyBank = PiggyBank::factory()->for($user)->create([
        'type' => 'scheduled',
        'status' => $status,
        'selected_frequency' => 'months',
        'currency' => 'EUR',
        'starting_amount' => null,
        'final_total' => 750,
        // Before every test's "today", so no saving is dated the creation day (#1033)
        'created_at' => '2026-07-01 12:00:00',
    ]);

    $savings = [];
    foreach (['2026-10-23', '2026-11-23', '2026-12-23'] as $offset => $date) {
        $savings[$offset + 1] = ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $offset + 1,
            'saving_date' => $date,
            'status' => 'pending',
            'amount' => '250.00',
            'archived' => false,
        ]);
    }

    return [$user, $piggyBank, $savings];
}

function skipColumnHtml(User $user, PiggyBank $piggyBank): string
{
    return actingAs($user)->get("/en/piggy-banks/{$piggyBank->id}")->assertOk()->getContent();
}

function skipColumnButtonPattern(ScheduledSaving $saving): string
{
    return '/scheduled-saving-skip-button[^>]*data-saving-id="'.$saving->id.'"/';
}

it('shows Skip on due savings only, overdue and due today', function () {
    [$user, $piggyBank, $savings] = skipColumnPiggyBank();
    Carbon::setTestNow('2026-11-23 12:00:00');

    $html = skipColumnHtml($user, $piggyBank);

    expect($html)->toMatch(skipColumnButtonPattern($savings[1]))
        ->and($html)->toMatch(skipColumnButtonPattern($savings[2]))
        ->and($html)->not->toMatch(skipColumnButtonPattern($savings[3]));
});

it('shows Skip on a due final saving, with Lower my goal as the only choice', function () {
    [$user, $piggyBank, $savings] = skipColumnPiggyBank();
    Carbon::setTestNow('2026-12-23 12:00:00');

    $html = skipColumnHtml($user, $piggyBank);

    expect($html)->toMatch(skipColumnButtonPattern($savings[3]))
        ->and(array_column(skipColumnDialog($html, $savings[3])['options'], 'value'))->toBe(['lower_goal']);
});

it('hides Skip on a piggy bank that is not active', function (string $status) {
    [$user, $piggyBank] = skipColumnPiggyBank($status);
    Carbon::setTestNow('2026-11-23 12:00:00');

    expect(skipColumnHtml($user, $piggyBank))->not->toContain('scheduled-saving-skip-button');
})->with(['paused', 'done', 'cancelled']);

it('hides Skip on a saving dated the creation day while that day lasts', function () {
    [$user, $piggyBank, $savings] = skipColumnPiggyBank();
    $piggyBank->forceFill(['created_at' => '2026-10-23 08:00:00'])->save();

    Carbon::setTestNow('2026-10-23 12:00:00');
    expect(skipColumnHtml($user, $piggyBank))->not->toMatch(skipColumnButtonPattern($savings[1]));

    Carbon::setTestNow('2026-10-24 12:00:00');
    expect(skipColumnHtml($user, $piggyBank))->toMatch(skipColumnButtonPattern($savings[1]));
});

it('hides Skip where lowering the goal would leave nothing to save towards', function () {
    [$user, $piggyBank, $savings] = skipColumnPiggyBank();
    $savings[1]->update(['status' => 'skipped']);
    $savings[2]->update(['status' => 'skipped']);
    $piggyBank->update(['uptodate_final_total' => '250.00']);
    Carbon::setTestNow('2026-12-23 12:00:00');

    expect(skipColumnHtml($user, $piggyBank))->not->toContain('scheduled-saving-skip-button');
});

it('shows a skipped saving as history with no checkbox and a struck-through amount', function () {
    [$user, $piggyBank, $savings] = skipColumnPiggyBank();
    $savings[1]->update(['status' => 'skipped']);
    Carbon::setTestNow('2026-11-23 12:00:00');

    $html = skipColumnHtml($user, $piggyBank);

    expect($html)->not->toMatch('/scheduled-saving-checkbox[^>]*data-saving-id="'.$savings[1]->id.'"/')
        ->and($html)->not->toMatch(skipColumnButtonPattern($savings[1]))
        ->and($html)->toMatch('/line-through[^>]*>\s*€250\.00\s*</u')
        ->and($html)->toMatch('/Skipped:<\/span>\s*<span[^>]*>1<\/span>/');
});

/**
 * @return array<string, mixed> The dialog the saving's Skip button carries, as ScheduledSavingSkipService::dialogFor() builds it
 */
function skipColumnDialog(string $html, ScheduledSaving $saving): array
{
    preg_match('/data-saving-id="'.$saving->id.'"[^>]*data-skip-dialog="([^"]*)"/', $html, $match);

    return json_decode(html_entity_decode($match[1], ENT_QUOTES), true);
}

it('gives the Skip button its own dialog with both choices, Spread first, and no switch when one saving is due', function () {
    [$user, $piggyBank, $savings] = skipColumnPiggyBank();
    Carbon::setTestNow('2026-10-23 12:00:00');

    expect(skipColumnDialog(skipColumnHtml($user, $piggyBank), $savings[1]))->toBe([
        'ids' => [$savings[1]->id],
        'anchor_id' => $savings[1]->id,
        'title' => 'Skip saving 1?',
        'amount' => '€250.00',
        'confirm' => 'Yes, skip',
        'scope' => null,
        'options' => [
            [
                'value' => 'spread',
                'label' => 'Spread it over my future savings',
                'detail' => [
                    'sentence' => '2 savings go up by €125.00.',
                    'show' => 'See the new amounts',
                    'hide' => 'Hide the new amounts',
                    'from' => 'From 23 November 2026',
                    'groups' => [['label' => '2 savings', 'now' => '€250.00', 'new' => '€375.00']],
                    'more' => null,
                ],
                'goal' => 'Goal €750.00',
                'ends' => 'Ends 23 December 2026',
            ],
            [
                'value' => 'lower_goal',
                'label' => 'Lower my goal',
                'goal' => 'New goal €500.00',
                'ends' => 'Ends 23 December 2026',
                'completes' => null,
            ],
        ],
        'list' => null,
    ]);
});

it('gives each Skip button a switch when two savings are due, and no list until asked', function () {
    [$user, $piggyBank, $savings] = skipColumnPiggyBank();
    Carbon::setTestNow('2026-11-23 12:00:00');

    $html = skipColumnHtml($user, $piggyBank);
    $second = skipColumnDialog($html, $savings[2]);

    expect(skipColumnDialog($html, $savings[1])['scope'])->toBe([
        'mode' => 'one',
        'all_label' => 'All 2 due',
        'chosen' => '1 of 2 chosen',
        'link' => 'Choose which',
        'hide' => 'Hide the list',
    ])
        ->and($second['title'])->toBe('Skip saving 2?')
        ->and($second['anchor_id'])->toBe($savings[2]->id)
        ->and($second['scope']['all_label'])->toBe('All 2 due')
        ->and($second['options'][0]['detail']['sentence'])->toBe('1 saving goes up by €250.00.')
        ->and($second['list'])->toBeNull();
});

it('describes the increases when the shares differ (#753)', function () {
    [$user, $piggyBank, $savings] = skipColumnPiggyBank();
    ScheduledSaving::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => 4,
        'saving_date' => '2027-01-23',
        'status' => 'pending',
        'amount' => '250.00',
        'archived' => false,
    ]);
    Carbon::setTestNow('2026-10-23 12:00:00');

    $spread = skipColumnDialog(skipColumnHtml($user, $piggyBank), $savings[1])['options'][0];

    expect($spread['detail']['sentence'])->toBe('3 savings go up by €83.00 or €84.00.')
        ->and($spread['detail']['groups'])->toBe([
            ['label' => '1 saving', 'now' => '€250.00', 'new' => '€334.00'],
            ['label' => '2 savings', 'now' => '€250.00', 'new' => '€333.00'],
        ])
        ->and($spread['ends'])->toBe('Ends 23 January 2027');
});

it('says Lower my goal completes the goal when the lower goal is already saved', function () {
    [$user, $piggyBank, $savings] = skipColumnPiggyBank();
    foreach ([$savings[1], $savings[2]] as $saving) {
        $saving->update(['status' => 'saved']);
        $piggyBank->transactions()->create([
            'user_id' => $user->id,
            'scheduled_saving_id' => $saving->id,
            'type' => 'scheduled_add',
            'amount' => '250.00',
        ]);
    }
    Carbon::setTestNow('2026-12-24 12:00:00');

    expect(skipColumnDialog(skipColumnHtml($user, $piggyBank), $savings[3])['options'])->toBe([
        ['value' => 'lower_goal', 'label' => 'Lower my goal', 'goal' => 'New goal €500.00', 'ends' => null, 'completes' => 'Completes your goal'],
    ]);
});

it('gives the dialog both skip endpoints and a guard for a tab with an older bundle', function () {
    [$user, $piggyBank] = skipColumnPiggyBank();
    Carbon::setTestNow('2026-10-23 12:00:00');

    expect(skipColumnHtml($user, $piggyBank))
        ->toContain('\/en\/piggy-banks\/'.$piggyBank->id.'\/skip-savings\/preview')
        ->toContain('\/en\/piggy-banks\/'.$piggyBank->id.'\/skip-savings\'')
        ->toContain("typeof window.fetchSkipPreview === 'function' && typeof window.performSkipSeveral === 'function'")
        ->toContain('Only this one')
        ->toContain('This one')
        ->toContain('Skip too')
        ->toContain('Skipping')
        ->toContain('x-text="option.detail.sentence"')
        ->not->toContain('performScheduledSkip');
});

it('marks each amount cell with its saving, for the temporary increase lines', function () {
    [$user, $piggyBank, $savings] = skipColumnPiggyBank();
    Carbon::setTestNow('2026-10-23 12:00:00');

    expect(skipColumnHtml($user, $piggyBank))->toContain('data-saving-amount="'.$savings[2]->id.'"');
});

it('shows no Skipped badge while nothing is skipped', function () {
    [$user, $piggyBank] = skipColumnPiggyBank();
    Carbon::setTestNow('2026-11-23 12:00:00');

    expect(skipColumnHtml($user, $piggyBank))->not->toContain('Skipped:');
});
