<?php

namespace Database\Factories;

use App\Enums\ChatSender;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ChatMessage>
 */
class ChatMessageFactory extends Factory
{
    /**
     * Define the model's default state: a message from the user.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'chat_conversation_id' => ChatConversation::factory(),
            'sender' => ChatSender::User,
            'body' => fake()->sentence(),
        ];
    }

    /**
     * A message from the founder.
     */
    public function fromAdmin(): static
    {
        return $this->state(fn () => [
            'sender' => ChatSender::Admin,
        ]);
    }
}
