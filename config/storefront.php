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
    | Storefront languages
    |--------------------------------------------------------------------------
    |
    | The popular-languages list for the header language selector. Keyed by the
    | locale code used for both the session value and the translation file in
    | lang/{code}.json. 'native' is what that language calls itself, which is
    | what a shopper who does not read English is looking for in the list.
    |
    */

    'locales' => [
        'en' => ['label' => 'English', 'native' => 'English', 'rtl' => false],
        'es' => ['label' => 'Spanish', 'native' => 'Español', 'rtl' => false],
        'fr' => ['label' => 'French', 'native' => 'Français', 'rtl' => false],
        'de' => ['label' => 'German', 'native' => 'Deutsch', 'rtl' => false],
        'ar' => ['label' => 'Arabic', 'native' => 'العربية', 'rtl' => true],
        'zh' => ['label' => 'Chinese', 'native' => '中文', 'rtl' => false],
        'pt' => ['label' => 'Portuguese', 'native' => 'Português', 'rtl' => false],
        'it' => ['label' => 'Italian', 'native' => 'Italiano', 'rtl' => false],
        'ja' => ['label' => 'Japanese', 'native' => '日本語', 'rtl' => false],
        'ru' => ['label' => 'Russian', 'native' => 'Русский', 'rtl' => false],
    ],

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

    /*
    |--------------------------------------------------------------------------
    | Homepage hero media
    |--------------------------------------------------------------------------
    |
    | The cover-art collage next to the hero headline. `images` lets an operator
    | pin specific artwork (a promo campaign, say) without a deploy; left empty,
    | the homepage falls back to real cover art from the game keys currently
    | featured there — actual supplier-provided product imagery already shown
    | elsewhere on the site, rather than third-party platform logos or artwork
    | this project has no rights to ship.
    |
    */

    'hero' => [
        'media_enabled' => true,
        'media_limit'   => 5,
        'images'        => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Bottom-left homepage mascot (the gold vault character)
    |--------------------------------------------------------------------------
    |
    | The client's sketch: a 3D gold vault character with arms/legs, holding a
    | wrench, coins spilling from an open door. That asset isn't ready yet, so
    | this ships with a hand-drawn SVG/CSS fallback and a container built to
    | accept the real thing later without touching the Blade/CSS again.
    |
    | media_type: 'fallback' (default; the SVG/CSS built here), 'video' (webm
    | or mp4, set media_path to its URL), or 'image' (an animated .apng/.gif
    | or a static 3D .png/.webp render, set media_path to its URL). All are
    | plain browser media elements — no animation library involved.
    | Swapping media_type/media_path is the whole update — no deploy of new
    | markup required for that step.
    |
    */

    'left_mascot' => [
        'enabled'    => env('STOREFRONT_LEFT_MASCOT', true),
        'media_type' => env('STOREFRONT_LEFT_MASCOT_TYPE', 'fallback'),
        'media_path' => env('STOREFRONT_LEFT_MASCOT_PATH'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Hero banner vault (the swinging-door animation on the homepage)
    |--------------------------------------------------------------------------
    |
    | Same swap pattern and media_type values as left_mascot above:
    | 'fallback' (default; the hand-built SVG/CSS door-swing in
    | hero-vault.blade.php), 'video', or 'image'. No real asset is
    | configured yet.
    |
    | The coin/key/mini-card spill burst is CSS-timed against
    | --dv-hero-vault-cycle (see storefront.css) independently of which vault
    | body is showing, so it keeps running the same way over a video/image
    | asset as it does over the fallback — it is not baked into either one.
    | It will only look synced with a real asset if that asset's own loop
    | length matches cycle_seconds; there's no deeper coupling than that.
    |
    */

    'hero_vault' => [
        'media_type'    => env('STOREFRONT_HERO_VAULT_TYPE', 'fallback'),
        'media_path'    => env('STOREFRONT_HERO_VAULT_PATH'),
        'cycle_seconds' => env('STOREFRONT_HERO_VAULT_CYCLE', 8),
    ],

];
