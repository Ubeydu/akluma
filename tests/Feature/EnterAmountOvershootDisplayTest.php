<?php

use App\Models\PiggyBank;
use App\Models\User;

use function Pest\Laravel\actingAs;

/**
 * The enter-saving-amount step 3 cards read some labels from window.Laravel.translations,
 * which is one locale's JSON with no key fallback. A key missing from a locale renders the
 * literal word "undefined" on the card, so every key the script reads that way must exist
 * in all three files (#612). The keys are read out of the JS source so the two cannot
 * drift. The Extra row left the card in #1079, because a plan no longer overshoots.
 */
it('has an entry in every locale for each key the enter-amount cards read from JavaScript', function () {
    $source = file_get_contents(base_path('resources/js/enter-saving-amount-strategy.js'));

    preg_match_all("/window\.Laravel\.translations\['([^']+)'\]/", $source, $matches);
    $keys = array_unique($matches[1]);

    expect($keys)->toContain('Target')
        ->and($keys)->not->toContain('Extra', 'Extra Savings Tooltip Info For Enter Saving Amount Strategy');

    foreach (['en', 'tr', 'fr'] as $locale) {
        $strings = json_decode(file_get_contents(base_path("lang/{$locale}.json")), true);

        foreach ($keys as $key) {
            expect($strings)->toHaveKey($key);
            expect($strings[$key])->not->toBeEmpty();
        }
    }
});

/**
 * A plan with a smaller last saving shows its count and two lines on the card (#1079,
 * canvas C2). The page passes these labels through __(), so each must be written in every
 * locale, not fall back to the key.
 */
it('has the two-line plan labels in every locale', function () {
    $keys = ['savings_plan_count', 'period_one_day', 'period_one_week', 'period_one_month', 'period_one_year'];
    $page = file_get_contents(base_path('resources/views/create-piggy-bank/enter-saving-amount/step-3.blade.php'));

    foreach ($keys as $key) {
        expect($page)->toContain("__('{$key}')");
    }

    foreach (['en', 'tr', 'fr'] as $locale) {
        $strings = json_decode(file_get_contents(base_path("lang/{$locale}.json")), true);

        foreach ($keys as $key) {
            expect($strings)->toHaveKey($key)
                ->and($strings[$key])->not->toBeEmpty();
        }

        expect($strings['savings_plan_count'])->toContain(':count');
    }
});

/**
 * The step 1 amount is not the goal once the plan rounds it up, so the detail page labels
 * it as the amount first entered (#612). The note that the goal is higher shows only when
 * it is: an Enter Amount plan reaches its goal exactly since #1079, and a goal lowered by a
 * skip is below the amount.
 */
it('labels the step 1 amount on the scheduled detail page and explains a higher goal', function () {
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->create([
        'type' => 'scheduled', 'status' => 'active', 'price' => 1300, 'starting_amount' => 0, 'final_total' => 1400,
    ]);

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSee('Amount you first entered')
        ->assertSee('Your plan can round this up to whole savings, so your goal above can be higher than this.')
        ->assertDontSee('Saving Goal Amount')
        ->assertDontSee('detail_first_entered_amount');
});

it('leaves out the higher-goal note when the goal is not above the amount entered', function (float $finalTotal, ?float $updatedGoal) {
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->create([
        'type' => 'scheduled', 'status' => 'active', 'price' => 1300, 'starting_amount' => 0,
        'final_total' => $finalTotal, 'uptodate_final_total' => $updatedGoal,
    ]);

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSee('Amount you first entered')
        ->assertDontSee('Your plan can round this up to whole savings');
})->with([
    'goal equal to the amount' => [1300, null],
    'goal lowered by a skip' => [1400, 1200],
]);

/**
 * Both Extra rows render at zero, so both tooltips must hold when nothing was rounded or
 * overshot: the rounding is conditional and a closing sentence says what a zero means (#612). Pinned in English;
 * the other two locales are asserted present, because a missing key renders "undefined"
 * on the pick-date card.
 */
it('words both Extra tooltips so they hold when the extra is zero', function () {
    $english = json_decode(file_get_contents(base_path('lang/en.json')), true);

    expect($english['Extra Savings Tooltip Info'])
        ->toBe('We may round your saving amount up to a tidy figure. Then your total is a little more than your target, and this line shows that extra. If it is zero, no rounding was needed.')
        ->and($english['Extra Savings Tooltip Info For Enter Saving Amount Strategy'])
        ->toBe('If your saving amount does not divide evenly into your target, your plan saves a little more so you still reach it. This line shows that extra. If it is zero, your amount divides evenly.');

    foreach (['tr', 'fr'] as $locale) {
        $strings = json_decode(file_get_contents(base_path("lang/{$locale}.json")), true);

        expect($strings['Extra Savings Tooltip Info'])->not->toBeEmpty()
            ->and($strings['Extra Savings Tooltip Info For Enter Saving Amount Strategy'])->not->toBeEmpty();
    }
});
