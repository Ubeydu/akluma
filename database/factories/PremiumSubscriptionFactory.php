<?php

namespace Database\Factories;

use App\Enums\PremiumSubscriptionStatus;
use App\Models\PremiumSubscription;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PremiumSubscription>
 */
class PremiumSubscriptionFactory extends Factory
{
    /**
     * Define the model's default state: a renewing Paddle subscription.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'provider' => 'paddle',
            'provider_subscription_id' => 'sub_'.fake()->unique()->bothify('??????????'),
            'provider_customer_id' => 'ctm_'.fake()->bothify('??????????'),
            'status' => PremiumSubscriptionStatus::Active,
            'next_billed_at' => now()->addMonthNoOverflow(),
            'last_event_at' => now()->subMinute(),
        ];
    }

    /** Cancelled by the customer, with its period still running. */
    public function cancelling(): static
    {
        return $this->state(fn (array $attributes) => [
            'next_billed_at' => null,
            'scheduled_cancel_at' => now()->addMonthNoOverflow(),
            'cancel_requested_at' => now()->subDay(),
        ]);
    }

    public function pastDue(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => PremiumSubscriptionStatus::PastDue,
            'past_due_since' => now()->subDay(),
        ]);
    }

    public function paused(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => PremiumSubscriptionStatus::Paused,
            'next_billed_at' => null,
        ]);
    }

    public function canceled(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => PremiumSubscriptionStatus::Canceled,
            'next_billed_at' => null,
        ]);
    }
}
