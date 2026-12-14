<?php

use App\Models\PiggyBank;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\Factory;

use function Pest\Laravel\actingAs;

/*
 * The classic savings reminder in the piggy bank settings card (#680): the one-line summary
 * at rest, and changing the rule through PiggyBankController::update(), including decision 3
 * and the lock on a done or cancelled piggy bank.
 */

beforeEach(function () {
    app()->setLocale('en');
    Carbon::setTestNow(Carbon::parse('2026-10-12 08:00:00', 'UTC'));
});

function reminderSettingsPayload(PiggyBank $piggyBank, array $overrides = []): array
{
    return array_merge([
        'name' => $piggyBank->name,
        'details' => $piggyBank->details,
        'vault_id' => null,
        'classic_target' => $piggyBank->classic_target === null ? '' : (string) $piggyBank->classic_target,
        'classic_reminder_enabled' => '1',
        'classic_reminder_amount' => '50.00',
        'classic_reminder_frequency' => 'weeks',
        'classic_reminder_weekday' => '5',
        'classic_reminder_day_of_month' => '',
    ], $overrides);
}

function eurClassicFor(User $user): Factory
{
    return PiggyBank::factory()->for($user)->state(['currency' => 'EUR'])->classic();
}

describe('summary', function () {
    it('describes a weekly, a monthly and a switched-off rule', function () {
        $user = User::factory()->create();

        expect(eurClassicFor($user)->withClassicReminder('50.00', 'weeks', 5)->create()->classicReminderSummary())->toBe('€50.00 every Friday')
            ->and(eurClassicFor($user)->withClassicReminder('25.00', 'months', 31)->create()->classicReminderSummary())->toBe('€25.00 on day 31 of every month')
            ->and(eurClassicFor($user)->withClassicReminder()->create(['classic_reminder_enabled' => false])->classicReminderSummary())->toBe(__('classic_reminder_summary_off'))
            ->and(eurClassicFor($user)->create()->classicReminderSummary())->toBe(__('classic_reminder_summary_off'));
    });

    it('says the target switched it off', function () {
        $user = User::factory()->create();
        $piggyBank = eurClassicFor($user)->withTarget(100)->withClassicReminder()->create(['classic_reminder_enabled' => false]);
        $piggyBank->transactions()->create(['user_id' => $user->id, 'type' => 'manual_add', 'amount' => 100]);

        expect($piggyBank->classicReminderSummary())->toBe(__('classic_reminder_summary_off_target'));
    });

    it('names the weekday in the page language', function () {
        app()->setLocale('fr');
        $piggyBank = eurClassicFor(User::factory()->create())->withClassicReminder('50.00', 'weeks', 5)->create();

        expect($piggyBank->classicReminderSummary())->toContain('chaque vendredi');
    });

    it('makes both amount fields whole numbers only, with the code beside them, for XOF', function () {
        $user = User::factory()->create();
        $piggyBank = PiggyBank::factory()->for($user)->classic()->withTarget(5000)->create(['currency' => 'XOF']);

        $html = actingAs($user)->get("/en/piggy-banks/$piggyBank->id")->assertOk()->getContent();

        expect(preg_match('/id="classic_target"[^>]*data-decimals="0"|data-decimals="0"[^>]*id="classic_target"/s', $html))->toBe(1)
            ->and(preg_match('/data-decimals="0"[^>]*inputmode="numeric"[^>]*id="classic_reminder_amount"/s', $html))->toBe(1)
            ->and(substr_count($html, '<span class="text-sm text-gray-500" data-currency-code>XOF</span>'))->toBe(1)
            ->and(substr_count($html, '<span class="text-sm text-gray-500">XOF</span>'))->toBe(1);
    });

    it('shows the summary in the settings card', function () {
        $user = User::factory()->create();
        $piggyBank = eurClassicFor($user)->withClassicReminder('50.00', 'weeks', 5)->create();

        actingAs($user)->get("/en/piggy-banks/$piggyBank->id")
            ->assertOk()
            ->assertSee(__('classic_reminder_edit_label'))
            ->assertSee('€50.00 every Friday');
    });

    it('labels day 31 of the monthly reminder as the last day of the month (#826)', function () {
        $user = User::factory()->create();
        $piggyBank = eurClassicFor($user)->withClassicReminder('50.00', 'months', 31)->create();

        actingAs($user)->get("/en/piggy-banks/$piggyBank->id")
            ->assertOk()
            ->assertSee('<option value="31">31 (last day of the month)</option>', false);
    });
});

describe('update', function () {
    it('sets a rule on a classic piggy bank', function () {
        $user = User::factory()->create();
        $piggyBank = eurClassicFor($user)->create();

        actingAs($user)
            ->put("/en/piggy-banks/$piggyBank->id", reminderSettingsPayload($piggyBank))
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $piggyBank->refresh();

        expect($piggyBank->classic_reminder_enabled)->toBeTrue()
            ->and($piggyBank->reminder_weekday)->toBe(5)
            ->and($piggyBank->classic_reminder_changed_at->equalTo(now()))->toBeTrue();
    });

    it('switches a rule off and keeps its fields', function () {
        $user = User::factory()->create();
        $piggyBank = eurClassicFor($user)->withClassicReminder('50.00', 'weeks', 5)->create();

        actingAs($user)
            ->put("/en/piggy-banks/$piggyBank->id", reminderSettingsPayload($piggyBank, ['classic_reminder_enabled' => '0']))
            ->assertSessionHasNoErrors();

        $piggyBank->refresh();

        expect($piggyBank->classic_reminder_enabled)->toBeFalse()
            ->and($piggyBank->classic_reminder_amount)->toBe('50.00')
            ->and($piggyBank->reminder_weekday)->toBe(5);
    });

    it('leaves the rule alone when its fields are not sent', function () {
        $user = User::factory()->create();
        $piggyBank = eurClassicFor($user)->withClassicReminder('50.00', 'weeks', 5)->create();
        $changedAt = $piggyBank->fresh()->classic_reminder_changed_at;

        actingAs($user)
            ->put("/en/piggy-banks/$piggyBank->id", ['name' => 'Renamed', 'details' => null, 'vault_id' => null])
            ->assertSessionHasNoErrors();

        $piggyBank->refresh();

        expect($piggyBank->name)->toBe('Renamed')
            ->and($piggyBank->classic_reminder_enabled)->toBeTrue()
            ->and($piggyBank->classic_reminder_changed_at->equalTo($changedAt))->toBeTrue();
    });

    it('refuses an incomplete rule and reopens the card', function () {
        $user = User::factory()->create();
        $piggyBank = eurClassicFor($user)->create();

        actingAs($user)
            ->from("/en/piggy-banks/$piggyBank->id")
            ->put("/en/piggy-banks/$piggyBank->id", reminderSettingsPayload($piggyBank, ['classic_reminder_amount' => '']))
            ->assertSessionHasErrors(['classic_reminder_amount' => __('classic_reminder_amount_required')]);

        expect($piggyBank->fresh()->classic_reminder_enabled)->toBeFalse();

        actingAs($user)->get("/en/piggy-banks/$piggyBank->id")
            ->assertSee('editing: true', false)
            ->assertSee(__('classic_reminder_amount_required'));
    });

    it('refuses an amount above the target, comparing with the whole target', function () {
        $user = User::factory()->create();
        $piggyBank = eurClassicFor($user)->withTarget(500)->create();
        $piggyBank->transactions()->create(['user_id' => $user->id, 'type' => 'manual_add', 'amount' => 480]);

        actingAs($user)
            ->put("/en/piggy-banks/$piggyBank->id", reminderSettingsPayload($piggyBank, ['classic_reminder_amount' => '600']))
            ->assertSessionHasErrors(['classic_reminder_amount' => __('classic_reminder_amount_over_target')]);

        // €50 is more than the €20 left, but within the target, so it is a normal habit
        actingAs($user)
            ->put("/en/piggy-banks/$piggyBank->id", reminderSettingsPayload($piggyBank, ['classic_reminder_amount' => '50']))
            ->assertSessionHasNoErrors();

        expect($piggyBank->fresh()->classic_reminder_enabled)->toBeTrue();
    });

    it('stores the rule off with a warning when the balance already meets the target', function () {
        $user = User::factory()->create();
        $piggyBank = eurClassicFor($user)->withTarget(100)->create();
        $piggyBank->transactions()->create(['user_id' => $user->id, 'type' => 'manual_add', 'amount' => 100]);

        actingAs($user)
            ->put("/en/piggy-banks/$piggyBank->id", reminderSettingsPayload($piggyBank))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('warning', __('classic_reminder_target_reached_on_save'))
            ->assertSessionMissing('success');

        expect($piggyBank->fresh()->classic_reminder_enabled)->toBeFalse();
    });

    it('stores the rule off when the target is lowered to the balance', function () {
        $user = User::factory()->create();
        $piggyBank = eurClassicFor($user)->withTarget(500)->withClassicReminder()->create();
        $piggyBank->transactions()->create(['user_id' => $user->id, 'type' => 'manual_add', 'amount' => 200]);

        actingAs($user)
            ->put("/en/piggy-banks/$piggyBank->id", reminderSettingsPayload($piggyBank, ['classic_target' => '200']))
            ->assertSessionHas('warning', __('classic_reminder_target_reached_on_save'));

        expect($piggyBank->fresh()->classic_reminder_enabled)->toBeFalse()
            ->and((float) $piggyBank->fresh()->classic_target)->toBe(200.0);
    });

    it('turns the rule back on once the target is raised', function () {
        $user = User::factory()->create();
        $piggyBank = eurClassicFor($user)->withTarget(100)->withClassicReminder()->create(['classic_reminder_enabled' => false]);
        $piggyBank->transactions()->create(['user_id' => $user->id, 'type' => 'manual_add', 'amount' => 100]);

        actingAs($user)
            ->put("/en/piggy-banks/$piggyBank->id", reminderSettingsPayload($piggyBank, ['classic_target' => '1000']))
            ->assertSessionHas('success');

        expect($piggyBank->fresh()->classic_reminder_enabled)->toBeTrue();
    });

    it('refuses a changed rule on a done or cancelled piggy bank', function (string $status) {
        $user = User::factory()->create();
        $piggyBank = eurClassicFor($user)->withClassicReminder('50.00', 'weeks', 5)->create([
            'status' => $status,
            'classic_reminder_enabled' => false,
        ]);

        actingAs($user)
            ->put("/en/piggy-banks/$piggyBank->id", reminderSettingsPayload($piggyBank))
            ->assertSessionHasErrors(['classic_reminder_enabled' => __('classic_reminder_locked_status')]);

        expect($piggyBank->fresh()->classic_reminder_enabled)->toBeFalse();
    })->with(['done', 'cancelled']);

    it('still saves a done piggy bank whose disabled reminder fields are not sent', function () {
        $user = User::factory()->create();
        $piggyBank = eurClassicFor($user)->withClassicReminder()->create(['status' => 'done', 'classic_reminder_enabled' => false]);

        actingAs($user)
            ->put("/en/piggy-banks/$piggyBank->id", ['name' => 'Renamed', 'details' => null, 'vault_id' => null])
            ->assertSessionHasNoErrors();

        expect($piggyBank->fresh()->name)->toBe('Renamed');
    });

    it('ignores reminder fields on a scheduled piggy bank', function () {
        $user = User::factory()->create();
        $piggyBank = PiggyBank::factory()->for($user)->create(['currency' => 'EUR', 'status' => 'active']);

        actingAs($user)
            ->put("/en/piggy-banks/$piggyBank->id", reminderSettingsPayload($piggyBank, ['classic_reminder_amount' => '']))
            ->assertSessionHasNoErrors();

        expect($piggyBank->fresh()->classic_reminder_enabled)->toBeFalse();
    });
});
