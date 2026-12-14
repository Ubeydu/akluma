<?php

use App\Models\PiggyBank;
use App\Models\User;
use App\Models\Vault;

use function Pest\Laravel\actingAs;

/*
 * A shared piggy bank cannot be in a vault (#576): its money sits in different people's
 * accounts. The settings form locks the select and says why, the update refuses a vault,
 * and the vault page neither offers nor connects a shared piggy bank. The lock follows
 * shared_at, so it stays after every member has left.
 */

beforeEach(fn () => app()->setLocale('en'));

function vaultLockSetup(): array
{
    $owner = User::factory()->create();
    $vault = Vault::factory()->for($owner)->create(['name' => 'Bank account']);
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith(User::factory()->create())->create(['name' => 'Rome trip']);

    return [$owner, $vault, $piggyBank];
}

it('locks the vault select with the reason, and says so at rest', function () {
    [$owner, , $piggyBank] = vaultLockSetup();

    $html = actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();

    expect($html)->toContain('data-vault-locked-by-share')
        ->toContain(e(__('share_vault_locked')))
        ->toContain(e(__('share_vault_rest')))
        ->toMatch('/<select id="vault_id"[^>]*disabled/');
});

it('leaves the vault select open on a piggy bank nobody joined', function () {
    $owner = User::factory()->create();
    Vault::factory()->for($owner)->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->create();

    $html = actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->getContent();

    expect($html)->not->toContain('data-vault-locked-by-share')
        ->not->toMatch('/<select id="vault_id"[^>]*disabled/');
});

it('refuses a vault on a shared piggy bank, even after everyone left', function (bool $everyoneLeft) {
    [$owner, $vault, $piggyBank] = vaultLockSetup();

    if ($everyoneLeft) {
        $piggyBank->members()->detach();
    }

    actingAs($owner)
        ->put("/en/piggy-banks/$piggyBank->id", ['name' => 'Rome trip', 'details' => null, 'vault_id' => $vault->id])
        ->assertSessionHasErrors('vault_id');

    expect($piggyBank->fresh()->vault_id)->toBeNull();
})->with(['members still in' => false, 'everyone left' => true]);

it('still saves the other settings of a shared piggy bank when the vault is left alone', function () {
    [$owner, , $piggyBank] = vaultLockSetup();

    actingAs($owner)
        ->put("/en/piggy-banks/$piggyBank->id", ['name' => 'Rome in May', 'details' => null])
        ->assertSessionHasNoErrors();

    expect($piggyBank->fresh()->name)->toBe('Rome in May');
});

it('does not offer a shared piggy bank on the vault page', function () {
    [$owner, $vault] = vaultLockSetup();
    PiggyBank::factory()->for($owner)->classic()->create(['name' => 'New laptop']);

    actingAs($owner)->get("/en/vaults/$vault->id")
        ->assertOk()
        ->assertSee('New laptop')
        ->assertDontSee('Rome trip');
});

it('refuses to connect a shared piggy bank from the vault page', function () {
    [$owner, $vault, $piggyBank] = vaultLockSetup();

    actingAs($owner)
        ->post(localizedRoute('localized.vaults.connect-piggy-bank', ['vault_id' => $vault->id]), ['piggy_bank_id' => $piggyBank->id])
        ->assertSessionHas('error', __('share_vault_locked'));

    expect($piggyBank->fresh()->vault_id)->toBeNull();
});
