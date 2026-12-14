<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\ScheduledSaving;
use App\Models\User;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

/**
 * The status guard on scheduled piggy banks (#469, fixed by #846).
 *
 * The page disables the checkboxes and the money form for a paused, cancelled or done
 * piggy bank, so only a stale tab or a hand-built request reaches these. Each refusal must
 * write no transaction and leave the status as it was. Helper names are prefixed because
 * Pest loads every test file into one global scope.
 *
 * @return array{0: User, 1: PiggyBank, 2: ScheduledSaving}
 */
function statusGuardPiggyBank(string $status, string $savingStatus, int $goal = 200): array
{
    $owner = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);

    $piggyBank = PiggyBank::factory()->create([
        'user_id' => $owner->id,
        'type' => 'scheduled',
        'selected_frequency' => 'months',
        'status' => $status,
        'currency' => 'USD',
        'starting_amount' => 0,
        'final_total' => $goal,
    ]);

    $saving = ScheduledSaving::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => 1,
        'saving_date' => '2026-09-30',
        'status' => $savingStatus,
        'amount' => 100.00,
        'archived' => false,
    ]);

    if ($savingStatus === 'saved') {
        $piggyBank->transactions()->create([
            'scheduled_saving_id' => $saving->id,
            'user_id' => $owner->id,
            'type' => 'scheduled_add',
            'amount' => 100,
        ]);
    }

    return [$owner, $piggyBank, $saving];
}

function statusGuardTick(User $owner, PiggyBank $piggyBank, ScheduledSaving $saving, string $status): TestResponse
{
    return actingAs($owner)
        ->patchJson(route('localized.scheduled-savings.update', ['locale' => 'en', 'periodicSaving' => $saving->id]), [
            'piggy_bank_id' => $piggyBank->id,
            'status' => $status,
            'amount' => 100,
        ]);
}

function statusGuardMoney(User $owner, PiggyBank $piggyBank, string $type): TestResponse
{
    return actingAs($owner)
        ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
        ->postJson("/en/piggy-banks/{$piggyBank->id}/add-remove-money", [
            'type' => $type,
            'amount' => 50,
        ]);
}

beforeEach(function () {
    app()->setLocale('en');
});

it('refuses an untick on a done piggy bank and keeps it done', function () {
    [$owner, $piggyBank, $saving] = statusGuardPiggyBank('done', 'saved');

    statusGuardTick($owner, $piggyBank, $saving, 'pending')
        ->assertUnprocessable()
        ->assertJson(['error' => __('piggy_bank_not_active')]);

    expect($piggyBank->fresh()->status)->toBe('done')
        ->and($saving->fresh()->status)->toBe('saved')
        ->and(PiggyBankTransaction::query()->count())->toBe(1);
});

it('refuses a tick on a piggy bank that is not active and writes no transaction', function (string $status) {
    [$owner, $piggyBank, $saving] = statusGuardPiggyBank($status, 'pending');

    statusGuardTick($owner, $piggyBank, $saving, 'saved')
        ->assertUnprocessable()
        ->assertJson(['error' => __('piggy_bank_not_active')]);

    expect($piggyBank->fresh()->status)->toBe($status)
        ->and($saving->fresh()->status)->toBe('pending')
        ->and(PiggyBankTransaction::query()->count())->toBe(0);
})->with(['paused', 'cancelled']);

it('refuses Add Money and Take Out Money on a scheduled piggy bank that is not active', function (string $status, string $type) {
    [$owner, $piggyBank] = statusGuardPiggyBank($status, 'saved');

    statusGuardMoney($owner, $piggyBank, $type)
        ->assertUnprocessable()
        ->assertJson(['status' => 'error', 'message' => __('piggy_bank_not_active')]);

    expect($piggyBank->fresh()->status)->toBe($status)
        ->and(PiggyBankTransaction::query()->count())->toBe(1);
})->with(['paused', 'cancelled', 'done'])->with(['manual_add', 'manual_withdraw']);

it('still marks an active piggy bank done when a tick reaches its goal', function () {
    [$owner, $piggyBank, $saving] = statusGuardPiggyBank('active', 'pending', 100);

    statusGuardTick($owner, $piggyBank, $saving, 'saved')
        ->assertOk()
        ->assertJson(['piggy_bank_status' => 'done']);

    expect($piggyBank->fresh()->status)->toBe('done')
        ->and($piggyBank->fresh()->actual_completed_at)->not->toBeNull();
});

it('still marks an active piggy bank done when Add Money reaches its goal', function () {
    [$owner, $piggyBank] = statusGuardPiggyBank('active', 'pending', 50);

    statusGuardMoney($owner, $piggyBank, 'manual_add')
        ->assertOk()
        ->assertJson(['piggy_bank_status' => 'done']);

    expect($piggyBank->fresh()->status)->toBe('done');
});

it('records one transaction when a saving that is already saved is ticked again', function () {
    [$owner, $piggyBank, $saving] = statusGuardPiggyBank('active', 'saved', 1000);

    statusGuardTick($owner, $piggyBank, $saving, 'saved')->assertOk();

    expect($saving->fresh()->status)->toBe('saved')
        ->and(PiggyBankTransaction::query()->count())->toBe(1);
});
