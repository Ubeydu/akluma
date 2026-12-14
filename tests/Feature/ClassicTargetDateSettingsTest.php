<?php

use App\Models\PiggyBank;
use App\Models\User;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/*
 * The date to aim for in the settings card (#1104): the owner and every member can set,
 * change and remove it, a done or cancelled piggy bank locks it, and a stored date that has
 * passed never blocks a save that leaves it alone. The frozen instant is 30 June in
 * Los Angeles and already 1 July in Auckland.
 */
beforeEach(function () {
    app()->setLocale('en');
    // 2027-06-30 22:00 UTC: 30 June 15:00 in Los Angeles, 1 July 10:00 in Auckland
    Carbon::setTestNow(Carbon::parse('2027-06-30 22:00:00', 'UTC'));
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * A classic piggy bank owned by someone in Auckland, whose today is 1 July 2027.
 *
 * @return array{0: User, 1: PiggyBank}
 */
function targetDateSettingsSetup(?string $date = null, array $attributes = []): array
{
    $owner = User::factory()->create(['timezone' => 'Pacific/Auckland']);
    $factory = PiggyBank::factory()->for($owner)->classic();

    if ($date !== null) {
        $factory = $factory->withTargetDate($date);
    }

    return [$owner, $factory->create(array_merge(['name' => 'Trip to Rome', 'currency' => 'EUR'], $attributes))];
}

it('sets, changes and removes the date', function () {
    [$owner, $piggyBank] = targetDateSettingsSetup();
    $url = "/en/piggy-banks/$piggyBank->id";

    actingAs($owner)->put($url, ['details' => null, 'name' => 'Trip to Rome', 'classic_target_date' => '2027-10-01'])
        ->assertSessionHasNoErrors();
    expect($piggyBank->fresh()->classic_target_date->toDateString())->toBe('2027-10-01');

    actingAs($owner)->put($url, ['details' => null, 'name' => 'Trip to Rome', 'classic_target_date' => '2028-01-15'])
        ->assertSessionHasNoErrors();
    expect($piggyBank->fresh()->classic_target_date->toDateString())->toBe('2028-01-15');

    actingAs($owner)->put($url, ['details' => null, 'name' => 'Trip to Rome', 'classic_target_date' => ''])
        ->assertSessionHasNoErrors();
    expect($piggyBank->fresh()->classic_target_date)->toBeNull();
});

it('leaves the date alone when the field is not submitted', function () {
    [$owner, $piggyBank] = targetDateSettingsSetup('2027-10-01');

    actingAs($owner)->put("/en/piggy-banks/$piggyBank->id", ['details' => null, 'name' => 'Renamed'])
        ->assertSessionHasNoErrors();

    expect($piggyBank->fresh())
        ->name->toBe('Renamed')
        ->classic_target_date->toDateString()->toBe('2027-10-01');
});

it('keeps the target when the date is removed and the date when the target is removed', function () {
    [$owner, $piggyBank] = targetDateSettingsSetup('2027-10-01', ['classic_target' => 500]);
    $url = "/en/piggy-banks/$piggyBank->id";

    actingAs($owner)->put($url, ['details' => null, 'name' => 'Trip to Rome', 'classic_target' => '500', 'classic_target_date' => '']);
    expect($piggyBank->fresh())
        ->classic_target_date->toBeNull()
        ->hasTarget()->toBeTrue();

    actingAs($owner)->put($url, ['details' => null, 'name' => 'Trip to Rome', 'classic_target' => '500', 'classic_target_date' => '2027-10-01']);
    actingAs($owner)->put($url, ['details' => null, 'name' => 'Trip to Rome', 'classic_target' => '', 'classic_target_date' => '2027-10-01']);
    expect($piggyBank->fresh())
        ->hasTarget()->toBeFalse()
        ->classic_target_date->toDateString()->toBe('2027-10-01');
});

it('saves a rename when the stored date has passed or is today', function (string $storedDate) {
    [$owner, $piggyBank] = targetDateSettingsSetup($storedDate);

    actingAs($owner)
        ->put("/en/piggy-banks/$piggyBank->id", ['details' => null, 'name' => 'Rome, later', 'classic_target_date' => $storedDate])
        ->assertSessionHasNoErrors();

    expect($piggyBank->fresh())
        ->name->toBe('Rome, later')
        ->classic_target_date->toDateString()->toBe($storedDate);
})->with([
    'passed' => ['2027-06-15'],
    'today in Auckland' => ['2027-07-01'],
]);

it('refuses a change to a date that is not after the editor\'s today or is too far ahead', function (string $newDate, string $messageKey) {
    [$owner, $piggyBank] = targetDateSettingsSetup('2027-06-15');

    actingAs($owner)
        ->from("/en/piggy-banks/$piggyBank->id")
        ->put("/en/piggy-banks/$piggyBank->id", ['details' => null, 'name' => 'Trip to Rome', 'classic_target_date' => $newDate])
        ->assertRedirect("/en/piggy-banks/$piggyBank->id")
        ->assertSessionHasErrors(['classic_target_date' => __($messageKey)]);

    expect($piggyBank->fresh()->classic_target_date->toDateString())->toBe('2027-06-15');
})->with([
    'another passed date' => ['2027-06-20', 'classic_target_date_after_today'],
    'today in Auckland' => ['2027-07-01', 'classic_target_date_after_today'],
    'ten years and a day' => ['2037-07-02', 'classic_target_date_too_far'],
]);

it('opens the card by itself after a refused date', function () {
    [$owner, $piggyBank] = targetDateSettingsSetup();

    $html = actingAs($owner)
        ->followingRedirects()
        ->from("/en/piggy-banks/$piggyBank->id")
        ->put("/en/piggy-banks/$piggyBank->id", ['details' => null, 'name' => 'Trip to Rome', 'classic_target_date' => '2027-07-01'])
        ->assertOk()
        ->getContent();

    expect($html)->toContain('editing: true')
        ->and($html)->toContain(__('classic_target_date_after_today'));
});

it('refuses a changed date on a done or cancelled piggy bank and accepts an unchanged one', function (string $status) {
    [$owner, $piggyBank] = targetDateSettingsSetup('2027-10-01', ['status' => $status]);
    $url = "/en/piggy-banks/$piggyBank->id";

    foreach (['2028-01-15', '2027-06-01', ''] as $posted) {
        actingAs($owner)->from($url)->put($url, ['details' => null, 'name' => 'Trip to Rome', 'classic_target_date' => $posted])
            ->assertSessionHasErrors(['classic_target_date' => __('classic_target_date_locked_status')]);
    }

    expect($piggyBank->fresh()->classic_target_date->toDateString())->toBe('2027-10-01');

    actingAs($owner)->put($url, ['details' => null, 'name' => 'Kept', 'classic_target_date' => '2027-10-01'])
        ->assertSessionHasNoErrors();
    actingAs($owner)->put($url, ['details' => null, 'name' => 'Kept again'])
        ->assertSessionHasNoErrors();

    expect($piggyBank->fresh())
        ->name->toBe('Kept again')
        ->classic_target_date->toDateString()->toBe('2027-10-01');
})->with(['done', 'cancelled']);

it('lets a member set, change and remove the date on an active shared piggy bank', function () {
    $owner = User::factory()->create(['timezone' => 'Pacific/Auckland']);
    $member = User::factory()->create(['timezone' => 'America/Los_Angeles']);
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create(['name' => 'Trip to Rome']);
    $url = "/en/piggy-banks/$piggyBank->id";

    // 1 July is today for the owner in Auckland and tomorrow for the member in Los Angeles
    actingAs($member)->put($url, ['details' => null, 'name' => 'Trip to Rome', 'classic_target_date' => '2027-07-01'])
        ->assertSessionHasNoErrors();
    expect($piggyBank->fresh()->classic_target_date->toDateString())->toBe('2027-07-01');

    actingAs($member)->put($url, ['details' => null, 'name' => 'Trip to Rome', 'classic_target_date' => '2027-09-09'])
        ->assertSessionHasNoErrors();
    expect($piggyBank->fresh()->classic_target_date->toDateString())->toBe('2027-09-09');

    actingAs($member)->put($url, ['details' => null, 'name' => 'Trip to Rome', 'classic_target_date' => ''])
        ->assertSessionHasNoErrors();
    expect($piggyBank->fresh()->classic_target_date)->toBeNull();
});

it('judges a member\'s new date by the member\'s today', function () {
    $owner = User::factory()->create(['timezone' => 'America/Los_Angeles']);
    $member = User::factory()->create(['timezone' => 'Pacific/Auckland']);
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create();
    $url = "/en/piggy-banks/$piggyBank->id";

    actingAs($member)->from($url)->put($url, ['details' => null, 'name' => $piggyBank->name, 'classic_target_date' => '2027-07-01'])
        ->assertSessionHasErrors(['classic_target_date' => __('classic_target_date_after_today')]);

    expect($piggyBank->fresh()->classic_target_date)->toBeNull();
});

it('ignores a date posted to a scheduled piggy bank', function () {
    $owner = User::factory()->create(['timezone' => 'Pacific/Auckland']);
    $piggyBank = PiggyBank::factory()->for($owner)->create(['status' => 'active']);

    actingAs($owner)
        ->put("/en/piggy-banks/$piggyBank->id", ['details' => null, 'name' => 'Scheduled', 'classic_target_date' => '2027-10-01'])
        ->assertSessionHasNoErrors();

    expect($piggyBank->fresh())
        ->name->toBe('Scheduled')
        ->classic_target_date->toBeNull();

    actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")
        ->assertOk()
        ->assertDontSee('Date to aim for')
        ->assertDontSee('name="classic_target_date"', false);
});

it('shows the date row at rest and the field in edit, with its earliest day', function () {
    [$owner, $piggyBank] = targetDateSettingsSetup('2027-10-01', ['classic_target' => 500]);

    $html = actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->assertOk()
        ->assertSeeInOrder(['Target amount', 'Date to aim for', '1 October 2027', 'Savings reminder'])
        ->assertSee('Leave it empty to save without a date.')
        ->getContent();

    expect(preg_match('/<dd[^>]*>\s*1 October 2027\s*<\/dd>/', $html))->toBe(1)
        ->and($html)->toContain('name="classic_target_date"')
        ->and($html)->toContain('value="2027-10-01"')
        ->and($html)->toContain('min="2027-07-02"')
        ->and($html)->toContain('hasTargetDate: true')
        ->and(preg_match('/<button type="button" x-show="hasTargetDate"[^>]*>\s*Remove date\s*<\/button>/s', $html))->toBe(1);
});

it('says No date when there is none', function () {
    [$owner, $piggyBank] = targetDateSettingsSetup();

    $html = actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();

    expect(preg_match('/<dd[^>]*italic[^>]*>\s*No date\s*<\/dd>/', $html))->toBe(1)
        ->and($html)->toContain('min="2027-07-02"')
        ->and($html)->toContain('hasTargetDate: false')
        ->and($html)->toContain('Remove date');
});

it('gives the field no earliest day while the stored date is today or has passed', function (string $storedDate) {
    [$owner, $piggyBank] = targetDateSettingsSetup($storedDate);

    $html = actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();

    expect($html)->toContain('value="'.$storedDate.'"')
        ->and($html)->not->toContain('min="2027');
})->with([
    'passed' => ['2027-06-15'],
    'today in Auckland' => ['2027-07-01'],
]);

it('renders the field disabled on a done or cancelled piggy bank', function (string $status) {
    [$owner, $piggyBank] = targetDateSettingsSetup('2027-10-01', ['status' => $status]);

    $html = actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();

    expect(preg_match('/<input type="date" id="classic_target_date"[^>]*\sdisabled/s', $html))->toBe(1)
        ->and($html)->not->toContain('min="2027')
        ->and($html)->not->toContain('Remove date')
        ->and($html)->not->toContain('x-show="hasTargetDate"');
})->with(['done', 'cancelled']);

it('shows a member the same date row and field', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create(['timezone' => 'UTC']);
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->withTargetDate('2027-10-01')->sharedWith($member)->create();

    actingAs($member)->get("/en/piggy-banks/$piggyBank->id")->assertOk()
        ->assertSee('1 October 2027')
        ->assertSee('name="classic_target_date"', false);
});

it('carries the settings wording in each locale', function (string $locale, array $expected) {
    app()->setLocale($locale);

    foreach ($expected as $key => $text) {
        expect(__($key))->toBe($text)
            ->and($text)->not->toContain('—')->not->toContain('–');
    }
})->with([
    'english' => ['en', [
        'classic_target_date_hint' => 'Leave it empty to save without a date.',
        'classic_target_date_remove' => 'Remove date',
        'piggy_bank_settings_no_date' => 'No date',
        'classic_target_date_locked_status' => 'This piggy bank is completed or cancelled. Its date can no longer change.',
    ]],
    'french' => ['fr', [
        'classic_target_date_hint' => 'Laissez vide pour épargner sans date.',
        'classic_target_date_remove' => 'Supprimer la date',
        'piggy_bank_settings_no_date' => 'Aucune date',
        'classic_target_date_locked_status' => 'Cette tirelire est terminée ou annulée. Sa date ne peut plus changer.',
    ]],
    'turkish' => ['tr', [
        'classic_target_date_hint' => 'Tarihsiz biriktirmek için boş bırak.',
        'classic_target_date_remove' => 'Tarihi kaldır',
        'piggy_bank_settings_no_date' => 'Tarih yok',
        'classic_target_date_locked_status' => 'Bu kumbara tamamlandı veya iptal edildi. Tarihi artık değiştirilemez.',
    ]],
]);
