<?php

use App\Helpers\MoneyFormatHelper;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Models\Vault;
use Illuminate\Support\Str;

use function Pest\Laravel\actingAs;

/*
 * The settings card on both detail pages (#594): plain text and an Edit button at rest,
 * inputs with Save and Cancel when editing, modelled on the profile Income card. Assertions
 * anchor on fragments, never whole tags, because a dev-mode tool injects data-source into
 * rendered elements (dev-notes/testing-reference.md).
 */

function settingsCardPiggyBank(User $user, string $type, array $attributes = []): PiggyBank
{
    $factory = PiggyBank::factory()->for($user);

    return ($type === 'classic' ? $factory->classic() : $factory)->create(array_merge([
        'type' => $type,
        'status' => 'active',
        'currency' => 'USD',
        'name' => 'ZSA Voyager',
        'details' => 'Split keyboard',
    ], $attributes));
}

it('shows the settings as text with an Edit button at rest', function (string $type) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $vault = Vault::factory()->for($user)->create(['name' => 'Wise']);
    $piggyBank = settingsCardPiggyBank($user, $type, ['vault_id' => $vault->id]);

    $html = actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();

    expect($html)->toContain(__('piggy_bank_settings_title'))
        ->and($html)->toContain('editing: false')
        ->and(preg_match('/<dd[^>]*>ZSA Voyager<\/dd>/', $html))->toBe(1)
        ->and(preg_match('/<dd[^>]*>Split keyboard<\/dd>/', $html))->toBe(1)
        ->and(preg_match('/<dd[^>]*>\s*Wise\s*<\/dd>/', $html))->toBe(1)
        ->and($html)->not->toContain(__('Are you sure you want to cancel?'));
})->with(['classic', 'scheduled']);

it('says what is missing instead of leaving a blank', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = settingsCardPiggyBank($user, 'classic', ['details' => null, 'vault_id' => null]);

    actingAs($user)
        ->get("/en/piggy-banks/$piggyBank->id")
        ->assertOk()
        ->assertSee(__('piggy_bank_settings_no_details'))
        ->assertSee(__('piggy_bank_settings_no_target'))
        ->assertSee(__('piggy_bank_settings_no_vault'));
});

it('shows the target row on a classic piggy bank only', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $classic = settingsCardPiggyBank($user, 'classic', ['classic_target' => 534.50]);
    $scheduled = settingsCardPiggyBank($user, 'scheduled');

    actingAs($user)
        ->get("/en/piggy-banks/$classic->id")
        ->assertSee(MoneyFormatHelper::format(534.50, 'USD'));

    actingAs($user)
        ->get("/en/piggy-banks/$scheduled->id")
        ->assertDontSee('id="classic_target"', false)
        ->assertDontSee(__('piggy_bank_settings_no_target'));
});

it('opens the card by itself after a refused save', function (string $type) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = settingsCardPiggyBank($user, $type);

    actingAs($user)
        ->from("/en/piggy-banks/$piggyBank->id")
        ->put("/en/piggy-banks/$piggyBank->id", ['name' => '', 'details' => 'Kept', 'vault_id' => null])
        ->assertRedirect("/en/piggy-banks/$piggyBank->id");

    actingAs($user)
        ->get("/en/piggy-banks/$piggyBank->id")
        ->assertOk()
        ->assertSee('editing: true', false)
        ->assertSee('Kept');
})->with(['classic', 'scheduled']);

it('saves a done or cancelled piggy bank whose disabled vault select is not submitted, keeping the vault', function (string $type, string $status) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $vault = Vault::factory()->for($user)->create();
    $piggyBank = settingsCardPiggyBank($user, $type, ['status' => $status, 'vault_id' => $status === 'done' ? $vault->id : null]);

    actingAs($user)
        ->put("/en/piggy-banks/$piggyBank->id", ['name' => 'Renamed', 'details' => 'New details'])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $piggyBank->refresh();

    expect($piggyBank->name)->toBe('Renamed')
        ->and($piggyBank->details)->toBe('New details')
        ->and($piggyBank->vault_id)->toBe($status === 'done' ? $vault->id : null);
})->with(['classic', 'scheduled'])->with(['done', 'cancelled']);

it('renders the locked target and vault as disabled on a done piggy bank', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = settingsCardPiggyBank($user, 'classic', ['status' => 'done', 'classic_target' => 100.00]);

    $html = actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();

    expect(preg_match('/id="classic_target"[^>]*\sdisabled/s', $html))->toBe(1)
        ->and(preg_match('/id="vault_id"[^>]*\sdisabled/s', $html))->toBe(1);
});

/**
 * A scheduled piggy bank with three pending savings of 250, for the Goal row (#573).
 */
function settingsCardPlan(User $user, string $status = 'active'): PiggyBank
{
    $piggyBank = settingsCardPiggyBank($user, 'scheduled', [
        'status' => $status,
        'selected_frequency' => 'months',
        'starting_amount' => 0,
        'final_total' => 750,
    ]);

    foreach (range(1, 3) as $number) {
        ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $number,
            'amount' => 250,
            'saving_date' => now()->addMonths($number)->toDateString(),
        ]);
    }

    return $piggyBank;
}

it('shows the goal and the usual amount of an active scheduled piggy bank, with a link to Change Your Plan', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = settingsCardPlan($user);

    $html = actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();
    $row = Str::between($html, 'data-settings-goal', '</dl>');

    expect($html)->toMatch('/class="[^"]*bg-orange-50[^"]*"\s+data-settings-goal/')
        ->and($row)->toMatch('/<dt[^>]*>Goal<\/dt>/')
        ->and($row)->toContain('$750.00, with $250.00 per saving')
        ->and($row)->toMatch('/<a href="#recalculate-section"[^>]*@click\.prevent="\$dispatch\(\'replan-open\'\)"[^>]*>\s*Change your goal or amount/s')
        ->and($html)->toContain('@replan-open.window="openFromLink()"');
});

it('shows the goal a re-plan wrote, not the original one', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = settingsCardPlan($user);
    $piggyBank->update(['uptodate_final_total' => 900]);

    actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->assertOk()
        ->assertSee('$900.00, with $250.00 per saving');
});

it('names the range of the amounts when the pending savings differ before the last one', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = settingsCardPlan($user);
    $piggyBank->scheduledSavings()->where('saving_number', 1)->update(['amount' => 275]);

    $row = Str::between(actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent(), 'data-settings-goal', '</dl>');

    expect($row)->toContain('$750.00, with $250.00 to $275.00 per saving');
});

it('keeps one amount when only the last saving differs', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = settingsCardPlan($user);
    $piggyBank->scheduledSavings()->where('saving_number', 3)->update(['amount' => 100]);

    $row = Str::between(actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent(), 'data-settings-goal', '</dl>');

    expect($row)->toContain('$750.00, with $250.00 per saving')
        ->and($row)->not->toContain(' to $');
});

it('shows the Goal row without the link on a piggy bank that is not active', function (string $status) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = settingsCardPlan($user, $status);

    $html = actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();
    $row = Str::between($html, 'data-settings-goal', '</dl>');

    expect($row)->toContain('$750.00')
        ->and($row)->not->toContain('Change your goal or amount')
        ->and($row)->not->toContain('replan-open');
})->with(['paused', 'done', 'cancelled']);

it('keeps the amount per saving in the Goal row of a paused piggy bank, which can be resumed', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = settingsCardPlan($user, 'paused');

    $row = Str::between(actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent(), 'data-settings-goal', '</dl>');

    expect($row)->toContain('$750.00, with $250.00 per saving');
});

it('shows the goal alone in the Goal row of a finished piggy bank, whose planned savings are not coming', function (string $status) {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = settingsCardPlan($user, $status);

    $row = Str::between(actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent(), 'data-settings-goal', '</dl>');

    expect($row)->toContain('$750.00')
        ->and($row)->not->toContain('per saving')
        ->and($row)->not->toContain('$250.00');
})->with(['done', 'cancelled']);

it('shows the goal alone when no saving is pending', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = settingsCardPlan($user, 'done');
    $piggyBank->scheduledSavings()->update(['status' => 'saved']);

    $row = Str::between(actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent(), 'data-settings-goal', '</dl>');

    expect($row)->toMatch('/>\s*\$750\.00\s*</')
        ->and($row)->not->toContain('per saving');
});

it('shows no Goal row on a classic piggy bank', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = settingsCardPiggyBank($user, 'classic', ['classic_target' => 534.50]);

    actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->assertOk()
        ->assertDontSee('data-settings-goal', false)
        ->assertDontSee('Change your goal or amount');
});

it('keeps the Goal row out of the edit form', function () {
    app()->setLocale('en');
    $user = User::factory()->create();
    $piggyBank = settingsCardPlan($user);

    $html = actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();
    $form = Str::between($html, 'x-ref="settingsForm"', '</form>');

    expect($form)->not->toContain('data-settings-goal')
        ->and($form)->not->toContain('uptodate_final_total');
});
