<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\ImageUploadService;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * A round trip through the real storage machinery on the default disk (#770), for a new
 * environment or after a deploy: validate a photo, store it through ImageUploadService,
 * read it back, fetch its signed link and delete it again.
 *
 * Everything lives under users/0, which no user can own, so the check never touches real
 * pictures. With --keep the picture stays for a manual look at its links; the nightly
 * orphan sweep removes users/0 later, which checks the sweep as well.
 */
class StorageCheck extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:storage-check
                            {photo : Path to a JPEG, PNG or WebP photo on this machine}
                            {--keep : Keep the stored picture and print its links instead of deleting it}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Store, read, link and delete one photo on the default disk to prove storage works';

    private const CHECK_FOLDER = 'users/0';

    private bool $failed = false;

    /**
     * Execute the console command.
     */
    public function handle(ImageUploadService $images): int
    {
        $photo = $this->argument('photo');
        if (! is_file($photo)) {
            $this->fail("No file at {$photo}.");
        }

        $disk = config('filesystems.default');
        $this->line("Disk: {$disk} (driver ".config("filesystems.disks.{$disk}.driver").')');

        $file = new UploadedFile($photo, basename($photo), null, null, true);
        $validator = Validator::make(['photo' => $file], ['photo' => $images->rules()], $images->messages('photo'));
        $this->check('Validation passes', $validator->passes(), $validator->errors()->first());
        if ($this->failed) {
            return $this->finish();
        }

        try {
            $path = $images->store($file, (new User)->forceFill(['id' => 0]), 'storage-check');
        } catch (Throwable $e) {
            $this->fail('Storing failed: '.$e->getMessage());
        }
        $this->check('Stored', Storage::exists($path), $path);

        $bytes = Storage::get($path);
        $size = getimagesizefromstring($bytes);
        $this->check('Read back as WebP', $size['mime'] === 'image/webp', "{$size[0]} x {$size[1]}, ".round(strlen($bytes) / 1024).' KB');
        $this->check('No EXIF left', ! str_contains($bytes, 'Exif'));

        $url = $images->url($path);
        if (config("filesystems.disks.{$disk}.driver") === 's3') {
            $response = Http::get($url);
            $this->check('Signed link opens', $response->ok() && $response->header('Content-Type') === 'image/webp', "HTTP {$response->status()}");
            $this->check('Unsigned address is refused', Http::get(strtok($url, '?'))->forbidden());
        } else {
            $this->line('  -  Signed link fetch skipped on a local disk');
        }

        if ($this->option('keep')) {
            $this->newLine();
            $this->line("Signed link (one hour): {$url}");
            $this->line('Email link (permanent): '.$images->emailLink($path));
            $this->line('Kept under '.self::CHECK_FOLDER.'; the nightly sweep removes it.');
        } else {
            Storage::deleteDirectory(self::CHECK_FOLDER);
            $this->check('Deleted again', ! Storage::exists($path));
        }

        return $this->finish();
    }

    private function finish(): int
    {
        $this->newLine();
        if ($this->failed) {
            $this->error('Storage check FAILED.');

            return self::FAILURE;
        }

        $this->info('Storage check passed.');

        return self::SUCCESS;
    }

    private function check(string $label, bool $passed, string $detail = ''): void
    {
        $this->line(($passed ? '  ✓  ' : '  ✗  ').$label.($detail !== '' ? " ({$detail})" : ''));
        $this->failed = $this->failed || ! $passed;
    }
}
