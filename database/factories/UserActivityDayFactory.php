<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\UserActivityDay;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserActivityDay>
 */
class UserActivityDayFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'date' => now()->toDateString(),
            'via_app' => false,
            'via_web' => true,
            'seconds_via_app' => 0,
            'seconds_via_web' => $this->faker->numberBetween(0, 600),
        ];
    }

    public function viaApp(): static
    {
        return $this->state(fn (array $attributes) => [
            'via_app' => true,
            'via_web' => false,
            'seconds_via_app' => $this->faker->numberBetween(0, 600),
            'seconds_via_web' => 0,
        ]);
    }
}
