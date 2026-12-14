<?php

use App\Models\PiggyBank;
use App\Models\User;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/*
 * The date to aim for on the piggy bank card and under the name on the piggy bank page
 * (#1104): the date with the days left, "Today" on the day, and the date alone on a done or
 * cancelled piggy bank. Once the date has passed the card shows it alone, and the page shows
 * the passed line instead (ClassicTargetDatePassedTest). The count is the viewer's, so the frozen
 * instant (30 June in Los Angeles, already 1 July in Auckland) gives two viewers two answers.
 */
beforeEach(function () {
    app()->setLocale('en');
    // 2027-06-30 22:00 UTC: 30 June 15:00 in Los Angeles, 1 July 10:00 in Auckland
    Carbon::setTestNow(Carbon::parse('2027-06-30 22:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function targetDateDisplayPiggyBank(User $owner, string $date, array $attributes = []): PiggyBank
{
    return PiggyBank::factory()->for($owner)->classic()->withTargetDate($date)
        ->create(array_merge(['name' => 'Trip to Rome', 'currency' => 'EUR'], $attributes));
}

it('shows the date and the days left on the card and the page', function (string $date, string $cardDate, string $pageLine, ?string $left) {
    $owner = User::factory()->create(['timezone' => 'Pacific/Auckland']);
    $piggyBank = targetDateDisplayPiggyBank($owner, $date);

    $card = actingAs($owner)->get('/en/piggy-banks')->assertOk()
        ->assertSeeInOrder(['Date to aim for', $cardDate]);

    $page = actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->assertOk()
        ->assertSee($pageLine);

    if ($left === null) {
        $card->assertDontSee('data-target-date-left', false)->assertDontSee('days left')->assertDontSee('Today');
        $page->assertDontSee('classic-target-date-line', false);
    } else {
        $card->assertSeeInOrder(['Date to aim for', $cardDate, 'data-target-date-left', $left], false);
    }
})->with([
    'many days' => ['2028-02-03', '3 Feb 2028', 'By 3 February 2028 · 217 days left', '217 days left'],
    'one day' => ['2027-07-02', '2 Jul 2027', 'By 2 July 2027 · 1 day left', '1 day left'],
    'the day itself' => ['2027-07-01', '1 Jul 2027', 'By 1 July 2027 · Today', 'Today'],
    // After the date the card shows the date alone, and the page's passed line replaces the date line
    'after the date' => ['2027-06-30', '30 Jun 2027', 'The date has passed: 30 June 2027.', null],
]);

it('counts the days for each viewer in their own timezone', function () {
    $owner = User::factory()->create(['timezone' => 'Pacific/Auckland']);
    $member = User::factory()->create(['timezone' => 'America/Los_Angeles']);
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->withTargetDate('2027-07-01')->sharedWith($member)
        ->create(['name' => 'Trip to Rome']);

    actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->assertSee('By 1 July 2027 · Today');
    actingAs($member)->get("/en/piggy-banks/$piggyBank->id")->assertSee('By 1 July 2027 · 1 day left');

    actingAs($owner)->get('/en/piggy-banks')->assertSeeInOrder(['data-target-date-left', 'Today'], false);
    actingAs($member)->get('/en/piggy-banks')->assertSeeInOrder(['data-target-date-left', '1 day left'], false);
});

it('shows the date alone on a done or cancelled piggy bank', function (string $status) {
    $owner = User::factory()->create(['timezone' => 'Pacific/Auckland', 'piggy_banks_hide_non_active' => false]);
    $piggyBank = targetDateDisplayPiggyBank($owner, '2027-10-01', ['status' => $status]);

    actingAs($owner)->get('/en/piggy-banks')->assertOk()
        ->assertSeeInOrder(['Date to aim for', '1 Oct 2027'])
        ->assertDontSee('data-target-date-left', false)
        ->assertDontSee('days left');

    actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->assertOk()
        ->assertSee('By 1 October 2027')
        ->assertDontSee('By 1 October 2027 ·')
        ->assertDontSee('days left');
})->with(['done', 'cancelled']);

it('renders nothing about a date when there is none', function () {
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->withTarget(500)->create();

    actingAs($owner)->get('/en/piggy-banks')->assertOk()
        ->assertDontSee('Date to aim for')
        ->assertDontSee('data-target-date-left', false);

    actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->assertOk()
        ->assertDontSee('classic-target-date-line', false);
});

it('renders nothing about a date on a scheduled piggy bank, even with the column filled', function () {
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->create(['status' => 'active', 'classic_target_date' => '2027-10-01']);

    actingAs($owner)->get('/en/piggy-banks')->assertOk()
        ->assertDontSee('Date to aim for')
        ->assertDontSee('1 Oct 2027');

    actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->assertOk()
        ->assertDontSee('Date to aim for')
        ->assertDontSee('By 1 October 2027');
});

it('shows a date without a target and keeps the card free of a progress bar', function () {
    $owner = User::factory()->create(['timezone' => 'Pacific/Auckland']);
    targetDateDisplayPiggyBank($owner, '2027-10-18', ['name' => 'Our wedding day']);

    actingAs($owner)->get('/en/piggy-banks')->assertOk()
        ->assertSeeInOrder(['Our wedding day', 'Total Money Saved', 'Date to aim for', '18 Oct 2027', '109 days left'])
        ->assertDontSee('Target amount')
        ->assertDontSee('h-2.5 bg-gray-200', false);
});

it('puts the date after the target on the card', function () {
    $owner = User::factory()->create(['timezone' => 'Pacific/Auckland']);
    targetDateDisplayPiggyBank($owner, '2027-10-18', ['classic_target' => 500]);

    actingAs($owner)->get('/en/piggy-banks')->assertOk()
        ->assertSeeInOrder(['Created At', 'Target amount', 'Date to aim for', '18 Oct 2027', '109 days left'])
        ->assertDontSee('Total Money Saved')
        ->assertDontSee('Remaining amount');
});

it('never shows the date in red or as a warning', function () {
    $owner = User::factory()->create(['timezone' => 'Pacific/Auckland']);
    $piggyBank = targetDateDisplayPiggyBank($owner, '2027-07-02');

    $page = actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();
    $card = actingAs($owner)->get('/en/piggy-banks')->assertOk()->getContent();

    expect(preg_match('/<p id="classic-target-date-line" class="([^"]*)"/', $page, $line))->toBe(1)
        ->and($line[1])->toContain('text-gray-600')
        ->and($line[1])->not->toContain('red')->not->toContain('yellow')->not->toContain('orange');

    $dateCell = substr($card, strpos($card, 'Date to aim for'), 400);
    expect($dateCell)->not->toContain('red')->not->toContain('yellow')->not->toContain('orange');
});

it('shows the page line and the countdown in each locale', function (string $locale, string $pageLine, string $oneDay, string $today) {
    app()->setLocale($locale);
    $owner = User::factory()->create(['timezone' => 'Pacific/Auckland', 'language' => $locale]);
    $piggyBank = targetDateDisplayPiggyBank($owner, '2028-02-03');

    actingAs($owner)
        ->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id], $locale))
        ->assertOk()
        ->assertSee($pageLine, false);

    expect(__('classic_target_date_days_left_one'))->toBe($oneDay)
        ->and(__('classic_target_date_today'))->toBe($today);
})->with([
    'english' => ['en', 'By 3 February 2028 · 217 days left', '1 day left', 'Today'],
    'french' => ['fr', 'Date visée : 3 février 2028 · 217 jours restants', '1 jour restant', "Aujourd'hui"],
    'turkish' => ['tr', 'Aklındaki tarih: 3 Şubat 2028 · 217 gün kaldı', '1 gün kaldı', 'Bugün'],
]);
