<?php

namespace Database\Factories;

use App\Models\PremiumGrant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            'timezone' => fake()->timezone(),
            'language' => fake()->randomElement(['en', 'tr', 'fr']),
            'currency' => fake()->randomElement(['TRY', 'USD', 'GBP', 'EUR', 'XOF', 'XAF']),
            'accepted_terms_at' => now(),
            'accepted_privacy_at' => now(),
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }

    public function admin(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_admin' => true,
        ]);
    }

    public function suspended(): static
    {
        return $this->state(fn (array $attributes) => [
            'suspended_at' => now(),
        ]);
    }

    public function excluded(): static
    {
        return $this->state(fn (array $attributes) => [
            'excluded_from_metrics' => true,
        ]);
    }

    /**
     * A user holding an active one-month Premium gift (#984).
     */
    public function withPremium(): static
    {
        return $this->has(PremiumGrant::factory(), 'premiumGrants');
    }

    public function googleOAuth(): static
    {
        return $this->state(fn (array $attributes) => [
            'google_id' => fake()->numerify('####################'),
            'password' => null,
        ]);
    }
}
