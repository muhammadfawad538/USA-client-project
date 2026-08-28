<?php

namespace App\Services;

use App\Models\Settings;
use Illuminate\Support\Facades\Cache;

/**
 * Whether review accounts may change anything.
 *
 * A single switch rather than editing roles account by account. The review
 * environment is handed over read-only so the client can look around with no risk
 * of altering data, and flipped to full access once the build is signed off, at
 * which point the same account can exercise the whole platform.
 *
 * Stored rather than configured in `.env`, so flipping it needs neither a
 * deployment nor server access.
 */
class ReviewMode
{
    private const KEY = 'review_mode';

    /** Look but do not touch. The default, because it is the safe direction. */
    public const READ_ONLY = 'readonly';

    /** Full access, for when the client is ready to exercise the platform. */
    public const FULL = 'full';

    private const CACHE_KEY = 'review-mode';

    public static function current(): string
    {
        // Cached briefly because it is consulted on every write request. Short
        // enough that flipping the switch takes effect while someone is still
        // looking at the screen.
        return Cache::remember(self::CACHE_KEY, now()->addSeconds(30), function () {
            $value = Settings::getByKey(self::KEY, self::READ_ONLY);

            return in_array($value, [self::READ_ONLY, self::FULL], true) ? $value : self::READ_ONLY;
        });
    }

    public static function isReadOnly(): bool
    {
        return self::current() === self::READ_ONLY;
    }

    public static function set(string $mode): string
    {
        // Anything unrecognised becomes read-only. A typo must not silently grant
        // write access to an account handed to someone outside the team.
        $mode = in_array($mode, [self::READ_ONLY, self::FULL], true) ? $mode : self::READ_ONLY;

        Settings::updateOrCreate(
            ['key' => self::KEY],
            [
                'value'       => $mode,
                'description' => 'Whether view-only accounts may change data. readonly or full.',
            ]
        );

        Cache::forget(self::CACHE_KEY);

        return $mode;
    }

    /** How the current mode should be described on screen. */
    public static function label(): string
    {
        return self::isReadOnly() ? 'View only' : 'Full access';
    }
}
