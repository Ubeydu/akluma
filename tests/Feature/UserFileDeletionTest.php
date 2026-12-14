<?php

use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Deleting an account removes the user's pictures (#770). The rows go through database
 * cascades; the files live in storage, so the `deleted` listener in User::booted() removes
 * the users/{id} folder, on both deletion paths.
 */
beforeEach(function () {
    Storage::fake();
});

function givePictures(User $user): void
{
    Storage::put("users/{$user->id}/chat/a.webp", 'picture');
    Storage::put("users/{$user->id}/piggy/b.webp", 'picture');
}

it('removes the pictures when users delete their own account', function () {
    $user = User::factory()->create();
    $other = User::factory()->create();
    givePictures($user);
    givePictures($other);

    $this->actingAs($user)
        ->delete('/en/profile', ['password' => 'password'])
        ->assertSessionHasNoErrors();

    expect(Storage::allFiles("users/{$user->id}"))->toBe([])
        ->and(Storage::allFiles("users/{$other->id}"))->toHaveCount(2);
});

it('removes the pictures when an admin deletes a user', function () {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create();
    givePictures($user);

    $this->actingAs($admin)
        ->delete(route('admin.users.destroy', $user))
        ->assertRedirect(route('admin.users.index'));

    expect($user->fresh())->toBeNull()
        ->and(Storage::allFiles("users/{$user->id}"))->toBe([]);
});

it('still deletes the account when storage fails, and logs it', function () {
    $user = User::factory()->create();
    Storage::shouldReceive('deleteDirectory')->andThrow(new RuntimeException('bucket unreachable'));
    Log::spy();

    $this->actingAs($user)
        ->delete('/en/profile', ['password' => 'password'])
        ->assertRedirect('/en');

    expect($user->fresh())->toBeNull();
    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context) => $context['user_id'] === $user->id)
        ->once();
});
