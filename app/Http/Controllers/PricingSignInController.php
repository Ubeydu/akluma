<?php

namespace App\Http\Controllers;

use App\Helpers\RouteHelper;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * "Sign in to subscribe" on the Pricing page (#985). Remembers the Pricing page as the
 * place to return to, then opens login; every sign-in method and registration honour that
 * return address. The checkout needs the user's id, so a visitor must sign in first.
 *
 * It only redirects. The link that leads here sits on the Pricing page behind data-purchase,
 * so the Play app never shows it (#986).
 */
class PricingSignInController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $pricing = RouteHelper::localizedRoute('localized.pricing');

        if ($request->user()) {
            return redirect($pricing);
        }

        $request->session()->put('url.intended', $pricing);

        return redirect(RouteHelper::localizedRoute('localized.login'));
    }
}
