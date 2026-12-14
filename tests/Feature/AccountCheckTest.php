<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Models\Vault;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

/*
 * Match my bank (#1024): the saver types the real account balance, and the check works out
 * the difference with what Akluma holds and hands it to the receiving piggy bank's page.
 * The check itself never writes to the ledger. Helper names are prefixed because Pest loads
 * every test file into one global scope.
 */

function accountCheckPiggyBank(User $owner, string $balance, array $attributes = [], string $type = 'classic'): PiggyBank
{
    $factory = PiggyBank::factory();

    if ($type === 'classic') {
        $factory = $factory->classic();
    }

    $piggyBank = $factory->create($attributes + [
        'user_id' => $owner->id,
        'type' => $type,
        'status' => 'active',
        'currency' => 'EUR',
        'starting_amount' => 0,
        'final_total' => $type === 'classic' ? 0 : 100000,
    ]);

    if ((float) $balance !== 0.0) {
        $piggyBank->transactions()->create(['user_id' => $owner->id, 'type' => 'manual_add', 'amount' => $balance]);
    }

    return $piggyBank;
}

function accountCheckVault(User $owner): Vault
{
    return Vault::factory()->create(['user_id' => $owner->id]);
}

function accountCheckPost(User $user, PiggyBank $piggyBank, string $balance): TestResponse
{
    return actingAs($user)
        ->from("/en/piggy-banks/$piggyBank->id")
        ->post('/en/account-check', ['piggy_bank_id' => $piggyBank->id, 'balance' => $balance]);
}

beforeEach(function () {
    config()->set('features.premium_enforced', true);
    $this->owner = User::factory()->withPremium()->create(['language' => 'en']);
});

it('hands a higher figure to the piggy bank page as an add of the difference', function () {
    $piggyBank = accountCheckPiggyBank($this->owner, '14200.00', type: 'scheduled');

    accountCheckPost($this->owner, $piggyBank, '15150.06')
        ->assertRedirect("/en/piggy-banks/$piggyBank->id")
        ->assertSessionHas('account_check', [
            'piggy_bank_id' => $piggyBank->id,
            'type' => 'manual_add',
            'amount' => '950.06',
            'compared_total' => '14200.00',
            'balance' => '15150.06',
            'vault_id' => null,
        ]);

    expect(PiggyBankTransaction::count())->toBe(1);
});

it('hands a lower figure to the piggy bank page as a take out of the difference', function () {
    $piggyBank = accountCheckPiggyBank($this->owner, '480.30');

    accountCheckPost($this->owner, $piggyBank, '300')
        ->assertRedirect("/en/piggy-banks/$piggyBank->id")
        ->assertSessionHas('account_check', fn (array $check): bool => $check['type'] === 'manual_withdraw'
            && $check['amount'] === '180.30'
            && $check['compared_total'] === '480.30'
            && $check['balance'] === '300.00');

    expect(PiggyBankTransaction::count())->toBe(1);
});

it('never puts the account balance in a URL', function () {
    $piggyBank = accountCheckPiggyBank($this->owner, '480.30');

    $location = accountCheckPost($this->owner, $piggyBank, '300')->headers->get('Location');

    expect($location)->not->toContain('300')->not->toContain('?');
});

it('says the two match and hands nothing over when the figure equals the total', function (string $typed) {
    $piggyBank = accountCheckPiggyBank($this->owner, '14200.00');

    accountCheckPost($this->owner, $piggyBank, $typed)
        ->assertRedirect("/en/piggy-banks/$piggyBank->id")
        ->assertSessionHas('success', 'All matched. Your bank account and Akluma both show €14,200.00. Nothing to change.')
        ->assertSessionMissing('account_check');

    expect(PiggyBankTransaction::count())->toBe(1);
})->with(['14200', '14200.0', '14200.00']);

it('accepts a balance of zero on an empty piggy bank as a match', function () {
    $piggyBank = accountCheckPiggyBank($this->owner, '0');

    accountCheckPost($this->owner, $piggyBank, '0')
        ->assertSessionHas('success')
        ->assertSessionMissing('account_check');
});

it('compares with the vault total, counting paused and done piggy banks and leaving out other currencies and cancelled ones', function () {
    $vault = accountCheckVault($this->owner);
    $receiving = accountCheckPiggyBank($this->owner, '14200.10', ['vault_id' => $vault->id], 'scheduled');
    accountCheckPiggyBank($this->owner, '0.20', ['vault_id' => $vault->id, 'status' => 'paused'], 'scheduled');
    accountCheckPiggyBank($this->owner, '500.03', ['vault_id' => $vault->id, 'status' => 'done']);
    accountCheckPiggyBank($this->owner, '77.00', ['vault_id' => $vault->id, 'currency' => 'USD']);
    accountCheckPiggyBank($this->owner, '33.00', ['vault_id' => $vault->id, 'status' => 'cancelled']);
    accountCheckPiggyBank($this->owner, '900.00');

    accountCheckPost($this->owner, $receiving, '15650.39')
        ->assertSessionHas('account_check', fn (array $check): bool => $check['compared_total'] === '14700.33'
            && $check['amount'] === '950.06'
            && $check['type'] === 'manual_add'
            && $check['vault_id'] === $vault->id);
});

it('keeps the cents of a vault total that a float sum would drop', function () {
    $vault = accountCheckVault($this->owner);
    $receiving = accountCheckPiggyBank($this->owner, '14200.10', ['vault_id' => $vault->id]);
    accountCheckPiggyBank($this->owner, '0.20', ['vault_id' => $vault->id]);
    accountCheckPiggyBank($this->owner, '500.03', ['vault_id' => $vault->id]);

    accountCheckPost($this->owner, $receiving, '14700.33')
        ->assertSessionHas('success', 'All matched. Your bank account and Akluma both show €14,700.33. Nothing to change.')
        ->assertSessionMissing('account_check');
});

it('refuses a take out larger than the receiving piggy bank holds and names its balance', function () {
    $vault = accountCheckVault($this->owner);
    accountCheckPiggyBank($this->owner, '14200.00', ['vault_id' => $vault->id], 'scheduled');
    $empty = accountCheckPiggyBank($this->owner, '0', ['vault_id' => $vault->id, 'name' => 'extra euros']);

    accountCheckPost($this->owner, $empty, '14019.70')
        ->assertRedirect("/en/piggy-banks/$empty->id")
        ->assertSessionHasErrorsIn('accountCheck', [
            'balance' => 'Your bank account has €180.30 less than the vault (€14,200.00). extra euros holds only €0.00. Pick another piggy bank.',
        ])
        ->assertSessionHasInput('balance', '14019.70')
        ->assertSessionMissing('account_check');
});

it('says so when no piggy bank of the vault holds enough, counting money in a paused one', function () {
    $vault = accountCheckVault($this->owner);
    $jar = accountCheckPiggyBank($this->owner, '60.00', ['vault_id' => $vault->id]);
    $fund = accountCheckPiggyBank($this->owner, '650.00', ['vault_id' => $vault->id], 'scheduled');
    accountCheckPiggyBank($this->owner, '5000.00', ['vault_id' => $vault->id, 'status' => 'paused'], 'scheduled');

    $message = 'Your bank account has €5,670.00 less than the vault (€5,710.00). No piggy bank here holds that much. Take money out of one piggy bank yourself, then check again.';

    foreach ([$jar, $fund] as $picked) {
        accountCheckPost($this->owner, $picked, '40')
            ->assertSessionHasErrorsIn('accountCheck', ['balance' => $message])
            ->assertSessionMissing('account_check');
    }
});

it('allows a take out of exactly what the receiving piggy bank holds', function () {
    $piggyBank = accountCheckPiggyBank($this->owner, '480.30');

    accountCheckPost($this->owner, $piggyBank, '0')
        ->assertSessionHas('account_check', fn (array $check): bool => $check['type'] === 'manual_withdraw' && $check['amount'] === '480.30');
});

it('refuses a balance the money form would refuse', function (string $currency, string $typed) {
    $piggyBank = accountCheckPiggyBank($this->owner, '100', ['currency' => $currency]);

    accountCheckPost($this->owner, $piggyBank, $typed)
        ->assertRedirect("/en/piggy-banks/$piggyBank->id")
        ->assertSessionHasErrorsIn('accountCheck', ['balance'])
        ->assertSessionMissing('account_check');
})->with([
    'empty' => ['EUR', ''],
    'three decimals' => ['EUR', '10.555'],
    'grouped' => ['EUR', '15,150.06'],
    'negative' => ['EUR', '-5'],
    'decimals on a whole-unit currency' => ['SEK', '31500.50'],
]);

it('takes a whole figure in a whole-unit currency and hands over a whole amount', function () {
    $piggyBank = accountCheckPiggyBank($this->owner, '25400', ['currency' => 'SEK']);

    accountCheckPost($this->owner, $piggyBank, '31500')
        ->assertSessionHas('account_check', fn (array $check): bool => $check['amount'] === '6100'
            && $check['compared_total'] === '25400'
            && $check['balance'] === '31500');
});

it('refuses a user without Premium while Premium is on sale', function () {
    $owner = User::factory()->create(['language' => 'en']);
    $piggyBank = accountCheckPiggyBank($owner, '480.30');

    accountCheckPost($owner, $piggyBank, '300')
        ->assertRedirect("/en/piggy-banks/$piggyBank->id")
        ->assertSessionHas('error', '"Match my bank" is a Premium feature.')
        ->assertSessionMissing('account_check');
});

it('refuses nobody for Premium while the switch is off', function () {
    config()->set('features.premium_enforced', false);
    $owner = User::factory()->create(['language' => 'en']);
    $piggyBank = accountCheckPiggyBank($owner, '480.30');

    accountCheckPost($owner, $piggyBank, '300')->assertSessionHas('account_check');
});

it('refuses anyone but the owner', function () {
    $piggyBank = accountCheckPiggyBank($this->owner, '480.30');
    $stranger = User::factory()->withPremium()->create();

    accountCheckPost($stranger, $piggyBank, '300')->assertForbidden();
});

it('refuses a shared piggy bank, for its owner and for a member', function () {
    $member = User::factory()->withPremium()->create();
    $piggyBank = PiggyBank::factory()->classic()->sharedWith($member)->create(['user_id' => $this->owner->id, 'currency' => 'EUR']);

    accountCheckPost($this->owner, $piggyBank, '300')->assertForbidden();
    accountCheckPost($member, $piggyBank, '300')->assertForbidden();
});

it('refuses a piggy bank that cannot take money', function (string $type, string $status) {
    $piggyBank = accountCheckPiggyBank($this->owner, '480.30', ['status' => $status], $type);

    accountCheckPost($this->owner, $piggyBank, '300')
        ->assertRedirect("/en/piggy-banks/$piggyBank->id")
        ->assertSessionHas('error')
        ->assertSessionMissing('account_check');
})->with([
    'paused scheduled' => ['scheduled', 'paused'],
    'done scheduled' => ['scheduled', 'done'],
    'done classic' => ['classic', 'done'],
    'cancelled classic' => ['classic', 'cancelled'],
]);

it('asks for a piggy bank', function () {
    actingAs($this->owner)
        ->from('/en/vaults/1')
        ->post('/en/account-check', ['balance' => '300'])
        ->assertRedirect('/en/vaults/1')
        ->assertSessionHasErrorsIn('accountCheck', ['piggy_bank_id']);
});

it('sends a guest to log in', function () {
    $piggyBank = accountCheckPiggyBank($this->owner, '480.30');

    $this->post('/en/account-check', ['piggy_bank_id' => $piggyBank->id, 'balance' => '300'])
        ->assertRedirect();

    expect(session('account_check'))->toBeNull();
});

/*
 * The save guard (#1024): the hand-off sends the total it compared with, and the save
 * refuses, writing nothing, when that total changed between the check and the confirm.
 */

function accountCheckSave(User $user, PiggyBank $piggyBank, array $body): TestResponse
{
    return actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/en/piggy-banks/$piggyBank->id/add-remove-money", $body);
}

it('saves a checked move while the compared total is unchanged', function (string $type, string $amount) {
    $vault = accountCheckVault($this->owner);
    $piggyBank = accountCheckPiggyBank($this->owner, '480.30', ['vault_id' => $vault->id]);
    accountCheckPiggyBank($this->owner, '20.00', ['vault_id' => $vault->id]);

    accountCheckSave($this->owner, $piggyBank, ['type' => $type, 'amount' => $amount, 'account_check_total' => '500.30'])
        ->assertOk()
        ->assertJson(['status' => 'success']);

    expect($piggyBank->transactions()->count())->toBe(2);
})->with([
    'an add' => ['manual_add', '100.00'],
    'a take out' => ['manual_withdraw', '180.30'],
]);

it('refuses a checked move once money moved in the vault, writing nothing', function (string $type) {
    $vault = accountCheckVault($this->owner);
    $piggyBank = accountCheckPiggyBank($this->owner, '480.30', ['vault_id' => $vault->id]);
    $sibling = accountCheckPiggyBank($this->owner, '20.00', ['vault_id' => $vault->id]);

    // Another tab adds to the sibling after the check
    $sibling->transactions()->create(['user_id' => $this->owner->id, 'type' => 'manual_add', 'amount' => '5.00']);
    $rowsBefore = PiggyBankTransaction::count();

    accountCheckSave($this->owner, $piggyBank, ['type' => $type, 'amount' => '100.00', 'account_check_total' => '500.30'])
        ->assertUnprocessable()
        ->assertJson(['status' => 'error', 'message' => 'Money moved meanwhile. Nothing was saved. Check again.', 'account_check_changed' => true]);

    expect(PiggyBankTransaction::count())->toBe($rowsBefore);
})->with(['manual_add', 'manual_withdraw']);

it('refuses a checked payment of savings once money moved in the vault, marking nothing', function () {
    $vault = accountCheckVault($this->owner);
    $piggyBank = accountCheckPiggyBank($this->owner, '0', ['vault_id' => $vault->id, 'selected_frequency' => 'months'], 'scheduled');
    $saving = ScheduledSaving::factory()->create([
        'piggy_bank_id' => $piggyBank->id, 'saving_number' => 1, 'saving_date' => now()->addDays(3)->toDateString(),
        'amount' => 100, 'status' => 'pending', 'saved_amount' => null,
    ]);
    $sibling = accountCheckPiggyBank($this->owner, '20.00', ['vault_id' => $vault->id]);
    $body = ['type' => 'manual_add', 'amount' => '100.00', 'purpose' => 'savings', 'saving_ids' => [$saving->id], 'next_saving_id' => null, 'account_check_total' => '20.00'];

    $sibling->transactions()->create(['user_id' => $this->owner->id, 'type' => 'manual_withdraw', 'amount' => '-5.00']);

    accountCheckSave($this->owner, $piggyBank, $body)
        ->assertUnprocessable()
        ->assertJson(['message' => 'Money moved meanwhile. Nothing was saved. Check again.', 'account_check_changed' => true]);

    expect($saving->fresh()->status)->toBe('pending')
        ->and($piggyBank->transactions()->count())->toBe(0);

    // With the total as it now is, the same payment goes through
    accountCheckSave($this->owner, $piggyBank, ['account_check_total' => '15.00'] + $body)->assertOk();

    expect($saving->fresh()->status)->toBe('saved');
});

it('leaves an ordinary move without a checked total as it was', function () {
    $piggyBank = accountCheckPiggyBank($this->owner, '480.30');

    accountCheckSave($this->owner, $piggyBank, ['type' => 'manual_add', 'amount' => '10'])->assertOk();

    expect($piggyBank->transactions()->count())->toBe(2);
});

it('refuses a checked total that is not a figure', function () {
    $piggyBank = accountCheckPiggyBank($this->owner, '480.30');

    accountCheckSave($this->owner, $piggyBank, ['type' => 'manual_add', 'amount' => '10', 'account_check_total' => '1e3'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('account_check_total');

    expect($piggyBank->transactions()->count())->toBe(1);
});

it('does not flag an ordinary refusal as a changed check', function () {
    $piggyBank = accountCheckPiggyBank($this->owner, '10.00');

    accountCheckSave($this->owner, $piggyBank, ['type' => 'manual_withdraw', 'amount' => '50'])
        ->assertUnprocessable()
        ->assertJson(['account_check_changed' => false]);
});

/*
 * The dialog's fresh figures (#1024): read each time it opens, so a move saved on the page
 * without a reload, or in another tab, is never compared with the total the page rendered.
 */

function accountCheckFigures(User $user, array $query): TestResponse
{
    return actingAs($user)->getJson('/en/account-check/options?'.http_build_query($query));
}

it('gives a piggy bank page the figures as they are after a move the page did not reload for', function () {
    $vault = accountCheckVault($this->owner);
    $piggyBank = accountCheckPiggyBank($this->owner, '100.00', ['vault_id' => $vault->id, 'name' => 'A']);
    $sibling = accountCheckPiggyBank($this->owner, '150.00', ['vault_id' => $vault->id, 'name' => 'B']);

    $piggyBank->transactions()->create(['user_id' => $this->owner->id, 'type' => 'manual_withdraw', 'amount' => '-50.00']);

    $options = collect(accountCheckFigures($this->owner, ['piggy_bank_id' => $piggyBank->id])->assertOk()->json('options'))->keyBy('id');

    expect($options->keys()->all())->toBe([$piggyBank->id, $sibling->id])
        ->and($options[$piggyBank->id]['balance_minor'])->toBe(5000)
        ->and($options[$piggyBank->id]['balance'])->toBe('€50.00')
        ->and($options[$piggyBank->id]['total_minor'])->toBe(20000)
        ->and($options[$sibling->id]['total_minor'])->toBe(20000);
});

it('gives the vault page the same list the page renders, with fresh figures', function () {
    $vault = accountCheckVault($this->owner);
    $piggyBank = accountCheckPiggyBank($this->owner, '100.00', ['vault_id' => $vault->id]);
    accountCheckPiggyBank($this->owner, '40.00', ['vault_id' => $vault->id, 'status' => 'paused'], 'scheduled');

    $piggyBank->transactions()->create(['user_id' => $this->owner->id, 'type' => 'manual_add', 'amount' => '5.00']);

    $options = accountCheckFigures($this->owner, ['vault_id' => $vault->id])->assertOk()->json('options');

    expect($options)->toBe($vault->fresh()->matchMyBankOptions())
        ->and(array_column($options, 'id'))->toBe([$piggyBank->id])
        ->and($options[0]['balance_minor'])->toBe(10500)
        ->and($options[0]['total_minor'])->toBe(14500);
});

it('gives no figures to anyone but the owner', function () {
    $vault = accountCheckVault($this->owner);
    $piggyBank = accountCheckPiggyBank($this->owner, '480.30', ['vault_id' => $vault->id]);
    $stranger = User::factory()->withPremium()->create();

    accountCheckFigures($stranger, ['piggy_bank_id' => $piggyBank->id])->assertForbidden();
    accountCheckFigures($stranger, ['vault_id' => $vault->id])->assertForbidden();
});

it('gives no figures for a shared piggy bank', function () {
    $member = User::factory()->withPremium()->create();
    $piggyBank = PiggyBank::factory()->classic()->sharedWith($member)->create(['user_id' => $this->owner->id, 'currency' => 'EUR']);

    accountCheckFigures($this->owner, ['piggy_bank_id' => $piggyBank->id])->assertForbidden();
    accountCheckFigures($member, ['piggy_bank_id' => $piggyBank->id])->assertForbidden();
});

it('gives no figures to a user without Premium while Premium is on sale', function () {
    $owner = User::factory()->create(['language' => 'en']);
    $piggyBank = accountCheckPiggyBank($owner, '480.30');

    accountCheckFigures($owner, ['piggy_bank_id' => $piggyBank->id])->assertForbidden();
});

it('gives an empty list for a piggy bank that can no longer take money', function () {
    $piggyBank = accountCheckPiggyBank($this->owner, '480.30', ['status' => 'done']);

    accountCheckFigures($this->owner, ['piggy_bank_id' => $piggyBank->id])->assertOk()->assertExactJson(['options' => []]);
});

it('sends a guest away from the figures', function () {
    $piggyBank = accountCheckPiggyBank($this->owner, '480.30');

    $this->getJson("/en/account-check/options?piggy_bank_id=$piggyBank->id")->assertRedirect();
});

/*
 * The hand-off and the plan choices (#1105). Match my bank writes nothing and opens the usual
 * dialog, so the preview its page asks for carries the same `plan` as an ordinary add.
 */

it('shows the same plan choices after a hand-off as an ordinary add of the same amount', function () {
    $piggyBank = accountCheckPiggyBank($this->owner, '0', ['final_total' => 12000], 'scheduled');
    foreach (range(0, 11) as $index) {
        ScheduledSaving::factory()->create([
            'piggy_bank_id' => $piggyBank->id,
            'saving_number' => $index + 1,
            'saving_date' => now()->addMonthsNoOverflow($index + 1)->toDateString(),
            'status' => 'pending',
            'amount' => '1000.00',
            'archived' => false,
        ]);
    }

    accountCheckPost($this->owner, $piggyBank, '5000')->assertRedirect();
    $handoff = session('account_check');

    $previewUrl = localizedRoute('localized.piggy-banks.add-remove-money.preview', ['piggy_id' => $piggyBank->id], 'en');
    $preview = actingAs($this->owner)->postJson($previewUrl, ['type' => $handoff['type'], 'amount' => $handoff['amount']])->assertOk();

    $preview->assertJsonPath('mode', 'question')
        ->assertJsonPath('plan.keep.label', 'Keep my plan as it is')
        ->assertJsonPath('plan.change.value', 'lower')
        ->assertJsonPath('plan.change.detail.count', 12);

    expect($handoff['type'])->toBe('manual_add')
        ->and((float) $handoff['amount'])->toBe(5000.0)
        ->and($preview->json('plan.change.detail.groups.0.new'))->toContain('583');
});
