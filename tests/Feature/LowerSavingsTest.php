<?php

use App\Enums\PiggyBankEventType;
use App\Enums\SavingsLoweredSource;
use App\Mail\SavingReminderMail;
use App\Models\PiggyBank;
use App\Models\PiggyBankEvent;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Services\ScheduledSavingSkipService;
use App\Services\ScheduleForecastService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Blade;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

/**
 * Lowering the pending savings when the plan would end above the goal (#1105).
 *
 * Helper names are prefixed because Pest loads every test file into one global scope.
 */
beforeEach(function () {
    app()->setLocale('en');
});

/**
 * Unsaved pending savings with these amounts, in due-date order.
 *
 * @param  array<int, string>  $amounts
 * @return Collection<int, ScheduledSaving>
 */
function lowerSavingsPending(array $amounts): Collection
{
    return collect($amounts)->map(fn (string $amount) => new ScheduledSaving(['amount' => $amount]));
}

/**
 * @param  array<int, string>  $amounts
 * @return array<int, int>|null
 */
function lowerSavingsCuts(array $amounts, int $surplusMinor): ?array
{
    return app(ScheduledSavingSkipService::class)->lowerCuts(lowerSavingsPending($amounts), $surplusMinor);
}

describe('the split', function () {
    it('cuts the 12,000 example to 8 savings of 583 and 4 of 584', function () {
        $cuts = lowerSavingsCuts(array_fill(0, 12, '1000.00'), 500000);

        expect($cuts)->toBe([...array_fill(0, 8, 41700), ...array_fill(0, 4, 41600)])
            ->and(array_sum($cuts))->toBe(500000);
    });

    it('takes the same share off every saving of an uneven plan', function () {
        $cuts = lowerSavingsCuts([...array_fill(0, 4, '1500.00'), ...array_fill(0, 6, '1000.00')], 300000);

        expect($cuts)->toBe([...array_fill(0, 4, 37500), ...array_fill(0, 6, 25000)]);
    });

    it('keeps the total exact on a plan whose last saving is a quarter of the others', function () {
        $amounts = [...array_fill(0, 10, '1000.00'), '300.00'];
        $cuts = lowerSavingsCuts($amounts, 400000);

        expect($cuts)->not->toBeNull()
            ->and(array_sum($cuts))->toBe(400000);

        foreach ($amounts as $index => $amount) {
            expect($cuts[$index])->toBeGreaterThanOrEqual(0)
                ->and($cuts[$index] % 100)->toBe(0)
                ->and((int) ($amount * 100) - $cuts[$index])->toBeGreaterThanOrEqual(100);
        }

        // 1,000 loses 388 or 389 and 300 loses 116 or 117: the same share, in whole units
        expect($cuts[10])->toBeLessThan($cuts[0]);
    });

    it('gives the units left over to the largest remainders, the earliest first on a tie', function () {
        // 10 units over three equal savings: 3 each, and the one left goes to the first
        expect(lowerSavingsCuts(['100.00', '100.00', '100.00'], 1000))->toBe([400, 300, 300]);

        // 5 units over 30 and 70: 1.5 and 3.5, so both round down and the tie goes to the first
        expect(lowerSavingsCuts(['30.00', '70.00'], 500))->toBe([200, 300]);

        // 4 units over 10, 10 and 30: remainders 0.8, 0.8 and 0.4, so the first two get one each
        expect(lowerSavingsCuts(['10.00', '10.00', '30.00'], 400))->toBe([100, 100, 200]);
    });

    it('takes the cents of the surplus off the final saving', function () {
        $cuts = lowerSavingsCuts(array_fill(0, 12, '1000.00'), 500050);

        expect($cuts)->toBe([...array_fill(0, 8, 41700), ...array_fill(0, 3, 41600), 41650])
            ->and(array_sum($cuts))->toBe(500050);
    });

    it('is not offered when a saving would end under one unit', function (array $amounts, int $surplusMinor) {
        expect(lowerSavingsCuts($amounts, $surplusMinor))->toBeNull();
    })->with([
        '40 savings of 10 with 380 added' => [array_fill(0, 40, '10.00'), 38000],
        'the cents would leave a final saving of 1 at 0.50' => [['1000.00', '1.00'], 50050],
        'a surplus as large as the pending total' => [['100.00', '100.00'], 20000],
        'a surplus larger than the pending total' => [['100.00', '100.00'], 30000],
    ]);

    it('leaves a saving of 1 as it is beside a saving of 1,000 when the surplus has no cents', function () {
        // The small saving's share rounds down to nothing, so it keeps its one unit
        expect(lowerSavingsCuts(['1000.00', '1.00'], 50000))->toBe([50000, 0]);
    });

    it('is not offered for a surplus under one unit, or with nothing pending', function () {
        expect(lowerSavingsCuts(['1000.00', '1000.00'], 99))->toBeNull()
            ->and(lowerSavingsCuts(['1000.00', '1000.00'], 0))->toBeNull()
            ->and(lowerSavingsCuts(['1000.00', '1000.00'], -500))->toBeNull()
            ->and(lowerSavingsCuts([], 50000))->toBeNull();
    });

    it('cuts whole units for a currency without decimals', function () {
        // JPY amounts are stored with .00, so a surplus in JPY never carries cents
        $cuts = lowerSavingsCuts(['10000.00', '10000.00', '10000.00'], 1000000);

        expect($cuts)->toBe([333400, 333300, 333300]);
    });

    it('stays exact where an amount times the surplus passes 64 bits', function () {
        // 12 savings of IDR 9,000,000,000,000 and a surplus of IDR 50,000,000,000,000
        $cuts = lowerSavingsCuts(array_fill(0, 12, '9000000000000.00'), 5000000000000000);

        expect($cuts)->toBe([...array_fill(0, 8, 416666666666700), ...array_fill(0, 4, 416666666666600)])
            ->and(array_sum($cuts))->toBe(5000000000000000);
    });
});

describe('the detail for the dialogs', function () {
    /**
     * Unsaved pending savings a month apart from 26 November 2026, with these amounts.
     *
     * @param  array<int, string>  $amounts
     * @return Collection<int, ScheduledSaving>
     */
    function lowerSavingsDated(array $amounts): Collection
    {
        return collect($amounts)->values()->map(fn (string $amount, int $index) => new ScheduledSaving([
            'amount' => $amount,
            'saving_date' => Carbon::parse('2026-11-26')->addMonthsNoOverflow($index)->toDateString(),
        ]));
    }

    /**
     * @param  array<int, string>  $amounts
     * @return array<string, mixed>|null
     */
    function lowerSavingsDetail(array $amounts, int $surplusMinor, string $currency = 'EUR'): ?array
    {
        return app(ScheduledSavingSkipService::class)->lowerDetail(lowerSavingsDated($amounts), $surplusMinor, $currency);
    }

    it('puts the 12,000 example into one sentence and two groups', function () {
        expect(lowerSavingsDetail(array_fill(0, 12, '1000.00'), 500000))->toBe([
            'sentence' => '12 savings go down by €416.00 or €417.00.',
            'show' => 'See the new amounts',
            'hide' => 'Hide the new amounts',
            'from' => 'From 26 November 2026',
            'groups' => [
                ['label' => '8 savings', 'now' => '€1,000.00', 'new' => '€583.00'],
                ['label' => '4 savings', 'now' => '€1,000.00', 'new' => '€584.00'],
            ],
            'more' => null,
            'count' => 12,
        ]);
    });

    it('says one saving goes down when a single saving is pending', function () {
        $detail = lowerSavingsDetail(['1000.00'], 40000);

        expect($detail['sentence'])->toBe('1 saving goes down by €400.00.')
            ->and($detail['show'])->toBe('See the new amount')
            ->and($detail['hide'])->toBe('Hide the new amount')
            ->and($detail['groups'])->toBe([['label' => '1 saving', 'now' => '€1,000.00', 'new' => '€600.00']])
            ->and($detail['count'])->toBe(1);
    });

    it('names one decrease when every saving loses the same amount', function () {
        $detail = lowerSavingsDetail(array_fill(0, 4, '1000.00'), 100000);

        expect($detail['sentence'])->toBe('4 savings go down by €250.00.')
            ->and($detail['groups'])->toBe([['label' => '4 savings', 'now' => '€1,000.00', 'new' => '€750.00']]);
    });

    it('says "or" for the two decreases of the uneven plan in the mockup', function () {
        $detail = lowerSavingsDetail([...array_fill(0, 4, '1500.00'), ...array_fill(0, 6, '1000.00')], 300000);

        expect($detail['sentence'])->toBe('10 savings go down by €250.00 or €375.00.')
            ->and($detail['groups'])->toBe([
                ['label' => '4 savings', 'now' => '€1,500.00', 'new' => '€1,125.00'],
                ['label' => '6 savings', 'now' => '€1,000.00', 'new' => '€750.00'],
            ]);
    });

    it('gives a range for three or more different decreases', function () {
        $detail = lowerSavingsDetail(['1500.00', '1000.00', '500.00'], 60000);

        expect($detail['sentence'])->toBe('3 savings go down by €100.00 to €300.00.');
    });

    it('counts only the savings that go down and starts from the first of them', function () {
        // The saving of 1 loses nothing beside the saving of 1,000
        $detail = lowerSavingsDetail(['1.00', '1000.00'], 50000);

        expect($detail['sentence'])->toBe('1 saving goes down by €500.00.')
            ->and($detail['from'])->toBe('From 26 December 2026')
            ->and($detail['groups'])->toBe([['label' => '1 saving', 'now' => '€1,000.00', 'new' => '€500.00']])
            ->and($detail['count'])->toBe(1);
    });

    it('returns the first three groups and counts the savings in the rest', function () {
        $five = lowerSavingsDetail(['500.00', '400.00', '300.00', '200.00', '100.00'], 15000);
        $four = lowerSavingsDetail(['500.00', '400.00', '300.00', '200.00'], 14000);

        expect($five['groups'])->toHaveCount(3)
            ->and($five['groups'][2])->toBe(['label' => '1 saving', 'now' => '€300.00', 'new' => '€270.00'])
            ->and($five['more'])->toBe('And 2 more savings.')
            ->and($five['count'])->toBe(5)
            ->and($four['more'])->toBe('And 1 more saving.');
    });

    it('formats a currency without decimals with no cents', function () {
        $detail = lowerSavingsDetail(['10000.00', '10000.00', '10000.00'], 1000000, 'JPY');

        expect($detail['sentence'])->toBe('3 savings go down by ¥3,333 or ¥3,334.')
            ->and($detail['groups'][0])->toBe(['label' => '1 saving', 'now' => '¥10,000', 'new' => '¥6,666']);
    });

    it('writes the sentence in French and Turkish', function (string $locale, string $expected) {
        app()->setLocale($locale);

        expect(lowerSavingsDetail(array_fill(0, 12, '1000.00'), 500000)['sentence'])->toContain($expected);
    })->with([
        ['fr', '12 versements baissent de'],
        ['tr', 'azalır'],
    ]);

    it('returns nothing when the lowering is not offered', function () {
        expect(lowerSavingsDetail(array_fill(0, 40, '10.00'), 38000))->toBeNull()
            ->and(lowerSavingsDetail(['1000.00', '1.00'], 50050))->toBeNull()
            ->and(lowerSavingsDetail(['1000.00'], 99))->toBeNull();
    });
});

describe('lowering the savings', function () {
    beforeEach(function () {
        Carbon::setTestNow(Carbon::parse('2026-11-10 12:00:00', 'UTC'));
    });

    afterEach(function () {
        Carbon::setTestNow();
    });

    /**
     * An active monthly piggy bank whose savings are all pending, a month apart from 26 November 2026,
     * with a goal equal to their total.
     *
     * @param  array<int, string>  $amounts
     * @param  array<string, mixed>  $attributes
     * @return array{0: User, 1: PiggyBank}
     */
    function lowerSavingsPiggyBank(array $amounts, array $attributes = []): array
    {
        $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);

        $piggyBank = PiggyBank::factory()->for($user)->create([
            'type' => 'scheduled',
            'status' => 'active',
            'selected_frequency' => 'months',
            'currency' => 'EUR',
            'starting_amount' => null,
            'final_total' => array_sum($amounts),
            ...$attributes,
        ]);

        foreach (array_values($amounts) as $index => $amount) {
            ScheduledSaving::factory()->create([
                'piggy_bank_id' => $piggyBank->id,
                'saving_number' => $index + 1,
                'saving_date' => Carbon::parse('2026-11-26')->addMonthsNoOverflow($index)->toDateString(),
                'status' => 'pending',
                'amount' => $amount,
                'archived' => false,
            ]);
        }

        return [$user, $piggyBank];
    }

    function lowerSavingsAddExtra(PiggyBank $piggyBank, string $amount): void
    {
        $piggyBank->transactions()->create([
            'user_id' => $piggyBank->user_id,
            'type' => 'manual_add',
            'amount' => $amount,
        ]);
    }

    /**
     * @return array<int, string> The pending amounts in due-date order
     */
    function lowerSavingsAmounts(PiggyBank $piggyBank): array
    {
        return $piggyBank->scheduledSavings()
            ->where('status', 'pending')
            ->orderBy('saving_date')
            ->orderBy('saving_number')
            ->pluck('amount')
            ->map(fn ($amount) => (string) $amount)
            ->all();
    }

    it('lowers the 12,000 example to 8 savings of 583 and 4 of 584 and ends at the goal', function () {
        [, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 12, '1000.00'));
        lowerSavingsAddExtra($piggyBank, '5000.00');

        $result = app(ScheduleForecastService::class)->lowerSavings($piggyBank, SavingsLoweredSource::Strip);

        $piggyBank = $piggyBank->fresh();
        $forecast = app(ScheduleForecastService::class)->forecast($piggyBank);

        expect(lowerSavingsAmounts($piggyBank))->toBe([...array_fill(0, 8, '583.00'), ...array_fill(0, 4, '584.00')])
            ->and($piggyBank->current_goal)->toBe(12000.0)
            ->and($piggyBank->finalSaving()->saving_date->toDateString())->toBe('2027-10-26')
            ->and($forecast['state'])->toBe(ScheduleForecastService::ON_TRACK)
            ->and($piggyBank->transactions()->count())->toBe(1)
            ->and($piggyBank->balance)->toBe(5000.0)
            ->and($result['savings'])->toHaveCount(12)
            ->and(array_sum($result['cuts']))->toBe(500000);
    });

    it('lowers overdue and due-today savings too', function () {
        [, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 12, '1000.00'));
        lowerSavingsAddExtra($piggyBank, '5000.00');

        // Savings 1 and 2 are overdue and saving 3 is due today
        Carbon::setTestNow(Carbon::parse('2027-01-26 12:00:00', 'UTC'));

        app(ScheduleForecastService::class)->lowerSavings($piggyBank, SavingsLoweredSource::Strip);

        expect(lowerSavingsAmounts($piggyBank))->toBe([...array_fill(0, 8, '583.00'), ...array_fill(0, 4, '584.00')]);
    });

    it('leaves saved, skipped and archived savings as they are', function () {
        [, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 6, '1000.00'));
        $savings = $piggyBank->scheduledSavings()->orderBy('saving_number')->get();
        $savings[0]->update(['status' => 'saved']);
        $piggyBank->transactions()->create(['user_id' => $piggyBank->user_id, 'scheduled_saving_id' => $savings[0]->id, 'type' => 'scheduled_add', 'amount' => '1000.00']);
        $savings[1]->update(['status' => 'skipped']);
        $savings[2]->update(['archived' => true]);
        // Goal 6,000, 1,000 saved, 3 pending of 1,000: 2,000 short, so 3,500 extra leaves 1,500 over
        lowerSavingsAddExtra($piggyBank, '3500.00');

        app(ScheduleForecastService::class)->lowerSavings($piggyBank, SavingsLoweredSource::Strip);

        expect($piggyBank->scheduledSavings()->orderBy('saving_number')->pluck('amount')->map(fn ($amount) => (string) $amount)->all())
            ->toBe(['1000.00', '1000.00', '1000.00', '500.00', '500.00', '500.00']);
    });

    it('ends an uneven plan with a surplus in cents exactly at what is left to save', function () {
        $before = [...array_fill(0, 10, '1000.00'), '300.00'];
        [, $piggyBank] = lowerSavingsPiggyBank($before);
        lowerSavingsAddExtra($piggyBank, '4000.50');

        app(ScheduleForecastService::class)->lowerSavings($piggyBank, SavingsLoweredSource::Strip);

        $after = lowerSavingsAmounts($piggyBank);
        $piggyBank = $piggyBank->fresh();

        expect(round(array_sum($after), 2))->toBe($piggyBank->remaining_amount)
            ->and($piggyBank->remaining_amount)->toBe(6299.5)
            ->and(app(ScheduleForecastService::class)->gapMinor($piggyBank))->toBe(0);

        foreach ($after as $index => $amount) {
            expect((float) $amount)->toBeLessThanOrEqual((float) $before[$index])
                ->and((float) $amount)->toBeGreaterThanOrEqual(1.0);
        }

        // Whole units everywhere, and the 50 cents come off the final saving
        expect(array_slice($after, 0, 10))->each->toEndWith('.00')
            ->and($after[10])->toEndWith('.50');
    });

    it('lowers a currency without decimals in whole units', function () {
        [, $piggyBank] = lowerSavingsPiggyBank(['10000.00', '10000.00', '10000.00'], ['currency' => 'JPY']);
        lowerSavingsAddExtra($piggyBank, '10000.00');

        app(ScheduleForecastService::class)->lowerSavings($piggyBank, SavingsLoweredSource::Strip);

        expect(lowerSavingsAmounts($piggyBank))->toBe(['6666.00', '6667.00', '6667.00']);
    });

    it('records one savings_lowered event with the pending total before and after', function () {
        [, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 12, '1000.00'));
        lowerSavingsAddExtra($piggyBank, '5000.00');

        app(ScheduleForecastService::class)->lowerSavings($piggyBank, SavingsLoweredSource::Strip);

        $event = PiggyBankEvent::sole();

        expect($event->event_type)->toBe(PiggyBankEventType::SavingsLowered)
            ->and($event->piggy_bank_id)->toBe($piggyBank->id)
            ->and($event->scheduled_saving_id)->toBeNull()
            ->and($event->old_values)->toEqual(['pending_total' => 12000.0])
            ->and($event->new_values)->toEqual(['pending_total' => 7000.0])
            ->and($event->context)->toEqual(['amount' => 5000.0, 'count' => 12, 'source' => 'strip']);
    });

    it('writes the source it was asked from into the event', function () {
        [, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 12, '1000.00'));
        lowerSavingsAddExtra($piggyBank, '5000.00');

        app(ScheduleForecastService::class)->lowerSavings($piggyBank, SavingsLoweredSource::AddMoney);

        expect(PiggyBankEvent::sole()->context['source'])->toBe('add_money');
    });

    it('refuses a second lowering and changes nothing', function () {
        [, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 12, '1000.00'));
        lowerSavingsAddExtra($piggyBank, '5000.00');
        $service = app(ScheduleForecastService::class);

        $service->lowerSavings($piggyBank, SavingsLoweredSource::Strip);
        $afterFirst = lowerSavingsAmounts($piggyBank);

        expect(fn () => $service->lowerSavings($piggyBank, SavingsLoweredSource::Strip))
            ->toThrow(InvalidArgumentException::class, 'Your plan already reaches your goal.')
            ->and(lowerSavingsAmounts($piggyBank))->toBe($afterFirst)
            ->and(PiggyBankEvent::count())->toBe(1);
    });

    it('refuses when a saving would end under one unit, and changes nothing', function (array $amounts, string $extra) {
        [, $piggyBank] = lowerSavingsPiggyBank($amounts);
        lowerSavingsAddExtra($piggyBank, $extra);

        expect(fn () => app(ScheduleForecastService::class)->lowerSavings($piggyBank, SavingsLoweredSource::Strip))
            ->toThrow(InvalidArgumentException::class, 'Your plan was not changed.')
            ->and(lowerSavingsAmounts($piggyBank))->toBe($amounts)
            ->and(PiggyBankEvent::count())->toBe(0);
    })->with([
        '40 savings of 10 with 380 added' => [array_fill(0, 40, '10.00'), '380.00'],
        'a saving of 1 beside 1,000 with the plan halved' => [['1000.00', '1.00'], '500.50'],
    ]);

    it('refuses a plan with no surplus of a whole unit, saying it already reaches the goal', function (string $extra) {
        [, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 3, '100.00'));
        if ($extra !== '0') {
            lowerSavingsAddExtra($piggyBank, $extra);
        }

        expect(fn () => app(ScheduleForecastService::class)->lowerSavings($piggyBank, SavingsLoweredSource::Strip))
            ->toThrow(InvalidArgumentException::class, 'Your plan already reaches your goal.')
            ->and(lowerSavingsAmounts($piggyBank))->toBe(['100.00', '100.00', '100.00']);
    })->with([
        'on track' => ['0'],
        '50 cents ahead' => ['0.50'],
    ]);

    it('refuses a piggy bank that is not an active scheduled one', function (array $attributes) {
        [, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 3, '100.00'), $attributes);
        lowerSavingsAddExtra($piggyBank, '50.00');

        expect(fn () => app(ScheduleForecastService::class)->lowerSavings($piggyBank, SavingsLoweredSource::Strip))
            ->toThrow(InvalidArgumentException::class, "This piggy bank can't be changed right now.")
            ->and(lowerSavingsAmounts($piggyBank))->toBe(['100.00', '100.00', '100.00']);
    })->with([
        'paused' => [['status' => 'paused']],
        'classic' => [['type' => 'classic']],
    ]);

    it('shows the lowered amount in a reminder mail built afterwards', function () {
        [$user, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 12, '1000.00'));
        lowerSavingsAddExtra($piggyBank, '5000.00');
        $saving = $piggyBank->scheduledSavings()->where('saving_number', 1)->sole();

        app(ScheduleForecastService::class)->lowerSavings($piggyBank, SavingsLoweredSource::Strip);

        $html = (new SavingReminderMail($user, $piggyBank->fresh(), $saving->fresh()))->render();

        expect($html)->toContain('€583.00')
            ->and($html)->not->toContain('€1,000.00');
    });
});

describe('the strip\'s endpoint', function () {
    beforeEach(function () {
        Carbon::setTestNow(Carbon::parse('2026-11-10 12:00:00', 'UTC'));
    });

    afterEach(function () {
        Carbon::setTestNow();
    });

    function lowerSavingsPost(User $user, PiggyBank $piggyBank): TestResponse
    {
        $url = route('localized.piggy-banks.lower-savings.en', ['locale' => 'en', 'piggy_id' => $piggyBank->id]);

        return actingAs($user)->postJson($url);
    }

    it('lowers the savings and answers with the message', function () {
        [$user, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 12, '1000.00'));
        lowerSavingsAddExtra($piggyBank, '5000.00');

        lowerSavingsPost($user, $piggyBank)
            ->assertOk()
            ->assertExactJson(['message' => 'Your savings are lower now. They add up to your goal.']);

        expect(lowerSavingsAmounts($piggyBank))->toBe([...array_fill(0, 8, '583.00'), ...array_fill(0, 4, '584.00')])
            ->and($piggyBank->transactions()->count())->toBe(1)
            ->and(PiggyBankEvent::sole()->context['source'])->toBe('strip');
    });

    it('answers a second submit with 422 and changes nothing', function () {
        [$user, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 12, '1000.00'));
        lowerSavingsAddExtra($piggyBank, '5000.00');

        lowerSavingsPost($user, $piggyBank)->assertOk();
        $afterFirst = lowerSavingsAmounts($piggyBank);

        lowerSavingsPost($user, $piggyBank)
            ->assertUnprocessable()
            ->assertExactJson(['error' => 'Your plan already reaches your goal.']);

        expect(lowerSavingsAmounts($piggyBank))->toBe($afterFirst)
            ->and(PiggyBankEvent::count())->toBe(1);
    });

    it('answers 422 when a saving would end under one unit', function (array $amounts, string $extra) {
        [$user, $piggyBank] = lowerSavingsPiggyBank($amounts);
        lowerSavingsAddExtra($piggyBank, $extra);

        lowerSavingsPost($user, $piggyBank)->assertUnprocessable()->assertJson(['error' => 'Your plan was not changed.']);

        expect(lowerSavingsAmounts($piggyBank))->toBe($amounts);
    })->with([
        '40 savings of 10 with 380 added' => [array_fill(0, 40, '10.00'), '380.00'],
        'a saving of 1 beside 1,000 with the plan halved' => [['1000.00', '1.00'], '500.50'],
    ]);

    it('answers 422 on a paused piggy bank', function () {
        [$user, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 3, '100.00'), ['status' => 'paused']);
        lowerSavingsAddExtra($piggyBank, '50.00');

        lowerSavingsPost($user, $piggyBank)->assertUnprocessable()->assertJson(['error' => "This piggy bank can't be changed right now."]);
    });

    it('forbids lowering on another user\'s piggy bank', function () {
        [, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 3, '100.00'));
        lowerSavingsAddExtra($piggyBank, '50.00');

        lowerSavingsPost(User::factory()->create(), $piggyBank)->assertForbidden();

        expect(lowerSavingsAmounts($piggyBank))->toBe(['100.00', '100.00', '100.00']);
    });

    it('sends a guest to sign in', function () {
        [, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 3, '100.00'));
        lowerSavingsAddExtra($piggyBank, '50.00');

        $this->postJson(route('localized.piggy-banks.lower-savings.en', ['locale' => 'en', 'piggy_id' => $piggyBank->id]))
            ->assertRedirect();

        expect(lowerSavingsAmounts($piggyBank))->toBe(['100.00', '100.00', '100.00']);
    });
});

describe('adding money with a plan choice', function () {
    beforeEach(function () {
        Carbon::setTestNow(Carbon::parse('2026-11-10 12:00:00', 'UTC'));
    });

    afterEach(function () {
        Carbon::setTestNow();
    });

    /**
     * @param  array<string, mixed>  $body
     */
    function lowerSavingsPreview(User $user, PiggyBank $piggyBank, array $body): TestResponse
    {
        $url = localizedRoute('localized.piggy-banks.add-remove-money.preview', ['piggy_id' => $piggyBank->id], 'en');

        return actingAs($user)->postJson($url, $body);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    function lowerSavingsMove(User $user, PiggyBank $piggyBank, array $body): TestResponse
    {
        return actingAs($user)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->postJson("/en/piggy-banks/$piggyBank->id/add-remove-money", $body);
    }

    it('previews the 12,000 example with both choices and the exact new amounts', function () {
        [$user, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 12, '1000.00'));

        lowerSavingsPreview($user, $piggyBank, ['type' => 'manual_add', 'amount' => '5000'])
            ->assertOk()
            ->assertJsonPath('plan', [
                'keep' => ['label' => 'Keep my plan as it is', 'result' => 'You end €5,000.00 over your goal'],
                'change' => [
                    'value' => 'lower',
                    'label' => 'Lower my savings',
                    'result' => 'You end exactly at your goal',
                    'detail' => [
                        'sentence' => '12 savings go down by €416.00 or €417.00.',
                        'show' => 'See the new amounts',
                        'hide' => 'Hide the new amounts',
                        'from' => 'From 26 November 2026',
                        'groups' => [
                            ['label' => '8 savings', 'now' => '€1,000.00', 'new' => '€583.00'],
                            ['label' => '4 savings', 'now' => '€1,000.00', 'new' => '€584.00'],
                        ],
                        'more' => null,
                        'count' => 12,
                    ],
                ],
            ]);

        expect($piggyBank->transactions()->count())->toBe(0)
            ->and(lowerSavingsAmounts($piggyBank))->toBe(array_fill(0, 12, '1000.00'));
    });

    it('previews the uneven plan of the mockup', function () {
        [$user, $piggyBank] = lowerSavingsPiggyBank([...array_fill(0, 4, '1500.00'), ...array_fill(0, 6, '1000.00')]);

        lowerSavingsPreview($user, $piggyBank, ['type' => 'manual_add', 'amount' => '3000'])
            ->assertOk()
            ->assertJsonPath('plan.keep.result', 'You end €3,000.00 over your goal')
            ->assertJsonPath('plan.change.detail.sentence', '10 savings go down by €250.00 or €375.00.');
    });

    it('previews no plan choices when a saving would end under one unit', function (array $amounts, string $extra) {
        [$user, $piggyBank] = lowerSavingsPiggyBank($amounts);

        lowerSavingsPreview($user, $piggyBank, ['type' => 'manual_add', 'amount' => $extra])
            ->assertOk()
            ->assertJsonPath('mode', 'question')
            ->assertJsonMissingPath('plan');
    })->with([
        '40 savings of 10 with 380 added' => [array_fill(0, 40, '10.00'), '380.00'],
        'a saving of 1 beside 1,000 with the plan halved' => [['1000.00', '1.00'], '500.50'],
    ]);

    it('counts a surplus that was there before the add', function () {
        [$user, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 12, '1000.00'));
        lowerSavingsAddExtra($piggyBank, '2000.00');

        lowerSavingsPreview($user, $piggyBank, ['type' => 'manual_add', 'amount' => '3000'])
            ->assertOk()
            ->assertJsonPath('plan.keep.result', 'You end €5,000.00 over your goal');
    });

    it('adds the money and lowers the savings in one move', function () {
        [$user, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 12, '1000.00'));

        lowerSavingsMove($user, $piggyBank, ['type' => 'manual_add', 'amount' => '5000', 'purpose' => 'extra', 'plan' => 'lower'])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('piggy_bank_status', 'active')
            ->assertJsonPath('message', 'You successfully added money to your piggy bank. Your savings are lower now. They add up to your goal.');

        $piggyBank = $piggyBank->fresh();
        $event = PiggyBankEvent::sole();

        expect(lowerSavingsAmounts($piggyBank))->toBe([...array_fill(0, 8, '583.00'), ...array_fill(0, 4, '584.00')])
            ->and($piggyBank->transactions()->pluck('type')->all())->toBe(['manual_add'])
            ->and($piggyBank->balance)->toBe(5000.0)
            ->and($piggyBank->current_goal)->toBe(12000.0)
            ->and(app(ScheduleForecastService::class)->forecast($piggyBank)['state'])->toBe(ScheduleForecastService::ON_TRACK)
            ->and($event->event_type)->toBe(PiggyBankEventType::SavingsLowered)
            ->and($event->context)->toEqual(['amount' => 5000.0, 'count' => 12, 'source' => 'add_money']);
    });

    it('keeps the plan when asked to, and when nothing is said', function (array $extra) {
        [$user, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 12, '1000.00'));

        lowerSavingsMove($user, $piggyBank, ['type' => 'manual_add', 'amount' => '5000', ...$extra])
            ->assertOk()
            ->assertJsonPath('message', 'You successfully added money to your piggy bank');

        expect(lowerSavingsAmounts($piggyBank))->toBe(array_fill(0, 12, '1000.00'))
            ->and($piggyBank->fresh()->balance)->toBe(5000.0)
            ->and(PiggyBankEvent::count())->toBe(0);
    })->with([
        'plan keep' => [['plan' => 'keep']],
        'no plan' => [[]],
    ]);

    it('still adds the money when the lowering is no longer possible, and says the plan was not changed', function (array $amounts, string $extra) {
        [$user, $piggyBank] = lowerSavingsPiggyBank($amounts);

        lowerSavingsMove($user, $piggyBank, ['type' => 'manual_add', 'amount' => $extra, 'plan' => 'lower'])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('message', 'You successfully added money to your piggy bank. Your plan was not changed.');

        expect(lowerSavingsAmounts($piggyBank))->toBe($amounts)
            ->and($piggyBank->fresh()->balance)->toBe((float) $extra)
            ->and(PiggyBankEvent::count())->toBe(0);
    })->with([
        '40 savings of 10 with 380 added' => [array_fill(0, 40, '10.00'), '380.00'],
        'the add only closes part of a gap' => [['100.00', '100.00', '100.00'], '0.50'],
    ]);

    it('says only that the goal is complete when the add completes it', function () {
        [$user, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 3, '100.00'));

        lowerSavingsMove($user, $piggyBank, ['type' => 'manual_add', 'amount' => '300', 'plan' => 'lower'])
            ->assertOk()
            ->assertJsonPath('piggy_bank_status', 'done')
            ->assertJsonPath('message', 'You have successfully completed your savings goal.');

        expect(lowerSavingsAmounts($piggyBank))->toBe(['100.00', '100.00', '100.00']);
    });

    it('lowers once when the same move is sent twice', function () {
        [$user, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 12, '1000.00'));
        $body = ['type' => 'manual_add', 'amount' => '2500', 'plan' => 'lower'];

        lowerSavingsMove($user, $piggyBank, $body)->assertOk();
        lowerSavingsMove($user, $piggyBank, $body)->assertOk();

        $piggyBank = $piggyBank->fresh();

        // Each move lowers by what it added, and the plan ends at the goal after both
        expect($piggyBank->balance)->toBe(5000.0)
            ->and(app(ScheduleForecastService::class)->gapMinor($piggyBank))->toBe(0)
            ->and(PiggyBankEvent::count())->toBe(2);
    });

    it('ignores the plan when the money pays pending savings', function () {
        [$user, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 12, '1000.00'));
        $first = $piggyBank->scheduledSavings()->where('saving_number', 1)->sole();
        $second = $piggyBank->scheduledSavings()->where('saving_number', 2)->sole();

        lowerSavingsMove($user, $piggyBank, [
            'type' => 'manual_add', 'amount' => '1000', 'purpose' => 'savings', 'plan' => 'lower',
            'saving_ids' => [$first->id], 'next_saving_id' => $second->id,
        ])->assertOk();

        expect($first->fresh()->status)->toBe('saved')
            ->and(lowerSavingsAmounts($piggyBank))->toBe(array_fill(0, 11, '1000.00'))
            ->and(PiggyBankEvent::count())->toBe(0);
    });

    it('refuses a plan choice the move does not offer', function (array $body, array $attributes) {
        [$user, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 3, '100.00'), $attributes);
        lowerSavingsAddExtra($piggyBank, '50.00');

        lowerSavingsMove($user, $piggyBank, $body)->assertUnprocessable()->assertJsonValidationErrors('plan');

        expect($piggyBank->transactions()->count())->toBe(1);
    })->with([
        'raise on an add' => [['type' => 'manual_add', 'amount' => '10', 'plan' => 'raise'], []],
        'lower on a take out' => [['type' => 'manual_withdraw', 'amount' => '10', 'plan' => 'lower'], []],
        'an unknown value' => [['type' => 'manual_add', 'amount' => '10', 'plan' => 'shrink'], []],
        'lower on a classic piggy bank' => [['type' => 'manual_add', 'amount' => '10', 'plan' => 'lower'], ['type' => 'classic']],
        'raise on a classic piggy bank' => [['type' => 'manual_withdraw', 'amount' => '10', 'plan' => 'raise'], ['type' => 'classic']],
    ]);
});

describe('taking money out with a plan choice', function () {
    beforeEach(function () {
        Carbon::setTestNow(Carbon::parse('2026-11-10 12:00:00', 'UTC'));
    });

    afterEach(function () {
        Carbon::setTestNow();
    });

    /**
     * The 12,000 plan with its first three savings ticked: 3,000 saved and 9 pending savings of 1,000.
     *
     * @return array{0: User, 1: PiggyBank}
     */
    function lowerSavingsThreeTicked(): array
    {
        [$user, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 12, '1000.00'));

        foreach ($piggyBank->scheduledSavings()->where('saving_number', '<=', 3)->get() as $saving) {
            $saving->update(['status' => 'saved']);
            $piggyBank->transactions()->create([
                'user_id' => $user->id,
                'scheduled_saving_id' => $saving->id,
                'type' => 'scheduled_add',
                'amount' => '1000.00',
            ]);
        }

        return [$user, $piggyBank];
    }

    it('previews the mockup\'s take out with both choices and the exact new amounts', function () {
        [$user, $piggyBank] = lowerSavingsThreeTicked();

        lowerSavingsPreview($user, $piggyBank, ['type' => 'manual_withdraw', 'amount' => '1000'])
            ->assertOk()
            ->assertJsonPath('mode', 'confirm')
            ->assertJsonPath('title', 'Take out €1,000.00 from your piggy bank?')
            ->assertJsonPath('plan', [
                'keep' => ['label' => 'Keep my plan as it is', 'result' => 'You end €1,000.00 short of your goal'],
                'change' => [
                    'value' => 'raise',
                    'label' => 'Raise my next savings',
                    'result' => 'You still reach your goal',
                    'detail' => [
                        'sentence' => '9 savings go up by €111.00 or €112.00.',
                        'show' => 'See the new amounts',
                        'hide' => 'Hide the new amounts',
                        'from' => 'From 26 February 2027',
                        'groups' => [
                            ['label' => '1 saving', 'now' => '€1,000.00', 'new' => '€1,112.00'],
                            ['label' => '8 savings', 'now' => '€1,000.00', 'new' => '€1,111.00'],
                        ],
                        'more' => null,
                    ],
                ],
            ]);

        expect($piggyBank->fresh()->balance)->toBe(3000.0);
    });

    it('takes the money out and raises the savings due after today in one move', function () {
        [$user, $piggyBank] = lowerSavingsThreeTicked();

        lowerSavingsMove($user, $piggyBank, ['type' => 'manual_withdraw', 'amount' => '1000', 'plan' => 'raise'])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('message', 'You successfully took out some money from your piggy bank. Your future savings now add up to your goal.');

        $piggyBank = $piggyBank->fresh();

        expect(lowerSavingsAmounts($piggyBank))->toBe(['1112.00', ...array_fill(0, 8, '1111.00')])
            ->and($piggyBank->balance)->toBe(2000.0)
            ->and($piggyBank->current_goal)->toBe(12000.0)
            ->and($piggyBank->finalSaving()->saving_date->toDateString())->toBe('2027-10-26')
            ->and(app(ScheduleForecastService::class)->forecast($piggyBank)['state'])->toBe(ScheduleForecastService::ON_TRACK);
    });

    it('leaves overdue and due-today savings as they are when raising', function () {
        [$user, $piggyBank] = lowerSavingsThreeTicked();

        // Saving 4, due 26 February 2027, is due today
        Carbon::setTestNow(Carbon::parse('2027-02-26 12:00:00', 'UTC'));

        lowerSavingsMove($user, $piggyBank, ['type' => 'manual_withdraw', 'amount' => '1000', 'plan' => 'raise'])->assertOk();

        expect(lowerSavingsAmounts($piggyBank))->toBe(['1000.00', ...array_fill(0, 8, '1125.00')]);
    });

    it('keeps the plan when asked to, and when nothing is said', function (array $extra) {
        [$user, $piggyBank] = lowerSavingsThreeTicked();

        lowerSavingsMove($user, $piggyBank, ['type' => 'manual_withdraw', 'amount' => '1000', ...$extra])
            ->assertOk()
            ->assertJsonPath('message', 'You successfully took out some money from your piggy bank');

        expect(lowerSavingsAmounts($piggyBank))->toBe(array_fill(0, 9, '1000.00'))
            ->and($piggyBank->fresh()->balance)->toBe(2000.0);
    })->with([
        'plan keep' => [['plan' => 'keep']],
        'no plan' => [[]],
    ]);

    it('still takes the money out when no saving is due after today any more, and says the plan was not changed', function () {
        [$user, $piggyBank] = lowerSavingsThreeTicked();
        Carbon::setTestNow(Carbon::parse('2027-11-01 12:00:00', 'UTC'));

        lowerSavingsMove($user, $piggyBank, ['type' => 'manual_withdraw', 'amount' => '1000', 'plan' => 'raise'])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('message', 'You successfully took out some money from your piggy bank. Your plan was not changed.');

        expect(lowerSavingsAmounts($piggyBank))->toBe(array_fill(0, 9, '1000.00'))
            ->and($piggyBank->fresh()->balance)->toBe(2000.0);
    });

    it('still takes the money out when the take out leaves no gap, and says the plan was not changed', function () {
        [$user, $piggyBank] = lowerSavingsThreeTicked();
        lowerSavingsAddExtra($piggyBank, '2000.00');

        lowerSavingsMove($user, $piggyBank, ['type' => 'manual_withdraw', 'amount' => '1000', 'plan' => 'raise'])
            ->assertOk()
            ->assertJsonPath('message', 'You successfully took out some money from your piggy bank. Your plan was not changed.');

        expect(lowerSavingsAmounts($piggyBank))->toBe(array_fill(0, 9, '1000.00'))
            ->and($piggyBank->fresh()->balance)->toBe(4000.0);
    });

    it('previews no plan choices for a take out larger than the balance, and both choices for the whole balance', function () {
        [$user, $piggyBank] = lowerSavingsThreeTicked();

        lowerSavingsPreview($user, $piggyBank, ['type' => 'manual_withdraw', 'amount' => '3000.01'])
            ->assertOk()
            ->assertJsonPath('mode', 'confirm')
            ->assertJsonMissingPath('plan');

        lowerSavingsPreview($user, $piggyBank, ['type' => 'manual_withdraw', 'amount' => '3000'])
            ->assertOk()
            ->assertJsonPath('plan.keep.result', 'You end €3,000.00 short of your goal');
    });

    it('refuses a take out larger than the balance before anything changes', function () {
        [$user, $piggyBank] = lowerSavingsThreeTicked();

        lowerSavingsMove($user, $piggyBank, ['type' => 'manual_withdraw', 'amount' => '3000.01', 'plan' => 'raise'])
            ->assertUnprocessable()
            ->assertJsonPath('status', 'error');

        expect(lowerSavingsAmounts($piggyBank))->toBe(array_fill(0, 9, '1000.00'))
            ->and($piggyBank->fresh()->balance)->toBe(3000.0);
    });

    it('raises once when a second take out follows with nothing left to take', function () {
        [$user, $piggyBank] = lowerSavingsThreeTicked();
        $body = ['type' => 'manual_withdraw', 'amount' => '1000', 'plan' => 'raise'];

        lowerSavingsMove($user, $piggyBank, $body)->assertOk();
        lowerSavingsMove($user, $piggyBank, $body)->assertOk();

        $piggyBank = $piggyBank->fresh();

        // Each move raises by what it took out, and the plan reaches the goal after both
        expect($piggyBank->balance)->toBe(1000.0)
            ->and(app(ScheduleForecastService::class)->gapMinor($piggyBank))->toBe(0);
    });
});

describe('the plan choices on the page', function () {
    it('keeps the sentence above the link for the Skip and Spread dialogs', function () {
        $html = Blade::render('<x-spread-amounts detail="option.detail" />');

        $sentence = strpos($html, 'x-text="option.detail.sentence"');
        $link = strpos($html, 'amountsOpen = !amountsOpen');
        $box = strpos($html, 'spread-amounts-box');

        expect(substr_count($html, 'x-text="option.detail.sentence"'))->toBe(1)
            ->and($sentence)->toBeLessThan($link)
            ->and($link)->toBeLessThan($box);
    });

    it('puts the sentence inside the opened box when asked to', function () {
        $html = Blade::render('<x-spread-amounts detail="question.plan.change.detail" sentence-inside />');

        $link = strpos($html, 'amountsOpen = !amountsOpen');
        $box = strpos($html, 'spread-amounts-box');
        $sentence = strpos($html, 'x-text="question.plan.change.detail.sentence"');
        $from = strpos($html, 'x-text="question.plan.change.detail.from"');

        expect(substr_count($html, 'x-text="question.plan.change.detail.sentence"'))->toBe(1)
            ->and($link)->toBeLessThan($box)
            ->and($box)->toBeLessThan($sentence)
            ->and($sentence)->toBeLessThan($from);
    });

    it('renders the two choices from what the preview sent, with the keep line in the given colour', function () {
        $html = Blade::render('<x-money-plan-choices plan="question.plan" />');

        expect($html)->toContain('x-if="question.plan"')
            ->and($html)->toContain('value="keep" x-model="plan"')
            ->and($html)->toContain(':value="question.plan.change.value" x-model="plan"')
            ->and($html)->toContain('x-text="question.plan.keep.label"')
            ->and($html)->toContain('x-text="question.plan.keep.result"')
            ->and($html)->toContain('text-blue-700')
            ->and($html)->toContain('x-text="question.plan.change.result"')
            ->and($html)->toContain('x-text="question.plan.change.detail.sentence"')
            ->and($html)->toContain('x-show="plan === question.plan.change.value"')
            ->and(substr_count($html, 'focus:ring-0 focus:ring-offset-0 focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-blue-500'))->toBe(2)
            ->and($html)->toContain('Your goal and your goal date stay the same.')
            ->and($html)->not->toContain('rounded-xl');
    });

    it('shows the choices under "Extra money" in both layouts of the add dialog, and sends the pick only for extra money', function () {
        Carbon::setTestNow(Carbon::parse('2026-11-10 12:00:00', 'UTC'));
        [$user, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 3, '100.00'));

        $html = actingAs($user)
            ->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id], 'en'))
            ->assertOk()
            ->getContent();

        Carbon::setTestNow();

        expect(substr_count($html, 'money-plan-block ml-8'))->toBe(1)
            ->and(substr_count($html, 'money-plan-block mt-3'))->toBe(1)
            ->and(substr_count($html, 'x-if="question.plan"'))->toBe(4)
            ->and($html)->toContain("plan: 'keep',")
            ->and($html)->toContain('} else if (this.question.plan) {')
            // Every radio of the two money dialogs shows its focus ring for keyboard focus only: six here and two per use of the plan choices
            ->and(preg_match_all('/name="money_(choice|purpose|leftover|plan)"[^>]*focus:ring-0 focus:ring-offset-0 focus-visible:ring-2/', $html))->toBe(12)
            ->and(preg_match_all('/name="money_(choice|purpose|leftover|plan)"[^>]*class="[^"]*(?<!visible:)ring-blue-500/', $html))->toBe(0)
            ->and($html)->toContain('body.plan = this.plan;');
    });

    it('draws the two choices as cards with an orange keep line for the take-out confirmation', function () {
        $html = Blade::render('<x-money-plan-choices plan="confirmation.plan" keep-class="text-orange-700" cards />');

        expect($html)->toContain('x-if="confirmation.plan"')
            ->and(substr_count($html, 'rounded-xl border-2 p-4'))->toBe(2)
            ->and($html)->toContain(":class=\"plan === 'keep' ? 'border-blue-600' : 'border-gray-200'\"")
            ->and($html)->toContain(":class=\"plan === confirmation.plan.change.value ? 'border-blue-600' : 'border-gray-200'\"")
            ->and($html)->toContain('class="text-sm font-semibold text-orange-700" x-text="confirmation.plan.keep.result"')
            ->and($html)->toContain('x-text="confirmation.plan.change.detail.sentence"')
            ->and($html)->toContain('Your goal and your goal date stay the same.');
    });

    it('shows the choices on the take-out confirmation, starts each dialog on keep, and sends the pick only when choices were shown', function () {
        Carbon::setTestNow(Carbon::parse('2026-11-10 12:00:00', 'UTC'));
        [$user, $piggyBank] = lowerSavingsPiggyBank(array_fill(0, 3, '100.00'));

        $html = actingAs($user)
            ->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id], 'en'))
            ->assertOk()
            ->getContent();

        Carbon::setTestNow();

        expect(substr_count($html, 'x-show="confirmation.plan" class="money-plan-block'))->toBe(1)
            ->and(substr_count($html, 'x-if="confirmation.plan"'))->toBe(1)
            ->and(substr_count($html, "this.plan = 'keep';"))->toBe(2)
            ->and($html)->toContain('const fields = this.confirmation.plan ? { ...this.request.fields, plan: this.plan } : this.request.fields;')
            ->and($html)->toContain('performAddRemoveMoney(this.request.url, fields, this.request.piggyBankId)');
    });

    it('gives every confirmation dialog the full width of the screen, so its content cannot change its width', function () {
        $html = Blade::render('<x-confirmation-dialog show="open"><x-slot:title>Title</x-slot><x-slot:actions>Actions</x-slot:actions></x-confirmation-dialog>');

        expect($html)->toMatch('/class="relative inline-block w-full [^"]*sm:max-w-lg/')
            ->and($html)->not->toContain('sm:w-full');
    });

    it('leaves the classic piggy bank\'s page without plan choices', function () {
        $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);
        $piggyBank = PiggyBank::factory()->classic()->create(['user_id' => $user->id, 'status' => 'active', 'currency' => 'EUR']);

        $html = actingAs($user)
            ->get(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id], 'en'))
            ->assertOk()
            ->getContent();

        expect($html)->not->toContain('money-plan-block')
            ->and($html)->not->toContain('money_plan');
    });
});
