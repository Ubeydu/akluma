<?php

use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Models\UserIncome;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

/**
 * The saving-load section on the Statistics page (#722): what active plans ask, above the
 * toolbar, untouched by the page's controls, and an example for guests. The counting itself
 * is tested in SavingLoadServiceTest.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function savingLoadPageUser(array $attributes = []): User
{
    return User::factory()->create(array_merge(['language' => 'en', 'timezone' => 'UTC'], $attributes));
}

function savingLoadPagePlan(User $user, string $currency, float $amount, array $attributes = []): PiggyBank
{
    $piggyBank = PiggyBank::factory()->for($user)->active()->create(array_merge([
        'currency' => $currency,
        'selected_frequency' => 'months',
    ], $attributes));

    ScheduledSaving::factory()->for($piggyBank)->create(['saving_date' => '2026-10-20', 'amount' => $amount]);
    ScheduledSaving::factory()->for($piggyBank)->create(['saving_date' => '2026-11-20', 'amount' => $amount]);

    return $piggyBank;
}

/**
 * The section's own HTML, so assertions cannot match the chart cards below it.
 */
function savingLoadSection(string $html): string
{
    preg_match('#<section id="saving-load".*?</section>#s', $html, $matches);

    return $matches[0] ?? '';
}

it('shows each currency\'s three figures to a signed-in user', function () {
    $user = savingLoadPageUser();
    savingLoadPagePlan($user, 'EUR', 100);
    savingLoadPagePlan($user, 'GBP', 300);

    $section = savingLoadSection(actingAs($user)->get('/en/statistics')->assertOk()->getContent());

    expect($section)->toContain('What your plans ask for')
        ->toContain('data-saving-load-currency="EUR"')
        ->toContain('data-saving-load-currency="GBP"')
        ->toMatch('#data-saving-load-figure="this_month"[^>]*>€100\.00<#')
        ->toMatch('#data-saving-load-figure="per_week"[^>]*>€23\.00<#')
        ->toMatch('#data-saving-load-figure="next_12_months"[^>]*>€200\.00<#')
        ->toMatch('#data-saving-load-figure="this_month"[^>]*>£300\.00<#')
        ->not->toContain('Example data');
});

it('shows the section for active plans before any money has moved', function () {
    $user = savingLoadPageUser();
    savingLoadPagePlan($user, 'EUR', 100);

    $html = actingAs($user)->get('/en/statistics')->assertOk()->getContent();

    expect(savingLoadSection($html))->toContain('data-saving-load-currency="EUR"')
        ->and($html)->toContain(__('statistics.empty.no_movement.title', [], 'en'));
});

it('shows a share only where the income for that period is declared', function () {
    $user = savingLoadPageUser();
    savingLoadPagePlan($user, 'EUR', 100);
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'period' => 'months', 'amount' => 1000]);
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'EUR', 'period' => 'years', 'amount' => 10000]);
    UserIncome::factory()->create(['user_id' => $user->id, 'currency' => 'USD', 'period' => 'weeks', 'amount' => 500]);

    $section = savingLoadSection(actingAs($user)->get('/en/statistics')->getContent());

    expect($section)->toMatch('#data-saving-load-share="this_month"[^>]*>10% of your monthly income<#')
        ->toMatch('#data-saving-load-share="next_12_months"[^>]*>2% of your yearly income<#')
        ->not->toContain('data-saving-load-share="per_week"');
});

it('names a yearly plan under its currency', function () {
    $user = savingLoadPageUser();
    $yearly = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR', 'selected_frequency' => 'years', 'name' => 'Car insurance']);
    ScheduledSaving::factory()->for($yearly)->create(['saving_date' => '2027-03-10', 'amount' => 600]);

    $section = savingLoadSection(actingAs($user)->get('/en/statistics')->getContent());

    expect($section)->toContain('Car insurance is a yearly plan. It asks €600.00 in March 2027, so it counts only in the next 12 months.')
        ->toMatch('#data-saving-load-figure="this_month"[^>]*>€0\.00<#')
        ->toMatch('#data-saving-load-figure="next_12_months"[^>]*>€600\.00<#');
});

it('ignores the piggy bank filter, the period and the year', function () {
    $user = savingLoadPageUser(['statistics_period' => 'week']);
    $hidden = savingLoadPagePlan($user, 'EUR', 100);
    savingLoadPagePlan($user, 'GBP', 300);
    $user->update(['statistics_hidden_piggy_banks' => [$hidden->id]]);

    $section = savingLoadSection(actingAs($user)->get('/en/statistics?year=2025')->assertOk()->getContent());

    expect($section)->toMatch('#data-saving-load-figure="this_month"[^>]*>€100\.00<#')
        ->toMatch('#data-saving-load-figure="this_month"[^>]*>£300\.00<#');
});

it('leaves the section out when no plan is active', function () {
    $user = savingLoadPageUser();
    savingLoadPagePlan($user, 'EUR', 100, ['status' => 'paused']);

    actingAs($user)->get('/en/statistics')->assertOk()->assertDontSee('data-saving-load', false);

    actingAs(savingLoadPageUser())->get('/en/statistics')->assertOk()->assertDontSee('data-saving-load', false);
});

it('shows guests an example section without a share', function () {
    $section = savingLoadSection(get('/en/statistics')->assertOk()->getContent());

    expect($section)->toContain('What your savings plans ask for each month')
        ->toContain('Example data')
        ->toContain('data-saving-load-currency="USD"')
        ->toContain('Holiday trip is a yearly plan.')
        ->not->toContain('data-saving-load-share');
});

it('has every saving-load key in English, French and Turkish', function () {
    $keys = fn (string $locale) => collect(json_decode(file_get_contents(lang_path("{$locale}.json")), true))
        ->keys()->filter(fn (string $key) => str_starts_with($key, 'saving_load.'))->sort()->values()->all();

    expect($keys('en'))->toHaveCount(16)
        ->and($keys('fr'))->toBe($keys('en'))
        ->and($keys('tr'))->toBe($keys('en'));
});

it('shows the section in the page language', function (string $url, string $heading, string $yearly) {
    $user = savingLoadPageUser();
    $plan = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR', 'selected_frequency' => 'years', 'name' => 'Assurance']);
    ScheduledSaving::factory()->for($plan)->create(['saving_date' => '2027-03-10', 'amount' => 600]);

    $section = savingLoadSection(actingAs($user)->get($url)->assertOk()->getContent());

    expect($section)->toContain($heading)->toContain($yearly);
})->with([
    'french' => ['/fr/statistiques', 'Ce que vos plans vous demandent', 'Assurance est un plan annuel. Il demande 600,00'],
    'turkish' => ['/tr/istatistikler', 'Planlarına göre ayırman gereken', 'Assurance yıllık bir plan, bu yüzden yalnızca önümüzdeki 12 ayda sayılıyor.'],
]);

it('carries none of the markers the verification harness reads', function () {
    $user = savingLoadPageUser();
    savingLoadPagePlan($user, 'EUR', 100);

    $section = savingLoadSection(actingAs($user)->get('/en/statistics')->getContent());

    expect($section)->not->toBe('')
        ->not->toContain('data-statistics-')
        ->not->toContain('data-series');
});
