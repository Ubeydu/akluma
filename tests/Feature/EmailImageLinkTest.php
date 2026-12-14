<?php

use App\Services\ImageUploadService;
use Illuminate\Support\Facades\Storage;

/**
 * Emailed picture links (#770): a signed link that never expires and forwards to a fresh
 * one-hour bucket link. Storage::fake() makes placeholder bucket links, so the tests check
 * where the redirect points rather than following it.
 */
beforeEach(function () {
    Storage::fake();
    Storage::put('users/12/piggy/k3J9.webp', 'picture');
});

it('forwards a signed link to a fresh bucket link', function () {
    $link = app(ImageUploadService::class)->emailLink('users/12/piggy/k3J9.webp');

    expect($link)->toContain('/images/users/12/piggy/k3J9.webp?signature=');

    $response = $this->get($link);

    $response->assertRedirect();
    expect($response->headers->get('Location'))->toContain('users/12/piggy/k3J9.webp?expiration=');
});

it('keeps working long after it was sent', function () {
    $link = app(ImageUploadService::class)->emailLink('users/12/piggy/k3J9.webp');

    $this->travel(400)->days();

    $this->get($link)->assertRedirect();
});

it('rejects a link whose path was changed', function () {
    $link = app(ImageUploadService::class)->emailLink('users/12/piggy/k3J9.webp');
    Storage::put('users/13/piggy/k3J9.webp', 'someone else');

    $this->get(str_replace('users/12/', 'users/13/', $link))->assertForbidden();
});

it('rejects a link without a signature', function () {
    $this->get('/images/users/12/piggy/k3J9.webp')->assertForbidden();
});

it('returns 404 once the picture is deleted', function () {
    $link = app(ImageUploadService::class)->emailLink('users/12/piggy/k3J9.webp');
    Storage::delete('users/12/piggy/k3J9.webp');

    $this->get($link)->assertNotFound();
});
