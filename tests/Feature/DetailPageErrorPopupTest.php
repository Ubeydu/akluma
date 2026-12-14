<?php

use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Models\Vault;

use function Pest\Laravel\actingAs;

/*
 * The edit and reminder day forms sit far down both detail pages, so a refusal shown only
 * under its field is out of sight on a phone. Every refusal on those paths also goes to the
 * flash popup at the top of the screen (#594), while the field errors stay where they were.
 * The recalculation form was a third until "Change Your Plan" replaced it (#573): that form
 * shows a refusal beside its field without leaving the page, and no longer refuses an amount
 * at or above what is left.
 */

function errorPopupScheduledPiggyBank(User $user, array $attributes = []): PiggyBank
{
    $piggyBank = PiggyBank::factory()->for($user)->create(array_merge([
        'type' => 'scheduled',
        'currency' => 'USD',
        'status' => 'active',
        'selected_frequency' => 'months',
        'starting_amount' => null,
        'final_total' => 1000.00,
    ], $attributes));

    foreach ([1, 2, 3] as $number) {
        ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $number,
            'saving_date' => now()->addMonths($number)->toDateString(),
            'status' => 'pending',
            'amount' => 100.00,
            'archived' => false,
        ]);
    }

    return $piggyBank;
}

function errorPopupPiggyBank(User $user, string $type, array $attributes = []): PiggyBank
{
    if ($type === 'classic') {
        return PiggyBank::factory()->for($user)->classic()->create(array_merge(['currency' => 'USD'], $attributes));
    }

    return errorPopupScheduledPiggyBank($user, $attributes);
}

it('shows an edit validation error in the popup on both piggy bank types', function (string $type) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = errorPopupPiggyBank($user, $type);

    actingAs($user)
        ->from("/en/piggy-banks/$piggyBank->id")
        ->put("/en/piggy-banks/$piggyBank->id", [
            'name' => '',
            'details' => 'Kept',
            'vault_id' => null,
        ])
        ->assertRedirect("/en/piggy-banks/$piggyBank->id")
        ->assertSessionHas('error', __('validation.required', ['attribute' => 'name']))
        ->assertSessionHasErrors(['name'])
        ->assertSessionHasInput('details', 'Kept');
})->with(['classic', 'scheduled']);

it('shows the vault refusal on a done piggy bank in the popup', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $vault = Vault::factory()->for($user)->create();
    $piggyBank = errorPopupPiggyBank($user, 'scheduled', ['status' => 'done', 'vault_id' => null]);

    actingAs($user)
        ->put("/en/piggy-banks/$piggyBank->id", [
            'name' => $piggyBank->name,
            'details' => null,
            'vault_id' => $vault->id,
        ])
        ->assertSessionHasErrors(['vault_id'])
        ->assertSessionHas('error', __('vault_cant_connect_status', ['status' => strtolower(__('done'))]));
});

it('shows the locked target refusal in the popup', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->withTarget(500.00)->create([
        'currency' => 'USD',
        'status' => 'done',
    ]);

    actingAs($user)
        ->put("/en/piggy-banks/$piggyBank->id", [
            'name' => $piggyBank->name,
            'details' => null,
            'vault_id' => null,
            'classic_target' => '800',
        ])
        ->assertSessionHas('error', __('classic_target_locked_status'));
});

it('shows no error popup after a successful edit', function (string $type) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = errorPopupPiggyBank($user, $type);

    actingAs($user)
        ->put("/en/piggy-banks/$piggyBank->id", [
            'name' => 'Renamed',
            'details' => null,
            'vault_id' => null,
        ])
        ->assertSessionHasNoErrors()
        ->assertSessionMissing('error');
})->with(['classic', 'scheduled']);

it('saves details up to 5000 characters from the edit form, as creation allows', function (string $type) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = errorPopupPiggyBank($user, $type);
    $details = str_repeat('a', 5000);

    actingAs($user)
        ->put("/en/piggy-banks/$piggyBank->id", [
            'name' => $piggyBank->name,
            'details' => $details,
            'vault_id' => null,
        ])
        ->assertSessionHasNoErrors();

    expect($piggyBank->fresh()->details)->toBe($details);
})->with(['classic', 'scheduled']);

it('refuses details over 5000 characters from the edit form', function (string $type) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = errorPopupPiggyBank($user, $type, ['details' => 'Before']);

    actingAs($user)
        ->put("/en/piggy-banks/$piggyBank->id", [
            'name' => $piggyBank->name,
            'details' => str_repeat('a', 5001),
            'vault_id' => null,
        ])
        ->assertSessionHasErrors(['details'])
        ->assertSessionHas('error');

    expect($piggyBank->fresh()->details)->toBe('Before');
})->with(['classic', 'scheduled']);

it('caps the details textarea at 5000 characters on both detail pages', function (string $type) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = errorPopupPiggyBank($user, $type);

    $html = actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();

    expect(preg_match('/<textarea id="details"\s+name="details"\s+maxlength="5000"/', $html))->toBe(1);
})->with(['classic', 'scheduled']);

it('shows a reminder day refusal in the popup', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = errorPopupScheduledPiggyBank($user, ['selected_frequency' => 'weeks']);

    $response = actingAs($user)
        ->from("/en/piggy-banks/$piggyBank->id")
        ->post("/en/piggy-banks/$piggyBank->id/reminder-day", [
            'reminder_day_of_month' => 15,
        ])
        ->assertRedirect("/en/piggy-banks/$piggyBank->id")
        ->assertSessionHasErrors(['reminder_day_of_month']);

    $fieldError = session('errors')->first('reminder_day_of_month');

    $response->assertSessionHas('error', $fieldError);
});
