<?php

namespace App\Services\Suppliers\Data;

/**
 * One delivered digital item.
 *
 * Deliberately not "a CD key". Publishers hand over digital goods in several
 * different ways and change how they do it — a key today, a redemption link
 * tomorrow, an OAuth callback for something account-bound. Modelling the delivery
 * as a typed value rather than a bare code string means a new method needs a new
 * type, not a schema change and a migration.
 */
class DeliveredItem
{
    /** A key or PIN the buyer types in. */
    public const TYPE_TEXT_CODE = 'text_code';

    /** A link the buyer opens to claim the item. */
    public const TYPE_REDEMPTION_URL = 'redemption_url';

    /** A callback the publisher redeems against, for account-bound items. */
    public const TYPE_OAUTH_CALLBACK = 'oauth_callback';

    public function __construct(
        public readonly string $value,
        public readonly string $type = self::TYPE_TEXT_CODE,
        /** Anything the method needs alongside the value: expiry, region, callback params. */
        public readonly array $meta = [],
    ) {
    }

    /**
     * Build from whatever a supplier returned.
     *
     * The type is inferred when the supplier does not state one, so an integration
     * that only ever returns strings still produces correctly typed deliveries.
     */
    public static function fromSupplier(string $value, ?string $declaredType = null, array $meta = []): self
    {
        if ($declaredType !== null && self::isKnownType($declaredType)) {
            return new self($value, $declaredType, $meta);
        }

        return new self($value, self::inferType($value), $meta);
    }

    /**
     * Work out what kind of delivery a value is.
     *
     * A URL is a redemption link; a URL that carries an OAuth-style callback is
     * that instead. Anything else is treated as a code, which is the safe default
     * because it is displayed verbatim rather than turned into a link.
     */
    public static function inferType(string $value): string
    {
        $value = trim($value);

        if (! preg_match('~^https?://~i', $value)) {
            return self::TYPE_TEXT_CODE;
        }

        $query = parse_url($value, PHP_URL_QUERY) ?: '';
        parse_str($query, $params);

        $oauthParams = ['code', 'access_token', 'state', 'redirect_uri', 'client_id'];

        foreach ($oauthParams as $param) {
            if (array_key_exists($param, $params)) {
                return self::TYPE_OAUTH_CALLBACK;
            }
        }

        if (preg_match('~/(oauth|callback|authorize)(/|$)~i', $value)) {
            return self::TYPE_OAUTH_CALLBACK;
        }

        return self::TYPE_REDEMPTION_URL;
    }

    public static function isKnownType(string $type): bool
    {
        return in_array($type, [
            self::TYPE_TEXT_CODE,
            self::TYPE_REDEMPTION_URL,
            self::TYPE_OAUTH_CALLBACK,
        ], true);
    }

    /** Whether the buyer follows a link rather than copying a value. */
    public function isLink(): bool
    {
        return in_array($this->type, [self::TYPE_REDEMPTION_URL, self::TYPE_OAUTH_CALLBACK], true);
    }

    /**
     * A form safe to show in logs and dashboards.
     *
     * The delivered value is what the buyer paid for, so it is never rendered in
     * full anywhere it might be screenshotted or shipped to a log aggregator.
     */
    public function masked(): string
    {
        if ($this->isLink()) {
            $host = parse_url($this->value, PHP_URL_HOST) ?: 'link';

            return sprintf('[%s: %s/…]', $this->type, $host);
        }

        $length = strlen($this->value);

        if ($length <= 4) {
            return str_repeat('•', $length);
        }

        return substr($this->value, 0, 2).str_repeat('•', max(4, $length - 4)).substr($this->value, -2);
    }

    public function toArray(): array
    {
        return [
            'delivery_type'  => $this->type,
            'delivery_value' => $this->value,
            'delivery_meta'  => $this->meta,
        ];
    }
}
