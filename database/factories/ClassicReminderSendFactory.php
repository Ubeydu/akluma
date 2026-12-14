<?php

namespace Database\Factories;

use App\Models\ClassicReminderSend;
use App\Models\PiggyBank;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClassicReminderSend>
 */
class ClassicReminderSendFactory extends Factory
{
    protected $model = ClassicReminderSend::class;

    /**
     * An unsent reminder due today, for a classic piggy bank with a weekly reminder.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'piggy_bank_id' => PiggyBank::factory()->classic()->withClassicReminder(),
            'due_on' => now()->toDateString(),
            'amount' => 50,
            'notification_statuses' => ['email' => ['sent' => false, 'sent_at' => null]],
            'notification_attempts' => ['email' => 0],
        ];
    }

    /**
     * A reminder whose email failed $attempts times and is waiting for a retry.
     */
    public function failed(int $attempts = 1): static
    {
        return $this->state(fn (array $attributes) => [
            'notification_statuses' => ['email' => ['sent' => false, 'sent_at' => null, 'processing' => false]],
            'notification_attempts' => ['email' => $attempts],
        ]);
    }
}
