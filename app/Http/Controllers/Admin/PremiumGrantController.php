<?php

namespace App\Http\Controllers\Admin;

use App\Enums\PremiumGrantSource;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\RevokePremiumGrantRequest;
use App\Http\Requests\Admin\StorePremiumGiftRequest;
use App\Models\PremiumGrant;
use App\Models\User;
use App\Services\PremiumGrantService;
use Illuminate\Http\RedirectResponse;

/**
 * Gifting and revoking Premium from the admin user page (#984). Works on the admin's own
 * account too, unlike the user actions. Purchase rows are never revoked here: a refund
 * goes through the payment provider and its webhook.
 */
class PremiumGrantController extends Controller
{
    public function store(StorePremiumGiftRequest $request, User $user, PremiumGrantService $grants): RedirectResponse
    {
        $startsAt = now();

        if ($request->validated('starts') === 'after_current') {
            $current = $grants->currentEnd($user);

            if ($current === null || $current['ends_at'] === null) {
                return back()->with('error', 'This user has no current Premium with an end date to start after.');
            }

            $startsAt = $current['ends_at'];
        }

        $endsAt = $startsAt->copy()->addMonthsNoOverflow((int) $request->validated('months'));

        $grants->grantGift(
            $user,
            $startsAt,
            $endsAt,
            $request->validated('campaign'),
            $request->user(),
            $request->validated('note'),
            notify: $request->boolean('notify'),
        );

        return back()->with('success', "Gifted Premium to {$user->name} until {$endsAt->format('M j, Y')}.");
    }

    public function revoke(RevokePremiumGrantRequest $request, User $user, PremiumGrant $grant, PremiumGrantService $grants): RedirectResponse
    {
        abort_unless($grant->user_id === $user->id, 404);

        if ($grant->source !== PremiumGrantSource::Gift) {
            return back()->with('error', 'A purchase is refunded through the payment provider, not revoked here.');
        }

        $grants->revoke($grant, $request->validated('reason'));

        return back()->with('success', "Revoked the {$grant->campaign} gift of {$user->name}.");
    }
}
