<?php

namespace App\Services\Settings;

/**
 * Every credential that can be rotated from the dashboard.
 *
 * The client asked for all API keys and secrets to be changeable "from the user's
 * end", so this is the single list the settings screen, its validation and its tests
 * all read from. Adding a supplier means adding an entry here and nothing else.
 *
 * Keys follow the convention the connectors resolve against:
 * `{supplier}_{config_path}` overrides `services.{supplier}.{config_path}`. So
 * `zendit_api_key` here is what AbstractSupplierConnector::config('api_key') picks up,
 * and a key saved on screen takes effect on the next call without a deploy.
 *
 * A field marked secret is encrypted at rest, never rendered back into the page, and
 * left unchanged when its input is submitted blank.
 */
final class CredentialRegistry
{
    /**
     * @return array<string, array{title: string, blurb: string, fields: array<string, array{label: string, help: string, secret?: bool, rule?: string, placeholder?: string}>}>
     */
    public static function sections(): array
    {
        return [
            'relograde' => [
                'title' => 'Relograde',
                'blurb' => 'Gift card supplier. Live catalogue and fulfilment.',
                'fields' => [
                    'relograde_api_url' => [
                        'label'       => 'API base URL',
                        'help'        => 'Where catalogue and order calls are sent.',
                        'rule'        => 'nullable|url|max:255',
                        'placeholder' => 'https://api.relograde.com/v1',
                        // Relograde predates the naming convention: its deployed value
                        // is services.relograde.url, not services.relograde.api_url.
                        'config'      => 'relograde.url',
                    ],
                    'relograde_api_key' => [
                        'label'  => 'API key',
                        'help'   => 'Sent as the bearer token on every request.',
                        'secret' => true,
                        'rule'   => 'nullable|string|max:500',
                    ],
                ],
            ],

            'zendit' => [
                'title' => 'Zendit',
                'blurb' => 'Gift cards, eSIM and mobile top-ups. A key beginning sand_ is a sandbox key and spends nothing.',
                'fields' => [
                    'zendit_base_url' => [
                        'label'       => 'API base URL',
                        'help'        => 'Leave blank for the deployed default.',
                        'rule'        => 'nullable|url|max:255',
                        'placeholder' => 'https://api.zendit.io/v1',
                    ],
                    'zendit_api_key' => [
                        'label'  => 'API key',
                        'help'   => 'Sandbox and production use the same field. The sand_ prefix is what tells them apart.',
                        'secret' => true,
                        'rule'   => 'nullable|string|max:500',
                    ],
                ],
            ],

            'reloadly' => [
                'title' => 'Reloadly',
                'blurb' => 'Gift card catalogue. Authenticates with a client ID and secret rather than a single key.',
                'fields' => [
                    'reloadly_base_url' => [
                        'label'       => 'API base URL',
                        'help'        => 'The sandbox and production hosts are different addresses.',
                        'rule'        => 'nullable|url|max:255',
                        'placeholder' => 'https://giftcards-sandbox.reloadly.com',
                    ],
                    'reloadly_auth_url' => [
                        'label'       => 'Token URL',
                        'help'        => 'Where the access token is issued.',
                        'rule'        => 'nullable|url|max:255',
                        'placeholder' => 'https://auth.reloadly.com/oauth/token',
                    ],
                    'reloadly_client_id' => [
                        'label' => 'Client ID',
                        'help'  => 'Identifies the application.',
                        'rule'  => 'nullable|string|max:255',
                    ],
                    'reloadly_client_secret' => [
                        'label'  => 'Client secret',
                        'help'   => 'Exchanged with the ID above for an access token.',
                        'secret' => true,
                        'rule'   => 'nullable|string|max:500',
                    ],
                ],
            ],

            'keybin' => [
                'title' => 'Keybin',
                'blurb' => 'CD keys and pins. Calls are refused unless this server\'s IP is whitelisted in the Keybin dashboard, so a new key alone is not enough after a server move.',
                'fields' => [
                    'keybin_base_url' => [
                        'label'       => 'API base URL',
                        'help'        => 'Leave blank for the deployed default.',
                        'rule'        => 'nullable|url|max:255',
                        'placeholder' => 'https://api.keybin.net',
                    ],
                    'keybin_api_key' => [
                        'label'  => 'Personal token',
                        'help'   => 'Sent as the PERSONAL-TOKEN header.',
                        'secret' => true,
                        'rule'   => 'nullable|string|max:500',
                    ],
                ],
            ],

            'codeswholesale' => [
                'title' => 'CodesWholesale',
                'blurb' => 'Game keys. The postback secret authenticates the risk-score notifications they send back.',
                'fields' => [
                    'codeswholesale_base_url' => [
                        'label'       => 'API base URL',
                        'help'        => 'Sandbox and production are separate hosts.',
                        'rule'        => 'nullable|url|max:255',
                        'placeholder' => 'https://sandbox.codeswholesale.com',
                    ],
                    'codeswholesale_client_id' => [
                        'label' => 'Client ID',
                        'help'  => 'Identifies the application.',
                        'rule'  => 'nullable|string|max:255',
                    ],
                    'codeswholesale_client_secret' => [
                        'label'  => 'Client secret',
                        'help'   => 'Exchanged with the ID above for an access token.',
                        'secret' => true,
                        'rule'   => 'nullable|string|max:500',
                    ],
                    'codeswholesale_postback_secret' => [
                        'label'  => 'Postback secret',
                        'help'   => 'Verifies inbound notifications really came from CodesWholesale.',
                        'secret' => true,
                        'rule'   => 'nullable|string|max:500',
                    ],
                ],
            ],

            'g2g_core' => [
                'title' => 'G2G marketplace',
                'blurb' => 'Where products are listed and orders arrive from. The secret key signs every call.',
                'fields' => [
                    'g2g_base_url' => [
                        'label'       => 'OpenAPI base URL',
                        'help'        => 'The G2G API host.',
                        'rule'        => 'nullable|url|max:255',
                        'placeholder' => 'https://open-api.g2g.com',
                    ],
                    'g2g_user_id' => [
                        'label'       => 'Merchant user ID',
                        'help'        => 'The seller account listings are created under.',
                        'rule'        => 'nullable|string|max:100',
                        'placeholder' => 'e.g. 1003771495',
                    ],
                    'g2g_api_key' => [
                        'label' => 'API key',
                        'help'  => 'Public part of the credential pair.',
                        'rule'  => 'nullable|string|max:500',
                    ],
                    'g2g_secret_key' => [
                        'label'  => 'Secret key',
                        'help'   => 'Signs each request. Rotating it here takes effect immediately.',
                        'secret' => true,
                        'rule'   => 'nullable|string|max:500',
                    ],
                ],
            ],

            'stripe' => [
                'title' => 'Stripe',
                'blurb' => 'Checkout, for now. The client is looking at Antom or Zen for the longer term because digital keys are treated as high risk, so this sits behind an interface a second gateway can slot into.',
                'fields' => [
                    'stripe_key' => [
                        'label' => 'Publishable key',
                        'help'  => 'Starts pk_test for the sandbox, pk_live for real payments.',
                        'rule'  => 'nullable|string|max:255',
                    ],
                    'stripe_secret' => [
                        'label'  => 'Secret key',
                        'help'   => 'Starts sk_test or sk_live. Never leaves the server.',
                        'secret' => true,
                        'rule'   => 'nullable|string|max:255',
                    ],
                    'stripe_webhook_secret' => [
                        'label'  => 'Webhook signing secret',
                        'help'   => 'Verifies that payment notifications really came from Stripe.',
                        'secret' => true,
                        'rule'   => 'nullable|string|max:255',
                    ],
                ],
            ],

            'g2a' => [
                'title' => 'G2A marketplace',
                'blurb' => 'Game keys over the Import API. The same credentials work against the sandbox and the live host, so the base URL below is the only thing deciding whether a purchase spends real money.',
                'fields' => [
                    'g2a_base_url' => [
                        'label'       => 'API base URL',
                        'help'        => 'sandboxapi.g2a.com spends nothing. api.g2a.com is live.',
                        'rule'        => 'nullable|url|max:255',
                        'placeholder' => 'https://sandboxapi.g2a.com',
                    ],
                    'g2a_catalogue_currency' => [
                        'label'       => 'Catalogue currency',
                        'help'        => 'G2A does not state one anywhere in its catalogue. Set this to match the currency on the G2A account, or prices stay uncomparable against other suppliers.',
                        'rule'        => 'nullable|string|size:3',
                        'placeholder' => 'EUR',
                    ],
                    'g2a_email' => [
                        'label' => 'Account email',
                        'help'  => 'The G2A account the API credentials belong to.',
                        'rule'  => 'nullable|email|max:255',
                    ],
                    'g2a_api_hash' => [
                        'label' => 'API hash',
                        'help'  => 'Public part of the credential pair.',
                        'rule'  => 'nullable|string|max:255',
                    ],
                    'g2a_api_secret' => [
                        'label'  => 'API secret',
                        'help'   => 'Used to obtain an access token.',
                        'secret' => true,
                        'rule'   => 'nullable|string|max:500',
                    ],
                ],
            ],
        ];
    }

    /** Section definitions keyed by section name, or null if the name is unknown. */
    public static function section(string $name): ?array
    {
        return self::sections()[$name] ?? null;
    }

    /** Every rotatable key across every section. */
    public static function allKeys(): array
    {
        $keys = [];

        foreach (self::sections() as $section) {
            foreach (array_keys($section['fields']) as $key) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Where a key's deployed default lives under config('services.*').
     *
     * Almost always the key itself with its first underscore turned into a dot, which
     * is the convention the connectors resolve by. A field may name its own path when
     * it predates that convention.
     */
    public static function configPathFor(string $key): ?string
    {
        foreach (self::sections() as $section) {
            if (isset($section['fields'][$key]['config'])) {
                return $section['fields'][$key]['config'];
            }
        }

        [$supplier, $path] = array_pad(explode('_', $key, 2), 2, null);

        return $path === null ? null : $supplier.'.'.$path;
    }

    /** Whether a field is a secret, and so is never rendered back to the browser. */
    public static function isSecretField(string $section, string $key): bool
    {
        return (bool) (self::sections()[$section]['fields'][$key]['secret'] ?? false);
    }
}
