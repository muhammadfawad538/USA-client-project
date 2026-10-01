<?php

return [

    /*
    |--------------------------------------------------------------------------
    | DV Gold
    |--------------------------------------------------------------------------
    |
    | The rules from the brand portfolio, in one place because they are the sort of
    | numbers a business changes: currently 5 points for every 2 dollars spent (earn
    | 500 points to get 5 dollars of your next purchase). Expiration Policy - 3 months.
    |
    | So 2.5 points per unit spent, and 100 points is worth one unit back. Points are
    | held in the retail currency's terms; the ledger stores points, never money, so
    | a change of retail currency does not silently revalue everyone's balance.
    |
    */

    'points_per_unit_spent' => (float) env('LOYALTY_POINTS_PER_UNIT', 2.5),

    'points_per_unit_value' => (int) env('LOYALTY_POINTS_PER_UNIT_VALUE', 100),

    /*
     | How long a point lives from the day it was earned.
     |
     | Expiry is per earning, not per account: points earned in a given month expire
     | three months later even if the customer earned more since. Anything else would
     | mean a single purchase silently extending the life of every point they hold.
     */
    'expires_after_months' => (int) env('LOYALTY_EXPIRY_MONTHS', 3),

    /*
     | Tiers, shown as progress rather than as a discount.
     |
     | The client's subscription perks are not settled, so these deliberately carry no
     | entitlements yet: they are recognition, and the discounts live with the Vault
     | subscriptions when those are specified.
     */
    'tiers' => [
        ['name' => 'Bronze',  'points' => 0],
        ['name' => 'Silver',  'points' => 2500],
        ['name' => 'Gold',    'points' => 10000],
        ['name' => 'Phoenix', 'points' => 25000],
    ],

];
