<?php

namespace App\Services\Catalog;

/**
 * Picks a landscape image out of a product's image_url/gallery for card
 * thumbnails, so a portrait box cover isn't forced into a wide card frame.
 *
 * Runs during the supplier sync jobs, never at request time: measuring an
 * image means fetching it, and doing that inside a page render would mean a
 * blocking outbound request per product per page view. A short timeout keeps
 * one slow/dead supplier CDN from stalling an entire catalogue sync.
 */
class ImageOrientation
{
    private const TIMEOUT_SECONDS = 3;

    /**
     * The first landscape (width > height) URL among the candidates, generic
     * across whatever suppliers/categories send — no per-supplier or
     * per-brand special-casing. Null when none qualify, or none could be
     * measured, so the caller falls back to the product's plain image_url.
     *
     * @param array<int, string|null> $candidates
     */
    public static function firstLandscape(array $candidates): ?string
    {
        foreach (array_unique(array_filter($candidates)) as $url) {
            if (self::isLandscape($url)) {
                return $url;
            }
        }

        return null;
    }

    private static function isLandscape(string $url): bool
    {
        if (! preg_match('#^https?://#i', $url)) {
            return false;
        }

        $size = self::dimensions($url);

        return $size !== null && $size[0] > $size[1];
    }

    /**
     * @return array{0: int, 1: int}|null [width, height]
     *
     * getimagesize() has no context parameter to pass directly (confirmed
     * against the real function signature — an earlier version of this
     * method passed one as a named argument, which throws on every call and
     * was being silently swallowed by the catch below, so this never
     * actually measured anything). A context reaches it only via the
     * per-request default set here.
     *
     * Public so MediaRequirements can reuse the same measuring/timeout logic
     * for its low-resolution check, rather than duplicating it.
     */
    public static function dimensions(string $url): ?array
    {
        stream_context_set_default([
            'http' => ['timeout' => self::TIMEOUT_SECONDS, 'method' => 'GET'],
        ]);

        try {
            $size = @getimagesize($url);
        } catch (\Throwable) {
            return null;
        }

        if ($size === false || ! isset($size[0], $size[1]) || $size[0] <= 0 || $size[1] <= 0) {
            return null;
        }

        return [$size[0], $size[1]];
    }
}
