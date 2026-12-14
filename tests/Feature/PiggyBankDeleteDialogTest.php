<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\User;
use App\Models\Vault;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

/*
 * The delete section and its dialog on both detail pages (#839): the last block of the
 * card, shown to the owner only. The dialog warns about the balance only above zero, names
 * the vault only when the piggy bank is in one, mentions the saving schedule only for a
 * scheduled piggy bank, and always says the piggy bank stops counting in Statistics.
 */

function deleteDialogPage(User $user, PiggyBank $piggyBank, string $locale = 'en'): TestResponse
{
    $slug = ['en' => 'piggy-banks', 'tr' => 'kumbaralarim', 'fr' => 'mes-tirelires'][$locale];

    return actingAs($user)->get("/{$locale}/{$slug}/{$piggyBank->id}")->assertOk();
}

function piggyBankWithMoney(User $owner, string $type, string $amount, array $attributes = []): PiggyBank
{
    $piggyBank = PiggyBank::factory()->for($owner)->create(['type' => $type, 'currency' => 'EUR', ...$attributes]);

    PiggyBankTransaction::factory()->for($piggyBank)->create([
        'user_id' => $owner->id,
        'type' => 'manual_add',
        'amount' => $amount,
    ]);

    return $piggyBank;
}

it('shows the delete section to the owner in every status', function (string $type, string $status, string $sectionText) {
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->create(['type' => $type, 'status' => $status, 'name' => 'Holiday in Japan']);

    deleteDialogPage($owner, $piggyBank)
        ->assertSee('id="piggy-bank-delete"', false)
        ->assertSee('Delete piggy bank')
        ->assertSee($sectionText)
        ->assertSee('Delete "Holiday in Japan"?')
        ->assertSee('Type the name to confirm:')
        ->assertSee('name="confirm_name"', false)
        ->assertSee("action=\"http://localhost/en/piggy-banks/{$piggyBank->id}\"", false)
        ->assertSee('name="_method" value="DELETE"', false);
})->with([
    'scheduled active' => ['scheduled', 'active', 'This removes the piggy bank, its saving schedule and its history. You cannot undo this.'],
    'scheduled paused' => ['scheduled', 'paused', 'This removes the piggy bank, its saving schedule and its history. You cannot undo this.'],
    'scheduled done' => ['scheduled', 'done', 'This removes the piggy bank, its saving schedule and its history. You cannot undo this.'],
    'scheduled cancelled' => ['scheduled', 'cancelled', 'This removes the piggy bank, its saving schedule and its history. You cannot undo this.'],
    'classic active' => ['classic', 'active', 'This removes the piggy bank and its history. You cannot undo this.'],
    'classic done' => ['classic', 'done', 'This removes the piggy bank and its history. You cannot undo this.'],
    'classic cancelled' => ['classic', 'cancelled', 'This removes the piggy bank and its history. You cannot undo this.'],
]);

it('does not show the delete section to a member of a shared piggy bank', function () {
    $member = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for(User::factory())->classic()->sharedWith($member)->create();

    deleteDialogPage($member, $piggyBank)
        ->assertDontSee('id="piggy-bank-delete"', false)
        ->assertDontSee('Delete piggy bank')
        ->assertDontSee('name="confirm_name"', false);
});

it('puts the delete section last in the card', function (string $type, array $before) {
    $owner = User::factory()->create();
    // The reminder day block renders only for a weekly, two-weekly or monthly plan
    $piggyBank = PiggyBank::factory()->for($owner)->create([
        'type' => $type,
        'status' => 'active',
        'selected_frequency' => $type === 'scheduled' ? 'months' : null,
    ]);

    $html = deleteDialogPage($owner, $piggyBank)
        ->assertSeeInOrder([...$before, 'id="piggy-bank-delete"', 'window.piggyBankTranslations'], false)
        ->getContent();

    expect(substr_count($html, 'id="piggy-bank-delete"'))->toBe(1);
})->with([
    'scheduled' => ['scheduled', ['id="schedule-container"', 'id="recalculate-section"', 'id="reminder-day-section"']],
    'classic' => ['classic', ['id="money-section"', 'id="financial-summary-container"', 'Current Status']],
]);

it('warns about the balance only when it is above zero', function (string $type) {
    $owner = User::factory()->create();

    deleteDialogPage($owner, piggyBankWithMoney($owner, $type, '1200.00'))
        ->assertSee('id="piggy-bank-delete-balance"', false)
        ->assertSee('This piggy bank shows €1,200.00 saved. Deleting it removes that record too.');

    $empty = PiggyBank::factory()->for($owner)->create(['type' => $type, 'currency' => 'EUR']);

    $html = deleteDialogPage($owner, $empty)->getContent();

    expect($html)->toMatch('/id="piggy-bank-delete-balance"[^>]*><\/div>/')
        ->not->toContain('This piggy bank shows €');
})->with(['scheduled', 'classic']);

it('gives the dialog what it needs to bring the warning up to date when it opens', function (string $type, string $shownTotal) {
    $owner = User::factory()->create();
    $empty = PiggyBank::factory()->for($owner)->create(['type' => $type, 'currency' => 'EUR']);

    deleteDialogPage($owner, $empty)
        ->assertSee("balanceTemplate: 'This piggy bank shows :amount saved. Deleting it removes that record too.'", false)
        ->assertSee("zeroBalance: '€0.00'", false)
        ->assertSee('@click="refreshBalanceWarning(); showConfirmDelete = true;', false)
        ->assertSee('id="'.$shownTotal.'"', false)
        ->assertSee("getElementById('".$shownTotal."')", false);
})->with([
    'scheduled' => ['scheduled', 'money-card-total'],
    'classic' => ['classic', 'money-total'],
]);

it('names the vault only when the piggy bank is in one', function (string $type, string $withVault, string $withoutVault) {
    $owner = User::factory()->create();
    $vault = Vault::factory()->for($owner)->create(['name' => 'House']);

    deleteDialogPage($owner, PiggyBank::factory()->for($owner)->create(['type' => $type, 'vault_id' => $vault->id]))
        ->assertSee($withVault)
        ->assertDontSee($withoutVault);

    deleteDialogPage($owner, PiggyBank::factory()->for($owner)->create(['type' => $type]))
        ->assertSee($withoutVault)
        ->assertDontSee('it will leave the vault');
})->with([
    'scheduled' => [
        'scheduled',
        'Its saving schedule, reminders and history will be deleted, and it will leave the vault "House". You cannot undo this.',
        'Its saving schedule, reminders and history will be deleted. You cannot undo this.',
    ],
    'classic' => [
        'classic',
        'Its reminders and history will be deleted, and it will leave the vault "House". You cannot undo this.',
        'Its reminders and history will be deleted. You cannot undo this.',
    ],
]);

it('mentions the saving schedule only for a scheduled piggy bank', function () {
    $owner = User::factory()->create();

    deleteDialogPage($owner, PiggyBank::factory()->for($owner)->classic()->create())
        ->assertDontSee('its saving schedule and its history')
        ->assertDontSee('Its saving schedule, reminders and history');
});

it('always says the piggy bank stops counting in Statistics', function (string $type, string $status, bool $withMoney) {
    $owner = User::factory()->create();
    $piggyBank = $withMoney
        ? piggyBankWithMoney($owner, $type, '50.00', ['status' => $status])
        : PiggyBank::factory()->for($owner)->create(['type' => $type, 'status' => $status]);

    deleteDialogPage($owner, $piggyBank)->assertSee('It will also stop counting in your Statistics.');
})->with([
    'scheduled with money' => ['scheduled', 'active', true],
    'scheduled empty and cancelled' => ['scheduled', 'cancelled', false],
    'classic with money' => ['classic', 'done', true],
    'classic empty and cancelled' => ['classic', 'cancelled', false],
]);

it('starts with the dialog closed and the name field empty', function () {
    $owner = User::factory()->create();

    deleteDialogPage($owner, PiggyBank::factory()->for($owner)->create())
        ->assertSee('showConfirmDelete: false', false)
        ->assertDontSee('The name does not match.');
});

it('comes back with the dialog open and the error under the field after a refused name', function (string $type) {
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->create(['type' => $type, 'name' => 'Holiday in Japan']);

    actingAs($owner)
        ->followingRedirects()
        ->from("/en/piggy-banks/{$piggyBank->id}")
        ->delete("/en/piggy-banks/{$piggyBank->id}", ['confirm_name' => 'Holiday in'])
        ->assertOk()
        ->assertSee('showConfirmDelete: true', false)
        ->assertSee('The name does not match.')
        ->assertSee('Holiday in Japan');

    expect(PiggyBank::find($piggyBank->id))->not->toBeNull();
})->with(['scheduled', 'classic']);

it('shows the section and the dialog in the page language', function (string $locale, string $title, string $statistics) {
    $owner = User::factory()->create(['language' => $locale]);

    deleteDialogPage($owner, PiggyBank::factory()->for($owner)->create(), $locale)
        ->assertSee($title)
        ->assertSee($statistics);
})->with([
    'tr' => ['tr', 'Kumbarayı sil', 'Bu kumbaranın parası İstatistikler sayfanda da artık görünmeyecek.'],
    'fr' => ['fr', 'Supprimer la tirelire', 'Elle ne comptera plus non plus dans vos Statistiques.'],
]);

it('resolves every delete string in every locale, without an em dash', function (string $locale) {
    $keys = [
        'piggy_bank_delete_title',
        'piggy_bank_delete_text_scheduled',
        'piggy_bank_delete_text_classic',
        'piggy_bank_delete_dialog_title',
        'piggy_bank_delete_balance_warning',
        'piggy_bank_delete_consequence_scheduled',
        'piggy_bank_delete_consequence_scheduled_vault',
        'piggy_bank_delete_consequence_classic',
        'piggy_bank_delete_consequence_classic_vault',
        'piggy_bank_delete_statistics',
        'piggy_bank_delete_name_label',
        'piggy_bank_delete_confirm',
        'piggy_bank_delete_name_mismatch',
        'piggy_bank_deleted',
    ];

    foreach ($keys as $key) {
        expect(__($key, [], $locale))->not->toBe($key)
            ->not->toContain('—');
    }

    expect(__('piggy_bank_delete_dialog_title', ['name' => 'X'], $locale))->toContain('X')
        ->and(__('piggy_bank_delete_balance_warning', ['amount' => '€5'], $locale))->toContain('€5')
        ->and(__('piggy_bank_delete_consequence_scheduled_vault', ['vault' => 'House'], $locale))->toContain('House')
        ->and(__('piggy_bank_delete_consequence_classic_vault', ['vault' => 'House'], $locale))->toContain('House');
})->with(['en', 'tr', 'fr']);
