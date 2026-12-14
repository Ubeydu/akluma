<?php

namespace Database\Factories;

use App\Models\PiggyBank;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PiggyBank>
 */
class PiggyBankFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     *
     * @var string
     */
    protected $model = PiggyBank::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => $this->faker->words(3, true),
            'price' => $this->faker->randomFloat(2, 50, 5000),
            'chosen_strategy' => $this->faker->randomElement(['enter-saving-amount', 'pick-date']),
            'selected_frequency' => $this->faker->randomElement(['weeks', 'months', 'days', 'years']),
            'starting_amount' => $this->faker->randomFloat(2, 0, 1000),
            'link' => $this->faker->optional(0.3)->url(),
            'details' => $this->faker->optional(0.3)->paragraphs(2, true),
            'preview_image' => 'images/piggy_banks/default_piggy_bank.png',
            'currency' => $this->faker->randomElement(['TRY', 'USD', 'GBP', 'EUR', 'XOF', 'XAF']),
            'status' => $this->faker->randomElement(['active', 'paused', 'done', 'cancelled']),
            'preview_title' => $this->faker->optional()->sentence,
            'preview_description' => $this->faker->optional()->paragraph,
            'preview_url' => $this->faker->optional()->url,
            'final_total' => fn (array $attributes) => ($attributes['starting_amount'] ?? 0) + $this->faker->randomFloat(2, 1000, 10000),
            'uptodate_final_total' => null,
        ];
    }

    /**
     * Indicate that the piggy bank is active.
     *
     * @return $this
     */
    public function active()
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'active',
        ]);
    }

    /**
     * Indicate that the piggy bank is paused.
     *
     * @return $this
     */
    public function paused()
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'paused',
        ]);
    }

    /**
     * Indicate that the piggy bank is done.
     *
     * @return $this
     */
    public function done()
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'done',
        ]);
    }

    /**
     * Indicate that the piggy bank is cancelled.
     *
     * @return $this
     */
    public function cancelled()
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'cancelled',
        ]);
    }

    /**
     * Indicate that the piggy bank is a classic (schedule-free) type.
     */
    public function classic(): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => 'classic',
            'chosen_strategy' => null,
            'selected_frequency' => null,
            'price' => 0,
            'final_total' => 0,
            'status' => 'active',
        ]);
    }

    /**
     * Give a classic piggy bank a target (#594). Use together with classic().
     *
     * @return $this
     */
    public function withTarget(float $amount): static
    {
        return $this->state(fn (array $attributes) => [
            'classic_target' => $amount,
        ]);
    }

    /**
     * Give a classic piggy bank a date to aim for (#1104), as Y-m-d. Use together with
     * classic().
     *
     * @return $this
     */
    public function withTargetDate(string $date): static
    {
        return $this->state(fn (array $attributes) => [
            'classic_target_date' => $date,
        ]);
    }

    /**
     * Give a classic piggy bank a switched-on savings reminder (#680). Use together with
     * classic(). $day is an ISO weekday for weeks and a day of the month for months. The
     * rule is dated a week back, so its first matching day is not clipped as the day it was
     * saved.
     *
     * @return $this
     */
    public function withClassicReminder(string $amount = '50.00', string $frequency = 'weeks', int $day = 5): static
    {
        return $this->state(fn (array $attributes) => [
            'classic_reminder_amount' => $amount,
            'classic_reminder_frequency' => $frequency,
            'classic_reminder_enabled' => true,
            'classic_reminder_changed_at' => now()->subWeek(),
            'reminder_weekday' => $frequency === 'weeks' ? $day : null,
            'reminder_day_of_month' => $frequency === 'months' ? $day : null,
        ]);
    }

    /**
     * Share a classic piggy bank with the given users (#576). Use together with classic().
     * Members join a day apart in the order given, the first two days ago.
     *
     * @return $this
     */
    public function sharedWith(User ...$members): static
    {
        return $this->state(fn (array $attributes) => [
            'shared_at' => now()->subDays(2),
        ])->afterCreating(function (PiggyBank $piggyBank) use ($members) {
            foreach (array_values($members) as $index => $member) {
                $piggyBank->members()->attach($member->id, ['joined_at' => now()->subDays(2 - $index)]);
            }
        });
    }
}
