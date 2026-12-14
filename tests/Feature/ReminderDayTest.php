<?php

use App\Jobs\SendSavingReminderJob;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Queue;

use function Pest\Laravel\actingAs;

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * Helper names are prefixed because Pest loads every test file into one global scope,
 * and tests/Unit/ReminderDayServiceTest.php already declares its own set.
 */
function reminderDayEndpointPiggyBank(User $user, array $attributes = []): PiggyBank
{
    // UserFactory randomizes the timezone and the service decides "today" in it (#577), so
    // the owner is pinned to Istanbul, which is on the UTC test clock's date at every frozen time here.
    $user->update(['timezone' => 'Europe/Istanbul']);

    $piggyBank = PiggyBank::factory()->create(array_merge([
        'user_id' => $user->id,
        'type' => 'scheduled',
        'selected_frequency' => 'months',
        'status' => 'active',
    ], $attributes));

    foreach (['2026-09-17', '2026-10-17', '2026-11-17'] as $offset => $date) {
        ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $offset + 1,
            'saving_date' => $date,
            'status' => 'pending',
            'amount' => 100.00,
            'archived' => false,
        ]);
    }

    return $piggyBank;
}

/**
 * A weekly piggy bank saving on Sundays from 18 October 2026, the shape of the local piggy
 * bank 10 used for manual verification (#577). Run it with the clock on Saturday 17 October.
 */
function reminderWeekdayEndpointPiggyBank(User $user, array $attributes = []): PiggyBank
{
    $user->update(['timezone' => 'Europe/Istanbul']);

    $piggyBank = PiggyBank::factory()->create(array_merge([
        'user_id' => $user->id,
        'type' => 'scheduled',
        'selected_frequency' => 'weeks',
        'status' => 'active',
    ], $attributes));

    foreach (['2026-10-18', '2026-10-25', '2026-11-01'] as $offset => $date) {
        ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $offset + 1,
            'saving_date' => $date,
            'status' => 'pending',
            'amount' => 100.00,
            'archived' => false,
        ]);
    }

    return $piggyBank;
}

/**
 * @return array<int, string>
 */
function reminderDayEndpointDates(PiggyBank $piggyBank): array
{
    return $piggyBank->scheduledSavings()
        ->orderBy('saving_number')
        ->get()
        ->map(fn (ScheduledSaving $saving) => $saving->saving_date->toDateString())
        ->all();
}

// ──────────────────────────────────────────────────
// Happy path
// ──────────────────────────────────────────────────

it('lets the owner move their reminders to a chosen day', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-08-11');
    $user = User::factory()->create();
    $piggyBank = reminderDayEndpointPiggyBank($user);

    actingAs($user)
        ->post("/en/piggy-banks/{$piggyBank->id}/reminder-day", ['reminder_day_of_month' => 25])
        ->assertRedirect("/en/piggy-banks/{$piggyBank->id}")
        ->assertSessionHas('success');

    // Each saving keeps its own month; only the day moves.
    expect(reminderDayEndpointDates($piggyBank))->toBe(['2026-09-25', '2026-10-25', '2026-11-25'])
        ->and($piggyBank->fresh()->reminder_day_of_month)->toBe(25);
});

it('accepts day 31 and clamps it through short months', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-08-11');
    $user = User::factory()->create();
    $piggyBank = reminderDayEndpointPiggyBank($user);

    actingAs($user)
        ->post("/en/piggy-banks/{$piggyBank->id}/reminder-day", ['reminder_day_of_month' => 31])
        ->assertSessionHasNoErrors();

    expect(reminderDayEndpointDates($piggyBank))->toBe(['2026-09-30', '2026-10-31', '2026-11-30']);
});

it('works through the turkish and french route slugs', function (string $locale, string $segment) {
    app()->setLocale($locale);
    Carbon::setTestNow('2026-08-11');
    $user = User::factory()->create();
    $piggyBank = reminderDayEndpointPiggyBank($user);

    actingAs($user)
        ->post("/{$locale}/{$segment}/{$piggyBank->id}/reminder-day", ['reminder_day_of_month' => 25])
        ->assertSessionHasNoErrors();

    expect($piggyBank->fresh()->reminder_day_of_month)->toBe(25);
})->with([
    ['tr', 'kumbaralarim'],
    ['fr', 'mes-tirelires'],
]);

// ──────────────────────────────────────────────────
// Authorization
// ──────────────────────────────────────────────────

it('forbids a user from changing somebody else piggy bank', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-08-11');
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $piggyBank = reminderDayEndpointPiggyBank($owner);

    actingAs($intruder)
        ->post("/en/piggy-banks/{$piggyBank->id}/reminder-day", ['reminder_day_of_month' => 25])
        ->assertForbidden();

    expect(reminderDayEndpointDates($piggyBank))->toBe(['2026-09-17', '2026-10-17', '2026-11-17'])
        ->and($piggyBank->fresh()->reminder_day_of_month)->toBeNull();
});

it('redirects a guest to login', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = reminderDayEndpointPiggyBank($user);

    $this->post("/en/piggy-banks/{$piggyBank->id}/reminder-day", ['reminder_day_of_month' => 25])
        ->assertRedirect();

    expect($piggyBank->fresh()->reminder_day_of_month)->toBeNull();
});

// ──────────────────────────────────────────────────
// Validation and refusals
// ──────────────────────────────────────────────────

it('rejects a missing or out of range day', function (mixed $day) {
    app()->setLocale('en');
    Carbon::setTestNow('2026-08-11');
    $user = User::factory()->create();
    $piggyBank = reminderDayEndpointPiggyBank($user);

    actingAs($user)
        ->post("/en/piggy-banks/{$piggyBank->id}/reminder-day", ['reminder_day_of_month' => $day])
        ->assertSessionHasErrors('reminder_day_of_month');

    expect($piggyBank->fresh()->reminder_day_of_month)->toBeNull();
})->with([
    'missing' => null,
    'zero' => 0,
    'above 31' => 32,
    'not a number' => 'payday',
]);

it('refuses a non monthly schedule with a field error', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-08-11');
    $user = User::factory()->create();
    $piggyBank = reminderDayEndpointPiggyBank($user, ['selected_frequency' => 'weeks']);

    actingAs($user)
        ->post("/en/piggy-banks/{$piggyBank->id}/reminder-day", ['reminder_day_of_month' => 25])
        ->assertSessionHasErrors('reminder_day_of_month');

    expect(reminderDayEndpointDates($piggyBank))->toBe(['2026-09-17', '2026-10-17', '2026-11-17']);
});

it('refuses a piggy bank that is not active', function (string $status) {
    app()->setLocale('en');
    Carbon::setTestNow('2026-08-11');
    $user = User::factory()->create();
    $piggyBank = reminderDayEndpointPiggyBank($user, ['status' => $status]);

    actingAs($user)
        ->post("/en/piggy-banks/{$piggyBank->id}/reminder-day", ['reminder_day_of_month' => 25])
        ->assertSessionHasErrors('reminder_day_of_month');

    expect(reminderDayEndpointDates($piggyBank))->toBe(['2026-09-17', '2026-10-17', '2026-11-17']);
})->with(['paused', 'done', 'cancelled']);

// ──────────────────────────────────────────────────
// Weekly schedules (#577)
// ──────────────────────────────────────────────────

it('lets the owner move weekly reminders to a chosen weekday', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-10-17');
    $user = User::factory()->create();
    $piggyBank = reminderWeekdayEndpointPiggyBank($user);

    actingAs($user)
        ->post("/en/piggy-banks/{$piggyBank->id}/reminder-day", ['reminder_weekday' => 1])
        ->assertRedirect("/en/piggy-banks/{$piggyBank->id}")
        ->assertSessionHas('success');

    // This week's Monday has passed, so the 18th stays; the rest move to their own Monday.
    expect(reminderDayEndpointDates($piggyBank))->toBe(['2026-10-18', '2026-10-19', '2026-10-26'])
        ->and($piggyBank->fresh()->reminder_weekday)->toBe(1)
        ->and($piggyBank->fresh()->reminder_day_of_month)->toBeNull();
});

it('sends the reminder on the new weekday and not on the old one', function () {
    app()->setLocale('en');
    Queue::fake();
    Carbon::setTestNow('2026-10-17');
    $user = User::factory()->create();
    $piggyBank = reminderWeekdayEndpointPiggyBank($user);
    $user->update(['notification_preferences' => json_encode([
        'email' => ['enabled' => true],
        'sms' => ['enabled' => false],
        'push' => ['enabled' => false],
    ])]);

    actingAs($user)
        ->post("/en/piggy-banks/{$piggyBank->id}/reminder-day", ['reminder_weekday' => 1])
        ->assertSessionHasNoErrors();

    // Sunday 25 October was the second saving's old date; nothing is due on it any more.
    Carbon::setTestNow('2026-10-25 12:00:00');
    $this->artisan('app:send-saving-reminders --force');
    Queue::assertNothingPushed();

    // Monday 19 October is its new date.
    Carbon::setTestNow('2026-10-19 12:00:00');
    $this->artisan('app:send-saving-reminders --force');
    Queue::assertPushed(SendSavingReminderJob::class, 1);

    $second = $piggyBank->scheduledSavings()->where('saving_number', 2)->first();
    expect($second->saving_date->toDateString())->toBe('2026-10-19')
        ->and(json_decode($second->notification_statuses, true)['email']['processing'])->toBeTrue();
});

it('rejects a missing or out of range weekday', function (mixed $weekday) {
    app()->setLocale('en');
    Carbon::setTestNow('2026-10-17');
    $user = User::factory()->create();
    $piggyBank = reminderWeekdayEndpointPiggyBank($user);

    actingAs($user)
        ->post("/en/piggy-banks/{$piggyBank->id}/reminder-day", ['reminder_weekday' => $weekday])
        ->assertSessionHasErrors(['reminder_weekday' => 'Please choose a day of the week.']);

    expect(reminderDayEndpointDates($piggyBank))->toBe(['2026-10-18', '2026-10-25', '2026-11-01'])
        ->and($piggyBank->fresh()->reminder_weekday)->toBeNull();
})->with([
    'missing' => null,
    'zero' => 0,
    'above 7' => 8,
    'not a number' => 'monday',
]);

it('refuses a weekday and a day of the month sent together', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-10-17');
    $user = User::factory()->create();
    $piggyBank = reminderWeekdayEndpointPiggyBank($user);

    actingAs($user)
        ->post("/en/piggy-banks/{$piggyBank->id}/reminder-day", ['reminder_weekday' => 1, 'reminder_day_of_month' => 5])
        ->assertSessionHasErrors('reminder_day_of_month');

    expect(reminderDayEndpointDates($piggyBank))->toBe(['2026-10-18', '2026-10-25', '2026-11-01']);
});

it('leaves a monthly piggy bank alone when sent a weekday', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-08-11');
    $user = User::factory()->create();
    $piggyBank = reminderDayEndpointPiggyBank($user);

    actingAs($user)
        ->post("/en/piggy-banks/{$piggyBank->id}/reminder-day", ['reminder_weekday' => 1])
        ->assertSessionHasErrors(['reminder_weekday' => 'You can only choose a reminder day on a weekly or monthly saving schedule.']);

    expect(reminderDayEndpointDates($piggyBank))->toBe(['2026-09-17', '2026-10-17', '2026-11-17'])
        ->and($piggyBank->fresh()->reminder_weekday)->toBeNull();
});

it('refuses a weekday on a daily or yearly schedule', function (string $frequency) {
    app()->setLocale('en');
    Carbon::setTestNow('2026-10-17');
    $user = User::factory()->create();
    $piggyBank = reminderWeekdayEndpointPiggyBank($user, ['selected_frequency' => $frequency]);

    actingAs($user)
        ->post("/en/piggy-banks/{$piggyBank->id}/reminder-day", ['reminder_weekday' => 1])
        ->assertSessionHasErrors(['reminder_weekday' => 'You can only choose a reminder day on a weekly or monthly saving schedule.']);

    expect(reminderDayEndpointDates($piggyBank))->toBe(['2026-10-18', '2026-10-25', '2026-11-01']);
})->with(['days', 'years']);

it('refuses a weekday on a classic piggy bank', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-10-17');
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = PiggyBank::factory()->classic()->create(['user_id' => $user->id, 'reminder_weekday' => 5]);

    actingAs($user)
        ->post("/en/piggy-banks/{$piggyBank->id}/reminder-day", ['reminder_weekday' => 1])
        ->assertSessionHasErrors(['reminder_weekday' => 'Classic piggy banks do not have a saving schedule.']);

    // The column also holds a classic savings reminder's weekday (#680); it stays as it was.
    expect($piggyBank->fresh()->reminder_weekday)->toBe(5);
});

// ──────────────────────────────────────────────────
// The panel on the show page
// ──────────────────────────────────────────────────

it('shows the reminder day panel on a monthly piggy bank', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-08-11');
    $user = User::factory()->create();
    $piggyBank = reminderDayEndpointPiggyBank($user);

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSee('Choose Your Reminder Day')
        ->assertSee('Reminder Day of the Month');
});

it('says in the panel that day 31 is the last day of every month (#826)', function (string $locale, string $segment, string $shortMonths, string $pick31, string $option31) {
    app()->setLocale($locale);
    Carbon::setTestNow('2026-08-11');
    $user = User::factory()->create();
    $piggyBank = reminderDayEndpointPiggyBank($user);

    actingAs($user)
        ->get("/{$locale}/{$segment}/{$piggyBank->id}")
        ->assertOk()
        ->assertSee($shortMonths)
        ->assertSee($pick31)
        ->assertSee('<option value="31" >', false)
        ->assertSee($option31);
})->with([
    ['en', 'piggy-banks', 'If a month is too short for your day, its last day is used.', 'Pick 31 for the last day of every month.', '31 (last day of the month)'],
    ['fr', 'mes-tirelires', 'Si un mois est trop court pour votre jour, son dernier jour est utilisé.', 'Choisissez 31 pour le dernier jour de chaque mois.', '31 (dernier jour du mois)'],
    ['tr', 'kumbaralarim', 'Seçtiğin gün bir ayda yoksa o ayın son günü kullanılır.', "Her ayın son günü için 31'i seç.", '31 (ayın son günü)'],
]);

it('hides the reminder day panel on daily and yearly piggy banks', function (string $frequency) {
    app()->setLocale('en');
    Carbon::setTestNow('2026-08-11');
    $user = User::factory()->create();
    $piggyBank = reminderDayEndpointPiggyBank($user, ['selected_frequency' => $frequency]);

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertDontSee('Choose Your Reminder Day');
})->with(['days', 'years']);

it('shows the weekday panel on a weekly piggy bank', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-10-17');
    $user = User::factory()->create();
    $piggyBank = reminderWeekdayEndpointPiggyBank($user);

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSee('Choose Your Reminder Day')
        ->assertSee('Reminder Day of the Week')
        ->assertSee('Each saving stays in its own week, from Monday to Sunday.')
        ->assertSee('name="reminder_weekday"', false)
        ->assertSeeInOrder(['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'])
        ->assertDontSee('Reminder Day of the Month')
        ->assertDontSee('If a month is too short for your day, its last day is used.')
        ->assertDontSee('31 (last day of the month)');
});

it('shows the weekday panel in the page language', function (string $locale, string $segment, string $label, string $monday) {
    app()->setLocale($locale);
    Carbon::setTestNow('2026-10-17');
    $user = User::factory()->create();
    $piggyBank = reminderWeekdayEndpointPiggyBank($user);

    actingAs($user)
        ->get("/{$locale}/{$segment}/{$piggyBank->id}")
        ->assertOk()
        ->assertSee($label)
        ->assertSee($monday);
})->with([
    ['tr', 'kumbaralarim', 'Haftanın Hatırlatma Günü', 'Pazartesi'],
    ['fr', 'mes-tirelires', 'Jour de rappel de la semaine', 'lundi'],
]);

it('preselects the weekday the weekly schedule already uses', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-10-17');
    $user = User::factory()->create();
    $piggyBank = reminderWeekdayEndpointPiggyBank($user);

    // The seeded schedule runs on Sundays and no weekday has been chosen yet.
    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertSee('<option value="7" selected>', false);

    $piggyBank->update(['reminder_weekday' => 3]);

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertSee('<option value="3" selected>', false);
});

it('opens the weekly form with the error after a refused weekday', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-10-17');
    $user = User::factory()->create();
    $piggyBank = reminderWeekdayEndpointPiggyBank($user);

    actingAs($user)
        ->from("/en/piggy-banks/{$piggyBank->id}")
        ->followingRedirects()
        ->post("/en/piggy-banks/{$piggyBank->id}/reminder-day", ['reminder_weekday' => 8])
        ->assertOk()
        ->assertSee('id="reminder-day-collapsible" class=" mt-4"', false)
        ->assertSee('Please choose a day of the week.');
});

it('preselects the day the schedule already uses', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-08-11');
    $user = User::factory()->create();
    $piggyBank = reminderDayEndpointPiggyBank($user);

    // The seeded schedule runs on the 17th and no day has been chosen yet.
    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertSee('<option value="17" selected>', false);

    $piggyBank->update(['reminder_day_of_month' => 4]);

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertSee('<option value="4" selected>', false);
});

it('returns 404 for a piggy bank that does not exist', function () {
    app()->setLocale('en');
    $user = User::factory()->create();

    actingAs($user)
        ->post('/en/piggy-banks/999999/reminder-day', ['reminder_day_of_month' => 25])
        ->assertNotFound();
});

// ──────────────────────────────────────────────────
// The weekday under each date in the schedule (#577)
// ──────────────────────────────────────────────────

it('shows the weekday under each saving date in the page language', function (string $locale, string $segment, string $date, string $weekday) {
    app()->setLocale($locale);
    Carbon::setTestNow('2026-10-17');
    $user = User::factory()->create();
    $piggyBank = reminderWeekdayEndpointPiggyBank($user);
    $piggyBank->scheduledSavings()->where('saving_number', 2)->update(['saving_date' => '2026-10-19']);

    $html = actingAs($user)->get("/{$locale}/{$segment}/{$piggyBank->id}")->assertOk()->getContent();

    expect($html)->toMatch('/'.preg_quote($date, '/').'\s*<span class="block text-xs text-gray-400">(<span[^>]*>[^<]*<\/span>)?'.preg_quote($weekday, '/').'<\/span>/u');
})->with([
    'english sunday' => ['en', 'piggy-banks', '18 October 2026', 'Sunday'],
    'english monday' => ['en', 'piggy-banks', '19 October 2026', 'Monday'],
    'turkish monday' => ['tr', 'kumbaralarim', '19 Ekim 2026', 'Pazartesi'],
    'french monday' => ['fr', 'mes-tirelires', '19 octobre 2026', 'lundi'],
]);

// ──────────────────────────────────────────────────
// Every-two-weeks schedules (#1092)
// ──────────────────────────────────────────────────

/**
 * An every-two-weeks piggy bank saving on Sundays from 18 October 2026. Run it with the
 * clock on Saturday 17 October.
 */
function reminderTwoWeeksEndpointPiggyBank(User $user): PiggyBank
{
    $piggyBank = reminderWeekdayEndpointPiggyBank($user, ['selected_frequency' => 'two_weeks']);

    foreach (['2026-10-18', '2026-11-01', '2026-11-15'] as $offset => $date) {
        $piggyBank->scheduledSavings()->where('saving_number', $offset + 1)->update(['saving_date' => $date]);
    }

    return $piggyBank;
}

it('lets the owner move every-two-weeks reminders to a chosen weekday', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-10-17');
    $user = User::factory()->create();
    $piggyBank = reminderTwoWeeksEndpointPiggyBank($user);

    actingAs($user)
        ->post("/en/piggy-banks/{$piggyBank->id}/reminder-day", ['reminder_weekday' => 1])
        ->assertRedirect("/en/piggy-banks/{$piggyBank->id}")
        ->assertSessionHas('success');

    // This week's Monday has passed, so the 18th stays; the rest move to their own Monday.
    expect(reminderDayEndpointDates($piggyBank))->toBe(['2026-10-18', '2026-10-26', '2026-11-09'])
        ->and($piggyBank->fresh()->reminder_weekday)->toBe(1)
        ->and($piggyBank->fresh()->reminder_day_of_month)->toBeNull();
});

it('shows the weekday panel on an every-two-weeks piggy bank, saying the new day starts from the next saving', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-10-17');
    $user = User::factory()->create();
    $piggyBank = reminderTwoWeeksEndpointPiggyBank($user);

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSee('Choose Your Reminder Day')
        ->assertSee('Reminder Day of the Week')
        ->assertSee('name="reminder_weekday"', false)
        ->assertSee('Each saving stays in its own week, from Monday to Sunday.')
        ->assertSee('the new day starts from the saving after it.')
        ->assertDontSee('the new day starts from next week.')
        ->assertDontSee('Reminder Day of the Month');
});

it('keeps the next-week sentence on a weekly piggy bank', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-10-17');
    $user = User::factory()->create();
    $piggyBank = reminderWeekdayEndpointPiggyBank($user);

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSee('the new day starts from next week.')
        ->assertDontSee('the new day starts from the saving after it.');
});

it('preselects the weekday an every-two-weeks schedule already uses', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-10-17');
    $user = User::factory()->create();
    $piggyBank = reminderTwoWeeksEndpointPiggyBank($user);

    // No stored weekday, so the panel opens on the first pending saving's Sunday
    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSee('<option value="7" selected>', false);
});

it('writes the every-two-weeks panel sentence in the page language', function (string $locale, string $sentence) {
    $translations = json_decode(file_get_contents(lang_path("{$locale}.json")), true);

    expect($translations['If the day you choose has already passed this week, your next saving keeps its current date and the new day starts from the saving after it.'])
        ->toBe($sentence);
})->with([
    'fr' => ['fr', "Si le jour que vous choisissez est déjà passé cette semaine, votre prochaine épargne conserve sa date actuelle et le nouveau jour s'applique à partir de l'épargne suivante."],
    'tr' => ['tr', 'Seçtiğin gün bu hafta çoktan geçtiyse, bir sonraki birikimin mevcut tarihinde kalır ve yeni gün ondan sonraki birikimden itibaren geçerli olur.'],
]);

it('sends a reminder on each saving date of an every-two-weeks plan and none on the week between', function () {
    app()->setLocale('en');
    Queue::fake();
    Carbon::setTestNow('2026-10-17');
    $user = User::factory()->create();
    $piggyBank = reminderTwoWeeksEndpointPiggyBank($user);
    $user->update(['notification_preferences' => json_encode([
        'email' => ['enabled' => true],
        'sms' => ['enabled' => false],
        'push' => ['enabled' => false],
    ])]);

    // Sunday 25 October is the off week between the savings of 18 October and 1 November.
    Carbon::setTestNow('2026-10-25 12:00:00');
    $this->artisan('app:send-saving-reminders --force');
    Queue::assertNothingPushed();

    Carbon::setTestNow('2026-11-01 12:00:00');
    $this->artisan('app:send-saving-reminders --force');
    Queue::assertPushed(SendSavingReminderJob::class, 1);

    Carbon::setTestNow('2026-11-15 12:00:00');
    $this->artisan('app:send-saving-reminders --force');
    Queue::assertPushed(SendSavingReminderJob::class, 2);
});
