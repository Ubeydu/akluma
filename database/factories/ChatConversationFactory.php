<?php

namespace Database\Factories;

use App\Models\ChatConversation;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ChatConversation>
 */
class ChatConversationFactory extends Factory
{
    /**
     * Define the model's default state: a logged-in user's conversation.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'locale' => 'en',
            'opened_from_path' => '/dashboard',
            'opened_from_route' => 'localized.dashboard',
            'last_message_at' => now(),
        ];
    }

    /**
     * A guest's conversation, with an email and a token hash instead of a user.
     */
    public function guest(?string $token = null): static
    {
        $token ??= Str::random(40);

        return $this->state(fn () => [
            'user_id' => null,
            'guest_email' => fake()->unique()->safeEmail(),
            'guest_token_hash' => hash('sha256', $token),
            'guest_token' => $token,
        ]);
    }
}
