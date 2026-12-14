<?php

namespace App\Services;

use App\Enums\ChatSender;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Stores a support chat message with its pictures (#771), for the user's panel and the
 * founder's inbox alike. Pictures are cleaned and stored first, then the message and its
 * picture rows are written together. If that write fails, the stored files are deleted
 * again, because nothing else would ever find them.
 */
class ChatMessageWriter
{
    public function __construct(private ImageUploadService $images) {}

    /**
     * @param  array<int, UploadedFile>  $pictures
     */
    public function write(ChatConversation $conversation, ChatSender $sender, ?string $body, array $pictures = []): ChatMessage
    {
        $paths = [];

        try {
            foreach ($pictures as $picture) {
                $paths[] = $this->images->storeIn($picture, $conversation->imageDirectory());
            }

            return DB::transaction(function () use ($conversation, $sender, $body, $paths) {
                $message = $conversation->messages()->create([
                    'sender' => $sender,
                    'body' => $body ?? '',
                ]);

                foreach ($paths as $path) {
                    $message->images()->create(['path' => $path]);
                }

                $conversation->update(['last_message_at' => $message->created_at]);

                return $message->load('images');
            });
        } catch (Throwable $exception) {
            if ($paths !== []) {
                Storage::delete($paths);
            }

            throw $exception;
        }
    }
}
