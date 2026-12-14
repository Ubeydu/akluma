<?php

use App\Models\PiggyBank;
use App\Models\User;

use function Pest\Laravel\actingAs;

/*
 * "I already saved it" in the classic reminder email (#680) opens the classic page with
 * ?add=<amount>. The page fills the add field and nothing else: a GET never writes to the
 * ledger, an amount the add form would refuse is ignored, and a closed piggy bank says why.
 */

beforeEach(function () {
    app()->setLocale('en');
});

function prefillPiggyBank(User $user, string $currency = 'EUR', string $status = 'active'): PiggyBank
{
    return PiggyBank::factory()->for($user)->classic()->withClassicReminder()->create(['currency' => $currency, 'status' => $status]);
}

it('fills the add field from the link and adds nothing', function () {
    $user = User::factory()->create();
    $piggyBank = prefillPiggyBank($user);

    actingAs($user)->get("/en/piggy-banks/$piggyBank->id?add=50.00")
        ->assertOk()
        ->assertSee('value="50.00"', false)
        ->assertSee(__('classic_reminder_prefill_note'))
        ->assertSee('amount.focus({ preventScroll: true })', false);

    expect($piggyBank->transactions()->count())->toBe(0);
});

it('fills a whole amount for a currency without decimals', function () {
    $user = User::factory()->create();
    $piggyBank = prefillPiggyBank($user, 'XOF');

    actingAs($user)->get("/en/piggy-banks/$piggyBank->id?add=5000")
        ->assertSee('value="5000"', false)
        ->assertSee(__('classic_reminder_prefill_note'));
});

it('ignores an amount the add form would refuse', function (string $currency, string $query) {
    $user = User::factory()->create();
    $piggyBank = prefillPiggyBank($user, $currency);

    // Control: a valid amount on the same piggy bank does fill the field
    actingAs($user)->get("/en/piggy-banks/$piggyBank->id?add=50")->assertSee(__('classic_reminder_prefill_note'));

    actingAs($user)->get("/en/piggy-banks/$piggyBank->id?$query")
        ->assertOk()
        ->assertDontSee(__('classic_reminder_prefill_note'))
        ->assertDontSee('amount.focus({ preventScroll: true })', false);
})->with([
    'not a number' => ['EUR', 'add=abc'],
    'zero' => ['EUR', 'add=0'],
    'negative' => ['EUR', 'add=-5'],
    'three decimals' => ['EUR', 'add=5.555'],
    'markup' => ['EUR', 'add=%22%3E%3Cscript%3E'],
    'an array' => ['EUR', 'add[]=50'],
    'decimals in XOF' => ['XOF', 'add=50.5'],
]);

it('says the piggy bank is closed instead of filling the field', function (string $status) {
    $user = User::factory()->create();
    $piggyBank = prefillPiggyBank($user, status: $status);

    actingAs($user)->get("/en/piggy-banks/$piggyBank->id?add=50.00")
        ->assertOk()
        ->assertSee(__('classic_money_locked_status'))
        ->assertDontSee('value="50.00"', false)
        ->assertDontSee(__('classic_reminder_prefill_note'));
})->with(['done', 'cancelled']);

it('shows the plain page without the parameter', function () {
    $user = User::factory()->create();
    $piggyBank = prefillPiggyBank($user, status: 'done');

    actingAs($user)->get("/en/piggy-banks/$piggyBank->id")
        ->assertOk()
        ->assertDontSee(__('classic_reminder_prefill_note'))
        ->assertDontSee('mb-4 p-3 bg-gray-100 border border-gray-300 rounded-lg text-gray-700 text-sm', false);
});

it('keeps another account\'s piggy bank closed to the link', function () {
    $piggyBank = prefillPiggyBank(User::factory()->create());

    actingAs(User::factory()->create())->get("/en/piggy-banks/$piggyBank->id?add=50.00")->assertForbidden();
});

it('keeps the amount through login when the saver is signed out', function () {
    $user = User::factory()->create();
    $piggyBank = prefillPiggyBank($user);

    $this->get("/en/piggy-banks/$piggyBank->id?add=50.00")->assertRedirect();

    $this->post('/en/login', ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect(url("/en/piggy-banks/$piggyBank->id?add=50.00"));
});
