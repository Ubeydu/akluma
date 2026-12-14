<?php

namespace App\Models;

use App\Enums\ChatSender;
use Database\Factories\ChatMessageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One message in a support chat conversation (#771).
 *
 * @property int $id
 * @property int $chat_conversation_id
 * @property ChatSender $sender
 * @property string $body
 * @property int $images_removed
 * @property Carbon|null $read_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class ChatMessage extends Model
{
    /** @use HasFactory<ChatMessageFactory> */
    use HasFactory;

    protected $fillable = [
        'chat_conversation_id',
        'sender',
        'body',
        'read_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sender' => ChatSender::class,
            'read_at' => 'datetime',
        ];
    }

    public function images(): HasMany
    {
        return $this->hasMany(ChatMessageImage::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(ChatConversation::class, 'chat_conversation_id');
    }

    public function isFromAdmin(): bool
    {
        return $this->sender === ChatSender::Admin;
    }
}
