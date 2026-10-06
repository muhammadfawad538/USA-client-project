<?php

namespace App\Services\Catalog;

use App\Services\Suppliers\Data\SupplierProductData;

/**
 * The seven storefront categories, and the sync rule attached to each.
 *
 * Taken from the brand assets portfolio the client sent on 21 Aug, and scoped by
 * their correction on 24 Aug: **these rules govern the storefront only.** G2G, G2A
 * and Eneba carry whatever we choose to sell there, with no region restriction at
 * all. The storefront is the one the client is personally responsible for, and they
 * want it global-first so a buyer is not shown a key they cannot redeem.
 *
 *   1. Game keys           storefront shows worldwide-redeemable only
 *   2. Gaming gift cards   region-locked ones shown in their own region
 *   3. Gift cards          popular brands only, region-locked shown in their region
 *   4. Payment cards       global by default, region-locked shown in its own region
 *   5. eSIMs               marketplaces only, not sold on the storefront
 *   6. Software            shown by the customer's region
 *   7. Telecommunications  marketplaces only, not sold on the storefront
 *   8. Other               catch-all, never sold on the storefront
 *
 * Refined by the client on 25 Aug: gaming gift cards are no longer dropped for being
 * region-locked, they are shown inside their own region; plain gift cards are cut back
 * to well-known brands so the shop is not thousands of names nobody recognises; and
 * eSIMs and telecoms come off the storefront entirely. All three still sell on the
 * marketplaces, which remain unrestricted.
 *
 * A supplier's own category names are kept as they arrive, in `products.category`.
 * This is the separate canonical answer, because five suppliers spell the same idea
 * five ways and the storefront needs one.
 */
final class StoreCategory
{
    public const GAME_KEYS          = 'game_keys';
    public const GAMING_GIFT_CARDS  = 'gaming_gift_cards';
    public const GIFT_CARDS         = 'gift_cards';
    public const PAYMENT_CARDS      = 'payment_cards';
    public const ESIMS              = 'esims';
    public const SOFTWARE           = 'software';
    public const TELECOMMUNICATIONS = 'telecommunications';
    public const OTHER              = 'other';

    /** Storefront visibility, decided per product by its category and region. */
    public const VISIBLE_GLOBALLY = 'global';
    public const VISIBLE_IN_REGION = 'region';
    public const HIDDEN = 'hidden';

    /**
     * Regions that mean "anyone, anywhere".
     *
     * An unknown region is not one of them. A product whose region the supplier never
     * stated is not evidence that it is worldwide, and treating it as such is how a
     * region-locked key reaches a customer who cannot redeem it.
     */
    private const WORLDWIDE = ['GLOBAL', 'WORLDWIDE', 'WW', 'ROW'];

    /** Gaming platforms whose wallet top-ups belong in gaming gift cards. */
    private const GAMING_BRANDS = [
        'playstation', 'psn', 'xbox', 'nintendo', 'eshop', 'steam', 'riot', 'valorant',
        'roblox', 'robux', 'overwatch', 'blizzard', 'battle.net', 'ea play', 'origin',
        'ubisoft', 'epic games', 'gog', 'league of legends', 'fortnite', 'minecraft',
        'twitch', 'razer gold', 'garena', 'free fire', 'pubg', 'mobile legends',
    ];

    /**
     * Platform values that actually mean gaming.
     *
     * Named rather than inferred, and the difference is not academic. The rule used
     * to be "any platform that is not PC or MOBILE", which made gaming cards out of
     * an Albert Heijn supermarket card, Intersport, Zalando and Netflix, purely
     * because Keybin files them under a platform called "Other". Absence of evidence
     * is not evidence of gaming.
     *
     * Matched as substrings, so "Xbox Live" and "XBOX" both land on 'xbox'.
     */
    private const GAMING_PLATFORMS = [
        'psn', 'playstation', 'xbox', 'steam', 'nintendo', 'eshop', 'switch',
        'battle.net', 'blizzard', 'epic', 'origin', 'uplay', 'ubisoft', 'gog',
        'rockstar', 'riot', 'roblox', 'garena', 'ea app', 'ea play',
    ];

    private static function isGamingPlatform(string $platform): bool
    {
        return $platform !== '' && self::matches(strtolower($platform), self::GAMING_PLATFORMS);
    }

    /**
     * The brand a product's own name states, when the supplier gives none.
     *
     * Keybin sends a publisher for some products and nothing for others, so the
     * dashboard showed a dash for ten thousand rows and the client asked about it.
     * For a card the brand is not a guess: "Steam Gift Card 10 EUR" is Steam and
     * says so. Only brands we already know are matched, so nothing is invented.
     *
     * Cards only, and that restriction is the whole point. "Steam Gift Card" is
     * Steam credit, so Steam is the brand. "Risk of Rain 2 Steam Key" is a game
     * that happens to be delivered through Steam, and calling its brand Steam
     * would be wrong. A game's brand is its publisher, which the supplier either
     * states or does not.
     *
     * Longest match wins, or "google play" would be found as "google".
     */
    public static function brandFrom(?string $name, ?string $storeCategory = null): ?string
    {
        $cardLike = in_array($storeCategory, [
            self::GIFT_CARDS,
            self::GAMING_GIFT_CARDS,
            self::PAYMENT_CARDS,
            self::TELECOMMUNICATIONS,
        ], true);

        if (! $cardLike) {
            return null;
        }

        $haystack = strtolower(trim((string) $name));

        if ($haystack === '') {
            return null;
        }

        $known = array_unique(array_merge(
            self::GAMING_BRANDS,
            self::PAYMENT_BRANDS,
            self::SOFTWARE_BRANDS,
            array_values((array) config('storefront.gift_card_brands', [])),
        ));

        usort($known, fn ($a, $b) => strlen($b) <=> strlen($a));

        foreach ($known as $brand) {
            $brand = strtolower(trim((string) $brand));

            if ($brand !== '' && str_contains($haystack, $brand)) {
                return $brand;
            }
        }

        /*
         * Not a brand we know, so read the supplier's own naming instead.
         *
         * Cards are named brand first: "Media Markt Gift Card 50 EUR - GERMANY",
         * "DoorDash Gift Card 50 USD", "BITSA CARD 25 EUR". Taking what comes before
         * the card wording, or before the amount, gets the brand without inventing
         * one. Safe here only because this method already refuses everything that is
         * not a card.
         */
        $lead = preg_split('/\b(gift ?card|game ?card|e-?gift|voucher|top ?up|card)\b|\d/', $haystack, 2)[0] ?? '';
        $lead = trim(preg_replace('/[^a-z0-9&.\s-]+/', ' ', $lead));
        $lead = trim(preg_replace('/\s+/', ' ', $lead), " -.");

        // Two characters is not a brand, and a whole sentence is not one either.
        return (strlen($lead) >= 3 && str_word_count($lead) <= 5) ? $lead : null;
    }

    /**
     * Whether this is a game rather than an application, despite the brand match.
     *
     * "Windows" is in the software brand list because Windows is software, but
     * suppliers also use it to say which platforms a game runs on: "Middle-earth:
     * Shadow of War - Windows 11/Xbox One Key" is a game. Naming a console or a
     * games store settles it, and it settles the cases the platform field cannot,
     * because Microsoft Store sells both Windows and Xbox titles.
     */
    private static function readsAsAGame(string $haystack, string $platform): bool
    {
        return self::isGamingPlatform($platform) || self::matches($haystack, self::GAMING_BRANDS);
    }

    /** Brands that carry stored value for use across platforms rather than one store. */
    private const PAYMENT_BRANDS = [
        'paypal', 'rewarble', 'wise', 'flexepin', 'flexipin', 'paysafecard', 'mifinity',
        'neosurf', 'astropay', 'crypto', 'bitcoin', 'binance', 'skrill', 'neteller',
        'cashlib', 'jeton', 'perfect money', 'visa', 'mastercard', 'prepaid',
    ];

    private const SOFTWARE_BRANDS = [
        'windows', 'microsoft office', 'office 365', 'microsoft 365', 'norton', 'mcafee',
        'kaspersky', 'avast', 'avg', 'bitdefender', 'eset', 'malwarebytes', 'nordvpn',
        'expressvpn', 'surfshark', 'cyberghost', 'adobe', 'autodesk', 'corel', 'parallels',
        'antivirus', 'vpn', 'office professional',
    ];

    /**
     * @return array<string, array{label: string, rule: string, worldwide_only: bool, region_toggle: string}>
     */
    public static function all(): array
    {
        return [
            self::GAME_KEYS => [
                'label'          => 'Game Keys',
                'rule'           => 'Storefront shows worldwide-redeemable keys only. Region-locked titles are catalogued and sold on the marketplaces, just not on the storefront.',
                'worldwide_only' => true,
                'region_toggle'  => 'none',
                'on_storefront'  => true,
            ],
            self::GAMING_GIFT_CARDS => [
                'label'          => 'Gaming Gift Cards',
                'rule'           => 'Global cards shown to everyone. Region-locked wallet top-ups shown to buyers in that region.',
                'worldwide_only' => false,
                'region_toggle'  => 'global_default',
                'on_storefront'  => true,
            ],
            self::GIFT_CARDS => [
                'label'          => 'Gift Cards',
                'rule'           => 'Global ones shown to everyone, region-locked ones to buyers in that region. No brand allowlist: the full regional catalogue is shown.',
                'worldwide_only' => false,
                'region_toggle'  => 'global_default',
                'on_storefront'  => true,
                /*
                 * Reopened. This was the client's own curation from 26 Aug, cut down
                 * to a ~120-brand allowlist in config('storefront.gift_card_brands')
                 * so a shopper would not wade through brands nobody recognises. In
                 * practice it was holding back 1,667 of 2,204 imported gift cards —
                 * three quarters of the category, live and in stock — which is a
                 * different thing than trimming clutter. Lifted here rather than by
                 * emptying the allowlist, so the brand list stays intact if the gate
                 * is ever wanted back.
                 */
                'popular_brands_only' => false,
            ],
            self::PAYMENT_CARDS => [
                'label'          => 'Payment Cards',
                'rule'           => 'Global by default, region-locked shown in their own region. Highest fraud exposure of the eight.',
                'worldwide_only' => false,
                'region_toggle'  => 'global_default',
                'on_storefront'  => true,
            ],
            self::ESIMS => [
                'label'          => 'eSIMs',
                'rule'           => 'Marketplaces only. Taken off the storefront by the client on 25 Aug.',
                'worldwide_only' => false,
                'region_toggle'  => 'region_filter',
                'on_storefront'  => false,
            ],
            self::SOFTWARE => [
                'label'          => 'Software',
                'rule'           => 'Shown by the buyer\'s region. Licences and applications rather than games, including VPN and antivirus.',
                'worldwide_only' => false,
                'region_toggle'  => 'region_filter',
                'on_storefront'  => true,
            ],
            self::TELECOMMUNICATIONS => [
                'label'          => 'Telecommunications',
                'rule'           => 'Mobile top-ups and recharge. Marketplaces only, taken off the storefront by the client on 25 Aug.',
                'worldwide_only' => false,
                'region_toggle'  => 'region_filter',
                'on_storefront'  => false,
            ],
            self::OTHER => [
                'label'          => 'Other',
                'rule'           => 'Catch-all for anything genuinely uncategorised. Review periodically; a repeated pattern here means a category is missing.',
                'worldwide_only' => false,
                'region_toggle'  => 'global_default',
                /*
                 * Not a shopping category. It is where a product lands when nothing
                 * else fits, which makes it a queue to review rather than a shelf to
                 * browse — the client named seven categories and this is not one of
                 * them. It was in the navigation reading "Other, 0 products", and it
                 * also meant an unclassified product could go on sale.
                 */
                'on_storefront'  => false,
            ],
        ];
    }

    public static function keys(): array
    {
        return array_keys(self::all());
    }

    /**
     * The categories the storefront actually sells, in order.
     *
     * The shop's navigation is built from this rather than from every category, so a
     * category the client has taken off the storefront does not sit in the menu
     * leading to an empty page.
     *
     * @return array<string, array>
     */
    public static function storefrontCategories(): array
    {
        return array_filter(self::all(), fn (array $definition) => $definition['on_storefront'] ?? false);
    }

    public static function label(?string $key): string
    {
        return self::all()[$key]['label'] ?? 'Uncategorised';
    }

    public static function exists(?string $key): bool
    {
        return $key !== null && isset(self::all()[$key]);
    }

    public static function worldwideOnly(?string $key): bool
    {
        return (bool) (self::all()[$key]['worldwide_only'] ?? false);
    }

    /** Whether a region code means the product can be redeemed anywhere. */
    public static function isWorldwide(?string $region): bool
    {
        return $region !== null && in_array(strtoupper(trim($region)), self::WORLDWIDE, true);
    }

    /** Whether this category is sold on the storefront at all. */
    public static function onStorefront(?string $key): bool
    {
        return (bool) (self::all()[$key]['on_storefront'] ?? false);
    }

    /**
     * Whether this brand is one the storefront sells gift cards from.
     *
     * Gift cards are the one category gated on the brand itself. The catalogue holds
     * thousands of regional names a shopper would not recognise, and the client asked
     * for the shop to carry only the well-known ones. Every brand still sells on the
     * marketplaces.
     */
    public static function isPopularBrand(?string $brand): bool
    {
        $brand = strtolower(trim((string) $brand));

        if ($brand === '') {
            return false;
        }

        foreach ((array) config('storefront.gift_card_brands', []) as $known) {
            if (str_contains($brand, strtolower($known))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Who sees this product on the storefront.
     *
     * Four answers, and none of them affect a marketplace listing:
     *
     *   global  anyone
     *   region  only buyers in this product's own region
     *   hidden  not sold here, or we cannot say where it redeems
     *
     * The client keeps the storefront deliberately narrow because they are answerable
     * for it: a buyer should not be shown a key that will not redeem where they live,
     * nor a wall of brands nobody recognises.
     *
     * @return array{0: string, 1: string|null} visibility and the reason, if notable
     */
    public static function storefrontVisibility(?string $category, ?string $region, ?string $brand = null): array
    {
        // Whole categories the client sells on the marketplaces but not here.
        if (! self::onStorefront($category)) {
            return [self::HIDDEN, self::label($category).' is sold on the marketplaces only.'];
        }

        // Gift cards are cut back to brands a shopper recognises.
        if ((self::all()[$category]['popular_brands_only'] ?? false) && ! self::isPopularBrand($brand)) {
            return [self::HIDDEN, 'Not one of the gift card brands the storefront carries.'];
        }

        $hasRegion = $region !== null && trim($region) !== '';

        if (self::isWorldwide($region)) {
            return [self::VISIBLE_GLOBALLY, null];
        }

        // Only game keys now. Gaming gift cards were moved to the region toggle on
        // 25 Aug: the client would rather sell them inside their own region than not
        // at all, which is the opposite call to the one made for keys.
        if (self::worldwideOnly($category)) {
            return $hasRegion
                ? [self::HIDDEN, self::label($category).' on the storefront is worldwide only, and this is locked to '.strtoupper($region).'.']
                : [self::HIDDEN, self::label($category).' on the storefront is worldwide only, and this one\'s region is unstated.'];
        }

        if ($hasRegion) {
            return [self::VISIBLE_IN_REGION, 'Shown only to buyers in '.strtoupper($region).'.'];
        }

        // Nothing to filter it by and nothing proving it is global, so it waits for
        // someone to look rather than defaulting either way.
        return [self::HIDDEN, 'No region stated by the supplier, so it cannot be placed on the storefront yet.'];
    }

    /** Whether this product may go on a marketplace. Always true: they are unrestricted. */
    public static function marketplacesAllow(): bool
    {
        return true;
    }

    /**
     * Which of the seven a supplier's product belongs to.
     *
     * Ordered by how much the signal is worth. An explicit product type from the
     * connector beats a brand name, and a brand name beats a keyword in the title,
     * because a title is the least reliable thing a supplier sends.
     */
    public static function classify(SupplierProductData $product): string
    {
        $type     = strtolower(trim((string) $product->productType));
        $brand    = strtolower(trim((string) $product->brand));
        $name     = strtolower(trim($product->name));
        $platform = strtoupper(trim((string) $product->platform));
        $haystack = $brand.' '.$name;

        /*
         * 0. A card is a card, whatever the supplier's type field says.
         *
         * This runs before the supplier's own label on purpose. Keybin calls its whole
         * catalogue "Game Key", so trusting the label first put Xbox Live Gift Cards
         * under game keys — which the client found, and which matters because the two
         * categories carry different storefront rules.
         */
        if (self::readsAsACard($product->name, $product->brand)) {
            /*
             * Checked here because step 2 is never reached once a card has been
             * recognised, and CasHlib and Flexepin arrive titled "Gift Card".
             */
            if (self::matches($haystack, self::PAYMENT_BRANDS)) {
                return self::PAYMENT_CARDS;
            }

            return self::isGamingPlatform($platform) || self::matches($haystack, self::GAMING_BRANDS)
                ? self::GAMING_GIFT_CARDS
                : self::GIFT_CARDS;
        }

        // 1. What the connector says it is.
        //
        // Key patterns are tested before gaming ones so "gaming key" lands in game
        // keys, and "gamecard" — Relograde's own word for a gaming wallet card —
        // is recognised outright. Without it, World of Warcraft game time was falling
        // through to the generic gift card branch on the word "card".
        $byType = match (true) {
            str_contains($type, 'esim'), str_contains($type, 'sim')        => self::ESIMS,
            // A key marketplace calls everything it sells a key, software included.
            // Keybin labels its whole catalogue "Game Key", so Norton and Office would
            // otherwise arrive as games and pick up the worldwide-only rule with them.
            str_contains($type, 'game key'), str_contains($type, 'cdkey'),
            str_contains($type, 'cd key'), str_contains($type, 'gamekey')  => (self::matches($haystack, self::SOFTWARE_BRANDS) && ! self::readsAsAGame($haystack, $platform))
                ? self::SOFTWARE
                : self::GAME_KEYS,
            str_contains($type, 'gamecard'), str_contains($type, 'game card'),
            str_contains($type, 'gaming')                                  => self::GAMING_GIFT_CARDS,
            str_contains($type, 'software'), str_contains($type, 'licen')  => self::SOFTWARE,
            str_contains($type, 'payment')                                 => self::PAYMENT_CARDS,
            str_contains($type, 'topup'), str_contains($type, 'top-up'),
            str_contains($type, 'top up'), str_contains($type, 'recharge'),
            str_contains($type, 'mobile')                                  => self::TELECOMMUNICATIONS,
            default                                                        => null,
        };

        if ($byType !== null) {
            return $byType;
        }

        // 2. Stored value, but not tied to one store.
        if (self::matches($haystack, self::PAYMENT_BRANDS)) {
            return self::PAYMENT_CARDS;
        }

        /*
         * 3. Software before gaming: an Office key is a key, not a game.
         *
         * Unless it is sold for a games console or a games store, in which case it
         * is a game whatever words are in its title. The brand list matches on
         * "windows", and that put Final Fantasy XV Windows Edition, Microsoft Flight
         * Simulator and Age of Mythology into Software. The client spotted it.
         *
         * Nobody sells antivirus for an Xbox. The platform is the stronger signal,
         * so it is checked first.
         */
        if (self::matches($haystack, self::SOFTWARE_BRANDS) && ! self::readsAsAGame($haystack, $platform)) {
            return self::SOFTWARE;
        }

        // 4. A gaming platform, either named outright or implied by the platform field.
        $gamingPlatform = $platform !== '' && ! in_array($platform, ['PC', 'MOBILE'], true);

        if ($gamingPlatform || self::matches($haystack, self::GAMING_BRANDS)) {
            // A card adds balance, a key adds one title. That is the whole distinction
            // between the first two categories, and it is what the client wrote down.
            return self::addsBalance($type, $haystack) ? self::GAMING_GIFT_CARDS : self::GAME_KEYS;
        }

        // 5. Anything else the supplier called a gift card.
        if (str_contains($type, 'gift') || str_contains($type, 'card') || str_contains($type, 'voucher')) {
            return self::GIFT_CARDS;
        }

        return self::OTHER;
    }

    /**
     * Wording that means the product is a card, whatever the supplier called it.
     *
     * Keybin labels its entire catalogue "Game Key", so an Xbox Live Gift Card arrived
     * as a game key and was sold as one. The client spotted it. Their rule, in their
     * words: anything with a gift or card annotation belongs in gaming or non-gaming
     * gift cards, never in game keys.
     *
     * Deliberately specific rather than matching the bare word "card": plenty of games
     * have "card" in the title, and misfiling Cardfight Vanguard as a gift card would
     * be the same mistake in the other direction.
     */
    private const CARD_WORDING = [
        'gift card', 'giftcard', 'gift-card', 'gift certificate', 'gift voucher',
        'e-gift', 'egift', 'prepaid card', 'points card', 'game card', 'gamecard',
        'wallet code', 'wallet top', 'top-up card', 'topup card', 'subscription card',
        'membership card', 'cash card', 'credit card', 'store card', 'value card',
    ];

    /** Whether the name or brand says "card" in a way that settles the category. */
    public static function readsAsACard(?string $name, ?string $brand = null): bool
    {
        $haystack = strtolower(trim($name.' '.$brand));

        if (self::matches($haystack, self::CARD_WORDING)) {
            return true;
        }

        /*
         * "Xbox Live 12990 HUF Card" — a denomination, not a title.
         *
         * The bare word "card" is not enough on its own, or Card Shark and Cardfight
         * Vanguard become gift cards. Paired with an amount in the name it is: games
         * are not sold as "12990 HUF Card", and this is the shape the remaining
         * mislabelled products in the client's screenshot actually take.
         */
        return (bool) preg_match('/\bcards?\b/', $haystack)
            && (bool) preg_match('/\d/', $haystack);
    }

    /** Whether this credits a wallet rather than unlocking a single title. */
    private static function addsBalance(string $type, string $haystack): bool
    {
        foreach (['gift card', 'giftcard', 'gamecard', 'wallet', 'credit', 'points', 'coins', 'card', 'voucher', 'top up', 'topup'] as $needle) {
            if (str_contains($type, $needle) || str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    private static function matches(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }
}
