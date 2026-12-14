<?php

use App\Enums\PiggyBankEventType;
use App\Models\PiggyBank;
use App\Models\PiggyBankEvent;
use App\Models\User;
use Brick\Money\Money;

use function Pest\Laravel\actingAs;

/*
 * Every creation path writes one piggy_bank_created event (#472), the origin row carrying
 * the goal the piggy bank started with: both scheduled store routes, the signed-in classic
 * form, and a guest's stashed classic piggy bank created at registration or login.
 */

/**
 * The session the scheduled wizard leaves after its summary page: price 1000, starting
 * amount 200, and 8 monthly instalments of 100.
 *
 * @return array<string, mixed>
 */
function createdEventScheduledSession(string $strategy): array
{
    $instalment = Money::of(100, 'EUR');
    $total = $instalment->multipliedBy(8);

    $session = [
        'chosen_strategy' => $strategy,
        'pick_date_step1' => [
            'name' => 'Created event test',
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
            'calculations' => ['months' => ['total_savings' => ['amount' => $total]]],
        ];
    } else {
        $session['enter_saving_amount_step3'] = [
            'saving_amount' => $instalment,
            'selected_frequency' => 'months',
            'target_dates' => ['months' => ['total_amount' => ['amount' => $total]]],
        ];
    }

    return $session;
}

it('records the original plan of a new scheduled piggy bank', function (string $strategy) {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'en']);

    actingAs($user)
        ->withSession(createdEventScheduledSession($strategy))
        ->post("/en/create-piggy-bank/{$strategy}/store")
        ->assertRedirect();

    $piggyBank = PiggyBank::where('user_id', $user->id)->sole();

    expect(PiggyBankEvent::sole())
        ->piggy_bank_id->toBe($piggyBank->id)
        ->event_type->toBe(PiggyBankEventType::Created)
        ->actor_user_id->toBe($user->id)
        ->old_values->toBeNull()
        ->new_values->toEqual([
            'type' => 'scheduled',
            'currency' => 'EUR',
            'chosen_strategy' => $strategy,
            'selected_frequency' => 'months',
            'price' => 1000,
            'starting_amount' => 200,
            'final_total' => 1000,
            'savings_count' => 8,
        ]);
})->with(['pick-date', 'enter-saving-amount']);

it('records a classic piggy bank created from the form', function () {
    $user = User::factory()->create();

    actingAs($user)
        ->post('/en/create-piggy-bank/classic/store', [
            'name' => 'Jar',
            'currency' => 'USD',
            'classic_target' => '300',
        ])
        ->assertRedirect();

    expect(PiggyBankEvent::sole())
        ->event_type->toBe(PiggyBankEventType::Created)
        ->actor_user_id->toBe($user->id)
        ->new_values->toEqual([
            'type' => 'classic',
            'currency' => 'USD',
            'classic_target' => 300,
            'classic_target_date' => null,
            'classic_reminder_enabled' => false,
        ]);
});

it('records the date to aim for of a classic piggy bank created with one', function () {
    $user = User::factory()->create(['timezone' => 'UTC']);
    $date = now('UTC')->addMonths(3)->toDateString();

    actingAs($user)
        ->post('/en/create-piggy-bank/classic/store', [
            'name' => 'Trip',
            'currency' => 'USD',
            'classic_target_date' => $date,
        ])
        ->assertRedirect();

    expect(PiggyBankEvent::sole()->new_values)->toEqual([
        'type' => 'classic',
        'currency' => 'USD',
        'classic_target' => null,
        'classic_target_date' => $date,
        'classic_reminder_enabled' => false,
    ]);
});

it('records a guest\'s stashed classic piggy bank created at registration', function () {
    $this->withSession(['pending_classic_piggy_bank' => [
        'name' => 'Stashed',
        'currency' => 'USD',
        'link' => null,
        'details' => null,
    ]]);

    $this->post('/en/register', [
        'name' => 'Test User',
        'email' => 'created-event@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'terms' => true,
        'privacy' => true,
    ]);

    $user = User::where('email', 'created-event@example.com')->sole();

    expect(PiggyBankEvent::sole())
        ->event_type->toBe(PiggyBankEventType::Created)
        ->actor_user_id->toBe($user->id)
        ->new_values->toEqual([
            'type' => 'classic',
            'currency' => 'USD',
            'classic_target' => null,
            'classic_target_date' => null,
            'classic_reminder_enabled' => false,
        ]);
});

it('records a guest\'s stashed classic piggy bank created at login', function () {
    $user = User::factory()->create();
    $this->withSession(['pending_classic_piggy_bank' => [
        'name' => 'Stashed',
        'currency' => 'TRY',
        'link' => null,
        'details' => null,
    ]]);

    $this->post('/en/login', ['email' => $user->email, 'password' => 'password']);

    expect(PiggyBankEvent::sole())
        ->event_type->toBe(PiggyBankEventType::Created)
        ->actor_user_id->toBe($user->id);
});

it('records nothing when a classic piggy bank is refused', function () {
    $user = User::factory()->create();

    actingAs($user)->post('/en/create-piggy-bank/classic/store', ['currency' => 'USD']);

    expect(PiggyBankEvent::count())->toBe(0);
});
