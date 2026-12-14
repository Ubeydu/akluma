<?php

use App\Enums\StatisticsPeriod;
use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\User;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\patch;
use function Pest\Laravel\patchJson;

function statisticsPageMoney(PiggyBank $piggyBank, string $type, float $amount, string $utcInstant): void
{
    PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'user_id' => $piggyBank->user_id,
        'type' => $type,
        'amount' => $amount,
        'created_at' => Carbon::parse($utcInstant, 'UTC')->setTimezone(config('app.timezone'))->toDateTimeString(),
    ]);
}

function statisticsPageUser(): User
{
    return User::factory()->create(['language' => 'en', 'timezone' => 'UTC']);
}

/**
 * The Statistics page (#657): one localized URL that guests and signed-in users both reach,
 * linked from every navigation bar and listed in the sitemap.
 */
it('loads in each locale for a guest and a signed-in user', function (string $url, string $heading) {
    get($url)->assertOk()->assertSee($heading);

    actingAs(User::factory()->create(['language' => 'en']));

    get($url)->assertOk()->assertSee($heading);
})->with([
    'english' => ['/en/statistics', 'Statistics'],
    'turkish' => ['/tr/istatistikler', 'İstatistikler'],
    'french' => ['/fr/statistiques', 'Statistiques'],
]);

it('links to the page from the signed-in navigation', function () {
    actingAs(User::factory()->create(['language' => 'en']));

    get('/en/dashboard')->assertOk()->assertSee('href="'.url('/en/statistics').'"', false);
});

it('links to the page from the welcome page for guests and signed-in users', function () {
    get('/en')->assertOk()->assertSee('href="'.url('/en/statistics').'"', false);

    actingAs(User::factory()->create(['language' => 'en']));

    get('/en')->assertOk()->assertSee('href="'.url('/en/statistics').'"', false);
});

it('links to the page from the guest header on other public pages', function () {
    get('/en/about')->assertOk()->assertSee('href="'.url('/en/statistics').'"', false);
});

it('keeps a link to the welcome page for signed-in users', function () {
    actingAs(User::factory()->create(['language' => 'en']));

    get('/en/dashboard')->assertOk()->assertSee('href="'.url('/en').'"', false);
});

it('lists the page in the sitemap for all locales', function () {
    get('/sitemap.xml')
        ->assertOk()
        ->assertSee('/en/statistics', false)
        ->assertSee('/tr/istatistikler', false)
        ->assertSee('/fr/statistiques', false);
});

it('shows the early access notice and the first-run state to a user with no piggy banks', function () {
    actingAs(statisticsPageUser());

    get('/en/statistics')
        ->assertOk()
        ->assertSee("Statistics is a Premium feature. It's free for now. It will join Premium later.")
        ->assertSee('Your charts will appear here')
        ->assertDontSee('Show by');
});

it('shows a separate message when the chosen piggy banks have no money yet', function () {
    $user = statisticsPageUser();
    PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    actingAs($user);

    get('/en/statistics')
        ->assertOk()
        ->assertSee('Show by')
        ->assertSee('No money has moved yet')
        ->assertDontSee('Your charts will appear here');
});

it('shows one card per currency in alphabetical order with the month summary', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00', 'UTC'));
    $user = statisticsPageUser();
    $dollars = PiggyBank::factory()->for($user)->active()->create(['currency' => 'USD']);
    $euros = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    statisticsPageMoney($dollars, 'manual_add', 999, '2026-10-02 10:00');
    statisticsPageMoney($euros, 'manual_add', 200, '2026-09-10 10:00');
    statisticsPageMoney($euros, 'manual_add', 320, '2026-10-05 10:00');
    statisticsPageMoney($euros, 'manual_withdraw', -50, '2026-10-06 10:00');
    actingAs($user);

    get('/en/statistics')
        ->assertOk()
        ->assertSeeInOrder(['(EUR)', 'This month', '+€320.00', '−€50.00', 'Last month', '+€200.00', '€0.00', 'All of 2026', '(USD)'], false);

    Carbon::setTestNow();
});

it('shows what was left in a goal when it closed', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00', 'UTC'));
    $user = statisticsPageUser();
    $done = PiggyBank::factory()->for($user)->create([
        'currency' => 'EUR',
        'status' => 'done',
        'actual_completed_at' => Carbon::parse('2026-10-03 10:00', 'UTC')->setTimezone(config('app.timezone'))->toDateTimeString(),
    ]);
    statisticsPageMoney($done, 'manual_add', 560, '2026-08-01 10:00');
    actingAs($user);

    get('/en/statistics')->assertOk()->assertSee('€560.00 (1)');

    Carbon::setTestNow();
});

it('groups the filter by status with paused piggy banks under active', function () {
    $user = statisticsPageUser();
    PiggyBank::factory()->for($user)->paused()->create(['name' => 'Bike fund']);
    PiggyBank::factory()->for($user)->cancelled()->create(['name' => 'Guitar fund']);
    actingAs($user);

    get('/en/statistics')
        ->assertOk()
        ->assertSee('All piggy banks (2)')
        ->assertSeeInOrder(['Active', 'Bike fund', 'Paused', 'Cancelled', 'Guitar fund']);
});

it('keeps the filter menu on a phone screen: opened from the right edge and with a shorter list', function () {
    $user = statisticsPageUser();
    PiggyBank::factory()->for($user)->active()->create();
    actingAs($user);

    patch('/en/statistics/preferences', ['period' => 'month']);

    get('/en/statistics')
        ->assertOk()
        ->assertSee('id="statistics-year"', false)
        ->assertSee('absolute right-0 sm:right-auto sm:left-0 top-full', false)
        ->assertSee('max-h-56 sm:max-h-96 overflow-y-auto', false);
});

it('starts a user who never saved a filter with only the active piggy banks chosen', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00', 'UTC'));
    $user = statisticsPageUser();
    $active = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    $paused = PiggyBank::factory()->for($user)->paused()->create(['currency' => 'EUR']);
    $done = PiggyBank::factory()->for($user)->done()->create(['currency' => 'EUR']);
    $cancelled = PiggyBank::factory()->for($user)->cancelled()->create(['currency' => 'EUR']);
    statisticsPageMoney($active, 'manual_add', 10, '2026-10-02 10:00');
    statisticsPageMoney($paused, 'manual_add', 20, '2026-10-02 10:00');
    statisticsPageMoney($done, 'manual_add', 40, '2026-10-02 10:00');
    statisticsPageMoney($cancelled, 'manual_add', 80, '2026-10-02 10:00');
    actingAs($user);

    expect($user->statistics_hidden_piggy_banks)->toBeNull();

    get('/en/statistics')
        ->assertOk()
        ->assertViewHas('selectedIds', [$active->id])
        ->assertSee('1 of 4 piggy banks')
        ->assertSee('+€10.00')
        ->assertDontSee('+€150.00');

    Carbon::setTestNow();
});

it('chooses every piggy bank by default when none is active', function () {
    $user = statisticsPageUser();
    PiggyBank::factory()->for($user)->paused()->create();
    PiggyBank::factory()->for($user)->done()->create();
    actingAs($user);

    get('/en/statistics')->assertOk()->assertSee('All piggy banks (2)');
});

it('keeps every piggy bank chosen once the user saved all of them', function () {
    $user = statisticsPageUser();
    $active = PiggyBank::factory()->for($user)->active()->create();
    $paused = PiggyBank::factory()->for($user)->paused()->create();
    actingAs($user);

    patch('/en/statistics/preferences', ['period' => 'month', 'piggy_banks' => [$active->id, $paused->id]]);

    expect($user->fresh()->statistics_hidden_piggy_banks)->toBe([]);
    get('/en/statistics')->assertOk()->assertSee('All piggy banks (2)');
});

it('saves the filter on the account so it survives leaving the page', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00', 'UTC'));
    $user = statisticsPageUser();
    $chosen = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    $other = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    statisticsPageMoney($chosen, 'manual_add', 10, '2026-10-02 10:00');
    statisticsPageMoney($other, 'manual_add', 20, '2026-10-02 10:00');
    actingAs($user);

    patch('/en/statistics/preferences', ['period' => 'month', 'piggy_banks' => [$chosen->id]])
        ->assertRedirect(url('/en/statistics'));

    expect($user->fresh()->statistics_hidden_piggy_banks)->toBe([$other->id]);

    get('/en/dashboard')->assertOk();
    get('/en/statistics')
        ->assertOk()
        ->assertSee('1 of 2 piggy banks')
        ->assertSee('+€10.00');

    Carbon::setTestNow();
});

it('includes a piggy bank created after the filter was saved', function () {
    $user = statisticsPageUser();
    $kept = PiggyBank::factory()->for($user)->active()->create();
    $hidden = PiggyBank::factory()->for($user)->active()->create();
    actingAs($user);

    patch('/en/statistics/preferences', ['period' => 'month', 'piggy_banks' => [$kept->id]]);
    PiggyBank::factory()->for($user)->active()->create();

    get('/en/statistics')->assertOk()->assertSee('2 of 3 piggy banks');
    expect($user->fresh()->statistics_hidden_piggy_banks)->toBe([$hidden->id]);
});

it('treats unticking every piggy bank as all of them', function () {
    $user = statisticsPageUser();
    PiggyBank::factory()->for($user)->active()->count(2)->create();
    actingAs($user);

    patch('/en/statistics/preferences', ['period' => 'month']);

    expect($user->fresh()->statistics_hidden_piggy_banks)->toBe([]);
    get('/en/statistics')->assertOk()->assertSee('All piggy banks (2)');
});

it('remembers week, month or year but keeps the year in the address only', function () {
    $user = statisticsPageUser();
    $piggyBank = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    statisticsPageMoney($piggyBank, 'manual_add', 10, now()->toDateTimeString());
    actingAs($user);

    patch('/en/statistics/preferences', ['period' => 'week'])->assertRedirect(url('/en/statistics'));
    expect($user->fresh()->statistics_period)->toBe(StatisticsPeriod::Week);
    get('/en/statistics')->assertOk()->assertSee('This week')->assertSee('Last 12 weeks')->assertDontSee('id="statistics-year"', false);

    patch('/en/statistics/preferences', ['period' => 'year']);
    get('/en/statistics')->assertOk()->assertSee('This year')->assertSee('All years');

    patch('/en/statistics/preferences', ['period' => 'month', 'year' => 2025])
        ->assertRedirect(url('/en/statistics?year=2025'));
    get('/en/statistics')->assertOk()->assertSee('id="statistics-year"', false);
});

it('refuses a period that does not exist and does not let guests save', function () {
    $user = statisticsPageUser();
    PiggyBank::factory()->for($user)->active()->create();

    patch('/en/statistics/preferences', ['period' => 'month'])->assertRedirect();
    expect($user->fresh()->statistics_period)->toBe(StatisticsPeriod::Month);

    actingAs($user);
    patch('/en/statistics/preferences', ['period' => 'decade'])->assertRedirect(url('/en/statistics'));
    expect($user->fresh()->statistics_period)->toBe(StatisticsPeriod::Month);
});

it('sends a hand-edited query back to the plain page', function () {
    actingAs(statisticsPageUser());

    get('/en/statistics?year=abc')->assertRedirect(url('/en/statistics'));
});

it('gives each card a chart with its bars, labels and formatted amounts', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00', 'UTC'));
    $user = statisticsPageUser();
    $euros = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    statisticsPageMoney($euros, 'manual_add', 320, '2026-10-05 10:00');
    actingAs($user);

    $html = get('/en/statistics')->assertOk()->assertSee('data-statistics-chart', false)->getContent();
    preg_match('#<script type="application/json" data-statistics-buckets>(.*?)</script>#s', $html, $match);
    $bars = json_decode(html_entity_decode($match[1]), true);

    expect($bars)->toHaveCount(12)
        ->and($bars[9]['label'])->toBe('Oct')
        ->and($bars[9]['title'])->toBe('October 2026')
        ->and($bars[9]['in'])->toEqual(320)
        ->and($bars[9]['formatted']['in'])->toBe('+€320.00');

    Carbon::setTestNow();
});

it('saves the figures switched off and hides them in the page text', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00', 'UTC'));
    $user = statisticsPageUser();
    $euros = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    statisticsPageMoney($euros, 'manual_add', 320, '2026-10-05 10:00');
    statisticsPageMoney($euros, 'manual_withdraw', -50, '2026-10-06 10:00');
    actingAs($user);

    patchJson('/en/statistics/series', ['visible' => ['in']])->assertNoContent();

    expect($user->fresh()->statistics_hidden_series)->toBe(['out', 'closed', 'net']);

    $html = get('/en/statistics')->assertOk()->getContent();
    expect($html)->toMatch('#data-series-chip="in"\s+aria-pressed="true"#')
        ->and($html)->toMatch('#data-series-chip="out"\s+aria-pressed="false"#')
        ->and($html)->toMatch('#<th scope="col" data-series="out" +hidden#')
        ->and($html)->toMatch('#<td data-series="out" +hidden[^>]*>−€50.00</td>#')
        ->and($html)->toMatch('#<td data-series="in" +class[^>]*>\+€320.00</td>#');

    Carbon::setTestNow();
});

it('refuses to switch every figure off or to take an unknown one', function () {
    $user = statisticsPageUser();
    actingAs($user);

    patchJson('/en/statistics/series', ['visible' => []])->assertUnprocessable();
    patchJson('/en/statistics/series', ['visible' => ['in', 'savings']])->assertUnprocessable();
    expect($user->fresh()->statistics_hidden_series)->toBeNull();
});

it('does not let guests save figures', function () {
    // The localized auth middleware redirects to sign in, even for a JSON request.
    patchJson('/en/statistics/series', ['visible' => ['in']])->assertRedirect();
});

it('shows a dash in the closed-goals column when no goal closed in the period', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00', 'UTC'));
    $user = statisticsPageUser();
    $user->update(['statistics_hidden_series' => []]);
    $euros = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    statisticsPageMoney($euros, 'manual_add', 320, '2026-10-05 10:00');
    actingAs($user);

    expect(get('/en/statistics')->assertOk()->getContent())->toMatch('#<td data-series="closed" +class[^>]*>—</td>#');

    Carbon::setTestNow();
});

it('shows only the year\'s figures when the month view shows an earlier year', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00', 'UTC'));
    $user = statisticsPageUser();
    $euros = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    statisticsPageMoney($euros, 'manual_add', 600, '2025-03-10 10:00');
    statisticsPageMoney($euros, 'manual_withdraw', -100, '2025-04-10 10:00');
    statisticsPageMoney($euros, 'manual_add', 40, '2026-10-05 10:00');
    actingAs($user);

    get('/en/statistics?year=2025')
        ->assertOk()
        ->assertSeeInOrder(['All of 2025', '▲ +€500.00', 'All of 2025', '+€600.00', '−€100.00'])
        ->assertDontSee('Net this month')
        ->assertDontSee('This month')
        ->assertDontSee('Last month')
        ->assertDontSee('data-statistics-line="current"', false);

    get('/en/statistics?year=2026')
        ->assertOk()
        ->assertSeeInOrder(['Net this month', '▲ +€40.00', 'Last month', 'All of 2026'])
        ->assertSee('data-statistics-line="current"', false);

    Carbon::setTestNow();
});

it('leads each card with the net and draws a negative net with a down arrow', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00', 'UTC'));
    $user = statisticsPageUser();
    $euros = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    statisticsPageMoney($euros, 'manual_add', 200, '2026-09-10 10:00');
    statisticsPageMoney($euros, 'manual_add', 20, '2026-10-05 10:00');
    statisticsPageMoney($euros, 'manual_withdraw', -50, '2026-10-06 10:00');
    actingAs($user);

    get('/en/statistics')
        ->assertOk()
        ->assertSeeInOrder(['Net this month', '▼ −€30.00', 'Last month', '▲ +€200.00', 'All of 2026', '▲ +€170.00'])
        ->assertSee('Net: put in − taken out');

    Carbon::setTestNow();
});

it('shows guests the indexed teaser with example data and no account controls', function (string $url, string $title, string $heading) {
    $html = get($url)
        ->assertOk()
        ->assertSee($title, false)
        ->assertSee($heading, false)
        ->assertSee('data-statistics-currency="USD"', false)
        ->assertDontSee('name="piggy_banks[]"', false)
        ->assertDontSee('id="statistics-year"', false)
        ->assertSee('data-save-url=""', false)
        ->getContent();

    expect($html)->not->toContain('name="robots"');
})->with([
    'english' => ['/en/statistics', 'Online Savings Chart: Money In and Out | Akluma', 'Your savings chart, drawn from your piggy banks'],
    'french' => ['/fr/statistiques', 'Tableau d&#039;épargne en ligne, en graphiques | Akluma', 'Votre tableau d&#039;épargne en graphiques'],
    'turkish' => ['/tr/istatistikler', 'Birikim İstatistiklerin, Grafiklerle | Akluma', 'Birikim istatistiklerin'],
]);

it('lets guests switch the example between week, month and year through the address', function () {
    get('/en/statistics?period=week')->assertOk()->assertSee('Last 12 weeks')->assertSee('Net this week');
    get('/en/statistics?period=year')->assertOk()->assertSee('All years')->assertSee('Net this year');
    get('/en/statistics')->assertOk()->assertSee('Net this month');
    get('/en/statistics?period=decade')->assertRedirect(url('/en/statistics'));
});

it('ignores a period in the address for a signed-in user, whose view is saved', function () {
    $user = statisticsPageUser();
    $euros = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    statisticsPageMoney($euros, 'manual_add', 10, now()->toDateTimeString());
    actingAs($user);

    get('/en/statistics?period=week')->assertOk()->assertSee('Net this month')->assertDontSee('Net this week');
});

it('starts guests with the closed-goals figure switched off', function () {
    get('/en/statistics')
        ->assertOk()
        ->assertSee('data-series-chip="closed"', false);

    expect(get('/en/statistics')->getContent())
        ->toMatch('#data-series-chip="closed"\s+aria-pressed="false"#')
        ->toMatch('#data-series-chip="in"\s+aria-pressed="true"#');
});

it('starts a signed-in user who never tapped a chip with the closed-goals figure switched off', function () {
    $user = statisticsPageUser();
    $euros = PiggyBank::factory()->for($user)->active()->create(['currency' => 'EUR']);
    statisticsPageMoney($euros, 'manual_add', 20, now()->toDateTimeString());
    actingAs($user);

    expect($user->statistics_hidden_series)->toBeNull()
        ->and(get('/en/statistics')->assertOk()->getContent())
        ->toMatch('#data-series-chip="closed"\s+aria-pressed="false"#')
        ->toMatch('#data-series-chip="in"\s+aria-pressed="true"#')
        ->toMatch('#data-series-chip="out"\s+aria-pressed="true"#')
        ->toMatch('#data-series-chip="net"\s+aria-pressed="true"#');
});
