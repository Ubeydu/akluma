<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Image;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use RuntimeException;

/**
 * The one image pipeline every upload feature reuses (#770): which pictures are accepted,
 * the hint and error messages users see, and how an accepted picture is stored.
 *
 * A stored picture is decoded with GD, turned upright from its EXIF orientation, scaled down
 * to at most 2000 px on the long side and saved as a fresh WebP. GD drops all EXIF data when
 * it encodes, so the GPS location phone photos carry never reaches storage. Files go to the
 * default disk (`s3` on Fly, `local` in development) under `users/{id}/{purpose}/`, which is
 * what account deletion and the nightly orphan sweep rely on.
 *
 * See dev-notes/implementation-plans/2026-10-19-issue-770-tigris-object-storage.md.
 */
class ImageUploadService
{
    /** @var list<string> */
    public const ALLOWED_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    /** For the file picker's `accept` attribute, so the phone only offers allowed files. */
    public const ACCEPT = 'image/jpeg,image/png,image/webp';

    public const MAX_MEGABYTES = 10;

    /**
     * GD allocates outside PHP's memory_limit, so this cap is the only bound on a decode. The
     * process peaked at 256 MB for 6500 x 6500 and 181 MB for a 24 MP photo (Sail, 2026-10-19).
     */
    public const MAX_PIXELS_PER_SIDE = 6500;

    public const MAX_STORED_PIXELS_PER_SIDE = 2000;

    public const WEBP_QUALITY = 80;

    public const LINK_LIFETIME_MINUTES = 60;

    /**
     * The validation rules for one uploaded picture. A feature adds its own count limit.
     *
     * @return array<int, mixed>
     */
    public function rules(): array
    {
        return [
            'bail',
            File::types(self::ALLOWED_EXTENSIONS)->max(self::MAX_MEGABYTES.'mb'),
            Rule::dimensions()
                ->maxWidth(self::MAX_PIXELS_PER_SIDE)
                ->maxHeight(self::MAX_PIXELS_PER_SIDE),
        ];
    }

    /**
     * Plain error messages for a picture field, replacing Laravel's technical defaults.
     *
     * @return array<string, string>
     */
    public function messages(string $attribute): array
    {
        return [
            "{$attribute}.file" => __('image_upload.wrong_type'),
            "{$attribute}.mimes" => __('image_upload.wrong_type'),
            "{$attribute}.max" => __('image_upload.too_heavy', ['size' => self::MAX_MEGABYTES]),
            "{$attribute}.dimensions" => __('image_upload.too_large'),
        ];
    }

    /**
     * The line a form shows under its picture picker.
     */
    public function hint(): string
    {
        return __('image_upload.hint', ['size' => self::MAX_MEGABYTES]);
    }

    /**
     * Clean and store a picture that passed rules(), and return its path on the default disk.
     *
     * @throws RuntimeException when the disk did not accept the file
     */
    public function store(UploadedFile $file, User $user, string $purpose): string
    {
        return $this->storeIn($file, "users/{$user->id}/{$purpose}");
    }

    /**
     * Clean and store a picture under a folder of the caller's choosing. Only for pictures
     * that belong to no user folder (the founder's pictures in a guest chat, #771); the
     * caller then owns deleting that folder. Everything else uses store().
     *
     * @throws RuntimeException when the disk did not accept the file
     */
    public function storeIn(UploadedFile $file, string $directory): string
    {
        $path = Image::fromUpload($file)
            ->orient()
            ->scale(self::MAX_STORED_PIXELS_PER_SIDE, self::MAX_STORED_PIXELS_PER_SIDE)
            ->toWebp()
            ->quality(self::WEBP_QUALITY)
            ->store(path: $directory);

        if ($path === false) {
            throw new RuntimeException("The picture for {$directory} could not be stored.");
        }

        return $path;
    }

    /**
     * A link that shows a stored picture for the next hour, since the bucket is private.
     *
     * Each call signs a new link, so a browser downloads the picture again on every page load.
     * Laravel's documented temporaryUrl() was chosen over keeping links identical for an hour
     * through the AWS SDK's undocumented `start_time` option, which works (tested 2026-10-19)
     * and is the fallback if re-downloads ever become noticeable.
     */
    public function url(string $path): string
    {
        return Storage::temporaryUrl($path, now()->plus(minutes: self::LINK_LIFETIME_MINUTES));
    }

    /**
     * A link for an email that never expires, through EmailImageController. Laravel signs it
     * with APP_KEY, so only links this app made are accepted.
     *
     * Never create one for chat images: they can show bank details or private messages, and
     * an emailed link can be forwarded to anyone.
     */
    public function emailLink(string $path): string
    {
        return URL::signedRoute('images.email', ['path' => $path]);
    }
}
