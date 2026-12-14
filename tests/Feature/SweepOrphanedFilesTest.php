<?php

use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * The nightly orphan sweep (#770): folders of users who no longer exist are deleted,
 * everyone else's are kept, and --dry-run only lists.
 */
beforeEach(function () {
    Storage::fake();
});

it('deletes the folders of users who no longer exist and keeps the rest', function () {
    $user = User::factory()->create();
    Storage::put("users/{$user->id}/chat/a.webp", 'picture');
    Storage::put('users/999999/chat/b.webp', 'picture');

    $this->artisan('app:sweep-orphaned-files')
        ->expectsOutput('Deleted users/999999')
        ->expectsOutput('1 orphaned folder(s) found.')
        ->assertSuccessful();

    expect(Storage::allFiles('users/999999'))->toBe([])
        ->and(Storage::allFiles("users/{$user->id}"))->toHaveCount(1);
});

it('only lists with --dry-run', function () {
    Storage::put('users/999999/chat/b.webp', 'picture');

    $this->artisan('app:sweep-orphaned-files', ['--dry-run' => true])
        ->expectsOutput('Would delete users/999999')
        ->assertSuccessful();

    expect(Storage::allFiles('users/999999'))->toHaveCount(1);
});

it('ignores folders that are not user ids', function () {
    Storage::put('users/not-a-user/a.webp', 'picture');

    $this->artisan('app:sweep-orphaned-files')
        ->expectsOutput('0 orphaned folder(s) found.')
        ->assertSuccessful();

    expect(Storage::allFiles('users/not-a-user'))->toHaveCount(1);
});

it('runs every day', function () {
    $this->artisan('schedule:list')
        ->expectsOutputToContain('app:sweep-orphaned-files')
        ->assertSuccessful();
});
