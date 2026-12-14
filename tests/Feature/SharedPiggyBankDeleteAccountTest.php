<?php

use App\Models\PiggyBank;
use App\Models\User;

use function Pest\Laravel\actingAs;

/*
 * The delete-account form names each shared piggy bank the account owns and who will
 * become its owner, and each one it has joined and will leave (#576).
 */

beforeEach(fn () => app()->setLocale('en'));

it('names who each owned shared piggy bank passes to, and the piggy banks the account leaves', function () {
    $user = User::factory()->create();
    [$can, $elif] = User::factory()->count(2)->sequence(['name' => 'Can Yılmaz'], ['name' => 'Elif Kaya'])->create();
    $selin = User::factory()->create(['name' => 'Selin Arslan']);
    PiggyBank::factory()->for($user)->classic()->sharedWith($can, $elif)->create(['name' => 'Rome trip']);
    PiggyBank::factory()->for($selin)->classic()->sharedWith($user)->create(['name' => 'Flat deposit']);
    PiggyBank::factory()->for($user)->classic()->create(['name' => 'New laptop']);

    actingAs($user)->get('/en/profile')
        ->assertOk()
        ->assertSee('data-delete-shared', false)
        ->assertSee(__('delete_shared_handover_item', ['name' => 'Rome trip', 'new_owner' => 'Can Yılmaz']))
        ->assertSee(__('delete_shared_leave_item', ['name' => 'Flat deposit', 'owner' => 'Selin Arslan']))
        ->assertDontSee(__('delete_shared_handover_item', ['name' => 'New laptop', 'new_owner' => 'Can Yılmaz']));
});

it('names the member the handover will really choose', function () {
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->create(['name' => 'Rome trip', 'shared_at' => now()]);
    $later = User::factory()->create(['name' => 'Joined later']);
    $first = User::factory()->create(['name' => 'Joined first']);
    $piggyBank->members()->attach($later->id, ['joined_at' => now()->subDay()]);
    $piggyBank->members()->attach($first->id, ['joined_at' => now()->subDays(5)]);

    actingAs($user)->get('/en/profile')
        ->assertSee(__('delete_shared_handover_item', ['name' => 'Rome trip', 'new_owner' => 'Joined first']));
});

it('says nothing about shared piggy banks to someone who has none', function () {
    $user = User::factory()->create();
    PiggyBank::factory()->for($user)->classic()->create();

    actingAs($user)->get('/en/profile')->assertOk()->assertDontSee('data-delete-shared', false);
});

it('leaves out a shared piggy bank everyone has left, since it has nobody to pass to', function () {
    $user = User::factory()->create();
    $piggyBank = PiggyBank::factory()->for($user)->classic()->sharedWith(User::factory()->create())->create();
    $piggyBank->members()->detach();

    actingAs($user)->get('/en/profile')->assertDontSee('data-delete-shared', false);
});

it('drops "also" when the account only leaves piggy banks, and says shared ones are kept', function () {
    $user = User::factory()->create();
    $selin = User::factory()->create(['name' => 'Selin Arslan']);
    PiggyBank::factory()->for($selin)->classic()->sharedWith($user)->create(['name' => 'Flat deposit']);

    actingAs($user)->get('/en/profile')
        ->assertSee(__('delete_shared_leave_item_only', ['name' => 'Flat deposit', 'owner' => 'Selin Arslan']))
        ->assertDontSee(__('delete_shared_leave_item', ['name' => 'Flat deposit', 'owner' => 'Selin Arslan']))
        ->assertSee('data-delete-shared-kept', false);
});

it('keeps "also" when piggy banks pass on too', function () {
    $user = User::factory()->create();
    $selin = User::factory()->create(['name' => 'Selin Arslan']);
    PiggyBank::factory()->for($user)->classic()->sharedWith(User::factory()->create())->create(['name' => 'Rome trip']);
    PiggyBank::factory()->for($selin)->classic()->sharedWith($user)->create(['name' => 'Flat deposit']);

    actingAs($user)->get('/en/profile')
        ->assertSee(__('delete_shared_leave_item', ['name' => 'Flat deposit', 'owner' => 'Selin Arslan']));
});

it('adds no kept line for someone without shared piggy banks', function () {
    actingAs(User::factory()->create())->get('/en/profile')->assertDontSee('data-delete-shared-kept', false);
});
