<?php

use App\Models\PiggyBank;
use App\Models\User;
use Brick\Money\Money;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

/**
 * Guards what the two scheduled creation store routes persist (#470).
 *
 * Neither route had a test. They set final_total by property assignment from the session's
 * planned instalment total plus the starting amount. Until #470 they also wrote
 * target_amount, total_savings and extra_savings, three columns nothing read; those columns
 * are dropped, so a store route that still wrote one would fail here on the insert.
 *
 * The session is seeded directly, in the shape the wizard leaves it after the summary
 * page. Price 1000 with a starting amount of 200 leaves 800, saved as 8 instalments of 100.
 */
function scheduledStoreSession(string $strategy): array
{
    $instalment = Money::of(100, 'EUR');
    $total = $instalment->multipliedBy(8);

    $session = [
        'chosen_strategy' => $strategy,
        'pick_date_step1' => [
            'name' => 'Store test',
            'currency' => 'EUR',
            'price' => Money::of(1000, 'EUR'),
            'starting_amount' => Money::of(200, 'EUR'),
            'link' => null,
            'details' => null,
            'preview' => [],
        ],
        'payment_schedule' => array_map(fn (int $number) => [
            'payment_number' => $number,
            'amount' => $instalment,
            'date' => now()->addMonths($number)->toDateString(),
        ], range(1, 8)),
    ];

    if ($strategy === 'pick-date') {
        $session['pick_date_step3'] = [
            'date' => now()->addMonths(8)->toDateString(),
            'selected_frequency' => 'months',
            'calculations' => [
                'months' => [
                    'target_amount' => ['amount' => Money::of(800, 'EUR')],
                    'extra_savings' => ['amount' => Money::of(0, 'EUR')],
                    'total_savings' => ['amount' => $total],
                ],
            ],
        ];
    } else {
        $session['enter_saving_amount_step3'] = [
            'saving_amount' => $instalment,
            'selected_frequency' => 'months',
            'target_dates' => [
                'months' => ['total_amount' => ['amount' => $total]],
            ],
        ];
    }

    return $session;
}

it('stores a scheduled piggy bank with the original goal', function (string $strategy) {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);

    actingAs($user)
        ->withSession(scheduledStoreSession($strategy))
        ->post("/en/create-piggy-bank/{$strategy}/store")
        ->assertRedirect();

    $piggyBank = PiggyBank::where('user_id', $user->id)->sole();

    expect($piggyBank->original_goal)->toBe(1000.0)
        ->and($piggyBank->current_goal)->toBe(1000.0)
        ->and($piggyBank->balance)->toBe(200.0)
        ->and($piggyBank->remaining_amount)->toBe(800.0)
        ->and($piggyBank->chosen_strategy)->toBe($strategy)
        ->and($piggyBank->scheduledSavings()->count())->toBe(8)
        ->and((float) $piggyBank->scheduledSavings()->sum('amount'))->toBe(800.0);

    $row = DB::table('piggy_banks')->where('id', $piggyBank->id)->first();

    expect((float) $row->price)->toBe(1000.0)
        ->and((float) $row->starting_amount)->toBe(200.0);
})->with(['pick-date', 'enter-saving-amount']);
