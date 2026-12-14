<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\UserIncome;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserIncome>
 */
class UserIncomeFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * Nothing is randomised: a test that means "a monthly EUR income of 4,000" gets
     * exactly that, and overrides only what it pins.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'currency' => 'EUR',
            'period' => 'months',
            'amount' => 4000,
        ];
    }
}
