<?php

namespace App\Http\Controllers;

use App\Enums\Feature;
use App\Helpers\PremiumHelper;
use App\Services\PremiumStandingService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PricingController extends Controller
{
    /**
     * The public Pricing page (#978): the free plan, and Premium with its prices from
     * config/features.php and its features from the catalogue. While the launch switch is
     * on it sells (#985): each signed-in viewer sees the sentence for their PremiumStanding
     * and Buy only when buying would not charge them twice. Nothing here calls Paddle.
     */
    public function __invoke(Request $request, PremiumStandingService $standings): View
    {
        $prices = PremiumHelper::prices();

        $usd = config('features.prices.USD');
        $yearlySavingPercent = (int) round((1 - $usd['yearly'] / (12 * $usd['monthly'])) * 100);

        $premiumFeatures = collect(Feature::cases())->filter(fn (Feature $feature): bool => $feature->isPremium());

        $onSale = (bool) config('features.premium_enforced');
        $standing = $onSale && $request->user() ? $standings->for($request->user()) : null;

        return view('pricing', compact('prices', 'yearlySavingPercent', 'premiumFeatures', 'onSale', 'standing'));
    }
}
