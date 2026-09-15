<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Vault subscriptions
    |--------------------------------------------------------------------------
    |
    | The three tiers from the brand portfolio. "discount_max_items" caps the flat
    | discount to a fixed number of non-discounted items per order — enforcing that
    | cap is checkout logic, not built here yet. "signup_credit_amount" is granted
    | once, on subscribe(); "monthly_credit_amount" is granted every billing period
    | by subscriptions:issue-credits. Both expire "credit_expiry_months" after the
    | grant. "claimable_gift_card_amount" is a one-time perk, issued only when the
    | customer claims it via SubscriptionService::claimGiftCard().
    |
    */

    'currency' => env('SUBSCRIPTION_CURRENCY', 'USD'),

    'tiers' => [
        'silver' => [
            'name'                       => 'Silver Vault',
            'price_amount'               => 20.00,
            'discount_percent'           => 4,
            'discount_max_items'         => 5,
            'signup_credit_amount'       => 5.00,
            'monthly_credit_amount'      => 0.00,
            'credit_expiry_months'       => 3,
            'points_multiplier'          => 2,
            'claimable_gift_card_amount' => 0.00,
            'gift_card_expiry_months'    => 6,
            'priority_support'           => false,
        ],

        'gold' => [
            'name'                       => 'Gold Vault',
            'price_amount'               => 40.00,
            'discount_percent'           => 6,
            'discount_max_items'         => 5,
            'signup_credit_amount'       => 0.00,
            'monthly_credit_amount'      => 10.00,
            'credit_expiry_months'       => 3,
            'points_multiplier'          => 2,
            'claimable_gift_card_amount' => 5.00,
            'gift_card_expiry_months'    => 6,
            'priority_support'           => true,
        ],

        'diamond' => [
            'name'                       => 'Diamond Vault',
            'price_amount'               => 80.00,
            'discount_percent'           => 10,
            'discount_max_items'         => 5,
            'signup_credit_amount'       => 0.00,
            'monthly_credit_amount'      => 20.00,
            'credit_expiry_months'       => 3,
            'points_multiplier'          => 3,
            'claimable_gift_card_amount' => 10.00,
            'gift_card_expiry_months'    => 6,
            'priority_support'           => true,
        ],
    ],

];
