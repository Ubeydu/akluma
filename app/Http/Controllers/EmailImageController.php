<?php

namespace App\Http\Controllers;

use App\Services\ImageUploadService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;

/**
 * Shows a stored picture from an email (#770). An email is opened long after it was sent,
 * so it cannot carry a bucket link that expires within the hour. It carries a signed link
 * to this route instead, made by ImageUploadService::emailLink(), which never expires; the
 * `signed` middleware rejects a link whose path was changed with a 403, and this forwards a
 * valid one to a fresh one-hour bucket link. A deleted picture, or one whose account was
 * deleted, returns 404, so its emailed links stop working.
 */
class EmailImageController extends Controller
{
    public function __invoke(string $path, ImageUploadService $images): RedirectResponse
    {
        abort_unless(Storage::exists($path), 404);

        return redirect()->away($images->url($path));
    }
}
