<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Modules not yet announced to the client
    |--------------------------------------------------------------------------
    |
    | Accounts, basket, support, pre-orders, gift cards, DV Gold and the blog are
    | built and tested, but are held back on staging so they can be walked through
    | with the client in their own update rather than being stumbled across.
    |
    | On by default, so tests and local development exercise everything. Staging sets
    | STOREFRONT_PREVIEW_MODULES=false, which hides the navigation and answers those
    | routes with a 404 — a hidden link is not concealment if the URL still works.
    |
    | Nothing is removed and no data is touched. Flip the env var to reveal them.
    |
    */

    'preview_modules' => env('STOREFRONT_PREVIEW_MODULES', true),

    /*
    |--------------------------------------------------------------------------
    | Gift card brands sold on the storefront
    |--------------------------------------------------------------------------
    |
    | The client's instruction on 25 Aug: "we don't have to include all of the
    | brands here. We can filter down to only the top 200 popular brands."
    |
    | The catalogue holds thousands of gift card brands, most of them regional
    | names a shopper would not recognise, and a shop full of those reads as
    | clutter rather than choice. The marketplaces still carry all of them.
    |
    | This is an allow-list rather than a count, deliberately. "Top 200" by our own
    | stock depth would rank on how many denominations a supplier happens to offer,
    | which has nothing to do with whether a buyer has heard of the brand.
    |
    | Matching is on a normalised substring, so "amazon" covers "Amazon.de" and
    | "Amazon US". Names are lowercase.
    |
    | This is the client's own shortlist, from the spreadsheet they sent on 26 Aug,
    | kept in their priority order: must keep, recommended, nice to have. Aliases are
    | included where supplier data spells a brand differently ("apple" and "itunes"
    | are one brand to a shopper).
    |
    | Trimming to the must-keep tier is a matter of deleting the two blocks below,
    | which is the sort of edit this should stay simple enough to allow.
    |
    */

    'gift_card_brands' => [
        // Priority 1: Must keep
        'amazon',
        'netflix',
        'spotify',
        'disney',
        'apple',
        'itunes',
        'google play',
        'microsoft 365',
        'office 365',
        'adobe',
        'nike',
        'adidas',
        'zalando',
        'starbucks',
        'mcdonald',
        'airbnb',
        'booking.com',
        'visa',
        'mastercard',
        'walmart',
        'target',
        'best buy',
        'home depot',
        'chipotle',
        'john lewis',
        'marks & spencer',
        'marks and spencer',
        'tesco',
        'argos',
        'currys',
        'carrefour',
        'mediamarkt',
        'fnac',
        'el corte ingles',
        'el corte inglés',
        'douglas',
        'noon',
        'dubai mall',
        'mall of the emirates',
        'vox cinemas',
        'virgin megastore',
        'rakuten',
        'flipkart',
        'shopee',
        'woolworths',
        'lazada',
        'mercado libre',
        'falabella',
        'liverpool',
        'rappi',
        'ifood',

        // Priority 2: Recommended
        'ebay',
        'costco',
        'ikea',
        'decathlon',
        'youtube',
        'apple music',
        'canva',
        'samsung',
        'zara',
        'h&m',
        'shein',
        'uniqlo',
        'lululemon',
        'crocs',
        'sephora',
        'subway',
        'kfc',
        'domino',
        'uber',
        'expedia',
        'marriott',
        'hilton',
        'american express',
        'amex',
        'lego',
        'ticketmaster',

        // Priority 3: Nice to have
        'etsy',
        'prime video',
        'audible',
        'puma',
        'under armour',
        'foot locker',
        'vans',
        'body shop',
        'mac cosmetics',
        'burger king',
        'pizza hut',
        'ihg',
        'trip.com',
    ],


    /*
     * How the top banner rotates.
     *
     * The client's words on 28 Aug: dynamic, but "configured correctly at slow
     * speeds to not be distracting". Eight seconds is a slow read rather than a
     * carousel that snatches attention, and it is a setting so it can be tuned
     * without a deploy.
     */
    'banner' => [
        'seconds_per_slide' => (int) env('STOREFRONT_BANNER_SECONDS', 8),
    ],

];
