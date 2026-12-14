<?php

namespace App\Http\Controllers;

use App\Enums\PremiumStanding;
use App\Http\Requests\OpenPaddlePortalRequest;
use App\Services\PaddleClient;
use App\Services\PremiumStandingService;
use Carbon\Carbon;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * The subscriber buttons on the Pricing page and Profile (#985). Each acts only on the
 * signed-in user's own running subscription, found by PremiumStandingService, so no
 * request can name someone else's. Paddle is called at click time only; a Paddle error
 * shows a message and changes nothing, and never touches who has Premium.
 */
class PremiumSubscriptionController extends Controller
{
    /**
     * Open Paddle's customer portal at the page the button names. The portal links sign
     * the customer in and expire, so they are created on each click and never stored.
     */
    public function portal(OpenPaddlePortalRequest $request, PremiumStandingService $standings, PaddleClient $paddle): RedirectResponse
    {
        abort_unless(config('features.premium_enforced'), 404);

        $subscription = $standings->for($request->user())['subscription'];

        if ($subscription === null || $subscription->provider_customer_id === null) {
            return back();
        }

        try {
            $links = $paddle->createPortalSession($subscription->provider_customer_id, $subscription->provider_subscription_id);
        } catch (HttpClientException $exception) {
            Log::warning('Paddle portal session could not be created.', ['user' => $request->user()->id, 'error' => class_basename($exception)]);

            return back()->with('error', __('checkout.unreachable'));
        }

        $url = match ($request->validated('target')) {
            'payment_method' => $links['update_payment_method'] ?? $links['overview'],
            'cancel' => $links['cancel'] ?? $links['overview'],
            default => $links['overview'],
        };

        return redirect()->away($url);
    }

    /**
     * Remove a scheduled cancellation, so the subscription renews on its original date and
     * nothing is paid today. The row is updated from Paddle's answer straight away; the
     * subscription.updated webhook that follows confirms it. last_event_at is left alone,
     * so that webhook is never skipped as older.
     */
    public function undoCancellation(Request $request, PremiumStandingService $standings, PaddleClient $paddle): RedirectResponse
    {
        abort_unless(config('features.premium_enforced'), 404);

        $user = $request->user();
        $standing = $standings->for($user);

        if ($standing['standing'] !== PremiumStanding::Cancelling || ! $standing['can_undo']) {
            return back();
        }

        $subscription = $standing['subscription'];

        try {
            $updated = $paddle->removeScheduledChange($subscription->provider_subscription_id);
        } catch (RequestException $exception) {
            if ($exception->response->clientError()) {
                Log::info('Paddle refused to remove a scheduled cancellation: the subscription has ended.', ['user' => $user->id, 'status' => $exception->response->status()]);

                return back()->with('error', __('subscription.already_ended'));
            }

            Log::warning('Paddle scheduled cancellation could not be removed.', ['user' => $user->id, 'status' => $exception->response->status()]);

            return back()->with('error', __('checkout.unreachable'));
        } catch (HttpClientException $exception) {
            Log::warning('Paddle scheduled cancellation could not be removed.', ['user' => $user->id, 'error' => class_basename($exception)]);

            return back()->with('error', __('checkout.unreachable'));
        }

        $nextBilledAt = isset($updated['next_billed_at'])
            ? Carbon::parse($updated['next_billed_at'])->setTimezone(config('app.timezone'))
            : $subscription->scheduled_cancel_at;

        $subscription->forceFill([
            'scheduled_cancel_at' => null,
            'cancel_requested_at' => null,
            'next_billed_at' => $nextBilledAt,
        ])->save();

        Log::info('Paddle scheduled cancellation removed.', ['user' => $user->id, 'subscription' => $subscription->provider_subscription_id]);

        return back()->with('success', __('subscription.undone', ['date' => PremiumStandingService::displayDate($nextBilledAt, $user)]));
    }
}
