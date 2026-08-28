<?php

namespace App\Services\Catalog;

use App\Models\Product;

/**
 * What a product needs before it is fit to sell on the storefront.
 *
 * The standard is the client's, set on 26 Aug: Loaded.com as the benchmark, high
 * resolution imagery, video and a real description on every product, sourced by us
 * where the suppliers do not provide it. Their reasoning is worth keeping in view —
 * one product rich and the next one bare does not read as a catalogue in progress, it
 * reads as an unfinished shop.
 *
 * The requirements differ by category, also at their instruction: payment cards and
 * non-gaming gift cards need a cover image and a description, and no trailer. Nobody
 * wants a video of a Visa card.
 *
 * This decides what is missing. It does not decide where the asset comes from — that
 * is press kits, official trailers and publisher data, with the remainder flagged for
 * the client to source. What this gives that work is a list.
 */
final class MediaRequirements
{
    public const READY   = 'ready';
    public const PARTIAL = 'partial';
    public const MISSING = 'missing';

    /** Where an asset came from, which decides whether it meets the brief. */
    public const SOURCE_SUPPLIER  = 'supplier';
    public const SOURCE_PRESS_KIT = 'press_kit';
    public const SOURCE_MANUAL    = 'manual';

    /**
     * What each category has to have.
     *
     * Video is required only where a trailer exists to show. A game has one; a
     * Starbucks card does not, and demanding one would put every gift card
     * permanently in the "incomplete" pile and make the list useless.
     */
    public static function forCategory(?string $category): array
    {
        $needsVideo = in_array($category, [
            StoreCategory::GAME_KEYS,
            StoreCategory::GAMING_GIFT_CARDS,
        ], true);

        return [
            'cover'       => true,
            'description' => true,
            // More than one image, so a product page is not a single thumbnail.
            'gallery'     => $needsVideo,
            'video'       => $needsVideo,
        ];
    }

    /**
     * What this product is still missing.
     *
     * @return array<int, string>
     */
    public static function gapsFor(Product $product): array
    {
        $required = self::forCategory($product->store_category);
        $gaps     = [];

        if ($required['cover'] && blank($product->image_url)) {
            $gaps[] = 'cover image';
        }

        if ($required['description'] && blank($product->description)) {
            $gaps[] = 'description';
        }

        if ($required['gallery'] && count($product->gallery ?? []) < 2) {
            $gaps[] = 'more images';
        }

        if ($required['video'] && blank($product->video_url)) {
            $gaps[] = 'trailer';
        }

        return $gaps;
    }

    /**
     * Ready, partial, or missing.
     *
     * "Partial" exists because it is the useful state: a product with a cover and no
     * trailer can go on sale today and be improved later, while one with nothing
     * cannot be shown at all. Collapsing the two would either hide half the catalogue
     * or hide the work still to do.
     */
    public static function statusFor(Product $product): string
    {
        $gaps = self::gapsFor($product);

        if ($gaps === []) {
            return self::READY;
        }

        return blank($product->image_url) && blank($product->description)
            ? self::MISSING
            : self::PARTIAL;
    }

    /** Recalculate and store, without touching the product's timestamps. */
    public static function refresh(Product $product): string
    {
        $gaps   = self::gapsFor($product);
        $status = self::statusFor($product);

        $product->timestamps = false;
        $product->forceFill([
            'media_status' => $status,
            'media_gaps'   => $gaps === [] ? null : implode(', ', $gaps),
        ])->save();

        return $status;
    }

    public static function label(string $status): string
    {
        return match ($status) {
            self::READY   => 'Ready to show',
            self::PARTIAL => 'Needs more assets',
            default       => 'No assets',
        };
    }
}
