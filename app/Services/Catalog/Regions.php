<?php

namespace App\Services\Catalog;

/**
 * Turning a region code into something a shopper reads.
 *
 * The client's point on 26 Aug: "having abbreviations is confusing, on the storefront
 * we need to be clear exactly what country it is, a full name not abbreviations."
 *
 * They are right, and it matters more here than it looks. A region lock is the single
 * thing most likely to produce a refund request, and "TR only" is not a warning
 * somebody acts on. "Turkey only" is.
 *
 * Codes arrive in several shapes because the suppliers disagree: Relograde and
 * Reloadly send ISO two-letter codes, Keybin sends words like `turkey` and
 * `united_states`, and both send their own idea of global. All of it normalises here
 * so the shop says one thing.
 *
 * A code with no name stays as it is, upper-cased. Inventing a country for an
 * unrecognised code would be worse than showing the code: a wrong country on a region
 * lock is a customer buying something they cannot use.
 */
final class Regions
{
    /** Codes that mean anyone, anywhere. */
    private const WORLDWIDE = ['GLOBAL', 'WORLDWIDE', 'WW', 'ROW'];

    /**
     * Codes that mean the supplier did not say.
     *
     * Kept apart from worldwide deliberately. "OTHER" is 488 products' worth of the
     * supplier declining to answer, and showing it as a badge tells a shopper
     * nothing, while folding it into worldwide would tell them something false.
     */
    private const UNSTATED = ['OTHER', 'UNKNOWN', 'NONE', 'N/A', 'NA/'];

    /**
     * Every ISO country, named in English, plus the groupings the suppliers use.
     *
     * Generated once from PHP's intl extension rather than typed out, and stored
     * rather than looked up at runtime: intl is not installed on the servers, and a
     * shop that shows "AF" on one host and "Afghanistan" on another is worse than
     * one that is merely wordy. A hand-picked subset was tried first and the chooser
     * filled up with AF, AG, AI and AN, which is exactly what the client objected to.
     *
     * Note "NA" is Namibia, not North America. It reads as an obvious abbreviation
     * for the latter, which is why there is no North America grouping here: a
     * Namibian region lock labelled "North America" is a customer buying a key they
     * cannot use.
     */
    private const NAMES = [
        'AC'             => 'Ascension Island',
        'AD'             => 'Andorra',
        'AE'             => 'United Arab Emirates',
        'AF'             => 'Afghanistan',
        'AG'             => 'Antigua & Barbuda',
        'AI'             => 'Anguilla',
        'AL'             => 'Albania',
        'AM'             => 'Armenia',
        'AN'             => 'Curaçao',
        'AO'             => 'Angola',
        'AQ'             => 'Antarctica',
        'AR'             => 'Argentina',
        'AS'             => 'American Samoa',
        'AT'             => 'Austria',
        'AU'             => 'Australia',
        'AW'             => 'Aruba',
        'AX'             => 'Åland Islands',
        'AZ'             => 'Azerbaijan',
        'BA'             => 'Bosnia & Herzegovina',
        'BB'             => 'Barbados',
        'BD'             => 'Bangladesh',
        'BE'             => 'Belgium',
        'BF'             => 'Burkina Faso',
        'BG'             => 'Bulgaria',
        'BH'             => 'Bahrain',
        'BI'             => 'Burundi',
        'BJ'             => 'Benin',
        'BL'             => 'St. Barthélemy',
        'BM'             => 'Bermuda',
        'BN'             => 'Brunei',
        'BO'             => 'Bolivia',
        'BQ'             => 'Caribbean Netherlands',
        'BR'             => 'Brazil',
        'BS'             => 'Bahamas',
        'BT'             => 'Bhutan',
        'BU'             => 'Myanmar (Burma)',
        'BV'             => 'Bouvet Island',
        'BW'             => 'Botswana',
        'BY'             => 'Belarus',
        'BZ'             => 'Belize',
        'CA'             => 'Canada',
        'CC'             => 'Cocos (Keeling) Islands',
        'CD'             => 'Congo - Kinshasa',
        'CF'             => 'Central African Republic',
        'CG'             => 'Congo - Brazzaville',
        'CH'             => 'Switzerland',
        'CI'             => 'Côte d’Ivoire',
        'CK'             => 'Cook Islands',
        'CL'             => 'Chile',
        'CM'             => 'Cameroon',
        'CN'             => 'China',
        'CO'             => 'Colombia',
        'CP'             => 'Clipperton Island',
        'CQ'             => 'Sark',
        'CR'             => 'Costa Rica',
        'CS'             => 'Serbia',
        'CU'             => 'Cuba',
        'CV'             => 'Cape Verde',
        'CW'             => 'Curaçao',
        'CX'             => 'Christmas Island',
        'CY'             => 'Cyprus',
        'CZ'             => 'Czechia',
        'DD'             => 'Germany',
        'DE'             => 'Germany',
        'DG'             => 'Diego Garcia',
        'DJ'             => 'Djibouti',
        'DK'             => 'Denmark',
        'DM'             => 'Dominica',
        'DO'             => 'Dominican Republic',
        'DY'             => 'Benin',
        'DZ'             => 'Algeria',
        'EA'             => 'Ceuta & Melilla',
        'EC'             => 'Ecuador',
        'EE'             => 'Estonia',
        'EG'             => 'Egypt',
        'EH'             => 'Western Sahara',
        'ER'             => 'Eritrea',
        'ES'             => 'Spain',
        'ET'             => 'Ethiopia',
        'FI'             => 'Finland',
        'FJ'             => 'Fiji',
        'FK'             => 'Falkland Islands',
        'FM'             => 'Micronesia',
        'FO'             => 'Faroe Islands',
        'FR'             => 'France',
        'FX'             => 'France',
        'GA'             => 'Gabon',
        'GB'             => 'United Kingdom',
        'GD'             => 'Grenada',
        'GE'             => 'Georgia',
        'GF'             => 'French Guiana',
        'GG'             => 'Guernsey',
        'GH'             => 'Ghana',
        'GI'             => 'Gibraltar',
        'GL'             => 'Greenland',
        'GM'             => 'Gambia',
        'GN'             => 'Guinea',
        'GP'             => 'Guadeloupe',
        'GQ'             => 'Equatorial Guinea',
        'GR'             => 'Greece',
        'GS'             => 'South Georgia & South Sandwich Islands',
        'GT'             => 'Guatemala',
        'GU'             => 'Guam',
        'GW'             => 'Guinea-Bissau',
        'GY'             => 'Guyana',
        'HK'             => 'Hong Kong',
        'HM'             => 'Heard & McDonald Islands',
        'HN'             => 'Honduras',
        'HR'             => 'Croatia',
        'HT'             => 'Haiti',
        'HU'             => 'Hungary',
        'HV'             => 'Burkina Faso',
        'IC'             => 'Canary Islands',
        'ID'             => 'Indonesia',
        'IE'             => 'Ireland',
        'IL'             => 'Israel',
        'IM'             => 'Isle of Man',
        'IN'             => 'India',
        'IO'             => 'British Indian Ocean Territory',
        'IQ'             => 'Iraq',
        'IR'             => 'Iran',
        'IS'             => 'Iceland',
        'IT'             => 'Italy',
        'JE'             => 'Jersey',
        'JM'             => 'Jamaica',
        'JO'             => 'Jordan',
        'JP'             => 'Japan',
        'KE'             => 'Kenya',
        'KG'             => 'Kyrgyzstan',
        'KH'             => 'Cambodia',
        'KI'             => 'Kiribati',
        'KM'             => 'Comoros',
        'KN'             => 'St. Kitts & Nevis',
        'KP'             => 'North Korea',
        'KR'             => 'South Korea',
        'KW'             => 'Kuwait',
        'KY'             => 'Cayman Islands',
        'KZ'             => 'Kazakhstan',
        'LA'             => 'Laos',
        'LB'             => 'Lebanon',
        'LC'             => 'St. Lucia',
        'LI'             => 'Liechtenstein',
        'LK'             => 'Sri Lanka',
        'LR'             => 'Liberia',
        'LS'             => 'Lesotho',
        'LT'             => 'Lithuania',
        'LU'             => 'Luxembourg',
        'LV'             => 'Latvia',
        'LY'             => 'Libya',
        'MA'             => 'Morocco',
        'MC'             => 'Monaco',
        'MD'             => 'Moldova',
        'ME'             => 'Montenegro',
        'MF'             => 'St. Martin',
        'MG'             => 'Madagascar',
        'MH'             => 'Marshall Islands',
        'MK'             => 'North Macedonia',
        'ML'             => 'Mali',
        'MM'             => 'Myanmar (Burma)',
        'MN'             => 'Mongolia',
        'MO'             => 'Macao',
        'MP'             => 'Northern Mariana Islands',
        'MQ'             => 'Martinique',
        'MR'             => 'Mauritania',
        'MS'             => 'Montserrat',
        'MT'             => 'Malta',
        'MU'             => 'Mauritius',
        'MV'             => 'Maldives',
        'MW'             => 'Malawi',
        'MX'             => 'Mexico',
        'MY'             => 'Malaysia',
        'MZ'             => 'Mozambique',
        'NA'             => 'Namibia',
        'NC'             => 'New Caledonia',
        'NE'             => 'Niger',
        'NF'             => 'Norfolk Island',
        'NG'             => 'Nigeria',
        'NH'             => 'Vanuatu',
        'NI'             => 'Nicaragua',
        'NL'             => 'Netherlands',
        'NO'             => 'Norway',
        'NP'             => 'Nepal',
        'NR'             => 'Nauru',
        'NU'             => 'Niue',
        'NZ'             => 'New Zealand',
        'OM'             => 'Oman',
        'PA'             => 'Panama',
        'PE'             => 'Peru',
        'PF'             => 'French Polynesia',
        'PG'             => 'Papua New Guinea',
        'PH'             => 'Philippines',
        'PK'             => 'Pakistan',
        'PL'             => 'Poland',
        'PM'             => 'St. Pierre & Miquelon',
        'PN'             => 'Pitcairn Islands',
        'PR'             => 'Puerto Rico',
        'PS'             => 'Palestine',
        'PT'             => 'Portugal',
        'PW'             => 'Palau',
        'PY'             => 'Paraguay',
        'QA'             => 'Qatar',
        'RE'             => 'Réunion',
        'RH'             => 'Zimbabwe',
        'RO'             => 'Romania',
        'RS'             => 'Serbia',
        'RU'             => 'Russia',
        'RW'             => 'Rwanda',
        'SA'             => 'Saudi Arabia',
        'SB'             => 'Solomon Islands',
        'SC'             => 'Seychelles',
        'SD'             => 'Sudan',
        'SE'             => 'Sweden',
        'SG'             => 'Singapore',
        'SH'             => 'St. Helena',
        'SI'             => 'Slovenia',
        'SJ'             => 'Svalbard & Jan Mayen',
        'SK'             => 'Slovakia',
        'SL'             => 'Sierra Leone',
        'SM'             => 'San Marino',
        'SN'             => 'Senegal',
        'SO'             => 'Somalia',
        'SR'             => 'Suriname',
        'SS'             => 'South Sudan',
        'ST'             => 'São Tomé & Príncipe',
        'SU'             => 'Russia',
        'SV'             => 'El Salvador',
        'SX'             => 'Sint Maarten',
        'SY'             => 'Syria',
        'SZ'             => 'Eswatini',
        'TA'             => 'Tristan da Cunha',
        'TC'             => 'Turks & Caicos Islands',
        'TD'             => 'Chad',
        'TF'             => 'French Southern Territories',
        'TG'             => 'Togo',
        'TH'             => 'Thailand',
        'TJ'             => 'Tajikistan',
        'TK'             => 'Tokelau',
        'TL'             => 'Timor-Leste',
        'TM'             => 'Turkmenistan',
        'TN'             => 'Tunisia',
        'TO'             => 'Tonga',
        'TP'             => 'Timor-Leste',
        'TR'             => 'Turkey',
        'TT'             => 'Trinidad & Tobago',
        'TV'             => 'Tuvalu',
        'TW'             => 'Taiwan',
        'TZ'             => 'Tanzania',
        'UA'             => 'Ukraine',
        'UG'             => 'Uganda',
        'UK'             => 'United Kingdom',
        'UM'             => 'U.S. Outlying Islands',
        'US'             => 'United States',
        'UY'             => 'Uruguay',
        'UZ'             => 'Uzbekistan',
        'VA'             => 'Vatican City',
        'VC'             => 'St. Vincent & Grenadines',
        'VD'             => 'Vietnam',
        'VE'             => 'Venezuela',
        'VG'             => 'British Virgin Islands',
        'VI'             => 'U.S. Virgin Islands',
        'VN'             => 'Vietnam',
        'VU'             => 'Vanuatu',
        'WF'             => 'Wallis & Futuna',
        'WS'             => 'Samoa',
        'XK'             => 'Kosovo',
        'YD'             => 'Yemen',
        'YE'             => 'Yemen',
        'YT'             => 'Mayotte',
        'YU'             => 'Serbia',
        'ZA'             => 'South Africa',
        'ZM'             => 'Zambia',
        'ZR'             => 'Congo - Kinshasa',
        'ZW'             => 'Zimbabwe',

        // Groupings, which are not countries but are what a key is actually locked to.
        // The run-together forms are what the suppliers actually send.
        'EU'             => 'Europe',
        'ASIA'           => 'Asia',
        'AFRICA'         => 'Africa',
        'OCEANIA'        => 'Oceania',
        'AMERICAS'       => 'The Americas',
        'NORTHAMERICA'   => 'North America',
        'SOUTHAMERICA'   => 'South America',
        'EMEA'           => 'Europe, Middle East and Africa',
        'RUCIS'          => 'Russia and the CIS',
        'CIS'            => 'The CIS',
        'NORDIC'         => 'The Nordics',
        'BALKAN'         => 'The Balkans',
        'EUNA'           => 'Europe and North America',
        'EUUS'           => 'Europe and the United States',
        'EUUSCA'         => 'Europe, the United States and Canada',
        'USCA'           => 'The United States and Canada',
        'TRLATAMCIS'     => 'Turkey, Latin America and the CIS',
        'AMERICARESTRICTED' => 'The Americas, restricted countries',
        'EURESTRICTED'   => 'Europe, restricted countries',
        'LATAM'          => 'Latin America',
        'APAC'           => 'Asia Pacific',
        'MENA'           => 'Middle East and North Africa',
    ];

    /**
     * Keybin writes regions as words rather than codes.
     *
     * Mapped rather than guessed at: `united_states` is unambiguous, but a code we do
     * not recognise is left alone rather than being turned into a country by
     * approximation.
     */
    private const WORD_FORMS = [
        'united_states' => 'US',
        'united states' => 'US',
        'united_kingdom' => 'GB',
        'united kingdom' => 'GB',
        'great_britain' => 'GB',
        'south_korea'  => 'KR',
        'south_africa' => 'ZA',
        'new_zealand'  => 'NZ',
        'hong_kong'    => 'HK',
        'saudi_arabia' => 'SA',
        'united_arab_emirates' => 'AE',
        'czech_republic' => 'CZ',
        'turkey' => 'TR', 'brazil' => 'BR', 'germany' => 'DE', 'france' => 'FR',
        'spain' => 'ES', 'italy' => 'IT', 'poland' => 'PL', 'netherlands' => 'NL',
        'belgium' => 'BE', 'austria' => 'AT', 'canada' => 'CA', 'australia' => 'AU',
        'japan' => 'JP', 'india' => 'IN', 'mexico' => 'MX', 'argentina' => 'AR',
        'malaysia' => 'MY', 'singapore' => 'SG', 'indonesia' => 'ID', 'thailand' => 'TH',
        'philippines' => 'PH', 'vietnam' => 'VN', 'ukraine' => 'UA', 'israel' => 'IL',
        'sweden' => 'SE', 'norway' => 'NO', 'denmark' => 'DK', 'finland' => 'FI',
        'ireland' => 'IE', 'portugal' => 'PT', 'greece' => 'GR', 'romania' => 'RO',
        'hungary' => 'HU', 'switzerland' => 'CH', 'china' => 'CN', 'taiwan' => 'TW',
        'europe' => 'EU', 'global' => 'GLOBAL', 'worldwide' => 'GLOBAL',
    ];

    /**
     * The country a product title ends with, if it names one.
     *
     * Not a guess at a region, and the distinction matters. Keybin marks
     * "Intersport Gift Card 20 EUR - Intersport Key - SLOVENIA" as ROW, and its own
     * title says Slovenia. Reading that is using the supplier's words, not inventing
     * a country: a shopper shown "Worldwide" on a Slovenia-locked card buys something
     * they cannot redeem, which is the exact failure the region badge exists to stop.
     *
     * Only the last segment is read, and only a name already known is accepted.
     * Anything else returns null and the caller keeps whatever it had.
     */
    public static function fromLabel(?string $title): ?string
    {
        $title = trim((string) ($title ?? ''));

        if ($title === '' || ! str_contains($title, '-')) {
            return null;
        }

        $segments = array_map('trim', explode('-', $title));
        $tail     = (string) end($segments);

        if ($tail === '' || is_numeric($tail)) {
            return null;
        }

        $code = self::normalise($tail);

        if ($code === null) {
            return null;
        }

        // A recognised country, grouping or a word meaning worldwide. A two-letter
        // fragment that happens to look like a code is not enough: plenty of titles
        // end in things like "PC" or "EU Key".
        return isset(self::NAMES[$code]) || in_array($code, self::WORLDWIDE, true)
            ? $code
            : null;
    }

    /** A region code in the shape the rest of the system stores. */
    public static function normalise(?string $region): ?string
    {
        $region = trim((string) ($region ?? ''));

        if ($region === '') {
            return null;
        }

        $lower = strtolower(str_replace([' ', '-'], '_', $region));

        if (isset(self::WORD_FORMS[$lower])) {
            return self::WORD_FORMS[$lower];
        }

        $code = self::byName()[$lower]
            ?? self::byName()[preg_replace('/[^a-z0-9]/', '', $lower)]
            ?? strtoupper($region);

        return in_array($code, self::UNSTATED, true) ? null : $code;
    }

    /**
     * Country name to code, derived from the list above.
     *
     * Suppliers write the name as often as the code — "SLOVENIA", "Belgium" — and
     * maintaining a second hand-written list of the same countries is how the two
     * drift apart.
     *
     * @return array<string, string>
     */
    private static function byName(): array
    {
        static $map = null;

        if ($map === null) {
            $map = [];

            foreach (self::NAMES as $code => $name) {
                $key = strtolower(str_replace([' ', '-'], '_', $name));

                $map[$key] = $code;

                // Keybin sends "HONGKONG" and "UNITEDARABEMIRATES", already run
                // together, so the underscored form alone never matches them.
                $map[preg_replace('/[^a-z0-9]/', '', $key)] = $code;
            }

            // The same for the alternative spellings, so "CZECHREPUBLIC" resolves
            // even though the name we display is "Czechia".
            foreach (self::WORD_FORMS as $word => $code) {
                $map[preg_replace('/[^a-z0-9]/', '', $word)] = $code;
            }
        }

        return $map;
    }

    public static function isWorldwide(?string $region): bool
    {
        $code = self::normalise($region);

        return $code !== null && in_array($code, self::WORLDWIDE, true);
    }

    /**
     * The name a shopper should see.
     *
     * An unrecognised code comes back unchanged rather than guessed at. Showing "SK"
     * is a small confusion; calling it the wrong country is a customer buying a key
     * they cannot redeem.
     */
    public static function name(?string $region): string
    {
        $code = self::normalise($region);

        if ($code === null) {
            return 'Region not stated';
        }

        if (in_array($code, self::WORLDWIDE, true)) {
            return 'Worldwide';
        }

        return self::NAMES[$code] ?? $code;
    }

    /**
     * How a region lock reads on a badge: "Turkey only".
     *
     * A product with no stated region does not read as Worldwide. It used to, and
     * that is a claim nothing backs: 1,194 products in the catalogue carry no region
     * at all, and telling a shopper they redeem anywhere is the same failure as
     * mislabelling the country, just quieter. Unknown stays unknown.
     */
    public static function restrictionLabel(?string $region): string
    {
        $code = self::normalise($region);

        if ($code === null) {
            return 'Region not stated';
        }

        return self::isWorldwide($code) ? 'Worldwide' : self::name($code).' only';
    }

    /**
     * Regions the catalogue actually holds, named, for a selector.
     *
     * Built from the data rather than from this list, so the shop never offers a
     * country it has nothing to sell in.
     *
     * @return array<string, string> code => name, sorted by name
     */
    public static function availableFor(iterable $codes): array
    {
        $named = [];

        foreach ($codes as $code) {
            $normalised = self::normalise($code);

            if ($normalised === null || in_array($normalised, self::WORLDWIDE, true)) {
                continue;
            }

            $named[$normalised] = self::name($normalised);
        }

        asort($named);

        return $named;
    }
}
