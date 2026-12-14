<?php

use App\Helpers\TimezoneHelper;
use App\Models\User;
use Illuminate\Support\Carbon;

test('the profile page shows the time zone card with the saved zone', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    $this->actingAs($user)
        ->get('/en/profile')
        ->assertOk()
        ->assertSee('Time zone')
        ->assertSee('Your saving reminders arrive at 9:00 in this time zone.')
        ->assertSee('Not saved yet. Your time zone is still Paris (GMT+1)', false)
        ->assertSee('It is 13:00 there now.');
});

test('the time zone card is translated', function (string $locale, string $title, string $description) {
    $user = User::factory()->create(['timezone' => 'Europe/Paris', 'language' => $locale]);

    $this->actingAs($user)
        ->get("/{$locale}/".($locale === 'tr' ? 'profilim' : 'profil'))
        ->assertOk()
        ->assertSee($title)
        ->assertSee($description);
})->with([
    'fr' => ['fr', 'Fuseau horaire', "Vos rappels d'épargne arrivent à 9 h dans ce fuseau horaire."],
    'tr' => ['tr', 'Saat dilimi', "Biriktirme hatırlatmaların bu saat diliminde saat 9:00'da gelir."],
]);

test('the time zone card follows the currency card', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    $this->actingAs($user)
        ->get('/en/profile')
        ->assertSeeInOrder(['New piggy banks start in this currency.', 'Your saving reminders arrive at 9:00 in this time zone.']);
});

test('the confirmation names the new zone after a save and stays until closed', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    $this->actingAs($user)
        ->followingRedirects()
        ->post(route('localized.update-timezone', ['locale' => 'en']), ['timezone' => 'Europe/Istanbul'])
        ->assertSee('Your time zone is now Istanbul (GMT+3). Saving reminders now arrive at 9:00 Istanbul time.')
        ->assertSee('x-data="{ show: true }" x-show="show" role="status"', false);
});

test('the confirmation is not shown on a plain visit', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    $this->actingAs($user)
        ->get('/en/profile')
        ->assertDontSee('Your time zone is now');
});

test('a stored fixed-offset zone still appears in the picker', function () {
    $user = User::factory()->create(['timezone' => 'Etc/GMT-3']);

    $this->actingAs($user)
        ->get('/en/profile')
        ->assertOk()
        ->assertSee('name="timezone" value="Etc/GMT-3"', false);
});

test('picker options name the city and the country in the page language with the offset now', function () {
    Carbon::setTestNow(Carbon::parse('2026-10-28 10:05:00', 'UTC'));
    app()->setLocale('fr');

    expect(TimezoneHelper::pickerOption('America/Argentina/Buenos_Aires'))->toBe([
        'id' => 'America/Argentina/Buenos_Aires',
        'city' => 'Buenos Aires',
        'country' => 'Argentine',
        'offset' => 'GMT-3',
        'time' => '07:05',
    ])->and(TimezoneHelper::pickerOption('Asia/Kolkata')['offset'])->toBe('GMT+5:30')
        ->and(TimezoneHelper::pickerOption('UTC'))->toMatchArray(['city' => 'UTC', 'country' => '', 'offset' => 'GMT']);
});

test('the alias map turns the names browsers report into the zones the picker lists', function () {
    $aliases = TimezoneHelper::aliasMap();
    $listed = timezone_identifiers_list();

    expect($aliases)->toMatchArray([
        'Asia/Calcutta' => 'Asia/Kolkata',
        'Europe/Kiev' => 'Europe/Kyiv',
        'Asia/Saigon' => 'Asia/Ho_Chi_Minh',
        'America/Buenos_Aires' => 'America/Argentina/Buenos_Aires',
    ])->and(array_diff(array_values($aliases), $listed))->toBeEmpty()
        ->and(array_intersect(array_keys($aliases), $listed))->toBeEmpty();
});

test('the profile page hands the picker the alias map and the device hint copy', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    $this->actingAs($user)
        ->get('/en/profile')
        ->assertSee('Calcutta', false)
        ->assertSee('where it is :time.', false);
});

test('picker offsets follow daylight saving time', function () {
    Carbon::setTestNow(Carbon::parse('2026-07-01 12:00:00', 'UTC'));
    expect(TimezoneHelper::pickerOption('Europe/Paris')['offset'])->toBe('GMT+2');

    Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00', 'UTC'));
    expect(TimezoneHelper::pickerOption('Europe/Paris')['offset'])->toBe('GMT+1');
});
