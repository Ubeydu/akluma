<?php

use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use Brick\Money\Money;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/**
 * The step 3 line (#722): what the saver's active plans in the new plan's currency already
 * ask this month, on both scheduled strategies, and nothing when there is nothing to say.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function savingLoadLineStep1(string $strategy): array
{
    return [
        'chosen_strategy' => $strategy,
        'pick_date_step1' => [
            'name' => 'New plan',
            'currency' => 'EUR',
            'price' => Money::of(1200, 'EUR'),
            'starting_amount' => null,
            'link' => null,
            'details' => null,
            'preview' => [],
        ],
    ];
}

function savingLoadLineUser(): User
{
    return User::factory()->create(['language' => 'en', 'timezone' => 'UTC']);
}

function savingLoadLinePlan(User $user, string $date, array $attributes = []): void
{
    $piggyBank = PiggyBank::factory()->for($user)->active()->create(array_merge([
        'currency' => 'EUR',
        'selected_frequency' => 'months',
    ], $attributes));

    ScheduledSaving::factory()->for($piggyBank)->create(['saving_date' => $date, 'amount' => 100]);
}

function savingLoadLineStep3(string $strategy): string
{
    return test()->withSession(savingLoadLineStep1($strategy))
        ->get("/en/create-piggy-bank/{$strategy}/step-3")
        ->assertOk()
        ->getContent();
}

it('tells a saver what their plans in this currency already ask this month', function (string $strategy) {
    $user = savingLoadLineUser();
    savingLoadLinePlan($user, '2026-10-20');
    savingLoadLinePlan($user, '2026-10-25', ['currency' => 'GBP']);

    actingAs($user);
    $html = savingLoadLineStep3($strategy);

    expect($html)->toContain('data-saving-load-line')
        ->toContain('Your EUR piggy banks already ask <span class="font-semibold text-gray-900">€100.00</span> this month.')
        ->toContain('href="'.url('/en/statistics').'#saving-load"');
})->with(['pick-date', 'enter-saving-amount']);

it('puts the line under the heading and outside the container the step 3 scripts rewrite', function (string $strategy) {
    $user = savingLoadLineUser();
    savingLoadLinePlan($user, '2026-10-20');

    actingAs($user);
    $html = savingLoadLineStep3($strategy);
    $title = strpos($html, 'id="frequencyTitle"');
    $line = strpos($html, 'data-saving-load-line');

    expect($title)->toBeLessThan($line)
        ->and($line)->toBeLessThan(strpos($html, '<div class="space-y-6">', $title));
})->with(['pick-date', 'enter-saving-amount']);

it('shows no line to a guest', function (string $strategy) {
    expect(savingLoadLineStep3($strategy))->not->toContain('data-saving-load-line');
})->with(['pick-date', 'enter-saving-amount']);

it('shows no line when nothing active in this currency asks money this month', function (string $case) {
    $user = savingLoadLineUser();

    match ($case) {
        'other currency' => savingLoadLinePlan($user, '2026-10-20', ['currency' => 'GBP']),
        'paused' => savingLoadLinePlan($user, '2026-10-20', ['status' => 'paused']),
        'next month' => savingLoadLinePlan($user, '2026-11-20'),
        'yearly' => savingLoadLinePlan($user, '2026-10-20', ['selected_frequency' => 'years']),
        'no piggy banks' => null,
    };

    actingAs($user);

    expect(savingLoadLineStep3('enter-saving-amount'))->not->toContain('data-saving-load-line');
})->with(['other currency', 'paused', 'next month', 'yearly', 'no piggy banks']);
