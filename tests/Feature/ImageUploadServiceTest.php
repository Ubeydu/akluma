<?php

use App\Models\User;
use App\Services\ImageUploadService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

/**
 * The shared image pipeline (#770): what ImageUploadService accepts, the plain messages it
 * gives for what it rejects, and what it stores.
 *
 * Laravel's fake uploads report a MIME type guessed from the file name, so the tests that
 * prove detection by content use a real UploadedFile over a temporary file instead.
 */
beforeEach(function () {
    Storage::fake();
    app()->setLocale('en');
});

/**
 * A real upload whose MIME type PHP reads from the bytes, not from the name.
 */
function realUpload(string $contents, string $clientName): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'upload');
    file_put_contents($path, $contents);

    return new UploadedFile($path, $clientName, null, null, true);
}

/**
 * JPEG bytes of the given size carrying an EXIF block with the given orientation tag.
 * GD cannot write EXIF, so the APP1 segment is spliced in after the start-of-image marker.
 */
function jpegWithExifOrientation(int $width, int $height, int $orientation): string
{
    $image = imagecreatetruecolor($width, $height);
    ob_start();
    imagejpeg($image);
    $jpeg = ob_get_clean();

    $tiff = 'MM'.pack('n', 42).pack('N', 8)
        .pack('n', 1)
        .pack('n', 0x0112).pack('n', 3).pack('N', 1).pack('n', $orientation).pack('n', 0)
        .pack('N', 0);
    $payload = "Exif\0\0".$tiff;
    $app1 = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;

    return substr($jpeg, 0, 2).$app1.substr($jpeg, 2);
}

function validateImage(UploadedFile $file): Illuminate\Validation\Validator
{
    $service = app(ImageUploadService::class);

    return Validator::make(['picture' => $file], ['picture' => $service->rules()], $service->messages('picture'));
}

it('accepts JPEG, PNG and WebP pictures', function (string $name) {
    expect(validateImage(UploadedFile::fake()->image($name, 800, 600))->passes())->toBeTrue();
})->with(['photo.jpg', 'photo.jpeg', 'screenshot.png', 'picture.webp']);

it('rejects other formats with a plain message', function (UploadedFile $file) {
    $validator = validateImage($file);

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->first('picture'))->toBe('Please choose a JPEG, PNG or WebP picture.');
})->with([
    'GIF' => fn () => UploadedFile::fake()->image('animation.gif', 100, 100),
    'SVG' => fn () => realUpload('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'logo.svg'),
    'text named .jpg' => fn () => realUpload('this is not a picture', 'photo.jpg'),
]);

it('rejects a picture over 10 MB with the limit in the message', function () {
    $validator = validateImage(UploadedFile::fake()->image('photo.jpg', 800, 600)->size(10 * 1024 + 1));

    expect($validator->errors()->first('picture'))->toBe('This picture is over 10 MB. Please choose a smaller one.');
});

it('rejects a picture wider or taller than 6500 pixels', function (int $width, int $height) {
    $validator = validateImage(UploadedFile::fake()->image('panorama.png', $width, $height));

    expect($validator->errors()->first('picture'))->toBe('This picture is too large. Please choose a smaller one.');
})->with([[6501, 10], [10, 6501]]);

it('accepts a picture of exactly 6500 pixels per side', function () {
    expect(validateImage(UploadedFile::fake()->image('panorama.png', 6500, 10))->passes())->toBeTrue();
});

it('gives the hint and messages in every locale', function (string $locale, string $hint) {
    app()->setLocale($locale);

    $service = app(ImageUploadService::class);

    expect($service->hint())->toBe($hint)
        ->and($service->messages('picture'))->each->not->toStartWith('image_upload.');
})->with([
    ['en', 'JPEG, PNG or WebP, up to 10 MB.'],
    ['tr', 'JPEG, PNG veya WebP, en fazla 10 MB.'],
    ['fr', 'JPEG, PNG ou WebP, 10 Mo maximum.'],
]);

it('stores a WebP under the user and purpose folder', function (string $name) {
    $user = User::factory()->create();

    $path = app(ImageUploadService::class)->store(UploadedFile::fake()->image($name, 800, 600), $user, 'chat');

    expect($path)->toStartWith("users/{$user->id}/chat/")->toEndWith('.webp');
    Storage::assertExists($path);
    expect(getimagesizefromstring(Storage::get($path))['mime'])->toBe('image/webp');
})->with(['photo.jpg', 'screenshot.png', 'picture.webp']);

it('scales a large picture down to 2000 pixels on the long side', function () {
    $user = User::factory()->create();

    $path = app(ImageUploadService::class)->store(UploadedFile::fake()->image('photo.jpg', 4000, 3000), $user, 'chat');

    [$width, $height] = getimagesizefromstring(Storage::get($path));
    expect([$width, $height])->toBe([2000, 1500]);
});

it('never scales a small picture up', function () {
    $user = User::factory()->create();

    $path = app(ImageUploadService::class)->store(UploadedFile::fake()->image('photo.jpg', 640, 480), $user, 'chat');

    [$width, $height] = getimagesizefromstring(Storage::get($path));
    expect([$width, $height])->toBe([640, 480]);
});

it('turns a photo upright from its EXIF orientation and keeps no EXIF', function () {
    $user = User::factory()->create();
    $upload = realUpload(jpegWithExifOrientation(400, 200, 6), 'phone-photo.jpg');
    expect(exif_read_data($upload->getRealPath())['Orientation'])->toBe(6);

    $path = app(ImageUploadService::class)->store($upload, $user, 'chat');

    $stored = Storage::get($path);
    [$width, $height] = getimagesizefromstring($stored);
    expect([$width, $height])->toBe([200, 400])
        ->and($stored)->not->toContain('Exif');
});

it('gives a link to the stored picture that expires after an hour', function () {
    $this->freezeTime();
    $user = User::factory()->create();
    $path = app(ImageUploadService::class)->store(UploadedFile::fake()->image('photo.jpg', 640, 480), $user, 'chat');

    $url = app(ImageUploadService::class)->url($path);

    parse_str(parse_url($url, PHP_URL_QUERY), $query);
    expect(parse_url($url, PHP_URL_PATH))->toBe("/{$path}")
        ->and((int) $query['expiration'])->toBe(now()->plus(minutes: 60)->getTimestamp());
});
