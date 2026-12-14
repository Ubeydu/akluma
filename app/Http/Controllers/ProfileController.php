<?php

namespace App\Http\Controllers;

use App\Helpers\CurrencyHelper;
use App\Http\Requests\DestroyIncomeRequest;
use App\Http\Requests\ProfileUpdateRequest;
use App\Http\Requests\StoreIncomeRequest;
use App\Services\PremiumStandingService;
use App\Services\SharedPiggyBankService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Redirect;
use Illuminate\View\View;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): View
    {
        return view('profile.edit', [
            'user' => $request->user(),
            // The delete form names what happens to each shared piggy bank (#576)
            'sharedRelease' => app(SharedPiggyBankService::class)->accountReleasePreview($request->user()),
            // The Premium card: until when for a grant (#984), and for a subscription its
            // sentence and buttons (#985)
            'premiumStanding' => app(PremiumStandingService::class)->for($request->user()),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return Redirect::to(localizedRoute('localized.profile.edit'))->with('status', 'profile-updated');
    }

    /**
     * Add or change one income row. Adding and changing are the same request because
     * the row is keyed by (currency, period), which the table holds unique.
     */
    public function storeIncome(StoreIncomeRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        $amount = CurrencyHelper::hasDecimalPlaces($validated['currency'])
            ? $validated['amount_whole'].'.'.str_pad((string) $validated['amount_cents'], 2, '0', STR_PAD_LEFT)
            : (string) $validated['amount_whole'];

        $request->user()->incomes()->updateOrCreate(
            ['currency' => $validated['currency'], 'period' => $validated['period']],
            ['amount' => $amount]
        );

        return Redirect::to(localizedRoute('localized.profile.edit'))->with('success', __('income_updated'));
    }

    /**
     * Remove one income row. A pair that does not exist is a silent no-op that still
     * redirects with the removed flash.
     */
    public function destroyIncome(DestroyIncomeRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        $request->user()->incomes()
            ->where('currency', $validated['currency'])
            ->where('period', $validated['period'])
            ->delete();

        return Redirect::to(localizedRoute('localized.profile.edit'))->with('success', __('income_removed'));
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        if ($request->user()->hasPassword()) {
            $request->validateWithBag('userDeletion', [
                'password' => ['required', 'current_password'],
            ]);
        } else {
            $request->validateWithBag('userDeletion', [
                'delete_confirmation' => ['required', 'in:DELETE'],
            ], [
                'delete_confirmation.required' => __('Please type DELETE to confirm.'),
                'delete_confirmation.in' => __('Please type DELETE to confirm.'),
            ]);
        }

        $user = $request->user();

        // Shared piggy banks go on without this account (#576)
        app(SharedPiggyBankService::class)->releaseAccount($user);

        $user->deleteEmailKeyedRows();

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return Redirect::to('/'.app()->getLocale())->with('success', __('account_deleted'));
    }
}
