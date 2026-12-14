<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Premium Launch Switch
    |--------------------------------------------------------------------------
    |
    | While false, premium features are open to everyone and their badge reads
    | "Early access". Once true, they are open only to users with premium and
    | the badge reads "Premium". Set with the PREMIUM_ENFORCED Fly secret (#951).
    |
    */

    'premium_enforced' => env('PREMIUM_ENFORCED', false),

    /*
    |--------------------------------------------------------------------------
    | Feature Tiers
    |--------------------------------------------------------------------------
    |
    | One entry per App\Enums\Feature case, keyed by its value, set to "free"
    | or "premium". git log on this file is the history of every move.
    |
    */

    'tiers' => [
        'statistics' => 'premium',
        'saving_load' => 'premium',
        'shared_piggy_bank_invites' => 'premium',
        'vault_finish_date' => 'free',
        'match_my_bank' => 'premium',
        'goal_change' => 'premium',
    ],

    /*
    |--------------------------------------------------------------------------
    | Premium Prices
    |--------------------------------------------------------------------------
    |
    | Shown on the Pricing page, and must match the Paddle catalog (#41, #978).
    | Only USD is priced; every other currency, EUR included, is Paddle's
    | automatic conversion from USD.
    |
    */

    'prices' => [
        'USD' => ['monthly' => '2.99', 'yearly' => '19.99'],
    ],

];
