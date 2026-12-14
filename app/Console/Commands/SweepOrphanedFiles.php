<?php

namespace App\Console\Commands;

use App\Models\ChatConversation;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * The safety net behind account deletion (#770). The `deleted` listener in User::booted()
 * removes a user's users/{id} folder, but a storage failure or a mass delete query can
 * leave it behind. This removes every folder whose user no longer exists, and since #771
 * every chat-guests/{id} folder whose guest conversation no longer exists.
 */
class SweepOrphanedFiles extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:sweep-orphaned-files {--dry-run : List the folders without deleting them}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Delete the stored files of users and guest chats that no longer exist';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $orphans = $this->orphanedFolders('users', fn ($ids) => User::query()->whereIn('id', $ids)->pluck('id'))
            ->merge($this->orphanedFolders(ChatConversation::GUEST_IMAGE_ROOT, fn ($ids) => ChatConversation::query()->whereIn('id', $ids)->pluck('id')));

        foreach ($orphans as $folder) {
            if ($this->option('dry-run')) {
                $this->line("Would delete {$folder}");

                continue;
            }

            Storage::deleteDirectory($folder);
            Log::info('Deleted a folder whose owner no longer exists.', ['folder' => $folder]);
            $this->line("Deleted {$folder}");
        }

        $this->info("{$orphans->count()} orphaned folder(s) found.");

        return self::SUCCESS;
    }

    /**
     * The numbered folders under $root whose owner is gone: users/{user id}, and since #771
     * chat-guests/{conversation id}, the founder's pictures in a guest chat. Ids are never
     * reused, so such a folder can belong to nobody else.
     *
     * @param  callable(Collection<int, int>): Collection<int, int>  $existing
     * @return Collection<int, string>
     */
    private function orphanedFolders(string $root, callable $existing): Collection
    {
        $folderIds = collect(Storage::directories($root))
            ->map(fn (string $folder) => basename($folder))
            ->filter(fn (string $name) => ctype_digit($name))
            ->map(fn (string $name) => (int) $name);

        return $folderIds->diff($existing($folderIds))
            ->map(fn (int $id) => "{$root}/{$id}")
            ->values();
    }
}
