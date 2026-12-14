<?php

namespace App\Http\Controllers;

use App\Http\Requests\CompletePaddleCheckoutRequest;
use App\Http\Requests\StartPaddleCheckoutRequest;
use App\Services\PaddleCheckoutGuard;
use App\Services\PaddleClient;
use App\Services\PaddleCustomData;
use App\Services\PremiumStandingService;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

/**
 * Buy on the Pricing page (#985). The page asks here before opening Paddle's checkout, so
 * the server decides whether a checkout may start and writes the custom data itself.
 * Called at click time only; no page build calls Paddle.
 */
class PaddleCheckoutController extends Controller
{
    /**
     * A transaction for the chosen plan, or a refusal the page shows above the buttons.
     */
    public function start(
        StartPaddleCheckoutRequest $request,
        PremiumStandingService $standings,
        PaddleCheckoutGuard $guard,
        PaddleClient $paddle,
        PaddleCustomData $customData,
    ): JsonResponse {
        abort_unless(config('features.premium_enforced'), 404);

        $user = $request->user();
        $plan = $request->validated('plan');

        if ($guard->isPending($user)) {
            return response()->json(['message' => __('checkout.processing')], 409);
        }

        if (! $standings->for($user)['standing']->canBuy()) {
            return response()->json(['message' => __('checkout.already_subscribed')], 409);
        }

        $priceId = config("services.paddle.prices.{$plan}");

        if (! $priceId) {
            Log::error('Paddle checkout refused: no price id is configured for the plan.', ['plan' => $plan]);

            return response()->json(['message' => __('checkout.unreachable')], 503);
        }

        try {
            $transactionId = $guard->transactionFor($user, $plan, fn () => $paddle->createTransaction($priceId, $customData->forUser($user)));
        } catch (HttpClientException $exception) {
            Log::warning('Paddle checkout could not start: Paddle could not be reached.', ['user' => $user->id, 'error' => class_basename($exception)]);

            return response()->json(['message' => __('checkout.unreachable')], 503);
        }

        return response()->json(['transaction_id' => $transactionId]);
    }

    /**
     * Paddle.js reported a completed checkout: block a second one until the webhook
     * records the payment. Accepted only for a transaction made here for this user.
     */
    public function completed(CompletePaddleCheckoutRequest $request, PaddleCheckoutGuard $guard): JsonResponse
    {
        $marked = $guard->markPending($request->user(), $request->validated('transaction_id'));

        return response()->json(['pending' => $marked], $marked ? 200 : 422);
    }
}
