<?php

use App\Models\PiggyBank;
use App\Models\User;
use App\Models\Vault;

use function Pest\Laravel\actingAs;

/*
 * Where Match my bank (#1024) shows its button, what its dialog offers and who meets the
 * Premium lock. The page markers are data-account-check (the button's wrapper) and the
 * radios named piggy_bank_id, because the page embeds its translations for scripts.
 */

function accountCheckPagePiggyBank(User $owner, array $attributes = [], string $type = 'classic'): PiggyBank
{
    $factory = PiggyBank::factory();

    if ($type === 'classic') {
        $factory = $factory->classic();
    }

    return $factory->create($attributes + [
        'user_id' => $owner->id,
        'type' => $type,
        'status' => 'active',
        'currency' => 'EUR',
        'starting_amount' => 0,
        'final_total' => $type === 'classic' ? 0 : 100000,
    ]);
}

beforeEach(function () {
    config()->set('features.premium_enforced', true);
    $this->owner = User::factory()->withPremium()->create(['language' => 'en']);
});

it('shows the button on an active piggy bank of both types', function (string $type) {
    $piggyBank = accountCheckPagePiggyBank($this->owner, [], $type);

    actingAs($this->owner)->get("/en/piggy-banks/$piggyBank->id")
        ->assertOk()
        ->assertSee('data-account-check', false)
        ->assertSee('action="'.url('/en/account-check').'"', false)
        ->assertSee('<input type="hidden" form="account-check-form" name="piggy_bank_id" value="'.$piggyBank->id.'"', false);
})->with(['classic', 'scheduled']);

it('hides the button on a piggy bank that cannot take money', function (string $type, string $status) {
    $piggyBank = accountCheckPagePiggyBank($this->owner, ['status' => $status], $type);

    actingAs($this->owner)->get("/en/piggy-banks/$piggyBank->id")
        ->assertOk()
        ->assertDontSee('data-account-check', false);
})->with([
    'paused scheduled' => ['scheduled', 'paused'],
    'done scheduled' => ['scheduled', 'done'],
    'cancelled scheduled' => ['scheduled', 'cancelled'],
    'done classic' => ['classic', 'done'],
    'cancelled classic' => ['classic', 'cancelled'],
]);

it('hides the button on a shared piggy bank, for its owner and for a member', function () {
    $member = User::factory()->withPremium()->create(['language' => 'en']);
    $piggyBank = PiggyBank::factory()->classic()->sharedWith($member)->create(['user_id' => $this->owner->id, 'currency' => 'EUR']);

    foreach ([$this->owner, $member] as $viewer) {
        actingAs($viewer)->get("/en/piggy-banks/$piggyBank->id")
            ->assertOk()
            ->assertDontSee('data-account-check', false);
    }
});

it('lists the vault piggy banks that can take money in the open currency, the open one first', function () {
    $vault = Vault::factory()->create(['user_id' => $this->owner->id, 'name' => 'Main account']);
    $open = accountCheckPagePiggyBank($this->owner, ['vault_id' => $vault->id, 'name' => 'modest property'], 'scheduled');
    $sibling = accountCheckPagePiggyBank($this->owner, ['vault_id' => $vault->id, 'name' => 'extra euros']);
    $paused = accountCheckPagePiggyBank($this->owner, ['vault_id' => $vault->id, 'status' => 'paused'], 'scheduled');
    $dollars = accountCheckPagePiggyBank($this->owner, ['vault_id' => $vault->id, 'currency' => 'USD']);
    $outside = accountCheckPagePiggyBank($this->owner);

    $radio = fn (PiggyBank $piggyBank): string => 'name="piggy_bank_id"'."\n".str_repeat(' ', 47).'value="'.$piggyBank->id.'"';

    $response = actingAs($this->owner)->get("/en/piggy-banks/$open->id")->assertOk();

    $response->assertSeeInOrder([$radio($open), $radio($sibling)], false)
        ->assertSee('Main account')
        ->assertDontSee($radio($paused), false)
        ->assertDontSee($radio($dollars), false)
        ->assertDontSee($radio($outside), false);
});

it('shows the Premium lock in place of the dialog to a user without Premium', function () {
    $owner = User::factory()->create(['language' => 'en']);
    $piggyBank = accountCheckPagePiggyBank($owner);

    actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")
        ->assertOk()
        ->assertSee('data-account-check', false)
        ->assertSee('showAccountCheckLock = true', false)
        ->assertDontSee('id="account-check-form"', false);
});

it('shows a user with Premium the dialog and the chip, with no way to Pricing in it', function () {
    $piggyBank = accountCheckPagePiggyBank($this->owner);

    actingAs($this->owner)->get("/en/piggy-banks/$piggyBank->id")
        ->assertOk()
        ->assertSee('id="account-check-form"', false)
        ->assertSee('In your Premium')
        ->assertDontSee('showAccountCheckLock = true', false);
});

it('opens the dialog again with the typed figure after a refused check', function () {
    $piggyBank = accountCheckPagePiggyBank($this->owner);

    actingAs($this->owner)
        ->from("/en/piggy-banks/$piggyBank->id")
        ->followingRedirects()
        ->post('/en/account-check', ['piggy_bank_id' => $piggyBank->id, 'balance' => '10.555'])
        ->assertOk()
        ->assertSee('showAccountCheck: true', false)
        ->assertSee('role="alert"', false);
});

it('shows the button on a vault page with a piggy bank that can take money, and lists only those, in every currency', function () {
    $vault = Vault::factory()->create(['user_id' => $this->owner->id]);
    $euros = accountCheckPagePiggyBank($this->owner, ['vault_id' => $vault->id], 'scheduled');
    $kronor = accountCheckPagePiggyBank($this->owner, ['vault_id' => $vault->id, 'currency' => 'SEK']);
    $paused = accountCheckPagePiggyBank($this->owner, ['vault_id' => $vault->id, 'status' => 'paused'], 'scheduled');
    $done = accountCheckPagePiggyBank($this->owner, ['vault_id' => $vault->id, 'status' => 'done']);

    $radio = fn (PiggyBank $piggyBank): string => 'name="piggy_bank_id"'."\n".str_repeat(' ', 47).'value="'.$piggyBank->id.'"';

    actingAs($this->owner)->get("/en/vaults/$vault->id")
        ->assertOk()
        ->assertSee('data-account-check', false)
        ->assertSee($radio($euros), false)
        ->assertSee($radio($kronor), false)
        ->assertDontSee($radio($paused), false)
        ->assertDontSee($radio($done), false)
        ->assertSee('picked: null', false)
        ->assertSee('Which piggy bank?');
});

it('offers a radio on the vault page even for a single piggy bank, so nothing is picked for the saver', function () {
    $vault = Vault::factory()->create(['user_id' => $this->owner->id]);
    $only = accountCheckPagePiggyBank($this->owner, ['vault_id' => $vault->id]);

    actingAs($this->owner)->get("/en/vaults/$vault->id")
        ->assertOk()
        ->assertSee('type="radio"', false)
        ->assertDontSee('<input type="hidden" form="account-check-form" name="piggy_bank_id" value="'.$only->id.'"', false);
});

it('hides the button on a vault page with no piggy bank that can take money', function () {
    $vault = Vault::factory()->create(['user_id' => $this->owner->id]);
    accountCheckPagePiggyBank($this->owner, ['vault_id' => $vault->id, 'status' => 'paused'], 'scheduled');

    actingAs($this->owner)->get("/en/vaults/$vault->id")
        ->assertOk()
        ->assertDontSee('data-account-check', false);

    $empty = Vault::factory()->create(['user_id' => $this->owner->id]);

    actingAs($this->owner)->get("/en/vaults/$empty->id")
        ->assertOk()
        ->assertDontSee('data-account-check', false);
});

it('goes back to the vault page when a check from there is refused', function () {
    $vault = Vault::factory()->create(['user_id' => $this->owner->id]);
    $piggyBank = accountCheckPagePiggyBank($this->owner, ['vault_id' => $vault->id]);

    actingAs($this->owner)
        ->from("/en/vaults/$vault->id")
        ->followingRedirects()
        ->post('/en/account-check', ['piggy_bank_id' => $piggyBank->id, 'balance' => '10.555'])
        ->assertOk()
        ->assertSee('showAccountCheck: true', false)
        ->assertSee('picked: '.$piggyBank->id, false);
});

it('fills the scheduled page from a check and shows what was compared', function (string $typed, string $amount, string $mode, string $difference) {
    $vault = Vault::factory()->create(['user_id' => $this->owner->id, 'name' => 'Main account']);
    $piggyBank = accountCheckPagePiggyBank($this->owner, ['vault_id' => $vault->id, 'name' => 'modest property'], 'scheduled');
    $piggyBank->transactions()->create(['user_id' => $this->owner->id, 'type' => 'manual_add', 'amount' => '14200.00']);

    actingAs($this->owner)
        ->from("/en/piggy-banks/$piggyBank->id")
        ->followingRedirects()
        ->post('/en/account-check', ['piggy_bank_id' => $piggyBank->id, 'balance' => $typed])
        ->assertOk()
        ->assertSee('data-account-check-amount="'.$amount.'"', false)
        ->assertSee('data-account-check-total="14200.00"', false)
        ->assertSee("mode: '$mode'", false)
        ->assertSee('accountCheck: true', false)
        ->assertSee('data-account-check-result', false)
        ->assertSeeInOrder(['Your bank account', '€'.number_format((float) $typed, 2), 'Vault: Main account', '€14,200.00', $difference], false);
})->with([
    'a higher figure' => ['15150.06', '950.06', 'add', '€950.06'],
    'a lower figure' => ['14019.70', '180.30', 'withdraw', '€180.30'],
]);

it('shows the page as usual on the next visit after a check', function () {
    $piggyBank = accountCheckPagePiggyBank($this->owner, [], 'scheduled');

    actingAs($this->owner)
        ->from("/en/piggy-banks/$piggyBank->id")
        ->followingRedirects()
        ->post('/en/account-check', ['piggy_bank_id' => $piggyBank->id, 'balance' => '500'])
        ->assertSee('data-account-check-result', false);

    actingAs($this->owner)->get("/en/piggy-banks/$piggyBank->id")
        ->assertOk()
        ->assertDontSee('data-account-check-result', false)
        ->assertDontSee('data-account-check-amount', false)
        ->assertSee('accountCheck: false', false);
});

it('ignores a check made for another piggy bank', function () {
    $checked = accountCheckPagePiggyBank($this->owner, [], 'scheduled');
    $other = accountCheckPagePiggyBank($this->owner, [], 'scheduled');

    actingAs($this->owner)
        ->withSession(['account_check' => [
            'piggy_bank_id' => $checked->id, 'type' => 'manual_add', 'amount' => '500.00',
            'compared_total' => '0.00', 'balance' => '500.00', 'vault_id' => null,
        ]])
        ->get("/en/piggy-banks/$other->id")
        ->assertOk()
        ->assertDontSee('data-account-check-result', false);
});

it('fills the classic page from a check and names the piggy bank when there is no vault', function () {
    $piggyBank = accountCheckPagePiggyBank($this->owner, ['name' => 'holiday']);
    $piggyBank->transactions()->create(['user_id' => $this->owner->id, 'type' => 'manual_add', 'amount' => '480.30']);

    actingAs($this->owner)
        ->from("/en/piggy-banks/$piggyBank->id")
        ->followingRedirects()
        ->post('/en/account-check', ['piggy_bank_id' => $piggyBank->id, 'balance' => '300'])
        ->assertOk()
        ->assertSee('data-account-check-amount="180.30"', false)
        ->assertSee('data-account-check-total="480.30"', false)
        ->assertSee("mode: 'withdraw'", false)
        ->assertSee('accountCheck: true', false)
        ->assertSeeInOrder(['Your bank account', '€300.00', 'Piggy bank: holiday', '€480.30', 'out of holiday', '€180.30'], false);

    actingAs($this->owner)->get("/en/piggy-banks/$piggyBank->id")
        ->assertOk()
        ->assertDontSee('data-account-check-result', false)
        ->assertSee("mode: 'add'", false);
});

it('shows what will happen above a single piggy bank too', function () {
    $piggyBank = accountCheckPagePiggyBank($this->owner, ['currency' => 'XOF']);

    actingAs($this->owner)->get("/en/piggy-banks/$piggyBank->id")
        ->assertOk()
        ->assertSee('x-show="typedMinor !== null && takeOutMinor !== 0" >', false)
        ->assertSee('x-text="heading"', false);
});

it('reads fresh figures each time the dialog opens, on a piggy bank page and on a vault page', function () {
    $vault = Vault::factory()->create(['user_id' => $this->owner->id]);
    $piggyBank = accountCheckPagePiggyBank($this->owner, ['vault_id' => $vault->id]);

    actingAs($this->owner)->get("/en/piggy-banks/$piggyBank->id")
        ->assertOk()
        ->assertSee('@click="openCheck()"', false)
        ->assertSee('account-check\/options?piggy_bank_id='.$piggyBank->id, false);

    actingAs($this->owner)->get("/en/vaults/$vault->id")
        ->assertOk()
        ->assertSee('@click="openCheck()"', false)
        ->assertSee('account-check\/options?vault_id='.$vault->id, false);
});

it('empties the typed figure each time the dialog opens', function () {
    $piggyBank = accountCheckPagePiggyBank($this->owner);

    actingAs($this->owner)->get("/en/piggy-banks/$piggyBank->id")
        ->assertOk()
        ->assertSee("this.balance = '';", false);
});

it('keeps Continue off until a figure is typed', function () {
    $piggyBank = accountCheckPagePiggyBank($this->owner);

    actingAs($this->owner)->get("/en/piggy-banks/$piggyBank->id")
        ->assertOk()
        ->assertSee(':disabled="! option || typedMinor === null || blocked"', false);
});
