<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\ScheduledSaving;
use App\Models\User;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/**
 * Guards #607: every timestamp on the piggy bank detail pages renders in the
 * user's timezone, not the stored UTC value.
 *
 * Europe/Istanbul is UTC+3 all year, so each UTC fixture has exactly one correct
 * local rendering. The negative assertions check the raw UTC time is gone and
 * the seconds are no longer printed.
 */
function istanbulUserWithClassicPiggyBank(): array
{
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);

    $piggyBank = PiggyBank::factory()->for($user)->classic()->create([
        'created_at' => '2026-09-21 11:14:37',
        'updated_at' => '2026-09-22 06:00:00',
    ]);

    PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'user_id' => $user->id,
        'type' => 'manual_add',
        'amount' => 10.00,
        'created_at' => '2026-09-22 05:53:00',
    ]);

    return [$user, $piggyBank];
}

it('renders classic page timestamps in the user timezone without seconds', function () {
    app()->setLocale('en');
    [$user, $piggyBank] = istanbulUserWithClassicPiggyBank();

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSee('22 Sep 2026, 08:53')
        ->assertDontSee('22 Sep 2026, 05:53')
        ->assertSee('21 September 2026 14:14')
        ->assertSee('22 September 2026 09:00')
        ->assertDontSee('21 September 2026 11:14')
        ->assertDontSee('14:14:37');
});

it('renders the classic financial summary refresh in the user timezone', function () {
    app()->setLocale('en');
    [$user, $piggyBank] = istanbulUserWithClassicPiggyBank();

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}/financial-summary")
        ->assertOk()
        ->assertSee('22 Sep 2026, 08:53')
        ->assertDontSee('22 Sep 2026, 05:53')
        ->assertSee('21 September 2026 14:14')
        ->assertSee('22 September 2026 09:00');
});

it('renders scheduled page timestamps in the user timezone without seconds', function () {
    app()->setLocale('en');
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = PiggyBank::factory()->for($user)->create([
        'type' => 'scheduled',
        'status' => 'active',
        'selected_frequency' => 'months',
        'created_at' => '2026-09-21 11:14:37',
        'updated_at' => '2026-09-22 06:00:00',
    ]);

    ScheduledSaving::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => 1,
        'saving_date' => '2026-10-21',
        'status' => 'pending',
        'amount' => 100.00,
        'archived' => false,
    ]);

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSee('21 September 2026 14:14')
        ->assertSee('22 September 2026 09:00')
        ->assertDontSee('21 September 2026 11:14')
        ->assertDontSee('14:14:37');
});

it('falls back to UTC when the stored timezone is an empty string', function () {
    app()->setLocale('en');
    [$user, $piggyBank] = istanbulUserWithClassicPiggyBank();

    User::query()->whereKey($user->id)->update(['timezone' => '']);

    actingAs($user->fresh())
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSee('22 Sep 2026, 05:53')
        ->assertSee('21 September 2026 11:14');
});

/**
 * 22:30 UTC on 21 September is 01:30 on 22 September in Istanbul, so a
 * date-only render that skips the conversion shows the previous day.
 */
function istanbulUserWithDoneScheduledPiggyBank(): array
{
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = PiggyBank::factory()->for($user)->done()->create([
        'type' => 'scheduled',
        'selected_frequency' => 'months',
        'created_at' => '2026-09-01 10:00:00',
        'updated_at' => '2026-09-01 10:00:00',
        'actual_completed_at' => '2026-09-21 22:30:00',
    ]);

    ScheduledSaving::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => 1,
        'saving_date' => '2026-10-21',
        'status' => 'saved',
        'amount' => 100.00,
        'archived' => false,
    ]);

    return [$user, $piggyBank];
}

it('renders the card creation date on the local day', function () {
    app()->setLocale('en');
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    PiggyBank::factory()->for($user)->classic()->create([
        'created_at' => '2026-09-21 22:30:00',
    ]);

    actingAs($user)
        ->get('/en/piggy-banks')
        ->assertOk()
        ->assertSee('22 Sep 2026')
        ->assertDontSee('21 Sep 2026');
});

it('renders the card completion date on the local day', function () {
    app()->setLocale('en');
    [$user] = istanbulUserWithDoneScheduledPiggyBank();

    actingAs($user)
        ->get('/en/piggy-banks')
        ->assertOk()
        ->assertSee('22 September 2026')
        ->assertDontSee('21 September 2026');
});

it('renders the scheduled summary completion date on the local day', function () {
    app()->setLocale('en');
    [$user, $piggyBank] = istanbulUserWithDoneScheduledPiggyBank();

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}/financial-summary")
        ->assertOk()
        ->assertSee('Actual Completion Date')
        ->assertSee('22 September 2026')
        ->assertDontSee('21 September 2026');
});

it('renders the classic summary completion date on the local day', function () {
    app()->setLocale('en');
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = PiggyBank::factory()->for($user)->classic()->done()->create([
        'created_at' => '2026-09-01 10:00:00',
        'updated_at' => '2026-09-01 10:00:00',
        'actual_completed_at' => '2026-09-21 22:30:00',
    ]);

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}/financial-summary")
        ->assertOk()
        ->assertSee('Actual Completion Date')
        ->assertSee('22 September 2026')
        ->assertDontSee('21 September 2026');
});

/**
 * The updated_at label names what the timestamp covers: money movements never
 * change it, so "Updated At" read as a last-activity time it is not. Literal
 * strings per locale, so a missing translation fails instead of falling back.
 */
it('labels updated_at as a settings change on both detail pages', function (string $path, string $label, string $oldLabel) {
    $user = User::factory()->create();
    $classic = PiggyBank::factory()->for($user)->classic()->create();
    $scheduled = PiggyBank::factory()->for($user)->create([
        'type' => 'scheduled',
        'status' => 'active',
        'selected_frequency' => 'months',
    ]);

    ScheduledSaving::factory()->create([
        'piggy_bank_id' => $scheduled->id,
        'saving_number' => 1,
        'saving_date' => '2026-10-21',
        'status' => 'pending',
        'amount' => 100.00,
        'archived' => false,
    ]);

    foreach ([$classic, $scheduled] as $piggyBank) {
        actingAs($user)
            ->get("{$path}/{$piggyBank->id}")
            ->assertOk()
            ->assertSee($label)
            ->assertDontSee($oldLabel);
    }
})->with([
    'en' => ['/en/piggy-banks', 'Settings last changed', 'Updated At'],
    'tr' => ['/tr/kumbaralarim', 'Ayarlarda son değişiklik', 'Güncellenme Zamanı'],
    'fr' => ['/fr/mes-tirelires', 'Paramètres modifiés le', 'Mis à jour le'],
]);

/**
 * The card and the scheduled summary pick their date row by status: a done
 * piggy bank shows when it finished, a paused one shows its plan without
 * promising it, and a running one shows when it is expected to finish.
 */
function scheduledPiggyBankWithLastSaving(User $user, string $status, array $attributes = []): PiggyBank
{
    $piggyBank = PiggyBank::factory()->for($user)->create(array_merge([
        'type' => 'scheduled',
        'status' => $status,
        'selected_frequency' => 'months',
    ], $attributes));

    ScheduledSaving::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => 1,
        'saving_date' => '2026-10-21',
        'status' => $status === 'done' ? 'saved' : 'pending',
        'amount' => 100.00,
        'archived' => false,
    ]);

    return $piggyBank;
}

it('shows the completion date for a piggy bank finished on plan', function () {
    app()->setLocale('en');
    $user = User::factory()->create(['timezone' => 'UTC']);
    $piggyBank = scheduledPiggyBankWithLastSaving($user, 'done', [
        'actual_completed_at' => '2026-10-21 10:00:00',
    ]);

    actingAs($user)
        ->get('/en/piggy-banks')
        ->assertOk()
        ->assertSee('Actual Completion Date')
        ->assertSee('21 October 2026')
        ->assertDontSee('Date you will reach your goal');

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}/financial-summary")
        ->assertOk()
        ->assertSee('Actual Completion Date')
        ->assertSee('21 October 2026')
        ->assertDontSee('Date you will reach your goal');
});

it('labels a paused piggy bank date as planned on the card and the detail page', function (string $path, string $planned, string $promise) {
    $user = User::factory()->create();
    $piggyBank = scheduledPiggyBankWithLastSaving($user, 'paused');

    actingAs($user)
        ->get($path)
        ->assertOk()
        ->assertSee($planned)
        ->assertDontSee($promise);

    actingAs($user)
        ->get("{$path}/{$piggyBank->id}")
        ->assertOk()
        ->assertSee($planned)
        ->assertDontSee($promise);
})->with([
    'en' => ['/en/piggy-banks', 'Planned date to reach your goal', 'Date you will reach your goal'],
    'tr' => ['/tr/kumbaralarim', 'Hedefine ulaşmayı planladığın tarih', 'Hedefine ulaşacağın tarih'],
    'fr' => ['/fr/mes-tirelires', "Date prévue pour atteindre l'objectif", "Date d'atteinte de l'objectif d'épargne"],
]);

it('keeps the expected date label for an active piggy bank', function () {
    app()->setLocale('en');
    Carbon::setTestNow('2026-10-08 12:00:00');
    $user = User::factory()->create();
    $piggyBank = scheduledPiggyBankWithLastSaving($user, 'active');

    actingAs($user)
        ->get('/en/piggy-banks')
        ->assertOk()
        ->assertSee('Date you will reach your goal')
        ->assertDontSee('Planned date to reach your goal');

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}")
        ->assertOk()
        ->assertSee('Date you will reach your goal')
        ->assertDontSee('Planned date to reach your goal');
});

/**
 * cancelled_at is written once, when the user cancels. Piggy banks cancelled
 * before the column existed have none and show no date row at all, rather
 * than the planned date of a goal that will never be reached.
 */
it('records when a piggy bank is cancelled', function () {
    $this->travelTo('2026-09-22 08:15:00');
    $user = User::factory()->create();
    $piggyBank = scheduledPiggyBankWithLastSaving($user, 'active');

    actingAs($user)
        ->patchJson("/en/piggy-banks/{$piggyBank->id}/update-status-cancelled", ['status' => 'cancelled'])
        ->assertSuccessful();

    expect($piggyBank->fresh()->cancelled_at?->toDateTimeString())->toBe('2026-09-22 08:15:00');
});

it('keeps the first cancellation date when cancelling again is refused', function () {
    $user = User::factory()->create();
    $piggyBank = scheduledPiggyBankWithLastSaving($user, 'cancelled', [
        'cancelled_at' => '2026-09-01 10:00:00',
    ]);

    actingAs($user)
        ->patchJson("/en/piggy-banks/{$piggyBank->id}/update-status-cancelled", ['status' => 'cancelled'])
        ->assertStatus(400);

    expect($piggyBank->fresh()->cancelled_at->toDateTimeString())->toBe('2026-09-01 10:00:00');
});

it('shows the cancellation date on the local day on the card and the detail page', function () {
    app()->setLocale('en');
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = scheduledPiggyBankWithLastSaving($user, 'cancelled', [
        'created_at' => '2026-09-01 10:00:00',
        'updated_at' => '2026-09-01 10:00:00',
        'cancelled_at' => '2026-09-21 22:30:00',
    ]);

    actingAs($user)
        ->get('/en/piggy-banks')
        ->assertOk()
        ->assertSee('Cancelled on')
        ->assertSee('22 September 2026')
        ->assertDontSee('21 September 2026')
        ->assertDontSee('Date you will reach your goal');

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}/financial-summary")
        ->assertOk()
        ->assertSee('Cancelled on')
        ->assertSee('22 September 2026')
        ->assertDontSee('21 September 2026')
        ->assertDontSee('Date you will reach your goal');
});

it('shows no date row for a piggy bank cancelled before the date was recorded', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = scheduledPiggyBankWithLastSaving($user, 'cancelled');

    actingAs($user)
        ->get('/en/piggy-banks')
        ->assertOk()
        ->assertDontSee('Cancelled on')
        ->assertDontSee('Date you will reach your goal')
        ->assertDontSee('21 October 2026');

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}/financial-summary")
        ->assertOk()
        ->assertDontSee('Cancelled on')
        ->assertDontSee('Date you will reach your goal');
});

it('shows the cancellation date on the classic detail page', function () {
    app()->setLocale('en');
    $user = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $piggyBank = PiggyBank::factory()->for($user)->classic()->cancelled()->create([
        'created_at' => '2026-09-01 10:00:00',
        'updated_at' => '2026-09-01 10:00:00',
        'cancelled_at' => '2026-09-21 22:30:00',
    ]);

    actingAs($user)
        ->get("/en/piggy-banks/{$piggyBank->id}/financial-summary")
        ->assertOk()
        ->assertSee('Cancelled on')
        ->assertSee('22 September 2026');
});

it('labels the cancellation date in every locale', function (string $path, string $label) {
    $user = User::factory()->create();
    $piggyBank = scheduledPiggyBankWithLastSaving($user, 'cancelled', [
        'cancelled_at' => '2026-09-21 10:00:00',
    ]);

    actingAs($user)->get($path)->assertOk()->assertSee($label);
    actingAs($user)->get("{$path}/{$piggyBank->id}")->assertOk()->assertSee($label);
})->with([
    'en' => ['/en/piggy-banks', 'Cancelled on'],
    'tr' => ['/tr/kumbaralarim', 'İptal tarihi'],
    'fr' => ['/fr/mes-tirelires', 'Annulée le'],
]);
