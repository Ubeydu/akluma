<?php

namespace Database\Factories;

use App\Models\Cohort;
use App\Models\CohortEntry;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CohortEntry>
 */
class CohortEntryFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'cohort_id' => Cohort::factory(),
            'email' => fake()->unique()->safeEmail(),
        ];
    }
}
