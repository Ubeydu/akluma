<?php

use App\Enums\PremiumGrantSource;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Hash;

use function Pest\Laravel\actingAs;

/*
 * The local seed (#1113): every database built by migrate:fresh --seed has a free user,
 * an ordinary user with Premium and an admin with Premium.
 */

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
});

it('seeds an ordinary user who holds Premium with no end', function () {
    $user = User::query()->where('email', 'premium@example.com')->sole();

    expect($user->is_admin)->toBeFalse()
        ->and(Hash::check('password', $user->password))->toBeTrue()
        ->and($user->hasPremium())->toBeTrue();

    $grant = $user->premiumGrants()->sole();

    expect($grant->source)->toBe(PremiumGrantSource::Gift)
        ->and($grant->campaign)->toBe('local-seed')
        ->and($grant->ends_at)->toBeNull()
        ->and($grant->revoked_at)->toBeNull();
});

it('leaves the test user without Premium and the admin with it', function () {
    $testUser = User::query()->where('email', 'test@example.com')->sole();
    $adminUser = User::query()->where('email', 'admin@example.com')->sole();

    expect($testUser->hasPremium())->toBeFalse()
        ->and($adminUser->is_admin)->toBeTrue()
        ->and($adminUser->hasPremium())->toBeTrue();
});

it('gives the Premium user one classic and one scheduled piggy bank', function () {
    $user = User::query()->where('email', 'premium@example.com')->sole();

    expect($user->piggyBanks()->count())->toBe(2);

    $classic = $user->piggyBanks()->where('type', 'classic')->sole();
    $scheduled = $user->piggyBanks()->where('type', 'scheduled')->sole();

    expect($classic->status)->toBe('active')
        ->and($classic->vault_id)->toBeNull()
        ->and($classic->members()->count())->toBe(0)
        ->and($classic->transactions()->count())->toBe(3)
        ->and($scheduled->status)->toBe('active')
        ->and($scheduled->vault_id)->toBeNull()
        ->and($scheduled->scheduledSavings()->where('status', 'saved')->count())->toBe(2)
        ->and($scheduled->scheduledSavings()->where('status', 'pending')->count())->toBe(4);
});

it('shows the Premium user the Invite button on the classic piggy bank while Premium is enforced', function () {
    app()->setLocale('en');
    config()->set('features.premium_enforced', true);

    $user = User::query()->where('email', 'premium@example.com')->sole();
    $classic = $user->piggyBanks()->where('type', 'classic')->sole();

    $html = actingAs($user)->get("/en/piggy-banks/$classic->id")->assertOk()->getContent();

    expect($html)->toContain(__('share_invite_someone'))
        ->not->toContain('data-sharing-invite-locked');
});
