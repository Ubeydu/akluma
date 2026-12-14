<?php

namespace App\Models;

use Database\Factories\ChatMessageImageFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A picture sent with a support chat message (#771).
 *
 * @property int $id
 * @property int $chat_message_id
 * @property string $path
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class ChatMessageImage extends Model
{
    /** @use HasFactory<ChatMessageImageFactory> */
    use HasFactory;

    /** Chat pictures are deleted this many days after they were sent (ExpireChatImages). */
    public const LIFETIME_DAYS = 90;

    protected $fillable = [
        'chat_message_id',
        'path',
    ];

    public function message(): BelongsTo
    {
        return $this->belongsTo(ChatMessage::class, 'chat_message_id');
    }
}
