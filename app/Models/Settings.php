<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

class Settings extends Model
{
    protected $table = 'settings';

    protected $fillable = ['key', 'value', 'description', 'is_encrypted'];

    protected $casts = ['is_encrypted' => 'boolean'];

    /**
     * Keys whose values are credentials and must never sit in the database plainly.
     *
     * Matched by suffix so a supplier added later is covered without anyone
     * remembering to extend this list. Getting that wrong in the safe direction
     * costs nothing; getting it wrong the other way exposes an account.
     */
    private const SECRET_SUFFIXES = ['_api_key', '_secret', '_secret_key', '_token', '_password', '_client_secret'];

    /** How long a credential lookup is reused before the table is read again. */
    private const CACHE_SECONDS = 30;

    /**
     * Last line of defence for anything written outside put().
     *
     * A credential reaching the table in the clear is the failure that matters here,
     * and it only takes one caller using updateOrCreate directly. Encrypting on the
     * way in means the key decides, not the caller.
     */
    protected static function booted(): void
    {
        static::saving(function (self $setting) {
            if (! self::isSecretKey((string) $setting->key) || $setting->is_encrypted || $setting->value === null) {
                return;
            }

            $setting->value        = Crypt::encryptString((string) $setting->value);
            $setting->is_encrypted = true;
        });

        static::saved(fn (self $setting) => Cache::forget(self::cacheKey((string) $setting->key)));
    }

    public static function isSecretKey(string $key): bool
    {
        foreach (self::SECRET_SUFFIXES as $suffix) {
            if (str_ends_with($key, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Store a setting.
     *
     * Encryption and cache invalidation are left to the model hooks above, so a
     * credential is protected however it was written rather than only when the caller
     * remembered to come through here.
     */
    public static function put(string $key, ?string $value, ?string $description = null): self
    {
        $attributes = ['value' => $value, 'is_encrypted' => false];

        if ($description !== null) {
            $attributes['description'] = $description;
        }

        return self::updateOrCreate(['key' => $key], $attributes);
    }

    /**
     * A credential value, cached briefly.
     *
     * Used on the path every supplier request takes, so it is read through the cache
     * rather than the table. Writes clear their own entry, which means a key rotated
     * on screen is live at once; the short window only matters if a row is changed
     * behind the application's back, in the database directly.
     *
     * Failures return null rather than propagating: this runs during console commands
     * that may execute before the settings table exists, and "no override" is the
     * correct answer there, not a crash.
     */
    public static function credential(string $key): ?string
    {
        try {
            return Cache::remember(
                self::cacheKey($key),
                now()->addSeconds(self::CACHE_SECONDS),
                fn () => self::getSystemSetting($key),
            );
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function cacheKey(string $key): string
    {
        return 'settings:'.$key;
    }

    /**
     * The stored value, decrypted where it needs to be.
     *
     * Decryption failures return null rather than throwing: a key rotated on the
     * app itself would otherwise take every screen down, and a credential that
     * cannot be read should behave like one that is absent.
     */
    public function plainValue(): ?string
    {
        if (! $this->is_encrypted || $this->value === null) {
            return $this->value;
        }

        try {
            return Crypt::decryptString($this->value);
        } catch (\Throwable $e) {
            Log::warning('[SETTINGS] Could not decrypt '.$this->key.'; treating it as unset.');

            return null;
        }
    }

    /**
     * Retrieve global setting value by key.
     * Backwards compatible with older codebase layers.
     * 
     * @param string $key Setting configuration indicator key
     * @param mixed $default Optional default fallback parameter
     * @return mixed
     */
    public static function getByKey($key, $default = null)
    {
        $setting = self::where('key', $key)->first();

        return $setting ? ($setting->plainValue() ?? $default) : $default;
    }

    /**
     * Legacy global tracking layer used primarily in webhook validation chains.
     * 
     * @param string $key Setting configuration indicator key
     * @param mixed $default Optional default fallback parameter
     * @return mixed
     */
    public static function getSystemSetting($key, $default = null)
    {
        $setting = self::where('key', $key)->first();

        return $setting ? ($setting->plainValue() ?? $default) : $default;
    }
}