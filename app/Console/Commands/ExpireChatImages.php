<?php

namespace App\Console\Commands;

use App\Models\ChatMessageImage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Deletes support chat pictures 90 days after they were sent (#771), as the privacy policy
 * promises. One picture at a time: the file first, then the row, while the message counts
 * the removal so its thread can show a placeholder. A failure is logged and the next
 * picture goes on; the failed one is tried again the next night.
 */
class ExpireChatImages extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:expire-chat-images';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Delete chat pictures older than 90 days';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $removed = 0;
        $failed = 0;

        ChatMessageImage::query()
            ->where('created_at', '<', now()->subDays(ChatMessageImage::LIFETIME_DAYS))
            ->lazyById()
            ->each(function (ChatMessageImage $image) use (&$removed, &$failed) {
                try {
                    Storage::delete($image->path);

                    DB::transaction(function () use ($image) {
                        $image->message()->increment('images_removed');
                        $image->delete();
                    });

                    $removed++;
                } catch (Throwable $exception) {
                    $failed++;
                    Log::error('Could not expire a chat picture.', [
                        'chat_message_image_id' => $image->id,
                        'error' => $exception->getMessage(),
                    ]);
                }
            });

        $this->info("{$removed} chat picture(s) removed, {$failed} failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
