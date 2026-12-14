<?php

namespace App\Http\Controllers;

use App\Helpers\TimezoneHelper;
use App\Http\Requests\UpdateTimezoneRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class UserPreferencesController extends Controller
{
    /**
     * Save the time zone picked on the Profile page (#495). The User mutator stores the
     * canonical name, and the Profile page shows a confirmation until the user closes it.
     */
    public function updateTimezone(UpdateTimezoneRequest $request): RedirectResponse
    {
        $request->user()->updateTimezone($request->validated('timezone'));

        return redirect(localizedRoute('localized.profile.edit'))->with('status', 'timezone-updated');
    }

    /**
     * Hide the device time zone hint on the piggy bank pages (#495). The hide covers the
     * zone this device reports, stored in canonical form, so a device in any other zone
     * shows the hint again. Called from the hint with fetch.
     */
    public function hideTimezoneHint(UpdateTimezoneRequest $request): JsonResponse
    {
        $request->user()->update([
            'timezone_hint_hidden_for' => TimezoneHelper::normalize($request->validated('timezone')),
        ]);

        return response()->json(['status' => 'hidden']);
    }

    /**
     * Show the device time zone hint again, from the Time zone card on the Profile page.
     */
    public function showTimezoneHint(Request $request): RedirectResponse
    {
        $request->user()->update(['timezone_hint_hidden_for' => null]);

        return redirect(localizedRoute('localized.profile.edit').'#timezone');
    }

    public function updatePreferences(Request $request)
    {
        $user = Auth::user();

        // Build the preferences array
        $preferences = [
            'email' => ['enabled' => $request->has('email_notifications')],
            'sms' => ['enabled' => $request->has('sms_notifications')],
            'push' => ['enabled' => $request->has('push_notifications')],
        ];

        // Update user preferences
        $user->notification_preferences = $preferences;
        $user->save();

        // If this is an AJAX request, return JSON
        if ($request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'Preferences updated successfully',
            ]);
        }

        // Otherwise, redirect with status
        return redirect(localizedRoute('localized.profile.edit'))->with('status', 'preferences-updated');
    }
}
