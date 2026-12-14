<?php

use App\Models\PiggyBank;
use App\Models\User;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/*
 * The one line a classic piggy bank's page shows once its date to aim for has passed (#1104):
 * the same neutral line for the owner and every member, with a button that opens the
 * settings card on the date field. Only the owner also gets the "Mark as done" link and,
 * while the reminder is on, one sentence saying so. Nothing changes by itself on the date.
 * The frozen instant is 30 June in Los Angeles and already 1 July in Auckland.
 */
beforeEach(function () {
    app()->setLocale('en');
    // 2027-06-30 22:00 UTC: 30 June 15:00 in Los Angeles, 1 July 10:00 in Auckland
    Carbon::setTestNow(Carbon::parse('2027-06-30 22:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

const DATE_PASSED_LINE = 'The date has passed: 30 June 2027.';

/**
 * A shared classic piggy bank whose date is 30 June 2027: passed for the owner in Auckland,
 * still today for the member in Los Angeles unless $memberTimezone says otherwise.
 *
 * @return array{0: User, 1: User, 2: PiggyBank}
 */
function datePassedSetup(array $attributes = [], bool $reminder = false, string $memberTimezone = 'Pacific/Auckland'): array
{
    $owner = User::factory()->create(['timezone' => 'Pacific/Auckland']);
    $member = User::factory()->create(['timezone' => $memberTimezone]);
    $factory = PiggyBank::factory()->for($owner)->classic()->withTarget(500)->withTargetDate('2027-06-30')->sharedWith($member);

    if ($reminder) {
        $factory = $factory->withClassicReminder();
    }

    return [$owner, $member, $factory->create(array_merge(['name' => 'Trip to Rome', 'currency' => 'EUR'], $attributes))];
}

it('shows the owner the line, the button, the Mark as done link and the reminder sentence', function () {
    [$owner, , $piggyBank] = datePassedSetup(reminder: true);

    $html = actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->assertOk()
        ->assertSeeInOrder([
            'Trip to Rome',
            DATE_PASSED_LINE,
            'Change or remove the date',
            'Mark as done',
            'Your reminder is still on. You can turn it off in settings.',
            'Total Money Saved',
        ])
        ->getContent();

    expect($html)->toContain('href="#piggy-bank-status-'.$piggyBank->id.'"')
        ->and($html)->toContain('id="piggy-bank-status-'.$piggyBank->id.'"')
        ->and($html)->toContain("\$dispatch('classic-date-edit')")
        ->and($html)->toContain('@classic-date-edit.window')
        ->and($html)->toContain('x-ref="targetDateInput"')
        ->and($html)->not->toContain('classic-target-date-line');
});

it('shows a member the line and the button only', function () {
    [, $member, $piggyBank] = datePassedSetup(reminder: true);

    actingAs($member)->get("/en/piggy-banks/$piggyBank->id")->assertOk()
        ->assertSeeInOrder([DATE_PASSED_LINE, 'Change or remove the date', 'Total Money Saved'])
        ->assertDontSee('Mark as done')
        ->assertDontSee('#piggy-bank-status-', false)
        ->assertDontSee('Your reminder is still on.')
        ->assertDontSee('data-date-passed-reminder', false);
});

it('leaves the reminder sentence out while the reminder is off', function () {
    [$owner, , $piggyBank] = datePassedSetup();

    actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->assertOk()
        ->assertSee(DATE_PASSED_LINE)
        ->assertSee('Mark as done')
        ->assertDontSee('Your reminder is still on.')
        ->assertDontSee('data-date-passed-reminder', false);
});

it('judges the passed date by the viewer\'s today', function () {
    // 30 June has passed in Auckland and is today in Los Angeles
    [$owner, $member, $piggyBank] = datePassedSetup(memberTimezone: 'America/Los_Angeles');

    actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->assertOk()
        ->assertSee(DATE_PASSED_LINE)
        ->assertDontSee('By 30 June 2027');

    actingAs($member)->get("/en/piggy-banks/$piggyBank->id")->assertOk()
        ->assertDontSee(DATE_PASSED_LINE)
        ->assertDontSee('id="classic-date-passed"', false)
        ->assertSee('By 30 June 2027 · Today');
});

it('shows no line before the date or without one', function (?string $date) {
    $owner = User::factory()->create(['timezone' => 'Pacific/Auckland']);
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->create(['classic_target_date' => $date]);

    actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->assertOk()
        ->assertDontSee('The date has passed')
        ->assertDontSee('id="classic-date-passed"', false);
})->with([
    'the day itself' => ['2027-07-01'],
    'a day ahead' => ['2027-07-02'],
    'no date' => [null],
]);

it('shows the date alone and no line on a done or cancelled piggy bank', function (string $status) {
    [$owner, $member, $piggyBank] = datePassedSetup(['status' => $status], reminder: true);

    foreach ([$owner, $member] as $viewer) {
        actingAs($viewer)->get("/en/piggy-banks/$piggyBank->id")->assertOk()
            ->assertDontSee('The date has passed')
            ->assertDontSee('id="classic-date-passed"', false)
            ->assertSee('By 30 June 2027')
            ->assertDontSee('By 30 June 2027 ·');
    }
})->with(['done', 'cancelled']);

it('changes nothing by itself once the date has passed', function () {
    [$owner, , $piggyBank] = datePassedSetup(reminder: true);
    $before = $piggyBank->fresh()->getAttributes();

    actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->assertOk();
    actingAs($owner)->get('/en/piggy-banks')->assertOk();

    $after = $piggyBank->fresh();

    expect($after->getAttributes())->toBe($before)
        ->and($after->status)->toBe('active')
        ->and($after->classic_reminder_enabled)->toBeTrue()
        ->and($after->classic_target_date->toDateString())->toBe('2027-06-30');
});

it('uses neutral colours and labels the box with its own line', function () {
    [$owner, , $piggyBank] = datePassedSetup(reminder: true);

    $html = actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();
    $start = strpos($html, 'id="classic-date-passed"');
    $box = substr($html, $start, strpos($html, '</section>', $start) - $start);

    expect($box)->toContain('aria-labelledby="classic-date-passed-line"')
        ->and($box)->toContain('id="classic-date-passed-line"')
        ->and($box)->toContain('bg-slate-50')
        ->and($box)->not->toContain('red-')->not->toContain('yellow-')->not->toContain('orange-')->not->toContain('amber-');
});

it('shows the line in each locale', function (string $locale, array $expected) {
    app()->setLocale($locale);
    [$owner, , $piggyBank] = datePassedSetup(reminder: true);
    $owner->update(['language' => $locale]);

    actingAs($owner)
        ->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id], $locale))
        ->assertOk()
        ->assertSeeInOrder($expected, false);

    foreach ($expected as $text) {
        expect($text)->not->toContain('—')->not->toContain('–');
    }
})->with([
    'english' => ['en', [
        'The date has passed: 30 June 2027.',
        'Change or remove the date',
        'Mark as done',
        'Your reminder is still on. You can turn it off in settings.',
    ]],
    'french' => ['fr', [
        'La date est passée : 30 juin 2027.',
        'Modifier ou supprimer la date',
        'Marquer comme terminée',
        'Votre rappel est toujours actif. Vous pouvez le désactiver dans les paramètres.',
    ]],
    'turkish' => ['tr', [
        'Aklındaki tarih geçti: 30 Haziran 2027.',
        'Tarihi değiştir veya kaldır',
        'Tamamlandı olarak işaretle',
        'Hatırlatıcın hâlâ açık. Ayarlardan kapatabilirsin.',
    ]],
]);
