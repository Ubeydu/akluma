<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\View\View;

/**
 * The "Stop all reminder emails" link in every reminder email (#790).
 *
 * The link is a signed URL with no expiry that names the user, so it works without signing
 * in and old emails keep working. A GET only shows a page with one button, because mail
 * security scanners open links on their own. The POST turns off the email reminder setting
 * on the Profile page, and is also the target of the List-Unsubscribe header, which mail
 * apps POST to without a CSRF token: the route is exempt from CSRF and the signature is
 * what protects it.
 *
 * The routes check their own signature, so a damaged or outdated link still lands on a
 * page that says where to turn reminders off, instead of an error.
 */
class ReminderEmailsStopController extends Controller
{
    public function show(Request $request, int $user): View
    {
        $found = $request->hasValidSignature() ? User::query()->find($user) : null;

        if ($found === null) {
            $preferred = $request->getPreferredLanguage(array_keys(config('app.available_languages', [])));

            if ($preferred !== null) {
                App::setLocale($preferred);
            }

            return view('reminder-emails.stop', ['state' => 'invalid']);
        }

        $this->useLanguageOf($found);

        return view('reminder-emails.stop', [
            'state' => $this->emailRemindersEnabled($found) ? 'on' : 'off',
            'user' => $found,
        ]);
    }

    public function stop(Request $request, int $user): View
    {
        $found = $request->hasValidSignature() ? User::query()->find($user) : null;

        abort_if($found === null, 403);

        $preferences = is_array($found->notification_preferences) ? $found->notification_preferences : [];
        $preferences['email']['enabled'] = false;
        $found->notification_preferences = $preferences;
        $found->save();

        $this->useLanguageOf($found);

        return view('reminder-emails.stop', ['state' => 'off', 'user' => $found]);
    }

    private function emailRemindersEnabled(User $user): bool
    {
        return (bool) ($user->notification_preferences['email']['enabled'] ?? false);
    }

    private function useLanguageOf(User $user): void
    {
        if ($user->language && array_key_exists($user->language, config('app.available_languages', []))) {
            App::setLocale($user->language);
        }
    }
}
