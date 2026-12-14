<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Services\ClassicReminderService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Validator;

/*
 * Saving a classic savings reminder rule (#680): the one validation definition every form
 * uses, and ClassicReminderService::applyRule(), including decision 3 (a rule that would be
 * on at or past the target is stored off).
 */

function reminderErrors(array $input, string $currency = 'EUR'): array
{
    [$rules, $messages] = PiggyBank::classicReminderValidation($currency, $input);

    return Validator::make($input, $rules, $messages)->errors()->toArray();
}

function reminderInput(array $overrides = []): array
{
    return array_merge([
        'classic_reminder_enabled' => '1',
        'classic_reminder_amount' => '50.00',
        'classic_reminder_frequency' => 'weeks',
        'classic_reminder_weekday' => '5',
        'classic_reminder_day_of_month' => null,
    ], $overrides);
}

function applyReminder(PiggyBank $piggyBank, array $input): bool
{
    [$rules] = PiggyBank::classicReminderValidation($piggyBank->currency, $input);
    $validated = Validator::make($input, $rules)->validate();

    return app(ClassicReminderService::class)->applyRule($piggyBank, $validated);
}

function depositInto(PiggyBank $piggyBank, float $amount): void
{
    PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'user_id' => $piggyBank->user_id,
        'type' => 'manual_add',
        'amount' => $amount,
    ]);
}

describe('validation', function () {
    it('accepts a complete weekly and a complete monthly rule', function () {
        expect(reminderErrors(reminderInput()))->toBe([])
            ->and(reminderErrors(reminderInput([
                'classic_reminder_frequency' => 'months',
                'classic_reminder_weekday' => null,
                'classic_reminder_day_of_month' => '31',
            ])))->toBe([]);
    });

    it('requires the amount, the rhythm and the day while the switch is on', function (array $overrides, string $field, string $key) {
        expect(reminderErrors(reminderInput($overrides)))->toBe([$field => [__($key)]]);
    })->with([
        'no amount' => [['classic_reminder_amount' => null], 'classic_reminder_amount', 'classic_reminder_amount_required'],
        'no rhythm' => [['classic_reminder_frequency' => null, 'classic_reminder_weekday' => null], 'classic_reminder_frequency', 'classic_reminder_frequency_required'],
        'no weekday' => [['classic_reminder_weekday' => null], 'classic_reminder_weekday', 'classic_reminder_weekday_required'],
        'no day of month' => [['classic_reminder_frequency' => 'months', 'classic_reminder_weekday' => null], 'classic_reminder_day_of_month', 'classic_reminder_day_of_month_required'],
    ]);

    it('refuses values outside their range', function (array $overrides, string $field, string $key) {
        expect(reminderErrors(reminderInput($overrides)))->toBe([$field => [__($key)]]);
    })->with([
        'daily rhythm' => [['classic_reminder_frequency' => 'days'], 'classic_reminder_frequency', 'classic_reminder_frequency_required'],
        'weekday 8' => [['classic_reminder_weekday' => '8'], 'classic_reminder_weekday', 'classic_reminder_weekday_required'],
        'day 32' => [['classic_reminder_frequency' => 'months', 'classic_reminder_weekday' => null, 'classic_reminder_day_of_month' => '32'], 'classic_reminder_day_of_month', 'classic_reminder_day_of_month_required'],
        'zero amount' => [['classic_reminder_amount' => '0'], 'classic_reminder_amount', 'classic_reminder_amount_min'],
        'three decimals' => [['classic_reminder_amount' => '5.555'], 'classic_reminder_amount', 'classic_reminder_amount_invalid'],
    ]);

    it('asks for a whole amount in a currency without decimals', function () {
        expect(reminderErrors(reminderInput(['classic_reminder_amount' => '50.5']), 'XOF'))
            ->toBe(['classic_reminder_amount' => [__('classic_reminder_amount_invalid_whole')]]);
    });

    it('refuses an amount above the target while the switch is on', function () {
        expect(reminderErrors(reminderInput(['classic_target' => '500', 'classic_reminder_amount' => '600'])))
            ->toBe(['classic_reminder_amount' => [__('classic_reminder_amount_over_target')]]);
    });

    it('accepts an amount equal to the target, or with no target', function () {
        expect(reminderErrors(reminderInput(['classic_target' => '500', 'classic_reminder_amount' => '500'])))->toBe([])
            ->and(reminderErrors(reminderInput(['classic_target' => '', 'classic_reminder_amount' => '600'])))->toBe([])
            ->and(reminderErrors(reminderInput(['classic_reminder_amount' => '600'])))->toBe([]);
    });

    it('lets a switched-off rule keep an amount above the target', function () {
        expect(reminderErrors(reminderInput([
            'classic_reminder_enabled' => '0',
            'classic_target' => '500',
            'classic_reminder_amount' => '600',
        ])))->toBe([]);
    });

    it('requires nothing while the switch is off', function () {
        expect(reminderErrors([
            'classic_reminder_enabled' => '0',
            'classic_reminder_amount' => null,
            'classic_reminder_frequency' => null,
        ]))->toBe([]);
    });
});

describe('applyRule', function () {
    beforeEach(function () {
        Carbon::setTestNow('2026-10-12 10:00:00');
    });

    it('writes a weekly rule, clears the day of month and dates it now', function () {
        $piggyBank = PiggyBank::factory()->state(['currency' => 'EUR'])->classic()->create(['reminder_day_of_month' => 12]);

        $reachedTarget = applyReminder($piggyBank, reminderInput());
        $piggyBank->save();
        $piggyBank->refresh();

        expect($reachedTarget)->toBeFalse()
            ->and($piggyBank->classic_reminder_enabled)->toBeTrue()
            ->and($piggyBank->classic_reminder_amount)->toBe('50.00')
            ->and($piggyBank->classic_reminder_frequency)->toBe('weeks')
            ->and($piggyBank->reminder_weekday)->toBe(5)
            ->and($piggyBank->reminder_day_of_month)->toBeNull()
            ->and($piggyBank->classic_reminder_changed_at->equalTo(now()))->toBeTrue();
    });

    it('writes a monthly rule and clears the weekday', function () {
        $piggyBank = PiggyBank::factory()->state(['currency' => 'EUR'])->classic()->withClassicReminder()->create();

        applyReminder($piggyBank, reminderInput([
            'classic_reminder_frequency' => 'months',
            'classic_reminder_weekday' => '5',
            'classic_reminder_day_of_month' => '31',
        ]));

        expect($piggyBank->reminder_day_of_month)->toBe(31)
            ->and($piggyBank->reminder_weekday)->toBeNull();
    });

    it('keeps the fields and the date when the switch goes off', function () {
        $piggyBank = PiggyBank::factory()->state(['currency' => 'EUR'])->classic()->withClassicReminder('50.00', 'weeks', 5)->create();
        $changedAt = $piggyBank->classic_reminder_changed_at;

        applyReminder($piggyBank, reminderInput(['classic_reminder_enabled' => '0']));

        expect($piggyBank->classic_reminder_enabled)->toBeFalse()
            ->and($piggyBank->classic_reminder_amount)->toBe('50.00')
            ->and($piggyBank->reminder_weekday)->toBe(5)
            ->and($piggyBank->classic_reminder_changed_at->equalTo($changedAt))->toBeTrue();
    });

    it('leaves the date alone when an enabled rule is saved unchanged', function () {
        $piggyBank = PiggyBank::factory()->state(['currency' => 'EUR'])->classic()->withClassicReminder('50.00', 'weeks', 5)->create()->fresh();
        $changedAt = $piggyBank->classic_reminder_changed_at;

        applyReminder($piggyBank, reminderInput(['classic_reminder_amount' => '50']));

        expect($piggyBank->classic_reminder_changed_at->equalTo($changedAt))->toBeTrue();
    });

    it('moves the date when an enabled rule changes', function () {
        $piggyBank = PiggyBank::factory()->state(['currency' => 'EUR'])->classic()->withClassicReminder('50.00', 'weeks', 5)->create()->fresh();

        applyReminder($piggyBank, reminderInput(['classic_reminder_weekday' => '1']));

        expect($piggyBank->classic_reminder_changed_at->equalTo(now()))->toBeTrue();
    });

    it('moves the date when the switch goes back on', function () {
        $piggyBank = PiggyBank::factory()->state(['currency' => 'EUR'])->classic()->withClassicReminder('50.00', 'weeks', 5)
            ->create(['classic_reminder_enabled' => false])->fresh();

        applyReminder($piggyBank, reminderInput());

        expect($piggyBank->classic_reminder_enabled)->toBeTrue()
            ->and($piggyBank->classic_reminder_changed_at->equalTo(now()))->toBeTrue();
    });

    it('changes nothing when the switch is not submitted', function () {
        $piggyBank = PiggyBank::factory()->state(['currency' => 'EUR'])->classic()->withClassicReminder()->create()->fresh();

        $reachedTarget = app(ClassicReminderService::class)->applyRule($piggyBank, ['name' => 'Renamed']);

        expect($reachedTarget)->toBeFalse()
            ->and($piggyBank->isDirty())->toBeFalse();
    });

    it('stores the rule off when the balance already meets the target', function () {
        $piggyBank = PiggyBank::factory()->state(['currency' => 'EUR'])->classic()->withTarget(100)->create();
        depositInto($piggyBank, 100);

        $reachedTarget = applyReminder($piggyBank, reminderInput());

        expect($reachedTarget)->toBeTrue()
            ->and($piggyBank->classic_reminder_enabled)->toBeFalse()
            ->and($piggyBank->classic_reminder_amount)->toBe('50.00');
    });

    it('stores the rule off when the target is lowered to the balance', function () {
        $piggyBank = PiggyBank::factory()->state(['currency' => 'EUR'])->classic()->withTarget(500)->withClassicReminder()->create();
        depositInto($piggyBank, 200);

        $piggyBank->classic_target = 200;
        $reachedTarget = applyReminder($piggyBank, reminderInput());

        expect($reachedTarget)->toBeTrue()
            ->and($piggyBank->classic_reminder_enabled)->toBeFalse();
    });

    it('keeps the rule on while the balance is below the target', function () {
        $piggyBank = PiggyBank::factory()->state(['currency' => 'EUR'])->classic()->withTarget(500)->create();
        depositInto($piggyBank, 499.99);

        expect(applyReminder($piggyBank, reminderInput()))->toBeFalse()
            ->and($piggyBank->classic_reminder_enabled)->toBeTrue();
    });

    it('does not report the target when the rule is switched off anyway', function () {
        $piggyBank = PiggyBank::factory()->state(['currency' => 'EUR'])->classic()->withTarget(100)->create();
        depositInto($piggyBank, 100);

        expect(applyReminder($piggyBank, reminderInput(['classic_reminder_enabled' => '0'])))->toBeFalse();
    });
});
