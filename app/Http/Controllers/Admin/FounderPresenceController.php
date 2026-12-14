<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateFounderPresenceRequest;
use App\Services\FounderPresenceService;
use Illuminate\Http\JsonResponse;

/**
 * The inbox's presence heartbeat (#771): "active" every 30 seconds while the founder uses
 * the inbox, "away" when the tab closes, hides or moves to another admin page.
 */
class FounderPresenceController extends Controller
{
    public function __invoke(UpdateFounderPresenceRequest $request, FounderPresenceService $presence): JsonResponse
    {
        if ($request->validated('state') === 'away') {
            return response()->json(['online_until' => $presence->markAway()?->toIso8601String()]);
        }

        return response()->json(['online_until' => $presence->markActive()->toIso8601String()]);
    }
}
