<?php

namespace Database\Factories;

use App\Enums\FaqCategory;
use App\Models\Faq;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Faq>
 */
class FaqFactory extends Factory
{
    /**
     * Define the model's default state: an unpublished English FAQ at the top of the list.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'question' => fake()->sentence().'?',
            'answer' => fake()->paragraph(),
            'locale' => 'en',
            'category' => FaqCategory::About,
            'sort_order' => 0,
            'is_published' => false,
        ];
    }

    /**
     * A FAQ the public page shows.
     */
    public function published(): static
    {
        return $this->state(fn () => [
            'is_published' => true,
        ]);
    }
}
