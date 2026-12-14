<?php

namespace App\Http\Controllers\Auth;

use App\Helpers\RouteHelper;
use App\Http\Controllers\Controller;
use App\Services\AccountSignInService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;

class SocialiteController extends Controller
{
    /**
     * Redirect the user to Google's OAuth consent screen.
     */
    public function redirect(): RedirectResponse
    {
        session(['google_timezone' => request('timezone')]);
        session(['google_language' => request('language')]);

        return Socialite::driver('google')->redirect();
    }

    /**
     * Handle the callback from Google after authentication.
     */
    public function callback(AccountSignInService $signIn): RedirectResponse
    {
        try {
            $googleUser = Socialite::driver('google')->user();
        } catch (\Throwable $e) {
            Log::warning('Google OAuth callback failed', [
                'error' => $e->getMessage(),
            ]);

            return redirect(RouteHelper::localizedRoute('localized.login'))
                ->with('error', __('Google sign-in failed. Please try again.'));
        }

        if (! $googleUser->getEmail() || ! $googleUser->getId()) {
            Log::warning('Google OAuth returned incomplete user data');

            return redirect(RouteHelper::localizedRoute('localized.login'))
                ->with('error', __('Google sign-in failed. Please try again.'));
        }

        $result = $signIn->findOrCreateByGoogle($googleUser, [
            'timezone' => session('google_timezone', 'UTC'),
            'language' => session('google_language', session('locale', app()->getLocale())),
        ]);

        return $signIn->completeSignIn($result['user'], $result['passwordCleared']);
    }
}
