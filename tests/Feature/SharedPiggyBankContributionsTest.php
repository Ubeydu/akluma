<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\User;
use App\Services\SharedPiggyBankService;

use function Pest\Laravel\actingAs;

/*
 * "Who put in what" and the names in Recent activity on a shared piggy bank (#576). Each
 * person's money put in and taken out, summed from the rows they made, adding up to the
 * balance, with a "Left" tag on people who left and "Deleted account" for rows whose
 * account was deleted.
 */

beforeEach(fn () => app()->setLocale('en'));

function contributionRow(PiggyBank $piggyBank, ?User $user, string $type, float $amount): void
{
    PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'user_id' => $user?->id,
        'type' => $type,
        'amount' => $amount,
    ]);
}

/**
 * Ayşe (owner) 300 in; Can 200 in, 100 out; Elif (joined second) nothing yet; Deniz left
 * after putting in 50; a deleted account's 150.
 *
 * @return array{0: User, 1: User, 2: User, 3: PiggyBank}
 */
function contributionSetup(): array
{
    $owner = User::factory()->create(['name' => 'Ayşe Demir']);
    $can = User::factory()->create(['name' => 'Can Yılmaz']);
    $elif = User::factory()->create(['name' => 'Elif Kaya']);
    $deniz = User::factory()->create(['name' => 'Deniz Ak']);
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith($can, $elif)->create(['currency' => 'EUR']);

    contributionRow($piggyBank, $owner, 'manual_add', 300);
    contributionRow($piggyBank, $can, 'manual_add', 200);
    contributionRow($piggyBank, $can, 'manual_withdraw', -100);
    contributionRow($piggyBank, $deniz, 'manual_add', 50);
    contributionRow($piggyBank, null, 'manual_add', 150);

    return [$owner, $can, $elif, $piggyBank];
}

it('totals each person in order: owner, members by join date, people who left, then deleted accounts', function () {
    [, , , $piggyBank] = contributionSetup();

    $rows = app(SharedPiggyBankService::class)->contributions($piggyBank);

    expect($rows->all())->toBe([
        ['name' => 'Ayşe Demir', 'left' => false, 'deletedAccount' => false, 'putIn' => 300.0, 'takenOut' => 0.0],
        ['name' => 'Can Yılmaz', 'left' => false, 'deletedAccount' => false, 'putIn' => 200.0, 'takenOut' => 100.0],
        ['name' => 'Elif Kaya', 'left' => false, 'deletedAccount' => false, 'putIn' => 0.0, 'takenOut' => 0.0],
        ['name' => 'Deniz Ak', 'left' => true, 'deletedAccount' => false, 'putIn' => 50.0, 'takenOut' => 0.0],
        ['name' => null, 'left' => false, 'deletedAccount' => true, 'putIn' => 150.0, 'takenOut' => 0.0],
    ])
        ->and($rows->sum('putIn') - $rows->sum('takenOut'))->toEqual($piggyBank->fresh()->balance);
});

it('shows Who put in what and names every movement, to the owner and to a member alike', function () {
    [$owner, $can, , $piggyBank] = contributionSetup();

    foreach ([$owner, $can] as $viewer) {
        actingAs($viewer)->get("/en/piggy-banks/$piggyBank->id")
            ->assertOk()
            ->assertSee('data-who-put-in-what', false)
            ->assertSee(__('share_who_put_in'))
            ->assertSeeInOrder(['Ayşe Demir', '€300.00', 'Can Yılmaz', '€200.00', '€100.00', 'Elif Kaya', 'Deniz Ak', __('share_deleted_account'), '€150.00'])
            ->assertSee(__('share_deleted_account_hint'))
            ->assertSee('data-activity-maker', false);
    }
});

it('keeps Who put in what and the names in the summary that reloads after a money move', function () {
    [$owner, , , $piggyBank] = contributionSetup();

    actingAs($owner)->get("/en/piggy-banks/$piggyBank->id/financial-summary")
        ->assertOk()
        ->assertSee('data-who-put-in-what', false)
        ->assertSee('data-activity-maker', false);
});

it('shows neither on a piggy bank nobody joined', function () {
    $owner = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->create();
    contributionRow($piggyBank, $owner, 'manual_add', 50);

    actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")
        ->assertOk()
        ->assertDontSee('data-who-put-in-what', false)
        ->assertDontSee('data-activity-maker', false);
});

it('leaves out the deleted account hint when nobody deleted their account', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create();
    contributionRow($piggyBank, $member, 'manual_add', 20);

    actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")
        ->assertSee('data-who-put-in-what', false)
        ->assertDontSee(__('share_deleted_account_hint'));
});

it('tags only the people who left with money in it', function () {
    [$owner, , , $piggyBank] = contributionSetup();

    $html = actingAs($owner)->get("/en/piggy-banks/$piggyBank->id")->getContent();

    expect(substr_count($html, 'data-contribution-left'))->toBe(1)
        ->and($html)->toMatch('/Deniz Ak\s*<span[^>]*data-contribution-left/');
});
