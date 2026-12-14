<?php

namespace App\Services;

use App\Helpers\RouteHelper;
use App\Http\Controllers\PiggyBankCreateController;
use App\Http\Controllers\PiggyBankShareController;
use App\Http\Controllers\PlausibleProxyController;
use App\Models\PiggyBank;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\User as SocialiteUser;

/**
 * Finds or creates the account behind a sign-in that proved ownership of an email, and
 * finishes signing the user in (#592).
 *
 * Every way in that proves the email (an email code, Google, and Google One Tap in #593)
 * goes through here, so they share one set of rules:
 *
 * - A new account is passwordless, verified, named from the email's local part unless the
 *   provider gives a name, carries both consent timestamps from the "By continuing" line,
 *   records how it was created, fires Registered so guest drafts are claimed, and marks the
 *   session for Plausible's Signup event (#740).
 * - An existing account that was never verified and has a password loses that password,
 *   its remember token and its other sessions before anyone is signed in. Without this,
 *   someone who registered another person's email with a password they know would keep
 *   access after the real owner signs in.
 * - The landing page uses the user's saved language (#713), and an intended URL wins.
 */
class AccountSignInService
{
    /**
     * The account for an email whose code was just verified, created if none exists.
     *
     * @param  array{name?: ?string, timezone?: ?string, language?: ?string}  $newUserAttributes  the name, from the register page, is used only for a new account
     * @return array{user: User, created: bool, passwordCleared: bool}
     */
    public function findOrCreateByEmail(string $email, array $newUserAttributes): array
    {
        $email = Str::lower(trim($email));

        $user = User::where('email', $email)->first();

        if ($user) {
            return ['user' => $user, 'created' => false, 'passwordCleared' => $this->secureExistingAccount($user)];
        }

        return [
            'user' => $this->createAccount($email, $newUserAttributes['name'] ?? null, null, User::REGISTRATION_EMAIL_CODE, $newUserAttributes),
            'created' => true,
            'passwordCleared' => false,
        ];
    }

    /**
     * The account for a Google identity: matched by google_id first, then by email, and
     * created if neither matches. A match by email gains the google_id; one that already
     * has a different google_id keeps it.
     *
     * @param  array{timezone?: ?string, language?: ?string}  $newUserAttributes
     * @return array{user: User, created: bool, passwordCleared: bool}
     */
    public function findOrCreateByGoogle(SocialiteUser $googleUser, array $newUserAttributes): array
    {
        $user = User::where('google_id', $googleUser->getId())->first()
            ?? User::where('email', $googleUser->getEmail())->first();

        if ($user) {
            if (! $user->google_id) {
                $user->google_id = $googleUser->getId();
            }

            return ['user' => $user, 'created' => false, 'passwordCleared' => $this->secureExistingAccount($user)];
        }

        return [
            'user' => $this->createAccount(
                $googleUser->getEmail(),
                $googleUser->getName(),
                $googleUser->getId(),
                User::REGISTRATION_GOOGLE,
                $newUserAttributes,
            ),
            'created' => true,
            'passwordCleared' => false,
        ];
    }

    /**
     * Log the user in, remembered, then send them to the page they were heading for or
     * their dashboard. A classic piggy bank a guest started is saved first and takes them to
     * their piggy banks instead; a scheduled plan takes them back to its summary (#565).
     *
     * Auth::login() already gives the session a new id and CSRF token
     * (SessionGuard::updateSession), so no separate regenerate() is needed.
     */
    public function completeSignIn(User $user, bool $passwordCleared = false): RedirectResponse
    {
        Auth::login($user, remember: true);

        $language = $user->language;
        $piggyBank = PiggyBank::createClassicFromSession($user->id);

        if ($piggyBank) {
            $response = redirect(RouteHelper::localizedRoute('localized.piggy-banks.index', [], $language))
                ->with('newPiggyBankId', $piggyBank->id)
                ->with('newPiggyBankCreatedTime', time())
                ->with('success', app(ClassicReminderService::class)->createdMessage($piggyBank, $language))
                ->with('success_duration', 10000);
        } else {
            $response = PiggyBankShareController::pendingInviteRedirect($language)
                ?? PiggyBankCreateController::pendingScheduledSummaryRedirect($language)
                ?? redirect()->intended(RouteHelper::localizedRoute('localized.dashboard', [], $language));
        }

        if ($passwordCleared) {
            $response->with('info', __('password_cleared_notice', [], $language))
                ->with('flash_persistent', true);
        }

        return $response;
    }

    /**
     * Mark an existing account verified, and clear a password that was set before the
     * email was ever confirmed. Returns whether a password was cleared.
     */
    private function secureExistingAccount(User $user): bool
    {
        $passwordCleared = false;

        if (! $user->hasVerifiedEmail()) {
            if ($user->hasPassword()) {
                $user->password = null;
                $user->setRememberToken(Str::random(60));
                $this->deleteSessions($user);
                $passwordCleared = true;
            }

            $user->email_verified_at = now();
        }

        $user->save();

        return $passwordCleared;
    }

    /**
     * Only the database driver keeps sessions indexed by user, so other drivers leave a
     * signed-in session alive until it expires.
     */
    private function deleteSessions(User $user): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        DB::connection(config('session.connection'))
            ->table(config('session.table', 'sessions'))
            ->where('user_id', $user->id)
            ->delete();
    }

    /**
     * @param  array{timezone?: ?string, language?: ?string}  $attributes
     */
    private function createAccount(string $email, ?string $name, ?string $googleId, string $registrationMethod, array $attributes): User
    {
        $user = User::forceCreate([
            'name' => $name ?: explode('@', $email)[0],
            'email' => $email,
            'password' => null,
            'google_id' => $googleId,
            'email_verified_at' => now(),
            'timezone' => ($attributes['timezone'] ?? null) ?: 'UTC',
            'language' => ($attributes['language'] ?? null) ?: 'en',
            'accepted_terms_at' => now(),
            'accepted_privacy_at' => now(),
            'registration_method' => $registrationMethod,
        ]);

        session()->put(PlausibleProxyController::SIGNUP_SESSION_KEY, true);

        try {
            event(new Registered($user));
        } catch (\Throwable $e) {
            Log::error('A Registered listener failed during sign-in', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $user;
    }
}
