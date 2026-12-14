<?php

namespace App\Models;

use App\Enums\ChatSender;
use Database\Factories\ChatConversationFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * A support chat between one user or one guest and the founder (#771).
 *
 * @property int $id
 * @property int|null $user_id
 * @property string|null $guest_email
 * @property string|null $guest_token_hash
 * @property string|null $guest_token
 * @property string $locale
 * @property string|null $opened_from_path
 * @property string|null $opened_from_route
 * @property Carbon|null $last_message_at
 * @property Carbon|null $user_last_read_at
 * @property Carbon|null $admin_last_read_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class ChatConversation extends Model
{
    /** @use HasFactory<ChatConversationFactory> */
    use HasFactory;

    use Prunable;

    /** The folder under which guest conversations keep the founder's pictures. */
    public const GUEST_IMAGE_ROOT = 'chat-guests';

    /** How long a guest conversation is kept after its last message. */
    public const GUEST_RETENTION_MONTHS = 12;

    protected $fillable = [
        'user_id',
        'guest_email',
        'guest_token_hash',
        'guest_token',
        'locale',
        'opened_from_path',
        'opened_from_route',
        'last_message_at',
        'user_last_read_at',
        'admin_last_read_at',
    ];

    /**
     * The guest token is a credential, so it never appears in an array or JSON.
     *
     * @var list<string>
     */
    protected $hidden = [
        'guest_token',
        'guest_token_hash',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'guest_token' => 'encrypted',
            'last_message_at' => 'datetime',
            'user_last_read_at' => 'datetime',
            'admin_last_read_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(ChatMessage::class);
    }

    /**
     * The newest message, for the inbox preview.
     */
    public function latestMessage(): HasOne
    {
        return $this->hasOne(ChatMessage::class)->latestOfMany();
    }

    /**
     * Guest conversations are deleted 12 months after their last message, one at a time,
     * so their messages go with them through the database cascade. A user's conversation
     * lives as long as the account.
     *
     * @return Builder<ChatConversation>
     */
    public function prunable(): Builder
    {
        return static::query()
            ->whereNull('user_id')
            ->where(fn (Builder $query) => $query
                ->where('last_message_at', '<', now()->subMonths(self::GUEST_RETENTION_MONTHS))
                ->orWhere(fn (Builder $empty) => $empty
                    ->whereNull('last_message_at')
                    ->where('created_at', '<', now()->subMonths(self::GUEST_RETENTION_MONTHS))));
    }

    /**
     * The guest's chat pictures go with the pruned conversation. A user's are in the
     * user's folder and go with the account.
     */
    protected function pruning(): void
    {
        Storage::deleteDirectory($this->imageDirectory());
    }

    /**
     * Where this conversation's pictures are stored. A user's go under their folder, so
     * account deletion and the orphan sweep remove them, including the founder's pictures
     * sent to them. A guest has no user folder, so the founder's pictures in a guest
     * conversation get a folder of their own.
     */
    public function imageDirectory(): string
    {
        return $this->isGuest() ? self::GUEST_IMAGE_ROOT.'/'.$this->id : "users/{$this->user_id}/chat";
    }

    public function isGuest(): bool
    {
        return $this->user_id === null;
    }

    /**
     * How the inbox names the person: the user's name, or the guest's email.
     */
    public function displayName(): string
    {
        return $this->user?->name ?? (string) $this->guest_email;
    }

    /**
     * The language the person reads replies in: the user's language setting, or for a
     * guest the language of the page they wrote from.
     */
    public function languageCode(): string
    {
        return $this->user?->language ?? $this->locale;
    }

    /**
     * Adds unread_count: the person's messages the founder has not read yet.
     *
     * @param  Builder<ChatConversation>  $query
     */
    public function scopeWithUnreadForAdmin(Builder $query): void
    {
        $query->withCount(['messages as unread_count' => fn (Builder $messages) => $messages
            ->where('sender', ChatSender::User)
            ->whereNull('read_at')]);
    }

    /**
     * How many conversations have messages the founder has not read, for the sidebar.
     */
    public static function unreadForAdminCount(): int
    {
        return static::query()
            ->whereHas('messages', fn (Builder $messages) => $messages
                ->where('sender', ChatSender::User)
                ->whereNull('read_at'))
            ->count();
    }
}
