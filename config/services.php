<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
     * Support tickets are mirrored to Freshdesk on creation (see
     * SupportController::syncToFreshdesk). Left unset in an environment with
     * no Freshdesk account — the sync is skipped rather than attempted.
     */
    'freshdesk' => [
        'domain'         => env('FRESHDESK_DOMAIN'),
        'api_key'        => env('FRESHDESK_API_KEY'),

        // Shared secret sent back as a custom header by the Freshdesk automation
        // rule that posts agent replies to /api/webhooks/freshdesk — see
        // FreshdeskWebhookController::secretIsValid.
        'webhook_secret' => env('FRESHDESK_WEBHOOK_SECRET'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Live API guard
    |--------------------------------------------------------------------------
    |
    | Both default to false so a developer machine cannot spend money or alter the
    | live storefront by accident. Enable deliberately, per environment.
    |
    */

    'live_guard' => [
        'supplier_orders'  => env('SUPPLIER_LIVE_ORDERS_ENABLED', false),
        'g2g_store_writes' => env('G2G_LIVE_STORE_WRITES_ENABLED', false),

        /*
         * Separate from G2G, because the marketplaces are independent and G2A bills
         * for every offer created. Enabling one says nothing about the other.
         */
        'g2a_store_writes' => env('G2A_LIVE_STORE_WRITES_ENABLED', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Wallet balance alerting
    |--------------------------------------------------------------------------
    |
    | Fallback minimum used by suppliers:check-balances. Any supplier may override
    | it with its own 'balance_threshold' entry. A wallet reaching zero halts
    | fulfilment for everything routed to that supplier, so this should sit well
    | above a single order's cost.
    |
    */

    'default_balance_threshold' => env('SUPPLIER_BALANCE_THRESHOLD', 50),

    /*
    |--------------------------------------------------------------------------
    | Currency rates
    |--------------------------------------------------------------------------
    |
    | Units of each currency per 1 USD, used to compare offers priced in different
    | currencies. A currency that is absent here is not guessed at — its offers are
    | simply left out of cross-currency price comparison, because an invented rate
    | would send real orders to the wrong supplier.
    |
    | TODO: replace with a live FX feed. These are static and will drift; a stale
    | rate quietly distorts which supplier appears cheapest. CurrencyConverter's
    | interface does not change when that happens.
    |
    */

    'currency' => [
        // Fetch live rates rather than relying on hand-entered ones.
        'auto_fetch' => env('FX_AUTO_FETCH', true),

        // Any feed returning {"rates": {"EUR": 0.92, ...}} against a USD base.
        // The default is free and needs no key.
        'rates_url' => env('FX_RATES_URL', 'https://open.er-api.com/v6/latest/USD'),

        'cache_hours' => env('FX_CACHE_HOURS', 12),

        /*
        | Added on top of every cross-currency conversion.
        |
        | The mid-market rate is not what actually leaves the account: card issuers
        | and payment rails take a cut on international settlement. Converting at
        | the headline rate therefore understates real cost and quietly eats margin.
        |
        | 2.5% sits in the middle of the 2-3% the client suggested. Raise it if
        | actual settlement costs come in higher.
        */
        'buffer_percent' => env('FX_BUFFER_PERCENT', 2.5),

        /*
        | How close a G2G attribute option's converted amount has to land to a
        | product's own face_value_amount to count as the same denomination in
        | a different currency (SyncProductToG2GJob's currency-aware attribute
        | fallback). Deliberately its own setting, not buffer_percent above --
        | that one is calibrated for pessimistic cost estimation, a different
        | question with a different acceptable margin. A candidate outside
        | this tolerance is never selected, however close it is; "closest
        | wins" is not a rule this fallback follows.
        */
        'fx_face_value_tolerance_percent' => env('FX_FACE_VALUE_TOLERANCE_PERCENT', 5),
    ],

    /*
    | Rates pinned by hand, as units per 1 USD. Anything here overrides the live
    | feed for that currency — useful to correct a bad rate without waiting on the
    | provider. Currencies absent from both are never guessed at; their offers stay
    | out of cross-currency comparison.
    */
    'currency_rates' => [
    ],

    /*
    |--------------------------------------------------------------------------
    | Tax reporting exchange rates
    |--------------------------------------------------------------------------
    |
    | Separate from the pricing rates above, and deliberately so.
    |
    | Pricing converts to USD and adds a fee buffer, because its job is to compare
    | supplier costs conservatively. Tax reporting needs the plain published rate
    | from a recognised source, with no buffer — putting a margin-safety adjustment
    | into a tax return would be wrong.
    |
    | Invoices are reported in NZD. The source name is stored on every invoice so
    | any figure can be traced back to where its rate came from.
    |
    */

    'tax_fx' => [
        /*
         * Leave unset unless the feed below genuinely is that source.
         *
         * This previously said "RBNZ" while the rates came from a free public API,
         * so every invoice carried a provenance that was not true. Unset, the name
         * is taken from the feed's own host and cannot misstate where a tax figure
         * came from.
         */
        'source_name' => env('TAX_FX_SOURCE'),

        // Any feed returning {"rates": {"AUD": 0.92, ...}} quoted per 1 NZD.
        'rates_url' => env('TAX_FX_RATES_URL', 'https://open.er-api.com/v6/latest/NZD'),

        'cache_hours' => env('TAX_FX_CACHE_HOURS', 12),

        // Rates pinned by hand, per 1 NZD. Overrides the feed entirely when set.
        'rates' => [
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Retail pricing
    |--------------------------------------------------------------------------
    |
    | The currency products are sold in, across every marketplace. Set to EUR at
    | the client's request on 21 Aug, since most suppliers quote in euros and one
    | consistent retail currency is easier for buyers and for reconciliation.
    |
    | This converts the sell side only. Supplier costs stay in whatever the
    | supplier actually charges, because the invoices and the NZD tax figures are
    | built on those and rewriting them would break the trail back to what was
    | really paid. Where no published rate exists the price stays in the supplier's
    | currency and says so, rather than converting at a guess.
    |
    */

    'pricing' => [
        'retail_currency' => env('RETAIL_CURRENCY', 'EUR'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Fulfilment safeguards
    |--------------------------------------------------------------------------
    |
    | Checked before an order is bought from a supplier. Both exist so that a wrong
    | answer costs an operator a minute rather than costing real money: an order that
    | fails either is held, not purchased, and can be retried once it is looked at.
    |
    */

    'fulfilment' => [
        /*
         * Units bought automatically. Above this an order waits for a person. A
         * marketplace order for hundreds of units is either a genuine bulk sale worth
         * a glance or a mistake worth catching before the wallet is drained.
         * Set to 0 to buy any quantity.
         */
        'max_auto_quantity' => (int) env('FULFILMENT_MAX_AUTO_QUANTITY', 10),

        /*
         * Refuse to fulfil a sale for less than it costs to buy. Supplier prices move
         * between a listing going up and an order arriving, and a loss-making sale is
         * a pricing problem to fix rather than an order to quietly complete.
         */
        'refuse_below_cost' => env('FULFILMENT_REFUSE_BELOW_COST', false),

        /*
         * How long an order that has been paid but not fulfilled may sit before the
         * seller dashboard calls it overdue. Every paid order is our responsibility,
         * so this is a nudge for the operator, not an action for the order.
         */
        'overdue_after_minutes' => (int) env('FULFILMENT_OVERDUE_AFTER_MINUTES', 30),

        /*
         * How long a purchase that was started but never finished may sit before the
         * seller dashboard calls it stuck. A claim with no result means the supplier
         * may already have charged, so the text never says retry alone.
         */
        'stuck_claim_after_minutes' => (int) env('FULFILMENT_STUCK_CLAIM_AFTER_MINUTES', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Payments
    |--------------------------------------------------------------------------
    |
    | Stripe, as the client put it on 26 Aug, is "the initial placeholder and small
    | tester for the checkout so we can launch a live version". They are already
    | looking at Antom or Zen for the longer term, because digital keys are treated as
    | high risk and a mainstream processor may decline the account outright — and
    | applying to those gateways needs a live site, which needs a checkout first.
    |
    | So this is deliberately behind a small interface. Swapping the gateway later
    | should be a new adapter, not a rewrite of checkout.
    |
    | Test keys only for now. The live pair needs the real domain, per Stripe.
    |
    */

    'stripe' => [
        'key'          => env('STRIPE_KEY'),
        'secret'       => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),

        /*
         | Refuses to run against live keys unless this is set deliberately.
         |
         | Same reasoning as the supplier order guard: a test key cannot take a real
         | payment, so the only way to charge somebody by accident is to be pointed at
         | a live key without meaning to be.
         */
        'live_enabled' => env('STRIPE_LIVE_ENABLED', false),
    ],

    'relograde' => [
        'url' => env('RELOGRADE_API_URL'),
        'api_key' => env('RELOGRADE_API_KEY'),
    ],

    'g2g' => [
        'api_key'    => env('G2G_API_KEY'),
        'secret_key' => env('G2G_SECRET_KEY'),
        'user_id'    => env('G2G_USER_ID'),
        'base_url'   => env('G2G_BASE_URL'),

        /*
         * Requests per minute we allow ourselves against G2G.
         *
         * G2G does not publish a figure, so this is a conservative starting point
         * rather than a measured one — raise it once their real limit is known.
         * A quarter of it is held back for calls a customer is waiting on, so
         * listing the catalogue cannot starve an incoming order.
         */
        'requests_per_minute' => (int) env('G2G_REQUESTS_PER_MINUTE', 60),

        /*
         * How long G2G's catalogue metadata (product lists, product attributes) is
         * reused before being fetched again. This is what takes listing a product
         * from three API calls down to one; six hours is well inside how often G2G
         * changes a product's attributes, and flushG2GCache() clears it sooner.
         */
        'catalogue_cache_minutes' => (int) env('G2G_CATALOGUE_CACHE_MINUTES', 360),

        /*
         * The "How to Redeem" and closing-signature blocks appended to every G2G
         * offer's description, below the product's own text — see
         * SyncProductToG2GJob::buildG2GOfferDescription(). Kept here rather than
         * hardcoded in the job so copy can be changed without a deploy. Generic
         * on purpose: it has to read sensibly under a gift card, a game key, a
         * top-up or a subscription alike, since nothing here knows which one a
         * given product is.
         */
        'offer_redeem_instructions' => env(
            'G2G_OFFER_REDEEM_INSTRUCTIONS',
            "How to Redeem:\n".
            "1. Visit the official platform or service associated with your purchased product.\n".
            "2. Sign in to your account if required.\n".
            "3. Find the appropriate Redeem, Activate, or Code Redemption section.\n".
            "4. Enter the provided code exactly as shown and follow the on-screen instructions.\n".
            "5. Complete the redemption process and confirm that your product, content, or balance has been successfully added.\n".
            "\n".
            "Important:\n".
            "\xE2\x80\xA2 Make sure the product and region are correct before redeeming.\n".
            "\xE2\x80\xA2 Do not share your code with anyone.\n".
            "\xE2\x80\xA2 Once a code has been redeemed, it generally cannot be transferred or reused.\n".
            "\xE2\x80\xA2 For platform-specific redemption issues, please contact the relevant platform's support team."
        ),

        'offer_signature' => env(
            'G2G_OFFER_SIGNATURE',
            'Thank you for choosing us! We truly appreciate your business and hope you enjoy your purchase. '.
            'If you have any questions regarding your order, please feel free to contact us.'
        ),

    ],

    /*
    |--------------------------------------------------------------------------
    | Phase 2a suppliers
    |--------------------------------------------------------------------------
    |
    | Slots for the remaining suppliers. Credentials are not in hand yet, so each
    | one stays blank and its integration should treat a missing key as "not
    | configured" rather than attempting a call.
    |
    | Brolexy was in the original plan but removed from scope on 6 Aug.
    |
    | Catalog limits and quality thresholds live here too, because the plan
    | requires them to be applied when requesting the catalog rather than
    | filtered afterwards in PHP.
    |
    */

    // Gift cards, eSIM and mobile top-ups only. Telecom orders additionally
    // require the buyer's phone number to be passed through at fulfillment.
    'zendit' => [
        'api_key'            => env('ZENDIT_API_KEY'),
        'base_url'           => env('ZENDIT_BASE_URL', 'https://api.zendit.io/v1'),
        'testing_mode'       => env('ZENDIT_TESTING_MODE', true),
        'allowed_categories' => ['gift_cards', 'esim', 'mobile_topup'],
    ],

    // Full gift card catalog. Prices arrive in local currencies and need
    // converting before they are compared with other suppliers.
    'reloadly' => [
        'client_id'     => env('RELOADLY_CLIENT_ID'),
        'client_secret' => env('RELOADLY_CLIENT_SECRET'),
        'base_url'      => env('RELOADLY_BASE_URL', 'https://giftcards-sandbox.reloadly.com'),
        'auth_url'      => env('RELOADLY_AUTH_URL', 'https://auth.reloadly.com/oauth/token'),
        'sandbox'       => env('RELOADLY_SANDBOX', true),
    ],

    // CD keys and pins only. Will not connect until the calling server's IP has
    // been whitelisted by Keybin.
    'keybin' => [
        'api_key'              => env('KEYBIN_API_KEY'),
        'base_url'             => env('KEYBIN_BASE_URL', 'https://api.keybin.net'),
        /*
         * Quality rules, set by the client on 19 Aug.
         *
         * Keybin is a marketplace of many merchants, so choosing which listing to
         * resell is the integration. Rating alone is not enough: a five-star
         * merchant with four completed orders has not been tested by anything, and
         * the bad-key percentage is what actually predicts a customer complaint.
         */
        'min_merchant_rating'   => (float) env('KEYBIN_MIN_MERCHANT_RATING', 4.5),
        'min_merchant_orders'   => (int) env('KEYBIN_MIN_MERCHANT_ORDERS', 100),
        'max_bad_keys_percent'  => (float) env('KEYBIN_MAX_BAD_KEYS_PERCENT', 2),
        'allowed_product_types' => ['key', 'giftcard', 'gift_card', 'cd_key', 'pin'],

        /*
         * Keybin has no separate sandbox host. These specific products settle with
         * a "test" status and never draw on the wallet, which is the only way to
         * exercise the purchase and delivery path without spending real money.
         */
        'test_product_ids' => [
            '11000000300', // API Test product #1, text keys
            '10000048369', // API Test product #3, image keys
            '10000048370', // API Test product #2, text keys
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Phase 2b marketplace
    |--------------------------------------------------------------------------
    |
    | G2A provides no sandbox, so every call made with these credentials is live.
    |
    */

    'g2a' => [
        'api_hash'   => env('G2A_API_HASH'),
        'api_secret' => env('G2A_API_SECRET'),
        'email'      => env('G2A_EMAIL'),

        /*
         * Sandbox by default, and deliberately.
         *
         * The same credentials authenticate against both hosts, so nothing but this
         * URL separates a test from a real purchase. Point it at api.g2a.com only
         * when live buying is actually intended.
         */
        'base_url'   => env('G2A_BASE_URL', 'https://sandboxapi.g2a.com'),

        /*
         * What G2A quotes prices in.
         *
         * They do not say, anywhere: the catalogue carries bare numbers and the
         * documented `currency` parameter is accepted and ignored. Set this to match
         * the currency configured on the G2A account. Left unset, the catalogue is
         * imported with an unknown currency and stays out of cross-currency price
         * comparison, which is correct but means G2A never wins a routing decision.
         */
        'catalogue_currency' => env('G2A_CATALOGUE_CURRENCY'),

        /*
         * Authenticates G2A's own calls INTO DigVault's Merchant API
         * (POST /reservation, PUT|DELETE /reservation/{id}, POST /order,
         * GET /order/{id}/inventory) -- see App\Http\Middleware\G2AMerchantAuth.
         *
         * The official User Guide confirms the seller registers an "API URL"
         * and "Token URL" with G2A for this contract, but does not document
         * the literal header/token exchange G2A uses when calling in. A
         * static bearer token, checked by this one middleware, is this
         * engagement's own placeholder until that scheme is confirmed --
         * deliberately isolated so swapping it for G2A's real mechanism
         * later touches one file, not the five route handlers.
         *
         * Confirmed, Oct 2026: G2A's own Merchant API setup screen asks for a
         * Client ID, a Client Secret and a Token URL -- a standard OAuth2
         * client-credentials exchange (see MerchantOAuthController). This
         * static token is kept only as a manual-testing fallback;
         * G2AMerchantAuth accepts either.
         */
        'merchant_inbound_token' => env('G2A_MERCHANT_INBOUND_TOKEN'),

        /**
         * The Client ID/Secret DigVault hands to G2A for that exchange --
         * generated here, not supplied by G2A, so any random strong value
         * works (e.g. `php artisan tinker` -> Str::random(40)). Entered on
         * the Settings screen like every other credential; the env vars are
         * only the deployed default.
         */
        'merchant_client_id'     => env('G2A_MERCHANT_CLIENT_ID'),
        'merchant_client_secret' => env('G2A_MERCHANT_CLIENT_SECRET'),
    ],

    /*
     * Catalogue walking.
     *
     * A slice stops short of the queue worker's own timeout and hands over to the
     * next job. Keep it comfortably below whatever --timeout the worker runs with:
     * a worker kills a job with a signal, which the job cannot catch, and everything
     * it had not yet imported is lost rather than resumed.
     */
    'sync' => [
        'slice_seconds' => (int) env('CATALOG_SLICE_SECONDS', 240),
    ],

];
