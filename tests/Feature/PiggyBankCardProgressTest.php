<?php

use App\Helpers\MoneyFormatHelper;
use App\Models\PiggyBank;
use App\Models\User;

use function Pest\Laravel\actingAs;

/*
 * The line under the bar on a piggy bank card (#584): the saved amount with its percentage
 * on the left, and on the right what is left or how the piggy bank ended. The same line
 * serves a scheduled piggy bank and a classic one with a target. Each test owns one piggy
 * bank, and the assertions read that card's markup only, because the page around it (the
 * menu, the chat panel) holds words such as "left" too.
 */

function cardProgressPiggyBank(User $user, string $type, string $status, float $saved, float $goal = 1000.00): PiggyBank
{
    $factory = PiggyBank::factory()->for($user);

    $piggyBank = $type === 'classic'
        ? $factory->classic()->withTarget($goal)->create(['currency' => 'USD', 'name' => 'Voyager', 'status' => $status])
        : $factory->create([
            'currency' => 'USD',
            'name' => 'Voyager',
            'status' => $status,
            'final_total' => $goal,
            'starting_amount' => 0.00,
        ]);

    if ($saved > 0) {
        $piggyBank->transactions()->create([
            'user_id' => $user->id,
            'type' => $type === 'classic' ? 'manual_add' : 'scheduled_add',
            'amount' => $saved,
        ]);
    }

    return $piggyBank;
}

function cardProgressMarkup(User $user, string $url = '/en/piggy-banks'): string
{
    $html = actingAs($user)->get($url)->assertOk()->getContent();
    $start = strpos($html, 'piggy-bank-card"');

    expect($start)->not->toBeFalse();

    return substr($html, $start, strpos($html, '</a>', $start) - $start);
}

const CARD_PROGRESS_SENTENCES = [
    'You reached your goal!',
    'You saved more than your goal!',
    'You saved less than your goal.',
];

it('shows the saved amount with its percentage and the right-hand text from the table', function (string $type, string $status, float $saved, int $percent, ?string $sentence, bool $showsLeft) {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    cardProgressPiggyBank($user, $type, $status, $saved);

    $card = cardProgressMarkup($user);

    expect($card)->toContain('style="width: '.$percent.'%"')
        ->and($card)->toContain(__('dashboard_goals_saved', [
            'amount' => MoneyFormatHelper::format($saved, 'USD'),
            'percent' => $percent,
        ]));

    foreach (CARD_PROGRESS_SENTENCES as $candidate) {
        if ($candidate === $sentence) {
            expect($card)->toContain(e(__($candidate)));
        } else {
            expect($card)->not->toContain(e(__($candidate)));
        }
    }

    $left = __('dashboard_goals_left', ['amount' => MoneyFormatHelper::format(1000.00 - $saved, 'USD')]);

    if ($showsLeft) {
        expect($card)->toContain($left);
    } else {
        // A finished or cancelled card never says "left", with any amount
        expect($card)->not->toContain(' left');
    }
})->with(['scheduled', 'classic'])->with([
    'active, part saved' => ['active', 600.00, 60, null, true],
    'active, nothing saved' => ['active', 0.00, 0, null, true],
    'active, one short of the goal' => ['active', 999.00, 99, null, true],
    'active, exactly the goal' => ['active', 1000.00, 100, 'You reached your goal!', false],
    'active, more than the goal' => ['active', 1200.00, 100, 'You saved more than your goal!', false],
    'done, exactly the goal' => ['done', 1000.00, 100, 'You reached your goal!', false],
    'done, more than the goal' => ['done', 1200.00, 100, 'You saved more than your goal!', false],
    'done, less than the goal' => ['done', 600.00, 60, 'You saved less than your goal.', false],
    'cancelled, part saved' => ['cancelled', 600.00, 60, null, false],
    'cancelled, more than the goal' => ['cancelled', 1200.00, 100, null, false],
]);

it('shows what is left on a paused scheduled card, with the paused colour', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    cardProgressPiggyBank($user, 'scheduled', 'paused', 600.00);

    $card = cardProgressMarkup($user);

    expect($card)->toContain('bg-yellow-500 h-full rounded-full')
        ->and($card)->toContain('$600.00 saved (60%)')
        ->and($card)->toContain('$400.00 left');
});

it('draws the bar in the status colour', function (string $type, string $status, string $colour) {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    cardProgressPiggyBank($user, $type, $status, 600.00);

    expect(cardProgressMarkup($user))->toContain($colour.' h-full rounded-full');
})->with(['scheduled', 'classic'])->with([
    'active' => ['active', 'bg-green-500'],
    'done' => ['done', 'bg-blue-500'],
    'cancelled' => ['cancelled', 'bg-red-500'],
]);

it('no longer repeats the saved and remaining figures in the grid', function (string $type) {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    cardProgressPiggyBank($user, $type, 'active', 600.00);

    $card = cardProgressMarkup($user);

    expect($card)->not->toContain('Total Money You Saved')
        ->and($card)->not->toContain('Total Money Saved')
        ->and($card)->not->toContain('Remaining amount')
        ->and($card)->toContain($type === 'classic' ? 'Target amount' : 'Original Goal')
        ->and(substr_count($card, '$600.00'))->toBe(1)
        ->and(substr_count($card, '$400.00'))->toBe(1);
})->with(['scheduled', 'classic']);

it('leaves a classic card without a target as it was', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['currency' => 'USD', 'name' => 'Voyager']);
    $piggyBank->transactions()->create(['user_id' => $user->id, 'type' => 'manual_add', 'amount' => 60.00]);

    $card = cardProgressMarkup($user);

    expect($card)->toContain('Total Money Saved')
        ->and($card)->toContain('$60.00')
        ->and($card)->toContain('Created At')
        ->and($card)->not->toContain('style="width:')
        ->and($card)->not->toContain('saved (')
        ->and($card)->not->toContain(' left');
});

it('keeps the saved amount on one line and lets the right-hand text wrap', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
    cardProgressPiggyBank($user, 'scheduled', 'done', 1200.00);

    $card = cardProgressMarkup($user);

    expect($card)->toContain('class="flex items-start justify-between gap-2 mt-1 text-xs"')
        ->and($card)->toContain('class="text-indigo-700 whitespace-nowrap"')
        ->and($card)->toContain('class="text-indigo-700 font-semibold text-right"');
});

it('words the line in each language', function (string $locale, string $saved, string $left) {
    app()->setLocale($locale);
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => $locale]);
    cardProgressPiggyBank($user, 'scheduled', 'active', 600.00);

    $card = cardProgressMarkup($user, localizedRoute('localized.piggy-banks.index', [], $locale));

    expect($card)->toContain($saved)->and($card)->toContain($left);
})->with([
    'english' => ['en', '$600.00 saved (60%)', '$400.00 left'],
    'turkish' => ['tr', '$600,00 biriktirdin (%60)', '$400,00 kaldı'],
    'french' => ['fr', 'épargné (60 %)', 'restant'],
]);

it('speaks to the user in the Turkish saved line, on the dashboard too', function () {
    expect(json_decode(file_get_contents(lang_path('tr.json')), true)['dashboard_goals_saved'])
        ->toBe(':amount biriktirdin (%:percent)');
});
