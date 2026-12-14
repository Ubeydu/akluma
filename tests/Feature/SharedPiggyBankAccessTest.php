<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\User;

use function Pest\Laravel\actingAs;

/*
 * Every route under piggy-banks/{piggy_id} for a member and a stranger (#576). A member
 * sees the page and its summary, moves money, empties and edits the name, details and
 * target. Everything else stays the owner's, and a member's attempt writes nothing.
 * Money a member moves is recorded under the member's own id.
 */

function accessTestSetup(): array
{
    $owner = User::factory()->create(['timezone' => 'UTC']);
    $member = User::factory()->create(['timezone' => 'UTC']);
    $stranger = User::factory()->create(['timezone' => 'UTC']);
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->withTarget(2000)->sharedWith($member)
        ->create(['currency' => 'EUR', 'name' => 'Rome trip']);

    PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'user_id' => $owner->id,
        'type' => 'manual_add',
        'amount' => 300,
    ]);

    return [$owner, $member, $stranger, $piggyBank];
}

function accessTestCall(User $user, string $method, string $path, array $body = [])
{
    return actingAs($user)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->json($method, $path, $body);
}

dataset('routes a member may use', [
    'show' => ['GET', '', []],
    'financial summary' => ['GET', '/financial-summary', []],
    'schedule partial' => ['GET', '/schedule', []],
    'money preview' => ['POST', '/add-remove-money/preview', ['type' => 'manual_add', 'amount' => '20.00']],
]);

dataset('routes only the owner may use', [
    'cancel' => ['POST', '/cancel', []],
    'status cancelled' => ['PATCH', '/update-status-cancelled', []],
    'status done' => ['PATCH', '/update-status-done', []],
    'pause' => ['PATCH', '/pause', []],
    'resume' => ['PATCH', '/resume', []],
    'spread shortfall' => ['POST', '/spread-shortfall', []],
    'mark several preview' => ['POST', '/mark-several-saved/preview', ['up_to_today' => true]],
    'mark several' => ['POST', '/mark-several-saved', ['up_to_today' => true]],
    're-plan preview' => ['POST', '/replan/preview', ['mode' => 'amount', 'value' => '10']],
    're-plan' => ['POST', '/replan', ['mode' => 'amount', 'value' => '10', 'fingerprint' => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa']],
    'reminder day' => ['POST', '/reminder-day', ['reminder_weekday' => 1]],
]);

it('lets a member open the page and read it', function (string $method, string $suffix, array $body) {
    [, $member, , $piggyBank] = accessTestSetup();

    accessTestCall($member, $method, "/en/piggy-banks/$piggyBank->id$suffix", $body)->assertSuccessful();
})->with('routes a member may use');

it('refuses a member every owner-only route and writes nothing', function (string $method, string $suffix, array $body) {
    [, $member, , $piggyBank] = accessTestSetup();
    $before = $piggyBank->fresh()->toArray();
    $rowsBefore = PiggyBankTransaction::count();

    accessTestCall($member, $method, "/en/piggy-banks/$piggyBank->id$suffix", $body)->assertForbidden();

    expect($piggyBank->fresh()->toArray())->toEqual($before)
        ->and(PiggyBankTransaction::count())->toBe($rowsBefore);
})->with('routes only the owner may use');

it('refuses a stranger the routes a member may use', function (string $method, string $suffix, array $body) {
    [, , $stranger, $piggyBank] = accessTestSetup();

    accessTestCall($stranger, $method, "/en/piggy-banks/$piggyBank->id$suffix", $body)->assertForbidden();
})->with('routes a member may use');

it('refuses a stranger the owner-only routes', function (string $method, string $suffix, array $body) {
    [, , $stranger, $piggyBank] = accessTestSetup();

    accessTestCall($stranger, $method, "/en/piggy-banks/$piggyBank->id$suffix", $body)->assertForbidden();
})->with('routes only the owner may use');

it('refuses a stranger the money, empty and settings routes', function (string $method, string $suffix, array $body) {
    [, , $stranger, $piggyBank] = accessTestSetup();
    $rowsBefore = PiggyBankTransaction::count();

    accessTestCall($stranger, $method, "/en/piggy-banks/$piggyBank->id$suffix", $body)->assertForbidden();

    expect(PiggyBankTransaction::count())->toBe($rowsBefore)
        ->and($piggyBank->fresh()->name)->toBe('Rome trip');
})->with([
    'add money' => ['POST', '/add-remove-money', ['type' => 'manual_add', 'amount' => '20.00']],
    'empty' => ['POST', '/empty', []],
    'settings' => ['PUT', '', ['name' => 'Taken', 'details' => null]],
]);

it('records money a member adds or takes out under the member', function (string $type, string $amount, float $balance) {
    [, $member, , $piggyBank] = accessTestSetup();

    accessTestCall($member, 'POST', "/en/piggy-banks/$piggyBank->id/add-remove-money", [
        'type' => $type,
        'amount' => $amount,
    ])->assertSuccessful();

    $row = $piggyBank->transactions()->latest('id')->first();

    expect($row->user_id)->toBe($member->id)
        ->and($row->type)->toBe($type)
        ->and($piggyBank->fresh()->balance)->toEqual($balance);
})->with([
    'add' => ['manual_add', '200.00', 500],
    'take out' => ['manual_withdraw', '100.00', 200],
]);

it('still records the owner\'s own money under the owner', function () {
    [$owner, , , $piggyBank] = accessTestSetup();

    accessTestCall($owner, 'POST', "/en/piggy-banks/$piggyBank->id/add-remove-money", [
        'type' => 'manual_add',
        'amount' => '50.00',
    ])->assertSuccessful();

    expect($piggyBank->transactions()->latest('id')->first()->user_id)->toBe($owner->id);
});

it('records an Empty by a member under the member', function () {
    [, $member, , $piggyBank] = accessTestSetup();

    accessTestCall($member, 'POST', "/en/piggy-banks/$piggyBank->id/empty")->assertSuccessful();

    $row = $piggyBank->transactions()->latest('id')->first();

    expect($row->user_id)->toBe($member->id)
        ->and((float) $row->amount)->toEqual(-300.0)
        ->and($piggyBank->fresh()->status)->toBe('done');
});

it('refuses a member money moves once the piggy bank is done', function () {
    [, $member, , $piggyBank] = accessTestSetup();
    $piggyBank->update(['status' => 'done']);

    accessTestCall($member, 'POST', "/en/piggy-banks/$piggyBank->id/add-remove-money", [
        'type' => 'manual_add',
        'amount' => '20.00',
    ])->assertForbidden();

    expect($piggyBank->transactions()->count())->toBe(1);
});

it('lets a member change the name, details and target and leaves the reminder alone', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->withTarget(2000)->withClassicReminder()
        ->sharedWith($member)->create(['currency' => 'EUR', 'name' => 'Rome trip']);

    actingAs($member)
        ->put("/en/piggy-banks/$piggyBank->id", ['name' => 'Rome in May', 'details' => 'Flights first', 'classic_target' => '2500'])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $piggyBank->refresh();

    expect($piggyBank->name)->toBe('Rome in May')
        ->and($piggyBank->details)->toBe('Flights first')
        ->and((float) $piggyBank->classic_target)->toEqual(2500.0)
        ->and($piggyBank->classic_reminder_enabled)->toBeTrue()
        ->and($piggyBank->classic_reminder_amount)->toBe('50.00');
});

it('refuses a member\'s settings save that carries the reminder or the vault', function (array $extra) {
    [, $member, , $piggyBank] = accessTestSetup();

    actingAs($member)
        ->put("/en/piggy-banks/$piggyBank->id", ['name' => 'Changed', 'details' => null] + $extra)
        ->assertForbidden();

    expect($piggyBank->fresh()->name)->toBe('Rome trip');
})->with([
    'vault' => [['vault_id' => '']],
    'reminder switch' => [['classic_reminder_enabled' => '0']],
    'reminder amount' => [['classic_reminder_amount' => '50']],
]);
