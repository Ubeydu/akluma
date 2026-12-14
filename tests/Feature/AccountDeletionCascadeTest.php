<?php

use App\Enums\PiggyBankEventType;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ClassicReminderSend;
use App\Models\LoginCode;
use App\Models\PiggyBank;
use App\Models\PiggyBankDraft;
use App\Models\PiggyBankEvent;
use App\Models\PiggyBankInvite;
use App\Models\PiggyBankMember;
use App\Models\PiggyBankTransaction;
use App\Models\PremiumGrant;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Models\UserActivityDay;
use App\Models\UserDashboardStat;
use App\Models\UserIncome;
use App\Models\Vault;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

/*
 * Deleting an account, by the user from the profile page or by an admin (#527), removes
 * every row the account owns: those reached by the user_id cascades and those keyed by
 * its email. Since #576 a shared piggy bank passes to its first member instead, and the
 * rows the account made in a piggy bank that survives stay with user_id set to null.
 * Since #984 the account's Premium grants go, and gifts it gave others stay without a giver.
 */

dataset('deletion routes', ['profile', 'admin']);

function deleteAccountThrough(string $route, User $user): void
{
    if ($route === 'profile') {
        actingAs($user)
            ->delete('/en/profile', ['password' => 'password'])
            ->assertSessionHasNoErrors();
    } else {
        actingAs(User::factory()->admin()->create())
            ->delete("/admin/users/{$user->id}")
            ->assertRedirect();
    }

    expect(User::find($user->id))->toBeNull();
}

function cascadeDraft(?int $userId, ?string $email): PiggyBankDraft
{
    return PiggyBankDraft::create([
        'user_id' => $userId,
        'email' => $email,
        'name' => 'New bike',
        'currency' => 'EUR',
        'strategy' => 'pick-date',
        'frequency' => 'months',
        'step1_data' => [],
        'step3_data' => [],
        'payment_schedule' => [],
        'price' => 500,
    ]);
}

function cascadeLoginCode(string $email): LoginCode
{
    return LoginCode::create([
        'email' => $email,
        'code_hash' => hash('sha256', $email),
        'expires_at' => now()->addMinutes(10),
    ]);
}

it('removes everything an account with only unshared piggy banks owns', function (string $route) {
    $user = User::factory()->create(['email' => 'Leaving.User@Example.com']);

    $vault = Vault::factory()->create(['user_id' => $user->id]);
    $scheduled = PiggyBank::factory()->for($user)->create(['status' => 'active', 'vault_id' => $vault->id]);
    $saving = ScheduledSaving::factory()->saved()->create(['piggy_bank_id' => $scheduled->id]);
    $startingRow = PiggyBankTransaction::factory()->startingAmount()->create([
        'piggy_bank_id' => $scheduled->id,
        'user_id' => $user->id,
    ]);
    $linkedRow = PiggyBankTransaction::factory()->scheduledAdd()->create([
        'piggy_bank_id' => $scheduled->id,
        'user_id' => $user->id,
        'scheduled_saving_id' => $saving->id,
    ]);

    $classic = PiggyBank::factory()->for($user)->classic()->withClassicReminder()->create();
    $classicRow = PiggyBankTransaction::factory()->create(['piggy_bank_id' => $classic->id, 'user_id' => $user->id]);
    $reminderSend = ClassicReminderSend::factory()->create(['piggy_bank_id' => $classic->id]);
    $event = PiggyBankEvent::factory()->create(['piggy_bank_id' => $classic->id]);
    $invite = PiggyBankInvite::factory()->create(['piggy_bank_id' => $classic->id]);

    $draft = cascadeDraft($user->id, null);
    $guestDraft = cascadeDraft(null, 'leaving.user@example.com');
    $strangersDraft = cascadeDraft(null, 'someone.else@example.com');

    $activityDay = UserActivityDay::factory()->create(['user_id' => $user->id]);
    $dashboardStat = UserDashboardStat::create([
        'user_id' => $user->id,
        'stat_type' => 'total_saved',
        'currency_breakdown' => ['EUR' => 100],
        'calculated_at' => now(),
    ]);
    $income = UserIncome::factory()->create(['user_id' => $user->id]);
    $giftGrant = PremiumGrant::factory()->for($user)->create();
    $purchaseGrant = PremiumGrant::factory()->for($user)->purchase()->create();
    $conversation = ChatConversation::factory()->create(['user_id' => $user->id]);
    $message = ChatMessage::factory()->create(['chat_conversation_id' => $conversation->id]);

    DB::table('password_reset_tokens')->insert([
        ['email' => $user->email, 'token' => 'leaving-token', 'created_at' => now()],
        ['email' => 'someone.else@example.com', 'token' => 'other-token', 'created_at' => now()],
    ]);
    $loginCode = cascadeLoginCode($user->email);
    $strangersLoginCode = cascadeLoginCode('someone.else@example.com');

    deleteAccountThrough($route, $user);

    expect(Vault::find($vault->id))->toBeNull()
        ->and(PiggyBank::whereIn('id', [$scheduled->id, $classic->id])->count())->toBe(0)
        ->and(ScheduledSaving::find($saving->id))->toBeNull()
        ->and(PiggyBankTransaction::whereIn('id', [$startingRow->id, $linkedRow->id, $classicRow->id])->count())->toBe(0)
        ->and(ClassicReminderSend::find($reminderSend->id))->toBeNull()
        ->and(PiggyBankEvent::find($event->id))->toBeNull()
        ->and(PiggyBankInvite::find($invite->id))->toBeNull()
        ->and(PiggyBankDraft::whereIn('id', [$draft->id, $guestDraft->id])->count())->toBe(0)
        ->and(UserActivityDay::find($activityDay->id))->toBeNull()
        ->and(UserDashboardStat::find($dashboardStat->id))->toBeNull()
        ->and(UserIncome::find($income->id))->toBeNull()
        ->and(PremiumGrant::whereIn('id', [$giftGrant->id, $purchaseGrant->id])->count())->toBe(0)
        ->and(ChatConversation::find($conversation->id))->toBeNull()
        ->and(ChatMessage::find($message->id))->toBeNull()
        ->and(DB::table('password_reset_tokens')->where('email', $user->email)->exists())->toBeFalse()
        ->and(LoginCode::find($loginCode->id))->toBeNull();

    expect(PiggyBankDraft::find($strangersDraft->id))->not->toBeNull()
        ->and(DB::table('password_reset_tokens')->where('email', 'someone.else@example.com')->exists())->toBeTrue()
        ->and(LoginCode::find($strangersLoginCode->id))->not->toBeNull();
})->with('deletion routes');

it('hands a shared piggy bank on and keeps the account\'s rows in piggy banks that survive', function (string $route) {
    $user = User::factory()->create();
    [$firstMember, $secondMember] = User::factory()->count(2)->create();
    $otherOwner = User::factory()->create();

    $owned = PiggyBank::factory()->for($user)->classic()->sharedWith($firstMember, $secondMember)->create();
    $ownedRow = PiggyBankTransaction::factory()->create(['piggy_bank_id' => $owned->id, 'user_id' => $user->id, 'amount' => 100]);
    PiggyBankTransaction::factory()->create(['piggy_bank_id' => $owned->id, 'user_id' => $firstMember->id, 'amount' => 50]);
    $pendingInvite = PiggyBankInvite::factory()->create(['piggy_bank_id' => $owned->id, 'created_by_user_id' => $user->id]);

    $joined = PiggyBank::factory()->for($otherOwner)->classic()->sharedWith($user)->create();
    PiggyBankTransaction::factory()->create(['piggy_bank_id' => $joined->id, 'user_id' => $otherOwner->id, 'amount' => 300]);
    $joinedRow = PiggyBankTransaction::factory()->create(['piggy_bank_id' => $joined->id, 'user_id' => $user->id, 'amount' => 200]);
    $acceptedInvite = PiggyBankInvite::factory()->create([
        'piggy_bank_id' => $joined->id,
        'accepted_by_user_id' => $user->id,
        'accepted_at' => now()->subDays(2),
        'token_encrypted' => null,
    ]);
    $usersEvent = PiggyBankEvent::factory()->create(['piggy_bank_id' => $joined->id, 'actor_user_id' => $user->id]);
    $givenGift = PremiumGrant::factory()->for($firstMember)->create(['granted_by' => $user->id]);

    deleteAccountThrough($route, $user);

    $owned->refresh();
    expect($owned->user_id)->toBe($firstMember->id)
        ->and($owned->members()->pluck('users.id')->all())->toBe([$secondMember->id])
        ->and($owned->events()->where('event_type', PiggyBankEventType::OwnershipTransferred)->exists())->toBeTrue()
        ->and(PiggyBankMember::where('user_id', $user->id)->exists())->toBeFalse();

    expect($ownedRow->fresh()->user_id)->toBeNull()
        ->and($joinedRow->fresh()->user_id)->toBeNull()
        ->and($owned->balance)->toEqual(150)
        ->and($joined->fresh()->balance)->toEqual(500);

    $pendingInvite->refresh();
    expect($pendingInvite->created_by_user_id)->toBeNull()
        ->and($pendingInvite->revoked_at)->not->toBeNull()
        ->and($acceptedInvite->fresh()->accepted_by_user_id)->toBeNull();

    expect($usersEvent->fresh()->actor_user_id)->toBeNull()
        ->and($joined->events()->where('event_type', PiggyBankEventType::MemberLeft)->exists())->toBeTrue();

    expect($givenGift->fresh())->not->toBeNull()
        ->and($givenGift->fresh()->granted_by)->toBeNull()
        ->and($firstMember->hasPremium())->toBeTrue();
})->with('deletion routes');
