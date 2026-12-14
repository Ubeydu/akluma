<?php

namespace Database\Factories;

use App\Enums\PremiumGrantSource;
use App\Models\PremiumGrant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PremiumGrant>
 */
class PremiumGrantFactory extends Factory
{
    /**
     * Define the model's default state: an active one-month gift.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'source' => PremiumGrantSource::Gift,
            'campaign' => 'test-gift',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonthNoOverflow(),
        ];
    }

    public function gift(): static
    {
        return $this->state(fn (array $attributes) => [
            'source' => PremiumGrantSource::Gift,
            'campaign' => 'test-gift',
            'provider' => null,
            'provider_reference' => null,
            'provider_subscription_id' => null,
        ]);
    }

    public function purchase(): static
    {
        return $this->state(fn (array $attributes) => [
            'source' => PremiumGrantSource::Purchase,
            'campaign' => null,
            'provider' => 'paddle',
            'provider_reference' => 'txn_'.fake()->unique()->bothify('??????????'),
            'provider_subscription_id' => 'sub_'.fake()->bothify('??????????'),
        ]);
    }

    public function expired(): static
    {
        return $this->state(fn (array $attributes) => [
            'starts_at' => now()->subMonthsNoOverflow(2),
            'ends_at' => now()->subMonthNoOverflow(),
        ]);
    }

    public function revoked(): static
    {
        return $this->state(fn (array $attributes) => [
            'revoked_at' => now()->subHour(),
            'revoke_reason' => 'test',
        ]);
    }

    public function lifetime(): static
    {
        return $this->state(fn (array $attributes) => [
            'ends_at' => null,
        ]);
    }
}
