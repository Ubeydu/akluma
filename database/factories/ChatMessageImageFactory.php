<?php

namespace Database\Factories;

use App\Models\ChatMessage;
use App\Models\ChatMessageImage;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ChatMessageImage>
 */
class ChatMessageImageFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'chat_message_id' => ChatMessage::factory(),
            'path' => fn (array $attributes) => ChatMessage::find($attributes['chat_message_id'])->conversation->imageDirectory().'/'.Str::random(40).'.webp',
        ];
    }
}
