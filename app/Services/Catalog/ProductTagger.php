<?php

namespace App\Services\Catalog;

use App\Models\Product;

/**
 * Fallback Platform/Type tags for the Vault Finder banner.
 *
 * `store_category` already gives every visible product a reliable Type. Platform is
 * the gap: the real `platform` column only covers about a tenth of the catalogue, so
 * a filter built on it directly would show a shopper Steam and almost nothing else.
 * This guesses the rest from the title, the way the supplier connectors themselves
 * already guess brand/platform keywords for classification — see StoreCategory.
 *
 * The guess is stored in `products.tags`, never written back into the supplier's own
 * `platform` column, so a later sync that does supply a real platform is not fighting
 * a value this class made up.
 */
class ProductTagger
{
    public const PLATFORM_STEAM       = 'steam';
    public const PLATFORM_PLAYSTATION = 'playstation';
    public const PLATFORM_XBOX        = 'xbox';
    public const PLATFORM_NINTENDO    = 'nintendo';
    public const PLATFORM_PC          = 'pc';

    public const TYPE_GIFT_CARD   = 'gift_card';
    public const TYPE_DIRECT_KEY  = 'direct_key';
    public const TYPE_SUBSCRIPTION = 'subscription';
    public const TYPE_SOFTWARE    = 'software';

    /** @var array<string, list<string>> */
    private const PLATFORM_KEYWORDS = [
        self::PLATFORM_STEAM       => ['steam'],
        self::PLATFORM_PLAYSTATION => ['playstation', 'psn', 'ps5', 'ps4', 'ps plus', 'ps store'],
        self::PLATFORM_XBOX        => ['xbox'],
        self::PLATFORM_NINTENDO    => ['nintendo', 'switch', 'eshop'],
        self::PLATFORM_PC          => ['battle.net', 'battlenet', 'origin', 'ea app', 'epic games', 'uplay', 'ubisoft connect', 'gog', 'riot'],
    ];

    private const SUBSCRIPTION_KEYWORDS = [
        'subscription', 'membership', 'game pass', 'ps plus', 'ea play', 'xbox live gold', 'nintendo online',
    ];

    /** @return array{platform: ?string, type: ?string} */
    public static function tagsFor(Product $product): array
    {
        return self::tagsForAttributes($product->platform, $product->name ?? '', $product->store_category);
    }

    /**
     * Same computation, for the moment in SyncSupplierCatalogJob where the row is
     * about to be created and there is no Product instance to hand over yet.
     *
     * @return array{platform: ?string, type: ?string}
     */
    public static function tagsForAttributes(?string $platform, string $name, ?string $storeCategory): array
    {
        return [
            'platform' => self::platformTag($platform, $name),
            'type'     => self::typeTag($name, $storeCategory),
        ];
    }

    private static function platformTag(?string $platform, string $name): ?string
    {
        if ($platform) {
            foreach (self::PLATFORM_KEYWORDS as $tag => $keywords) {
                foreach ($keywords as $keyword) {
                    if (stripos($platform, $keyword) !== false) {
                        return $tag;
                    }
                }
            }
        }

        foreach (self::PLATFORM_KEYWORDS as $tag => $keywords) {
            foreach ($keywords as $keyword) {
                if (stripos($name, $keyword) !== false) {
                    return $tag;
                }
            }
        }

        return null;
    }

    private static function typeTag(string $name, ?string $storeCategory): ?string
    {
        foreach (self::SUBSCRIPTION_KEYWORDS as $keyword) {
            if (stripos($name, $keyword) !== false) {
                return self::TYPE_SUBSCRIPTION;
            }
        }

        return match ($storeCategory) {
            StoreCategory::GAME_KEYS                                            => self::TYPE_DIRECT_KEY,
            StoreCategory::GIFT_CARDS, StoreCategory::GAMING_GIFT_CARDS,
            StoreCategory::PAYMENT_CARDS                                        => self::TYPE_GIFT_CARD,
            StoreCategory::SOFTWARE                                             => self::TYPE_SOFTWARE,
            default                                                            => null,
        };
    }

    /** @return array<string, string> tag value => display label, in the order the banner offers them */
    public static function platformLabels(): array
    {
        return [
            self::PLATFORM_STEAM       => 'Steam',
            self::PLATFORM_PLAYSTATION => 'PlayStation',
            self::PLATFORM_XBOX        => 'Xbox',
            self::PLATFORM_NINTENDO    => 'Nintendo',
            self::PLATFORM_PC          => 'PC (other)',
        ];
    }

    /** @return array<string, string> tag value => display label, in the order the banner offers them */
    public static function typeLabels(): array
    {
        return [
            self::TYPE_GIFT_CARD    => 'Gift Card',
            self::TYPE_DIRECT_KEY   => 'Direct Key',
            self::TYPE_SUBSCRIPTION => 'Subscription',
            self::TYPE_SOFTWARE     => 'Software',
        ];
    }
}
