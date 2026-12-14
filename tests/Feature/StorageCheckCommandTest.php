<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * app:storage-check (#770), run here against a fake local disk. Against a real bucket it
 * also fetches the signed link, which the staging and production runbooks exercise.
 */
beforeEach(function () {
    Storage::fake();
    $this->upload = UploadedFile::fake()->image('photo.jpg', 3000, 4000);
    $this->photo = $this->upload->getRealPath();
});

it('passes and cleans up after itself', function () {
    $this->artisan('app:storage-check', ['photo' => $this->photo])
        ->expectsOutputToContain('Storage check passed.')
        ->assertSuccessful();

    expect(Storage::allFiles('users/0'))->toBe([]);
});

it('keeps the picture and prints its links with --keep', function () {
    $this->artisan('app:storage-check', ['photo' => $this->photo, '--keep' => true])
        ->expectsOutputToContain('Email link (permanent):')
        ->assertSuccessful();

    expect(Storage::allFiles('users/0'))->toHaveCount(1);
});

it('fails for a file that is not an allowed picture', function () {
    $text = tempnam(sys_get_temp_dir(), 'check');
    file_put_contents($text, 'not a picture');

    $this->artisan('app:storage-check', ['photo' => $text])
        ->expectsOutputToContain('Storage check FAILED.')
        ->assertFailed();

    expect(Storage::allFiles('users/0'))->toBe([]);
});
